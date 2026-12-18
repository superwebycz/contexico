<?php

namespace App\Documents;

use App\Models\DocumentBatch;
use App\Models\DocumentBatchItem;

/**
 * The undo of a bulk change of documents (milestone 31, R5, T12, refinements 12 to 14): the documents the change
 * changed, in its order (ascending by id), each with the value it had before the change, which the undo gives back,
 * and the value the change wrote, which it must still hold (the check of a document compares the values, never
 * updated_at or the audit). Every document gets its own action from the action of the change as an undo
 * (DocumentBatchAction::backTo()). The documents of an undo are these ids, never a filter evaluated again, and the
 * limit of the settings does not apply to them (an undo changes at most what the change changed); its fingerprint
 * covers the ids and the undone change. The items of the undo are those of the change in the same order with the
 * value before and the value written swapped. Immutable.
 */
final class DocumentBatchUndo
{
    /**
     * @param  DocumentBatchAction  $action  the action of the undone change as an undo (DocumentBatchAction::undoing())
     * @param  list<int>  $ids  the documents the change changed, in its order
     * @param  array<int, array{before: mixed, written: mixed}>  $values  the value before and the value written of every document
     */
    private function __construct(
        public readonly DocumentBatch $original,
        public readonly DocumentBatchAction $action,
        public readonly array $ids,
        private readonly array $values,
    ) {}

    /**
     * The undo of the change by its action as an undo: its changed items in the order of their position.
     */
    public static function of(DocumentBatch $original, DocumentBatchAction $action): self
    {
        $ids = [];
        $values = [];
        foreach (DocumentBatchItem::query()->where('document_batch_id', $original->id)->where('outcome', DocumentBatchItem::CHANGED)->orderBy('position')->get(['document_id', 'previous_value', 'written_value']) as $item) {
            $ids[] = $item->document_id;
            $values[$item->document_id] = ['before' => $item->previous_value, 'written' => $item->written_value];
        }

        return new self($original, $action, $ids, $values);
    }

    /**
     * What the fingerprint of the undo covers next to the ids: the undone change.
     *
     * @return array{undo_of: int}
     */
    public function subject(): array
    {
        return ['undo_of' => $this->original->id];
    }

    /**
     * The fingerprint of the undo (T4, T12): the ids of the documents the change changed and the undone change.
     */
    public function fingerprint(): string
    {
        return DocumentBatches::fingerprint($this->ids, $this->subject());
    }

    /**
     * The action of one document of the undo: the value it had before the change, while it still holds what the
     * change wrote.
     */
    public function actionFor(int $documentId): DocumentBatchAction
    {
        return $this->action->backTo($this->values[$documentId]['before'], $this->values[$documentId]['written']);
    }

    /**
     * The items of the undo in the order of the change: the value before is what the change wrote, the value written
     * what the document had before the change.
     *
     * @return list<array{document_id: int, previous_value: mixed, written_value: mixed}>
     */
    public function items(): array
    {
        return array_map(fn (int $id) => ['document_id' => $id, 'previous_value' => $this->values[$id]['written'], 'written_value' => $this->values[$id]['before']], $this->ids);
    }
}
