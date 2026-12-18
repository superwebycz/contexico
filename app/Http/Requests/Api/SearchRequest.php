<?php

namespace App\Http\Requests\Api;

use App\Enums\DocumentStatus;
use App\Models\User;
use App\Search\DocumentSearch;
use App\Search\LinkedSearch;
use App\Search\RelationQuery;
use App\Search\SearchFilters;
use App\Search\SearchQuery;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SearchRequest extends FormRequest
{
    private ?SearchQuery $parsed = null;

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
            'q' => ['nullable', 'required_without:related_to', 'string', 'max:'.config('contexico.search.max_query_length')],
            'related_to' => ['nullable', 'numeric', 'integer', 'min:1'],
            'context_document' => ['nullable', 'numeric', 'integer', 'min:1'],
            'document_type_id' => ['nullable', 'integer'],
            'department_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::enum(DocumentStatus::class)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.config('contexico.search.max_per_page')],
            'page' => ['nullable', 'integer', 'min:1'],
            'type_words' => ['nullable', 'boolean'],
            'literal' => ['nullable', 'boolean'],
            'only_type' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->has('q') || ! is_string($this->input('q'))) {
                return;
            }

            if ($this->searchQuery()->isEmpty() && ! ($this->findsNumbers() && RelationQuery::parse((string) $this->input('q'), [])->numbers !== []) && ! $this->onlyTypeWords()) {
                $validator->errors()->add('q', __('dms.search.errors.no_usable_term', ['min' => DocumentSearch::minTokenSize()]));
            }
        }];
    }

    /**
     * Whether a document number with only short groups ("PO-15") may pass on to the register (milestone 18); the
     * search answers 422 itself when nothing is found to search.
     */
    protected function findsNumbers(): bool
    {
        return true;
    }

    /**
     * Whether the Search page asks for type words to be read (milestone 19, part A1): not with Hledat doslovně, a type
     * chosen in the form, Najít související or text in quotes.
     */
    protected function readsTypes(): bool
    {
        return $this->boolean('type_words') && ! $this->boolean('literal') && ! $this->filled('document_type_id') && ! $this->filled('related_to')
            && ! str_contains((string) $this->input('q'), '"');
    }

    /**
     * A query of nothing but a type word of the user ("smlouvy", the short "PO") is not refused when type words are
     * read: it answers with the chip and no hits. A query that goes the ways of milestone 18 instead (a demonstrative,
     * a sentence about links from the header of a detail: "PO for this", "k PO") is refused as without type words.
     */
    private function onlyTypeWords(): bool
    {
        $user = $this->user();
        if (! $this->readsTypes() || ! $user instanceof User) {
            return false;
        }
        $search = app(LinkedSearch::class);
        $text = (string) $this->input('q');
        $query = RelationQuery::parse($text, $search->vocabulary($user));

        return ! $query->demonstrative && ! ($this->filled('context_document') && $query->aboutLinks())
            && RelationQuery::parse($text, $search->typeWords($user))->typeMatches !== [];
    }

    public function searchQuery(): SearchQuery
    {
        return $this->parsed ??= SearchQuery::parse((string) $this->input('q'), DocumentSearch::minTokenSize());
    }

    public function filters(): SearchFilters
    {
        return new SearchFilters(
            $this->filled('document_type_id') ? $this->integer('document_type_id') : null,
            $this->filled('department_id') ? $this->integer('department_id') : null,
            $this->filled('status') ? $this->string('status')->toString() : null,
        );
    }

    public function perPage(): int
    {
        return $this->filled('per_page') ? $this->integer('per_page') : (int) config('contexico.search.per_page');
    }

    public function page(): int
    {
        return $this->filled('page') ? $this->integer('page') : 1;
    }
}
