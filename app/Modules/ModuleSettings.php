<?php

namespace App\Modules;

use App\Audit\AuditLog;
use App\Enums\AuditEventType;
use App\Models\Module;
use App\Settings\Locales;
use App\Webhooks\AddressGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Values of the settings a module declares in its manifest (milestone 12). Stored encrypted with the module;
 * a secret is never returned after it is saved (only whether it is set), never logged and never audited —
 * the audit records which keys changed, old and new plain values, and only set / changed / removed for
 * secrets (milestone 13).
 *
 * Milestone 13: a secret goes to a module only after the administrator confirmed it for the module's
 * approved address (origin of the stored webhook URL, not the manifest text). A new address blocks the
 * stored secrets until it is confirmed again. Fields the module reports as set in its own .env
 * ("overridden") are not changed from the administration.
 *
 * @phpstan-import-type Field from SettingsSchema
 */
class ModuleSettings
{
    public function __construct(private readonly AuditLog $audit, private readonly AddressGuard $guard) {}

    /**
     * scheme://host[:port] of the approved webhook URL, or null when the module has no approved address.
     */
    public static function origin(Module $module): ?string
    {
        $url = $module->webhook_url;
        $parts = is_string($url) ? parse_url($url) : false;
        if (! is_array($parts) || ! isset($parts['host'], $parts['scheme'])) {
            return null;
        }

        return strtolower($parts['scheme']).'://'.strtolower($parts['host']).(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    /**
     * Who gets a key: the module's name and version and the host it runs on (from the stored record).
     *
     * @return array{name: string, version: string|null, host: string|null, remote: bool, https: bool}
     */
    public function target(Module $module): array
    {
        $origin = self::origin($module);

        return [
            'name' => $module->displayName(),
            'version' => $module->version,
            'host' => $origin === null ? null : (string) preg_replace('#^[a-z]+://#', '', $origin),
            'remote' => $origin !== null && $this->guard->isRemote($origin) !== false,
            'https' => $origin !== null && str_starts_with($origin, 'https://'),
        ];
    }

    public static function acknowledged(Module $module): bool
    {
        $origin = self::origin($module);

        return $origin !== null && $module->secrets_ack_origin === $origin;
    }

    public static function hasSecrets(Module $module): bool
    {
        $stored = $module->settings ?? [];
        foreach (self::fields($module) as $field) {
            if ($field['type'] === 'secret' && is_string($stored[$field['key']] ?? null) && $stored[$field['key']] !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Stored secrets exist but the module's current address has not been confirmed: they are not handed out.
     */
    public static function secretsBlocked(Module $module): bool
    {
        return self::hasSecrets($module) && ! self::acknowledged($module);
    }

    /**
     * Setting keys the module last reported as set in its own .env (milestone 13).
     *
     * @return list<string>
     */
    public static function overridden(Module $module): array
    {
        $keys = array_column(self::fields($module), 'key');

        return array_values(array_intersect(array_filter((array) ($module->settings_overridden ?? []), 'is_string'), $keys));
    }

    /**
     * Remembers what the module reported as overridden (keys of its own fields only).
     *
     * @param  array<mixed>  $reported
     * @return list<string>
     */
    public static function rememberOverridden(Module $module, array $reported): array
    {
        $keys = array_values(array_intersect(array_unique(array_filter($reported, 'is_string')), array_column(self::fields($module), 'key')));
        $module->forceFill(['settings_overridden' => $keys, 'settings_overridden_at' => Carbon::now()])->save();

        return $keys;
    }

    /**
     * Whether a payload for the module contains a secret value.
     *
     * @param  array<string, mixed>  $settings
     */
    public static function carriesSecret(Module $module, array $settings): bool
    {
        foreach (self::fields($module) as $field) {
            if ($field['type'] === 'secret' && is_string($settings[$field['key']] ?? null) && $settings[$field['key']] !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * A new secret value in $values that has not been saved (non-empty secret field).
     *
     * @param  array<string, mixed>  $values
     */
    public static function newSecretGiven(Module $module, array $values): bool
    {
        return self::carriesSecret($module, $values);
    }

    /**
     * Before a secret goes to the module for the first time (or to a new address) the administrator confirms
     * it; the confirmation is audited with the address, never with the value.
     *
     * @throws ValidationException
     */
    public function requireAcknowledgement(Request $request, Module $module, bool $acknowledge): void
    {
        if (self::acknowledged($module)) {
            return;
        }
        $target = $this->target($module);
        if ($target['host'] === null) {
            throw ValidationException::withMessages(['acknowledge' => __('dms.modules.secret_needs_active')]);
        }
        if (! $acknowledge) {
            throw ValidationException::withMessages(['acknowledge' => __('dms.modules.secret_acknowledge_required', ['name' => $target['name'], 'host' => $target['host']])]);
        }
        $this->acknowledge($request, $module);
    }

    private function acknowledge(Request $request, Module $module): void
    {
        $origin = self::origin($module);
        $module->forceFill(['secrets_ack_origin' => $origin, 'secrets_ack_at' => Carbon::now()])->save();
        $this->audit->recordModule($request, AuditEventType::ModuleSecretAcknowledged, $module, ['host' => $origin]);
    }

    /**
     * @return list<Field>
     */
    public static function fields(Module $module): array
    {
        $manifest = is_array($module->manifest) ? $module->manifest : [];

        return SettingsSchema::parse($manifest['settings'] ?? [], array_column(self::groups($module), 'key'))['fields'] ?? [];
    }

    /**
     * @return list<array{key: string, label: string, label_en: string|null, description: string|null, description_en: string|null, icon: string|null, connection: bool}>
     */
    public static function groups(Module $module): array
    {
        $manifest = is_array($module->manifest) ? $module->manifest : [];

        return SettingsSchema::parseGroups($manifest['setting_groups'] ?? [])['groups'] ?? [];
    }

    /**
     * What the administration may see: the schema, plain values and only {is_set} for secrets.
     *
     * @return array{groups: list<array{key: string, label: string, label_en: string|null, description: string|null, description_en: string|null, icon: string|null, connection: bool}>, fields: list<Field>, values: array<string, mixed>, updated_at: string|null, target: array{name: string, version: string|null, host: string|null, remote: bool, https: bool}, acknowledged: bool, secrets_blocked: bool, overridden: list<string>}
     */
    public function present(Module $module): array
    {
        $stored = $module->settings ?? [];
        $overridden = self::overridden($module);
        $values = [];
        foreach (self::fields($module) as $field) {
            $value = $stored[$field['key']] ?? null;
            $values[$field['key']] = match (true) {
                $field['type'] === 'secret' => ['is_set' => is_string($value) && $value !== ''],
                in_array($field['key'], $overridden, true) => null,
                default => $value ?? $field['default'],
            };
        }

        return ['groups' => array_map(self::presentGroup(...), self::groups($module)), 'fields' => array_map(self::presentField(...), self::fields($module)), 'values' => $values, 'updated_at' => $module->settings_updated_at?->toJSON(),
            'target' => $this->target($module), 'acknowledged' => self::acknowledged($module), 'secrets_blocked' => self::secretsBlocked($module), 'overridden' => self::overridden($module)];
    }

    /**
     * A card with its label and description in the language of the reader (milestone 21); the English variants stay.
     *
     * @param  array{key: string, label: string, label_en: string|null, description: string|null, description_en: string|null, icon: string|null, connection: bool}  $group
     * @return array{key: string, label: string, label_en: string|null, description: string|null, description_en: string|null, icon: string|null, connection: bool}
     */
    private static function presentGroup(array $group): array
    {
        return [...$group, 'label' => Module::textVariant($group, 'label') ?? $group['label'], 'description' => Module::textVariant($group, 'description') ?? $group['description']];
    }

    /**
     * A field with its label and help in the language of the reader (milestone 21); the English variants stay.
     *
     * @param  Field  $field
     * @return Field
     */
    private static function presentField(array $field): array
    {
        return [...$field, 'label' => Module::textVariant($field, 'label') ?? $field['label'], 'help' => Module::textVariant($field, 'help') ?? $field['help'],
            'options' => array_map(fn (array $option) => [...$option, 'label' => Module::textVariant($option, 'label') ?? $option['label']], $field['options'])];
    }

    /**
     * Everything the module receives (its own settings, secrets included): stored values, defaults for the
     * rest. Only for GET /api/ext/v1/settings and the module client — never for the administration.
     *
     * @return array<string, mixed>
     */
    public function forModule(Module $module): array
    {
        $stored = $module->settings ?? [];
        $blocked = ! self::acknowledged($module);
        $values = [];
        foreach (self::fields($module) as $field) {
            $values[$field['key']] = $field['type'] === 'secret' && $blocked ? null : ($stored[$field['key']] ?? $field['default']);
        }

        return $values;
    }

    /**
     * The settings for one question to the module (options, check) while the form is being edited: stored
     * values overlaid with the unsaved ones; an empty secret keeps the stored one. Nothing is saved.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function draft(Module $module, array $values): array
    {
        $settings = $this->forModule($module);
        foreach (self::fields($module) as $field) {
            $given = $values[$field['key']] ?? null;
            if ($field['type'] === 'secret') {
                if (is_string($given) && $given !== '' && mb_strlen($given) <= 500) {
                    $settings[$field['key']] = $given;
                }

                continue;
            }
            if (array_key_exists($field['key'], $values)) {
                [$value, $error] = self::convert($field, $given);
                $settings[$field['key']] = $error === null ? $value : $settings[$field['key']];
            }
        }

        return $settings;
    }

    /**
     * @param  array<string, mixed>  $values  new values; a secret that is absent or null stays unchanged
     * @param  list<string>  $clear  secrets to remove
     * @param  list<string>|null  $only  save just these fields (a connector card); the others stay as stored
     * @param  bool  $acknowledge  the administrator confirmed who gets the key (first secret, new address)
     * @return array{changed: list<string>, ignored: list<string>} changed keys; overridden keys left as stored
     *
     * @throws ValidationException
     */
    public function update(Request $request, Module $module, array $values, array $clear, ?array $only = null, bool $acknowledge = false): array
    {
        $stored = $module->settings ?? [];
        $overridden = self::overridden($module);
        $next = [];
        $errors = [];
        $ignored = [];

        $newSecret = false;
        foreach (self::fields($module) as $field) {
            $given = $values[$field['key']] ?? null;
            $newSecret = $newSecret || ($field['type'] === 'secret' && is_string($given) && $given !== '' && ! in_array($field['key'], $clear, true) && ! in_array($field['key'], $overridden, true) && ($only === null || in_array($field['key'], $only, true)));
        }
        if ($newSecret || ($acknowledge && self::secretsBlocked($module))) {
            $this->requireAcknowledgement($request, $module, $acknowledge);
        }

        foreach (self::fields($module) as $field) {
            $key = $field['key'];
            if ($only !== null && ! in_array($key, $only, true)) {
                $next[$key] = $stored[$key] ?? null;

                continue;
            }
            if (in_array($key, $overridden, true)) {
                $next[$key] = $stored[$key] ?? null;
                $given = $values[$key] ?? null;
                [$value, $error] = self::convert($field, $given, $stored[$key] ?? null);
                $sent = $field['type'] === 'secret' ? (is_string($given) && $given !== '') || in_array($key, $clear, true) : array_key_exists($key, $values) && ($error !== null || $value !== ($stored[$key] ?? null));
                if ($sent) {
                    $ignored[] = $key;
                }

                continue;
            }
            $given = $values[$key] ?? null;

            if ($field['type'] === 'secret') {
                $next[$key] = in_array($key, $clear, true) ? null : (is_string($given) && $given !== '' ? $given : ($stored[$key] ?? null));
                if (is_string($given) && $given !== '' && mb_strlen($given) > 500) {
                    $errors["values.$key"] = __('dms.modules.settings_errors.too_long');
                }

                continue;
            }

            [$value, $error] = self::convert($field, $given, $stored[$key] ?? null);
            if ($error !== null) {
                $errors["values.$key"] = $error;
            }
            $next[$key] = $value;
        }

        foreach (self::fields($module) as $field) {
            $visible = $field['show_if'] === null || ($next[$field['show_if']['key']] ?? null) === $field['show_if']['equals'];
            $checked = ($only === null || in_array($field['key'], $only, true)) && ! in_array($field['key'], $overridden, true);
            if ($checked && $field['required'] && $visible && ($next[$field['key']] ?? null) === null && ! isset($errors['values.'.$field['key']])) {
                $errors['values.'.$field['key']] = __('dms.modules.settings_errors.required');
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $changed = array_keys(array_filter($next, fn ($value, string $key) => ($stored[$key] ?? null) !== $value, ARRAY_FILTER_USE_BOTH));
        if ($changed !== []) {
            $module->forceFill(['settings' => array_filter($next, fn ($value) => $value !== null), 'settings_updated_at' => Carbon::now()])->save();
            $types = array_column(self::fields($module), 'type', 'key');
            $plain = [];
            $secrets = [];
            foreach ($changed as $key) {
                if ($types[$key] === 'secret') {
                    $secrets[$key] = $next[$key] === null ? 'removed' : (($stored[$key] ?? null) === null ? 'set' : 'changed');
                } else {
                    $plain[$key] = ['from' => $stored[$key] ?? null, 'to' => $next[$key]];
                }
            }
            $this->audit->recordModule($request, AuditEventType::ModuleSettingsUpdated, $module, array_filter(['changed' => $changed, 'values' => $plain, 'secrets' => $secrets], fn ($part) => $part !== []));
        }

        return ['changed' => $changed, 'ignored' => $ignored];
    }

    /**
     * @param  Field  $field
     * @return array{0: string|int|bool|null, 1: string|null}
     */
    private static function convert(array $field, mixed $given, mixed $stored = null): array
    {
        if ($given === null || $given === '') {
            return [null, null];
        }
        if ($field['type'] === 'number' && (is_int($given) || (is_string($given) && preg_match('/^-?\d{1,12}$/', $given) === 1))) {
            $number = (int) $given;
            $inside = ($field['min'] === null || $number >= $field['min']) && ($field['max'] === null || $number <= $field['max']);
            $format = fn (int $limit) => number_format($limit, 0, '', Locales::format('thousands'));

            return $inside || $number === $stored ? [$number, null]
                : [null, __('dms.modules.settings_errors.range', ['min' => $format($field['min'] ?? -SettingsSchema::NUMBER_LIMIT), 'max' => $format($field['max'] ?? SettingsSchema::NUMBER_LIMIT)])];
        }

        return match ($field['type']) {
            'boolean' => is_bool($given) ? [$given, null] : [null, __('dms.modules.settings_errors.invalid')],
            'number' => [null, __('dms.modules.settings_errors.invalid')],
            'url' => is_string($given) && mb_strlen($given) <= 500 && filter_var($given, FILTER_VALIDATE_URL) !== false && in_array(parse_url($given, PHP_URL_SCHEME), ['http', 'https'], true) ? [$given, null] : [null, __('dms.modules.settings_errors.url')],
            'select' => is_string($given) && ($field['options_from_module'] ? mb_strlen($given) <= 200 : in_array($given, array_column($field['options'], 'value'), true)) ? [$given, null] : [null, __('dms.modules.settings_errors.option')],
            default => is_string($given) && mb_strlen($given) <= 500 ? [trim($given), null] : [null, __('dms.modules.settings_errors.too_long')],
        };
    }
}
