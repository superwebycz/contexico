<?php

namespace App\System;

use App\Jobs\RecordQueueHeartbeat;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Proof that the scheduler and the queue worker run: the scheduler stamps a time every minute and queues a job
 * that stamps another one when a worker processes it. Stale or missing stamps are the most common installation
 * problem (nothing gets scanned, extracted or delivered) and are shown by contexico:doctor and System status.
 */
class Heartbeat
{
    public const SCHEDULE = 'last_schedule_run_at';

    public const QUEUE = 'last_queue_run_at';

    public const OK_SECONDS = 180;

    public const WARNING_SECONDS = 600;

    public function beat(): void
    {
        $this->stamp(self::SCHEDULE);
        RecordQueueHeartbeat::dispatch();
    }

    public function stamp(string $key): void
    {
        $now = Carbon::now();
        DB::table('settings')->updateOrInsert(['key' => $key], ['value' => json_encode($now->toIso8601String()), 'updated_by' => null, 'updated_at' => $now, 'created_at' => $now]);
    }

    /**
     * @return array{status: 'ok'|'warning'|'error', at: string|null, age_seconds: int|null}
     */
    public function status(string $key): array
    {
        // before the first migration (contexico:install checks the environment first) there is no table yet
        $stored = Schema::hasTable('settings') ? DB::table('settings')->where('key', $key)->value('value') : null;
        $at = is_string($stored) ? json_decode($stored, true) : null;

        if (! is_string($at)) {
            return ['status' => 'error', 'at' => null, 'age_seconds' => null];
        }

        $age = max(0, (int) Carbon::parse($at)->diffInSeconds(Carbon::now(), true));
        $status = $age <= self::OK_SECONDS ? 'ok' : ($age <= self::WARNING_SECONDS ? 'warning' : 'error');

        return ['status' => $status, 'at' => $at, 'age_seconds' => $age];
    }
}
