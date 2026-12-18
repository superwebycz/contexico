<?php

namespace Tests\Feature;

use App\Enums\ExtractionStatus;
use App\Models\AuditEvent;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use App\Search\DocumentSearch;
use App\Search\SearchFilters;
use App\Search\SearchQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsSearchData;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

class SearchApiTest extends TestCase
{
    use BuildsSearchData, CommitsFulltextData;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('documents');
        $this->user = User::factory()->create(['name' => 'Hledač']);
        $this->onlyOwnDocuments();
        Sanctum::actingAs($this->user);
    }

    public function test_search_requires_authentication(): void
    {
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', '')->getJson('/api/search?q=smlouva')->assertUnauthorized();
    }

    public function test_search_accepts_only_get(): void
    {
        foreach (['postJson', 'putJson', 'patchJson', 'deleteJson'] as $method) {
            $this->{$method}('/api/search?q=smlouva')->assertStatus(405);
        }
    }

    public function test_hit_in_the_name_has_the_exact_shape(): void
    {
        $type = DocumentType::factory()->create(['name' => 'Smlouvy']);
        $department = Department::factory()->create(['name' => 'Právní']);
        $document = $this->searchable($this->user, 'Nájemní smlouva Brno', null, $type, $department);

        $this->search('smlouva')->assertOk()->assertExactJson([
            'data' => [[
                'id' => $document->id,
                'name' => 'Nájemní smlouva Brno',
                'status' => 'draft',
                'document_type' => ['id' => $type->id, 'name' => 'Smlouvy', 'color' => $type->color, 'icon' => $type->icon],
                'department' => ['id' => $department->id, 'name' => 'Právní'],
                'author' => ['id' => $this->user->id, 'name' => 'Hledač'],
                'first_file' => null,
                'matched_in' => [['source' => 'name']],
                'snippet' => [
                    ['text' => 'Nájemní ', 'match' => false],
                    ['text' => 'smlouva', 'match' => true],
                    ['text' => ' Brno', 'match' => false],
                ],
            ]],
            'links' => $this->search('smlouva')->json('links'),
            'meta' => $this->search('smlouva')->json('meta'),
            'linked' => [],
            'context' => null,
            'context_needed' => false,
            'searched_text' => true,
            'type_chips' => [],
            'type_offers' => [],
            'found_through' => [],
        ]);
        $this->search('smlouva')->assertJsonPath('meta.total', 1)->assertJsonPath('meta.per_page', 20)->assertJsonPath('meta.current_page', 1);
    }

    public function test_hit_in_metadata_reports_metadata_and_snippet_from_search_text(): void
    {
        $document = $this->searchable($this->user, 'Faktura', 'FV-2026-0042 1250 CZK 2026-03-01 transfer');

        $hit = $this->search('0042')->assertOk()->json('data.0');

        $this->assertSame($document->id, $hit['id']);
        $this->assertSame([['source' => 'metadata']], $hit['matched_in']);
        $this->assertSame(['0042'], self::marked($hit['snippet']));
    }

    public function test_hit_in_an_attachment_reports_the_file_and_snippet_from_its_text(): void
    {
        $document = $this->searchable($this->user, 'Doklad bez shody');
        $file = $this->indexedFile($document, 'Úvod. Kontrolní slovo borůvkovník je uprostřed textu. Závěr.', 'scan <1>.pdf');

        $hit = $this->search('borůvkovník')->assertOk()->json('data.0');

        $this->assertSame([['source' => 'file', 'file_id' => $file->id, 'name' => 'scan <1>.pdf']], $hit['matched_in']);
        $this->assertSame(['borůvkovník'], self::marked($hit['snippet']));
        $this->assertSame('Úvod. Kontrolní slovo borůvkovník je uprostřed textu. Závěr.', self::plain($hit['snippet']));
    }

    public function test_document_is_listed_once_with_every_source_of_the_match(): void
    {
        $document = $this->searchable($this->user, 'Smlouva o dílo', 'smlouva 2026');
        $first = $this->indexedFile($document, 'text smlouva první', 'a.pdf');
        $second = $this->indexedFile($document, 'text smlouva druhá', 'b.pdf');
        $this->indexedFile($document, 'nic společného', 'c.pdf');

        $response = $this->search('smlouva')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 1);

        $this->assertSame([
            ['source' => 'name'],
            ['source' => 'metadata'],
            ['source' => 'file', 'file_id' => $first->id, 'name' => 'a.pdf'],
            ['source' => 'file', 'file_id' => $second->id, 'name' => 'b.pdf'],
        ], $response->json('data.0.matched_in'));
        $this->assertSame([$document->id], $this->ids($response));
    }

    public function test_search_ignores_case_and_diacritics_in_both_directions(): void
    {
        $accented = $this->searchable($this->user, 'Příběh žluťoučkého koně');
        $plain = $this->searchable($this->user, 'Pribeh bez hacku');

        $this->assertEqualsCanonicalizing([$accented->id, $plain->id], $this->ids($this->search('pribeh')));
        $this->assertEqualsCanonicalizing([$accented->id, $plain->id], $this->ids($this->search('PŘÍBĚH')));
        $this->assertSame([$accented->id], $this->ids($this->search('ZLUTOUCKEHO')));
        $this->assertSame(['Příběh', 'žluťoučkého'], self::marked($this->search('pribeh zlutouckeho')->json('data.0.snippet')));
    }

    public function test_diacritics_insensitive_search_in_attachment_text_highlights_the_original_word(): void
    {
        $document = $this->searchable($this->user, 'Sken');
        $this->indexedFile($document, 'Kontrolní slovo: šafránovník a žluťoučký kůň');

        $hit = $this->search('safranovnik')->assertOk()->json('data.0');

        $this->assertSame($document->id, $hit['id']);
        $this->assertSame(['šafránovník'], self::marked($hit['snippet']));
    }

    public function test_words_are_prefix_matched(): void
    {
        $document = $this->searchable($this->user, 'Smlouva o nájmu');

        $this->assertSame([$document->id], $this->ids($this->search('smlou')));
        $this->assertSame(['Smlouva'], self::marked($this->search('smlou')->json('data.0.snippet')));
        $this->assertSame([], $this->ids($this->search('louva')), 'Only prefixes match, not inner parts of words.');
    }

    public function test_documents_with_every_word_come_first_then_those_with_a_part_of_them(): void
    {
        $both = $this->searchable($this->user, 'alfa beta');
        $one = $this->searchable($this->user, 'alfa gama');

        $this->assertSame([$both->id, $one->id], $this->ids($this->search('alfa beta')));
        $this->assertEqualsCanonicalizing([$both->id, $one->id], $this->ids($this->search('alfa delta')));
        $this->assertSame([], $this->ids($this->search('delta')));
        $this->assertSame([$both->id], $this->ids($this->search('alfa "beta"')), 'A phrase in quotes stays required.');
    }

    public function test_other_forms_of_a_word_find_the_document_in_czech_and_english(): void
    {
        $czech = $this->searchable($this->user, 'Dodávka: svářečská kukla automatická');
        $english = $this->searchable($this->user, 'Invoice for carpet cleaning');

        $this->assertSame([$czech->id], $this->ids($this->search('svářečské kukly')));
        $this->assertSame([$czech->id], $this->ids($this->search('dodávky')));
        $this->assertSame([$english->id], $this->ids($this->search('invoices')));
        $this->assertSame([$english->id], $this->ids($this->search('cleaned carpets')));
        $this->assertSame([], $this->ids($this->search('"svářečské kukly"')), 'A phrase in quotes stays exact.');
    }

    public function test_quoted_text_is_an_exact_phrase(): void
    {
        $exact = $this->searchable($this->user, 'Žluťoučký kůň úpěl');
        $reversed = $this->searchable($this->user, 'Kůň žluťoučký úpěl');

        $this->assertEqualsCanonicalizing([$exact->id, $reversed->id], $this->ids($this->search('žluťoučký kůň')));
        $this->assertSame([$exact->id], $this->ids($this->search('"zlutoucky kun"')));
        $this->assertSame(['Žluťoučký kůň'], self::marked($this->search('"zlutoucky kun"')->json('data.0.snippet')));
        $this->assertSame([$exact->id], $this->ids($this->search('"zlutoucky kun" upel')));
    }

    public function test_user_supplied_operators_are_not_interpreted(): void
    {
        $document = $this->searchable($this->user, 'Smlouva dodavatel');

        $this->assertSame([$document->id], $this->ids($this->search('smlouva -dodavatel')), 'Minus does not exclude.');
        $this->assertSame([$document->id], $this->ids($this->search('+smlouva ~dodavatel*')));
        $this->assertSame([$document->id], $this->ids($this->search('(smlouva) <dodavatel>')));
        $this->assertSame([$document->id], $this->ids($this->search('smlouva@3')));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function hostileQueries(): array
    {
        return [
            'sql injection' => ["' OR 1=1 --"],
            'sql union' => ["abc' UNION SELECT password FROM users --"],
            'all operators' => ['+ - < > ( ) ~ * " @'],
            'unbalanced quote' => ['"smlouva dodavatel'],
            'three quotes' => ['"a" "smlouva'],
            'operators around words' => ['+"smlouva" -(dodavatel) ~x* @8'],
            'backslashes' => ['smlouva\\\\ \\"'],
            'percent and underscore' => ['smlouva% _dodavatel'],
            'emoji' => ['smlouva 📄🔥'],
            'only emoji' => ['📄🔥'],
            'nul byte' => ["smlouva\0dodavatel"],
            'unicode letters' => ['Ελληνικά 日本語 smlouva'],
            'html' => ['<script>alert(1)</script> smlouva'],
            'long word' => [str_repeat('x', 150)],
            'max length' => [str_repeat('smlouva ', 25)],
        ];
    }

    #[DataProvider('hostileQueries')]
    public function test_hostile_queries_never_fail_on_the_server_and_never_leak(string $query): void
    {
        $foreign = $this->searchable(User::factory()->create(), 'Smlouva dodavatel cizí');
        $own = $this->searchable($this->user, 'Smlouva dodavatel moje');

        $response = $this->search($query);

        $this->assertContains($response->status(), [200, 422], 'Status '.$response->status());

        if ($response->status() === 200) {
            $this->assertNotContains($foreign->id, $this->ids($response));
            $this->assertLessThanOrEqual(1, (int) $response->json('meta.total'));
        } else {
            $response->assertJsonValidationErrors('q');
        }

        $this->assertNotNull(Document::query()->find($own->id), 'Nothing was deleted.');
    }

    public function test_sql_injection_returns_nothing_and_does_not_widen_the_result(): void
    {
        $this->searchable(User::factory()->create(), 'OR cizí doklad');

        $this->search("' OR 1=1 --")->assertUnprocessable()->assertJsonValidationErrors('q');
        $this->assertSame([], $this->ids($this->search("smlouva' OR 'x'='x")));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidQueries(): array
    {
        return [
            'missing' => [[]],
            'empty' => [['q' => '']],
            'spaces' => [['q' => '   ']],
            'too long' => [['q' => str_repeat('a', 201)]],
            'too long after trim keeps 200' => [['q' => str_repeat('b', 201).'  ']],
            'array' => [['q' => ['smlouva']]],
            'only operators' => [['q' => '+-<>()~*"@']],
            'only short words' => [['q' => 'a ab cd']],
            'only quotes' => [['q' => '"" ""']],
            'short phrase' => [['q' => '"a b"']],
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     */
    #[DataProvider('invalidQueries')]
    public function test_invalid_queries_are_rejected(array $params): void
    {
        $this->getJson('/api/search?'.http_build_query($params))->assertUnprocessable()->assertJsonValidationErrors('q');
    }

    public function test_query_without_usable_word_has_a_clear_message(): void
    {
        $this->search('ab')->assertUnprocessable()->assertJsonPath('errors.q.0', 'Zadejte alespoň jedno slovo o délce alespoň 3 znaků.');
        $this->withHeader('Accept-Language', 'en')->search('+-')->assertUnprocessable()->assertJsonValidationErrors('q');
    }

    public function test_query_of_exactly_200_characters_and_trimmed_spaces_are_accepted(): void
    {
        $document = $this->searchable($this->user, 'smlouva');

        $this->search(str_pad('smlouva', 200, ' x'))->assertOk();
        $this->assertSame([$document->id], $this->ids($this->search('   smlouva   ')));
        $this->search(str_repeat('abc ', 50))->assertOk()->assertJsonPath('meta.total', 0);
        $this->search(str_repeat('a', 200))->assertUnprocessable()->assertJsonValidationErrors('q');
    }

    public function test_short_words_are_ignored_but_the_rest_is_searched(): void
    {
        $document = $this->searchable($this->user, 'Smlouva o dílo');

        $this->assertSame([$document->id], $this->ids($this->search('o smlouva x')));
        $this->assertSame(3, DocumentSearch::minTokenSize());
    }

    public function test_innodb_stopwords_do_not_empty_the_result(): void
    {
        $document = $this->searchable($this->user, 'Smlouva for the supplier');

        $this->assertSame([$document->id], $this->ids($this->search('smlouva the for')));
        $this->assertSame([$document->id], $this->ids($this->search('"smlouva for the"')));
        $this->search('the with')->assertUnprocessable()->assertJsonValidationErrors('q');
    }

    public function test_attachments_that_are_removed_or_not_done_are_never_found(): void
    {
        $document = $this->searchable($this->user, 'Neutralni nazev');
        $removed = $this->indexedFile($document, 'odebranyobsah');
        $removed->forceFill(['removed_at' => now()])->save();
        $this->indexedFile($document, 'odebranystav', 'x.pdf', ExtractionStatus::Removed);
        $this->indexedFile($document, 'cekajicistav', 'y.pdf', ExtractionStatus::Pending);
        $this->indexedFile($document, 'chybnystav', 'z.pdf', ExtractionStatus::Failed);

        foreach (['odebranyobsah', 'odebranystav', 'cekajicistav', 'chybnystav'] as $word) {
            $this->search($word)->assertOk()->assertJsonPath('meta.total', 0);
        }
    }

    public function test_removing_an_attachment_through_the_api_removes_it_from_the_search(): void
    {
        $document = $this->searchable($this->user, 'Doklad s prilohou');
        $file = $this->indexedFile($document, 'jedinecneslovo v priloze');
        $this->assertSame([$document->id], $this->ids($this->search('jedinecneslovo')));

        $this->deleteJson("/api/documents/{$document->id}/files/{$file->id}")->assertNoContent();

        $this->search('jedinecneslovo')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_results_are_ordered_by_relevance_then_newest_then_id(): void
    {
        Carbon::setTestNow('2026-05-01 10:00:00');
        $old = $this->searchable($this->user, 'faktura');
        Carbon::setTestNow('2026-05-02 10:00:00');
        $newA = $this->searchable($this->user, 'faktura');
        $newB = $this->searchable($this->user, 'faktura');
        $strong = $this->searchable($this->user, 'faktura', 'faktura faktura faktura');
        $this->indexedFile($strong, str_repeat('faktura ', 30));
        Carbon::setTestNow();

        $ids = $this->ids($this->search('faktura'));

        $this->assertSame($strong->id, $ids[0], 'The most relevant document is first.');
        $this->assertSame([$newB->id, $newA->id, $old->id], array_slice($ids, 1));
    }

    public function test_pagination_covers_every_hit_exactly_once(): void
    {
        $ids = [];

        foreach (range(1, 7) as $i) {
            $ids[] = $this->searchable($this->user, "strankovani $i")->id;
        }

        $seen = [];

        foreach ([1, 2, 3] as $page) {
            $response = $this->search('strankovani', ['per_page' => 3, 'page' => $page])->assertOk()
                ->assertJsonPath('meta.total', 7)->assertJsonPath('meta.last_page', 3)->assertJsonPath('meta.per_page', 3)->assertJsonPath('meta.current_page', $page);
            $seen = [...$seen, ...$this->ids($response)];
        }

        $this->assertCount(7, $seen);
        $this->assertEqualsCanonicalizing($ids, $seen);
        $this->search('strankovani', ['per_page' => 3, 'page' => 4])->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.total', 7);
        $this->assertStringContainsString('q=strankovani', (string) $this->search('strankovani', ['per_page' => 3])->json('links.next'));
    }

    public function test_default_page_size_is_20_and_maximum_100(): void
    {
        foreach (range(1, 21) as $i) {
            $this->searchable($this->user, "velkastrana $i");
        }

        $this->search('velkastrana')->assertOk()->assertJsonCount(20, 'data')->assertJsonPath('meta.total', 21);
        $this->search('velkastrana', ['per_page' => 100])->assertOk()->assertJsonCount(21, 'data');
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidParameters(): array
    {
        return [
            'per_page zero' => [['per_page' => 0], 'per_page'],
            'per_page over max' => [['per_page' => 101], 'per_page'],
            'per_page text' => [['per_page' => 'abc'], 'per_page'],
            'per_page negative' => [['per_page' => -1], 'per_page'],
            'page zero' => [['page' => 0], 'page'],
            'page text' => [['page' => 'x'], 'page'],
            'type text' => [['document_type_id' => 'abc'], 'document_type_id'],
            'type float' => [['document_type_id' => '1.5'], 'document_type_id'],
            'type array' => [['document_type_id' => [1]], 'document_type_id'],
            'department text' => [['department_id' => 'x'], 'department_id'],
            'department array' => [['department_id' => ['x' => 1]], 'department_id'],
            'status unknown' => [['status' => 'archived'], 'status'],
            'status array' => [['status' => ['draft']], 'status'],
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     */
    #[DataProvider('invalidParameters')]
    public function test_invalid_filters_and_paging_are_rejected(array $params, string $field): void
    {
        $this->search('smlouva', $params)->assertUnprocessable()->assertJsonValidationErrors($field);
    }

    public function test_filters_narrow_the_result_and_combine_with_the_query(): void
    {
        $invoice = DocumentType::factory()->create();
        $contract = DocumentType::factory()->create();
        $finance = Department::factory()->create();
        $legal = Department::factory()->create();
        $a = $this->searchable($this->user, 'filtr alfa', null, $invoice, $finance);
        $b = $this->searchable($this->user, 'filtr beta', null, $contract, $finance, 'in_approval');
        $c = $this->searchable($this->user, 'filtr gama', null, $contract, $legal);
        $this->searchable($this->user, 'jiny nazev', null, $contract, $legal);

        $this->assertEqualsCanonicalizing([$a->id, $b->id, $c->id], $this->ids($this->search('filtr')));
        $this->assertSame([$a->id], $this->ids($this->search('filtr', ['document_type_id' => $invoice->id])));
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $this->ids($this->search('filtr', ['department_id' => $finance->id])));
        $this->assertSame([$b->id], $this->ids($this->search('filtr', ['status' => 'in_approval'])));
        $this->assertSame([$c->id], $this->ids($this->search('filtr', ['document_type_id' => $contract->id, 'department_id' => $legal->id, 'status' => 'draft'])));
        $this->assertSame([], $this->ids($this->search('filtr', ['document_type_id' => $invoice->id, 'department_id' => $legal->id])));
        $this->search('filtr', ['document_type_id' => 999999])->assertOk()->assertJsonPath('meta.total', 0);
        $this->assertSame(3, $this->search('filtr', ['document_type_id' => '', 'status' => ''])->json('meta.total'));
    }

    public function test_filters_apply_to_attachment_hits_too(): void
    {
        $finance = Department::factory()->create();
        $legal = Department::factory()->create();
        $a = $this->searchable($this->user, 'A', null, null, $finance);
        $b = $this->searchable($this->user, 'B', null, null, $legal);
        $this->indexedFile($a, 'spolecneslovo');
        $this->indexedFile($b, 'spolecneslovo');

        $this->assertSame([$b->id], $this->ids($this->search('spolecneslovo', ['department_id' => $legal->id])));
    }

    public function test_long_text_gives_a_short_snippet_around_the_first_match(): void
    {
        $document = $this->searchable($this->user, 'Dlouhy text');
        $this->indexedFile($document, str_repeat('úvodní slova ', 200).'HLEDANÝ výraz '.str_repeat('závěrečná slova ', 200));

        $snippet = $this->search('hledany')->json('data.0.snippet');
        $text = self::plain($snippet);

        $this->assertSame(['HLEDANÝ'], self::marked($snippet));
        $this->assertLessThanOrEqual(162, mb_strlen($text));
        $this->assertGreaterThan(100, mb_strlen($text));
        $this->assertStringStartsWith('…', $text);
        $this->assertStringEndsWith('…', $text);
    }

    public function test_markup_in_names_metadata_and_attachments_is_returned_as_plain_text_fragments(): void
    {
        $document = $this->searchable($this->user, '<img src=x onerror=alert(1)> skodlivy', '<script>alert(2)</script> skodlivy');
        $this->indexedFile($document, '<script>alert(3)</script> skodlivy <b>tucne</b>', '<svg onload=alert(4)>.pdf');

        $response = $this->search('skodlivy')->assertOk();
        $hit = $response->json('data.0');

        $this->assertSame('<img src=x onerror=alert(1)> skodlivy', $hit['name']);
        $this->assertSame('<img src=x onerror=alert(1)> skodlivy', self::plain($hit['snippet']));
        foreach ($hit['snippet'] as $fragment) {
            $this->assertSame(['text', 'match'], array_keys($fragment));
            $this->assertIsString($fragment['text']);
            $this->assertIsBool($fragment['match']);
        }
        $this->assertSame('<svg onload=alert(4)>.pdf', $hit['matched_in'][2]['name']);
        $this->assertStringNotContainsString('&lt;', (string) $response->getContent(), 'The API does not pre-escape; the client renders text.');
        $this->assertStringNotContainsString('<mark', (string) $response->getContent(), 'The server never produces HTML highlighting.');
    }

    public function test_full_attachment_text_is_never_returned_or_loaded(): void
    {
        $document = $this->searchable($this->user, 'Velka priloha');
        $this->indexedFile($document, 'zacatek hledaneslovo '.str_repeat('obsah ', 5000).'konecnaveta');
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $response = $this->search('hledaneslovo')->assertOk();

        $this->assertStringNotContainsString('konecnaveta', (string) $response->getContent());
        foreach ($queries as $sql) {
            $stripped = (string) preg_replace('/(MATCH\(t\.content\)|REGEXP_INSTR\(t\.content,|SUBSTRING\(t\.content,|CHAR_LENGTH\(t\.content\))/', '', $sql);
            $this->assertDoesNotMatchRegularExpression('/\bcontent\b/', $stripped, "Query loads content: $sql");
            $this->assertDoesNotMatchRegularExpression('/document_file_texts`?\.\*|select \*[^;]*document_file_texts/i', $sql, "Query loads whole rows: $sql");
        }
    }

    public function test_snippets_are_computed_only_for_the_current_page(): void
    {
        foreach (range(1, 5) as $i) {
            $this->indexedFile($this->searchable($this->user, "D$i"), "stranka obsah $i");
        }
        $windows = [];
        DB::listen(function ($query) use (&$windows) {
            if (str_contains($query->sql, 'snippet_window')) {
                $windows[] = substr_count($query->sql, '?');
            }
        });

        $this->search('stranka', ['per_page' => 2])->assertOk()->assertJsonCount(2, 'data');

        $this->assertCount(1, $windows);
        $this->assertSame(2 + 2 + 1, $windows[0], 'Pattern twice, two document ids of the page, one boolean query.');
    }

    public function test_main_query_uses_the_fulltext_indexes(): void
    {
        $document = $this->searchable($this->user, 'explain smlouva');
        $this->indexedFile($document, 'explain obsah');
        $type = $document->document_type_id;
        $now = now();
        DB::table('documents')->insert(array_map(fn (int $i) => ['document_type_id' => $type, 'type_version' => 1, 'department_id' => $document->department_id, 'name' => "vypln $i", 'status' => 'draft', 'metadata' => '{}', 'search_text' => "hodnota $i", 'created_by' => $this->user->id, 'created_at' => $now, 'updated_at' => $now], range(1, 300)));
        $ids = DB::table('documents')->where('name', 'like', 'vypln %')->pluck('id');
        DB::table('document_files')->insert($ids->map(fn (int $id) => ['document_id' => $id, 'original_name' => 'v.pdf', 'storage_key' => "k/$id", 'sha256' => str_repeat('0', 64), 'size' => 1, 'mime_type' => 'application/pdf', 'uploaded_by' => $this->user->id, 'created_at' => $now, 'updated_at' => $now])->all());
        DB::table('document_file_texts')->insert(DB::table('document_files')->where('original_name', 'v.pdf')->pluck('id')->map(fn (int $id) => ['document_file_id' => $id, 'status' => 'done', 'content' => "obecny text cislo $id", 'content_truncated' => false, 'attempts' => 1, 'created_at' => $now, 'updated_at' => $now])->all());
        DB::statement('ANALYZE TABLE documents, document_files, document_file_texts');
        [$sources] = app(DocumentSearch::class)->branches($this->user, SearchQuery::parse('explain', 3), new SearchFilters);

        foreach (['documents' => [$sources['documents'], 'documents_name_search_text_fulltext'], 'files' => [$sources['files'], 'document_file_texts_content_fulltext'], 'summary' => [$sources['summary'], 'documents_summary_fulltext']] as $branch => [$builder, $index]) {
            /** @var Builder<Document> $builder */
            $plan = DB::select('EXPLAIN '.$builder->toSql(), $builder->getBindings());
            $fulltext = array_filter($plan, fn (object $row) => ($row->type ?? null) === 'fulltext' && ($row->key ?? null) === $index);
            $this->assertNotEmpty($fulltext, "Branch $branch does not use $index: ".json_encode($plan));
        }
    }

    public function test_search_text_of_documents_is_maintained_on_create_and_update(): void
    {
        $type = DocumentType::factory()->create();
        $type->defineFields([
            ['key' => 'contract_number', 'name' => 'Číslo smlouvy', 'data_type' => 'text', 'required' => true, 'options' => null],
            ['key' => 'quantity', 'name' => 'Množství', 'data_type' => 'number', 'required' => false, 'options' => null],
            ['key' => 'due_date', 'name' => 'Splatnost', 'data_type' => 'date', 'required' => false, 'options' => null],
            ['key' => 'total', 'name' => 'Částka', 'data_type' => 'amount', 'required' => false, 'options' => null],
            ['key' => 'kind', 'name' => 'Druh', 'data_type' => 'select', 'required' => false, 'options' => ['ramcova', 'jednorazova']],
            ['key' => 'cost_department', 'name' => 'Oddělení', 'data_type' => 'department_ref', 'required' => false, 'options' => null],
            ['key' => 'owner', 'name' => 'Vlastník', 'data_type' => 'user_ref', 'required' => false, 'options' => null],
        ]);
        $department = Department::factory()->create(['name' => 'Odkazovane oddeleni']);
        $metadata = ['contract_number' => 'SML-778899', 'quantity' => 12, 'due_date' => '2026-12-31', 'total' => ['value' => 1500.5, 'currency' => 'EUR'], 'kind' => 'ramcova', 'cost_department' => $department->id, 'owner' => $this->user->id];

        $id = (int) $this->postJson('/api/documents', ['name' => 'Smlouva bez priloh', 'document_type_id' => $type->id, 'department_id' => $department->id, 'metadata' => $metadata])->assertCreated()->json('data.id');

        $searchText = (string) Document::query()->whereKey($id)->value('search_text');
        $this->assertSame('SML-778899 12 2026-12-31 1500.5 EUR ramcova', $searchText, 'Scalar values only, references are left out.');
        $this->assertSame([$id], $this->ids($this->search('778899')));
        $this->assertSame([$id], $this->ids($this->search('ramcova')));
        $this->assertSame([], $this->ids($this->search('Odkazovane')), 'Reference values are not indexed.');

        $this->putJson("/api/documents/$id", ['name' => 'Smlouva bez priloh', 'department_id' => $department->id, 'metadata' => ['contract_number' => 'SML-112233'] + $metadata])->assertOk();

        $this->assertSame([], $this->ids($this->search('778899')));
        $this->assertSame([$id], $this->ids($this->search('112233')));
    }

    public function test_search_is_not_written_to_the_audit_log(): void
    {
        $this->searchable($this->user, 'auditni smlouva');
        $before = AuditEvent::query()->count();

        $this->search('auditni')->assertOk();
        $this->search('x')->assertUnprocessable();

        $this->assertSame($before, AuditEvent::query()->count());
    }

    public function test_search_is_rate_limited_per_user(): void
    {
        config(['contexico.search.per_minute' => 3]);

        foreach (range(1, 3) as $i) {
            $this->search('smlouva')->assertOk();
        }
        $this->search('smlouva')->assertStatus(429);

        $this->search('smlouva', [], User::factory()->create())->assertOk();
    }

    public function test_default_rate_limit_is_60_per_minute(): void
    {
        $this->assertSame(60, (int) config('contexico.search.per_minute'));
    }
}
