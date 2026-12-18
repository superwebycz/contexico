<?php

namespace App\System;

use Illuminate\Support\Carbon;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;

/**
 * Keeps the startup services the administrator switched on running and stops those switched off. A service that
 * already runs outside the supervisor (started by hand) is left alone. A service that keeps exiting is started
 * again after a growing pause (BACKOFF_SECONDS, at most BACKOFF_MAX_SECONDS).
 */
class ServiceSupervisor
{
    public const BACKOFF_SECONDS = 5;

    public const BACKOFF_MAX_SECONDS = 60;

    /**
     * A service that ran at least this long before it exited counts as healthy again.
     */
    public const HEALTHY_AFTER_SECONDS = 30;

    /**
     * Written to the status file. Raised only when a change of the supervisor or of the built-in services needs the
     * supervisor restarted after an update (an older supervisor keeps its old commands); a missing one counts as 1.
     */
    public const GENERATION = 2;

    /**
     * How long switched off services and a stopping supervisor wait for their processes before SIGKILL.
     */
    public const STOP_SECONDS = 10;

    /**
     * Added to the longest attachment job before a worker asked to stop is killed (340 s by default).
     */
    public const RETIRE_GRACE_SECONDS = 10;

    /**
     * @var array<string, Process>
     */
    private array $processes = [];

    /**
     * @var array<string, ServiceState>
     */
    private array $state = [];

    /**
     * The Automatic number of attachment workers (WorkerCount), computed once when the supervisor starts; the queue
     * runs one worker for light jobs and that many (or the fixed choice) attachment workers next to it.
     */
    private ?int $automatic = null;

    public function __construct(private readonly StartupServices $services, private readonly WorkerCount $workers = new WorkerCount) {}

    /**
     * One pass: start what should run, stop what should not, write the status file.
     */
    public function tick(string $php): void
    {
        $stop = [];
        $errors = [];

        foreach ($this->services->definitions() as $key => $definition) {
            $wanted = $this->services->enabled($key) && $this->services->available($key);
            $max = $definition['workers']['max'] ?? 0;
            $count = $wanted && $max > 0 ? min($max, $this->extractionWorkers()) : 0;

            if ($wanted) {
                $this->keep($key, fn () => $this->services->runningPids($key), fn () => $this->services->command($key, $php));
            } else {
                $stop[] = $key;
                $errors[$key] = $this->services->enabled($key) ? 'not_available' : null;
            }

            for ($n = 1; $n <= $max; $n++) {
                $id = StartupServices::workerKey($key, $n);
                if ($n <= $count) {
                    $this->keep($id, fn () => $this->services->workerPids($key, $n), fn () => $this->services->workerCommand($key, $n, $php));
                } elseif ($wanted) {
                    $this->retire($id);
                } else {
                    $stop[] = $id;
                }
            }
        }

        $this->stopTogether($stop);
        foreach ($errors as $key => $error) {
            $this->state[$key]->error = $error;
        }

        $this->writeStatus();
    }

    /**
     * Stops every process the supervisor started (on SIGTERM or when it ends).
     */
    public function stopAll(): void
    {
        $this->stopTogether(array_keys($this->processes));
        $this->processes = [];
        $this->writeStatus(false);
    }

    /**
     * Keeps one process (a service or an attachment worker) running: starts it when it is missing, after the pause
     * when it keeps exiting, and never twice when it already runs outside the supervisor.
     *
     * @param  callable(): list<int>  $pids
     * @param  callable(): array{command: list<string>, cwd: string, env: array<string, string>}  $command
     */
    private function keep(string $id, callable $pids, callable $command): void
    {
        $this->collectOutput($id);
        $state = $this->state[$id] ??= new ServiceState;
        $process = $this->processes[$id] ?? null;

        if ($process !== null && $process->isRunning()) {
            if ($state->stopping) {
                $this->killWhenOverdue($id);
            }

            return;
        }

        if ($process !== null && $state->stopping) {
            $this->forget($id);
            $process = null;
        }

        if ($process !== null) {
            $state->failures = time() - (int) $state->startedAt >= self::HEALTHY_AFTER_SECONDS ? 1 : $state->failures + 1;
            $state->restarts++;
            $state->error = 'exited_'.(int) $process->getExitCode();
            $state->nextStart = time() + min(self::BACKOFF_MAX_SECONDS, self::BACKOFF_SECONDS * 2 ** ($state->failures - 1));
            $state->pid = null;
            unset($this->processes[$id]);
        }

        if (time() < $state->nextStart) {
            return;
        }

        if ($pids() !== []) {
            $state->error = 'running_outside';

            return;
        }

        $this->start($id, $command());
    }

    /**
     * A worker no longer needed: asked once to stop after its current job (SIGTERM), killed when it is overdue, and
     * forgotten once it ended. Never waits.
     */
    private function retire(string $id): void
    {
        $this->collectOutput($id);
        $state = $this->state[$id] ??= new ServiceState;
        $process = $this->processes[$id] ?? null;

        if ($process === null || ! $process->isRunning()) {
            $this->forget($id);

            return;
        }

        if (! $state->stopping) {
            $state->stopping = true;
            $state->stoppingSince = Carbon::now()->getTimestamp();
            $this->signal($process, SIGTERM);
            $this->log($id, '--- asked by contexico:services to stop after its current job at '.date(DATE_ATOM)."\n");

            return;
        }

        $this->killWhenOverdue($id);
    }

    private function killWhenOverdue(string $id): void
    {
        if (Carbon::now()->getTimestamp() - (int) $this->state[$id]->stoppingSince < self::retireSeconds()) {
            return;
        }

        $this->signal($this->processes[$id], SIGKILL);
        $this->log($id, '--- killed by contexico:services at '.date(DATE_ATOM).', it did not stop within '.self::retireSeconds()." s\n");
    }

    /**
     * The longest attachment job (text and OCR, or a thumbnail) plus RETIRE_GRACE_SECONDS.
     */
    public static function retireSeconds(): int
    {
        return max((int) config('contexico.extraction.timeout') + 30, (int) config('contexico.thumbnails.timeout') * 2 + 30) + self::RETIRE_GRACE_SECONDS;
    }

    /**
     * SIGTERM to every running process at once, a shared wait of at most STOP_SECONDS, SIGKILL to the rest.
     *
     * @param  list<string>  $ids
     */
    private function stopTogether(array $ids): void
    {
        $signalled = [];
        foreach ($ids as $id) {
            $process = $this->processes[$id] ?? null;
            if ($process !== null && $this->signal($process, SIGTERM)) {
                $signalled[] = $process;
            }
        }

        $deadline = microtime(true) + static::STOP_SECONDS;
        while (array_filter($signalled, fn (Process $process) => $process->isRunning()) !== [] && microtime(true) < $deadline) {
            usleep(50000);
        }
        foreach ($signalled as $process) {
            $process->stop(0);
        }

        foreach ($ids as $id) {
            $this->collectOutput($id);
            $this->forget($id);
        }
    }

    private function forget(string $id): void
    {
        unset($this->processes[$id]);
        $state = $this->state[$id] ??= new ServiceState;
        $state->pid = null;
        $state->startedAt = null;
        $state->failures = 0;
        $state->nextStart = 0;
        $state->error = null;
        $state->stopping = false;
        $state->stoppingSince = null;
    }

    private function signal(Process $process, int $signal): bool
    {
        try {
            $process->signal($signal);

            return true;
        } catch (ExceptionInterface) {
            return false;
        }
    }

    /**
     * The number of attachment workers to run: the fixed choice or Automatic.
     */
    private function extractionWorkers(): int
    {
        $setting = $this->services->extractionWorkers();

        return $setting === StartupServices::AUTOMATIC ? $this->automatic() : $setting;
    }

    /**
     * Automatic is computed once, when the supervisor starts, and kept until it is restarted.
     */
    private function automatic(): int
    {
        return $this->automatic ??= $this->workers->automatic();
    }

    /**
     * @param  array{command: list<string>, cwd: string, env: array<string, string>}  $command
     */
    private function start(string $id, array $command): void
    {
        $state = $this->state[$id];
        $process = new Process($command['command'], $command['cwd'], $command['env'] === [] ? null : $command['env'], null, null);

        try {
            $process->start();
        } catch (\Throwable $e) {
            $state->error = 'start_failed';
            $state->nextStart = time() + self::BACKOFF_MAX_SECONDS;

            return;
        }

        $this->processes[$id] = $process;
        $state->pid = $process->getPid();
        $state->startedAt = time();
        $state->error = null;
        $this->log($id, '--- started by contexico:services at '.date(DATE_ATOM)."\n");
    }

    private function collectOutput(string $key): void
    {
        $process = $this->processes[$key] ?? null;
        if ($process === null) {
            return;
        }
        $output = $process->getIncrementalOutput().$process->getIncrementalErrorOutput();
        $process->clearOutput();
        $process->clearErrorOutput();
        if ($output !== '') {
            $this->log($key, $output);
        }
    }

    private function log(string $key, string $text): void
    {
        @file_put_contents(storage_path('logs/service-'.$key.'.log'), $text, FILE_APPEND);
    }

    private function writeStatus(bool $alive = true): void
    {
        $services = array_map(fn (ServiceState $state) => ['pid' => $state->pid, 'started_at' => $state->startedAt, 'restarts' => $state->restarts, 'error' => $state->error, 'stopping' => $state->stopping], $this->state);
        @file_put_contents(StartupServices::statusFile(), (string) json_encode(['heartbeat' => $alive ? time() : null, 'generation' => self::GENERATION, 'automatic' => $this->automatic(), 'services' => $services]), LOCK_EX);
    }
}
