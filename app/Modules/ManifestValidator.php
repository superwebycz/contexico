<?php

namespace App\Modules;

/**
 * Checks a module manifest and returns its normalized form, or the fixed code of the first problem.
 * Unknown fields are ignored with a warning (forward compatibility); missing required fields are errors.
 * Milestone 19: "capabilities" (ModuleCapabilities) — an unknown capability is left out with a warning as well.
 * Milestone 20: a module that offers a known capability needs the webhook URL too (the core asks it there), even without events.
 */
class ManifestValidator
{
    private const KNOWN = ['manifest_version', 'id', 'name', 'name_en', 'version', 'description', 'description_en', 'author', 'homepage', 'license', 'requires', 'scopes', 'events', 'webhook_url', 'settings', 'setting_groups', 'capabilities'];

    /**
     * @return array{manifest: array<string, mixed>|null, reason: string|null, warnings: list<string>}
     */
    public function validate(string $directory, string $raw): array
    {
        $fail = fn (string $reason) => ['manifest' => null, 'reason' => $reason, 'warnings' => []];

        if (strlen($raw) > (int) config('contexico.modules.manifest_max_bytes')) {
            return $fail('too_large');
        }

        if (! mb_check_encoding($raw, 'UTF-8')) {
            return $fail('not_utf8');
        }

        $data = json_decode($raw, true);

        if (! is_array($data) || array_is_list($data)) {
            return $fail('invalid_json');
        }

        $warnings = array_values(array_map(fn ($key) => 'unknown_field:'.$key, array_diff(array_keys($data), self::KNOWN)));
        $text = fn (string $key, int $min, int $max) => is_string($data[$key] ?? null) && mb_strlen(trim($data[$key])) >= $min && mb_strlen(trim($data[$key])) <= $max;
        $optional = fn (string $key, int $max) => ! array_key_exists($key, $data) || $data[$key] === null || (is_string($data[$key]) && mb_strlen($data[$key]) <= $max);

        $reason = match (true) {
            ($data['manifest_version'] ?? null) !== 1 => 'unsupported_manifest_version',
            ! is_string($data['id'] ?? null) || preg_match('/^[a-z][a-z0-9-]{2,39}$/', $data['id']) !== 1 => 'invalid_id',
            $data['id'] !== $directory => 'id_mismatch',
            ! $text('name', 1, 80) => 'invalid_name',
            isset($data['name_en']) && ! $text('name_en', 1, 80) => 'invalid_name',
            ! $text('author', 1, 80) => 'invalid_author',
            ! is_string($data['version'] ?? null) || preg_match('/^\d+\.\d+\.\d+(-[0-9A-Za-z]+(\.[0-9A-Za-z]+)*)?$/', $data['version']) !== 1 || strlen($data['version']) > 40 => 'invalid_version',
            ! $optional('description', 500) => 'invalid_description',
            ! $optional('description_en', 500) => 'invalid_description',
            ! $optional('license', 40) => 'invalid_license',
            isset($data['homepage']) && ! self::httpUrl($data['homepage']) => 'invalid_homepage',
            default => null,
        };

        if ($reason !== null) {
            return $fail($reason);
        }

        $requires = $data['requires']['contexico'] ?? null;
        if ($requires !== null) {
            if (! is_string($requires) || preg_match('/^>=\s*(\d+\.\d+\.\d+)$/', $requires, $m) !== 1) {
                return $fail('invalid_requires');
            }
            if (version_compare((string) config('contexico.version'), $m[1], '<')) {
                return $fail('incompatible_version');
            }
        }

        $scopes = $data['scopes'] ?? [];
        $events = $data['events'] ?? [];

        if (! is_array($scopes) || ! array_is_list($scopes) || ! is_array($events) || ! array_is_list($events)) {
            return $fail('invalid_lists');
        }

        foreach ($scopes as $scope) {
            if (! is_string($scope) || ! array_key_exists($scope, Catalog::SCOPES)) {
                return $fail('unknown_scope');
            }
        }

        foreach ($events as $event) {
            if (! is_string($event) || ! array_key_exists($event, Catalog::EVENTS)) {
                return $fail('unknown_event');
            }
            if (! in_array(Catalog::EVENTS[$event], $scopes, true)) {
                return $fail('event_without_scope');
            }
        }

        $webhook = $data['webhook_url'] ?? null;
        if ($events !== [] && $webhook === null) {
            return $fail('webhook_required');
        }
        if ($webhook !== null && (! is_string($webhook) || mb_strlen($webhook) > 500 || ! self::httpUrl($webhook) || parse_url($webhook, PHP_URL_USER) !== null || parse_url($webhook, PHP_URL_PASS) !== null)) {
            return $fail('invalid_webhook_url');
        }

        $groups = array_key_exists('setting_groups', $data) ? SettingsSchema::parseGroups($data['setting_groups']) : ['groups' => [], 'reason' => null];
        if ($groups['reason'] !== null) {
            return $fail($groups['reason']);
        }
        $settings = array_key_exists('settings', $data) ? SettingsSchema::parse($data['settings'], array_column($groups['groups'], 'key')) : ['fields' => [], 'reason' => null];
        if ($settings['reason'] !== null) {
            return $fail($settings['reason']);
        }
        $capabilities = array_key_exists('capabilities', $data) ? ModuleCapabilities::parse($data['capabilities'], $settings['fields']) : ['capabilities' => [], 'reason' => null, 'warnings' => []];
        if ($capabilities['reason'] !== null) {
            return $fail($capabilities['reason']);
        }
        if ($capabilities['capabilities'] !== [] && $webhook === null) {
            return $fail('webhook_required');
        }

        $manifest = [
            'manifest_version' => 1,
            'id' => $data['id'],
            'name' => trim($data['name']),
            'name_en' => isset($data['name_en']) ? trim((string) $data['name_en']) : null,
            'version' => $data['version'],
            'description' => isset($data['description']) ? trim((string) $data['description']) : null,
            'description_en' => isset($data['description_en']) ? trim((string) $data['description_en']) : null,
            'author' => trim($data['author']),
            'homepage' => $data['homepage'] ?? null,
            'license' => $data['license'] ?? null,
            'requires' => $requires === null ? null : ['contexico' => $requires],
            'scopes' => array_values(array_unique($scopes)),
            'events' => array_values(array_unique($events)),
            'webhook_url' => $webhook,
            'settings' => $settings['fields'],
            'setting_groups' => $groups['groups'],
            'capabilities' => $capabilities['capabilities'],
        ];

        return ['manifest' => $manifest, 'reason' => null, 'warnings' => [...$warnings, ...$capabilities['warnings']]];
    }

    private static function httpUrl(mixed $url): bool
    {
        return is_string($url) && filter_var($url, FILTER_VALIDATE_URL) !== false && in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true);
    }
}
