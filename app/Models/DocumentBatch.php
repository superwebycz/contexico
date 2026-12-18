<?php

namespace App\Models;

use App\Enums\DocumentBatchReason;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * One bulk change of documents (milestone 31, T1): who started it and from which IP address, the action and its value
 * ({department_id}, {document_type_id, key, value}, {counterparty_id} or {} — an undo has the action of the change it
 * undoes and {}), how the documents were chosen (ids or a filter; the criteria in their canonical form only for the
 * record, never evaluated again: the items are the selection), its state, the number of its items and the final counts
 * computed from them. An undo points at the change it undoes (undo_of); active_undo_of holds the same id only while
 * the undo is queued, running or done, so a change is undone once and a stopped or failed undo can run again. The
 * documents of a change are read only through App\Documents\DocumentBatches (P-23), so the model has no relation to
 * them.
 *
 * @property int $id
 * @property int $user_id
 * @property string $action
 * @property array<string, mixed> $value
 * @property string $selection
 * @property array<string, mixed>|null $criteria
 * @property int|null $undo_of
 * @property int|null $active_undo_of
 * @property string $status
 * @property int $total
 * @property array{changed?: int, unchanged?: int, skipped?: array<string, int>}|null $counts
 * @property string|null $error
 * @property string|null $ip_address
 * @property int|null $stopped_by
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $user
 * @property-read User|null $stopper
 * @property-read DocumentBatch|null $original
 * @property-read DocumentBatch|null $activeUndo
 */
class DocumentBatch extends Model
{
    /**
     * The department of the documents.
     */
    public const DEPARTMENT = 'department';

    /**
     * The value of one field of the documents of one type.
     */
    public const FIELD = 'field';

    /**
     * One business partner chosen by hand, replacing every business partner of the documents.
     */
    public const COUNTERPARTY_SET = 'counterparty_set';

    /**
     * The manual choice of the business partners ends and the automatic ones come back.
     */
    public const COUNTERPARTY_RESTORE = 'counterparty_restore';

    /**
     * Every action, in the order of the menu.
     */
    public const ACTIONS = [self::DEPARTMENT, self::FIELD, self::COUNTERPARTY_SET, self::COUNTERPARTY_RESTORE];

    /**
     * The documents ticked in the list.
     */
    public const SELECTION_IDS = 'ids';

    /**
     * Every document of the list by the criteria of the list loaded last.
     */
    public const SELECTION_FILTER = 'filter';

    public const SELECTIONS = [self::SELECTION_IDS, self::SELECTION_FILTER];

    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const DONE = 'done';

    public const STOPPED = 'stopped';

    public const FAILED = 'failed';

    /**
     * The states of a change that holds the one change at a time (refinement 10).
     */
    public const ACTIVE = [self::QUEUED, self::RUNNING];

    /**
     * The final states of a change, in which it may be undone (T10, T12).
     */
    public const OVER = [self::DONE, self::STOPPED, self::FAILED];

    /**
     * @var list<string>
     */
    protected $guarded = ['*'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'value' => 'array',
            'criteria' => 'array',
            'undo_of' => 'integer',
            'active_undo_of' => 'integer',
            'total' => 'integer',
            'counts' => 'array',
            'stopped_by' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * The author of the change.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Who stopped the change, null while it was not stopped.
     *
     * @return BelongsTo<User, $this>
     */
    public function stopper(): BelongsTo
    {
        return $this->belongsTo(User::class, 'stopped_by');
    }

    /**
     * The change this one undoes, null for a change that is no undo.
     *
     * @return BelongsTo<DocumentBatch, $this>
     */
    public function original(): BelongsTo
    {
        return $this->belongsTo(self::class, 'undo_of');
    }

    /**
     * The undo that holds the change (active_undo_of: queued, running or done), null without one. Loaded only by a
     * reader of many changes at once (the overview); activeUndoId() reads it then instead of a query per change.
     *
     * @return HasOne<DocumentBatch, $this>
     */
    public function activeUndo(): HasOne
    {
        return $this->hasOne(self::class, 'active_undo_of');
    }

    /**
     * The items of the change in the order of their processing (ascending by the id of the document).
     *
     * @return HasMany<DocumentBatchItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(DocumentBatchItem::class)->orderBy('position');
    }

    /**
     * The changes a reader reaches (T10): every change for an administrator, the reader's own otherwise, none without a
     * reader; any other change answers 404, never 403 (the binding of the routes and the dry run of an undo).
     *
     * @param  Builder<DocumentBatch>  $query
     * @return Builder<DocumentBatch>
     */
    public function scopeReadableBy(Builder $query, ?User $reader): Builder
    {
        return $reader instanceof User && $reader->isAdmin() ? $query : $query->where('user_id', $reader instanceof User ? $reader->id : 0);
    }

    /**
     * The undo that holds the change (T1, T12): the one queued, running or done (active_undo_of), null without one;
     * from the relation activeUndo when it is loaded (refresh() loads it again), read now otherwise.
     */
    public function activeUndoId(): ?int
    {
        if ($this->relationLoaded('activeUndo')) {
            return $this->activeUndo?->id;
        }
        $id = self::query()->where('active_undo_of', $this->id)->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * Whether the reader may undo the change now (T10, T12, refinement 12): its author or an administrator, the change
     * is done, stopped or failed, is no undo itself, changed at least one document and no undo of it is queued, running
     * or done. The detail and the overview show it as can_undo; the dry run and the start of an undo refuse a change
     * without it (409 undo_not_allowed), the start again under its lock.
     */
    public function undoableBy(User $reader): bool
    {
        return ($reader->isAdmin() || $this->user_id === $reader->id)
            && in_array($this->status, self::OVER, true)
            && ! $this->isUndo()
            && (($this->counts ?? $this->itemCounts())['changed'] ?? 0) > 0
            && $this->activeUndoId() === null;
    }

    /**
     * Whether the change is queued or running, so no other change may start.
     */
    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }

    /**
     * Whether the change undoes another one.
     */
    public function isUndo(): bool
    {
        return $this->undo_of !== null;
    }

    /**
     * The counts of the items now (T1): the changed, the unchanged and the skipped ones by reason in the order of
     * DocumentBatchReason, read with one GROUP BY, never added up along the way; the pending items are left out.
     *
     * @return array{changed: int, unchanged: int, skipped: array<string, int>}
     */
    public function itemCounts(): array
    {
        $by = [];
        foreach (DocumentBatchItem::query()->where('document_batch_id', $this->id)->toBase()->selectRaw('outcome, reason, count(*) as items')->groupBy('outcome', 'reason')->get() as $row) {
            $by[$row->outcome.'/'.$row->reason] = (int) $row->items;
        }
        $skipped = [];
        foreach (DocumentBatchReason::cases() as $reason) {
            if (isset($by[DocumentBatchItem::SKIPPED.'/'.$reason->value])) {
                $skipped[$reason->value] = $by[DocumentBatchItem::SKIPPED.'/'.$reason->value];
            }
        }

        return ['changed' => $by[DocumentBatchItem::CHANGED.'/'] ?? 0, 'unchanged' => $by[DocumentBatchItem::UNCHANGED.'/'] ?? 0, 'skipped' => $skipped];
    }

    /**
     * The number of the documents processed (T10): every item that is no longer pending.
     *
     * @param  array{changed?: int, unchanged?: int, skipped?: array<string, int>}  $counts
     */
    public static function processed(array $counts): int
    {
        return ($counts['changed'] ?? 0) + ($counts['unchanged'] ?? 0) + array_sum($counts['skipped'] ?? []);
    }
}
