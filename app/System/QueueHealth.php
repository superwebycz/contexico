<?php

namespace App\System;

use App\Jobs\Queues;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The state of the two queues (milestone 28) for System status and contexico:doctor: how many jobs wait and run in
 * each queue, how long the oldest one waits and when the last attachment job started. A reservation older than
 * retry_after belongs to a crashed worker: the queue hands the job out again, so it counts as waiting, not running.
 * Only counts and times are read, never the payload of a job.
 */
class QueueHealth
{
    /**
     * The settings row with the start of the last attachment job, written by the worker that takes it.
     */
    public const LAST_STARTED = 'last_extraction_run_at';

    /**
     * The attachment queue is stuck when a job waits longer than this and none started for as long (clarification 7):
     * an attachment job takes at most about 5.5 minutes, and during a large batch the last scan waits legitimately.
     */
    public const STUCK_MINUTES = 10;

    /**
     * Notes that a worker took an attachment job; one atomic statement, so several workers may write at once.
     */
    public function recordStart(): void
    {
        $now = Carbon::now();
        DB::table('settings')->upsert(
            [['key' => self::LAST_STARTED, 'value' => json_encode($now->toIso8601String()), 'updated_by' => null, 'created_at' => $now, 'updated_at' => $now]],
            ['key'],
            ['value', 'updated_by', 'updated_at'],
        );
    }

    /**
     * Waiting and running jobs of each queue; other queue names are left out.
     *
     * @return array{default: array{waiting: int, running: int, oldest_wait_seconds: int|null}, extraction: array{waiting: int, running: int, oldest_wait_seconds: int|null, last_started_at: string|null}}
     */
    public function snapshot(): array
    {
        $default = $this->queue(Queues::DEFAULT);
        $extraction = $this->queue(Queues::EXTRACTION);

        return [
            'default' => ['waiting' => $default['waiting'], 'running' => $default['running'], 'oldest_wait_seconds' => $default['oldest_wait_seconds']],
            'extraction' => ['waiting' => $extraction['waiting'], 'running' => $extraction['running'], 'oldest_wait_seconds' => $extraction['oldest_wait_seconds'], 'last_started_at' => $this->lastStartedAt()],
        ];
    }

    /**
     * "The attachment queue is stuck": an attachment job waits longer than STUCK_MINUTES and no attachment job started
     * in that time (a missing record means none ever started: after an upgrade or on a new installation). Only ever a
     * warning. Before the first migration (contexico:install checks the environment first) it reads nothing.
     *
     * @return array{status: 'ok'|'warning', count: int, minutes: int}
     */
    public function stuck(): array
    {
        $ok = ['status' => 'ok', 'count' => 0, 'minutes' => self::STUCK_MINUTES];
        if (! Schema::hasTable('jobs') || ! Schema::hasTable('settings')) {
            return $ok;
        }

        $limit = self::STUCK_MINUTES * 60;
        $waiting = $this->queue(Queues::EXTRACTION, $limit)['waited_too_long'];
        if ($waiting === 0) {
            return $ok;
        }

        $started = $this->lastStartedAt();
        if ($started !== null && Carbon::parse($started)->diffInSeconds(Carbon::now(), true) <= $limit) {
            return $ok;
        }

        return ['status' => 'warning', 'count' => $waiting, 'minutes' => self::STUCK_MINUTES];
    }

    /**
     * Counts of one queue. A job waits from its available_at, or after a crashed worker from the end of the expired
     * reservation; a job delayed for its next attempt (available_at in the future) is waiting but has no age yet.
     *
     * @return array{waiting: int, running: int, oldest_wait_seconds: int|null, waited_too_long: int}
     */
    private function queue(string $queue, int $limit = 0): array
    {
        $now = Carbon::now()->getTimestamp();
        $retryAfter = (int) config('queue.connections.database.retry_after');
        $expired = $now - $retryAfter;
        $since = 'case when reserved_at is null then available_at else reserved_at + ? end';

        $row = DB::table('jobs')->where('queue', $queue)->selectRaw(
            'count(case when reserved_at > ? then 1 end) as running,'
            .' count(case when reserved_at is null or reserved_at <= ? then 1 end) as waiting,'
            ." min(case when (reserved_at is null and available_at <= ?) or reserved_at <= ? then $since end) as since,"
            ." count(case when ((reserved_at is null and available_at <= ?) or reserved_at <= ?) and $since < ? then 1 end) as too_long",
            [$expired, $expired, $now, $expired, $retryAfter, $now, $expired, $retryAfter, $now - $limit],
        )->first();

        $since = $row === null || $row->since === null ? null : (int) $row->since;

        return [
            'waiting' => (int) ($row->waiting ?? 0),
            'running' => (int) ($row->running ?? 0),
            'oldest_wait_seconds' => $since === null ? null : max(0, $now - $since),
            'waited_too_long' => (int) ($row->too_long ?? 0),
        ];
    }

    private function lastStartedAt(): ?string
    {
        $stored = DB::table('settings')->where('key', self::LAST_STARTED)->value('value');
        $at = is_string($stored) ? json_decode($stored, true) : null;

        return is_string($at) ? $at : null;
    }
}
