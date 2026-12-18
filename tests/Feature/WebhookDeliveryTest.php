<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\Enums\DeliveryStatus;
use App\Enums\ModuleStatus;
use App\Models\ApiClient;
use App\Models\AuditEvent;
use App\Models\Department;
use App\Models\Module;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEvent;
use App\Modules\ModuleActivation;
use App\Webhooks\WebhookDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsDocuments;
use Tests\TestCase;

class WebhookDeliveryTest extends TestCase
{
    use BuildsDocuments, RefreshDatabase;

    private const SECRET = 'whsec_testovaci-tajemstvi';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['contexico.modules.enabled' => true, 'contexico.modules.allow_private_network' => false, 'contexico.modules.webhook_backoff_seconds' => [60, 300]]);
        $this->user = User::factory()->create();
    }

    /**
     * @param  list<string>  $events
     */
    private function module(string $slug, array $events, string $url = 'http://93.184.216.34/hook', ?string $token = null): Module
    {
        $module = (new Module)->forceFill(['slug' => $slug, 'name' => ucfirst($slug), 'status' => ModuleStatus::Active, 'manifest' => [], 'granted_scopes' => ['documents:read', 'documents:create'], 'granted_events' => $events, 'webhook_url' => $url, 'webhook_secret' => self::SECRET]);
        $module->save();

        if ($token !== null) {
            (new ApiClient)->forceFill(['module_id' => $module->id, 'name' => $slug, 'token_prefix' => substr($token, 0, 12), 'token_hash' => hash('sha256', $token), 'scopes' => ['documents:create']])->save();
        }

        return $module;
    }

    private function createDocumentAsUser(): int
    {
        Sanctum::actingAs($this->user);

        return (int) $this->postJson('/api/documents', $this->documentPayload($this->makeType(), Department::factory()->create()))->assertCreated()->json('data.id');
    }

    public function test_an_approved_event_becomes_a_pending_delivery_with_only_identifiers(): void
    {
        $subscriber = $this->module('odberatel', ['document.created']);
        $this->module('jiny', ['document.approved']);

        $id = $this->createDocumentAsUser();

        $event = WebhookEvent::query()->sole();
        $this->assertSame('document.created', $event->type);
        $this->assertSame(['type' => 'document', 'id' => $id], $event->payload['subject']);
        $this->assertSame(['document_id' => $id], $event->payload['data']);
        $this->assertSame(['id', 'type', 'api_version', 'occurred_at', 'subject', 'data'], array_keys($event->payload));
        $this->assertSame([$subscriber->id], WebhookDelivery::query()->pluck('module_id')->all(), 'Only modules with the approved event.');
        $this->assertSame(DeliveryStatus::Pending, WebhookDelivery::query()->sole()->status);
    }

    public function test_no_event_without_the_change_and_none_when_modules_are_off(): void
    {
        $this->module('odberatel', ['document.created']);
        Sanctum::actingAs($this->user);
        $this->postJson('/api/documents', ['name' => ''])->assertStatus(422);
        $this->assertSame(0, WebhookEvent::query()->count());

        config(['contexico.modules.enabled' => false]);
        $this->createDocumentAsUser();
        $this->assertDatabaseCount('webhook_events', 0);
    }

    public function test_an_event_caused_by_a_module_is_not_delivered_back_to_it(): void
    {
        $author = $this->module('autor', ['document.created'], token: 'ctx_autor-modulu-0123456789abcdefghijklmnopqrstuv');
        $other = $this->module('jiny', ['document.created']);
        $type = $this->makeType();

        $this->withHeader('Authorization', 'Bearer ctx_autor-modulu-0123456789abcdefghijklmnopqrstuv')
            ->postJson('/api/ext/v1/documents', [...$this->documentPayload($type, Department::factory()->create()), 'on_behalf_of_user_id' => $this->user->id])->assertCreated();

        $this->assertSame([$other->id], WebhookDelivery::query()->pluck('module_id')->all());
        $this->assertNotContains($author->id, WebhookDelivery::query()->pluck('module_id')->all());
    }

    public function test_delivery_is_signed_and_marked_delivered(): void
    {
        $this->module('odberatel', ['document.created']);
        Carbon::setTestNow('2026-10-15 10:00:00');
        $this->createDocumentAsUser();
        Http::fake(['*' => Http::response('ignored body', 204)]);

        $this->assertSame(1, app(WebhookDispatcher::class)->dispatchDue());

        Http::assertSent(function (HttpRequest $request) {
            $body = $request->body();

            return $request->url() === 'http://93.184.216.34/hook' && $request->method() === 'POST'
                && $request->header('X-Contexico-Event')[0] === 'document.created'
                && $request->header('User-Agent')[0] === 'Contexico-Webhook/'.config('contexico.version')
                && $request->header('X-Contexico-Signature')[0] === 't=1792058400,v1='.hash_hmac('sha256', '1792058400.'.$body, self::SECRET)
                && json_decode($body, true)['type'] === 'document.created';
        });
        $delivery = WebhookDelivery::query()->sole();
        $this->assertSame([DeliveryStatus::Delivered, 1, 204], [$delivery->status, $delivery->attempts, $delivery->last_status_code]);
        Carbon::setTestNow();
    }

    public function test_signature_test_vector(): void
    {
        $this->assertSame('t=1700000000,v1=c89214b5b5da833daed6f0b8c5bb6bd58cea9022bd80ccc78230f3942d632925', WebhookDispatcher::signature('whsec_test', 1700000000, '{"id":"evt_1"}'), 'Fixed vector published in docs/modules.md.');
    }

    public function test_failures_are_retried_with_backoff_then_failed_and_audited(): void
    {
        $module = $this->module('odberatel', ['document.created']);
        Carbon::setTestNow('2026-10-15 10:00:00');
        $this->createDocumentAsUser();
        Http::fake(['*' => Http::response('', 500)]);
        $dispatcher = app(WebhookDispatcher::class);

        $dispatcher->dispatchDue();
        $delivery = WebhookDelivery::query()->sole();
        $this->assertSame([DeliveryStatus::Pending, 1, 500, 'non_2xx', '2026-10-15 10:01:00'], [$delivery->status, $delivery->attempts, $delivery->last_status_code, $delivery->last_error, $delivery->next_attempt_at?->format('Y-m-d H:i:s')]);
        $this->assertSame(0, $dispatcher->dispatchDue(), 'Not before the next attempt time.');

        Carbon::setTestNow('2026-10-15 10:01:00');
        $dispatcher->dispatchDue();
        Carbon::setTestNow('2026-10-15 10:06:00');
        $dispatcher->dispatchDue();

        $delivery->refresh();
        $this->assertSame([DeliveryStatus::Failed, 3, null], [$delivery->status, $delivery->attempts, $delivery->next_attempt_at]);
        $failed = AuditEvent::query()->where('event', AuditEventType::WebhookDeliveryFailed->value)->sole();
        $this->assertSame(['module' => 'odberatel', 'delivery_id' => $delivery->id, 'type' => 'document.created', 'error' => 'non_2xx', 'attempts' => 3], array_diff_key($failed->context, ['event' => 1]));
        $this->assertSame($module->id, $failed->subject_id);
        Carbon::setTestNow();
    }

    public function test_private_targets_and_redirects_are_refused(): void
    {
        $this->module('lokalni', ['document.created'], 'http://127.0.0.1:9201/hook');
        $this->module('presmerovani', ['document.created'], 'http://93.184.216.34/redirect');
        $this->createDocumentAsUser();
        Http::fake(['93.184.216.34/redirect' => Http::response('', 302, ['Location' => 'http://127.0.0.1/'])]);

        app(WebhookDispatcher::class)->dispatchDue();

        $errors = WebhookDelivery::query()->with('module')->get()->mapWithKeys(fn (WebhookDelivery $d) => [$d->module->slug => $d->last_error])->all();
        $this->assertSame(['lokalni' => 'blocked_address', 'presmerovani' => 'non_2xx'], $errors);
        Http::assertSentCount(1);

        config(['contexico.modules.allow_private_network' => true]);
        Http::fake(['127.0.0.1:9201/*' => Http::response('', 200)]);
        WebhookDelivery::query()->update(['next_attempt_at' => Carbon::now()]);
        app(WebhookDispatcher::class)->dispatchDue();
        $this->assertSame(DeliveryStatus::Delivered, WebhookDelivery::query()->whereHas('module', fn ($q) => $q->where('slug', 'lokalni'))->sole()->status);
    }

    public function test_deactivation_cancels_pending_deliveries(): void
    {
        $module = $this->module('odberatel', ['document.created'], token: 'ctx_odberatel-0123456789abcdefghijklmnopqrstuvwxyz');
        $this->createDocumentAsUser();

        app(ModuleActivation::class)->deactivate(Request::create('/'), $module);

        $this->assertSame(DeliveryStatus::Cancelled, WebhookDelivery::query()->sole()->status);
        Http::fake();
        $this->assertSame(0, app(WebhookDispatcher::class)->dispatchDue());
        Http::assertNothingSent();
    }

    public function test_old_finished_deliveries_are_pruned_and_commands_are_scheduled(): void
    {
        $this->module('odberatel', ['document.created']);
        $this->createDocumentAsUser();
        WebhookDelivery::query()->update(['status' => DeliveryStatus::Delivered->value, 'updated_at' => Carbon::now()->subDays(40)]);
        WebhookEvent::query()->update(['occurred_at' => Carbon::now()->subDays(40)]);

        Artisan::call('contexico:webhooks-prune');

        $this->assertSame([0, 0], [WebhookDelivery::query()->count(), WebhookEvent::query()->count()]);
        $schedule = (string) file_get_contents(base_path('routes/console.php'));
        $this->assertStringContainsString("Schedule::command('contexico:webhooks-dispatch')->everyMinute()", $schedule);
        $this->assertStringContainsString("Schedule::command('contexico:webhooks-prune')->daily()", $schedule);
    }

    public function test_the_administration_shows_the_delivery_summary_and_log(): void
    {
        $this->module('odberatel', ['document.created']);
        Carbon::setTestNow('2026-10-15 10:00:00');
        $this->createDocumentAsUser();
        $this->createDocumentAsUser();
        Http::fake(['*' => Http::response('', 204)]);
        app(WebhookDispatcher::class)->dispatchDue();
        WebhookDelivery::query()->orderByDesc('id')->first()?->forceFill(['status' => DeliveryStatus::Failed, 'delivered_at' => null, 'last_error' => 'timeout'])->save();
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson('/api/admin/modules')->assertOk()
            ->assertJsonPath('data.0.deliveries.failed', 1)
            ->assertJsonPath('data.0.deliveries.last_delivered_at', '2026-10-15T10:00:00.000000Z');
        $this->getJson('/api/admin/modules/odberatel')->assertOk()->assertJsonPath('data.deliveries.failed', 1);

        $log = $this->getJson('/api/admin/modules/odberatel/deliveries')->assertOk()->json('data');
        $this->assertSame(['failed', 'delivered'], array_column($log, 'status'), 'Newest first.');
        $this->assertSame(['document.created', 'timeout', 1], [$log[0]['event']['type'], $log[0]['last_error'], $log[0]['attempts']]);
        $this->assertSame(['id', 'event', 'status', 'attempts', 'last_status_code', 'last_error', 'next_attempt_at', 'delivered_at', 'created_at'], array_keys($log[0]));
        Carbon::setTestNow();
    }
}
