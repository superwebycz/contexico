<?php

namespace App\Modules;

use App\Audit\AuditLog;
use App\Enums\AuditEventType;
use App\Enums\ModuleStatus;
use App\Models\ApiClient;
use App\Models\Module;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Compares the module directory with the modules table. Only reads manifest.json directly in each module
 * directory, never through a symbolic link, and never any other file. A wrong configuration does nothing and
 * is reported in the administration.
 */
class ModuleRegistry
{
    public const LOCK = 'contexico:modules-scan';

    public const LAST_SCAN = 'contexico:modules-last-scan';

    public function __construct(private readonly ManifestValidator $validator, private readonly AuditLog $audit) {}

    public static function lock(): Lock
    {
        return Cache::lock(self::LOCK, (int) config('contexico.modules.scan_lock_seconds'));
    }

    /**
     * @return list<string> fixed problem codes of the configuration (empty = usable)
     */
    public function problems(): array
    {
        $path = (string) config('contexico.modules.path');

        return match (true) {
            ! config('contexico.modules.enabled') => ['disabled'],
            $path === '' => ['path_missing'],
            ! str_starts_with($path, '/') => ['path_not_absolute'],
            is_link($path) || ! is_dir($path) => ['path_not_directory'],
            ! is_readable($path) => ['path_not_readable'],
            default => [],
        };
    }

    /**
     * @return array{result: string, discovered: int, invalid: int, changed: int, missing: int, removed: int}
     */
    public function scan(): array
    {
        $summary = ['result' => 'ok', 'discovered' => 0, 'invalid' => 0, 'changed' => 0, 'missing' => 0, 'removed' => 0];
        $lock = self::lock();

        if (! $lock->get()) {
            return ['result' => 'locked'] + $summary;
        }

        try {
            if ($this->problems() !== []) {
                return $this->remember(['result' => 'config_error'] + $summary);
            }

            $found = $this->read((string) config('contexico.modules.path'));

            foreach ($found as $slug => $entry) {
                $summary = $this->apply($slug, $entry, $summary);
            }

            foreach (Module::query()->whereNotIn('slug', array_keys($found))->get() as $module) {
                if (in_array($module->status, [ModuleStatus::Active, ModuleStatus::NeedsReview, ModuleStatus::Missing], true)) {
                    if ($module->status !== ModuleStatus::Missing) {
                        $module->forceFill(['status' => ModuleStatus::Missing, 'status_reason' => 'directory_missing'])->save();
                        $summary['missing']++;
                    }
                } else {
                    DB::transaction(function () use ($module) {
                        $module->deliveries()->delete();
                        ApiClient::query()->where('module_id', $module->id)->update(['module_id' => null]);
                        $module->delete();
                    });
                    $summary['removed']++;
                }
            }
        } finally {
            $lock->release();
        }

        return $this->remember($summary);
    }

    /**
     * @return array<string, array{raw: string|null, reason: string|null}>
     */
    private function read(string $root): array
    {
        $found = [];

        foreach (scandir($root) ?: [] as $name) {
            $dir = $root.'/'.$name;

            if ($name === '.' || $name === '..' || is_link($dir) || ! is_dir($dir)) {
                continue;
            }

            $file = $dir.'/manifest.json';
            $slug = mb_substr($name, 0, 40);

            if (is_link($file) || ! is_file($file)) {
                $found[$slug] = ['raw' => null, 'reason' => is_link($file) ? 'manifest_is_link' : 'manifest_missing'];

                continue;
            }

            $size = filesize($file);
            $raw = $size !== false && $size > (int) config('contexico.modules.manifest_max_bytes') ? null : file_get_contents($file);
            $found[$slug] = ['raw' => $raw === false ? null : $raw, 'reason' => $raw === null ? 'too_large' : ($raw === false ? 'manifest_unreadable' : null)];
        }

        return $found;
    }

    /**
     * @param  array{raw: string|null, reason: string|null}  $entry
     * @param  array{result: string, discovered: int, invalid: int, changed: int, missing: int, removed: int}  $summary
     * @return array{result: string, discovered: int, invalid: int, changed: int, missing: int, removed: int}
     */
    private function apply(string $slug, array $entry, array $summary): array
    {
        $checked = $entry['raw'] === null ? ['manifest' => null, 'reason' => $entry['reason'], 'warnings' => []] : $this->validator->validate($slug, $entry['raw']);
        $manifest = $checked['manifest'];
        $hash = $entry['raw'] === null ? null : hash('sha256', $entry['raw']);

        return DB::transaction(function () use ($slug, $checked, $manifest, $hash, $summary) {
            $module = Module::query()->where('slug', $slug)->lockForUpdate()->first();
            $isNew = $module === null;
            $module ??= (new Module)->forceFill(['slug' => $slug, 'name' => $slug, 'status' => ModuleStatus::Inactive, 'discovered_at' => Carbon::now()]);

            $stale = $manifest !== null && array_diff_key($manifest, is_array($module->manifest) ? $module->manifest : []) !== [];
            if ($module->manifest_hash !== null && $module->manifest_hash === $hash && ! $stale && ! in_array($module->status, [ModuleStatus::Missing, ModuleStatus::Invalid], true)) {
                return $summary;
            }

            $wasRunning = in_array($module->status, [ModuleStatus::Active, ModuleStatus::NeedsReview, ModuleStatus::Missing], true);

            if ($manifest === null) {
                if ($wasRunning) {
                    $module->forceFill(['manifest_hash' => $hash, 'status' => ModuleStatus::NeedsReview, 'status_reason' => $checked['reason']])->save();
                } else {
                    $module->forceFill(['manifest_hash' => $hash, 'status' => ModuleStatus::Invalid, 'status_reason' => $checked['reason'], 'warnings' => []])->save();
                }
                $this->audit->recordModule(null, AuditEventType::ModuleInvalid, $module, ['reason' => $checked['reason']]);
                $summary['invalid']++;

                return $summary;
            }

            $module->forceFill([
                'name' => $manifest['name'], 'version' => $manifest['version'], 'description' => $manifest['description'], 'author' => $manifest['author'],
                'license' => $manifest['license'], 'homepage' => $manifest['homepage'], 'manifest' => $manifest, 'manifest_hash' => $hash, 'warnings' => $checked['warnings'],
            ]);

            if (! $wasRunning) {
                $module->forceFill(['status' => ModuleStatus::Inactive, 'status_reason' => null])->save();

                if ($isNew) {
                    $this->audit->recordModule(null, AuditEventType::ModuleDiscovered, $module, ['version' => $manifest['version']]);
                    $summary['discovered']++;
                }

                return $summary;
            }

            $granted = ['scopes' => $module->granted_scopes ?? [], 'events' => $module->granted_events ?? []];
            $added = ['scopes' => array_values(array_diff($manifest['scopes'], $granted['scopes'])), 'events' => array_values(array_diff($manifest['events'], $granted['events']))];
            $removed = ['scopes' => array_values(array_diff($granted['scopes'], $manifest['scopes'])), 'events' => array_values(array_diff($granted['events'], $manifest['events']))];
            $urlChanged = $manifest['webhook_url'] !== null && $manifest['webhook_url'] !== $module->webhook_url && ($manifest['events'] !== [] || $manifest['capabilities'] !== []);
            $needsReview = $added['scopes'] !== [] || $added['events'] !== [] || $urlChanged;

            $narrowed = ['granted_scopes' => array_values(array_intersect($granted['scopes'], $manifest['scopes'])), 'granted_events' => array_values(array_intersect($granted['events'], $manifest['events']))];
            $module->forceFill([...$narrowed, 'status' => $needsReview ? ModuleStatus::NeedsReview : ModuleStatus::Active, 'status_reason' => $needsReview ? 'new_requirements' : null])->save();
            $module->client?->forceFill(['scopes' => $narrowed['granted_scopes']])->save();

            if ($added !== ['scopes' => [], 'events' => []] || $removed !== ['scopes' => [], 'events' => []] || $urlChanged) {
                $this->audit->recordModule(null, AuditEventType::ModuleManifestChanged, $module, ['added' => $added, 'removed' => $removed, 'webhook_url_changed' => $urlChanged]);
                $summary['changed']++;
            }

            return $summary;
        });
    }

    /**
     * @param  array{result: string, discovered: int, invalid: int, changed: int, missing: int, removed: int}  $summary
     * @return array{result: string, discovered: int, invalid: int, changed: int, missing: int, removed: int}
     */
    private function remember(array $summary): array
    {
        Cache::forever(self::LAST_SCAN, ['finished_at' => Carbon::now()->toIso8601String(), ...$summary]);

        return $summary;
    }
}
