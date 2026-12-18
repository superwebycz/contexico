<?php

namespace App\Http\Requests\Api;

use App\Documents\DocumentFilterLibrary;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * A personal filter of the Dokumenty list (milestone 26): the name (1–60 characters after trimming and collapsing
 * spaces), the criteria (an object in the shape of the query string of GET /api/documents) and the sort of a searched
 * text; no time zone. A new filter needs the name and the criteria; a change takes the name, the criteria (always with
 * the sort) or both. Only the shape is checked here: the criteria, the limit and the unique name are checked by
 * DocumentFilterLibrary.
 */
class DocumentFilterRequest extends FormRequest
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
        $name = ['required', 'string', 'max:'.DocumentFilterLibrary::MAX_NAME];
        $criteria = ['required', 'array'];
        $creating = $this->isMethod('POST');

        return [
            'name' => $creating ? $name : ['sometimes', ...$name],
            'criteria' => $creating ? $criteria : ['sometimes', ...$criteria],
            'sort' => ['nullable', Rule::in(DocumentFilterLibrary::SORTS)],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator) {
            if (! $this->isMethod('POST') && ! $this->has('name') && ! $this->has('criteria')) {
                $validator->errors()->add('criteria', __('dms.document_filters.errors.nothing'));
            }
            if ($this->has('sort') && ! $this->has('criteria')) {
                $validator->errors()->add('sort', __('dms.document_filters.errors.sort_alone'));
            }
        }];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'name' => __('dms.document_filters.attributes.name'),
            'criteria' => __('dms.document_filters.attributes.criteria'),
            'sort' => __('dms.document_filters.attributes.sort'),
        ];
    }

    /**
     * The criteria as given, for DocumentListCriteria::forStoring() through the library.
     *
     * @return array<array-key, mixed>
     */
    public function criteria(): array
    {
        return (array) $this->validated('criteria');
    }

    public function sort(): ?string
    {
        $sort = $this->validated('sort');

        return is_string($sort) ? $sort : null;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => DocumentFilterLibrary::normalizeName($this->input('name'))]);
        }
    }
}
