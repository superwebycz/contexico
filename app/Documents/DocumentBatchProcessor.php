<?php

namespace App\Documents;

use App\Audit\AuditLog;
use App\Enums\AuditEventType;
use App\Enums\DocumentBatchReason;
use App\Jobs\ApplyDocumentBatch;
use App\Models\Document;
use App\Models\DocumentBatch;
use App\Models\DocumentBatchItem;
use App\Models\DocumentCounterparty;
use App\Models\User;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * The processing of a bulk change of documents (milestone 31, R6, T7, T8, T15): its pending items one by one in the
 * order of their position, each document in a transaction of its own (DB::transaction with three attempts, never one
 * over several documents), which locks the row of the change, then the row of the item, then the row of the document
 * (the same order everywhere: whatever ends a change locks its row first and waits for the document in progress), goes
 * on only while the change is queued or running and the item pending, checks the locked document by the one check of
 * a document (DocumentBatchRules::check) and changes it by the services of the detail (DocumentUpdater, DocumentLinks)
 * in the name of the author (BatchActor) with batch_id in the context of the audit; the item becomes changed with the
 * value before, the value written and the event in the same transaction, so a changed document always has its item.
 * An undo (T12) checks and changes every document by its own action, built from its item, and names the undone change
 * in the audit (batch_undo_of).
 * A refusal of a service, a deadlock after every attempt (conflict) or any other error (error, reported) rolls the
 * document back and skips its item afterwards by a conditional write of a pending item; an error after the commit
 * (a callback after the commit) leaves the item changed and is only reported. Three errors in a row end the run with
 * an exception (a failure of the infrastructure, not of the documents). While it processes documents, a wait for the
 * lock of a row lasts at most contexico.document_batches.lock_wait_seconds per attempt (the session value of
 * innodb_lock_wait_timeout, put back afterwards), so a document held elsewhere is skipped as conflict after three short
 * waits instead of three times 50 s, a part keeps near its time budget and a stop waits for one short attempt at most.
 * A change ends once: done, stopped or failed with its final counts from the items and its one event for the
 * administrators. An undo whose author may no longer sign in fails (actor_inactive) rather than ends done, so the
 * change it undoes can be undone again.
 *
 * A small change runs in the request that started it for at most sync_seconds (runInRequest(), P0-T2) and hands what
 * is left over to the queue (ApplyDocumentBatch, which calls process() with part_seconds and part_size).
 */
final class DocumentBatchProcessor
{
    /**
     * After this many documents in a row skipped as error the run ends with an exception (T7).
     */
    public const ERRORS_IN_A_ROW = 3;

    /**
     * The change is no longer queued or running: nothing more is done.
     */
    private const HALT = 'halt';

    /**
     * The item was no longer pending under its lock: another run settled it.
     */
    private const SETTLED = 'settled';

    /**
     * The document was skipped for an unexpected error.
     */
    private const ERROR = 'error';

    /**
     * The documents, the services of the detail, the audit and the recognition of a deadlock or a timeout of a lock.
     */
    public function __construct(
        private readonly DocumentBatches $batches,
        private readonly DocumentUpdater $updater,
        private readonly DocumentLinks $links,
        private readonly AuditLog $audit,
        private readonly ConcurrencyErrorDetector $concurrency,
    ) {}

    /**
     * A small change in the request that started it (T6, P0-T2): its pending items for at most
     * contexico.document_batches.sync_seconds, then the change is done with its event; what is left after the time
     * budget is handed over to the queue. An exception of the run (three errors in a row, a failure of the
     * infrastructure) is reported and hands the rest over to the queue as well (T7: the job tries again), unless no
     * item is pending any more. True when the change is over (done, or ended meanwhile by a stop or another run),
     * false when the queue goes on with it.
     */
    public function runInRequest(DocumentBatch $batch, DocumentBatchAction $action): bool
    {
        try {
            $over = $this->process($batch, $action, (float) config('contexico.document_batches.sync_seconds'));
        } catch (Throwable $failure) {
            report($failure);
            $over = ! $this->pending($batch);
        }
        if ($over) {
            $this->close($batch);

            return true;
        }

        return ! $this->handOver($batch);
    }

    /**
     * A part in the queue begins (T9): a queued or running change is running from now on, its updated_at renewed; a
     * change no longer queued or running stays as it is (the part then halts at its first document).
     */
    public function begin(DocumentBatch $batch): void
    {
        DocumentBatch::query()->whereKey($batch->id)->whereIn('status', DocumentBatch::ACTIVE)->update(['status' => DocumentBatch::RUNNING, 'updated_at' => Carbon::now()]);
    }

    /**
     * Processes the pending items of the change in the order of their position, at most $limit of them and, once
     * $seconds have passed, no further one (at least one item is processed). The author is read again first (T8): an
     * inactive account, or one that must change its password, skips every pending item as actor_inactive. The rules
     * are resolved for this run. True when no item is pending any more or the change is no longer queued or running;
     * false while items wait.
     *
     * @throws RuntimeException after ERRORS_IN_A_ROW documents in a row skipped as error
     */
    public function process(DocumentBatch $batch, DocumentBatchAction $action, ?float $seconds = null, ?int $limit = null): bool
    {
        $deadline = $seconds === null ? null : microtime(true) + $seconds;
        $actor = User::query()->find($batch->user_id);
        if (! $actor instanceof User || ! $actor->active || $actor->must_change_password) {
            $this->skipPending($batch, DocumentBatchReason::ActorInactive);

            return true;
        }
        $request = BatchActor::request($actor, $batch->ip_address);
        $rules = app(DocumentBatchRules::class);
        $errors = 0;
        $pending = DocumentBatchItem::query()->where('document_batch_id', $batch->id)->where('outcome', DocumentBatchItem::PENDING)->orderBy('position')
            ->when($limit !== null, fn ($query) => $query->limit((int) $limit))->pluck('id');
        $wait = $this->lockWait((int) config('contexico.document_batches.lock_wait_seconds'));
        try {
            foreach ($pending as $itemId) {
                $outcome = $this->one($batch, (int) $itemId, $actor, $request, $rules, $action);
                if ($outcome === self::HALT) {
                    return true;
                }
                $errors = $outcome === self::ERROR ? $errors + 1 : 0;
                if ($errors >= self::ERRORS_IN_A_ROW) {
                    throw new RuntimeException('Bulk change '.$batch->id.': '.self::ERRORS_IN_A_ROW.' documents in a row failed.');
                }
                if ($deadline !== null && microtime(true) >= $deadline) {
                    break;
                }
            }
        } finally {
            $this->lockWait($wait);
        }

        return ! $this->pending($batch);
    }

    /**
     * Ends a queued or running change as done (an undo: undone) with the counts of its items and its event; an undo
     * with documents skipped as actor_inactive fails with that code instead, so the change it undoes is free for
     * another undo. A change already over is left alone.
     */
    public function close(DocumentBatch $batch): void
    {
        $this->finish($batch, DocumentBatch::DONE, null);
    }

    /**
     * Ends a queued or running change as failed with the short code of the error (interrupted for a dead change,
     * exception), the counts of its items and its event; its pending items stay pending (not processed). A change
     * already over is left alone.
     */
    public function fail(DocumentBatch $batch, string $error): void
    {
        $this->finish($batch, DocumentBatch::FAILED, $error);
    }

    /**
     * Stops a queued or running change (T11, refinement 11) in the name of who stopped it (the author or an
     * administrator, the request of the stop): under the lock of its row, so after the document in progress, which
     * stays as its part left it; every pending item is skipped as stopped with one conditional write, the counts come
     * from the items and the event document_batch.stopped carries them. A stopped undo frees the change it undoes for
     * another undo. False when the change was no longer queued or running (nothing written).
     */
    public function stop(DocumentBatch $batch, User $stopper, Request $request): bool
    {
        return $this->finish($batch, DocumentBatch::STOPPED, null, $stopper, $request);
    }

    /**
     * One document of the change in its own transaction (T7): what became of its item, HALT for a change no longer
     * active, SETTLED for an item no longer pending. An undo (T12) gives the document its own action from its locked
     * item (the value to write back, expecting the value the undone change wrote) and names the undone change in the
     * audit next to batch_id (batch_undo_of).
     */
    private function one(DocumentBatch $batch, int $itemId, User $actor, Request $request, DocumentBatchRules $rules, DocumentBatchAction $base): string
    {
        $action = $base;
        try {
            return DB::transaction(function () use ($batch, $itemId, $actor, $request, $rules, $base, &$action) {
                $current = DocumentBatch::query()->lockForUpdate()->find($batch->id);
                if (! $current instanceof DocumentBatch || ! $current->isActive()) {
                    return self::HALT;
                }
                $item = DocumentBatchItem::query()->lockForUpdate()->find($itemId);
                if (! $item instanceof DocumentBatchItem || $item->outcome !== DocumentBatchItem::PENDING) {
                    return self::SETTLED;
                }
                $action = $base->isUndo() ? $base->backTo($item->written_value, $item->previous_value) : $base;
                $document = $this->batches->lockForChange($actor, $item->document_id);
                $verdict = $document === null ? DocumentBatchVerdict::skipped(DocumentBatchReason::NotFound) : $rules->check($actor, $document, $action);
                if ($document === null || $verdict->outcome !== DocumentBatchVerdict::CHANGE) {
                    return $this->settle($current, $item, $verdict);
                }
                $context = $current->isUndo() ? ['batch_id' => $current->id, 'batch_undo_of' => $current->undo_of] : ['batch_id' => $current->id];
                [$previous, $written, $eventId] = $this->apply($request, $actor, $document, $action, $verdict, $context);
                if ($eventId === null) {
                    return $this->settle($current, $item, DocumentBatchVerdict::unchanged());
                }
                $item->forceFill(['outcome' => DocumentBatchItem::CHANGED, 'previous_value' => $previous, 'written_value' => $written, 'audit_event_id' => $eventId])->save();
                $current->touch();

                return DocumentBatchItem::CHANGED;
            }, 3);
        } catch (Throwable $failure) {
            return $this->afterFailure($batch, $itemId, $failure, $rules, $action);
        }
    }

    /**
     * Changes the locked document by the service of the detail for the action: the department and a field through
     * DocumentUpdater (the metadata of a field as the check validated and normalized it from the locked row), the
     * business partners through DocumentLinks (the check already locked the chosen ones before the rows of the
     * document). Returns the value before, the value written ({source, ids} for the business partners) and the event,
     * null when the service found nothing to change.
     *
     * @param  array<string, mixed>  $context
     * @return array{0: mixed, 1: mixed, 2: int|null}
     */
    private function apply(Request $request, User $actor, Document $document, DocumentBatchAction $action, DocumentBatchVerdict $verdict, array $context): array
    {
        if ($action->action === DocumentBatch::DEPARTMENT || $action->action === DocumentBatch::FIELD) {
            $department = $action->action === DocumentBatch::DEPARTMENT ? (int) $verdict->written : (int) $document->department_id;
            $metadata = $action->action === DocumentBatch::FIELD ? $verdict->metadata : null;

            return [$verdict->previous, $verdict->written, $this->updater->update($request, $document, $document->name, $department, $metadata, $context)?->id];
        }
        $change = $action->counterpartyIds() === []
            ? $this->links->restoreCounterpartiesWithResult($request, $document, $context)
            : $this->links->chooseCounterpartiesWithResult($request, $actor, $document, $action->counterpartyIds(), $context);
        $source = $action->counterpartyIds() !== [] ? DocumentCounterparty::MANUAL : ($change->ids === [] ? null : DocumentCounterparty::AUTO);

        return [['source' => $change->previousSource, 'ids' => $change->previousIds], ['source' => $source, 'ids' => $change->ids], $change->auditEventId];
    }

    /**
     * Writes the outcome of the check of a document (unchanged, or skipped with its reason) under the locks of the
     * unit, and notes the progress of the change.
     */
    private function settle(DocumentBatch $current, DocumentBatchItem $item, DocumentBatchVerdict $verdict): string
    {
        $outcome = $verdict->reason === null ? DocumentBatchItem::UNCHANGED : DocumentBatchItem::SKIPPED;
        $item->forceFill(['outcome' => $outcome, 'reason' => $verdict->reason?->value])->save();
        $current->touch();

        return $outcome;
    }

    /**
     * After the unit of a document threw: the item read again. Still pending, the document was rolled back and the
     * item is skipped with the reason of the exception (an unexpected one reported as error), under the lock of the
     * change and only while the change is queued or running (HALT otherwise: a change ended meanwhile keeps its items
     * as its end left them); no longer pending, the exception came after the commit (a callback after the commit) and
     * the item keeps its outcome, the exception is only reported.
     */
    private function afterFailure(DocumentBatch $batch, int $itemId, Throwable $failure, DocumentBatchRules $rules, DocumentBatchAction $action): string
    {
        $outcome = DocumentBatchItem::query()->whereKey($itemId)->value('outcome');
        if ($outcome !== DocumentBatchItem::PENDING) {
            report($failure);

            return is_string($outcome) ? $outcome : self::SETTLED;
        }
        $reason = $this->reasonOf($failure, $rules, $action);
        if ($reason === DocumentBatchReason::Error) {
            report($failure);
        }
        $active = DB::transaction(function () use ($batch, $itemId, $reason) {
            if (! in_array(DocumentBatch::query()->whereKey($batch->id)->lockForUpdate()->value('status'), DocumentBatch::ACTIVE, true)) {
                return false;
            }
            DocumentBatchItem::query()->whereKey($itemId)->where('outcome', DocumentBatchItem::PENDING)->update(['outcome' => DocumentBatchItem::SKIPPED, 'reason' => $reason->value, 'updated_at' => Carbon::now()]);
            DocumentBatch::query()->whereKey($batch->id)->update(['updated_at' => Carbon::now()]);

            return true;
        }, 3);
        if (! $active) {
            return self::HALT;
        }

        return $reason === DocumentBatchReason::Error ? self::ERROR : DocumentBatchItem::SKIPPED;
    }

    /**
     * The reason of an exception of the unit of a document (T7): the 409 of a document no longer editable is state, a
     * refusal of the validation invalid_value or other_field_invalid, a refusal of the business partners its reason, a
     * deadlock or a timeout of a lock after every attempt conflict, anything else error.
     */
    private function reasonOf(Throwable $failure, DocumentBatchRules $rules, DocumentBatchAction $action): DocumentBatchReason
    {
        return match (true) {
            $failure instanceof HttpExceptionInterface && $failure->getStatusCode() === 409 => DocumentBatchReason::State,
            $failure instanceof ValidationException => $rules->invalidReason($action, $failure),
            $failure instanceof CounterpartyException => match ($failure->errorCode) {
                'counterparties_off' => DocumentBatchReason::CounterpartiesOff,
                'our_company_missing' => DocumentBatchReason::OurCompanyMissing,
                'not_found' => DocumentBatchReason::PartnerUnavailable,
                'ours' => DocumentBatchReason::Ours,
                default => DocumentBatchReason::Error,
            },
            $this->concurrency->causedByConcurrencyError($failure) => DocumentBatchReason::Conflict,
            default => DocumentBatchReason::Error,
        };
    }

    /**
     * Hands what is left of a small change over to the queue (T6, P0-T2): under the lock of its row, only while it is
     * queued or running, the change waits as queued (updated_at renewed) and one ApplyDocumentBatch is queued after
     * the commit. False when the change ended meanwhile (a stop): nothing is queued then.
     */
    private function handOver(DocumentBatch $batch): bool
    {
        return DB::transaction(function () use ($batch) {
            $current = DocumentBatch::query()->lockForUpdate()->find($batch->id);
            if (! $current instanceof DocumentBatch || ! $current->isActive()) {
                return false;
            }
            $current->forceFill(['status' => DocumentBatch::QUEUED, 'updated_at' => Carbon::now()])->save();
            ApplyDocumentBatch::dispatch($current->id);

            return true;
        }, 3);
    }

    /**
     * Whether an item of the change is still pending.
     */
    private function pending(DocumentBatch $batch): bool
    {
        return DocumentBatchItem::query()->where('document_batch_id', $batch->id)->where('outcome', DocumentBatchItem::PENDING)->exists();
    }

    /**
     * Sets how long a statement of this connection waits for the lock of a row (the session value of
     * innodb_lock_wait_timeout, in seconds) and returns the value before.
     */
    private function lockWait(int $seconds): int
    {
        $before = (int) (DB::selectOne('select @@session.innodb_lock_wait_timeout as seconds')->seconds ?? 50);
        DB::statement('set session innodb_lock_wait_timeout = '.max(1, $seconds));

        return $before;
    }

    /**
     * Skips every pending item of the change for the reason, in one statement under the lock of the change, only while
     * the change is queued or running.
     */
    private function skipPending(DocumentBatch $batch, DocumentBatchReason $reason): void
    {
        DB::transaction(function () use ($batch, $reason) {
            if (! in_array(DocumentBatch::query()->whereKey($batch->id)->lockForUpdate()->value('status'), DocumentBatch::ACTIVE, true)) {
                return;
            }
            DocumentBatchItem::query()->where('document_batch_id', $batch->id)->where('outcome', DocumentBatchItem::PENDING)->update(['outcome' => DocumentBatchItem::SKIPPED, 'reason' => $reason->value, 'updated_at' => Carbon::now()]);
            DocumentBatch::query()->whereKey($batch->id)->update(['updated_at' => Carbon::now()]);
        }, 3);
    }

    /**
     * The one transition of a queued or running change into its final state, under the lock of its row (it waits for
     * the document in progress): for a stop every pending item skipped as stopped with one conditional write, then the
     * counts from the items with one GROUP BY, the end (with who stopped it), and the one event of the change (T15:
     * completed, for an undo undone; stopped; failed) with {batch_id, action, total, changed, unchanged, skipped,
     * skipped_by_reason, undo_of, error}: ids, codes and counts only, in the name of its author with the address of
     * its start, for a stop in the name of who stopped it with the request of the stop. A stopped or failed undo frees
     * the change it undoes for another undo; an undo that would end done while documents were skipped because its
     * author may no longer sign in (actor_inactive) fails with that code instead, as it did not give back what it could
     * (refinement 12: a failed undo runs again for the documents left). False when the change was no longer queued or
     * running.
     */
    private function finish(DocumentBatch $batch, string $status, ?string $error, ?User $stopper = null, ?Request $request = null): bool
    {
        return DB::transaction(function () use ($batch, $status, $error, $stopper, $request) {
            $current = DocumentBatch::query()->lockForUpdate()->find($batch->id);
            if (! $current instanceof DocumentBatch || ! $current->isActive()) {
                return false;
            }
            if ($status === DocumentBatch::STOPPED) {
                DocumentBatchItem::query()->where('document_batch_id', $current->id)->where('outcome', DocumentBatchItem::PENDING)->update(['outcome' => DocumentBatchItem::SKIPPED, 'reason' => DocumentBatchReason::Stopped->value, 'updated_at' => Carbon::now()]);
            }
            $counts = $current->itemCounts();
            if ($status === DocumentBatch::DONE && $current->isUndo() && isset($counts['skipped'][DocumentBatchReason::ActorInactive->value])) {
                [$status, $error] = [DocumentBatch::FAILED, DocumentBatchReason::ActorInactive->value];
            }
            $current->forceFill([
                'status' => $status, 'error' => $error, 'counts' => $counts, 'finished_at' => Carbon::now(), 'stopped_by' => $stopper?->id,
                'active_undo_of' => $status === DocumentBatch::DONE ? $current->active_undo_of : null,
            ])->save();
            $type = match ($status) {
                DocumentBatch::DONE => $current->isUndo() ? AuditEventType::DocumentBatchUndone : AuditEventType::DocumentBatchCompleted,
                DocumentBatch::STOPPED => AuditEventType::DocumentBatchStopped,
                default => AuditEventType::DocumentBatchFailed,
            };
            $this->audit->recordBatch($request ?? BatchActor::request($current->user, $current->ip_address), $type, $current, [
                'action' => $current->action, 'total' => $current->total, 'changed' => $counts['changed'], 'unchanged' => $counts['unchanged'],
                'skipped' => array_sum($counts['skipped']), 'skipped_by_reason' => $counts['skipped'], 'undo_of' => $current->undo_of, 'error' => $error,
            ]);

            return true;
        }, 3);
    }
}
