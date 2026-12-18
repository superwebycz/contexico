<?php

namespace App\Http\Requests\Api;

use App\Documents\DocumentFilterLibrary;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A new order of the own personal filters: at most DocumentFilterLibrary::LIMIT different whole numbers. That they are
 * exactly the filters of the user, each once, DocumentFilterLibrary checks under the lock of the owner.
 */
class ReorderDocumentFiltersRequest extends FormRequest
{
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
            'ids' => ['required', 'array', 'max:'.DocumentFilterLibrary::LIMIT],
            'ids.*' => ['integer', 'distinct'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['ids' => __('dms.document_filters.attributes.ids'), 'ids.*' => __('dms.document_filters.attributes.ids')];
    }

    /**
     * @return list<int>
     */
    public function ids(): array
    {
        return array_values(array_map('intval', (array) $this->validated('ids')));
    }
}
