<?php

namespace App\Jobs;

use App\Documents\DocumentBatchProcessor;
use App\Documents\DocumentBatchRules;
use App\Models\DocumentBatch;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * One part of a bulk change of documents in the queue default (milestone 31, R4, T9): it carries the id of its change,
 * does nothing for a change that is no longer queued or running (over, stopped, failed, or a failed part put back by
 * "Retry failed jobs"), marks it running, processes at most contexico.document_batches.part_size of its pending items
 * for at most part_seconds (DocumentBatchProcessor::process(), the author read again first) and, while items are left
 * and the change is still active, queues exactly one successor at the end of the queue, so another job of the queue
 * waits for at most one part; otherwise it ends the change (done with its counts and its event; an undo whose author
 * may no longer sign in fails as actor_inactive, DocumentBatchProcessor::close()). A part tried again takes only the
 * pending items: no document of a change is changed twice. After its last attempt the change fails with the code
 * exception and its event, only while it is queued or running.
 *
 * The queue is the default one: no Queue attribute, no onQueue (P-29). Never unique (one change at a time is kept by
 * the state in the database, P-32); queued only after the commit of the transaction that queues it.
 */
class ApplyDocumentBatch implements ShouldQueueAfterCommit
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /**
     * Under the --timeout=330 of the worker of the queue default; a part stops after part_seconds (15 s) and its last
     * document, whose locks wait at most lock_wait_seconds per attempt.
     */
    public int $timeout = 300;

    public int $backoff = 30;

    /**
     * The part of the change.
     */
    public function __construct(public readonly int $batchId) {}

    /**
     * One part of the change: nothing for an inactive one, otherwise running, at most a part of its pending items,
     * then one successor while items are left and the change is active, or its end.
     */
    public function handle(DocumentBatchProcessor $processor, DocumentBatchRules $rules): void
    {
        $batch = DocumentBatch::query()->find($this->batchId);
        if (! $batch instanceof DocumentBatch || ! $batch->isActive()) {
            return;
        }
        $processor->begin($batch);
        $over = $processor->process($batch, $rules->stored($batch), (float) config('contexico.document_batches.part_seconds'), max(1, (int) config('contexico.document_batches.part_size')));
        if ($over) {
            $processor->close($batch);
        } elseif ($batch->refresh()->isActive()) {
            self::dispatch($this->batchId);
        }
    }

    /**
     * After the last attempt the change fails with the code exception and its event, only while it is queued or
     * running (under the lock of its row, after the document in progress); its pending items stay pending.
     */
    public function failed(?Throwable $exception = null): void
    {
        $batch = DocumentBatch::query()->find($this->batchId);
        if ($batch instanceof DocumentBatch) {
            app(DocumentBatchProcessor::class)->fail($batch, 'exception');
        }
    }
}
