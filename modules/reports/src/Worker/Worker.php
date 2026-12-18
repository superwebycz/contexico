<?php

namespace Reports\Worker;

use Reports\Contexico\ContexicoException;
use Reports\Contexico\Interrupted;
use Reports\Report\Computer;
use Reports\Report\ReportError;
use Reports\Store\Job;
use Reports\Store\Store;

/**
 * The computations of "bin/reports worker": one job at a time from the queue in SQLite (catalogue refresh or a
 * report), through Computer. A 401 of Contexico deletes the stored results and the catalogue copy and pauses the
 * worker with a growing pause (AUTH_PAUSE … AUTH_PAUSE_MAX seconds; a restart of the worker, e.g. with a new token,
 * ends it); the job fails as core_unreachable. A stop in the middle (SIGTERM, also during a wait for Retry-After) puts
 * the job back to the queue.
 */
final class Worker
{
    public const AUTH_PAUSE = 60;

    public const AUTH_PAUSE_MAX = 3600;

    /**
     * @param  \Closure(): Computer  $computer  a fresh computer (and API client with its own pacing) for each job
     */
    public function __construct(private readonly Store $store, private readonly \Closure $computer) {}

    /**
     * Until when the worker waits after a 401, or null.
     */
    public function pausedUntil(int $now): ?int
    {
        return $this->store->authPausedUntil($now);
    }

    /**
     * Processes the next job; null when nothing is queued (or another job is running). $clock tells when it ends
     * (default: $now); the result counts from $now, when the job started to read Contexico.
     */
    public function runOnce(int $now, ?\Closure $clock = null): ?string
    {
        $job = $this->store->claim($now);
        if ($job === null) {
            return null;
        }
        $clock ??= fn (): int => $now;
        $started = microtime(true);
        $computer = ($this->computer)();
        try {
            if ($job->kind === Store::CATALOG) {
                $types = $computer->refreshCatalog($now);
                $this->store->finish($job->id, 'done', null, $clock());
                $outcome = 'catalog refreshed ('.count($types).' types)';
            } else {
                $result = $computer->compute($job->report, $job->params, $job->settings, $job->asOf, $now);
                $this->store->saveResult($job, $result['head'], $result['rows'], $now, $clock());
                $outcome = $job->report.' done ('.count($result['rows']).' rows)';
            }
            $this->store->setState('auth_pause_seconds', '0');
        } catch (Interrupted) {
            $this->store->requeue($job->id);

            return sprintf('job %d %s interrupted, back in the queue', $job->id, $this->name($job));
        } catch (ReportError $e) {
            $this->store->finish($job->id, 'failed', $e->error, $clock());
            $outcome = $this->name($job).' failed: '.$e->error.' ('.$e->getMessage().')';
        } catch (ContexicoException $e) {
            $this->store->finish($job->id, 'failed', $e->status === 401 || $e->unreachable() ? 'core_unreachable' : 'failed', $clock());
            $outcome = $this->name($job).' failed: contexico '.$e->status.' '.$e->errorCode;
            if ($e->status === 401) {
                $outcome .= '; '.$this->unauthorized($clock());
            }
        }

        return sprintf('job %d %s in %.1f s', $job->id, $outcome, microtime(true) - $started);
    }

    /**
     * The token is no longer valid: forget everything computed and wait longer each time.
     */
    private function unauthorized(int $now): string
    {
        $this->store->forgetData();
        $pause = max(self::AUTH_PAUSE, min(self::AUTH_PAUSE_MAX, 2 * (int) ($this->store->state('auth_pause_seconds') ?? 0)));
        $this->store->setState('auth_pause_seconds', (string) $pause);
        $this->store->setState('auth_pause_until', (string) ($now + $pause));

        return "stored results deleted, pausing $pause s (is CONTEXICO_TOKEN valid?)";
    }

    private function name(Job $job): string
    {
        return $job->kind === Store::CATALOG ? 'catalog' : $job->report;
    }
}
