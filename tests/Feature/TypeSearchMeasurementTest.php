<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\User;
use App\Search\LinkedSearch;
use App\Search\RelationQuery;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsLinks;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * Milestone 19, parts A1 and A2 measured on the set in tests/Fixtures/linking (searches_without_number): every query
 * "type + subject" in Czech and English (6 and 4) through the real API with type words read gives the chip of its type,
 * the expected direct hits and the documents found through a link with the documents they were found through; the
 * declared rest of each query is what the full text gets.
 */
class TypeSearchMeasurementTest extends TestCase
{
    use BuildsLinks, CommitsFulltextData;

    /**
     * @param  array<string, mixed>  $response
     * @return array<int, list<int>>
     */
    private static function through(array $response): array
    {
        $found = [];
        foreach ($response['found_through'] as $row) {
            $via = array_map('intval', array_column($row['through'], 'id'));
            sort($via);
            $found[(int) $row['id']] = $via;
        }
        ksort($found);

        return $found;
    }

    public function test_the_measurement_set_finds_the_expected_documents_and_documents_through_links_in_czech_and_english(): void
    {
        ['types' => $types, 'documents' => $documents, 'expected' => $expected] = $this->loadMeasurementSet($admin = User::factory()->admin()->create());
        $keys = array_flip(array_map(fn (Document $document) => $document->id, $documents));
        Sanctum::actingAs($admin);

        /** @var list<array{query: string, language: string, types: list<string>, rest: string, documents: list<string>, via_link: list<array{document: string, via: list<string>}>}> $searches */
        $searches = $expected['searches_without_number'];
        $this->assertSame(['cs' => 6, 'en' => 4], array_count_values(array_column($searches, 'language')));
        $vocabulary = app(LinkedSearch::class)->typeWords($admin);
        foreach ($searches as $search) {
            $this->assertSame($search['rest'], implode(' ', RelationQuery::parse($search['query'], $vocabulary)->subject), $search['query'].': the rest for the full text');
            $response = $this->getJson('/api/search?'.http_build_query(['q' => $search['query'], 'type_words' => 1, 'per_page' => 100]))->assertOk()->json();
            $this->assertSame(1, $response['meta']['last_page'], $search['query']);

            $chipTypes = array_merge(...array_map(fn (array $chip) => array_column($chip['document_types'], 'id'), $response['type_chips']));
            $wantedTypes = array_map(fn (string $kind) => $types[$kind]->id, $search['types']);
            $this->assertEqualsCanonicalizing($wantedTypes, $chipTypes, $search['query'].': the chip');

            $found = array_map(fn (int $id) => $keys[$id], array_map('intval', array_column($response['data'], 'id')));
            $this->assertEqualsCanonicalizing($search['documents'], $found, $search['query'].': the direct hits');

            $through = [];
            foreach (self::through($response) as $id => $via) {
                $names = array_map(fn (int $other) => $keys[$other], $via);
                sort($names);
                $through[$keys[$id]] = $names;
            }
            ksort($through);
            $wanted = [];
            foreach ($search['via_link'] as $row) {
                $names = $row['via'];
                sort($names);
                $wanted[$row['document']] = $names;
            }
            ksort($wanted);
            $this->assertSame($wanted, $through, $search['query'].': found through a link');
        }
    }
}
