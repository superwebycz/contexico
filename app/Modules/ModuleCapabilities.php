<?php

namespace App\Modules;

use App\Enums\ModuleStatus;
use App\Models\Module;

/**
 * What a module offers beyond scopes and events (milestone 19): the optional "capabilities" of the manifest, each one
 * of the closed catalogue (Catalog::CAPABILITIES), optionally switched by a boolean setting of the module. A capability
 * the core does not know is left out with a warning, so a newer module still works with an older core (which ignores
 * the whole key as an unknown field). The core asks only an active module that offers the capability with the switch
 * on; a switch set in the module's own .env ("overridden") is decided by the module, which then answers by itself.
 *
 * @phpstan-import-type Field from SettingsSchema
 *
 * @phpstan-type Capability array{key: string, setting: string|null}
 */
final class ModuleCapabilities
{
    public const LINKING_WORDS = 'linking_words';

    public const REPORTS = 'reports';

    public const FILTER_ASSISTANT = 'filter_assistant';

    public const DOCUMENT_ASSISTANT = 'document_assistant';

    public const MAX = 10;

    /**
     * @param  list<Field>  $fields  the parsed settings of the manifest
     * @return array{capabilities: list<Capability>, reason: null, warnings: list<string>}|array{capabilities: null, reason: string, warnings: list<string>}
     */
    public static function parse(mixed $capabilities, array $fields): array
    {
        if (! is_array($capabilities) || ! array_is_list($capabilities)) {
            return ['capabilities' => null, 'reason' => 'invalid_capabilities', 'warnings' => []];
        }

        $switches = array_column(array_filter($fields, fn (array $field) => $field['type'] === 'boolean'), 'key');
        $parsed = [];
        $warnings = [];
        foreach ($capabilities as $capability) {
            $key = is_array($capability) ? ($capability['key'] ?? null) : null;
            if (! is_array($capability) || ! is_string($key) || ! array_key_exists($key, Catalog::CAPABILITIES)) {
                $warning = 'unknown_capability:'.(is_string($key) ? mb_substr((string) preg_replace('/[^A-Za-z0-9_.-]/', '?', $key), 0, 40) : '?');
                if (! in_array($warning, $warnings, true) && count($warnings) < self::MAX) {
                    $warnings[] = $warning;
                }

                continue;
            }
            $setting = $capability['setting'] ?? null;
            if (isset($parsed[$key]) || ($setting !== null && (! is_string($setting) || ! in_array($setting, $switches, true)))) {
                return ['capabilities' => null, 'reason' => 'invalid_capabilities', 'warnings' => []];
            }
            $parsed[$key] = ['key' => $key, 'setting' => $setting];
        }

        return ['capabilities' => array_values($parsed), 'reason' => null, 'warnings' => $warnings];
    }

    /**
     * The capabilities of the module's stored manifest (none for a manifest read by an older core).
     *
     * @return list<Capability>
     */
    public static function of(Module $module): array
    {
        $manifest = is_array($module->manifest) ? $module->manifest : [];

        return self::parse($manifest['capabilities'] ?? [], ModuleSettings::fields($module))['capabilities'] ?? [];
    }

    /**
     * The module system is on, the module is active with an approved address, offers the capability and its switch is on
     * (stored value, or the default of the field).
     */
    public static function enabled(Module $module, string $capability): bool
    {
        if (! config('contexico.modules.enabled') || $module->status !== ModuleStatus::Active || $module->webhook_url === null || $module->webhook_secret === null) {
            return false;
        }
        foreach (self::of($module) as $offered) {
            if ($offered['key'] !== $capability) {
                continue;
            }
            $setting = $offered['setting'];
            if ($setting === null || in_array($setting, ModuleSettings::overridden($module), true)) {
                return true;
            }
            $field = collect(ModuleSettings::fields($module))->firstWhere('key', $setting);

            return (($module->settings ?? [])[$setting] ?? $field['default'] ?? null) === true;
        }

        return false;
    }

    /**
     * Active modules offering the capability with the switch on, by name.
     *
     * @return list<Module>
     */
    public static function offering(string $capability): array
    {
        if (! config('contexico.modules.enabled')) {
            return [];
        }

        return array_values(array_filter(self::active(), fn (Module $module) => self::enabled($module, $capability)));
    }

    /**
     * Whether an active module offers each capability with the switch on (milestone 23, /api/me on every page load): one
     * pass over the active modules for all of them, and no query while the module system is off.
     *
     * @param  list<string>  $capabilities
     * @return array<string, bool>
     */
    public static function available(array $capabilities): array
    {
        $modules = config('contexico.modules.enabled') ? self::active() : [];
        $available = [];
        foreach ($capabilities as $capability) {
            $available[$capability] = array_filter($modules, fn (Module $module) => self::enabled($module, $capability)) !== [];
        }

        return $available;
    }

    /**
     * The active modules, by name: one query.
     *
     * @return list<Module>
     */
    private static function active(): array
    {
        return array_values(Module::query()->where('status', ModuleStatus::Active->value)->orderBy('name')->orderBy('slug')->get()->all());
    }
}
