<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\DocumentLink;
use App\Models\DocumentType;
use App\Models\Role;
use App\Models\User;
use App\Search\RelationQuery;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\BuildsLinks;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * Milestone 19, part A1: a type word in the query as a filter with a chip, only when the Search page asks for it
 * (type_words) — the exact name or search word of a type the role allows, another form only offered (with or without
 * diacritics), only the type words and the filler words the query starts with leave the full text, nothing read
 * in quotes, with Hledat doslovně or with a type chosen in the form, a query of nothing but a type word, and the paths of
 * milestone 18 and the dialog Přidat související exactly as before.
 */
class TypeWordSearchTest extends TestCase
{
    use BuildsLinks, CommitsFulltextData;

    private User $admin;

    private DocumentType $invoice;

    private DocumentType $order;

    private DocumentType $contract;

    private DocumentType $delivery;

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
        $this->delivery = $this->linkType('Dodací list', 'dl');
        $this->configureLinking($this->invoice, words: ['faktura', 'faktury', 'faktuře', 'fakturu', 'invoice', 'invoices']);
        $this->configureLinking($this->order, words: ['objednávka', 'objednávky', 'objednávce', 'objednávku', 'order', 'orders', 'PO']);
        $this->configureLinking($this->contract, words: ['smlouva', 'smlouvy', 'smlouvě', 'smlouvu', 'contract', 'contracts']);

        foreach ([
            'sml' => [$this->contract, 'Rámcová smlouva na kancelářské židle', 'SML-2026-0107'],
            'ctr' => [$this->contract, 'Office chairs supply contract', 'CTR-2026-0311'],
            'cleaning' => [$this->contract, 'Smlouva o úklidu', 'SML-2026-0999'],
            'obj' => [$this->order, 'Objednávka kancelářské židle', 'PO-2026-1102'],
            'po' => [$this->order, 'Purchase order office chairs', 'PO-2026-1103'],
            'fv' => [$this->invoice, 'Faktura za kancelářské židle', 'FV-2026-1042'],
            'inv' => [$this->invoice, 'Invoice office chairs', 'INV-2026-1042'],
            'dl' => [$this->delivery, 'Dodací list kancelářské židle', 'DL-2026-0001'],
        ] as $key => [$type, $name, $number]) {
            $this->docs[$key] = $this->linkDocument($this->admin, $type, $name);
            $this->ownNumber($this->docs[$key], $number);
        }
        $this->link('fv', 'obj');
        $this->link('fv', 'sml');
        $this->link('inv', 'ctr');
    }

    private function link(string $citing, string $cited): void
    {
        [$from, $to] = [$this->docs[$citing]->id, $this->docs[$cited]->id];
        [$a, $b] = DocumentLink::pair($from, $to);
        DocumentLink::query()->create(['document_a_id' => $a, 'document_b_id' => $b, 'direction' => DocumentLink::directionFrom($from, $to), 'origin' => DocumentLink::ORIGIN_RULE]);
    }

    /**
     * @param  array<string, string|int>  $params
     * @return TestResponse<Response>
     */
    private function ask(array $params): TestResponse
    {
        return $this->getJson('/api/search?'.http_build_query($params));
    }

    /**
     * @param  array<string, string|int>  $params
     * @return array<string, mixed>
     */
    private function search(array $params): array
    {
        return $this->ask($params)->assertOk()->json();
    }

    /**
     * @param  array<string, mixed>  $response
     * @return list<int>
     */
    private static function found(array $response): array
    {
        $ids = array_map('intval', array_column($response['data'], 'id'));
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

    /**
     * @return array{id: int, name: string, color: int, icon: string}
     */
    private static function described(DocumentType $type): array
    {
        return ['id' => $type->id, 'name' => $type->name, 'color' => $type->color, 'icon' => $type->icon];
    }

    /**
     * The answer without the paging links (they repeat the query string).
     *
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>
     */
    private static function withoutLinks(array $response): array
    {
        unset($response['links'], $response['meta']['links']);

        return $response;
    }

    public function test_an_exact_type_word_filters_by_its_type_with_a_chip_and_the_rest_is_searched_as_before(): void
    {
        Sanctum::actingAs($this->admin);

        $read = $this->search(['q' => 'smlouvy kancelářské židle', 'type_words' => 1]);
        $this->assertSame($this->ids(['sml']), self::found($read), 'Only contracts with the other words.');
        $this->assertSame([['words' => ['smlouvy'], 'document_types' => [self::described($this->contract)]]], $read['type_chips']);
        $this->assertSame([], $read['type_offers']);
        $this->assertTrue($read['searched_text']);
        $this->assertSame(['data', 'links', 'meta', 'linked', 'context', 'context_needed', 'searched_text', 'type_chips', 'type_offers', 'found_through'], array_keys($read));

        $plain = $this->search(['q' => 'smlouvy kancelářské židle']);
        $this->assertSame($this->ids(['sml', 'cleaning', 'obj', 'fv', 'dl']), self::found($plain), 'Without the parameter the word is one more word of the full text, as before.');
        $this->assertSame([], $plain['type_chips']);

        $this->assertSame(self::found($this->search(['q' => 'kancelářské židle', 'document_type_id' => $this->contract->id])), self::found($this->search(['q' => 'hledám smlouvy na kancelářské židle', 'type_words' => 1])), 'The words of the query itself (hledám) are not searched.');
    }

    public function test_a_connector_does_not_stop_the_reading_and_english_words_work_alike(): void
    {
        Sanctum::actingAs($this->admin);

        $read = $this->search(['q' => 'contracts for office chairs', 'type_words' => 1]);
        $this->assertSame($this->ids(['ctr']), self::found($read));
        $this->assertSame([['words' => ['contracts'], 'document_types' => [self::described($this->contract)]]], $read['type_chips']);
        $this->assertSame($this->ids(['ctr', 'po', 'inv']), self::found($this->search(['q' => 'contracts for office chairs'])), 'As before without the parameter.');
        $this->assertSame($this->ids(['po']), self::found($this->search(['q' => 'orders for office chairs', 'type_words' => 1])));
    }

    public function test_the_names_of_the_types_are_type_words_only_when_the_page_asks_for_them(): void
    {
        Sanctum::actingAs($this->admin);

        $read = $this->search(['q' => 'dodací list kancelářské židle', 'type_words' => 1]);
        $this->assertSame($this->ids(['dl']), self::found($read), 'A type without Propojení is named by its name.');
        $this->assertSame([['words' => ['dodací list'], 'document_types' => [self::described($this->delivery)]]], $read['type_chips']);
        $this->assertSame($this->ids(['sml', 'obj', 'fv', 'dl']), self::found($this->search(['q' => 'dodací list kancelářské židle'])));
        $this->assertSame($this->ids(['fv']), self::found($this->search(['q' => 'Faktura kancelářské', 'type_words' => 1])), 'The name in any case.');

        $documents = $this->linkType('Dokument', 'dokument');
        $this->linkDocument($this->admin, $documents, 'Dokument kancelářské židle');
        $this->assertSame([], $this->search(['q' => 'dokument židle', 'type_words' => 1])['type_chips'], 'A word the query reads itself is never a type word.');
    }

    public function test_a_word_of_several_types_gives_one_chip_with_all_of_them(): void
    {
        $leases = $this->linkType('Smlouva nájemní', 'najem');
        $this->configureLinking($leases, words: ['smlouva', 'smlouvy']);
        $lease = $this->linkDocument($this->admin, $leases, 'Nájemní smlouva kanceláře se židlemi');
        Sanctum::actingAs($this->admin);

        $read = $this->search(['q' => 'smlouvy židle', 'type_words' => 1]);
        $types = [self::described($this->contract), self::described($leases)];
        usort($types, fn (array $x, array $y) => $x['id'] <=> $y['id']);
        $this->assertSame([['words' => ['smlouvy'], 'document_types' => $types]], $read['type_chips']);
        $expected = [$this->docs['sml']->id, $lease->id];
        sort($expected);
        $this->assertSame($expected, self::found($read));

        $twice = $this->search(['q' => 'smlouvy a objednávky židle', 'type_words' => 1]);
        $this->assertCount(2, $twice['type_chips'], 'One chip for each word naming other types.');
        $this->assertContains($this->docs['obj']->id, self::found($twice));
    }

    public function test_another_form_of_a_type_word_is_only_offered(): void
    {
        Sanctum::actingAs($this->admin);

        $read = $this->search(['q' => 'smlouvami kancelářské židle', 'type_words' => 1]);
        $this->assertSame([], $read['type_chips']);
        $this->assertSame([self::described($this->contract)], $read['type_offers']);
        $this->assertSame(self::found($this->search(['q' => 'smlouvami kancelářské židle'])), self::found($read), 'Not applied: the query is searched as before.');
        $this->assertSame([self::described($this->order)], $this->search(['q' => 'smlouvy a objednávkami židle', 'type_words' => 1])['type_offers'], 'A type already applied is not offered again.');
    }

    /**
     * CP-93: measured on the data of the user, the offered link kept the offered word in the full text, so its stem
     * ("faktur*", "smlouv*", "invoic*") found almost every document of the type (precision 4–7 %). The offer chosen
     * (only_type) is now a chip: the type filter applies and the word leaves the full text, the rest stays.
     */
    public function test_the_offered_type_chosen_is_applied_like_a_chip_and_its_word_leaves_the_full_text(): void
    {
        $licence = $this->linkDocument($this->admin, $this->invoice, 'Faktura – licence monitoringu sítě');
        $catering = $this->linkDocument($this->admin, $this->contract, 'Smlouva o zajištění cateringu');
        $tea = $this->linkDocument($this->admin, $this->invoice, 'Invoice tea and biscuits for the board');
        foreach (['Faktura za úklid kanceláří', 'Faktura za mytí oken', 'Faktura za monitorovací kameru'] as $name) {
            $this->linkDocument($this->admin, $this->invoice, $name);
        }
        foreach (['Invoice carpet cleaning', 'Invoice crockery hire'] as $name) {
            $this->linkDocument($this->admin, $this->invoice, $name);
        }
        $this->linkDocument($this->admin, $this->contract, 'Smlouva o pronájmu kanceláře');
        $elsewhere = [
            $this->linkDocument($this->admin, $this->order, 'Objednávka licence monitoringu sítě'),
            $this->linkDocument($this->admin, $this->invoice, 'Faktura za catering na poradu'),
            $this->linkDocument($this->admin, $this->order, 'Purchase order tea and biscuits'),
        ];
        Sanctum::actingAs($this->admin);

        foreach ([
            ['hledám ve fakturách licence monitoringu', $this->invoice, 'fakturách', $licence, $elsewhere[0]],
            ['hledám ve smlouvách catering', $this->contract, 'smlouvách', $catering, $elsewhere[1]],
            ['invoiced tea and biscuits', $this->invoice, 'invoiced', $tea, $elsewhere[2]],
        ] as [$query, $type, $word, $wanted, $other]) {
            $offered = $this->search(['q' => $query, 'type_words' => 1]);
            $this->assertSame([], $offered['type_chips'], $query);
            $this->assertSame([self::described($type)], $offered['type_offers'], $query);
            $this->assertContains($other->id, self::found($offered), "$query: without the type, a document of another type with the rest of the query is found too.");

            $before = $this->search(['q' => $query, 'document_type_id' => $type->id, 'type_words' => 1]);
            $this->assertGreaterThan(1, $before['meta']['total'], "$query: the link of 0.19 before the fix (type in the form, the word in the full text) found other documents of the type by the word.");

            $chosen = $this->search(['q' => $query, 'type_words' => 1, 'only_type' => $type->id]);
            $this->assertSame([$wanted->id], self::found($chosen), "$query: only the document of the type with the rest of the query, never the one of another type.");
            $this->assertSame([['words' => [$word], 'document_types' => [self::described($type)]]], $chosen['type_chips'], "$query: a chip like an exact word.");
            $this->assertSame([], $chosen['type_offers']);
            $this->assertTrue($chosen['searched_text']);
        }

        $this->assertSame(self::withoutLinks($this->search(['q' => 'hledám ve fakturách licence monitoringu', 'type_words' => 1])),
            self::withoutLinks($this->search(['q' => 'hledám ve fakturách licence monitoringu', 'type_words' => 1, 'only_type' => $this->order->id])), 'A type not offered for the query is ignored.');
        $literal = ['q' => 'hledám ve fakturách licence monitoringu', 'type_words' => 1, 'literal' => 1];
        $this->assertSame(self::withoutLinks($this->search($literal)), self::withoutLinks($this->search([...$literal, 'only_type' => $this->invoice->id])), 'Hledat doslovně reads nothing.');
        $this->assertSame([], $this->search(['q' => '"fakturách" licence', 'type_words' => 1, 'only_type' => $this->invoice->id])['type_chips'], 'Nothing in quotes.');
        $this->assertSame([[$this->invoice->id], [$this->contract->id]], array_map(fn (array $chip) => array_column($chip['document_types'], 'id'), $this->search(['q' => 'faktury a smlouvách židle', 'type_words' => 1, 'only_type' => $this->contract->id])['type_chips']), 'Next to an exact word.');
        $only = $this->search(['q' => 'smlouvách', 'type_words' => 1, 'only_type' => $this->contract->id]);
        $this->assertSame([0, false], [$only['meta']['total'], $only['searched_text']], 'Nothing else: the chip and no hits, as an exact word alone.');
        $this->ask(['q' => 'smlouvách židle', 'type_words' => 1, 'only_type' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('only_type');

        $role = Role::query()->create(['name' => 'Jen faktury', 'name_key' => 'jen faktury']);
        $role->documentTypes()->sync([$this->invoice->id]);
        Sanctum::actingAs(User::factory()->create(['role_id' => $role->id]));
        $this->assertSame(self::withoutLinks($this->search(['q' => 'hledám ve smlouvách catering', 'type_words' => 1])),
            self::withoutLinks($this->search(['q' => 'hledám ve smlouvách catering', 'type_words' => 1, 'only_type' => $this->contract->id])), 'A type the role does not allow is never applied: as if it did not exist.');
    }

    public function test_another_form_is_offered_with_or_without_diacritics(): void
    {
        $this->configureLinking($this->contract, words: ['smlouva', 'contract']);
        Sanctum::actingAs($this->admin);

        foreach (['ve smlouvě židle', 've smlouve židle', 'smlouvách židle', 'smlouvach židle', 'smlouvy židle'] as $query) {
            $read = $this->search(['q' => $query, 'type_words' => 1]);
            $this->assertSame([], $read['type_chips'], $query);
            $this->assertSame([self::described($this->contract)], $read['type_offers'], $query);
        }
        $this->assertSame([self::described($this->invoice)], $this->search(['q' => 'fakturách židle', 'type_words' => 1])['type_offers'], 'The name of a type has other forms too.');
    }

    public function test_only_the_type_words_and_the_filler_words_the_query_starts_with_leave_the_full_text(): void
    {
        $number = $this->linkDocument($this->admin, $this->contract, 'Number register Kappa');
        $engine = $this->linkDocument($this->admin, $this->contract, 'Search engine licence');
        Sanctum::actingAs($this->admin);

        $this->assertSame([$number->id], self::found($this->search(['q' => 'contracts for number', 'type_words' => 1])), 'A word the query reads itself elsewhere stays a word of the full text.');
        $this->assertSame([$engine->id], self::found($this->search(['q' => 'smlouvy search', 'type_words' => 1])));
        $this->assertSame(self::withoutLinks($this->search(['q' => 'contracts for number', 'type_words' => 1])), self::withoutLinks($this->search(['q' => 'find all contracts for number', 'type_words' => 1])));

        $vocabulary = [1 => ['smlouvy', 'contracts'], 2 => ['PO']];
        $this->assertSame(['for', 'number', 'plates'], RelationQuery::parse('contracts for number plates', $vocabulary)->subject);
        $this->assertSame(['and', 'for', 'office', 'chairs'], RelationQuery::parse('find all contracts and PO for office chairs', $vocabulary)->subject);
        $this->assertSame(['na', 'kancelářské', 'židle'], RelationQuery::parse('Chci najít smlouvy na kancelářské židle', $vocabulary)->subject);
        $this->assertSame(['dokumenty', 'search', 'z', '1. 5. 2026'], RelationQuery::parse('hledám smlouvy dokumenty search z 1. 5. 2026', $vocabulary)->subject);
        $this->assertSame(['hledám', 'židle'], RelationQuery::parse('smlouvy hledám židle', $vocabulary)->subject, 'Only the filler words the query starts with.');
    }

    public function test_nothing_is_read_in_quotes_with_hledat_doslovne_or_with_a_type_chosen_in_the_form(): void
    {
        $this->link('dl', 'po');
        Sanctum::actingAs($this->admin);

        foreach ([
            ['q' => '"smlouvy" kancelářské židle'],
            ['q' => 'smlouvy kancelářské židle', 'literal' => 1],
        ] as $params) {
            $read = $this->search([...$params, 'type_words' => 1]);
            $this->assertSame([], $read['type_chips'], (string) json_encode($params));
            $this->assertSame([], $read['type_offers']);
            $this->assertSame(self::withoutLinks($this->search($params)), self::withoutLinks($read), 'Exactly as without the parameter.');
        }

        $form = ['q' => 'smlouvy kancelářské židle', 'document_type_id' => $this->order->id];
        $before = $this->search($form);
        $read = $this->search([...$form, 'type_words' => 1]);
        $this->assertSame([], $read['type_chips']);
        $this->assertSame([], $read['type_offers']);
        $this->assertSame($this->ids(['obj']), self::found($read), 'The type of the form wins.');
        $this->assertSame([], $before['found_through']);
        $this->assertSame([$this->docs['po']->id], array_column($read['found_through'], 'id'), 'The type of the form is a type filter for Nalezeno přes souvislost (part A2).');
        $this->assertSame([$this->docs['dl']->id], array_column($read['found_through'][0]['through'], 'id'));
        unset($before['found_through'], $read['found_through']);
        $this->assertSame(self::withoutLinks($before), self::withoutLinks($read), 'Everything else exactly as without the parameter.');
    }

    public function test_a_query_of_nothing_but_a_type_word_answers_with_the_chip_and_no_hits(): void
    {
        Sanctum::actingAs($this->admin);

        foreach (['smlouvy' => $this->contract, 'PO' => $this->order, 'hledám smlouvy' => $this->contract, 'Dodací list' => $this->delivery] as $query => $type) {
            $read = $this->search(['q' => $query, 'type_words' => 1]);
            $this->assertSame([], $read['data'], $query);
            $this->assertSame(0, $read['meta']['total']);
            $this->assertFalse($read['searched_text'], 'Nothing else to search: the page shows the chip and the link to the list.');
            $this->assertSame([self::described($type)], $read['type_chips'][0]['document_types']);
        }

        $this->ask(['q' => 'PO'])->assertUnprocessable()->assertJsonValidationErrors('q');
        $this->ask(['q' => 'PO', 'type_words' => 1, 'literal' => 1])->assertUnprocessable();
        $this->ask(['q' => 'PO', 'type_words' => 1, 'document_type_id' => $this->order->id])->assertUnprocessable();
        $this->ask(['q' => 'po', 'type_words' => 1])->assertUnprocessable()->assertJsonValidationErrors('q');
        $this->ask(['q' => 'smlouvy', 'type_words' => 'maybe'])->assertUnprocessable()->assertJsonValidationErrors('type_words');
        $this->ask(['q' => 'smlouvy', 'literal' => 'maybe'])->assertUnprocessable()->assertJsonValidationErrors('literal');
    }

    public function test_a_sentence_about_links_from_the_header_keeps_the_context_and_other_queries_get_the_chip(): void
    {
        Sanctum::actingAs($this->admin);
        $id = $this->docs['fv']->id;

        $sentence = ['q' => 'smlouva k této faktuře', 'context_document' => $id];
        $read = $this->search([...$sentence, 'type_words' => 1]);
        $this->assertSame($id, $read['context']['id'], 'Milestone 18: the links of the open document.');
        $this->assertSame([$this->docs['sml']->id], array_column($read['linked'][0]['related'], 'id'));
        $this->assertSame([], $read['type_chips']);
        $this->assertSame(self::withoutLinks($this->search($sentence)), self::withoutLinks($read));

        $plain = $this->search(['q' => 'smlouvy kancelářské židle', 'context_document' => $id, 'type_words' => 1]);
        $this->assertNull($plain['context'], 'Not a sentence about links: the context is not used.');
        $this->assertSame($this->ids(['sml']), self::found($plain));
        $this->assertSame([self::described($this->contract)], $plain['type_chips'][0]['document_types']);
    }

    public function test_the_queries_of_milestone_18_answer_the_same_with_and_without_the_parameter(): void
    {
        Sanctum::actingAs($this->admin);
        $id = $this->docs['fv']->id;

        foreach ([
            ['q' => 'dodací list k faktuře FV-2026-1042'],
            ['q' => 'FV-2026-1042'],
            ['q' => 'fv 2026 1042'],
            ['q' => 'smlouva k faktuře FV-2026-1042'],
            ['q' => 'smlouva k faktuře FV-2026-1042 židle'],
            ['q' => 'contract for invoice INV-2026-1042'],
            ['q' => 'faktura FV-2026-1042 k úhradě'],
            ['q' => 'objednávky FV-2026-1042'],
            ['q' => 'PO-2026-1102 DL-2026-0001'],
            ['q' => 'Chci najít k této faktuře smlouvu, objednávku', 'context_document' => $id],
            ['q' => 'find the contract and order for this invoice', 'context_document' => $id],
            ['q' => 'smlouvu k této faktuře'],
            ['q' => 'smlouvy k této', 'context_document' => $id],
            ['related_to' => $id],
            ['related_to' => $id, 'q' => 'smlouva'],
            ['q' => 'FV-2026-1042', 'document_type_id' => $this->invoice->id],
        ] as $params) {
            $before = $this->search($params);
            $read = $this->search([...$params, 'type_words' => 1]);
            $this->assertSame(self::withoutLinks($before), self::withoutLinks($read), (string) json_encode($params, JSON_UNESCAPED_UNICODE));
            $this->assertSame([], $read['type_chips']);
            $this->assertSame([], $read['found_through']);
        }
        $this->assertNotSame([], $this->search(['q' => 'dodací list k faktuře FV-2026-1042', 'type_words' => 1])['linked'], 'The number keeps its anchor and block.');

        foreach ([
            ['q' => 'PO for this', 'context_document' => $id],
            ['q' => 'this PO', 'context_document' => $id],
            ['q' => 'k PO', 'context_document' => $id],
            ['q' => 'PO for this'],
            ['q' => 'this PO'],
        ] as $params) {
            $this->ask($params)->assertUnprocessable()->assertJsonValidationErrors('q');
            $this->ask([...$params, 'type_words' => 1])->assertUnprocessable()->assertJsonValidationErrors('q');
        }
        $this->assertSame([[$this->order->id]], array_map(fn (array $chip) => array_column($chip['document_types'], 'id'), $this->search(['q' => 'k PO', 'type_words' => 1])['type_chips']),
            'Without a document to start from it is not a sentence about links: a type word with nothing else.');
    }

    public function test_a_role_without_the_type_gets_no_chip_and_no_offer_as_if_the_type_did_not_exist(): void
    {
        $role = Role::query()->create(['name' => 'Jen faktury', 'name_key' => 'jen faktury']);
        $role->documentTypes()->sync([$this->invoice->id]);
        $user = User::factory()->create(['role_id' => $role->id]);
        Sanctum::actingAs($user);

        foreach (['smlouvy kancelářské židle', 'smlouvami kancelářské židle', 'contracts for office chairs', 'dodací list židle'] as $query) {
            $read = $this->search(['q' => $query, 'type_words' => 1]);
            $this->assertSame([], $read['type_chips'], $query);
            $this->assertSame([], $read['type_offers'], $query);
            $this->assertSame([], $read['found_through'], $query);
            $this->assertSame(self::withoutLinks($this->search(['q' => $query])), self::withoutLinks($read), "$query: the same answer as without reading");
        }
        $this->assertSame([], $this->search(['q' => 'smlouvy', 'type_words' => 1])['type_chips']);
        $this->ask(['q' => 'PO', 'type_words' => 1])->assertUnprocessable();
        $this->assertSame([[$this->invoice->id]], array_map(fn (array $chip) => array_column($chip['document_types'], 'id'), $this->search(['q' => 'faktury židle', 'type_words' => 1])['type_chips']));

        $missing = $this->search(['q' => 'faktury kancelářské židle', 'type_words' => 1]);
        $advances = $this->linkType('Zálohová faktura', 'zaloha');
        $this->configureLinking($advances, words: ['faktury', 'zálohy']);
        $this->linkDocument($this->admin, $advances, 'Zálohová faktura kancelářské židle');
        $hidden = $this->search(['q' => 'faktury kancelářské židle', 'type_words' => 1]);
        $this->assertSame([[$this->invoice->id]], array_map(fn (array $chip) => array_column($chip['document_types'], 'id'), $hidden['type_chips']), 'A word of a visible and a hidden type: only the visible type.');
        $this->assertSame(self::withoutLinks($missing), self::withoutLinks($hidden), 'Exactly as when the hidden type does not exist.');
        $this->assertSame([], $this->search(['q' => 'zálohy kancelářské židle', 'type_words' => 1])['type_offers']);

        $this->contract->forceFill(['active' => false])->save();
        Sanctum::actingAs($this->admin);
        $this->assertSame([], $this->search(['q' => 'smlouvy židle', 'type_words' => 1])['type_chips'], 'An inactive type is not read.');
    }

    public function test_the_dialog_pridat_souvisejici_searches_the_whole_query_as_before(): void
    {
        $order = $this->linkDocument($this->admin, $this->order, 'Objednávka dle smlouvy o úklidu');
        Sanctum::actingAs($this->admin);

        $dialog = $this->search(['q' => 'smlouvy', 'per_page' => 10]);
        $expected = [...$this->ids(['sml', 'cleaning']), $order->id];
        sort($expected);
        $this->assertSame($expected, self::found($dialog), 'The type word is one more word of the full text: an order with it is found too.');
        $this->assertSame(3, $dialog['meta']['total']);
        $this->assertSame([], $dialog['type_chips']);
        $this->assertSame([], $dialog['type_offers']);
        $this->assertSame([], $dialog['found_through']);
        $this->assertTrue($dialog['searched_text']);
    }

    public function test_the_words_the_query_reads_itself_are_never_type_words(): void
    {
        foreach (['Dokument', 'doklady', 'k', 'This', 'č', 'find'] as $word) {
            $this->assertTrue(RelationQuery::isQueryWord($word), $word);
        }
        foreach (['Smlouva', 'purchase order', 'PO', 'dokumentace'] as $word) {
            $this->assertFalse(RelationQuery::isQueryWord($word), $word);
        }

        $parsed = RelationQuery::parse('smlouvy a PO na židle', [1 => ['smlouvy', 'smlouva'], 2 => ['PO'], 3 => ['smlouva']]);
        $this->assertSame([['text' => 'smlouvy', 'types' => [1]], ['text' => 'PO', 'types' => [2]]], $parsed->typeMatches);
        $this->assertSame(['na', 'židle'], $parsed->rest);
    }

    public function test_the_list_offers_hledat_doslovne_and_the_type_words_of_milestone_19(): void
    {
        $page = $this->actingAs($this->admin)->get('/documents?q=smlouvy&literal=1')->assertOk();
        $page->assertSee('id="search-literal"', false)->assertSee("if (this.literal) params.literal = '1';", false)->assertSee(__('dms.search.literal'));
        $page->assertSee(__('dms.search.through_title'))->assertSee(__('dms.search.type_only'));
    }
}
