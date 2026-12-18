<?php

namespace Tests\Concerns;

use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

trait BuildsSearchData
{
    use BuildsFileTexts;

    protected function searchable(User $owner, string $name, ?string $searchText = null, ?DocumentType $type = null, ?Department $department = null, string $status = 'draft'): Document
    {
        $attributes = ['name' => $name, 'search_text' => $searchText, 'created_by' => $owner->id, 'status' => $status];

        if ($type !== null) {
            $attributes += ['document_type_id' => $type->id, 'type_version' => $type->version];
        }

        if ($department !== null) {
            $attributes['department_id'] = $department->id;
        }

        $document = Document::factory()->make($attributes);
        $document->forceFill($attributes)->save();

        return $document;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return TestResponse<Response>
     */
    protected function search(string $q, array $params = [], ?User $as = null): TestResponse
    {
        if ($as !== null) {
            Sanctum::actingAs($as);
        }

        return $this->getJson('/api/search?'.http_build_query(['q' => $q] + $params));
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return list<int>
     */
    protected function ids(TestResponse $response): array
    {
        return array_values(array_map(fn (array $hit) => (int) $hit['id'], (array) $response->json('data')));
    }

    /**
     * @param  list<array{text: string, match: bool}>  $snippet
     * @return list<string>
     */
    protected static function marked(array $snippet): array
    {
        return array_values(array_map(fn (array $f) => $f['text'], array_filter($snippet, fn (array $f) => $f['match'])));
    }

    /**
     * @param  list<array{text: string, match: bool}>  $snippet
     */
    protected static function plain(array $snippet): string
    {
        return implode('', array_map(fn (array $f) => $f['text'], $snippet));
    }
}
