<?php

namespace App\Documents;

use App\Enums\DocumentBatchReason;
use App\Models\Document;
use App\Models\DocumentBatch;
use App\Models\DocumentCounterparty;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;

/**
 * The rules of a bulk change of documents (milestone 31, T5, P0-T5): the checks of the whole action before any document
 * and the one check of a document, which the dry run and the processing under the lock of the document both call, so a
 * change never stores what the detail would refuse. Every rule comes from DocumentEditRules (the policy, the state,
 * the department, the schema of the type version, the validation of the metadata) and from Counterparties (the manual
 * choice and its comparison); nothing is converted or compared here by itself. One instance serves one run: the
 * schema of a type version, the switch of business partners of a type and the check of a choice are read once.
 */
final class DocumentBatchRules
{
    /**
     * The switch of business partners by type.
     *
     * @var array<int, bool>
     */
    private array $switchedOn = [];

    /**
     * Why a manual choice cannot be made (null when it can), by the sorted ids of the choice.
     *
     * @var array<string, DocumentBatchReason|null>
     */
    private array $choices = [];

    /**
     * The rules of the detail, the business partners and the types the role allows.
     */
    public function __construct(private readonly DocumentEditRules $rules, private readonly Counterparties $counterparties, private readonly DocumentAccess $access) {}

    /**
     * The state the action needs (409, T13): the actions of the business partners need Naše firma
     * (our_company_missing).
     *
     * @throws DocumentBatchException
     */
    public function guard(string $action): void
    {
        if (in_array($action, [DocumentBatch::COUNTERPARTY_SET, DocumentBatch::COUNTERPARTY_RESTORE], true) && $this->counterparties->ourCompanyMissing()) {
            throw new DocumentBatchException('our_company_missing', 409);
        }
    }

    /**
     * The action with its value after the checks of the whole action (422, T5): the department exists and is active
     * (department_inactive); the type of a field is one the role of the user allows (field_type_needed), the key is a
     * field of its current version (field_unknown) and the value fits that field as the detail validates it (errors
     * under value.value, a number given as text "1250" too); the business partner is one the user sees
     * (partner_not_found) and holds no identifier of Naše firma (ours). The workflow of the department is not checked,
     * as in the detail. $value has the shape the request checked.
     *
     * @param  array<array-key, mixed>  $value
     *
     * @throws DocumentBatchException
     * @throws ValidationException
     */
    public function action(User $user, string $action, array $value): DocumentBatchAction
    {
        return match ($action) {
            DocumentBatch::DEPARTMENT => $this->departmentAction((int) ($value['department_id'] ?? 0)),
            DocumentBatch::FIELD => $this->fieldAction($user, (int) ($value['document_type_id'] ?? 0), (string) ($value['key'] ?? ''), $value['value'] ?? null),
            DocumentBatch::COUNTERPARTY_SET => $this->counterpartyAction($user, (int) ($value['counterparty_id'] ?? 0)),
            DocumentBatch::COUNTERPARTY_RESTORE => DocumentBatchAction::toAutomaticCounterparties(),
            default => throw new InvalidArgumentException('Unknown action of a bulk change: '.$action),
        };
    }

    /**
     * The action of a change as its start checked it, rebuilt from its stored value for a part in the queue (T9):
     * without the checks of the whole action again (a department made inactive or a business partner no longer
     * available meanwhile skips each document by its own check); the field is the one of the newest version of the
     * type that has the key (DocumentEditRules::newestField()). An undo (T12) has no value of its own: it is the action
     * of the change it undoes as an undo (DocumentBatchAction::undoing()), from which the processing gives each
     * document its own action with the values of its item (DocumentBatchAction::backTo()).
     *
     * @throws LogicException for a field no version of its type has
     */
    public function stored(DocumentBatch $batch): DocumentBatchAction
    {
        if ($batch->isUndo()) {
            return $this->stored($batch->original()->firstOrFail())->undoing();
        }
        $value = $batch->value;

        return match ($batch->action) {
            DocumentBatch::DEPARTMENT => DocumentBatchAction::toDepartment((int) ($value['department_id'] ?? 0)),
            DocumentBatch::FIELD => $this->storedField((int) ($value['document_type_id'] ?? 0), (string) ($value['key'] ?? ''), $value['value'] ?? null),
            DocumentBatch::COUNTERPARTY_SET => DocumentBatchAction::toCounterparties([(int) ($value['counterparty_id'] ?? 0)]),
            default => DocumentBatchAction::toAutomaticCounterparties(),
        };
    }

    /**
     * The undo of a change (T12): the documents it changed with the values of their items and its action as an undo,
     * rebuilt from its stored value as for a part in the queue (stored()); whether the change may be undone is asked
     * of DocumentBatch::undoableBy().
     */
    public function undo(DocumentBatch $original): DocumentBatchUndo
    {
        return DocumentBatchUndo::of($original, $this->stored($original)->undoing());
    }

    /**
     * The check of one document, the same in the dry run and under the lock of the document in the processing (T5,
     * T7): whether the action changes it, finds it unchanged or skips it, in this order: forbidden (the policy update,
     * for the business partners the policy counterparty); for the department and a field state (neither a draft nor a
     * rejected one); for a field other_type, field_missing and field_type_differs (by the field of the document's type
     * version); for the business partners counterparties_off (the switch of the type, read once per type); then the
     * document is unchanged when it already holds the value, before any validation of the value; for an undo
     * changed_since when it no longer holds what the change wrote (T12); for a field invalid_value (the changed field
     * fails, for an undo emptying a required field required_field) or other_field_invalid (refinement 6: the whole
     * metadata after the change is validated as in the detail); for the department department_inactive; for a manual
     * choice partner_unavailable and ours. The processing passes the row it locked; the business partners lock their
     * counterparties before the rows of the document, as merge() does.
     */
    public function check(User $user, Document $document, DocumentBatchAction $action): DocumentBatchVerdict
    {
        return match ($action->action) {
            DocumentBatch::DEPARTMENT => $this->checkDepartment($user, $document, $action),
            DocumentBatch::FIELD => $this->checkField($user, $document, $action),
            default => $this->checkCounterparties($user, $document, $action),
        };
    }

    /**
     * Why a document refused the value (T5, T7): invalid_value when the errors name the changed field (for an undo that
     * empties a required field required_field), other_field_invalid when only other fields of the document fail
     * (refinement 6; also for an action of no field). The check of a document and the processing, which maps a
     * refusal of a service to its reason, share it.
     */
    public function invalidReason(DocumentBatchAction $action, ValidationException $refusal): DocumentBatchReason
    {
        $key = $action->action === DocumentBatch::FIELD ? 'metadata.'.$action->field()->key : null;
        $own = array_filter(array_keys($refusal->errors()), fn (string $error) => $key !== null && ($error === $key || str_starts_with($error, $key.'.')));

        return match (true) {
            $own === [] => DocumentBatchReason::OtherFieldInvalid,
            $action->isUndo() && $action->fieldValue() === null => DocumentBatchReason::RequiredField,
            default => DocumentBatchReason::InvalidValue,
        };
    }

    /**
     * The target department exists and is active.
     *
     * @throws DocumentBatchException
     */
    private function departmentAction(int $departmentId): DocumentBatchAction
    {
        if (! $this->rules->activeDepartment($departmentId)) {
            throw new DocumentBatchException('department_inactive', field: 'value.department_id');
        }

        return DocumentBatchAction::toDepartment($departmentId);
    }

    /**
     * The type, the field of its current version and the value in its stored form.
     *
     * @throws DocumentBatchException
     * @throws ValidationException
     */
    private function fieldAction(User $user, int $typeId, string $key, mixed $value): DocumentBatchAction
    {
        $type = DocumentType::query()->find($typeId);
        if (! $type instanceof DocumentType || ! $this->access->allowsType($user, $type->id)) {
            throw new DocumentBatchException('field_type_needed', field: 'value.document_type_id');
        }
        $field = $this->rules->currentField($type, $key) ?? throw new DocumentBatchException('field_unknown', field: 'value.key');
        try {
            $stored = $this->rules->validateValue($type, $key, $value);
        } catch (ValidationException $e) {
            $prefix = 'metadata.'.$key;
            $errors = [];
            foreach ($e->errors() as $error => $messages) {
                $errors['value.value'.substr($error, strlen($prefix))] = $messages;
            }

            throw ValidationException::withMessages($errors);
        }

        return DocumentBatchAction::toFieldValue($type, $field, $stored);
    }

    /**
     * The action of a field of a started change: its type, the field of the newest version that has the key, and the
     * value in the stored form the start validated.
     *
     * @throws LogicException for a field no version of the type has
     */
    private function storedField(int $typeId, string $key, mixed $value): DocumentBatchAction
    {
        $type = DocumentType::query()->findOrFail($typeId);
        $field = $this->rules->newestField($type, $key) ?? throw new LogicException('No version of the type has the field '.$key.'.');

        return DocumentBatchAction::toFieldValue($type, $field, $value);
    }

    /**
     * The business partner the user sees (a merged one as its target), holding no identifier of Naše firma.
     *
     * @throws DocumentBatchException
     */
    private function counterpartyAction(User $user, int $counterpartyId): DocumentBatchAction
    {
        try {
            return DocumentBatchAction::toCounterparties($this->counterparties->checkChoice($user, [$counterpartyId]));
        } catch (CounterpartyException $refusal) {
            throw new DocumentBatchException($refusal->errorCode === 'ours' ? 'ours' : 'partner_not_found', field: 'value.counterparty_id');
        }
    }

    /**
     * The check of a document for the department.
     */
    private function checkDepartment(User $user, Document $document, DocumentBatchAction $action): DocumentBatchVerdict
    {
        $refusal = $this->refusal($this->rules->refusal($user, $document));
        $target = $action->departmentId();
        $current = (int) $document->department_id;

        return match (true) {
            $refusal !== null => DocumentBatchVerdict::skipped($refusal),
            $current === $target => DocumentBatchVerdict::unchanged(),
            $action->isUndo() && $current !== $action->expected() => DocumentBatchVerdict::skipped(DocumentBatchReason::ChangedSince),
            ! $this->rules->departmentAllowed($document, $target) => DocumentBatchVerdict::skipped(DocumentBatchReason::DepartmentInactive),
            default => DocumentBatchVerdict::change($current, $target),
        };
    }

    /**
     * The check of a document for a field.
     */
    private function checkField(User $user, Document $document, DocumentBatchAction $action): DocumentBatchVerdict
    {
        $refusal = $this->refusal($this->rules->refusal($user, $document));
        if ($refusal !== null) {
            return DocumentBatchVerdict::skipped($refusal);
        }
        if ($document->document_type_id !== $action->type()->id) {
            return DocumentBatchVerdict::skipped(DocumentBatchReason::OtherType);
        }
        $key = $action->field()->key;
        $field = $this->rules->fieldOf($document, $key);
        if ($field === null) {
            return DocumentBatchVerdict::skipped(DocumentBatchReason::FieldMissing);
        }
        if ($field->data_type !== $action->field()->data_type) {
            return DocumentBatchVerdict::skipped(DocumentBatchReason::FieldTypeDiffers);
        }
        $value = $action->fieldValue();
        if ($this->rules->holds($document, $key, $value)) {
            return DocumentBatchVerdict::unchanged();
        }
        if ($action->isUndo() && ! $this->rules->holds($document, $key, $action->expected())) {
            return DocumentBatchVerdict::skipped(DocumentBatchReason::ChangedSince);
        }
        try {
            $metadata = $this->rules->validateChange($document, $key, $value);
        } catch (ValidationException $e) {
            return DocumentBatchVerdict::skipped($this->invalidReason($action, $e));
        }

        return DocumentBatchVerdict::change($document->metadata[$key] ?? null, $metadata[$key] ?? null, $metadata);
    }

    /**
     * The check of a document for the business partners: the counterparties of a choice are locked (wouldChange())
     * before anything reads the rows of the document.
     */
    private function checkCounterparties(User $user, Document $document, DocumentBatchAction $action): DocumentBatchVerdict
    {
        if ($this->rules->counterpartyRefusal($user, $document) !== null) {
            return DocumentBatchVerdict::skipped(DocumentBatchReason::Forbidden);
        }
        if (! ($this->switchedOn[$document->document_type_id] ??= (bool) DocumentType::query()->whereKey($document->document_type_id)->value('counterparties'))) {
            return DocumentBatchVerdict::skipped(DocumentBatchReason::CounterpartiesOff);
        }
        $ids = $action->counterpartyIds();
        $changes = $ids === [] ? $this->counterparties->manualChoice($document->id) !== null : $this->counterparties->wouldChange($document, $ids);
        if (! $changes) {
            return DocumentBatchVerdict::unchanged();
        }
        if ($action->isUndo() && ! $this->stillWritten($document, $action->expected())) {
            return DocumentBatchVerdict::skipped(DocumentBatchReason::ChangedSince);
        }
        $problem = $ids === [] ? null : $this->choiceProblem($user, $ids);

        return $problem === null ? DocumentBatchVerdict::change() : DocumentBatchVerdict::skipped($problem);
    }

    /**
     * Whether the document still has the business partners an undone change wrote (T12): exactly its manual choice
     * (a merged one counted as its target), or no manual choice after the automatic ones came back.
     */
    private function stillWritten(Document $document, mixed $written): bool
    {
        $source = is_array($written) ? ($written['source'] ?? null) : null;
        $ids = is_array($written) && is_array($written['ids'] ?? null) ? array_values(array_map('intval', $written['ids'])) : [];

        return $source === DocumentCounterparty::MANUAL ? $this->counterparties->hasManualChoice($document->id, $ids) : $this->counterparties->manualChoice($document->id) === null;
    }

    /**
     * Why the user cannot choose the business partners now (partner_unavailable, ours), null when the choice holds;
     * checked once per choice and run.
     *
     * @param  list<int>  $ids
     */
    private function choiceProblem(User $user, array $ids): ?DocumentBatchReason
    {
        $at = implode(',', $ids);
        if (! array_key_exists($at, $this->choices)) {
            try {
                $this->counterparties->checkChoice($user, $ids);
                $this->choices[$at] = null;
            } catch (CounterpartyException $refusal) {
                $this->choices[$at] = $refusal->errorCode === 'ours' ? DocumentBatchReason::Ours : DocumentBatchReason::PartnerUnavailable;
            }
        }

        return $this->choices[$at];
    }

    /**
     * The reason of a refusal of DocumentEditRules.
     */
    private function refusal(?string $refusal): ?DocumentBatchReason
    {
        return match ($refusal) {
            DocumentEditRules::FORBIDDEN => DocumentBatchReason::Forbidden,
            DocumentEditRules::STATE => DocumentBatchReason::State,
            default => null,
        };
    }
}
