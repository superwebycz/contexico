<?php

namespace Tests\Concerns;

use App\Enums\ModuleStatus;
use App\Models\Module;
use App\Modules\SettingsSchema;

/**
 * An active module offering the document assistant (milestone 25) with the settings of the AI module the core reads:
 * the switch document_assistant (off by default, as in the AI module), exclude_departments, exclude_types and
 * max_input_chars (default 12 000).
 */
trait BuildsDocumentAssistantModule
{
    /**
     * @param  array<string, mixed>  $settings  stored values besides the switch
     * @param  array<string, mixed>  $attributes
     */
    protected function documentAssistantModule(bool $on = true, array $settings = [], array $attributes = [], string $origin = 'http://127.0.0.1:9311'): Module
    {
        $fields = SettingsSchema::parse([
            ['key' => 'anthropic_api_key', 'label' => 'API klíč', 'type' => 'secret'],
            ['key' => 'document_assistant', 'label' => 'AI u dokladu', 'type' => 'boolean', 'default' => false],
            ['key' => 'exclude_departments', 'label' => 'Nenavrhovat pro oddělení', 'type' => 'text'],
            ['key' => 'exclude_types', 'label' => 'Nenavrhovat pro typy dokumentů', 'type' => 'text'],
            ['key' => 'max_input_chars', 'label' => 'Nejvýše znaků textu pro model', 'type' => 'number', 'default' => 12000],
        ])['fields'];
        $module = (new Module)->forceFill(['slug' => 'ai-asistent', 'name' => 'AI asistent', 'status' => ModuleStatus::Active,
            'manifest' => ['settings' => $fields, 'setting_groups' => [], 'capabilities' => [['key' => 'document_assistant', 'setting' => 'document_assistant']]],
            'webhook_url' => $origin.'/webhook', 'webhook_secret' => 'whsec_ai-u-dokladu', 'secrets_ack_origin' => $origin,
            'settings' => ['anthropic_api_key' => 'sk-ulozeny-klic', ...($on ? ['document_assistant' => true] : []), ...$settings], ...$attributes]);
        $module->save();

        return $module;
    }
}
