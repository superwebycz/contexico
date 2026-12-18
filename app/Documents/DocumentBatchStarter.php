<?php

namespace App\Documents;

use App\Jobs\ApplyDocumentBatch;
use App\Models\DocumentBatch;
use App\Models\DocumentBatchItem;
use App\Models\User;
use App\System\QueueHealth;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The start of a bulk change of documents and the one change at a time of the whole installation (milestone 31, R4,
 * refinement 10, T6). The selection was evaluated once before, outside any lock (with a filter of a field it may take
 * two statements of up to 5 s). The lock of the start (Cache::lock, shared by the web processes through the database
 * store in production) guards only the check of the active change and the write: of two starts at once one gets the
 * lock and the other answers 409 batch_running without the progress. Under the lock a queued or running change that
 * is not dead answers 409 batch_running with its progress (the name of its author only for an administrator); a dead
 * one (updated_at older than dead_after_seconds and nothing waiting or running in the queue default) ends as failed
 * with the error interrupted and its event first. Then the change and all its items (pending, in the order of the
 * ascending ids of the documents, exactly the ids of the fingerprint) are written in one transaction: a small change
 * (at most contexico.document_batches.sync_max documents) as running, for the request that started it; a larger one
 * as queued, with its first ApplyDocumentBatch queued after the commit of that transaction. The rule is kept by the
 * state in the database, not by a unique job; nothing here is ShouldBeUnique or forceRelease.
 *
 * An undo (T12) starts the same way, in the name of who undoes it: under the lock the change it undoes must still be
 * undoable by that user (409 undo_not_allowed otherwise: undone meanwhile, or an undo of it started), then the undo is
 * written with the action of the change, no value of its own, the ids of the documents the change changed, undo_of
 * and active_undo_of (unique: a change has one undo queued, running or done), and its items are those of the change
 * in the same order with the value before and the value written swapped. The limit of the settings does not apply.
 */
final class DocumentBatchStarter
{
    /**
     * The key of the lock of the start.
     */
    public const START_LOCK = 'contexico:document-batch-start';

    /**
     * Items written with one statement.
     */
    private const CHUNK = 500;

    /**
     * The end of a dead change and the state of the queues.
     */
    public function __construct(private readonly DocumentBatchProcessor $processor, private readonly QueueHealth $queues) {}

    /**
     * The check of the state before the selection is evaluated (T13, without the lock): an active change that is not
     * dead answers 409 batch_running with its progress; a dead one is left for the start, which ends it under the lock.
     *
     * @throws DocumentBatchException
     */
    public function ensureIdle(User $user): void
    {
        foreach ($this->active() as $active) {
            if (! $this->dead($active)) {
                throw $this->running($active, $user);
            }
        }
    }

    /**
     * Starts the change of the selection by the user from the IP address: under the lock of the start, after the
     * check of the active change (a dead one fails first), the change and its pending items in one transaction; a
     * small change running, for the request that started it, a larger one queued with its first part queued after the
     * commit (T6).
     *
     * @throws DocumentBatchException batch_running
     */
    public function start(User $user, ?string $ip, DocumentBatchSelection $selection, DocumentBatchAction $action): DocumentBatch
    {
        $items = array_map(fn (int $documentId) => ['document_id' => $documentId, 'previous_value' => null, 'written_value' => null], $selection->ids);

        return $this->open($user, $ip, ['action' => $action->action, 'value' => $action->value, 'selection' => $selection->mode, 'criteria' => $selection->criteria], $items);
    }

    /**
     * Starts the undo of a change by the user from the IP address (T12) as start() starts a change: under the lock of
     * the start, after the check of the active change, the change must still be undoable by the user (409
     * undo_not_allowed), then the undo with undo_of and active_undo_of and its items, the values of the items of the
     * change swapped.
     *
     * @throws DocumentBatchException batch_running, undo_not_allowed
     */
    public function startUndo(User $user, ?string $ip, DocumentBatchUndo $undo): DocumentBatch
    {
        $original = $undo->original;

        return $this->open($user, $ip, [
            'action' => $original->action, 'value' => [], 'selection' => DocumentBatch::SELECTION_IDS, 'criteria' => null, 'undo_of' => $original->id, 'active_undo_of' => $original->id,
        ], $undo->items(), function () use ($original, $user) {
            if (! $original->refresh()->undoableBy($user)) {
                throw new DocumentBatchException('undo_not_allowed', 409);
            }
        });
    }

    /**
     * Writes a change and its pending items under the lock of the start (T6): without the lock 409 batch_running
     * without the progress; an active change that is not dead 409 batch_running with its progress, a dead one fails as
     * interrupted; then the check of the caller ($ready); then, in one transaction, the row of the change with its
     * attributes and the items in their order (position from 1), the change running for at most sync_max items,
     * queued with its first part otherwise.
     *
     * @param  array<string, mixed>  $attributes  the action, the value, the selection and the criteria, for an undo undo_of and active_undo_of
     * @param  list<array{document_id: int, previous_value: mixed, written_value: mixed}>  $items
     * @param  (callable(): void)|null  $ready  throws when the change may no longer start
     *
     * @throws DocumentBatchException batch_running
     */
    private function open(User $user, ?string $ip, array $attributes, array $items, ?callable $ready = null): DocumentBatch
    {
        $lock = Cache::lock(self::START_LOCK, 30);
        if (! $lock->get()) {
            throw new DocumentBatchException('batch_running', 409, text: 'batch_starting');
        }

        try {
            foreach ($this->active() as $active) {
                if (! $this->dead($active)) {
                    throw $this->running($active, $user);
                }
                $this->processor->fail($active, 'interrupted');
            }
            if ($ready !== null) {
                $ready();
            }

            return DB::transaction(function () use ($user, $ip, $attributes, $items) {
                $now = Carbon::now();
                $queued = count($items) > (int) config('contexico.document_batches.sync_max');
                $batch = new DocumentBatch;
                $batch->forceFill([
                    ...$attributes, 'user_id' => $user->id,
                    'status' => $queued ? DocumentBatch::QUEUED : DocumentBatch::RUNNING, 'total' => count($items), 'ip_address' => $ip, 'started_at' => $now,
                ])->save();
                foreach (array_chunk($items, self::CHUNK, true) as $chunk) {
                    $rows = [];
                    foreach ($chunk as $position => $item) {
                        $rows[] = [
                            'document_batch_id' => $batch->id, 'document_id' => $item['document_id'], 'position' => $position + 1, 'outcome' => DocumentBatchItem::PENDING,
                            'previous_value' => self::json($item['previous_value']), 'written_value' => self::json($item['written_value']), 'created_at' => $now, 'updated_at' => $now,
                        ];
                    }
                    DocumentBatchItem::query()->insert($rows);
                }
                if ($queued) {
                    ApplyDocumentBatch::dispatch($batch->id);
                }

                return $batch;
            });
        } finally {
            $lock->release();
        }
    }

    /**
     * A value of an item as the JSON column stores it, null as no value (as the cast of the model writes it).
     */
    private static function json(mixed $value): ?string
    {
        return $value === null ? null : json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * The queued and running changes, the newest first.
     *
     * @return list<DocumentBatch>
     */
    private function active(): array
    {
        return array_values(DocumentBatch::query()->whereIn('status', DocumentBatch::ACTIVE)->orderByDesc('id')->get()->all());
    }

    /**
     * A change is dead when it has not moved for dead_after_seconds and nothing waits or runs in the queue default that
     * could still be holding its next part (T6, as ArchiveCheck::dead()); a small change whose request died is caught
     * the same way.
     */
    private function dead(DocumentBatch $batch): bool
    {
        $queue = $this->queues->snapshot()['default'];
        $after = (int) config('contexico.document_batches.dead_after_seconds');

        return ($batch->updated_at === null || $batch->updated_at->lt(Carbon::now()->subSeconds($after))) && $queue['waiting'] + $queue['running'] === 0;
    }

    /**
     * 409 batch_running with the progress of the running change, the name of its author only for an administrator.
     */
    private function running(DocumentBatch $active, User $user): DocumentBatchException
    {
        $details = ['processed' => DocumentBatch::processed($active->itemCounts()), 'total' => $active->total];
        if ($user->isAdmin()) {
            return new DocumentBatchException('batch_running', 409, [...$details, 'author' => $active->user->name], text: 'batch_running_by');
        }

        return new DocumentBatchException('batch_running', 409, $details);
    }
}
