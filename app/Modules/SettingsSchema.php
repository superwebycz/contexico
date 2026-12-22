<?php

namespace App\Modules;

/**
 * The optional "settings" of a module manifest (milestone 12): the fields the administrator fills in under
 * Administration → Modules. The module defines them; the core only renders, validates and stores the values.
 *
 * @phpstan-type Option array{value: string, label: string, label_en: string|null}
 * @phpstan-type Field array{key: string, label: string, label_en: string|null, type: string, required: bool, default: string|int|bool|null, min: int|null, max: int|null, help: string|null, help_en: string|null, options: list<Option>, options_from_module: bool, show_if: array{key: string, equals: string|bool}|null, group: string|null}
 * @phpstan-type Group array{key: string, label: string, label_en: string|null, description: string|null, description_en: string|null, icon: string|null, connection: bool}
 *
 * Fields with a "group" are shown in that group's card; a group with "connection" is a connector card
 * (Administration → Modules → Settings): its own Save button and a connection status checked by the module.
 */
class SettingsSchema
{
    public const TYPES = ['text', 'secret', 'url', 'number', 'boolean', 'select'];

    public const MAX_FIELDS = 30;

    public const NUMBER_LIMIT = 999999999999;

    /**
     * A web address in a text (with or without scheme): a secret field must not point the administrator to
     * a place where to "get" or "enter" the key (milestone 13).
     */
    public const URL = '#(?:[a-z][a-z0-9+.-]*://|www\.|\b[a-z0-9-]+(?:\.[a-z0-9-]+)*\.[a-z]{2,24}\b)#i';

    public const MAX_GROUPS = 10;

    public const ICONS = ['cloud', 'server', 'key', 'sparkles'];

    /**
     * @return array{groups: list<Group>, reason: null}|array{groups: null, reason: string}
     */
    public static function parseGroups(mixed $groups): array
    {
        $fail = fn (string $reason) => ['groups' => null, 'reason' => $reason];
        if (! is_array($groups) || ! array_is_list($groups) || count($groups) > self::MAX_GROUPS) {
            return $fail('settings_invalid_groups');
        }

        $parsed = [];
        foreach ($groups as $group) {
            if (! is_array($group) || ! is_string($group['key'] ?? null) || preg_match('/^[a-z][a-z0-9_]{1,39}$/', $group['key']) !== 1 || isset($parsed[$group['key']])
                || ! self::text($group['label'] ?? null, 1, 80) || ! self::optionalText($group['label_en'] ?? null, 80) || ! self::optionalText($group['description'] ?? null, 300) || ! self::optionalText($group['description_en'] ?? null, 300)
                || (isset($group['icon']) && ! in_array($group['icon'], self::ICONS, true))) {
                return $fail('settings_invalid_groups');
            }
            $parsed[$group['key']] = [
                'key' => $group['key'],
                'label' => trim((string) $group['label']),
                'label_en' => isset($group['label_en']) ? trim((string) $group['label_en']) : null,
                'description' => isset($group['description']) ? trim((string) $group['description']) : null,
                'description_en' => isset($group['description_en']) ? trim((string) $group['description_en']) : null,
                'icon' => isset($group['icon']) ? (string) $group['icon'] : null,
                'connection' => ($group['connection'] ?? false) === true,
            ];
        }

        return ['groups' => array_values($parsed), 'reason' => null];
    }

    /**
     * @param  list<string>  $groupKeys  keys of the parsed setting_groups
     * @return array{fields: list<Field>, reason: null}|array{fields: null, reason: string}
     */
    public static function parse(mixed $settings, array $groupKeys = []): array
    {
        $fail = fn (string $reason) => ['fields' => null, 'reason' => $reason];

        if (! is_array($settings) || ! array_is_list($settings)) {
            return $fail('settings_invalid');
        }
        if (count($settings) > self::MAX_FIELDS) {
            return $fail('settings_too_many');
        }

        $fields = [];
        foreach ($settings as $field) {
            if (! is_array($field) || ! is_string($field['key'] ?? null) || preg_match('/^[a-z][a-z0-9_]{1,39}$/', $field['key']) !== 1) {
                return $fail('settings_invalid_key');
            }
            $key = $field['key'];
            if (isset($fields[$key])) {
                return $fail('settings_duplicate_key');
            }
            if (! in_array($field['type'] ?? null, self::TYPES, true)) {
                return $fail('settings_unknown_type');
            }
            if (! self::text($field['label'] ?? null, 1, 80) || ! self::optionalText($field['label_en'] ?? null, 80) || ! self::optionalText($field['help'] ?? null, 300) || ! self::optionalText($field['help_en'] ?? null, 300)) {
                return $fail('settings_invalid_text');
            }

            if ($field['type'] === 'secret') {
                foreach (['label', 'label_en', 'help', 'help_en'] as $text) {
                    if (is_string($field[$text] ?? null) && preg_match(self::URL, $field[$text]) === 1) {
                        return $fail('settings_secret_with_url');
                    }
                }
            }

            $options = [];
            foreach (is_array($field['options'] ?? null) ? $field['options'] : [] as $option) {
                if (! is_array($option) || ! self::text($option['value'] ?? null, 1, 200) || ! self::text($option['label'] ?? null, 1, 80) || ! self::optionalText($option['label_en'] ?? null, 80)) {
                    return $fail('settings_invalid_options');
                }
                $options[] = ['value' => (string) $option['value'], 'label' => (string) $option['label'], 'label_en' => isset($option['label_en']) ? trim((string) $option['label_en']) : null];
            }
            $fromModule = ($field['options_from_module'] ?? false) === true;
            if ($field['type'] === 'select' && $options === [] && ! $fromModule) {
                return $fail('settings_invalid_options');
            }

            $group = $field['group'] ?? null;
            if ($group !== null && (! is_string($group) || ! in_array($group, $groupKeys, true))) {
                return $fail('settings_unknown_group');
            }

            $default = $field['default'] ?? null;
            if ($default !== null && ! is_string($default) && ! is_int($default) && ! is_bool($default)) {
                return $fail('settings_invalid_default');
            }

            $min = $field['type'] === 'number' ? self::bound($field['min'] ?? null) : null;
            $max = $field['type'] === 'number' ? self::bound($field['max'] ?? null) : null;
            if ($min === false || $max === false || ($min !== null && $max !== null && $min > $max) || ! self::inside($default, $min, $max)) {
                return $fail('settings_invalid_range');
            }

            $fields[$key] = [
                'key' => $key,
                'label' => trim((string) $field['label']),
                'label_en' => isset($field['label_en']) ? trim((string) $field['label_en']) : null,
                'type' => (string) $field['type'],
                'required' => ($field['required'] ?? false) === true,
                'default' => $field['type'] === 'secret' ? null : $default,
                'min' => $min,
                'max' => $max,
                'help' => isset($field['help']) ? trim((string) $field['help']) : null,
                'help_en' => isset($field['help_en']) ? trim((string) $field['help_en']) : null,
                'options' => $options,
                'options_from_module' => $fromModule,
                'show_if' => $field['show_if'] ?? null,
                'group' => $group,
            ];
        }

        foreach ($fields as $key => $field) {
            $condition = $field['show_if'];
            if ($condition === null) {
                continue;
            }
            if (! is_array($condition) || ! is_string($condition['key'] ?? null) || ! isset($fields[$condition['key']]) || $condition['key'] === $key || (! is_string($condition['equals'] ?? null) && ! is_bool($condition['equals'] ?? null))) {
                return $fail('settings_invalid_show_if');
            }
            $fields[$key]['show_if'] = ['key' => $condition['key'], 'equals' => $condition['equals']];
        }

        return ['fields' => array_values($fields), 'reason' => null];
    }

    private static function bound(mixed $value): int|false|null
    {
        if ($value === null) {
            return null;
        }

        return is_int($value) && abs($value) <= self::NUMBER_LIMIT ? $value : false;
    }

    private static function inside(mixed $default, ?int $min, ?int $max): bool
    {
        if ($default === null || ($min === null && $max === null)) {
            return true;
        }
        if (! is_int($default) && (! is_string($default) || preg_match('/^-?\d{1,12}$/', $default) !== 1)) {
            return false;
        }

        return ($min === null || (int) $default >= $min) && ($max === null || (int) $default <= $max);
    }

    private static function text(mixed $value, int $min, int $max): bool
    {
        return is_string($value) && mb_strlen(trim($value)) >= $min && mb_strlen(trim($value)) <= $max;
    }

    private static function optionalText(mixed $value, int $max): bool
    {
        return $value === null || (is_string($value) && mb_strlen($value) <= $max);
    }
}
