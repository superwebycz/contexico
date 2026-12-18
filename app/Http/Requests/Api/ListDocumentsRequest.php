<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

class ListDocumentsRequest extends FormRequest
{
    public const SORTS = ['created_at', '-created_at', 'name', '-name', 'id', '-id'];

    /**
     * What a page of the list may carry besides the documents (with, a comma-separated list): the related documents
     * and the counterparties (milestone 22, part A7).
     */
    public const WITH = ['related', 'counterparty'];

    /**
     * The parameters of the request itself; everything else goes to DocumentListCriteria::fromParams() (milestone 23).
     */
    public const SHAPE = ['sort', 'per_page', 'page', 'with', 'tz'];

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
            'with' => ['nullable', 'string', 'regex:/^('.implode('|', self::WITH).')(,('.implode('|', self::WITH).'))*$/'],
            'sort' => ['nullable', Rule::in(self::SORTS)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.config('contexico.documents.max_per_page')],
            'page' => ['nullable', 'integer', 'min:1'],
            'tz' => ['nullable', 'string'],
        ];
    }

    /**
     * The filters of the list for DocumentListCriteria::fromParams(), without naming them.
     *
     * @return array<array-key, mixed>
     */
    public function filters(): array
    {
        return Arr::except((array) $this->query(), self::SHAPE);
    }

    /**
     * @return array{0: string, 1: 'asc'|'desc'}
     */
    public function sort(): array
    {
        $sort = $this->string('sort', '-created_at')->toString();

        return str_starts_with($sort, '-') ? [substr($sort, 1), 'desc'] : [$sort, 'asc'];
    }

    public function perPage(): int
    {
        return $this->filled('per_page') ? $this->integer('per_page') : (int) config('contexico.documents.per_page');
    }

    /**
     * Whether the page carries the extra (one of WITH) the comma-separated list with asks for.
     */
    public function includes(string $extra): bool
    {
        return in_array($extra, explode(',', $this->string('with')->toString()), true);
    }
}
