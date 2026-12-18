<?php

namespace App\Http\Requests\Api;

use App\Documents\DocumentBatchException;
use App\Documents\DocumentBatchSettings;
use App\Documents\DocumentListCriteria;
use App\Models\DocumentBatch;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Routing\Route;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * A bulk change of documents (milestone 31, T4, T13): the selection (selection.mode ids with selection.ids, distinct
 * whole numbers, at most DocumentBatchSettings::MAX_LIMIT here and the limit of the settings later, or filter with
 * selection.filter, the criteria of the list as an object the criteria layer checks, and selection.tz, the zone of the
 * browser like tz of the list), the action and its value by the action ({department_id}, {document_type_id, key,
 * value}, {counterparty_id}, {} for the automatic business partners), and for the start, not for the dry run, the
 * expected_count and the fingerprint of the dry run. The parameters of the list are never named here (P-27). The dry
 * run of an undo (T12) carries only undo_of, the id of the change to undo, and nothing of a selection, an action or a
 * value; the start of a change never carries undo_of (an undo starts through DocumentBatchUndoRequest).
 *
 * The criteria of a filter are evaluated before the shape of the request is checked, so that a group, an anchor or a
 * business partner the user no longer reaches answers 404 before any 422 (T13); their own refusals (422 under
 * selection.filter.<key> or with a code of DocumentBatchException) wait for criteria(), after the checks of the state.
 */
class DocumentBatchRequest extends FormRequest
{
    private ?DocumentListCriteria $criteria = null;

    private ValidationException|DocumentBatchException|null $refusal = null;

    /**
     * Every signed-in user may ask; each document is checked by its own rules (R2).
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        if ($this->undoing()) {
            return ['undo_of' => ['required', 'integer:strict', 'min:1', 'prohibits:selection,action,value']];
        }

        return [
            'undo_of' => ['prohibited'],
            'selection' => ['required', 'array'],
            'selection.mode' => ['required', 'string', Rule::in(DocumentBatch::SELECTIONS)],
            'selection.ids' => ['exclude_unless:selection.mode,'.DocumentBatch::SELECTION_IDS, 'required', 'array', 'max:'.DocumentBatchSettings::MAX_LIMIT],
            ...($this->idsWithinCap() ? ['selection.ids.*' => ['exclude_unless:selection.mode,'.DocumentBatch::SELECTION_IDS, 'integer:strict', 'min:1', 'distinct']] : []),
            'selection.filter' => ['exclude_unless:selection.mode,'.DocumentBatch::SELECTION_FILTER, 'present', 'array'],
            'selection.tz' => ['nullable', 'string'],
            'action' => ['required', 'string', Rule::in(DocumentBatch::ACTIONS)],
            'value' => ['present', 'array'],
            'value.department_id' => ['exclude_unless:action,'.DocumentBatch::DEPARTMENT, 'required', 'integer:strict', 'min:1'],
            'value.document_type_id' => ['exclude_unless:action,'.DocumentBatch::FIELD, 'required', 'integer:strict', 'min:1'],
            'value.key' => ['exclude_unless:action,'.DocumentBatch::FIELD, 'required', 'string', 'max:255'],
            'value.value' => ['exclude_unless:action,'.DocumentBatch::FIELD, 'present'],
            'value.counterparty_id' => ['exclude_unless:action,'.DocumentBatch::COUNTERPARTY_SET, 'required', 'integer:strict', 'min:1'],
            ...($this->starting() ? [
                'expected_count' => ['required', 'integer:strict', 'min:0'],
                'fingerprint' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/'],
            ] : []),
        ];
    }

    /**
     * The names of the parts of the request in the messages.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        $names = [];
        foreach (['undo_of', 'selection', 'selection.mode', 'selection.ids', 'selection.ids.*', 'selection.filter', 'selection.tz', 'action', 'value', 'value.department_id', 'value.document_type_id', 'value.key', 'value.value', 'value.counterparty_id', 'expected_count', 'fingerprint'] as $attribute) {
            $names[$attribute] = __('dms.document_batches.attributes.'.str_replace(['.*', '.'], ['_each', '_'], $attribute));
        }

        return $names;
    }

    /**
     * The change whose undo the dry run shows (T12), null for the dry run of a change.
     */
    public function undoOf(): ?int
    {
        return $this->undoing() ? (int) $this->validated('undo_of') : null;
    }

    /**
     * How the documents are chosen: DocumentBatch::SELECTION_IDS or SELECTION_FILTER.
     */
    public function mode(): string
    {
        return (string) $this->validated('selection.mode');
    }

    /**
     * The ticked ids in the order given.
     *
     * @return list<int>
     */
    public function ids(): array
    {
        $ids = $this->validated('selection.ids');

        return is_array($ids) ? array_values(array_map('intval', $ids)) : [];
    }

    /**
     * The criteria of a filter, evaluated once before the shape of the request (T4); their refusal now.
     *
     * @throws ValidationException
     * @throws DocumentBatchException
     */
    public function criteria(): DocumentListCriteria
    {
        if ($this->refusal !== null) {
            throw $this->refusal;
        }

        return $this->criteria ?? throw new LogicException('The criteria of a filter are read only for a validated filter.');
    }

    /**
     * The action, one of DocumentBatch::ACTIONS.
     */
    public function action(): string
    {
        return (string) $this->validated('action');
    }

    /**
     * The value of the action in the shape checked here; the checks of the whole action come from DocumentBatchRules.
     *
     * @return array<array-key, mixed>
     */
    public function value(): array
    {
        $value = $this->validated('value');

        return is_array($value) ? $value : [];
    }

    /**
     * The number of documents the dry run gave for the start (expected_count).
     */
    public function expectedCount(): int
    {
        return (int) $this->validated('expected_count');
    }

    /**
     * The fingerprint of the selection the dry run gave for the start.
     */
    public function fingerprint(): string
    {
        return (string) $this->validated('fingerprint');
    }

    /**
     * Whether the request starts a change (anything but the dry run): only then it carries the expected count and the
     * fingerprint.
     */
    public function starting(): bool
    {
        $route = $this->route();

        return ! ($route instanceof Route && $route->getActionMethod() === 'preview');
    }

    /**
     * Whether the request is the dry run of an undo: the dry run with undo_of.
     */
    private function undoing(): bool
    {
        return ! $this->starting() && $this->has('undo_of');
    }

    /**
     * Whether the ticked ids are at most DocumentBatchSettings::MAX_LIMIT. A longer list is refused by its size alone,
     * without the rules of every id: distinct compares each id with all the others, so their cost grows with the square
     * of the length of the list.
     */
    private function idsWithinCap(): bool
    {
        $ids = $this->input('selection.ids');

        return ! is_array($ids) || count($ids) <= DocumentBatchSettings::MAX_LIMIT;
    }

    /**
     * Evaluates the criteria of a filter before the shape is checked (T13: 404 first); keeps their 422 for criteria(),
     * under selection.filter.<key> (the zone under selection.tz).
     */
    protected function prepareForValidation(): void
    {
        $user = $this->user();
        $selection = $this->input('selection');
        if (! $user instanceof User || $this->undoing() || ! is_array($selection) || ($selection['mode'] ?? null) !== DocumentBatch::SELECTION_FILTER || ! is_array($selection['filter'] ?? null)) {
            return;
        }
        $tz = is_string($selection['tz'] ?? null) && $selection['tz'] !== '' ? $selection['tz'] : null;
        try {
            $this->criteria = DocumentListCriteria::forBatch($selection['filter'], $user, $tz);
        } catch (ValidationException $e) {
            $errors = [];
            foreach ($e->errors() as $key => $messages) {
                $errors[$key === 'tz' ? 'selection.tz' : 'selection.filter.'.$key] = $messages;
            }
            $this->refusal = ValidationException::withMessages($errors);
        } catch (DocumentBatchException $e) {
            $this->refusal = $e;
        }
    }
}
