<?php

namespace Tests\Feature;

use App\Enums\DeliveryStatus;
use App\Enums\ModuleStatus;
use App\Models\ApiClient;
use App\Models\Module;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEvent;
use App\Modules\ModuleHealth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Cleanup after milestone 14, part 6: the health of the active modules in Administration → System status,
 * read only from the webhook outbox and the usage reports.
 */
class ModuleHealthTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'whsec_tajne-tajemstvi-modulu';

    private const TOKEN = 'ctx_zdravi-token-0123456789abcdefghijklmnopqrstuv';

    private User $admin;

    private Module $module;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-19 12:00:00');
        $this->admin = User::factory()->admin()->create();
        $this->module = $this->module('ai-suggest', 'AI návrhy', ['inbox:read', 'usage:write']);
        Sanctum::actingAs($this->admin);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  list<string>  $scopes
     */
    private function module(string $slug, string $name, array $scopes = ['inbox:read'], ModuleStatus $status = ModuleStatus::Active): Module
    {
        $module = (new Module)->forceFill(['slug' => $slug, 'name' => $name, 'status' => $status, 'manifest' => [], 'granted_scopes' => $scopes, 'granted_events' => ['inbox.item_text_ready'],
            'webhook_url' => 'http://modul:heslo@127.0.0.1:9301/webhook?klic=tajny', 'webhook_secret' => self::SECRET, 'activated_at' => '2026-10-01 10:00:00']);
        $module->save();
        (new ApiClient)->forceFill(['module_id' => $module->id, 'name' => $slug, 'token_prefix' => 'ctx_'.substr(md5($slug), 0, 8), 'token_hash' => hash('sha256', self::TOKEN.$slug), 'scopes' => $scopes])->save();

        return $module;
    }

    /**
     * A delivery created $createdAgo seconds ago whose last attempt was $attemptedAgo seconds ago.
     */
    private function delivery(DeliveryStatus $status, int $createdAgo, ?string $error = null, ?int $attemptedAgo = null, ?Module $module = null): WebhookDelivery
    {
        $now = Carbon::now();
        $event = (new WebhookEvent)->forceFill(['uid' => (string) Str::uuid(), 'type' => 'inbox.item_text_ready', 'payload' => ['id' => 1], 'occurred_at' => $now->copy()->subSeconds($createdAgo)]);
        $event->save();
        $delivery = (new WebhookDelivery)->forceFill([
            'module_id' => ($module ?? $this->module)->id, 'webhook_event_id' => $event->id, 'status' => $status,
            'attempts' => $attemptedAgo === null ? 0 : 1, 'last_error' => $error, 'last_status_code' => $error === 'non_2xx' ? 401 : null,
            'delivered_at' => $status === DeliveryStatus::Delivered ? $now->copy()->subSeconds($attemptedAgo ?? $createdAgo) : null,
            'next_attempt_at' => $status === DeliveryStatus::Pending ? $now : null,
        ]);
        $delivery->timestamps = false;
        $delivery->forceFill(['created_at' => $now->copy()->subSeconds($createdAgo), 'updated_at' => $now->copy()->subSeconds($attemptedAgo ?? $createdAgo)])->save();

        return $delivery;
    }

    /**
     * @return array<string, mixed>
     */
    private function health(): array
    {
        return app(ModuleHealth::class)->of($this->module->refresh());
    }

    public function test_a_module_without_events_is_ok_with_a_note(): void
    {
        $health = $this->health();

        $this->assertSame(['ok', 'no_events', null, 0, 0, null], [$health['status'], $health['rule'], $health['advice'], $health['pending'], $health['failed'], $health['last_delivered_at']]);
        $this->assertSame(__('dms.system.modules.rules.no_events'), $health['message']);
        $this->assertSame('Zatím nic nedoručeno.', $health['message']);
    }

    public function test_every_state_with_its_rule_and_advice(): void
    {
        $this->delivery(DeliveryStatus::Delivered, 7200, attemptedAgo: 7190);
        $health = $this->health();
        $this->assertSame(['ok', 'delivering', null], [$health['status'], $health['rule'], $health['advice']]);
        $this->assertEquals(Carbon::now()->subSeconds(7190), $health['last_delivered_at']);

        $this->delivery(DeliveryStatus::Pending, 120, 'connect_failed', 60);
        $health = $this->health();
        $this->assertSame(['warning', 'failed_recently', 1, 0], [$health['status'], $health['rule'], $health['pending'], $health['failed']]);
        $this->assertSame('Modul neodpovídá — běží jeho služba (např. serve) na 127.0.0.1?', $health['advice']);

        foreach (range(1, 4) as $i) {
            $this->delivery(DeliveryStatus::Failed, 3000 + $i, 'non_2xx', 50 + $i);
        }
        $health = $this->health();
        $this->assertSame(['error', 'failed_in_a_row', 1, 4], [$health['status'], $health['rule'], $health['pending'], $health['failed']]);
        $this->assertSame(__('dms.system.modules.rules.failed_in_a_row', ['count' => ModuleHealth::FAILED_IN_A_ROW]), $health['message']);
        $this->assertSame(__('dms.system.modules.advice.rejected', ['host' => '127.0.0.1', 'code' => '401']), $health['advice'], 'The advice follows the most recent failure.');

        $this->delivery(DeliveryStatus::Delivered, 30, attemptedAgo: 20);
        $this->assertSame('warning', $this->health()['status'], 'One success ends the run of failures.');
    }

    public function test_a_waiting_delivery_warns_after_ten_minutes_and_the_scheduler_is_suspected(): void
    {
        $this->delivery(DeliveryStatus::Delivered, 9000, attemptedAgo: 8990);
        $this->delivery(DeliveryStatus::Pending, ModuleHealth::PENDING_AFTER_SECONDS);
        $this->assertSame('ok', $this->health()['status'], 'Exactly ten minutes is not yet late.');

        Carbon::setTestNow(Carbon::now()->addSecond());
        $health = $this->health();
        $this->assertSame(['warning', 'pending_too_long'], [$health['status'], $health['rule']]);
        $this->assertSame(__('dms.system.modules.advice.not_dispatched'), $health['advice']);
        $this->assertSame('Událost čeká na doručení déle než 10 min.', $health['message']);
    }

    public function test_a_failure_warns_for_one_hour(): void
    {
        $this->delivery(DeliveryStatus::Delivered, 9000, attemptedAgo: 8990);
        $this->delivery(DeliveryStatus::Failed, 5000, 'blocked_address', ModuleHealth::FAILED_WITHIN_SECONDS);
        $health = $this->health();
        $this->assertSame(['warning', 'failed_recently'], [$health['status'], $health['rule']]);
        $this->assertSame(__('dms.system.modules.advice.blocked', ['host' => '127.0.0.1']), $health['advice']);

        Carbon::setTestNow(Carbon::now()->addSecond());
        $this->assertSame(['ok', 'delivering', 0, 1], array_values(array_intersect_key($this->health(), array_flip(['status', 'rule', 'pending', 'failed']))));
    }

    public function test_nothing_delivered_for_a_day_while_events_wait_is_an_error(): void
    {
        $this->delivery(DeliveryStatus::Delivered, 200000, attemptedAgo: 199990);
        $this->delivery(DeliveryStatus::Pending, ModuleHealth::NO_SUCCESS_SECONDS - 1, 'timeout', 7200);
        $this->assertSame(['warning', 'pending_too_long'], [$this->health()['status'], $this->health()['rule']]);

        Carbon::setTestNow(Carbon::now()->addSecond());
        $health = $this->health();
        $this->assertSame(['error', 'no_success'], [$health['status'], $health['rule']]);
        $this->assertSame('Za 24 h se nic nedoručilo, ačkoli události čekají.', $health['message']);
        $this->assertSame(__('dms.system.modules.advice.unreachable', ['host' => '127.0.0.1']), $health['advice']);
    }

    public function test_the_status_lists_only_active_modules_for_the_administrator_without_secrets(): void
    {
        $this->module('vypnuty', 'Vypnutý modul', status: ModuleStatus::Inactive);
        $this->module('xss', '<img src=x onerror=alert(1)>');
        DB::table('module_usage')->insert(['module_id' => $this->module->id, 'date' => '2026-10-19', 'provider' => 'anthropic', 'model' => 'claude', 'requests' => 1, 'updated_at' => '2026-10-19 11:30:00']);
        $this->delivery(DeliveryStatus::Pending, 120, 'non_2xx', 60);

        $response = $this->getJson('/api/admin/system-status')->assertOk();
        $modules = (array) $response->json('data.modules');
        $this->assertSame(['<img src=x onerror=alert(1)>', 'AI návrhy'], array_column($modules, 'name'), 'Only active modules, by name.');
        $this->assertSame(['slug', 'name', 'host', 'status', 'rule', 'message', 'advice', 'last_delivered_at', 'pending', 'failed', 'reports_usage', 'last_usage_report_at'], array_keys($modules[1]));
        $this->assertSame(['ai-suggest', '127.0.0.1', 'warning', true, false], [$modules[1]['slug'], $modules[1]['host'], $modules[1]['status'], $modules[1]['reports_usage'], $modules[0]['reports_usage']]);
        $this->assertSame(__('dms.system.modules.advice.rejected', ['host' => '127.0.0.1', 'code' => '401']), $modules[1]['advice']);
        $this->assertStringStartsWith('2026-10-19T11:30:00', (string) $modules[1]['last_usage_report_at']);
        $this->assertNull($modules[0]['last_usage_report_at']);
        foreach ([self::SECRET, self::TOKEN, 'heslo', 'klic=tajny', '/webhook', 'whsec_', 'ctx_'] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $response->getContent());
        }

        $list = $this->getJson('/api/admin/modules')->assertOk()->json('data');
        $health = array_column((array) $list, 'health', 'slug');
        $this->assertSame(['status' => 'warning', 'message' => __('dms.system.modules.rules.failed_recently'), 'advice' => $modules[1]['advice']], $health['ai-suggest']);
        $this->assertNull($health['vypnuty'], 'An inactive module has no delivery state.');

        $page = $this->actingAs($this->admin, 'web')->get('/system')->assertOk();
        $page->assertSee('id="system-modules"', false)->assertSee('x-text="module.name"', false)->assertSee('x-text="module.advice"', false)->assertDontSee('x-html', false)->assertDontSee('<img src=x', false);
        $this->actingAs($this->admin, 'web')->get('/modules')->assertOk()->assertSee('data-module-health', false)->assertDontSee('x-html', false);
    }

    public function test_only_the_administrator_sees_the_health_and_people_never_see_it_in_incoming_items(): void
    {
        $this->delivery(DeliveryStatus::Failed, 120, 'connect_failed', 60);
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/admin/system-status')->assertForbidden();
        $this->getJson('/api/admin/modules')->assertForbidden();
        $this->getJson('/api/me')->assertOk()->assertJsonMissingPath('data.modules');
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', '')->getJson('/api/admin/system-status')->assertUnauthorized();

        $this->actingAs($this->admin, 'web')->get('/inbox')->assertOk()->assertDontSee('system.modules', false)->assertDontSee(__('dms.system.modules.advice.unreachable', ['host' => '127.0.0.1']));
    }
}
