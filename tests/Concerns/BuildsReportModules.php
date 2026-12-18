<?php

namespace Tests\Concerns;

use App\Enums\ModuleStatus;
use App\Models\Module;
use App\Modules\SettingsSchema;
use App\Webhooks\ModuleClient;
use Tests\Fakes\FakeReportsModuleClient;

/**
 * An active module offering reports (milestone 20) and a scripted module client in place of the real one; the module
 * itself (part B) answers in its own tests.
 */
trait BuildsReportModules
{
    protected FakeReportsModuleClient $module;

    protected function fakeReportsModule(): FakeReportsModuleClient
    {
        config(['contexico.modules.enabled' => true]);
        $this->module = new FakeReportsModuleClient;
        $this->app->instance(ModuleClient::class, $this->module);

        return $this->module;
    }

    /**
     * @param  array<string, mixed>  $settings  stored values
     */
    protected function reportsModule(string $slug = 'reporty-test', string $name = 'Reporty', array $settings = []): Module
    {
        $fields = SettingsSchema::parse([
            ['key' => 'timezone', 'label' => 'Časové pásmo', 'type' => 'text', 'default' => 'Europe/Prague'],
            ['key' => 'approvals_report', 'label' => 'Report Kdo kolik schválil', 'type' => 'boolean', 'default' => true],
            ['key' => 'reports_enabled', 'label' => 'Reporty', 'type' => 'boolean', 'default' => true],
            ['key' => 'api_token', 'label' => 'Tajný klíč', 'type' => 'secret'],
        ])['fields'] ?? [];
        $module = (new Module)->forceFill([
            'slug' => $slug, 'name' => $name, 'status' => ModuleStatus::Active, 'activated_at' => '2026-11-01 10:00:00',
            'manifest' => ['scopes' => ['catalog:read', 'stats:read'], 'events' => [], 'webhook_url' => 'http://127.0.0.1:9302/hook', 'settings' => $fields, 'setting_groups' => [], 'capabilities' => [['key' => 'reports', 'setting' => 'reports_enabled']]],
            'granted_scopes' => ['catalog:read', 'stats:read'], 'granted_events' => [], 'webhook_url' => 'http://127.0.0.1:9302/hook', 'webhook_secret' => 'whsec_reporty',
            'settings' => ['api_token' => 'tajny-token-modulu', ...$settings], 'secrets_ack_origin' => 'http://127.0.0.1:9302',
        ]);
        $module->save();

        return $module;
    }

    /**
     * A ready answer of the module with the data of a report.
     *
     * @param  array<string, mixed>  $data
     * @return array{ok: true, data: array<mixed>}
     */
    protected static function ready(array $data, string $computedAt = '2026-11-09T10:00:00Z'): array
    {
        return ['ok' => true, 'data' => ['state' => 'ready', 'error' => null, 'computed_at' => $computedAt, 'as_of' => '2026-11-09', 'data' => $data]];
    }
}
