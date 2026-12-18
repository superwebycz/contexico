<?php

namespace Tests\Feature;

use App\Documents\DocumentListCriteria;
use App\Models\DocumentType;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsListFilters;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * Milestone 23, part A4 (U2): Obsahuje slova of a text field — every word must start a word of the field, whatever the
 * case and the diacritics; a word FULLTEXT accepts counts as its stem and narrows through MATCH, the others (short
 * words, stopwords, parts of a date) count as written, so nothing is dropped silently. Without LIKE. FULLTEXT sees only
 * committed rows, so the test commits its data (CommitsFulltextData).
 */
class DocumentListTextFilterTest extends TestCase
{
    use BuildsListFilters, CommitsFulltextData;

    private User $admin;

    private DocumentType $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        $this->invoice = $this->filterInvoiceType();
        Sanctum::actingAs($this->admin);
        foreach ([
            'studio' => 'Netkraj Studio s.r.o.', 'velká' => 'NETKRÁJ', 'kraj' => 'Krajská správa', 'přídavné' => 'Netkrajský', 'číslo' => 'Číslo smlouvy 2026/10',
            'jiný' => 'Datavir Systems',
        ] as $name => $supplier) {
            $this->filterDocument($this->invoice, $this->admin, ['supplier' => $supplier], name: $name);
        }
        $this->filterDocument($this->invoice, $this->admin, ['vs' => 'Netkraj'], name: 'jiné pole');
        $this->filterDocument($this->invoice, $this->admin, ['supplier' => 'Datavir Systems'], name: 'Netkraj jen v názvu');
        $this->filterDocument($this->invoice, $this->admin, ['supplier' => 'FV_2026_001 ab_netkraj'], name: 'podtržítko');
    }

    /**
     * @return list<string>
     */
    private function contains(string $words): array
    {
        $query = http_build_query(['document_type_id' => $this->invoice->id, 'fields' => ['supplier' => ['contains' => $words]], 'per_page' => 100]);
        $names = array_map('strval', $this->getJson("/api/documents?$query")->assertOk()->json('data.*.name'));
        sort($names);

        return $names;
    }

    public function test_every_word_must_start_a_word_of_the_field(): void
    {
        $this->assertSame(['přídavné', 'studio', 'velká'], $this->contains('netkraj'), 'Case and diacritics do not matter; "kraj" inside "Netkraj" is no start of a word.');
        $this->assertSame(['přídavné', 'studio', 'velká'], $this->contains('Netkraje'), 'The stem as in Hledání.');
        $this->assertSame(['kraj'], $this->contains('kraj'));
        $this->assertSame(['studio'], $this->contains('Netkraj s.r.o.'), 'The short words s, r, o are checked too.');
        $this->assertSame(['studio'], $this->contains('"studio netkraj"'), 'Quotes are ignored and the order does not matter.');
        $this->assertSame([], $this->contains('netkraj datavir'), 'Every word is required.');
        $this->assertSame(['číslo'], $this->contains('cisla 2026'), 'A part of a date counts as written.');
        $this->assertSame([], $this->contains('netkraj 2027'));
        $this->assertNotContains('jiné pole', $this->contains('netkraj'), 'Another field with the word does not match.');
        $this->assertNotContains('Netkraj jen v názvu', $this->contains('netkraj'), 'A word only in the name of the document does not match.');
        $this->assertSame(['číslo'], $this->contains('2026'), 'The underscore belongs to the word as in FULLTEXT: "FV_2026_001" has no word starting with 2026, "2026/10" has.');
        $this->assertSame([], $this->contains('fv_2026'), 'Typed with the underscore it is the two words FV and 2026, and 2026 starts no word of "FV_2026_001" (codes: Je přesně).');
    }

    public function test_a_value_without_a_usable_word_answers_422(): void
    {
        $query = http_build_query(['document_type_id' => $this->invoice->id, 'fields' => ['supplier' => ['contains' => 'ab 10']]]);
        $this->assertSame('Zadejte slovo aspoň o 3 znacích, nebo použijte Je přesně.', $this->getJson("/api/documents?$query")->assertUnprocessable()->json('errors')['fields.supplier.contains'][0] ?? null);
        $this->assertStringNotContainsStringIgnoringCase(' like ', DocumentListCriteria::fromParams(['document_type_id' => (string) $this->invoice->id, 'fields' => ['supplier' => ['contains' => 'netkraj']]], $this->admin)->query()->toRawSql());
    }
}
