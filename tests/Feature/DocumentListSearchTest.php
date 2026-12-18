<?php

namespace Tests\Feature;

use App\Documents\DocumentListCriteria;
use App\Documents\ListStatementCap;
use App\Http\Requests\Ext\ClientSearchRequest;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentGroup;
use App\Models\DocumentLink;
use App\Models\DocumentType;
use App\Models\Role;
use App\Models\User;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsCounterparties;
use Tests\Concerns\BuildsLinks;
use Tests\Concerns\BuildsListFilters;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * Milestone 24, part A: the searched text q of the Dokumenty list — the hits of the search within every filter of the
 * list (type, group, department, status, author, business partner, the fields and the period of milestone 23), best
 * first unless an order is chosen, as rows of the list with where the text was found; the blocks and the chips of the
 * Search page beside the page, the filters applying to them too; type words read only among the types of a group of
 * the menu; related_to with a text as the hard context; the limit of the search only for a request with a text; the
 * list without a text exactly as before.
 */
class DocumentListSearchTest extends TestCase
{
    use BuildsCounterparties, BuildsLinks, BuildsListFilters, CommitsFulltextData;

    private User $admin;

    private DocumentType $invoice;

    private DocumentType $contract;

    private DocumentType $order;

    private int $group;

    /**
     * @var array<string, Document>
     */
    private array $docs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        $this->invoice = $this->filterInvoiceType();
        $this->contract = $this->linkType('Smlouva', 'sml');
        $this->order = $this->linkType('Objednávka', 'obj');
        $this->configureLinking($this->invoice, words: ['faktura', 'faktury', 'invoice', 'invoices']);
        $this->configureLinking($this->contract, words: ['smlouva', 'smlouvy', 'contract', 'contracts']);
        $this->configureLinking($this->order, words: ['objednávka', 'objednávky', 'order', 'orders']);
        $group = DocumentGroup::query()->create(['name' => 'Nákup', 'name_key' => 'nakup', 'sort_order' => 1]);
        foreach ([$this->invoice, $this->order] as $type) {
            $type->forceFill(['group_id' => $group->id])->save();
        }
        $this->group = (int) $group->id;

        $lastMonth = Carbon::now('UTC')->subMonthNoOverflow()->startOfMonth()->addDays(9)->toDateString();
        $this->docs['inv-chairs'] = $this->filterDocument($this->invoice, $this->admin, ['supplier' => 'Netkraj Studio', 'due_date' => $lastMonth], name: 'Faktura Netkraj kancelářské židle', createdAt: Carbon::parse('2026-03-01 10:00', 'UTC'));
        $this->docs['inv-other'] = $this->filterDocument($this->invoice, $this->admin, ['supplier' => 'Datavir'], name: 'Faktura Datavir kancelářské židle', createdAt: Carbon::parse('2026-04-01 10:00', 'UTC'));
        $this->docs['inv-service'] = $this->filterDocument($this->invoice, $this->admin, ['supplier' => 'Netkraj Studio', 'due_date' => '2026-01-15'], name: 'Faktura Netkraj servis', createdAt: Carbon::parse('2026-05-01 10:00', 'UTC'));
        $this->docs['inv-service']->forceFill(['status' => 'approved'])->save();
        $this->docs['sml'] = $this->linkDocument($this->admin, $this->contract, 'Smlouva Netkraj rámcová kancelářské židle');
        $this->ownNumber($this->docs['sml'], 'SML-2026-0001');
        $this->docs['obj'] = $this->linkDocument($this->admin, $this->order, 'Objednávka Netkraj kancelářské židle');
        DB::table('documents')->whereIn('id', [$this->docs['sml']->id, $this->docs['obj']->id])->update(['created_at' => '2026-02-01 10:00:00']);
        $this->link('inv-chairs', 'sml');
        $this->link('obj', 'sml');
    }

    private function link(string $citing, string $cited): void
    {
        [$from, $to] = [$this->docs[$citing]->id, $this->docs[$cited]->id];
        [$a, $b] = DocumentLink::pair($from, $to);
        DocumentLink::query()->create(['document_a_id' => $a, 'document_b_id' => $b, 'direction' => DocumentLink::directionFrom($from, $to), 'origin' => DocumentLink::ORIGIN_RULE]);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function list(array $params, ?User $user = null): array
    {
        Sanctum::actingAs($user ?? $this->admin);

        return (array) $this->getJson('/api/documents?'.http_build_query([...$params, 'with' => 'related,counterparty']))->assertOk()->json();
    }

    /**
     * @param  array<string, mixed>  $response
     * @return list<int>
     */
    private static function ids(array $response): array
    {
        return array_values(array_map(fn (array $row) => (int) $row['id'], (array) $response['data']));
    }

    /**
     * The row of a document in a page of the list.
     *
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>
     */
    private static function row(array $response, int $id): array
    {
        foreach ((array) $response['data'] as $row) {
            if ((int) $row['id'] === $id) {
                return $row;
            }
        }
        self::fail("Document $id is not in the page.");
    }

    /**
     * @param  list<string>  $keys
     * @return list<int>
     */
    private function idsOf(array $keys): array
    {
        return array_map(fn (string $key) => $this->docs[$key]->id, $keys);
    }

    public function test_the_text_is_searched_within_every_filter_of_the_list_and_counted_by_the_same_query(): void
    {
        $all = $this->list(['q' => 'Netkraj']);
        $this->assertEqualsCanonicalizing($this->idsOf(['inv-chairs', 'inv-service', 'sml', 'obj']), self::ids($all));
        $this->assertSame(4, $all['meta']['total']);
        $this->assertSame(25, $all['meta']['per_page'], 'The page of the list, not of the search.');
        foreach ($all['data'] as $row) {
            foreach (['matched_in', 'snippet', 'counterparties', 'related', 'department', 'author', 'first_file', 'created_at'] as $key) {
                $this->assertArrayHasKey($key, $row, "A row of the list with its extras and where the text was found: $key");
            }
        }
        $chairs = self::row($all, $this->docs['inv-chairs']->id);
        $listed = self::row($this->list(['document_type_id' => $this->invoice->id]), $this->docs['inv-chairs']->id);
        foreach (['document_type', 'department', 'author', 'first_file', 'counterparties', 'related', 'metadata', 'created_at'] as $key) {
            $this->assertSame($listed[$key], $chairs[$key], "The same row as in the list without a text: $key");
        }
        $this->assertSame([['source' => 'name'], ['source' => 'metadata']], $chairs['matched_in']);
        $this->assertSame(['Netkraj'], array_values(array_column(array_filter((array) $chairs['snippet'], fn (array $part) => $part['match']), 'text')));
        $this->assertStringContainsString('q=Netkraj', (string) $this->list(['q' => 'Netkraj', 'per_page' => 1])['links']['next'], 'The next page keeps the text.');
        $this->assertSame('Faktura', $chairs['document_type']['name']);
        $this->assertSame(['linked', 'context', 'context_needed', 'searched_text', 'type_chips', 'type_offers', 'found_through'], array_values(array_diff(array_keys($all), ['data', 'links', 'meta'])));

        $this->assertSame($this->idsOf(['inv-chairs', 'inv-service']), self::ids($this->list(['q' => 'Netkraj', 'document_type_id' => $this->invoice->id, 'sort' => 'created_at'])));
        $this->assertSame($this->idsOf(['inv-service']), self::ids($this->list(['q' => 'Netkraj', 'document_type_id' => $this->invoice->id, 'status' => 'approved'])));
        $this->assertSame($this->idsOf(['inv-chairs']), self::ids($this->list(['q' => 'Netkraj', 'document_type_id' => $this->invoice->id, 'fields' => ['due_date' => ['period' => 'last_month']]])));
        $this->assertSame($this->idsOf(['inv-chairs', 'inv-service']), self::ids($this->list(['q' => 'Netkraj', 'group_id' => $this->group, 'created_from' => '2026-03-01', 'sort' => 'created_at'])));
        $this->assertSame([], self::ids($this->list(['q' => 'Netkraj', 'created_by' => $this->admin->id + 1])));

        $other = Department::factory()->create();
        $this->docs['inv-service']->forceFill(['department_id' => $other->id])->save();
        $this->assertSame($this->idsOf(['inv-service']), self::ids($this->list(['q' => 'Netkraj', 'department_id' => $other->id])));

        $this->counterparties()->sync([$this->docs['inv-chairs']->id => self::party('company 41862739')]);
        $partner = (int) $this->holder('company 41862739');
        $withPartner = $this->list(['q' => 'Netkraj', 'counterparty_id' => $partner]);
        $this->assertSame($this->idsOf(['inv-chairs']), self::ids($withPartner));
        $this->assertSame(1, $withPartner['meta']['total']);
        $this->assertSame($this->idsOf(['inv-chairs']), self::ids($this->list(['q' => 'Netkraj', 'linked' => 'with', 'document_type_id' => $this->invoice->id])));
    }

    public function test_without_a_text_the_list_is_exactly_as_before(): void
    {
        foreach ([[], ['q' => ''], ['q' => '   ']] as $params) {
            $response = $this->list([...$params, 'document_type_id' => $this->invoice->id]);
            $this->assertSame(['data', 'links', 'meta'], array_keys($response), 'No blocks without a text: '.json_encode($params));
            $this->assertSame($this->idsOf(['inv-service', 'inv-other', 'inv-chairs']), self::ids($response), 'Newest first as always.');
            $this->assertArrayNotHasKey('matched_in', $response['data'][0]);
            $this->assertArrayNotHasKey('snippet', $response['data'][0]);
        }
        $this->assertSame(['document_type_id' => (string) $this->invoice->id], DocumentListCriteria::fromParams(['document_type_id' => $this->invoice->id, 'q' => ' ', 'literal' => '1', 'only_type' => '3', 'context_document' => '9'], $this->admin)->toParams(),
            'Without a text its options mean nothing.');
    }

    public function test_the_text_and_its_options_in_the_canonical_form(): void
    {
        $criteria = DocumentListCriteria::fromParams(['context_document' => '7', 'only_type' => '5', 'literal' => '1', 'q' => '  Netkraj židle ', 'status' => 'draft'], $this->admin);
        $this->assertSame(['status' => 'draft', 'q' => 'Netkraj židle', 'literal' => '1', 'only_type' => '5', 'context_document' => '7'], $criteria->toParams());
        $this->assertSame('Netkraj židle', $criteria->text());
        $this->assertTrue($criteria->literal());
        $this->assertSame(5, $criteria->onlyType());
        $this->assertSame(7, $criteria->contextDocument());
        $this->assertNull($criteria->typesOfGroup());
        $this->assertSame(['q' => 'x'], DocumentListCriteria::fromParams(['q' => 'x', 'literal' => '0'], $this->admin)->toParams());
        $this->assertSame([$this->invoice->id, $this->order->id], DocumentListCriteria::fromParams(['group_id' => $this->group], $this->admin)->typesOfGroup());

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/documents?q='.str_repeat('a', 201))->assertUnprocessable()->assertJsonValidationErrors('q');
        $this->getJson('/api/documents?q[]=Netkraj')->assertUnprocessable()->assertJsonValidationErrors('q');
        foreach (['literal=2', 'only_type=0', 'context_document=x'] as $wrong) {
            $this->getJson("/api/documents?q=Netkraj&$wrong")->assertUnprocessable()->assertJsonValidationErrors(explode('=', $wrong)[0]);
        }
        $this->getJson('/api/documents?q=a')->assertUnprocessable()->assertJsonPath('errors.q.0', 'Zadejte alespoň jedno slovo o délce alespoň 3 znaků.');
    }

    public function test_relevance_orders_the_hits_unless_an_order_is_chosen(): void
    {
        $query = ['q' => 'Netkraj kancelářské židle', 'document_type_id' => $this->invoice->id];
        $this->assertSame($this->idsOf(['inv-chairs', 'inv-other', 'inv-service']), self::ids($this->list($query)), 'More matched words first, the newest of the same last.');
        $this->assertSame($this->idsOf(['inv-service', 'inv-other', 'inv-chairs']), self::ids($this->list([...$query, 'sort' => '-created_at'])));
        $this->assertSame($this->idsOf(['inv-chairs', 'inv-other', 'inv-service']), self::ids($this->list([...$query, 'sort' => 'created_at'])));
        $this->assertSame($this->idsOf(['inv-other', 'inv-chairs', 'inv-service']), self::ids($this->list([...$query, 'sort' => 'name'])));
        $this->assertSame(3, $this->list([...$query, 'sort' => 'name', 'per_page' => 1, 'page' => 2])['meta']['total']);
        $this->assertSame($this->idsOf(['inv-chairs']), self::ids($this->list([...$query, 'sort' => 'name', 'per_page' => 1, 'page' => 2])));
    }

    public function test_type_words_are_read_among_the_types_of_a_group_and_a_chip_never_leaves_it(): void
    {
        $everything = $this->list(['q' => 'smlouvy Netkraj']);
        $this->assertSame($this->idsOf(['sml']), self::ids($everything));
        $this->assertSame([$this->contract->id], array_column((array) $everything['type_chips'][0]['document_types'], 'id'));

        $group = $this->list(['q' => 'smlouvy Netkraj', 'group_id' => $this->group]);
        $this->assertSame([], $group['type_chips'], 'Smlouva is not a type of the group: the word is searched as text.');
        $this->assertEqualsCanonicalizing($this->idsOf(['inv-chairs', 'inv-service', 'obj']), self::ids($group));

        $invoices = $this->list(['q' => 'faktury Netkraj', 'group_id' => $this->group]);
        $this->assertSame([$this->invoice->id], array_column((array) $invoices['type_chips'][0]['document_types'], 'id'));
        $this->assertEqualsCanonicalizing($this->idsOf(['inv-chairs', 'inv-service']), self::ids($invoices), 'The chip and the group: their intersection.');

        $oneType = $this->list(['q' => 'smlouvy Netkraj', 'document_type_id' => $this->invoice->id]);
        $this->assertSame([], $oneType['type_chips'], 'A list of one type reads no type words.');
        $this->assertEqualsCanonicalizing($this->idsOf(['inv-chairs', 'inv-service']), self::ids($oneType));

        $literal = $this->list(['q' => 'smlouvy Netkraj', 'literal' => 1]);
        $this->assertSame([], $literal['type_chips']);
        $this->assertCount(4, self::ids($literal));

        $offered = $this->list(['q' => 'smlouvami Netkraj']);
        $this->assertSame([$this->contract->id], array_column((array) $offered['type_offers'], 'id'));
        $chosen = $this->list(['q' => 'smlouvami Netkraj', 'only_type' => $this->contract->id]);
        $this->assertSame($this->idsOf(['sml']), self::ids($chosen));
        $this->assertSame([], $this->list(['q' => 'smlouvami Netkraj', 'group_id' => $this->group])['type_offers'], 'Nothing outside the group is offered.');
    }

    public function test_related_to_with_a_text_is_the_hard_context_and_the_filters_apply_to_its_block(): void
    {
        $context = $this->list(['q' => 'Netkraj', 'related_to' => $this->docs['sml']->id]);
        $this->assertEqualsCanonicalizing($this->idsOf(['inv-chairs', 'obj']), self::ids($context));
        $this->assertSame($this->docs['sml']->id, $context['context']['id']);
        $this->assertEqualsCanonicalizing($this->idsOf(['inv-chairs', 'obj']), array_column((array) $context['linked'][0]['related'], 'id'));

        $invoices = $this->list(['q' => 'Netkraj', 'related_to' => $this->docs['sml']->id, 'document_type_id' => $this->invoice->id]);
        $this->assertSame($this->idsOf(['inv-chairs']), self::ids($invoices));
        $this->assertSame($this->idsOf(['inv-chairs']), array_column((array) $invoices['linked'][0]['related'], 'id'), 'The filters of the list apply to the block.');

        $number = $this->list(['q' => 'SML-2026-0001', 'status' => 'draft']);
        $this->assertSame($this->idsOf(['sml']), self::ids($number), 'The anchor found by its number first.');
        $this->assertEqualsCanonicalizing($this->idsOf(['inv-chairs', 'obj']), array_column((array) $number['linked'][0]['related'], 'id'));
        $this->assertSame([], self::ids($this->list(['q' => 'SML-2026-0001', 'document_type_id' => $this->invoice->id])), 'The anchor is not an invoice.');

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/documents?q=Netkraj&related_to=999999')->assertNotFound();
        $this->getJson('/api/documents?related_to=999999')->assertNotFound();
    }

    public function test_the_found_through_block_takes_the_filters_of_the_list(): void
    {
        $through = $this->list(['q' => 'rámcová', 'document_type_id' => $this->invoice->id]);
        $this->assertSame([], self::ids($through));
        $this->assertSame($this->idsOf(['inv-chairs']), array_column((array) $through['found_through'], 'id'));
        $this->assertSame([], $this->list(['q' => 'rámcová', 'document_type_id' => $this->invoice->id, 'status' => 'approved'])['found_through']);
        $this->assertSame([], $this->list(['q' => 'rámcová', 'document_type_id' => $this->invoice->id, 'created_from' => '2026-04-01'])['found_through']);
    }

    public function test_a_role_finds_hits_and_blocks_only_among_what_it_sees(): void
    {
        $role = Role::query()->create(['name' => 'Faktury a smlouvy', 'name_key' => 'faktury a smlouvy', 'all_types' => false, 'sees_all_documents' => true]);
        $role->documentTypes()->sync([$this->invoice->id, $this->contract->id]);
        $user = User::factory()->create(['role_id' => $role->id]);

        $all = $this->list(['q' => 'Netkraj'], $user);
        $this->assertEqualsCanonicalizing($this->idsOf(['inv-chairs', 'inv-service', 'sml']), self::ids($all));
        $this->assertSame(3, $all['meta']['total']);
        $context = $this->list(['q' => 'Netkraj', 'related_to' => $this->docs['sml']->id], $user);
        $this->assertSame($this->idsOf(['inv-chairs']), self::ids($context));
        $this->assertSame($this->idsOf(['inv-chairs']), array_column((array) $context['linked'][0]['related'], 'id'), 'A hidden order is not in the block.');
        $this->assertSame([], $this->list(['q' => 'objednávky Netkraj'], $user)['type_chips'], 'A type the role does not see is no type word.');

        $own = Role::query()->create(['name' => 'Jen vlastní', 'name_key' => 'jen vlastni', 'all_types' => true, 'sees_all_documents' => false]);
        $stranger = User::factory()->create(['role_id' => $own->id]);
        $this->assertSame([], self::ids($this->list(['q' => 'Netkraj'], $stranger)));
        Sanctum::actingAs($stranger);
        $this->getJson("/api/documents?q=Netkraj&related_to={$this->docs['sml']->id}")->assertNotFound();
    }

    public function test_only_a_request_with_a_text_has_the_limit_of_the_search(): void
    {
        config(['contexico.search.per_minute' => 2]);
        Sanctum::actingAs($this->admin);
        foreach (['', '?q=', '?q=%20%20', '?document_type_id='.$this->invoice->id] as $plain) {
            foreach (range(1, 3) as $ignored) {
                $this->getJson('/api/documents'.$plain)->assertOk();
            }
        }
        foreach (range(1, 3) as $ignored) {
            $this->getJson('/api/documents?q[]=x')->assertUnprocessable();
        }
        $this->getJson('/api/documents?q=Netkraj')->assertOk();
        $this->getJson('/api/documents?q=servis')->assertOk();
        $this->getJson('/api/documents?q=Netkraj')->assertTooManyRequests();
        $this->getJson('/api/search?q=Netkraj')->assertOk();

        Sanctum::actingAs(User::factory()->admin()->create());
        $this->getJson('/api/documents?q=Netkraj')->assertOk();
    }

    public function test_a_text_with_a_filter_of_a_field_runs_under_the_statement_cap(): void
    {
        $this->app->instance(ListStatementCap::class, new class extends ListStatementCap
        {
            public function run(Closure $work): mixed
            {
                return parent::run(function () use ($work) {
                    DB::select('SELECT SLEEP(1)');

                    return $work();
                });
            }
        });
        config(['contexico.documents.filter_statement_seconds' => 0.2]);
        Sanctum::actingAs($this->admin);
        $this->getJson("/api/documents?q=Netkraj&document_type_id={$this->invoice->id}&fields[vs][equals]=1")->assertStatus(503)->assertJsonPath('error.code', 'filter_timeout');
        $this->getJson("/api/documents?q=Netkraj&document_type_id={$this->invoice->id}")->assertOk();
    }

    public function test_the_search_of_the_external_api_knows_none_of_the_keys_of_the_list(): void
    {
        $rules = array_keys((new ClientSearchRequest)->rules());
        foreach (['group_id', 'counterparty_id', 'created_by', 'linked', 'fields', 'literal', 'only_type', 'context_document', 'related_to'] as $key) {
            $this->assertNotContains($key, $rules);
        }
    }

    public function test_a_chosen_order_puts_the_anchor_of_a_number_among_the_other_hits(): void
    {
        $addendum = $this->linkDocument($this->admin, $this->contract, 'Dodatek SML-2026-0001 Netkraj');
        DB::table('documents')->where('id', $addendum->id)->update(['created_at' => '2026-06-01 10:00:00']);
        $query = ['q' => 'SML-2026-0001 Netkraj'];

        $this->assertSame([$this->docs['sml']->id, $addendum->id], self::ids($this->list($query)), 'Without an order the anchor of the number first.');
        $this->assertSame([$addendum->id, $this->docs['sml']->id], self::ids($this->list([...$query, 'sort' => 'name'])));
        $this->assertSame([$addendum->id, $this->docs['sml']->id], self::ids($this->list([...$query, 'sort' => '-created_at'])));
        $this->assertSame([$this->docs['sml']->id, $addendum->id], self::ids($this->list([...$query, 'sort' => 'created_at'])));
        $this->assertSame([$this->docs['sml']->id], self::ids($this->list([...$query, 'sort' => 'name', 'per_page' => 1, 'page' => 2])));
    }

    public function test_a_text_with_nothing_to_search_answers_422_also_with_a_context(): void
    {
        Sanctum::actingAs($this->admin);
        foreach (["q=ab&related_to={$this->docs['sml']->id}", "q=ab&context_document={$this->docs['sml']->id}", 'q=ab', 'q=ab&literal=1'] as $params) {
            $this->getJson("/api/documents?$params")->assertUnprocessable()->assertJsonPath('errors.q.0', 'Zadejte alespoň jedno slovo o délce alespoň 3 znaků.');
        }
        $this->assertSame([$this->invoice->id], array_column((array) $this->list(['q' => 'faktury'])['type_chips'][0]['document_types'], 'id'), 'Nothing but a type word is no error.');
        $this->getJson('/api/documents?q=faktury&literal=1')->assertOk();
    }

    public function test_the_search_field_of_a_detail_carries_its_document_as_a_soft_context(): void
    {
        $sentence = ['q' => 'faktury a objednávky k této smlouvě', 'context_document' => $this->docs['sml']->id];
        $soft = $this->list($sentence);
        $this->assertSame($this->docs['sml']->id, $soft['context']['id']);
        $this->assertEqualsCanonicalizing($this->idsOf(['inv-chairs', 'obj']), array_column((array) $soft['linked'][0]['related'], 'id'));
        $this->assertFalse($soft['context_needed']);
        $this->assertSame($this->idsOf(['inv-chairs']), array_column((array) $this->list([...$sentence, 'group_id' => $this->group, 'document_type_id' => $this->invoice->id])['linked'][0]['related'], 'id'), 'The filters apply to the block.');
        $this->assertSame([], $this->list([...$sentence, 'status' => 'approved'])['linked'][0]['related']);

        $plain = $this->list(['q' => 'Netkraj', 'context_document' => $this->docs['sml']->id]);
        $this->assertNull($plain['context'], 'Not a sentence about links: the context is not used.');
        $this->assertCount(4, self::ids($plain));

        $own = Role::query()->create(['name' => 'Jen vlastní', 'name_key' => 'jen vlastni', 'all_types' => true, 'sees_all_documents' => false]);
        $hidden = $this->list($sentence, User::factory()->create(['role_id' => $own->id]));
        $this->assertNull($hidden['context'], 'A document the user cannot open is no context.');
        $this->assertSame([], $hidden['linked']);
        $this->assertTrue($hidden['context_needed']);
    }

    public function test_the_propojeni_filter_takes_both_sides_of_a_link_and_without_needs_neither(): void
    {
        $this->assertLessThan($this->docs['sml']->id, $this->docs['inv-chairs']->id, 'The invoice is side a of its link, the contract side b.');
        $this->assertSame($this->idsOf(['inv-service']), self::ids($this->list(['q' => 'Netkraj', 'document_type_id' => $this->invoice->id, 'linked' => 'without'])));
        $this->assertSame([], self::ids($this->list(['q' => 'Netkraj', 'document_type_id' => $this->contract->id, 'linked' => 'without'])));
        $this->assertSame($this->idsOf(['sml']), self::ids($this->list(['q' => 'Netkraj', 'document_type_id' => $this->contract->id, 'linked' => 'with'])));
        $this->assertSame([], self::ids($this->list(['q' => 'Netkraj', 'linked' => 'with', 'status' => 'approved'])), 'The two sides stay one condition next to the others.');
        $this->assertSame($this->idsOf(['inv-service']), self::ids($this->list(['q' => 'Netkraj', 'linked' => 'without', 'status' => 'approved'])));
        $this->assertEqualsCanonicalizing($this->idsOf(['inv-chairs', 'sml', 'obj']), self::ids($this->list(['linked' => 'with'])));
        $this->assertEqualsCanonicalizing($this->idsOf(['inv-other', 'inv-service']), self::ids($this->list(['linked' => 'without'])));
    }
}
