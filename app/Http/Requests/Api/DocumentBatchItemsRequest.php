<?php

namespace App\Http\Requests\Api;

use App\Models\DocumentBatchItem;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A page of the documents of a bulk change (milestone 31, T10, refinement 16): outcome, today only skipped (the
 * documents to correct in the detail), and the page, a whole number from 1 (the first page without it). The binding
 * of the route finds only a change of the reader, any change for an administrator.
 */
class DocumentBatchItemsRequest extends FormRequest
{
    /**
     * The binding of the change decides; nothing else to authorize.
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
        return [
            'outcome' => ['required', 'string', Rule::in([DocumentBatchItem::SKIPPED])],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /**
     * The names of the parameters in the messages.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['outcome' => __('dms.document_batches.attributes.outcome'), 'page' => __('dms.document_batches.attributes.page')];
    }

    /**
     * The page asked for, the first without one.
     */
    public function page(): int
    {
        return (int) ($this->validated('page') ?? 1);
    }
}
