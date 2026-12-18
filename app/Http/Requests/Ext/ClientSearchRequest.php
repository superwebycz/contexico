<?php

namespace App\Http\Requests\Ext;

use App\Http\Requests\Api\SearchRequest;

/**
 * The same query rules as the web search without the links of milestone 18 (no related_to, no context_document, q
 * required) and without the type words of milestone 19 (no type_words, no literal, no only_type); paging by an opaque
 * cursor instead of page numbers.
 */
class ClientSearchRequest extends SearchRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $rules = parent::rules();
        unset($rules['per_page'], $rules['page'], $rules['related_to'], $rules['context_document'], $rules['type_words'], $rules['literal'], $rules['only_type']);

        return [
            ...$rules,
            'q' => ['required', 'string', 'max:'.config('contexico.search.max_query_length')],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.config('contexico.ext_api.page_max')],
            'cursor' => ['nullable', 'string', 'max:40'],
        ];
    }

    /**
     * The external search stays as in milestone 9: full text only, no register of numbers.
     */
    protected function findsNumbers(): bool
    {
        return false;
    }

    /**
     * Nor are type words read.
     */
    protected function readsTypes(): bool
    {
        return false;
    }
}
