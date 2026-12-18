<?php

namespace Tests\Feature;

use App\Documents\DocumentListCriteria;
use App\Documents\ListFieldFilter;
use App\Documents\MetadataSchema;
use App\Models\Document;
use App\Models\DocumentGroup;
use App\Models\DocumentType;
use App\Models\User;
use App\Search\TextFolder;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsCounterparties;
use Tests\Concerns\BuildsListFilters;
use Tests\TestCase;

/**
 * Milestone 23, part A4: the Dokumenty list by the values of the fields of one type, fields[key][operator]. A condition
 * holds only for the versions of the type in which the key has the data type of the current version (2A); both ends of
 * a range are included; wrong stored values (an impossible date, an empty string, a number as text, 1.0e15, an amount
 * without a currency) do not match and the list does not fail; every wrong parameter answers 422 at its key, never 500;
 * the hidden documents are neither in data nor in meta.total. Contains words is in DocumentListTextFilterTest (FULLTEXT
 * needs committed data).
 */
class DocumentListFieldFiltersTest extends TestCase
{
    use BuildsCounterparties, BuildsListFilters, RefreshDatabase;

    private User $admin;

    private DocumentType $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        $this->invoice = $this->filterInvoiceType();
        Sanctum::actingAs($this->admin);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function invoice(array $metadata, string $name, int $version = 3, ?User $owner = null): Document
    {
        return $this->filterDocument($this->invoice, $owner ?? $this->admin, $metadata, $version, $name);
    }

    /**
     * @param  array<string, array<string, string>>  $fields
     * @param  array<string, string>  $more
     * @return list<string>
     */
    private function names(array $fields, array $more = [], ?DocumentType $type = null): array
    {
        $query = http_build_query(['document_type_id' => ($type ?? $this->invoice)->id, 'fields' => $fields, ...$more, 'per_page' => 100]);
        $names = array_map('strval', $this->getJson("/api/documents?$query")->assertOk()->json('data.*.name'));
        sort($names);

        return $names;
    }

    /**
     * @param  array<string, array<string, string>>  $fields
     */
    private function rejected(array $fields, string $key, ?string $message = null, ?DocumentType $type = null): void
    {
        $query = http_build_query(['document_type_id' => ($type ?? $this->invoice)->id, 'fields' => $fields]);
        $response = $this->getJson("/api/documents?$query")->assertUnprocessable()->assertJsonValidationErrors($key);
        if ($message !== null) {
            $this->assertSame($message, $response->json('errors')[$key][0] ?? null);
        }
    }

    public function test_a_date_includes_both_ends_and_older_versions_of_the_same_data_type(): void
    {
        $this->invoice(['due_date' => '2026-12-01'], 'od');
        $this->invoice(['due_date' => '2026-12-31'], 'do');
        $this->invoice(['due_date' => '2026-11-30'], 'den před');
        $this->invoice(['due_date' => '2027-01-01'], 'den po');
        $this->invoice(['due_date' => '2026-12-15'], 'verze 1', 1);
        $this->invoice(['due_date' => ''], 'prázdné');
        $this->invoice(['due_date' => '2026-02-30'], 'nemožné');
        $this->invoice([], 'bez data');
        $contract = $this->filterContractType();
        $this->filterDocument($contract, $this->admin, ['due_date' => '2026-12-15'], name: 'smlouva');

        $this->assertSame(['do', 'od', 'verze 1'], $this->names(['due_date' => ['from' => '2026-12-01', 'to' => '2026-12-31']]));
        $this->assertSame(['den po', 'do'], $this->names(['due_date' => ['from' => '2026-12-31']]), 'One end may be missing.');
        $this->assertSame([], $this->names(['due_date' => ['from' => '2026-02-01', 'to' => '2026-03-31']]), 'An impossible stored date matches nothing and does not fail.');

        $this->travelTo(CarbonImmutable::parse('2027-01-15 00:30', 'Europe/Prague'));
        $this->assertSame(['do', 'od', 'verze 1'], $this->names(['due_date' => ['period' => 'last_month']], ['tz' => 'Europe/Prague']), 'last_month on 15 January 2027 = December 2026, as created_period.');
        $created = DocumentListCriteria::fromParams(['created_period' => 'last_month'], $this->admin, 'Europe/Prague');
        $this->assertStringContainsString('2026-11-30 23:00:00', $created->query()->toRawSql(), 'created_period=last_month starts at the local midnight of 1 December.');

        $this->rejected(['due_date' => ['from' => '2026-12-31', 'to' => '2026-12-01']], 'fields.due_date.to', 'Datum od musí být stejné jako datum do, nebo dřívější.');
        $this->rejected(['due_date' => ['period' => 'last_month', 'from' => '2026-12-01']], 'fields.due_date.period');
        $this->rejected(['due_date' => ['period' => 'last_week']], 'fields.due_date.period', 'Neznámé období.');
        $this->rejected(['due_date' => ['from' => '2026-02-30']], 'fields.due_date.from', 'Zadejte datum ve tvaru RRRR-MM-DD.');
        $query = http_build_query(['document_type_id' => $this->invoice->id, 'fields' => ['due_date' => ['from' => 'zzz', 'to' => '2026-01-01']]]);
        $this->assertSame(['fields.due_date.from'], array_keys($this->getJson("/api/documents?$query")->assertUnprocessable()->json('errors')), 'One wrong end: only its own error, no "from after to".');
        $this->rejected(['due_date' => ['min' => '5']], 'fields.due_date.min');
    }

    public function test_an_amount_needs_its_currency_and_includes_both_ends(): void
    {
        $this->invoice(['amount_due' => ['value' => 1000, 'currency' => 'CZK']], '1000');
        $this->invoice(['amount_due' => ['value' => 5000, 'currency' => 'CZK']], '5000');
        $this->invoice(['amount_due' => ['value' => 999.9999, 'currency' => 'CZK']], '999,9999');
        $this->invoice(['amount_due' => ['value' => 5000.0001, 'currency' => 'CZK']], '5000,0001');
        $this->invoice(['amount_due' => ['value' => 2000, 'currency' => 'EUR']], 'EUR 2000');
        $this->invoice(['amount_due' => ['value' => 3000]], 'bez měny');
        $this->invoice(['amount_due' => ['value' => '2000', 'currency' => 'CZK']], 'text');
        $this->invoice(['amount_due' => 2000], 'verze 1 číslo', 1);
        $this->invoice(['amount_due' => ['value' => 2500.5, 'currency' => 'CZK']], 'verze 2', 2);

        $this->assertSame(['1000', '5000', 'verze 2'], $this->names(['amount_due' => ['currency' => 'CZK', 'min' => '1000', 'max' => '5000']]), 'Not EUR, not a number of version 1, not a number written as text.');
        $this->assertSame(['EUR 2000'], $this->names(['amount_due' => ['currency' => 'EUR']]), 'The currency alone is a filter.');
        $this->assertSame(['5000', '5000,0001'], $this->names(['amount_due' => ['currency' => 'CZK', 'min' => '5000']]));
        $this->assertSame(['999,9999'], $this->names(['amount_due' => ['currency' => 'CZK', 'min' => '-5', 'max' => '999.9999']]));

        $this->rejected(['amount_due' => ['min' => '1000']], 'fields.amount_due.currency', 'K částce od–do vyberte měnu.');
        $this->rejected(['amount_due' => ['currency' => 'XXX']], 'fields.amount_due.currency');
        $this->rejected(['amount_due' => ['currency' => 'czk', 'min' => '1000']], 'fields.amount_due.currency', 'Tato měna není v číselníku aktivních měn.');
        $this->rejected(['amount_due' => ['currency' => 'CZK', 'min' => '5000', 'max' => '1000']], 'fields.amount_due.max');
        foreach (['1 000', '1,5', '1e3', '1.23456', '1000000000000000', '999999999999999.0001', 'abc', '.5', '5.'] as $wrong) {
            $this->rejected(['amount_due' => ['currency' => 'CZK', 'min' => $wrong]], 'fields.amount_due.min');
        }
        $this->assertCount(5, $this->names(['amount_due' => ['currency' => 'CZK', 'min' => '-999999999999999', 'max' => '999999999999999']]), 'The whole range is valid.');
    }

    public function test_a_number_ignores_text_and_values_out_of_range(): void
    {
        $type = DocumentType::factory()->create(['name' => 'Výdejka']);
        $type->defineFields([['key' => 'quantity', 'name' => 'Množství', 'data_type' => 'number', 'required' => false, 'options' => null]]);
        foreach (['tisíc' => 1000, 'tisíc a půl' => 1000.5, 'text' => '1000', 'obří' => 1.0e15, 'záporné' => -5] as $name => $value) {
            $this->filterDocument($type, $this->admin, ['quantity' => $value], name: $name);
        }

        $this->assertSame(['tisíc', 'tisíc a půl'], $this->names(['quantity' => ['min' => '1000', 'max' => '1000.5']], type: $type));
        $limit = (string) MetadataSchema::NUMBER_LIMIT;
        $this->assertSame(['tisíc', 'tisíc a půl', 'záporné'], $this->names(['quantity' => ['min' => '-'.$limit, 'max' => $limit]], type: $type), '1.0e15 lies outside the limit, "1000" is text.');
        $this->assertSame(['záporné'], $this->names(['quantity' => ['max' => '0']], type: $type));
        $this->rejected(['quantity' => ['currency' => 'CZK']], 'fields.quantity.currency', null, $type);
    }

    public function test_a_choice_and_an_exact_text(): void
    {
        $this->invoice(['payment' => 'zaplaceno', 'vs' => '2026001'], 'zaplaceno');
        $this->invoice(['payment' => 'nezaplaceno', 'vs' => ' 2026001 '], 'nezaplaceno');
        $this->invoice(['vs' => '20260011'], 'jiný VS');
        $this->invoice(['supplier' => 'Dodavatel (a\b) .* test'], 'zvláštní znaky');
        $this->invoice(['supplier' => 'Dodavatel (a\b) x test'], 'jiné znaky');
        $this->invoice(['vs' => '2026001'], 'verze 1', 1);

        $this->assertSame(['zaplaceno'], $this->names(['payment' => ['value' => 'zaplaceno']]));
        $this->rejected(['payment' => ['value' => 'Zaplaceno']], 'fields.payment.value', 'Pole „Úhrada“ tuto volbu nemá.');
        $this->assertSame(['nezaplaceno', 'verze 1', 'zaplaceno'], $this->names(['vs' => ['equals' => '2026001']]), 'Is exactly ignores the outer spaces, not the digits.');
        $this->assertSame(['zvláštní znaky'], $this->names(['supplier' => ['equals' => 'dodavatel (A\b) .* TEST']]), 'Special characters compare literally, the case does not matter.');
        $this->assertSame(['zvláštní znaky'], $this->names(['supplier' => ['equals' => 'Dodavatel   (a\b)  .*   test']]), 'Runs of spaces compare as one.');
        $this->assertCount(6, $this->names(['vs' => ['equals' => '   ']]), 'Over HTTP the spaces are trimmed to nothing: no filter.');
        try {
            DocumentListCriteria::fromParams(['document_type_id' => (string) $this->invoice->id, 'fields' => ['vs' => ['equals' => '   ']]], $this->admin);
            $this->fail('Only spaces are no value (a saved filter, M26).');
        } catch (ValidationException $e) {
            $this->assertSame(['fields.vs.equals' => ['Zadejte hodnotu.']], $e->errors());
        }
        $this->rejected(['vs' => ['contains' => 'abc', 'equals' => 'abc']], 'fields.vs.equals');
    }

    public function test_a_choice_may_come_from_any_version_where_the_key_is_a_choice(): void
    {
        $type = DocumentType::factory()->create(['name' => 'Objednávka']);
        $type->defineFields([['key' => 'state', 'name' => 'Stav objednávky', 'data_type' => 'select', 'required' => false, 'options' => ['nová', 'odeslaná']],
            ['key' => 'note', 'name' => 'Poznámka', 'data_type' => 'text', 'required' => false, 'options' => null]]);
        $type->replaceFields([['key' => 'state', 'name' => 'Stav objednávky', 'data_type' => 'select', 'required' => false, 'options' => ['odeslaná', 'doručená']],
            ['key' => 'note', 'name' => 'Poznámka', 'data_type' => 'text', 'required' => false, 'options' => null]]);
        $type->refresh();
        $this->filterDocument($type, $this->admin, ['state' => 'nová', 'note' => 'Expres'], 1, 'stará verze');
        $this->filterDocument($type, $this->admin, ['state' => 'doručená', 'note' => 'expres'], 2, 'nová verze');

        $this->assertSame(['stará verze'], $this->names(['state' => ['value' => 'nová']], type: $type), 'An option only of version 1 still filters its documents (U3).');
        $this->assertSame(['nová verze'], $this->names(['state' => ['value' => 'doručená']], type: $type));
        $this->assertSame(['nová verze', 'stará verze'], $this->names(['note' => ['equals' => 'EXPRES']], type: $type), 'A text of an older version with the same data type counts (2A).');
        $this->rejected(['state' => ['value' => 'zrušená']], 'fields.state.value', 'Pole „Stav objednávky“ tuto volbu nemá.', $type);
    }

    public function test_a_version_where_the_key_has_another_data_type_never_matches(): void
    {
        $type = DocumentType::factory()->create(['name' => 'Dodací list']);
        $type->defineFields([['key' => 'delivered', 'name' => 'Dodáno', 'data_type' => 'text', 'required' => false, 'options' => null],
            ['key' => 'state', 'name' => 'Stav dodávky', 'data_type' => 'text', 'required' => false, 'options' => null]]);
        $type->replaceFields([['key' => 'delivered', 'name' => 'Dodáno', 'data_type' => 'date', 'required' => false, 'options' => null],
            ['key' => 'state', 'name' => 'Stav dodávky', 'data_type' => 'select', 'required' => false, 'options' => ['doručeno', 'vráceno']]]);
        $type->refresh();
        $this->filterDocument($type, $this->admin, ['delivered' => '2026-12-15', 'state' => 'doručeno'], 1, 'text verze 1');
        $this->filterDocument($type, $this->admin, ['delivered' => '2026-12-15', 'state' => 'doručeno'], 2, 'verze 2');

        $this->assertSame(['verze 2'], $this->names(['delivered' => ['from' => '2026-12-01', 'to' => '2026-12-31']], type: $type), 'A text of version 1 that looks like a date is no date (2A).');
        $this->assertSame(['verze 2'], $this->names(['state' => ['value' => 'doručeno']], type: $type), 'A text of version 1 equal to an option is no choice.');
    }

    public function test_a_range_of_creation_must_lie_within_real_days(): void
    {
        foreach (['created_from=0000-01-01', 'created_to=9999-12-31'] as $wrong) {
            $key = explode('=', $wrong)[0];
            $this->assertSame('Zadejte datum ve tvaru RRRR-MM-DD.', $this->getJson("/api/documents?$wrong")->assertUnprocessable()->json('errors')[$key][0] ?? null, $wrong);
        }
        $this->getJson('/api/documents?created_from=2026-02-29')->assertUnprocessable()->assertJsonValidationErrors('created_from');
        $this->getJson('/api/documents?created_from=0001-01-01&created_to=9998-12-31&tz=Asia/Tokyo')->assertOk();
        $this->assertSame(['created_from'], array_keys($this->getJson('/api/documents?created_from=2026-02-30&created_to=2026-01-01')->assertUnprocessable()->json('errors')), 'One wrong end: only its own error.');
    }

    public function test_a_wrong_shape_or_key_answers_422_never_500(): void
    {
        $this->rejected(['nope' => ['equals' => 'x']], 'fields.nope', 'Typ „Faktura“ nemá pole „nope“.');
        $this->rejected(["vs\n" => ['equals' => 'x']], "fields.vs\n");
        $this->getJson('/api/documents?fields[vs][equals]=x')->assertUnprocessable()->assertJsonPath('errors.fields.0', 'Podle polí jde filtrovat jen s vybraným typem dokumentu.');
        $group = $this->filterGroupOf($this->invoice);
        $this->getJson("/api/documents?group_id=$group&fields[vs][equals]=x")->assertUnprocessable()->assertJsonValidationErrors('fields');
        $type = $this->invoice->id;
        $this->getJson("/api/documents?document_type_id=$type&fields=x")->assertUnprocessable()->assertJsonValidationErrors('fields');
        $this->getJson("/api/documents?document_type_id=$type&fields[vs]=x")->assertUnprocessable()->assertJsonValidationErrors('fields.vs');
        $this->getJson("/api/documents?document_type_id=$type&fields[]=x")->assertUnprocessable();
        $this->getJson("/api/documents?document_type_id=$type&fields[vs][equals][]=x")->assertUnprocessable()->assertJsonValidationErrors('fields.vs.equals');
        $this->getJson("/api/documents?document_type_id=$type&fields[vs][equals][a]=x")->assertUnprocessable();
        $this->getJson('/api/documents?document_type_id=999999&fields[vs][equals]=x')->assertUnprocessable()->assertJsonValidationErrors('document_type_id');
        foreach (['fields[%FF][equals]=x', 'fields[vs][%FF]=x', 'fields[vs][equals]=%FF'] as $broken) {
            $this->getJson("/api/documents?document_type_id=$type&$broken")->assertUnprocessable()->assertJsonPath('errors.fields.0', 'Filtr pole má neplatný tvar.');
        }
        $this->rejected(['vs' => ['equals' => str_repeat('a', ListFieldFilter::MAX_VALUE + 1)]], 'fields.vs.equals');
        $this->rejected(['vs' => ['min' => '1']], 'fields.vs.min', 'Pole „Variabilní symbol“ tuto podmínku nezná.');
        $many = [];
        foreach (range(1, ListFieldFilter::MAX_FIELDS + 1) as $i) {
            $many["k$i"] = ['equals' => 'x'];
        }
        $this->rejected($many, 'fields', 'Filtrovat jde nejvýš podle 10 polí.');

        $refs = DocumentType::factory()->create(['name' => 'Výkaz']);
        $refs->defineFields([
            ['key' => 'cost_department', 'name' => 'Nákladové oddělení', 'data_type' => 'department_ref', 'required' => false, 'options' => null],
            ['key' => 'approver', 'name' => 'Schvalovatel', 'data_type' => 'user_ref', 'required' => false, 'options' => null],
        ]);
        $this->rejected(['cost_department' => ['value' => '1']], 'fields.cost_department', 'Podle tohoto pole zatím filtrovat nejde.', $refs);
        $this->rejected(['approver' => ['value' => '1']], 'fields.approver', null, $refs);

        $this->admin->forceFill(['locale' => 'en'])->save();
        $this->rejected(['nope' => ['equals' => 'x']], 'fields.nope', 'The type “Faktura” has no field “nope”.');
        $this->rejected(['amount_due' => ['max' => '5']], 'fields.amount_due.currency', 'Choose a currency for the amount from–to.');
    }

    public function test_a_field_of_a_previous_version_only_answers_422(): void
    {
        $type = DocumentType::factory()->create(['name' => 'Dodací list']);
        $type->defineFields([['key' => 'carrier', 'name' => 'Dopravce', 'data_type' => 'text', 'required' => false, 'options' => null]]);
        $type->replaceFields([['key' => 'weight', 'name' => 'Hmotnost', 'data_type' => 'number', 'required' => false, 'options' => null]]);

        $this->rejected(['carrier' => ['equals' => 'PPL']], 'fields.carrier', 'Typ „Dodací list“ nemá pole „carrier“.', $type->refresh());
    }

    public function test_hidden_documents_are_neither_in_the_page_nor_in_the_total(): void
    {
        $role = $this->userOfTypes($this->invoice);
        $role->role->forceFill(['sees_all_documents' => false])->save();
        $this->invoice(['due_date' => '2026-12-10'], 'cizí');
        $this->invoice(['due_date' => '2026-12-11'], 'vlastní', owner: $role);
        $fields = ['due_date' => ['from' => '2026-12-01', 'to' => '2026-12-31']];

        Sanctum::actingAs($role->refresh());
        $this->getJson('/api/documents?'.http_build_query(['document_type_id' => $this->invoice->id, 'fields' => $fields, 'per_page' => 1]))->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.name', 'vlastní');
        $this->assertSame(['vlastní'], DocumentListCriteria::fromParams(['document_type_id' => (string) $this->invoice->id, 'fields' => $fields], $role)->query()->pluck('name')->all());
    }

    public function test_the_canonical_form_orders_the_fields_by_the_definition_and_reads_back(): void
    {
        $given = [
            'document_type_id' => (string) $this->invoice->id,
            'fields' => [
                'payment' => ['value' => 'zaplaceno'],
                'supplier' => ['equals' => 'Netkraj'],
                'amount_due' => ['max' => '5000', 'currency' => 'CZK', 'min' => '1000.5'],
                'due_date' => ['to' => '2026-12-31', 'from' => '2026-12-01'],
            ],
        ];
        $criteria = DocumentListCriteria::fromParams($given, $this->admin);
        $params = $criteria->toParams();

        $this->assertSame(['document_type_id', 'fields'], array_keys($params));
        $this->assertSame([
            'due_date' => ['from' => '2026-12-01', 'to' => '2026-12-31'],
            'amount_due' => ['currency' => 'CZK', 'min' => '1000.5', 'max' => '5000'],
            'supplier' => ['equals' => 'Netkraj'],
            'payment' => ['value' => 'zaplaceno'],
        ], $params['fields']);
        $this->assertSame($params, DocumentListCriteria::fromParams($params, $this->admin)->toParams());
        $this->assertTrue($criteria->hasFieldFilters());
        $this->assertFalse(DocumentListCriteria::fromParams(['document_type_id' => (string) $this->invoice->id], $this->admin)->hasFieldFilters());
        $this->assertSame(['document_type_id' => (string) $this->invoice->id], DocumentListCriteria::fromParams(['document_type_id' => (string) $this->invoice->id, 'fields' => ['vs' => ['equals' => '']]], $this->admin)->toParams(), 'An empty value is no filter.');
    }

    public function test_contains_builds_one_expression_per_word_from_the_stem(): void
    {
        $this->assertSame(['match' => '+Netkraj*', 'patterns' => [ListFieldFilter::wordStart('Netkraj')]], ListFieldFilter::words('Netkraje'), 'Netkraje gives the stem only, not also the word as written.');
        $this->assertSame('(?i)(?<![\p{L}\p{N}_])(?:'.TextFolder::regex('Netkraj').')', ListFieldFilter::wordStart('Netkraj'), 'A word starts where FULLTEXT starts one: the underscore belongs to the word.');
        $this->assertSame([ListFieldFilter::wordStart('Netkraj'), ListFieldFilter::wordStart('s'), ListFieldFilter::wordStart('r'), ListFieldFilter::wordStart('o')], ListFieldFilter::words('"Netkraj s.r.o."')['patterns'] ?? null, 'Short words are checked as written, quotes are ignored.');
        $this->assertSame(['+faktur*'], [ListFieldFilter::words('faktura FAKTURY')['match'] ?? null], 'One expression per stem, whatever the case.');
        $this->assertSame('Zadejte slovo aspoň o 3 znacích, nebo použijte Je přesně.', ListFieldFilter::words('ab the'));
        $this->assertSame('Zadejte nejvýš 8 slov po 64 znacích.', ListFieldFilter::words('jedna dva tři čtyři pět šest sedm osm devět'));
        $this->assertSame('Zadejte nejvýš 8 slov po 64 znacích.', ListFieldFilter::words(str_repeat('a', 65)));
        $patterns = ListFieldFilter::words('splatno 2026 netkraj')['patterns'] ?? [];
        $this->assertContains(ListFieldFilter::wordStart('2026'), $patterns, 'A part of a date is checked as written.');
    }

    private function filterGroupOf(DocumentType $type): int
    {
        $group = DocumentGroup::query()->create(['name' => 'Skupina', 'name_key' => 'skupina', 'sort_order' => 1]);
        $type->forceFill(['group_id' => $group->id])->save();

        return (int) $group->id;
    }
}
