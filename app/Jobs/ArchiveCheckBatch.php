<?php

namespace App\Jobs;

use App\Models\ArchiveCheckRun;
use App\System\ArchiveCheck;
use Illuminate\Bus\Queueable;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Attributes\Queue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * One short batch of an archive check in the background (milestone 29, T7): it carries the id of its run, does units
 * of work for at most contexico.archive_check.batch_seconds and, when the check is not over, queues exactly one
 * successor after the commit of its last unit. So at most one chain of batches waits in the attachment queue and a new
 * attachment waits for at most one batch (the queue is FIFO). A batch whose run is no longer queued or running (over,
 * marked dead, or a failed batch put back by "Retry failed jobs") does nothing and queues nothing.
 *
 * Unique only until it starts (the successor of a running batch must not be dropped), with the trait Queueable, so
 * the lock is released only by its owner: a failed batch put back on the queue never releases the lock of a waiting
 * one, which would start a second chain.
 */
#[Queue(Queues::EXTRACTION)]
class ArchiveCheckBatch implements ShouldBeUniqueUntilProcessing, ShouldQueueAfterCommit
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const UNIQUE_ID = 'archive-check';

    public int $tries = 3;

    /**
     * Under the --timeout=330 of the attachment workers; a batch stops after batch_seconds (60 s) and its last unit.
     */
    public int $timeout = 300;

    public int $backoff = 60;

    public int $uniqueFor = 3600;

    public function __construct(public readonly int $runId) {}

    public function uniqueId(): string
    {
        return self::UNIQUE_ID;
    }

    /**
     * Releases the unique lock of the batches whatever its owner: only right before the first batch of a new check,
     * when no check is active, so the lock can only be left by a batch that will do nothing (a dead check, or a queue
     * cleared by hand) and would otherwise drop the first batch of the new check.
     */
    public static function releaseLock(): void
    {
        Cache::lock(UniqueLock::getKey(new self(0)))->forceRelease();
    }

    public function handle(ArchiveCheck $check): void
    {
        $run = ArchiveCheckRun::query()->find($this->runId);
        if ($run === null || ! $run->isActive()) {
            return;
        }

        if (! $check->advance($run, (float) config('contexico.archive_check.batch_seconds'))) {
            self::dispatch($this->runId);
        }
    }

    /**
     * After the last attempt only the run of this batch is marked failed, and only while it is queued or running.
     */
    public function failed(?Throwable $exception = null): void
    {
        $run = ArchiveCheckRun::query()->find($this->runId);
        if ($run !== null) {
            app(ArchiveCheck::class)->fail($run, 'exception');
        }
    }
}
