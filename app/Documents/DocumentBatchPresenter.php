<?php

namespace App\Documents;

use App\Enums\FieldType;
use App\Models\Department;
use App\Models\DocumentBatch;
use App\Models\DocumentBatchItem;
use App\Models\DocumentType;
use App\Models\User;
use App\System\Heartbeat;

/**
 * What the API says about a bulk change of documents (milestone 31, T10, refinements 10, 12 and 16). The detail of a
 * change for its author or an administrator: the action and a text of it with its value, the state, the progress and
 * the counts (from the items while it runs, the final ones after), whether it waits for the queue and whether the
 * worker runs, whether the reader may stop or undo it, and up to contexico.document_batches.samples skipped documents
 * with their reason, named only when the reader finds them in the list today. The overview for every signed-in user:
 * the last RECENT changes of the reader (every change for an administrator, with its author) as rows of the detail
 * without the samples, the active change of the installation only as its state and progress, and the limit of a
 * change with the size of a small one. The skipped documents of a change page by page, ITEMS_PER_PAGE a page: those
 * the reader lists today with their name and reason, the others only counted. The values before and written of the
 * documents never leave the server; they serve only the undo.
 */
final class DocumentBatchPresenter
{
    /**
     * The changes of the overview (refinement 12).
     */
    public const RECENT = 20;

    /**
     * The skipped documents of a page (refinement 16).
     */
    public const ITEMS_PER_PAGE = 25;

    /**
     * Items whose documents are named with one read.
     */
    private const CHUNK = 200;

    /**
     * The names of the documents, the worker, the business partners, the fields and the limit.
     */
    public function __construct(
        private readonly DocumentBatches $batches,
        private readonly Heartbeat $heartbeat,
        private readonly Counterparties $counterparties,
        private readonly DocumentEditRules $rules,
        private readonly DocumentBatchSettings $settings,
    ) {}

    /**
     * The detail of the change for the reader (its author or an administrator, the binding of the route allows no one
     * else): {id, action, summary, status, total, processed, counts, waiting, worker_ok, can_stop, can_undo, undo_of,
     * undone_by, user, created_at, finished_at, skipped_samples}. can_stop: a queued or running change; can_undo: a
     * done, stopped or failed change that is no undo, has no active undo and changed at least one document; both only
     * for its author or an administrator.
     *
     * @return array<string, mixed>
     */
    public function detail(DocumentBatch $batch, User $reader): array
    {
        return [
            ...$this->row($batch, $reader),
            'worker_ok' => $this->heartbeat->status(Heartbeat::QUEUE)['status'] === 'ok',
            'skipped_samples' => $this->skippedSamples($batch, $reader),
        ];
    }

    /**
     * The overview for every signed-in user (T10, refinements 10 and 12): under data the last RECENT changes of the
     * reader, the newest first (every change for an administrator), as rows of the detail without whether the worker
     * runs and without the samples; the active change of the installation only as {status, processed, total} (who
     * started it and which documents it changes stay hidden from everyone but its author and the administrators,
     * whose rows show it); and meta with the limit of a change and the number of documents a change runs in the
     * request.
     *
     * @return array{data: list<array<string, mixed>>, active: array{status: string, processed: int, total: int}|null, meta: array{limit: int, sync_max: int}}
     */
    public function overview(User $reader): array
    {
        $active = DocumentBatch::query()->whereIn('status', DocumentBatch::ACTIVE)->orderByDesc('id')->first();
        $recent = DocumentBatch::query()->with(['user', 'original', 'activeUndo'])->when(! $reader->isAdmin(), fn ($query) => $query->where('user_id', $reader->id))
            ->orderByDesc('id')->limit(self::RECENT)->get();

        return [
            'data' => array_values(array_map(fn (DocumentBatch $batch) => $this->row($batch, $reader), $recent->all())),
            'active' => $active === null ? null : ['status' => $active->status, 'processed' => DocumentBatch::processed($active->itemCounts()), 'total' => $active->total],
            'meta' => ['limit' => $this->settings->limit(), 'sync_max' => (int) config('contexico.document_batches.sync_max')],
        ];
    }

    /**
     * The skipped documents of the change for the reader (refinement 16), page by page in the order of the
     * processing, ITEMS_PER_PAGE a page: {id, name, reason} of those the reader lists today, the others only counted
     * under meta.not_found, never named (P-23). The pages count the documents shown; a page past the last one is
     * empty.
     *
     * @return array{data: list<array{id: int, name: string, reason: string}>, meta: array{current_page: int, last_page: int, per_page: int, total: int, not_found: int}}
     */
    public function skipped(DocumentBatch $batch, User $reader, int $page): array
    {
        $reasons = [];
        foreach (DocumentBatchItem::query()->where('document_batch_id', $batch->id)->where('outcome', DocumentBatchItem::SKIPPED)->orderBy('position')->get(['document_id', 'reason']) as $item) {
            $reasons[$item->document_id] = (string) $item->reason;
        }
        $ids = array_keys($reasons);
        sort($ids);
        $listed = array_flip($this->batches->listedAmong($reader, $ids));
        $shown = array_values(array_filter(array_keys($reasons), fn (int $id) => isset($listed[$id])));
        $last = max(1, (int) ceil(count($shown) / self::ITEMS_PER_PAGE));
        $slice = array_slice($shown, (min($page, $last + 1) - 1) * self::ITEMS_PER_PAGE, self::ITEMS_PER_PAGE);
        $sorted = $slice;
        sort($sorted);
        $names = [];
        foreach ($this->batches->listedDocuments($reader, $sorted) as $document) {
            $names[$document->id] = $document->name;
        }
        $data = [];
        foreach ($slice as $id) {
            if (isset($names[$id])) {
                $data[] = ['id' => $id, 'name' => $names[$id], 'reason' => $reasons[$id]];
            }
        }

        return ['data' => $data, 'meta' => ['current_page' => $page, 'last_page' => $last, 'per_page' => self::ITEMS_PER_PAGE, 'total' => count($shown), 'not_found' => count($reasons) - count($shown)]];
    }

    /**
     * The text of the action and its value, e.g. "Department → Accounting"; an undo is "Undo: …" of the change it
     * undoes.
     */
    public function summary(DocumentBatch $batch, User $reader): string
    {
        $original = $batch->original;
        if ($original instanceof DocumentBatch) {
            return __('dms.document_batches.summary.undo', ['summary' => $this->summary($original, $reader)]);
        }
        $value = $batch->value;

        return match ($batch->action) {
            DocumentBatch::DEPARTMENT => __('dms.document_batches.summary.department', ['department' => Department::query()->whereKey((int) ($value['department_id'] ?? 0))->value('name') ?? __('dms.audit.deleted_record')]),
            DocumentBatch::FIELD => $this->fieldSummary((int) ($value['document_type_id'] ?? 0), (string) ($value['key'] ?? ''), $value['value'] ?? null),
            DocumentBatch::COUNTERPARTY_SET => __('dms.document_batches.summary.counterparty_set', ['partner' => $this->counterparties->visibleFor($reader, (int) ($value['counterparty_id'] ?? 0))->name ?? __('dms.document_batches.summary.unnamed_partner')]),
            default => __('dms.document_batches.summary.counterparty_restore'),
        };
    }

    /**
     * One change for the reader: {id, action, summary, status, total, processed, counts, waiting, can_stop, can_undo,
     * undo_of, undone_by, user, created_at, finished_at}, the detail without whether the worker runs and without the
     * samples. can_stop: a queued or running change; can_undo: DocumentBatch::undoableBy(), the rule the start of an
     * undo checks again (a done, stopped or failed change that is no undo, has no active undo and changed at least one
     * document); both only for its author or an administrator. undone_by: the undo queued, running or done. Both read
     * the undo of the change once (the relation activeUndo, loaded for every row of the overview with one query).
     *
     * @return array<string, mixed>
     */
    private function row(DocumentBatch $batch, User $reader): array
    {
        $batch->loadMissing('activeUndo');
        $counts = $batch->isActive() || $batch->counts === null ? $batch->itemCounts() : $batch->counts;
        $processed = DocumentBatch::processed($counts);
        $own = $reader->isAdmin() || $batch->user_id === $reader->id;

        return [
            'id' => $batch->id,
            'action' => $batch->action,
            'summary' => $this->summary($batch, $reader),
            'status' => $batch->status,
            'total' => $batch->total,
            'processed' => $processed,
            'counts' => ['changed' => $counts['changed'] ?? 0, 'unchanged' => $counts['unchanged'] ?? 0, 'skipped' => (object) ($counts['skipped'] ?? [])],
            'waiting' => $batch->status === DocumentBatch::QUEUED && $processed === 0,
            'can_stop' => $own && $batch->isActive(),
            'can_undo' => $batch->undoableBy($reader),
            'undo_of' => $batch->undo_of,
            'undone_by' => $batch->activeUndoId(),
            'user' => ['id' => $batch->user_id, 'name' => $batch->user->name],
            'created_at' => $batch->created_at?->toJSON(),
            'finished_at' => $batch->finished_at?->toJSON(),
        ];
    }

    /**
     * The name of the field of the current version of the type and the value as the user knows it: a department or a
     * user by name, an amount with its currency, a cleared value as such.
     */
    private function fieldSummary(int $typeId, string $key, mixed $value): string
    {
        $type = DocumentType::query()->find($typeId);
        $field = $type instanceof DocumentType ? $this->rules->currentField($type, $key) : null;
        $shown = match (true) {
            $value === null => __('dms.document_batches.summary.cleared'),
            $field?->data_type === FieldType::DepartmentRef => Department::query()->whereKey((int) $value)->value('name') ?? __('dms.audit.deleted_record'),
            $field?->data_type === FieldType::UserRef => User::query()->whereKey((int) $value)->value('name') ?? __('dms.audit.deleted_record'),
            is_array($value) => trim(implode(' ', array_map(fn (mixed $part) => is_scalar($part) ? (string) $part : '', [$value['value'] ?? '', $value['currency'] ?? '']))),
            default => is_scalar($value) ? (string) $value : '',
        };

        return __('dms.document_batches.summary.field', ['field' => $field->name ?? $key, 'value' => $shown]);
    }

    /**
     * Up to contexico.document_batches.samples skipped documents in the order of processing with their reason, only
     * those the reader finds in the list today (P-23); the others are left out, never named.
     *
     * @return list<array{id: int, name: string, reason: string}>
     */
    private function skippedSamples(DocumentBatch $batch, User $reader): array
    {
        $max = max(0, (int) config('contexico.document_batches.samples'));
        $samples = [];
        $after = 0;
        while (count($samples) < $max) {
            $items = DocumentBatchItem::query()->where('document_batch_id', $batch->id)->where('outcome', DocumentBatchItem::SKIPPED)->where('position', '>', $after)
                ->orderBy('position')->limit(self::CHUNK)->get(['document_id', 'reason', 'position']);
            if ($items->isEmpty()) {
                break;
            }
            $after = (int) $items->last()->position;
            $names = [];
            foreach ($this->batches->listedDocuments($reader, array_values(array_map('intval', $items->pluck('document_id')->sort()->values()->all()))) as $document) {
                $names[$document->id] = $document->name;
            }
            foreach ($items as $item) {
                if (isset($names[$item->document_id]) && count($samples) < $max) {
                    $samples[] = ['id' => $item->document_id, 'name' => $names[$item->document_id], 'reason' => (string) $item->reason];
                }
            }
        }

        return $samples;
    }
}
