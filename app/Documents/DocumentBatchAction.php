<?php

namespace App\Documents;

use App\Models\DocumentBatch;
use App\Models\DocumentCounterparty;
use App\Models\DocumentType;
use App\Models\DocumentTypeField;
use LogicException;

/**
 * What a bulk change of documents does to every document (milestone 31, R1, T5), after the checks of the whole action
 * (DocumentBatchRules::action): the department, the value of one field of the current version of a type in its stored
 * form (null clears the field), one business partner chosen by hand (an undo may give back up to five), or the
 * automatic business partners. value() is the canonical value the change stores and the fingerprint covers, subject()
 * the action with it.
 *
 * An undo (T12, part C) asks each document for the value it had before with expecting() the value the change wrote:
 * the check of the document then skips it as changed_since when it no longer holds that value, and an empty required
 * field it would get back is required_field. The action of a change as an undo (undoing()) is the template from which
 * every document of the undo gets its own action (backTo()) with the values of its item. Immutable.
 */
final class DocumentBatchAction
{
    /**
     * @param  array<string, mixed>  $value  the canonical value of the change
     * @param  list<int>  $counterpartyIds  the business partners of a manual choice, sorted
     * @param  bool  $undo  whether the action gives a document back the value before a change
     * @param  mixed  $expected  the value the undone change wrote (the department, the value of the field, {source, ids})
     */
    private function __construct(
        public readonly string $action,
        public readonly array $value,
        private readonly ?int $departmentId = null,
        private readonly ?DocumentType $type = null,
        private readonly ?DocumentTypeField $field = null,
        private readonly mixed $fieldValue = null,
        private readonly array $counterpartyIds = [],
        private readonly bool $undo = false,
        private readonly mixed $expected = null,
    ) {}

    /**
     * Every document gets the department.
     */
    public static function toDepartment(int $departmentId): self
    {
        return new self(DocumentBatch::DEPARTMENT, ['department_id' => $departmentId], departmentId: $departmentId);
    }

    /**
     * Every document of the type gets the value (in its stored form, null clears it) of the field of the current
     * version of the type.
     */
    public static function toFieldValue(DocumentType $type, DocumentTypeField $field, mixed $value): self
    {
        return new self(DocumentBatch::FIELD, ['document_type_id' => $type->id, 'key' => $field->key, 'value' => $value], type: $type, field: $field, fieldValue: $value);
    }

    /**
     * Every document gets the business partners chosen by hand (one for a change, up to five back for an undo).
     *
     * @param  list<int>  $counterpartyIds
     */
    public static function toCounterparties(array $counterpartyIds): self
    {
        $ids = array_values(array_unique($counterpartyIds));
        sort($ids);
        if ($ids === []) {
            throw new LogicException('A manual choice needs a business partner; toAutomaticCounterparties() brings the automatic ones back.');
        }

        return new self(DocumentBatch::COUNTERPARTY_SET, count($ids) === 1 ? ['counterparty_id' => $ids[0]] : ['counterparty_ids' => $ids], counterpartyIds: $ids);
    }

    /**
     * Every document gets its automatic business partners back.
     */
    public static function toAutomaticCounterparties(): self
    {
        return new self(DocumentBatch::COUNTERPARTY_RESTORE, []);
    }

    /**
     * The same action as an undo of a change that wrote the value: a document is changed back only while it still
     * holds it (T12).
     */
    public function expecting(mixed $written): self
    {
        return new self($this->action, $this->value, $this->departmentId, $this->type, $this->field, $this->fieldValue, $this->counterpartyIds, true, $written);
    }

    /**
     * This action as the undo of a change of it (T12): the template from which every document of the undo gets its own
     * action by backTo(), from the value it had before the change and the value the change wrote (its item).
     */
    public function undoing(): self
    {
        return new self($this->action, $this->value, $this->departmentId, $this->type, $this->field, $this->fieldValue, $this->counterpartyIds, true);
    }

    /**
     * The undo of a change of this action for one document (T12, refinement 14): the value it had before ($before)
     * comes back while it still holds the value the change wrote ($written, expecting()): the department, the value
     * of the same field of the same type (null removes the key), the manual choice of before ({source: manual, ids}),
     * otherwise (automatic business partners or none before) the automatic ones.
     */
    public function backTo(mixed $before, mixed $written): self
    {
        $chosen = self::chosenBefore($before);
        $back = match ($this->action) {
            DocumentBatch::DEPARTMENT => self::toDepartment((int) $before),
            DocumentBatch::FIELD => self::toFieldValue($this->type(), $this->field(), $before),
            default => $chosen === [] ? self::toAutomaticCounterparties() : self::toCounterparties($chosen),
        };

        return $back->expecting($written);
    }

    /**
     * The action and its canonical value: what the fingerprint of a selection covers next to the ids.
     *
     * @return array{action: string, value: array<string, mixed>}
     */
    public function subject(): array
    {
        return ['action' => $this->action, 'value' => $this->value];
    }

    /**
     * Whether the action undoes a change.
     */
    public function isUndo(): bool
    {
        return $this->undo;
    }

    /**
     * The value the undone change wrote, null for an action that is no undo.
     */
    public function expected(): mixed
    {
        return $this->expected;
    }

    /**
     * The department of the action.
     */
    public function departmentId(): int
    {
        return $this->departmentId ?? throw new LogicException('Not an action of the department.');
    }

    /**
     * The type whose field the action changes.
     */
    public function type(): DocumentType
    {
        return $this->type ?? throw new LogicException('Not an action of a field.');
    }

    /**
     * The field of the current version of the type the action changes.
     */
    public function field(): DocumentTypeField
    {
        return $this->field ?? throw new LogicException('Not an action of a field.');
    }

    /**
     * The value of the field in its stored form, null when the field is cleared.
     */
    public function fieldValue(): mixed
    {
        return $this->fieldValue;
    }

    /**
     * The business partners of a manual choice, sorted; empty when the automatic ones come back.
     *
     * @return list<int>
     */
    public function counterpartyIds(): array
    {
        return $this->counterpartyIds;
    }

    /**
     * The business partners a document had chosen by hand before a change ({source, ids} of its item), empty when it
     * had automatic ones or none.
     *
     * @return list<int>
     */
    private static function chosenBefore(mixed $before): array
    {
        if (! is_array($before) || ($before['source'] ?? null) !== DocumentCounterparty::MANUAL || ! is_array($before['ids'] ?? null)) {
            return [];
        }

        return array_values(array_map('intval', $before['ids']));
    }
}
