<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\DocumentLink;
use App\Models\DocumentType;
use App\Models\Role;
use App\Models\User;
use App\Search\RelationQuery;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsFileTexts;
use Tests\Concerns\BuildsLinks;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * Milestone 18, part F: search with links — document numbers whole, sentences about links in Czech and English,
 * "this document" from the detail the search started on, Najít související, the rest of a sentence among the
 * types it names, and a hidden document that reads exactly like a missing one.
 */
class LinkedSearchTest extends TestCase
{
    use BuildsFileTexts, BuildsLinks, CommitsFulltextData;

    private User $admin;

    private DocumentType $invoice;

    private DocumentType $order;

    private DocumentType $contract;

    /**
     * @var array<string, Document>
     */
    private array $docs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        $this->invoice = $this->linkType('Faktura', 'fa');
        $this->order = $this->linkType('Objednávka', 'obj');
        $this->contract = $this->linkType('Smlouva', 'sml');
        $this->configureLinking($this->invoice, words: ['faktura', 'faktury', 'faktuře', 'fakturu', 'invoice', 'invoices']);
        $this->configureLinking($this->order, words: ['objednávka', 'objednávky', 'objednávce', 'objednávku', 'order', 'orders']);
        $this->configureLinking($this->contract, words: ['smlouva', 'smlouvy', 'smlouvě', 'smlouvu', 'contract', 'contracts']);

        foreach ([
            'fv' => [$this->invoice, 'Faktura FV-2026-1042 Alfa', 'FV-2026-1042'],
            'inv' => [$this->invoice, 'Invoice INV-2026-1042 Northwind', 'INV-2026-1042'],
            'po' => [$this->order, 'Objednávka PO-2026-1102 židle', 'PO-2026-1102'],
            'sml' => [$this->contract, 'Rámcová smlouva SML-2026-0107 nábytek', 'SML-2026-0107'],
            'ctr' => [$this->contract, 'Service agreement CTR-2026-0311', 'CTR-2026-0311'],
            'loose' => [$this->contract, 'Smlouva na nábytek bez vazby', 'SML-2026-0999'],
            'other' => [$this->invoice, 'Faktura za nábytek FV-2026-1099', 'FV-2026-1099'],
        ] as $key => [$type, $name, $number]) {
            $this->docs[$key] = $this->linkDocument($this->admin, $type, $name);
            $this->ownNumber($this->docs[$key], $number);
        }
        $this->link('fv', 'po');
        $this->link('fv', 'sml');
        $this->link('inv', 'ctr');
        $this->link('other', 'po');
    }

    private function link(string $citing, string $cited): void
    {
        [$from, $to] = [$this->docs[$citing]->id, $this->docs[$cited]->id];
        [$a, $b] = DocumentLink::pair($from, $to);
        DocumentLink::query()->create(['document_a_id' => $a, 'document_b_id' => $b, 'direction' => DocumentLink::directionFrom($from, $to), 'origin' => DocumentLink::ORIGIN_RULE]);
    }

    /**
     * @param  array<string, string|int>  $params
     * @return array<string, mixed>
     */
    private function search(array $params): array
    {
        return $this->getJson('/api/search?'.http_build_query($params))->assertOk()->json();
    }

    /**
     * @param  array<string, mixed>  $response
     * @return list<int>
     */
    private static function related(array $response, int $block = 0): array
    {
        $ids = array_column($response['linked'][$block]['related'] ?? [], 'id');
        sort($ids);

        return $ids;
    }

    /**
     * @param  list<string>  $keys
     * @return list<int>
     */
    private function ids(array $keys): array
    {
        $ids = array_map(fn (string $key) => $this->docs[$key]->id, $keys);
        sort($ids);

        return $ids;
    }

    public function test_a_document_number_is_found_whole_with_its_linked_documents(): void
    {
        Sanctum::actingAs($this->admin);

        foreach (['FV-2026-1042', 'fv 2026 1042', 'FV/2026/1042'] as $query) {
            $response = $this->search(['q' => $query]);
            $this->assertSame([$this->docs['fv']->id], array_column($response['data'], 'id'), "$query: exactly the document, not every document of 2026");
            $this->assertSame([['source' => 'link']], $response['data'][0]['matched_in']);
            $this->assertSame(1, $response['meta']['total']);
            $this->assertSame($this->docs['fv']->id, $response['linked'][0]['anchor']['id']);
            $this->assertSame('FV-2026-1042', $response['linked'][0]['anchor']['own_number']);
            $this->assertSame($this->ids(['po', 'sml']), self::related($response));
        }
        $this->assertSame(['cites', 'cites'], array_column($this->search(['q' => 'FV-2026-1042'])['linked'][0]['related'], 'direction'));
    }

    public function test_sentences_about_links_in_czech_and_english_narrow_the_block_to_the_types_they_name(): void
    {
        Sanctum::actingAs($this->admin);

        foreach ([
            'smlouva k faktuře FV-2026-1042' => ['sml'],
            'objednávka a smlouva k FV-2026-1042' => ['po', 'sml'],
            'contract for invoice INV-2026-1042' => ['ctr'],
            'faktury k objednávce PO-2026-1102' => ['fv', 'other'],
        ] as $query => $expected) {
            $response = $this->search(['q' => $query]);
            $this->assertSame($this->ids($expected), self::related($response), $query);
            $this->assertSame([], $response['data'], "$query: nothing else to search, the block is the answer");
            $this->assertSame(0, $response['meta']['total']);
        }
    }

    public function test_this_invoice_from_the_detail_finds_exactly_its_contract_and_order_and_only_for_such_a_sentence(): void
    {
        Sanctum::actingAs($this->admin);
        $id = $this->docs['fv']->id;

        foreach (['Chci najít k této faktuře smlouvu, objednávku', 'find the contract and order for this invoice'] as $query) {
            $response = $this->search(['q' => $query, 'context_document' => $id]);
            $this->assertSame($this->ids(['po', 'sml']), self::related($response), $query);
            $this->assertSame([], $response['data']);
            $this->assertSame($id, $response['context']['id']);
            $this->assertFalse($response['context_needed']);
        }

        $plain = $this->search(['q' => 'nábytek', 'context_document' => $id]);
        $this->assertNull($plain['context'], 'Not a sentence about links: the context is not used.');
        $this->assertSame([], $plain['linked']);
        $this->assertNotSame([], $plain['data']);

        $without = $this->search(['q' => 'Chci najít k této faktuře smlouvu, objednávku']);
        $this->assertTrue($without['context_needed'], 'Without a document "this" cannot be resolved; the page offers a hint.');
        $this->assertSame([], $without['linked']);
    }

    public function test_najit_souvisejici_is_a_hard_context_and_the_rest_of_a_sentence_searches_among_the_named_types(): void
    {
        Sanctum::actingAs($this->admin);

        $related = $this->search(['related_to' => $this->docs['fv']->id]);
        $this->assertSame($this->ids(['po', 'sml']), self::related($related));
        $this->assertSame($this->docs['fv']->id, $related['context']['id']);
        $this->assertSame($this->ids(['sml']), self::related($this->search(['related_to' => $this->docs['fv']->id, 'q' => 'smlouva'])));

        $rest = $this->search(['q' => 'smlouva k faktuře FV-2026-1042 nábytek']);
        $this->assertSame($this->ids(['sml']), self::related($rest));
        $found = array_column($rest['data'], 'id');
        sort($found);
        $this->assertSame($this->ids(['loose', 'sml']), $found, 'The rest of the sentence among contracts only, not the invoice about furniture.');

        $this->getJson('/api/search?related_to=999999')->assertNotFound();
        $this->getJson('/api/search?q=')->assertUnprocessable();
    }

    public function test_an_ambiguous_number_shows_every_document_with_it_and_a_number_without_a_document_is_a_phrase(): void
    {
        $twin = $this->linkDocument($this->admin, $this->order, 'Objednávka PO-2026-1102 jiný dodavatel');
        $this->ownNumber($twin, 'PO-2026-1102');
        Sanctum::actingAs($this->admin);

        $response = $this->search(['q' => 'PO-2026-1102']);
        $this->assertEqualsCanonicalizing([$this->docs['po']->id, $twin->id], array_column(array_column($response['linked'], 'anchor'), 'id'), 'Not guessed: both documents with the number.');
        $this->assertSame(2, $response['meta']['total']);

        $citing = $this->linkDocument($this->admin, $this->invoice, 'Faktura bez propojení');
        $this->indexedFile($citing, "Faktura\nČíslo objednávky: OBJ-2026-7777\n");
        $missing = $this->search(['q' => 'OBJ-2026-7777']);
        $this->assertSame([], $missing['linked']);
        $this->assertSame([$citing->id], array_column($missing['data'], 'id'), 'The number is a required phrase, as in quotes.');
    }

    public function test_a_hidden_document_with_the_number_answers_like_a_missing_number(): void
    {
        $role = Role::query()->create(['name' => 'Jen faktury', 'name_key' => 'jen faktury']);
        $role->documentTypes()->sync([$this->invoice->id]);
        $user = User::factory()->create(['role_id' => $role->id]);
        $first = $this->linkDocument($this->admin, $this->invoice, 'Faktura první');
        $second = $this->linkDocument($this->admin, $this->invoice, 'Faktura druhá');
        $this->indexedFile($first, "Faktura\nDle smlouvy č. SML-2026-0107\n");
        $this->indexedFile($second, "Faktura\nDle smlouvy č. SML-2026-0888\n");
        Sanctum::actingAs($user);

        $hidden = $this->search(['q' => 'SML-2026-0107']);
        $none = $this->search(['q' => 'SML-2026-0888']);
        $this->assertSame([$first->id], array_column($hidden['data'], 'id'));
        $this->assertSame([$second->id], array_column($none['data'], 'id'));
        foreach (['linked', 'context', 'context_needed'] as $key) {
            $this->assertSame($none[$key], $hidden[$key], $key);
        }
        $hiddenRead = $this->search(['q' => 'SML-2026-0107', 'type_words' => 1]);
        $noneRead = $this->search(['q' => 'SML-2026-0888', 'type_words' => 1]);
        foreach (['linked', 'context', 'context_needed', 'searched_text', 'type_chips', 'type_offers', 'found_through'] as $key) {
            $this->assertSame($noneRead[$key], $hiddenRead[$key], "$key with type words read (milestone 19)");
        }
        $this->assertSame(array_column($none['data'], 'matched_in'), array_column($hidden['data'], 'matched_in'));
        $this->assertSame($none['meta']['total'], $hidden['meta']['total']);

        $this->assertSame([], $this->search(['q' => 'smlouva k faktuře FV-2026-1042'])['linked'][0]['related'], 'The contract of a visible invoice stays hidden.');
        $this->getJson('/api/search?related_to='.$this->docs['sml']->id)->assertNotFound();
    }

    public function test_number_labels_and_words_too_short_for_the_full_text_leave_the_block_as_the_answer(): void
    {
        Sanctum::actingAs($this->admin);

        foreach (['smlouva k faktuře č. FV-2026-1042' => ['sml'], 'contract for invoice no. INV-2026-1042' => ['ctr'], 'smlouva k faktuře číslo FV-2026-1042 z' => ['sml']] as $query => $expected) {
            $response = $this->search(['q' => $query]);
            $this->assertSame($this->ids($expected), self::related($response), "$query: the label does not make the anchor type a type looked for");
            $this->assertSame([], $response['data']);
            $this->assertFalse($response['searched_text'], 'Nothing else could be searched: the page counts the block.');
        }
        $this->assertTrue($this->search(['related_to' => $this->docs['fv']->id, 'q' => 'nábytek'])['searched_text'], 'The rest was searched (and found nothing among the linked documents).');
    }

    public function test_words_before_digits_join_a_number_only_when_they_can_be_its_prefix(): void
    {
        $vocabulary = [1 => ['faktura', 'faktury', 'invoice', 'invoices'], 2 => ['objednávka', 'PO', 'order'], 3 => ['smlouva', 'smlouvě']];
        foreach ([
            'linked to 2026-1042' => ['2026-1042'], 'contract for 2026-0107' => ['2026-107'], 'invoice no 2026-1042' => ['2026-1042'], 'smlouva pro 2026-0107' => ['2026-107'],
            'invoices May 2026' => [], 'faktury za rok 2025' => [], 'faktury z října 2026' => [], 'objednávka na 500 ks' => [], 'faktura za 12 500 Kč' => [],
            'fv 2026 1042' => ['FV-2026-1042'], 'PO 4183' => ['PO-4183'], 'smlouva SML-2024-05-01' => ['SML-2024-5-1'],
        ] as $query => $canonicals) {
            $this->assertSame($canonicals, RelationQuery::parse($query, $vocabulary)->canonicals(), $query);
        }
        $this->assertTrue(RelationQuery::parse('contract for 2026-0107', $vocabulary)->connector, 'The connector stays a connector.');

        $parsed = RelationQuery::parse('faktury po splatnosti k této smlouvě', $vocabulary);
        $this->assertSame([1], $parsed->targetTypes, '"po" is a preposition; only "PO" in capitals names orders.');
        $this->assertSame(['po', 'splatnosti'], $parsed->rest);
        $this->assertSame('faktuře smlouvu', RelationQuery::parse('Chci najít k této faktuře smlouvu', $vocabulary)->plainText(), 'Without a document "this" is a filler word.');

        $plain = $this->linkDocument($this->admin, $this->invoice, 'Faktura 2026-5555 bez předpony');
        $this->ownNumber($plain, '2026-5555');
        $dated = $this->linkDocument($this->admin, $this->contract, 'Smlouva s datem v čísle');
        $this->ownNumber($dated, 'SML-2024-05-01');
        $short = $this->linkDocument($this->admin, $this->order, 'Objednávka s krátkým číslem');
        $this->ownNumber($short, 'PO-15');
        Sanctum::actingAs($this->admin);
        $this->assertSame([$plain->id], array_column(array_column($this->search(['q' => 'related to 2026-5555'])['linked'], 'anchor'), 'id'));
        $this->assertSame([$dated->id], array_column(array_column($this->search(['q' => 'SML-2024-05-01'])['linked'], 'anchor'), 'id'), 'A date inside a number stays part of it.');
        $this->assertSame([$short->id], array_column($this->search(['q' => 'PO-15'])['data'], 'id'), 'A number with short groups is looked up, not refused as too short.');
    }

    public function test_a_connector_next_to_a_number_without_a_type_looked_for_searches_the_number_and_the_words(): void
    {
        Sanctum::actingAs($this->admin);

        $response = $this->search(['q' => 'faktura FV-2026-1042 k úhradě']);
        $found = array_column($response['data'], 'id');
        $this->assertSame($this->docs['fv']->id, $found[0], 'The document with the number first.');
        $this->assertSame([], array_intersect($found, $this->ids(['po', 'sml', 'ctr', 'loose', 'other'])), 'The number stays a required phrase; not every document about payment.');
        $this->assertSame($this->ids(['po', 'sml']), self::related($response));

        $this->assertSame([$this->docs['fv']->id], array_column(array_column($this->search(['q' => 'objednávky FV-2026-1042'])['linked'], 'anchor'), 'id'), 'The type word only chooses among several anchors.');

        $plain = $this->search(['q' => 'nábytek pro kancelář', 'context_document' => $this->docs['fv']->id]);
        $this->assertNull($plain['context'], 'A connector between ordinary words is not a sentence about links.');
        $this->assertSame([], $plain['linked']);
        $this->assertNotSame([], $plain['data']);
    }

    public function test_a_search_word_names_every_type_that_has_it(): void
    {
        $leases = $this->linkType('Smlouva nájemní', 'sml_najem');
        $this->configureLinking($leases, words: ['smlouva', 'smlouvy', 'smlouvě', 'smlouvu']);
        $lease = $this->linkDocument($this->admin, $leases, 'Nájemní smlouva k faktuře');
        $this->ownNumber($lease, 'NS-2026-0001');
        [$a, $b] = DocumentLink::pair($this->docs['fv']->id, $lease->id);
        DocumentLink::query()->create(['document_a_id' => $a, 'document_b_id' => $b, 'direction' => DocumentLink::directionFrom($this->docs['fv']->id, $lease->id), 'origin' => DocumentLink::ORIGIN_RULE]);
        Sanctum::actingAs($this->admin);

        $ids = [$this->docs['sml']->id, $lease->id];
        sort($ids);
        $this->assertSame($ids, self::related($this->search(['q' => 'smlouva k faktuře FV-2026-1042'])), 'Both contract types have the word: both linked contracts, whichever type comes first.');
        $this->assertEqualsCanonicalizing([$this->contract->id, $leases->id], RelationQuery::parse('smlouva k faktuře FV-2026-1042', [$this->contract->id => ['smlouva'], $leases->id => ['smlouva'], $this->invoice->id => ['faktuře']])->targetTypes);
    }

    public function test_the_filters_of_the_request_narrow_documents_found_by_their_numbers(): void
    {
        Sanctum::actingAs($this->admin);

        $this->assertSame([], $this->search(['q' => 'FV-2026-1042', 'document_type_id' => $this->contract->id])['data']);
        $this->assertSame(0, $this->search(['q' => 'FV-2026-1042', 'status' => 'approved'])['meta']['total']);
        $this->assertSame([$this->docs['fv']->id], array_column($this->search(['q' => 'FV-2026-1042', 'document_type_id' => $this->invoice->id])['data'], 'id'));
    }

    public function test_numbers_with_and_without_a_document_and_a_number_inside_najit_souvisejici(): void
    {
        $citing = $this->linkDocument($this->admin, $this->invoice, 'Faktura bez propojení');
        $this->indexedFile($citing, "Faktura\nČíslo objednávky: OBJ-2026-7777\n");
        Sanctum::actingAs($this->admin);

        $both = $this->search(['q' => 'FV-2026-1042 OBJ-2026-7777']);
        $this->assertSame([$this->docs['fv']->id, $citing->id], array_column($both['data'], 'id'), 'The number without a document is not dropped.');
        $this->assertSame(2, $both['meta']['total']);

        $narrowed = $this->search(['related_to' => $this->docs['fv']->id, 'q' => 'PO-2026-1102']);
        $this->assertSame([$this->docs['po']->id], self::related($narrowed), 'Only the linked document with that number.');
    }

    public function test_the_search_field_of_a_document_detail_sends_the_document_as_context(): void
    {
        $this->actingAs($this->admin)->get('/documents/'.$this->docs['fv']->id)->assertOk()
            ->assertSee('<input type="hidden" name="context_document" value="'.$this->docs['fv']->id.'">', false);
        $this->actingAs($this->admin)->get('/documents')->assertOk()->assertDontSee('name="context_document"', false);
    }
}
