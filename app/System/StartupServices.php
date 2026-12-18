<?php

namespace App\System;

use App\Audit\AuditLog;
use App\Enums\AuditEventType;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The services started at boot: the built-in ones (config contexico.services.list) and those described by JSON
 * files in SERVICES_PATH (modules, local models). Which of them the administrator switched on, whether they can run
 * here and whether they run. Commands come only from the configuration and those files, never from a request.
 */
class StartupServices
{
    /**
     * The stored choice of how many attachment workers the queue runs: a fixed 1 to WorkerCount::MAX, no row for
     * Automatic (WorkerCount).
     */
    public const EXTRACTION_WORKERS = 'service.queue.extraction_workers';

    public const AUTOMATIC = 'auto';

    public function __construct(private readonly AuditLog $audit, private readonly WorkerCount $workers) {}

    /**
     * @var list<string>
     */
    private array $problems = [];

    /**
     * Built-in services first, then the described ones in file name order; cwd is absolute.
     *
     * @return array<string, array{command: list<string>, cwd: string, default: bool, detect: string, env: array<string, string>, any_cwd: bool, name: string|null, workers: array{command: list<string>, detect: string, max: int}|null}>
     */
    public function definitions(): array
    {
        $this->problems = [];
        $definitions = [];
        /** @var array<string, array{command: list<string>, cwd: string, default: bool, detect: string, env?: array<string, string>, workers?: array{command: list<string>, detect: string, max: int}}> $builtIn */
        $builtIn = (array) config('contexico.services.list');
        foreach ($builtIn as $key => $definition) {
            $definitions[$key] = ['command' => $definition['command'], 'cwd' => base_path($definition['cwd']), 'default' => $definition['default'], 'detect' => $definition['detect'], 'env' => $definition['env'] ?? [], 'any_cwd' => false, 'name' => null, 'workers' => $definition['workers'] ?? null];
        }

        $directory = (string) config('contexico.services.path');
        foreach (is_dir($directory) ? (glob(rtrim($directory, '/').'/*.json') ?: []) : [] as $file) {
            $key = basename($file, '.json');
            $definition = $this->described($key, $file, isset($definitions[$key]));
            if (is_string($definition)) {
                $this->problems[] = basename($file).': '.$definition;
            } else {
                $definitions[$key] = $definition;
            }
        }

        return $definitions;
    }

    /**
     * Files in SERVICES_PATH that were not used, with the reason.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        $this->definitions();

        return $this->problems;
    }

    /**
     * @return array{command: list<string>, cwd: string, default: bool, detect: string, env: array<string, string>, any_cwd: bool, name: string|null, workers: null}|string
     */
    private function described(string $key, string $file, bool $taken): array|string
    {
        $data = json_decode((string) @file_get_contents($file), true);
        $command = is_array($data) ? ($data['command'] ?? null) : null;
        $env = is_array($data) ? ($data['env'] ?? []) : [];
        $name = is_array($data) ? ($data['name'] ?? null) : null;
        $name = is_array($name) ? ($name[app()->getLocale()] ?? $name['en'] ?? null) : $name;
        $detect = is_array($data) && isset($data['detect']) ? $data['detect'] : null;

        return match (true) {
            preg_match('/^[a-z][a-z0-9_]{1,39}$/', $key) !== 1 => 'the file name must be a-z, 0-9 and _ (2 to 40 characters)',
            $taken => 'the name is taken by a built-in service',
            ! is_array($data) => 'not valid JSON',
            ! is_array($command) || $command === [] || ! array_is_list($command) || array_filter($command, fn (mixed $part) => ! is_string($part) || $part === '') !== [] => 'command must be a list of strings',
            ! isset($data['cwd']) || ! is_string($data['cwd']) || ! str_starts_with($data['cwd'], '/') => 'cwd must be an absolute path',
            ! is_array($env) || array_filter($env, fn (mixed $value, mixed $name) => ! is_string($name) || ! is_string($value), ARRAY_FILTER_USE_BOTH) !== [] => 'env must map names to strings',
            $name !== null && ! is_string($name) => 'name must be a text',
            $detect !== null && (! is_string($detect) || @preg_match($detect, '') === false) => 'detect must be a regular expression',
            default => [
                'command' => array_values(array_map('strval', $command)),
                'cwd' => rtrim($data['cwd'], '/'),
                'default' => false,
                'detect' => $detect ?? '/(^|\x00)'.preg_quote(implode("\0", array_map('strval', array_slice($command, 1))), '/').'$/',
                'env' => array_map('strval', $env),
                'any_cwd' => ($data['any_cwd'] ?? false) === true,
                'name' => $name,
                'workers' => null,
            ],
        };
    }

    public static function statusFile(): string
    {
        return (string) config('contexico.services.status_file');
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->definitions());
    }

    public function enabled(string $key): bool
    {
        $stored = DB::table('settings')->where('key', 'service.'.$key)->value('value');

        return $stored === null ? $this->definitions()[$key]['default'] : (bool) json_decode((string) $stored, true);
    }

    public function set(Request $request, User $admin, string $key, bool $value): void
    {
        DB::transaction(function () use ($request, $admin, $key, $value) {
            $previous = $this->enabled($key);
            DB::table('settings')->updateOrInsert(['key' => 'service.'.$key], ['value' => json_encode($value), 'updated_by' => $admin->id, 'updated_at' => now(), 'created_at' => now()]);

            if ($previous !== $value) {
                $this->audit->recordSettings($request, AuditEventType::SettingsUpdated, ['key' => 'service.'.$key, 'previous' => $previous, 'value' => $value]);
            }
        });
    }

    /**
     * How many attachment workers the administrator chose: a fixed number or Automatic (one query).
     *
     * @return 'auto'|int
     */
    public function extractionWorkers(): string|int
    {
        $stored = DB::table('settings')->where('key', self::EXTRACTION_WORKERS)->value('value');
        $value = is_string($stored) ? json_decode($stored, true) : null;

        return is_int($value) && $value >= 1 && $value <= WorkerCount::MAX ? $value : self::AUTOMATIC;
    }

    /**
     * Stores the number of attachment workers (Automatic deletes the row) and audits a real change; used by the API
     * and by the scenario safeguard alike.
     *
     * @param  'auto'|int  $value
     */
    public function setExtractionWorkers(Request $request, User $admin, string|int $value): void
    {
        if ($value !== self::AUTOMATIC && (! is_int($value) || $value < 1 || $value > WorkerCount::MAX)) {
            throw new \InvalidArgumentException('The number of attachment workers is auto or 1 to '.WorkerCount::MAX.'.');
        }

        DB::transaction(function () use ($request, $admin, $value) {
            $previous = $this->extractionWorkers();
            if ($value === self::AUTOMATIC) {
                DB::table('settings')->where('key', self::EXTRACTION_WORKERS)->delete();
            } else {
                DB::table('settings')->updateOrInsert(['key' => self::EXTRACTION_WORKERS], ['value' => json_encode($value), 'updated_by' => $admin->id, 'updated_at' => now(), 'created_at' => now()]);
            }

            if ($previous !== $value) {
                $this->audit->recordSettings($request, AuditEventType::SettingsUpdated, ['key' => self::EXTRACTION_WORKERS, 'previous' => $previous, 'value' => $value]);
            }
        });
    }

    /**
     * The key of attachment worker $n of a service in the supervisor, its status file and its log
     * (service-queue-extraction-1.log). The dash cannot be part of a service key, so it never meets one.
     */
    public static function workerKey(string $key, int $n): string
    {
        return $key.'-extraction-'.$n;
    }

    /**
     * The command of worker $n with {php} and {n} replaced, its working directory and environment.
     *
     * @return array{command: list<string>, cwd: string, env: array<string, string>}
     */
    public function workerCommand(string $key, int $n, string $php): array
    {
        $definition = $this->definitions()[$key];
        $workers = $definition['workers'] ?? ['command' => []];

        return [
            'command' => array_map(fn (string $part) => $part === '{php}' ? $php : str_replace('{n}', (string) $n, $part), $workers['command']),
            'cwd' => $definition['cwd'],
            'env' => $definition['env'],
        ];
    }

    /**
     * Processes of worker $n that run now, also those started by hand or by systemd.
     *
     * @return list<int>
     */
    public function workerPids(string $key, int $n): array
    {
        $definition = $this->definitions()[$key];

        return $definition['workers'] === null ? [] : $this->pids(str_replace('{n}', (string) $n, $definition['workers']['detect']), $definition['cwd'], $definition['any_cwd']);
    }

    /**
     * The command with {php} replaced, its working directory and environment.
     *
     * @return array{command: list<string>, cwd: string, env: array<string, string>}
     */
    public function command(string $key, string $php): array
    {
        $definition = $this->definitions()[$key];

        return [
            'command' => array_map(fn (string $part) => $part === '{php}' ? $php : $part, $definition['command']),
            'cwd' => $definition['cwd'],
            'env' => $definition['env'],
        ];
    }

    /**
     * Whether the program and the files it needs exist here (the AI module or Ollama may not be installed).
     */
    public function available(string $key): bool
    {
        $definition = $this->definitions()[$key];
        $cwd = $definition['cwd'];
        $program = $definition['command'][0];

        if (! is_dir($cwd) || ($program !== '{php}' && ! is_executable($program))) {
            return false;
        }

        return $program !== '{php}' || ! isset($definition['command'][1]) || is_file($cwd.'/'.$definition['command'][1]);
    }

    /**
     * Processes of the service that run now, also those started by hand (pid => started by the supervisor).
     *
     * @return list<int>
     */
    public function runningPids(string $key): array
    {
        $definition = $this->definitions()[$key];

        return $this->pids($definition['detect'], $definition['cwd'], $definition['any_cwd']);
    }

    /**
     * @return list<int>
     */
    private function pids(string $detect, string $directory, bool $anyCwd): array
    {
        $cwd = realpath($directory);
        $pids = [];

        foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $file) {
            $cmdline = @file_get_contents($file);
            if ($cmdline === false || $cmdline === '' || preg_match($detect, rtrim($cmdline, "\0")) !== 1) {
                continue;
            }
            $pid = (int) basename(dirname($file));
            if ($anyCwd || @readlink('/proc/'.$pid.'/cwd') === $cwd) {
                $pids[] = $pid;
            }
        }

        return $pids;
    }

    /**
     * What the supervisor last wrote: its heartbeat and the processes it started.
     *
     * @return array{heartbeat: int|null, generation: int, automatic: int|null, services: array<string, array{pid: int|null, started_at: int|null, restarts: int, error: string|null, stopping?: bool}>}
     */
    public function supervisorStatus(): array
    {
        $raw = @file_get_contents(self::statusFile());
        $data = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($data) && isset($data['services']) && is_array($data['services'])
            ? [
                'heartbeat' => isset($data['heartbeat']) ? (int) $data['heartbeat'] : null,
                'generation' => isset($data['generation']) && is_int($data['generation']) ? $data['generation'] : 1,
                'automatic' => isset($data['automatic']) && is_int($data['automatic']) && $data['automatic'] >= 1 && $data['automatic'] <= WorkerCount::MAX ? $data['automatic'] : null,
                'services' => $data['services'],
            ]
            : ['heartbeat' => null, 'generation' => 1, 'automatic' => null, 'services' => []];
    }

    /**
     * Whether the supervisor that wrote the status runs: its heartbeat is at most three passes old (30 s at least).
     * Its generation (a supervisor before 0.28 writes none: 1) and its Automatic number of attachment workers come
     * with supervisorStatus().
     *
     * @param  array{heartbeat: int|null}  $status
     */
    public function supervisorAlive(array $status): bool
    {
        return $status['heartbeat'] !== null && time() - $status['heartbeat'] <= max(30, 3 * (int) config('contexico.services.poll_seconds'));
    }

    /**
     * @return array{supervisor: array{running: bool, heartbeat_at: string|null, poll_seconds: int, generation: int, outdated: bool}, services: list<array{key: string, name: string|null, enabled: bool, available: bool, running: bool, managed: bool, restarts: int, error: string|null, extraction?: array{setting: 'auto'|int, automatic: int, automatic_source: 'supervisor'|'estimate', effective: int, max: int, running: int, stopping: int, error: string|null}}>, problems: list<string>}
     */
    public function overview(): array
    {
        $status = $this->supervisorStatus();
        $poll = (int) config('contexico.services.poll_seconds');
        $alive = $this->supervisorAlive($status);
        $services = [];

        foreach ($this->definitions() as $key => $definition) {
            $own = $status['services'][$key] ?? null;
            $pids = $this->runningPids($key);
            $service = [
                'key' => $key,
                'name' => $definition['name'],
                'enabled' => $this->enabled($key),
                'available' => $this->available($key),
                'running' => $pids !== [],
                'managed' => $alive && $own !== null && $own['pid'] !== null && in_array($own['pid'], $pids, true),
                'restarts' => $own['restarts'] ?? 0,
                'error' => $own['error'] ?? null,
            ];
            if ($definition['workers'] !== null) {
                $service['extraction'] = $this->extraction($key, $definition['workers']['max'], $status, $alive);
            }
            $services[] = $service;
        }

        return [
            'supervisor' => ['running' => $alive, 'heartbeat_at' => $status['heartbeat'] === null ? null : date(DATE_ATOM, $status['heartbeat']), 'poll_seconds' => $poll, 'generation' => $status['generation'], 'outdated' => $alive && $status['generation'] < ServiceSupervisor::GENERATION],
            'services' => $services,
            'problems' => $this->problems,
        ];
    }

    /**
     * The attachment workers of a service: the choice, the Automatic number (from the running supervisor, otherwise
     * estimated by this server), how many run and how many finish their attachment before they stop, and the first
     * error of a worker the supervisor reported.
     *
     * @param  array{heartbeat: int|null, generation: int, automatic: int|null, services: array<string, array{pid: int|null, started_at: int|null, restarts: int, error: string|null, stopping?: bool}>}  $status
     * @return array{setting: 'auto'|int, automatic: int, automatic_source: 'supervisor'|'estimate', effective: int, max: int, running: int, stopping: int, error: string|null}
     */
    private function extraction(string $key, int $max, array $status, bool $alive): array
    {
        $setting = $this->extractionWorkers();
        $fromSupervisor = $alive && $status['automatic'] !== null;
        $automatic = $fromSupervisor ? (int) $status['automatic'] : $this->workers->automatic();
        $running = $stopping = 0;
        $error = null;

        for ($n = 1; $n <= $max; $n++) {
            $own = $alive ? ($status['services'][self::workerKey($key, $n)] ?? null) : null;
            $pids = $this->workerPids($key, $n);
            $ending = $own !== null && ($own['stopping'] ?? false) === true && in_array($own['pid'], $pids, true);
            $running += $pids !== [] && ! $ending ? 1 : 0;
            $stopping += $ending ? 1 : 0;
            $error ??= $own['error'] ?? null;
        }

        return ['setting' => $setting, 'automatic' => $automatic, 'automatic_source' => $fromSupervisor ? 'supervisor' : 'estimate', 'effective' => $setting === self::AUTOMATIC ? $automatic : $setting, 'max' => $max, 'running' => $running, 'stopping' => $stopping, 'error' => $error];
    }
}
