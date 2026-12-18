<?php

namespace Tests\Feature;

use App\Documents\CompanyIdentifiers;
use App\Models\AuditEvent;
use App\Models\Counterparty;
use App\Models\CounterpartyIdentifier;
use App\Models\Document;
use App\Models\DocumentCounterparty;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsCounterparties;
use Tests\TestCase;

/**
 * Milestone 22, part A2: the automatic counterparties of App\Documents\Counterparties::sync() from the identifiers
 * DocumentLinks hands over (service level; the recomputation of DocumentLinks comes with part A3), and the counterparty
 * of a remembered name (forName). One counterparty per company (an IČO and the Czech DIČ of its digits are one), never
 * our company, never a merge; a manual choice is left alone; a second run writes nothing; an orphan goes in the same
 * transaction unless a decision of people keeps it; concurrent runs meet at the unique index of identifiers. The set
 * tests/Fixtures/counterparties gives its 14 counterparties, 13 after the merge an administrator makes.
 */
class CounterpartiesSyncTest extends TestCase
{
    use BuildsCounterparties, RefreshDatabase;

    private User $admin;

    private DocumentType $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        $this->invoice = $this->partyType('Faktura');
        $this->ours();
    }

    private function document(?DocumentType $type = null): Document
    {
        return $this->partyDocument($type ?? $this->invoice, $this->admin);
    }

    /**
     * @param  array<int, list<array{kind: string, value: string}>|null>  $parties
     * @param  list<int>  $keep
     */
    private function sync(array $parties, array $keep = []): void
    {
        $this->counterparties()->sync($parties, $keep);
    }

    public function test_a_new_identifier_makes_an_unnamed_counterparty_with_an_automatic_row_and_the_document_stays(): void
    {
        $document = $this->document();
        $before = DB::table('documents')->where('id', $document->id)->first();
        $events = AuditEvent::query()->count();

        $writes = $this->writesOf(fn () => $this->sync([$document->id => self::party('company 41862739')]));

        $counterparty = Counterparty::query()->sole();
        $this->assertNull($counterparty->name);
        $this->assertNull($counterparty->merged_into_id);
        $this->assertSame(['company 41862739'], $this->identifiersOf($counterparty->id));
        $this->assertNull(CounterpartyIdentifier::query()->sole()->added_by, 'An identifier from a document has no person.');
        $row = DocumentCounterparty::query()->sole();
        $this->assertSame([$document->id, $counterparty->id, DocumentCounterparty::AUTO, null], [$row->document_id, $row->counterparty_id, $row->source, $row->set_by]);
        $this->assertEquals($before, DB::table('documents')->where('id', $document->id)->first(), 'The document itself never changes.');
        $this->assertSame([], preg_grep('/^update `(documents|document_types)`/', $writes), 'Neither the document nor its type is written.');
        $this->assertSame($events, AuditEvent::query()->count(), 'The synchronization is not audited.');
    }

    public function test_an_ico_and_the_czech_dic_of_its_digits_are_one_counterparty_other_countries_are_never_compared(): void
    {
        $czech = $this->document();
        $british = $this->document();
        $this->sync([
            $czech->id => self::party('company 41862739', 'vat CZ41862739'),
            $british->id => self::party('company 07294613', 'vat GB318407265'),
        ]);

        $this->assertSame(3, Counterparty::query()->count());
        $javor = (int) $this->holder('company 41862739');
        $this->assertSame(['company 41862739', 'vat CZ41862739'], $this->identifiersOf($javor));
        $this->assertSame([$javor => DocumentCounterparty::AUTO], $this->rowsOf($czech));
        $this->assertNotSame($this->holder('company 07294613'), $this->holder('vat GB318407265'), 'A GB VAT number never compares with a company number: two counterparties until a person merges them.');
        $this->assertCount(2, $this->rowsOf($british));
    }

    /**
     * @return array<string, array{0: list<string>, 1: list<string>, 2: bool}>
     */
    public static function joiningOrders(): array
    {
        $orders = [
            'the DIČ alone after the IČO' => [['company 63195728'], ['vat CZ63195728']],
            'the IČO alone after the DIČ' => [['vat CZ63195728'], ['company 63195728']],
            'both after the DIČ alone' => [['vat CZ63195728'], ['company 63195728', 'vat CZ63195728']],
        ];
        $cases = [];
        foreach ($orders as $name => [$first, $second]) {
            $cases[$name.', two runs'] = [$first, $second, false];
            $cases[$name.', one batch'] = [$first, $second, true];
        }

        return $cases;
    }

    /**
     * @param  list<string>  $first
     * @param  list<string>  $second
     */
    #[DataProvider('joiningOrders')]
    public function test_an_identifier_found_through_its_twin_joins_that_counterparty(array $first, array $second, bool $oneBatch): void
    {
        $a = $this->document();
        $b = $this->document();
        if ($oneBatch) {
            $this->sync([$a->id => self::party(...$first), $b->id => self::party(...$second)]);
        } else {
            $this->sync([$a->id => self::party(...$first)]);
            $this->sync([$b->id => self::party(...$second)]);
        }

        $counterparty = Counterparty::query()->sole();
        $this->assertSame(['company 63195728', 'vat CZ63195728'], $this->identifiersOf($counterparty->id), 'The twin found is added to the counterparty, whichever document comes first, also when the other one made it in the same batch.');
        $this->assertSame([$a->id, $b->id], $this->documentsOf($counterparty->id));
    }

    public function test_two_firms_on_one_document_are_two_counterparties(): void
    {
        $contract = $this->document();
        $this->sync([$contract->id => self::party('company 59318274', 'vat CZ59318274', 'vat CZ63195728')]);

        $modrin = (int) $this->holder('company 59318274');
        $rybnik = (int) $this->holder('vat CZ63195728');
        $this->assertNotSame($modrin, $rybnik);
        $this->assertSame(['company 59318274', 'vat CZ59318274'], $this->identifiersOf($modrin));
        $this->assertSame(['vat CZ63195728'], $this->identifiersOf($rybnik));
        $this->assertSame([$modrin => 'auto', $rybnik => 'auto'], $this->rowsOf($contract));
    }

    public function test_our_company_never_becomes_a_counterparty(): void
    {
        $ours = $this->document();
        $mixed = $this->document();
        $this->sync([$ours->id => self::party('company 87654321', 'vat CZ87654321'), $mixed->id => self::party('vat CZ87654321', 'company 52714069')]);

        $this->assertSame([], $this->rowsOf($ours));
        $this->assertNull($this->holder('company 87654321'));
        $this->assertNull($this->holder('vat CZ87654321'));
        $this->assertSame(['company 52714069'], $this->identifiersOf((int) Counterparty::query()->sole()->id));

        $this->ours('52714069', null);
        $this->sync([$mixed->id => self::party('vat CZ87654321', 'company 52714069')]);
        $this->assertSame(1, Counterparty::query()->count(), 'Naše firma changed: the former one is a firm like any other, the new one is ours.');
        $this->assertSame(['vat CZ87654321'], $this->identifiersOf((int) $this->holder('vat CZ87654321')));
        $this->assertNull($this->holder('company 52714069'), 'The counterparty of the new Naše firma lost its document and nothing kept it.');
    }

    public function test_unknown_identifiers_change_nothing(): void
    {
        $document = $this->document();
        $this->sync([$document->id => self::party('company 41862739')]);
        $rows = $this->rowsOf($document);

        $this->assertSame([], $this->writesOf(fn () => $this->sync([$document->id => null])));
        $this->assertSame($rows, $this->rowsOf($document));
        $this->assertSame(1, Counterparty::query()->count());
    }

    public function test_manual_rows_block_the_automatic_assignment(): void
    {
        $chosen = $this->counterpartyOn($this->document(), 'company 47290615');
        $document = $this->document();
        $this->sync([$document->id => self::party('company 41862739')]);
        $this->counterparties()->choose($this->requestBy($this->admin), $this->admin, $document, [$chosen]);

        $this->assertSame([], $this->writesOf(fn () => $this->sync([$document->id => self::party('company 52714069')])), 'A document with a manual choice is skipped.');
        $this->assertSame([$chosen => DocumentCounterparty::MANUAL], $this->rowsOf($document));
        $this->assertNull($this->holder('company 52714069'));

        $this->invoice->forceFill(['counterparties' => false])->save();
        $this->sync([$document->id => []]);
        $this->assertSame([$chosen => DocumentCounterparty::MANUAL], $this->rowsOf($document), 'Switching the type off keeps the manual rows.');
    }

    public function test_a_batch_takes_the_same_few_queries_whatever_its_size_and_one_insert_per_new_counterparty_a_second_run_writes_nothing(): void
    {
        $batch = function (int $from, int $size) {
            $parties = [];
            foreach (range($from, $from + $size - 1) as $i) {
                $digits = sprintf('%02d', $i);
                $parties[$this->document()->id] = self::party('company 418627'.$digits, 'vat CZ418627'.$digits, 'vat GB3184072'.$digits);
            }

            return $parties;
        };
        $queries = function (array $parties) {
            $count = 0;
            $created = 0;
            DB::listen(function (QueryExecuted $query) use (&$count, &$created) {
                $count++;
                $created += str_starts_with($query->sql, 'insert into `counterparties`') ? 1 : 0;
            });
            $this->sync($parties);

            return [$count, $created];
        };
        $small = $batch(1, 2);
        $large = $batch(3, 8);

        [$smallFirst, $smallCreated] = $queries($small);
        [$largeFirst, $largeCreated] = $queries($large);
        $this->assertSame([4, 16], [$smallCreated, $largeCreated], 'A counterparty for the Czech firm and one for its GB VAT number on every document.');
        $this->assertSame(20, Counterparty::query()->count());
        $this->assertSame($smallFirst - $smallCreated, $largeFirst - $largeCreated, 'A first run: the same few queries whatever the size of the batch, and one insert for each new counterparty.');

        $this->assertSame([], $this->writesOf(fn () => $this->sync($large)), 'A second run writes nothing.');
        [$two] = $queries($small);
        $this->assertLessThanOrEqual(5, $two, 'Our company, the locked documents, their types, their rows and the locked identifiers.');
        $this->assertSame($two, $queries($large)[0], 'No query per document.');
    }

    public function test_a_type_with_the_switch_off_loses_its_automatic_rows_and_their_orphans(): void
    {
        $order = $this->partyType('Objednávka');
        $invoice = $this->document();
        $other = $this->document($order);
        $this->sync([$invoice->id => self::party('company 41862739'), $other->id => self::party('company 52714069')]);
        $shared = $this->document($order);
        $this->sync([$shared->id => self::party('company 41862739')]);

        $this->invoice->forceFill(['counterparties' => false])->save();
        $this->sync([$invoice->id => self::party('company 41862739', 'company 63195728')]);

        $this->assertSame([], $this->rowsOf($invoice));
        $this->assertNull($this->holder('company 63195728'), 'Nothing new comes for a type with the switch off.');
        $this->assertNotNull($this->holder('company 41862739'), 'A counterparty with a document of another type stays.');

        $order->forceFill(['counterparties' => false])->save();
        $this->sync([$other->id => self::party('company 52714069'), $shared->id => self::party('company 41862739')]);
        $this->assertSame(0, Counterparty::query()->count(), 'Orphans go with the automatic rows.');
    }

    public function test_an_orphan_goes_in_the_same_transaction_unless_a_decision_of_people_keeps_it(): void
    {
        $documents = [];
        foreach (['plain' => '11111111', 'named' => '22222222', 'by_person' => '33333333', 'remembered' => '44444444', 'merge_target' => '55555555', 'shared' => '66666666'] as $case => $ico) {
            $documents[$case] = $this->document();
            $this->sync([$documents[$case]->id => self::party('company '.$ico)]);
        }
        $other = $this->document();
        $this->sync([$other->id => self::party('company 66666666')]);
        $ids = array_map(fn (Document $document) => (int) array_key_first($this->rowsOf($document)), $documents);
        $request = $this->requestBy($this->admin);

        $this->counterparties()->name($request, $this->admin, Counterparty::query()->findOrFail($ids['named']), 'Truhlářství Javor s.r.o.');
        $this->counterparties()->addIdentifier($request, $this->admin, Counterparty::query()->findOrFail($ids['by_person']), 'vat', 'GB318407265');
        $documents['merge_source'] = $this->document();
        $source = $this->counterpartyOn($documents['merge_source'], 'company 77777777');
        $this->counterparties()->merge($request, $this->admin, Counterparty::query()->findOrFail($source), Counterparty::query()->findOrFail($ids['merge_target']));

        $levels = [];
        $began = 0;
        Event::listen(TransactionBeginning::class, function () use (&$began) {
            $began++;
        });
        $base = DB::transactionLevel();
        DB::listen(function (QueryExecuted $query) use (&$levels) {
            if (preg_match('/^delete from `(counterparties|document_counterparties)`/', $query->sql, $table) === 1) {
                $levels[$table[1]] = DB::transactionLevel();
            }
        });
        $this->sync(array_fill_keys(array_map(fn (Document $document) => $document->id, $documents), []), [$ids['remembered']]);

        $this->assertSame(1, $began, 'One transaction for the whole batch.');
        $this->assertSame(['document_counterparties' => $base + 1, 'counterparties' => $base + 1], $levels, 'The rows and the orphans go in the same transaction.');
        $this->assertNull(Counterparty::query()->find($ids['plain']), 'Without a document, a name, an identifier of a person, a remembered name or a merge into it.');
        foreach (['named', 'by_person', 'remembered', 'merge_target', 'shared'] as $case) {
            $this->assertNotNull(Counterparty::query()->find($ids[$case]), "$case keeps the counterparty.");
        }
        $this->assertSame([], $this->documentsOf($ids['merge_target']), 'The unnamed target of a merge stays without documents.');
        $this->assertSame($ids['merge_target'], $this->counterparties()->visibleFor($this->admin, $source)?->id, 'The merged id still leads to its target.');
        $this->assertSame(['company 33333333', 'vat GB318407265'], $this->identifiersOf($ids['by_person']), 'The identifiers from documents stay with a counterparty that is kept.');
    }

    public function test_the_unique_index_keeps_one_counterparty_per_identifier(): void
    {
        $first = $this->counterpartyOn($this->document(), 'company 41862739');
        $second = Counterparty::query()->create([]);

        try {
            CounterpartyIdentifier::query()->create(['counterparty_id' => $second->id, 'kind' => 'company', 'value' => '41862739']);
            $this->fail('The unique index refuses a second counterparty for one identifier.');
        } catch (QueryException $e) {
            $this->assertSame(1062, $e->errorInfo[1] ?? null);
        }

        $twice = $this->document();
        $this->sync([$twice->id => self::party('company 41862739', 'company 41862739')]);
        $this->assertSame([$first => DocumentCounterparty::AUTO], $this->rowsOf($twice));
        $this->assertSame(1, CounterpartyIdentifier::query()->count());
    }

    /**
     * @return array<string, array{0: bool, 1: bool}>
     */
    public static function setRuns(): array
    {
        return [
            'one by one backwards' => [false, false],
            'one batch of the documents in order' => [true, false],
            'one batch of the documents made backwards' => [true, true],
        ];
    }

    #[DataProvider('setRuns')]
    public function test_the_set_of_counterparties_gives_its_fourteen_counterparties_and_thirteen_after_the_merge(bool $oneBatch, bool $madeBackwards): void
    {
        /** @var array{our_company: list<array{ico: string, dic: string}>, types: array<string, array{name: string, counterparties: bool}>, documents: array<string, array{type: string, name: string}>, identifiers: array<string, list<array{kind: string, value: string}>>, remembered_names: list<array{identifier: array{kind: string, value: string}, documents: list<string>, counterparty: string}>, counterparties: array<string, array{identifiers: list<array{kind: string, value: string}>, documents: list<string>, documents_with_remembered_names?: list<string>}>, without_counterparty: list<string>, without_counterparty_with_remembered_names: list<string>, merges: list<array{source: string, target: string, result: array{identifiers: list<array{kind: string, value: string}>, documents: list<string>}, counterparties_after: int}>} $expected */
        $expected = json_decode((string) file_get_contents(base_path('tests/Fixtures/counterparties/expected.json')), true);
        $ours = [];
        foreach ($expected['our_company'] as $row) {
            $ours = [...$ours, ['kind' => CompanyIdentifiers::COMPANY, 'value' => $row['ico']], ['kind' => CompanyIdentifiers::VAT, 'value' => $row['dic']]];
        }
        $this->ours($expected['our_company'][0]['ico'], $expected['our_company'][0]['dic']);
        $types = array_map(fn (array $type) => DocumentType::factory()->create(['name' => $type['name'], 'counterparties' => $type['counterparties']]), $expected['types']);
        $documents = array_map(fn (array $row) => $this->partyDocument($types[$row['type']], $this->admin, $row['name']), $madeBackwards ? array_reverse($expected['documents'], true) : $expected['documents']);
        $parties = [];
        foreach ($expected['identifiers'] as $key => $identifiers) {
            $parties[$documents[$key]->id] = CompanyIdentifiers::without(array_values(array_map(fn (array $identifier) => ['kind' => $identifier['kind'], 'value' => $identifier['value']], $identifiers)), $ours);
        }
        $this->assertCount(20, $parties);
        $ids = fn (array $keys) => array_values(array_map(fn (string $key) => $documents[$key]->id, $keys));
        $sorted = function (array $values) {
            sort($values);

            return $values;
        };
        $check = function (string $documentsKey) use ($expected, $ids, $sorted) {
            foreach ($expected['counterparties'] as $key => $counterparty) {
                $written = array_map(fn (array $identifier) => $identifier['kind'].' '.$identifier['value'], $counterparty['identifiers']);
                $holder = $this->holder($written[0]);
                $this->assertNotNull($holder, "$key has a counterparty.");
                $this->assertSame($sorted($written), $this->identifiersOf($holder), "$key: its identifiers.");
                $this->assertSame($sorted($ids($counterparty[$documentsKey] ?? $counterparty['documents'])), $this->documentsOf($holder), "$key: its documents.");
            }
        };

        if ($oneBatch) {
            $this->sync($parties);
        } else {
            foreach (array_reverse($parties, true) as $id => $party) {
                $this->sync([$id => $party]);
            }
        }
        $this->assertSame(14, Counterparty::query()->count());
        $this->assertCount(14, $expected['counterparties']);
        $check('documents');
        foreach ($ids($expected['without_counterparty']) as $id) {
            $this->assertSame([], DocumentCounterparty::query()->where('document_id', $id)->pluck('id')->all());
        }
        $this->assertSame([], $this->writesOf(fn () => $this->sync($parties)), 'A second run of the whole set writes nothing.');

        $name = $expected['remembered_names'][0];
        $vrana = (int) $this->holder($name['identifier']['kind'].' '.$name['identifier']['value']);
        foreach ($name['documents'] as $key) {
            $parties[$documents[$key]->id] = $parties[$documents[$key]->id] === [] ? [$name['identifier']] : $parties[$documents[$key]->id];
        }
        $this->sync($parties, [$vrana]);
        $this->assertSame(14, Counterparty::query()->count(), 'An approved name finds the counterparty its identifier has.');
        $check('documents_with_remembered_names');
        foreach ($ids($expected['without_counterparty_with_remembered_names']) as $id) {
            $this->assertSame([], DocumentCounterparty::query()->where('document_id', $id)->pluck('id')->all());
        }

        $merge = $expected['merges'][0];
        $source = $this->holder($expected['counterparties'][$merge['source']]['identifiers'][0]['kind'].' '.$expected['counterparties'][$merge['source']]['identifiers'][0]['value']);
        $target = (int) $this->holder($expected['counterparties'][$merge['target']]['identifiers'][0]['kind'].' '.$expected['counterparties'][$merge['target']]['identifiers'][0]['value']);
        $this->counterparties()->merge($this->requestBy($this->admin), $this->admin, Counterparty::query()->findOrFail($source), Counterparty::query()->findOrFail($target));
        $this->sync($parties, [$vrana]);
        $this->assertSame($merge['counterparties_after'], $this->unmerged());
        $this->assertSame(13, $this->unmerged());
        $this->assertSame($sorted(array_map(fn (array $identifier) => $identifier['kind'].' '.$identifier['value'], $merge['result']['identifiers'])), $this->identifiersOf($target));
        $this->assertSame($sorted($ids($merge['result']['documents'])), $this->documentsOf($target), 'A new synchronization keeps them one.');
    }

    public function test_for_name_returns_the_first_counterparty_found_and_creates_one_only_when_none_is_found(): void
    {
        $company = $this->counterpartyOn($this->document(), 'company 47290615');
        $vat = $this->counterpartyOn($this->document(), 'vat GB318407265');
        $czech = $this->counterpartyOn($this->document(), 'vat CZ63195728');
        $names = $this->counterparties();
        $count = Counterparty::query()->count();
        $identifiers = CounterpartyIdentifier::query()->count();

        $this->assertSame($vat, $names->forName(self::party('company 12345678', 'vat GB318407265')), 'The first identifier is unknown, the second belongs to another counterparty: that one.');
        $this->assertSame($company, $names->forName(self::party('vat GB318407265', 'company 47290615')), 'Company identifiers first.');
        $this->assertSame($czech, $names->forName(self::party('company 63195728')), 'An IČO finds the Czech DIČ of its digits.');
        $this->assertSame([$count, $identifiers], [Counterparty::query()->count(), CounterpartyIdentifier::query()->count()], 'Nothing is created, added or merged for a counterparty found.');
        $this->assertSame([$company, $vat, $czech], array_values(array_map('intval', Counterparty::query()->whereNull('merged_into_id')->orderBy('id')->pluck('id')->all())));

        $new = $names->forName(self::party('vat CZ59318274', 'company 59318274'));
        $this->assertNotContains($new, [$company, $vat, $czech]);
        $this->assertNull(Counterparty::query()->findOrFail($new)->name);
        $this->assertSame(['company 59318274', 'vat CZ59318274'], $this->identifiersOf($new));
        $this->assertSame([], $this->documentsOf($new));
        $this->assertSame($new, $names->forName(self::party('company 59318274')), 'The same name again finds it.');

        $this->expectException(InvalidArgumentException::class);
        $names->forName(self::party('company 12-345678'));
    }
}
