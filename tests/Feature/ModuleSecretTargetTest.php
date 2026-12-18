<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\Enums\ModuleStatus;
use App\Models\ApiClient;
use App\Models\AuditEvent;
use App\Models\Module;
use App\Models\User;
use App\Modules\ModuleSettings;
use App\Modules\SettingsSchema;
use App\Webhooks\AddressGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Milestone 13, parts A and B: the administrator always sees who gets a key and where; a key needs a
 * confirmation of the module's address; a new address blocks the stored keys; no key goes to a remote module
 * over http; fields the module overrides in its .env are not changed from the administration.
 */
class ModuleSecretTargetTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'ctx_cil-klice-0123456789abcdefghijklmnopqrstuvwxyz';

    protected function setUp(): void
    {
        parent::setUp();
        config(['contexico.modules.enabled' => true, 'contexico.modules.allow_private_network' => true]);
        $this->app->instance(AddressGuard::class, new AddressGuard(fn (string $host) => $host === 'ai.example.org' ? ['93.184.216.34'] : []));
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function module(string $url = 'http://127.0.0.1:9301/webhook', array $settings = [], ?string $ack = null): Module
    {
        $groups = SettingsSchema::parseGroups([['key' => 'anthropic', 'label' => 'Anthropic', 'connection' => true]])['groups'];
        $fields = SettingsSchema::parse([
            ['key' => 'anthropic_api_key', 'label' => 'API klíč', 'type' => 'secret', 'group' => 'anthropic'],
            ['key' => 'model', 'label' => 'Model', 'type' => 'select', 'required' => true, 'options_from_module' => true],
            ['key' => 'max_chars', 'label' => 'Délka', 'type' => 'number'],
        ], ['anthropic'])['fields'];
        $module = (new Module)->forceFill(['slug' => 'cil-klice', 'name' => 'Cíl klíče', 'version' => '2.1.0', 'status' => ModuleStatus::Active, 'manifest' => ['settings' => $fields, 'setting_groups' => $groups],
            'webhook_url' => $url, 'webhook_secret' => 'whsec_x', 'settings' => $settings, 'secrets_ack_origin' => $ack]);
        $module->save();
        (new ApiClient)->forceFill(['module_id' => $module->id, 'name' => 'cil', 'token_prefix' => 'ctx_cil-klic', 'token_hash' => hash('sha256', self::TOKEN), 'scopes' => []])->save();

        return $module;
    }

    public function test_the_target_of_a_key_comes_from_the_stored_address_and_remote_modules_are_marked(): void
    {
        $module = $this->module();
        $this->actingAs(User::factory()->admin()->create(), 'sanctum');

        $this->getJson('/api/admin/modules/cil-klice/settings')->assertOk()
            ->assertJsonPath('data.target', ['name' => 'Cíl klíče', 'version' => '2.1.0', 'host' => '127.0.0.1:9301', 'remote' => false, 'https' => false])
            ->assertJsonPath('data.acknowledged', false)->assertJsonPath('data.secrets_blocked', false);

        $module->forceFill(['manifest' => [...(array) $module->manifest, 'webhook_url' => 'http://jinde.example/hook'], 'webhook_url' => 'https://ai.example.org/modul/hook'])->save();
        $this->getJson('/api/admin/modules/cil-klice/settings')->assertOk()->assertJsonPath('data.target.host', 'ai.example.org')->assertJsonPath('data.target.remote', true)->assertJsonPath('data.target.https', true);
        $module->forceFill(['webhook_url' => null])->save();
        $this->getJson('/api/admin/modules/cil-klice/settings')->assertOk()->assertJsonPath('data.target.host', null);
    }

    public function test_the_first_key_needs_a_confirmation_which_is_audited_without_the_value(): void
    {
        $module = $this->module();
        $this->actingAs(User::factory()->admin()->create(), 'sanctum');
        $uri = '/api/admin/modules/cil-klice/settings';

        $this->putJson($uri, ['values' => ['anthropic_api_key' => 'sk-prvni-klic'], 'only' => ['anthropic_api_key']])->assertUnprocessable()
            ->assertJsonValidationErrors(['acknowledge' => 'Potvrďte, že klíč poskytovatele dostane modul Cíl klíče na adrese 127.0.0.1:9301.']);
        $this->assertNull($module->fresh()?->settings['anthropic_api_key'] ?? null);

        $this->putJson($uri, ['values' => ['anthropic_api_key' => 'sk-prvni-klic'], 'only' => ['anthropic_api_key'], 'acknowledge' => true])->assertOk()->assertJsonPath('data.acknowledged', true);
        $ack = AuditEvent::query()->where('event', AuditEventType::ModuleSecretAcknowledged->value)->sole();
        $this->assertSame(['module' => 'cil-klice', 'host' => 'http://127.0.0.1:9301'], $ack->context);
        $this->assertNotNull($ack->actor_id);
        $this->assertStringNotContainsString('sk-prvni', (string) json_encode(AuditEvent::query()->get()->toArray()));

        $this->putJson($uri, ['values' => ['anthropic_api_key' => 'sk-druhy-klic'], 'only' => ['anthropic_api_key']])->assertOk();
        $this->assertSame(1, AuditEvent::query()->where('event', AuditEventType::ModuleSecretAcknowledged->value)->count(), 'Confirmed once per address.');

        $module->forceFill(['webhook_url' => null])->save();
        $this->putJson($uri, ['values' => ['anthropic_api_key' => 'sk-treti'], 'only' => ['anthropic_api_key'], 'acknowledge' => true])->assertUnprocessable()
            ->assertJsonValidationErrors(['acknowledge' => __('dms.modules.secret_needs_active')]);
    }

    public function test_a_new_address_blocks_the_stored_keys_until_it_is_confirmed_again(): void
    {
        $module = $this->module(settings: ['anthropic_api_key' => 'sk-ulozeny'], ack: 'http://127.0.0.1:9301');
        $ext = fn () => $this->withHeader('Authorization', 'Bearer '.self::TOKEN)->getJson('/api/ext/v1/settings')->assertOk();
        $ext()->assertJsonPath('data.values.anthropic_api_key', 'sk-ulozeny')->assertJsonPath('data.secrets_blocked', false);

        $module->forceFill(['webhook_url' => 'http://127.0.0.1:9400/webhook'])->save();
        $this->app['auth']->forgetGuards();
        $ext()->assertJsonPath('data.values.anthropic_api_key', null)->assertJsonPath('data.secrets_blocked', true);
        $this->assertSame([], array_filter($this->app->make(ModuleSettings::class)->draft($module->fresh() ?? $module, []), fn ($value) => $value === 'sk-ulozeny'), 'Not in questions to the module either.');

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', '')->actingAs(User::factory()->admin()->create(), 'sanctum');
        $this->getJson('/api/admin/modules/cil-klice/settings')->assertJsonPath('data.secrets_blocked', true);
        $this->putJson('/api/admin/modules/cil-klice/settings', ['values' => [], 'only' => [], 'acknowledge' => true])->assertOk()->assertJsonPath('data.secrets_blocked', false);
        $this->assertSame('http://127.0.0.1:9400', AuditEvent::query()->where('event', AuditEventType::ModuleSecretAcknowledged->value)->sole()->context['host'] ?? null);
        $this->app['auth']->forgetGuards();
        $ext()->assertJsonPath('data.values.anthropic_api_key', 'sk-ulozeny');
    }

    public function test_no_key_goes_to_a_remote_module_over_http_but_a_local_one_is_unchanged(): void
    {
        $this->module('http://ai.example.org:9301/webhook', ['anthropic_api_key' => 'sk-ulozeny'], 'http://ai.example.org:9301');
        $this->actingAs(User::factory()->admin()->create(), 'sanctum');

        $this->postJson('/api/admin/modules/cil-klice/settings/check', ['group' => 'anthropic'])->assertStatus(422)->assertJsonPath('error.code', 'insecure_remote');
        $this->postJson('/api/admin/modules/cil-klice/settings/options', ['field' => 'model', 'values' => ['anthropic_api_key' => 'sk-novy']])->assertStatus(422)->assertJsonPath('error.code', 'insecure_remote');
        $this->getJson('/api/admin/modules/cil-klice/settings')->assertJsonPath('data.target.remote', true)->assertJsonPath('data.target.https', false);

        Module::query()->where('slug', 'cil-klice')->update(['settings' => null, 'webhook_url' => 'http://neznamy.example:9301/webhook']);
        $this->postJson('/api/admin/modules/cil-klice/settings/check', ['group' => 'anthropic'])->assertOk()->assertJsonPath('data.status', 'unreachable')
            ->assertJsonPath('data.checks.0', ['status' => 'warn', 'message' => __('dms.modules.client_errors.connect_failed')])->assertJsonPath('data.overridden', null);
    }

    public function test_fields_the_module_overrides_are_left_alone_with_a_warning(): void
    {
        $module = $this->module(settings: ['model' => 'z-administrace', 'max_chars' => 5000]);
        ModuleSettings::rememberOverridden($module, ['model', 'neznamy-klic', 3]);
        $this->assertSame(['model'], ModuleSettings::overridden($module->fresh() ?? $module));
        $this->actingAs(User::factory()->admin()->create(), 'sanctum');

        $this->getJson('/api/admin/modules/cil-klice/settings')->assertOk()->assertJsonPath('data.values.model', null)->assertJsonPath('data.values.max_chars', 5000)
            ->assertJsonPath('data.overridden', ['model']);
        $response = $this->putJson('/api/admin/modules/cil-klice/settings', ['values' => ['model' => 'jiny', 'max_chars' => 6000]])->assertOk()
            ->assertJsonPath('data.changed', ['max_chars'])->assertJsonPath('data.ignored', ['model'])->assertJsonPath('data.warning', __('dms.modules.overridden_ignored', ['keys' => 'model']))
            ->assertJsonPath('data.overridden', ['model'])->assertJsonPath('data.values.model', null);
        $this->assertStringNotContainsString('z-administrace', (string) $response->getContent(), 'The value of an overridden field is not shown anywhere.');
        $this->assertSame('z-administrace', $module->fresh()?->settings['model'] ?? null);
        $this->putJson('/api/admin/modules/cil-klice/settings', ['values' => ['max_chars' => 6000]])->assertOk()->assertJsonPath('data.ignored', [])->assertJsonPath('data.warning', null);
        $module->forceFill(['settings' => ['max_chars' => 1]])->save();
        $this->putJson('/api/admin/modules/cil-klice/settings', ['values' => ['max_chars' => 2]])->assertOk()->assertJsonPath('data.changed', ['max_chars']);
    }

    public function test_saving_keys_and_checking_connectors_use_the_strict_secrets_limit(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())->keyBy(fn ($route) => implode('|', $route->methods()).' '.$route->uri());
        foreach (['PUT api/admin/modules/{module}/settings', 'POST api/admin/modules/{module}/settings/check'] as $key) {
            $route = $routes->get($key);
            $this->assertInstanceOf(\Illuminate\Routing\Route::class, $route, $key);
            $this->assertContains('throttle:user-secrets', $route->gatherMiddleware(), $key);
        }
        $this->assertSame(10, config('contexico.users.secrets_per_minute'), 'Production default stays 10; only the scenario dev instance raises it.');

        $this->module();
        $this->actingAs(User::factory()->admin()->create(), 'sanctum');
        for ($i = 0; $i < 10; $i++) {
            $this->putJson('/api/admin/modules/cil-klice/settings', ['values' => ['max_chars' => $i], 'only' => ['max_chars']])->assertOk();
        }
        $this->putJson('/api/admin/modules/cil-klice/settings', ['values' => ['max_chars' => 11], 'only' => ['max_chars']])->assertStatus(429);
    }

    public function test_the_activation_dialog_shows_the_stated_origin_or_says_it_cannot_be_verified(): void
    {
        $page = $this->actingAs(User::factory()->admin()->create(), 'web')->get('/modules')->assertOk();
        $page->assertSee('id="module-activate-origin"', false)->assertSee(__('dms.modules.origin_unverified'))->assertSee(__('dms.modules.origin_author'));
    }
}
