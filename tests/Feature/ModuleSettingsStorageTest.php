<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\Enums\ModuleStatus;
use App\Models\AuditEvent;
use App\Models\Module;
use App\Models\User;
use App\Modules\ModuleSettings;
use App\Modules\SettingsSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ModuleSettingsStorageTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_are_stored_encrypted_and_hidden_from_serialization(): void
    {
        $module = (new Module)->forceFill(['slug' => 'nastaveni', 'name' => 'N', 'status' => ModuleStatus::Inactive, 'manifest' => [], 'settings' => ['api_key' => 'sk-tajny-klic-123', 'model' => 'model-a']]);
        $module->save();

        $raw = (string) DB::table('modules')->where('id', $module->id)->value('settings');
        $this->assertStringNotContainsString('sk-tajny-klic-123', $raw);
        $this->assertStringNotContainsString('model-a', $raw);
        $this->assertSame(['api_key' => 'sk-tajny-klic-123', 'model' => 'model-a'], $module->fresh()?->settings);
        $this->assertArrayNotHasKey('settings', $module->toArray());
    }

    private function aiModule(): Module
    {
        $fields = SettingsSchema::parse([
            ['key' => 'provider', 'label' => 'Poskytovatel', 'type' => 'select', 'required' => true, 'options' => [['value' => 'anthropic', 'label' => 'Anthropic'], ['value' => 'ollama', 'label' => 'Ollama']]],
            ['key' => 'api_key', 'label' => 'API klíč', 'type' => 'secret', 'required' => true, 'show_if' => ['key' => 'provider', 'equals' => 'anthropic']],
            ['key' => 'model', 'label' => 'Model', 'type' => 'select', 'options_from_module' => true],
            ['key' => 'base_url', 'label' => 'Adresa', 'type' => 'url', 'default' => 'http://127.0.0.1:11434'],
            ['key' => 'cloud_ack', 'label' => 'Rozumím', 'type' => 'boolean'],
            ['key' => 'max_chars', 'label' => 'Délka', 'type' => 'number', 'default' => 12000],
        ])['fields'];
        $module = (new Module)->forceFill(['slug' => 'ai-nastaveni', 'name' => 'AI', 'status' => ModuleStatus::Active, 'manifest' => ['settings' => $fields], 'webhook_url' => 'http://127.0.0.1:9301/webhook', 'webhook_secret' => 'whsec_x']);
        $module->save();

        return $module;
    }

    public function test_the_administrator_saves_settings_and_a_secret_is_never_returned_or_audited(): void
    {
        $module = $this->aiModule();
        $this->actingAs(User::factory()->admin()->create(), 'sanctum');
        $uri = '/api/admin/modules/ai-nastaveni/settings';

        $this->getJson($uri)->assertOk()->assertJsonPath('data.values.api_key', ['is_set' => false])->assertJsonPath('data.values.base_url', 'http://127.0.0.1:11434')->assertJsonCount(6, 'data.fields');

        $response = $this->putJson($uri, ['values' => ['provider' => 'anthropic', 'api_key' => 'sk-ant-tajny-klic', 'model' => 'claude-opus-5-5', 'cloud_ack' => true, 'max_chars' => '8000'], 'acknowledge' => true])->assertOk()
            ->assertJsonPath('data.values.api_key', ['is_set' => true])->assertJsonPath('data.values.max_chars', 8000)->assertJsonPath('data.changed', ['provider', 'api_key', 'model', 'cloud_ack', 'max_chars']);
        $this->assertStringNotContainsString('sk-ant-tajny-klic', (string) $response->getContent());
        $this->assertSame('sk-ant-tajny-klic', $module->fresh()?->settings['api_key'] ?? null);
        $audit = AuditEvent::query()->where('event', AuditEventType::ModuleSettingsUpdated->value)->sole();
        $this->assertSame(['module' => 'ai-nastaveni', 'changed' => ['provider', 'api_key', 'model', 'cloud_ack', 'max_chars'], 'values' => [
            'provider' => ['from' => null, 'to' => 'anthropic'], 'model' => ['from' => null, 'to' => 'claude-opus-5-5'], 'cloud_ack' => ['from' => null, 'to' => true], 'max_chars' => ['from' => null, 'to' => 8000],
        ], 'secrets' => ['api_key' => 'set']], $audit->context, 'Plain values old → new; a secret only as set / changed / removed.');
        $this->assertStringNotContainsString('sk-ant', (string) json_encode(AuditEvent::query()->get()->toArray()));

        $this->putJson($uri, ['values' => ['provider' => 'anthropic', 'model' => 'claude-opus-5-5', 'cloud_ack' => true, 'max_chars' => 8000]])->assertOk()->assertJsonPath('data.changed', []);
        $this->assertSame('sk-ant-tajny-klic', $module->fresh()?->settings['api_key'] ?? null, 'An empty secret field keeps the stored key.');
        $this->assertSame(1, AuditEvent::query()->where('event', AuditEventType::ModuleSettingsUpdated->value)->count(), 'Nothing changed, nothing audited.');

        $this->putJson($uri, ['values' => ['provider' => 'anthropic', 'model' => 'claude-opus-5-5', 'cloud_ack' => true, 'max_chars' => 8000, 'api_key' => 'sk-ant-druhy-klic']])->assertOk()->assertJsonPath('data.changed', ['api_key']);
        $this->assertSame(['api_key' => 'changed'], AuditEvent::query()->where('event', AuditEventType::ModuleSettingsUpdated->value)->latest('id')->firstOrFail()->context['secrets'] ?? null);
        $this->putJson($uri, ['values' => ['provider' => 'ollama'], 'clear' => ['api_key']])->assertOk()->assertJsonPath('data.values.api_key', ['is_set' => false]);
        $last = AuditEvent::query()->where('event', AuditEventType::ModuleSettingsUpdated->value)->latest('id')->firstOrFail()->context;
        $this->assertSame([['from' => 'anthropic', 'to' => 'ollama'], 'removed'], [$last['values']['provider'] ?? null, $last['secrets']['api_key'] ?? null]);
        $this->assertStringNotContainsString('sk-ant', (string) json_encode(AuditEvent::query()->get()->toArray()), 'No secret in any audit record.');
        $this->assertArrayNotHasKey('api_key', (array) $module->fresh()->settings);
        $this->get('/modules')->assertOk()->assertDontSee('sk-ant-tajny-klic')
            ->assertSee(":autocomplete=\"field.type === 'secret' ? 'new-password' : 'off'\"", false)->assertDontSee('autocomplete="off"', false);
    }

    public function test_values_are_validated_by_the_schema_and_only_administrators_may_touch_them(): void
    {
        $this->aiModule();
        $uri = '/api/admin/modules/ai-nastaveni/settings';
        $this->actingAs(User::factory()->create(), 'sanctum')->getJson($uri)->assertForbidden();
        $this->putJson($uri, ['values' => ['provider' => 'ollama']])->assertForbidden();

        $this->actingAs(User::factory()->admin()->create(), 'sanctum');
        $this->putJson($uri, ['values' => []])->assertUnprocessable()->assertJsonValidationErrors(['values.provider']);
        $this->putJson($uri, ['values' => ['provider' => 'anthropic']])->assertUnprocessable()->assertJsonValidationErrors(['values.api_key']);
        $this->putJson($uri, ['values' => ['provider' => 'openai', 'base_url' => 'ftp://x', 'max_chars' => 'mnoho', 'cloud_ack' => 'ano', 'model' => str_repeat('m', 201)]])->assertUnprocessable()
            ->assertJsonValidationErrors(['values.provider', 'values.base_url', 'values.max_chars', 'values.cloud_ack', 'values.model']);
        $this->putJson($uri, ['values' => ['provider' => 'ollama', 'api_key' => str_repeat('k', 501)], 'acknowledge' => true])->assertUnprocessable()->assertJsonValidationErrors(['values.api_key']);
        $this->putJson($uri, ['values' => ['provider' => 'ollama', 'unknown' => 'x']])->assertOk()->assertJsonMissingPath('data.values.unknown');
        $this->putJson($uri, ['values' => ['api_key' => 'sk-jen-karta', 'provider' => 'nesmysl'], 'only' => ['api_key']])->assertOk()->assertJsonPath('data.changed', ['api_key'])->assertJsonPath('data.values.provider', 'ollama');
        $this->putJson($uri, ['values' => ['base_url' => 'ftp://x'], 'only' => ['base_url']])->assertUnprocessable()->assertJsonValidationErrors(['values.base_url'])->assertJsonMissingValidationErrors(['values.provider']);
        $this->assertNull(Module::query()->where('slug', 'ai-nastaveni')->sole()->settings['unknown'] ?? null);
    }

    private function rangeModule(?int $stored = null, bool $locked = false): Module
    {
        $fields = SettingsSchema::parse([
            ['key' => 'model', 'label' => 'Model', 'type' => 'text', 'min' => 5],
            ['key' => 'max_chars', 'label' => 'Délka textu', 'type' => 'number', 'min' => 2000, 'max' => 100000],
        ])['fields'];
        $module = (new Module)->forceFill(['slug' => 'ai-meze', 'name' => 'AI', 'status' => ModuleStatus::Active, 'manifest' => ['settings' => $fields], 'webhook_url' => 'http://127.0.0.1:9301/webhook', 'webhook_secret' => 'whsec_x',
            'settings' => array_filter(['model' => 'model-a', 'max_chars' => $stored], fn ($value) => $value !== null)]);
        $module->save();
        if ($locked) {
            ModuleSettings::rememberOverridden($module, ['max_chars']);
        }

        return $module;
    }

    public function test_a_number_outside_its_range_is_refused_at_the_field_in_the_language_of_the_administrator(): void
    {
        $module = $this->rangeModule();
        $uri = '/api/admin/modules/ai-meze/settings';
        $this->actingAs(User::factory()->admin()->create(), 'sanctum');

        $this->getJson($uri)->assertOk()->assertJsonPath('data.fields.1.min', 2000)->assertJsonPath('data.fields.1.max', 100000)
            ->assertJsonPath('data.fields.0.min', null)->assertJsonPath('data.fields.0.max', null);
        $this->get('/modules')->assertOk()->assertSee(':min="field.min" :max="field.max"', false);

        foreach (['1999', '100001', '0', -5, 999999999999] as $outside) {
            $this->putJson($uri, ['values' => ['model' => 'model-a', 'max_chars' => $outside]])->assertUnprocessable()
                ->assertJsonPath('errors', ['values.max_chars' => ['Zadejte celé číslo od 2 000 do 100 000.']]);
        }
        $this->assertSame(['model' => 'model-a'], $module->refresh()->settings, 'Nothing is saved.');
        $this->putJson($uri, ['values' => ['model' => 'model-a', 'max_chars' => '2000']])->assertOk()->assertJsonPath('data.values.max_chars', 2000);
        $this->putJson($uri, ['values' => ['model' => 'model-a', 'max_chars' => 100000]])->assertOk()->assertJsonPath('data.values.max_chars', 100000);
        $this->putJson($uri, ['values' => ['model' => 'model-a', 'max_chars' => '']])->assertOk()->assertJsonPath('data.changed', ['max_chars'])->assertJsonPath('data.values.max_chars', null);
        $this->assertSame(['model' => 'model-a'], $module->refresh()->settings, 'An empty field is valid and leaves the choice to the module.');

        $this->actingAs(User::factory()->admin()->create(['locale' => 'en']), 'sanctum');
        $this->putJson($uri, ['values' => ['model' => 'model-a', 'max_chars' => '500']])->assertUnprocessable()
            ->assertJsonPath('errors', ['values.max_chars' => ['Enter a whole number from 2,000 to 100,000.']]);
        $this->putJson($uri, ['values' => ['model' => 'model-a', 'max_chars' => null]])->assertOk()->assertJsonPath('data.changed', []);
    }

    public function test_an_older_stored_value_outside_the_range_does_not_block_saving_the_other_fields(): void
    {
        $module = $this->rangeModule(stored: 0);
        $uri = '/api/admin/modules/ai-meze/settings';
        $this->actingAs(User::factory()->admin()->create(), 'sanctum');

        $this->getJson($uri)->assertOk()->assertJsonPath('data.values.max_chars', 0);
        $this->putJson($uri, ['values' => ['model' => 'model-b', 'max_chars' => '0']])->assertOk()->assertJsonPath('data.changed', ['model']);
        $this->assertSame(['model' => 'model-b', 'max_chars' => 0], $module->refresh()->settings, 'The unchanged older value stays; the module clamps it.');
        $this->putJson($uri, ['values' => ['model' => 'model-b', 'max_chars' => '1']])->assertUnprocessable()
            ->assertJsonPath('errors', ['values.max_chars' => ['Zadejte celé číslo od 2 000 do 100 000.']]);
        $this->putJson($uri, ['values' => ['model' => 'model-b', 'max_chars' => '30000']])->assertOk()->assertJsonPath('data.changed', ['max_chars']);
        $this->putJson($uri, ['values' => ['model' => 'model-b', 'max_chars' => '0']])->assertUnprocessable()->assertJsonValidationErrors(['values.max_chars']);
        $this->assertSame(['model' => 'model-b', 'max_chars' => 30000], $module->refresh()->settings, 'Once changed, the older value is a change like any other.');
    }

    public function test_a_locked_number_reports_a_value_outside_the_range_as_ignored_even_with_nothing_stored(): void
    {
        $module = $this->rangeModule(locked: true);
        $uri = '/api/admin/modules/ai-meze/settings';
        $this->actingAs(User::factory()->admin()->create(), 'sanctum');

        $this->putJson($uri, ['values' => ['model' => 'model-a', 'max_chars' => '100']])->assertOk()->assertJsonPath('data.ignored', ['max_chars'])->assertJsonPath('data.changed', []);
        $this->putJson($uri, ['values' => ['model' => 'model-a', 'max_chars' => '30000']])->assertOk()->assertJsonPath('data.ignored', ['max_chars']);
        $this->putJson($uri, ['values' => ['model' => 'model-a', 'max_chars' => '']])->assertOk()->assertJsonPath('data.ignored', []);
        $this->assertSame(['model' => 'model-a'], $module->refresh()->settings);

        $module->forceFill(['settings' => ['model' => 'model-a', 'max_chars' => 7777]])->save();
        $this->putJson($uri, ['values' => ['model' => 'model-a', 'max_chars' => '100']])->assertOk()->assertJsonPath('data.ignored', ['max_chars']);
        $module->forceFill(['settings' => ['model' => 'model-a', 'max_chars' => 0]])->save();
        $this->putJson($uri, ['values' => ['model' => 'model-a', 'max_chars' => '0']])->assertOk()->assertJsonPath('data.ignored', [])->assertJsonPath('data.changed', []);
        $this->putJson($uri, ['values' => ['model' => 'model-a', 'max_chars' => '100']])->assertOk()->assertJsonPath('data.ignored', ['max_chars']);
        $this->assertSame(['model' => 'model-a', 'max_chars' => 0], $module->refresh()->settings, 'A locked field is never changed from the administration.');
    }

    public function test_a_question_to_the_module_never_carries_a_value_outside_the_range(): void
    {
        $settings = $this->app->make(ModuleSettings::class);
        $module = $this->rangeModule(stored: 7777);

        $this->assertSame(['model' => 'model-a', 'max_chars' => 7777], $settings->draft($module, ['max_chars' => '500']), 'The stored value stays.');
        $this->assertSame(['model' => 'model-a', 'max_chars' => 30000], $settings->draft($module, ['max_chars' => '30000']));
        $this->assertSame(['model' => 'model-a', 'max_chars' => null], $settings->draft($module, ['max_chars' => '']));
        $module->forceFill(['settings' => ['model' => 'model-a']])->save();
        $this->assertSame(['model' => 'model-a', 'max_chars' => null], $settings->draft($module, ['max_chars' => '100001']));
    }
}
