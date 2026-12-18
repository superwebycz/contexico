<?php

namespace Tests\Feature;

use App\Documents\CounterpartyException;
use App\Documents\DocumentLinks;
use App\Enums\DocumentStatus;
use App\Jobs\RecomputeLinkChecks;
use App\Jobs\SyncCounterpartyDocuments;
use App\Models\AuditEvent;
use App\Models\Counterparty;
use App\Models\CounterpartyIdentifier;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentCounterparty;
use App\Models\DocumentIdentifier;
use App\Models\DocumentLink;
use App\Models\DocumentType;
use App\Models\RememberedName;
use App\Models\User;
use App\Settings\AppSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsCounterparties;
use Tests\Concerns\BuildsLinks;
use Tests\TestCase;

/**
 * Milestone 22, part A3: the counterparties through the recomputation of DocumentLinks — refresh() and refreshMany()
 * synchronize them after the identifiers (a type with the switch Protistrany takes part), --missing takes documents
 * whose counterparties were never computed, a change of Naše firma synchronizes every document again, the checks of
 * links compare the counterparties chosen by hand (never with our company), and the coordinated actions (choose,
 * restore, merge, identifiers, the switch of a type) write the counterparties, then synchronize and check the documents
 * they touch, in one transaction or in the queue above DocumentLinks::AT_ONCE documents. The set
 * tests/Fixtures/counterparties gives its counterparties from the texts of its documents.
 */
class CounterpartiesLinkingTest extends TestCase
{
    use BuildsCounterparties, BuildsLinks, RefreshDatabase;

    private const COUNTERPARTY_WRITES = '/^\s*(insert(?: ignore)? into|update|delete from) `(counterparties|counterparty_identifiers|document_counterparties)`/i';

    private User $admin;

    private DocumentType $invoice;

    private DocumentLinks $links;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('documents');
        $this->admin = User::factory()->admin()->create();
        $this->invoice = $this->partyType('Faktura');
        $this->ours();
        $this->links = $this->app->make(DocumentLinks::class);
    }

    private function withText(string $text, ?DocumentType $type = null, string $name = 'Doklad'): Document
    {
        $document = $this->linkDocument($this->admin, $type ?? $this->invoice, $name);
        $this->indexedFile($document, $text, 'priloha.txt');

        return $document;
    }

    /**
     * The writes of the action to the tables of counterparties.
     *
     * @return list<string>
     */
    private function counterpartyWrites(callable $action): array
    {
        return array_values(preg_grep(self::COUNTERPARTY_WRITES, $this->writesOf($action)) ?: []);
    }

    /**
     * The link of the two documents seen from the first one in its detail (the checks of milestone 19 and the source).
     *
     * @return array<string, mixed>
     */
    private function checksSeenFrom(Document $document, Document $other): array
    {
        foreach ($this->links->relatedFor($this->admin, $document)['links'] as $link) {
            if ($link['document']['id'] === $other->id) {
                return $link['checks'];
            }
        }
        $this->fail('The documents are not linked.');
    }

    private function linkOf(Document $document, Document $other): DocumentLink
    {
        return DocumentLink::query()->where('document_a_id', min($document->id, $other->id))->where('document_b_id', max($document->id, $other->id))->sole();
    }

    /**
     * Documents of the type inserted at once, without model events (a large archive).
     *
     * @return list<int>
     */
    private function manyDocuments(DocumentType $type, int $count): array
    {
        $now = Carbon::now();
        $department = Department::query()->value('id') ?? Department::factory()->create()->id;
        $rows = [];
        for ($n = 1; $n <= $count; $n++) {
            $rows[] = ['document_type_id' => $type->id, 'type_version' => $type->version, 'department_id' => $department, 'name' => "Hromadný doklad $n",
                'status' => DocumentStatus::Draft->value, 'metadata' => '[]', 'created_by' => $this->admin->id, 'created_at' => $now, 'updated_at' => $now];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('documents')->insert($chunk);
        }

        return array_values(array_map('intval', DB::table('documents')->where('document_type_id', $type->id)->where('name', 'like', 'Hromadný doklad %')->orderBy('id')->pluck('id')->all()));
    }

    /**
     * Rows of the counterparty for the documents, inserted at once.
     *
     * @param  list<int>  $documentIds
     */
    private function rowsFor(array $documentIds, int $counterpartyId, string $source): void
    {
        foreach (array_chunk($documentIds, 200) as $chunk) {
            DocumentCounterparty::query()->insert(array_map(fn (int $id) => ['document_id' => $id, 'counterparty_id' => $counterpartyId, 'source' => $source,
                'set_by' => $source === DocumentCounterparty::MANUAL ? $this->admin->id : null, 'created_at' => Carbon::now()], $chunk));
        }
    }

    /**
     * An identifier the documents give, stored as their recomputation stores it (from a text), inserted at once; their
     * identifiers count as computed.
     *
     * @param  list<int>  $documentIds
     */
    private function storedIdentifier(array $documentIds, string $kind, string $value): void
    {
        foreach (array_chunk($documentIds, 200) as $chunk) {
            DB::table('document_identifiers')->insert(array_map(fn (int $id) => ['document_id' => $id, 'kind' => $kind, 'value' => $value, 'source' => DocumentIdentifier::FROM_TEXT, 'created_at' => Carbon::now()], $chunk));
        }
        DB::table('documents')->whereIn('id', $documentIds)->update(['identifiers_refreshed_at' => Carbon::now()]);
    }

    /**
     * The text of every attachment of the documents replaced, without model events (a recomputation reads it next).
     *
     * @param  list<int>  $documentIds
     */
    private function replaceTexts(array $documentIds, string $text): void
    {
        DB::table('document_file_texts')->whereIn('document_file_id', DB::table('document_files')->select('id')->whereIn('document_id', $documentIds))->update(['content' => $text]);
    }

    /**
     * How many times the action checks links: each run of the checks locks the rows of its links.
     */
    private function linkChecks(callable $action): int
    {
        $count = 0;
        DB::listen(function ($query) use (&$count) {
            if (preg_match('/^select .* from `document_links` where `id` in .* for update$/i', $query->sql) === 1) {
                $count++;
            }
        });
        $action();

        return $count;
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function setRuns(): array
    {
        return [
            'recomputed together (refreshMany)' => [true],
            'one by one backwards (refresh)' => [false],
        ];
    }

    #[DataProvider('setRuns')]
    public function test_the_set_through_the_recomputation_gives_its_counterparties_the_remembered_name_its_own_and_thirteen_after_the_merge(bool $together): void
    {
        /** @var array{our_company: list<array{ico: string, dic: string}>, types: array<string, array{name: string, counterparties: bool, fields: list<array{key: string, name: string, data_type: string}>}>, documents: array<string, array{type: string, name: string, file: string, fields: array<string, mixed>}>, remembered_names: list<array{name: string, identifier: array{kind: string, value: string}, documents: list<string>}>, counterparties: array<string, array{identifiers: list<array{kind: string, value: string}>, documents: list<string>, documents_with_remembered_names?: list<string>}>, without_counterparty: list<string>, without_counterparty_with_remembered_names: list<string>, merges: list<array{source: string, target: string, result: array{identifiers: list<array{kind: string, value: string}>, documents: list<string>}, counterparties_after: int}>} $expected */
        $expected = json_decode((string) file_get_contents(base_path('tests/Fixtures/counterparties/expected.json')), true);
        $this->ours($expected['our_company'][0]['ico'], $expected['our_company'][0]['dic']);
        $types = [];
        foreach ($expected['types'] as $key => $type) {
            $types[$key] = DocumentType::factory()->create(['name' => $type['name'], 'counterparties' => $type['counterparties']]);
            $types[$key]->defineFields(array_map(fn (array $field) => [...$field, 'required' => false, 'options' => null], $type['fields']));
        }
        $documents = [];
        foreach ($expected['documents'] as $key => $row) {
            $documents[$key] = $this->linkDocument($this->admin, $types[$row['type']], $row['name'], $row['fields']);
            $this->indexedFile($documents[$key], (string) file_get_contents(base_path('tests/Fixtures/counterparties/'.$row['file'])), $key.'.txt');
        }
        $recompute = function () use ($together, $documents) {
            if ($together) {
                $this->links->refreshMany();
            } else {
                foreach (array_reverse($documents) as $document) {
                    $this->links->refresh($document);
                }
            }
        };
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
        $updated = DB::table('documents')->orderBy('id')->pluck('updated_at', 'id')->all();

        $recompute();
        $this->assertSame(14, Counterparty::query()->count());
        $check('documents');
        $this->assertSame([], Counterparty::query()->whereNotNull('name')->pluck('id')->all(), 'The types of the set have no name field of an identifier field (no supplier for supplier_ico): no counterparty has a name, not even a proposal (part A3b).');
        foreach ($ids($expected['without_counterparty']) as $id) {
            $this->assertSame([], DocumentCounterparty::query()->where('document_id', $id)->pluck('id')->all());
        }
        $this->assertNull($this->holder('company 87654321'), 'Our company is never a counterparty.');
        $this->assertSame([DocumentCounterparty::AUTO], DocumentCounterparty::query()->distinct()->pluck('source')->all());
        $this->assertSame(0, DB::table('documents')->whereNull('counterparties_refreshed_at')->count(), 'Every document counts as computed.');
        $this->assertSame([], $this->counterpartyWrites($recompute), 'A second recomputation of the whole set writes nothing to the counterparties.');

        $name = $expected['remembered_names'][0];
        $vrana = (int) $this->holder($name['identifier']['kind'].' '.$name['identifier']['value']);
        $remembered = $this->links->createName($this->requestBy($this->admin), $this->admin, $name['name'], $name['identifier']['value'], null);
        $this->assertNotNull($remembered);
        $this->assertSame($vrana, RememberedName::query()->findOrFail($remembered->id)->counterparty_id, 'The approved name gets the counterparty of its IČO; DocumentLinks writes it.');
        $this->assertSame(14, Counterparty::query()->count(), 'An approved name finds the counterparty its identifier has.');
        $recompute();
        $check('documents_with_remembered_names');
        foreach ($ids($expected['without_counterparty_with_remembered_names']) as $id) {
            $this->assertSame([], DocumentCounterparty::query()->where('document_id', $id)->pluck('id')->all());
        }

        $merge = $expected['merges'][0];
        $source = (int) $this->holder($expected['counterparties'][$merge['source']]['identifiers'][0]['kind'].' '.$expected['counterparties'][$merge['source']]['identifiers'][0]['value']);
        $target = (int) $this->holder($expected['counterparties'][$merge['target']]['identifiers'][0]['kind'].' '.$expected['counterparties'][$merge['target']]['identifiers'][0]['value']);
        $this->assertSame(['queued' => false], $this->links->mergeCounterparties($this->requestBy($this->admin), $this->admin, Counterparty::query()->findOrFail($source), Counterparty::query()->findOrFail($target)));
        $recompute();
        $this->assertSame($merge['counterparties_after'], $this->unmerged());
        $this->assertSame(13, $this->unmerged());
        $this->assertSame($sorted(array_map(fn (array $identifier) => $identifier['kind'].' '.$identifier['value'], $merge['result']['identifiers'])), $this->identifiersOf($target));
        $this->assertSame($sorted($ids($merge['result']['documents'])), $this->documentsOf($target), 'A new recomputation keeps them one.');
        $this->assertSame($updated, DB::table('documents')->orderBy('id')->pluck('updated_at', 'id')->all(), 'The documents themselves never change.');
    }

    public function test_a_type_with_the_switch_alone_takes_part_and_one_document_is_synchronized_after_its_identifiers(): void
    {
        $this->assertSame([$this->invoice->id], $this->links->participatingTypes(), 'The switch Protistrany alone, without Propojení.');
        $off = $this->partyType('Poznámka', false);
        $document = $this->withText("Faktura\nDodavatel: Truhlářství Javor s.r.o., IČO: 41862739, DIČ: CZ41862739\nOdběratel: Měřicí odběratel a.s., IČO: 87654321\n");
        $note = $this->withText("Poznámka\nIČO: 52714069\n", $off);

        $this->links->refresh($document);
        $this->links->refresh($note);

        $javor = (int) $this->holder('company 41862739');
        $this->assertSame(['company 41862739', 'vat CZ41862739'], $this->identifiersOf($javor));
        $this->assertSame([$javor => DocumentCounterparty::AUTO], $this->rowsOf($document));
        $this->assertSame([['kind' => 'company', 'value' => '41862739'], ['kind' => 'vat', 'value' => 'CZ41862739']], $this->links->counterparty($document));
        $this->assertSame([], $this->rowsOf($note), 'A type without the switch and without Propojení takes no part.');
        $this->assertNull($this->holder('company 52714069'));
        $this->assertNotNull(DB::table('documents')->where('id', $note->id)->value('counterparties_refreshed_at'));
    }

    public function test_a_manual_choice_survives_refresh_refresh_many_and_the_command_and_restoring_brings_the_automatic_one_back(): void
    {
        $alfa = $this->withText("Dodavatel: Alfa s.r.o., IČO: 41862739\n");
        $beta = $this->withText("Dodavatel: Beta s.r.o., IČO: 52714069\nOdběratel: IČO 87654321\n");
        $this->links->refreshMany();
        $alfaParty = (int) $this->holder('company 41862739');
        $betaParty = (int) $this->holder('company 52714069');
        $this->assertSame([$betaParty => DocumentCounterparty::AUTO], $this->rowsOf($beta));

        $this->assertSame([$alfaParty], $this->links->chooseCounterparties($this->requestBy($this->admin), $this->admin, $beta, [$alfaParty]));
        $this->assertSame([$alfaParty => DocumentCounterparty::MANUAL], $this->rowsOf($beta));
        $this->links->refresh($beta);
        $this->assertSame([$alfaParty => DocumentCounterparty::MANUAL], $this->rowsOf($beta), 'refresh() keeps the manual choice.');
        $this->links->refreshMany();
        $this->assertSame([$alfaParty => DocumentCounterparty::MANUAL], $this->rowsOf($beta), 'refreshMany() of every document keeps it.');
        Artisan::call('contexico:link-documents', ['--all' => true]);
        $this->assertSame([$alfaParty => DocumentCounterparty::MANUAL], $this->rowsOf($beta), 'contexico:link-documents --all keeps it.');
        $this->assertSame([['kind' => 'company', 'value' => '52714069']], $this->links->counterparty($beta), 'The counterparty by the document reads its own identifiers only.');

        $this->assertSame(1, $this->links->restoreCounterparties($this->requestBy($this->admin), $beta));
        $this->assertSame([(int) $this->holder('company 52714069') => DocumentCounterparty::AUTO], $this->rowsOf($beta), 'The automatic counterparty comes back from the stored identifiers.');
        $this->assertSame([], $this->counterpartyWrites(fn () => $this->links->refreshMany()), 'Nothing left to synchronize after restore().');
        $this->assertSame(['document.counterparty_set', 'document.counterparty_cleared'], AuditEvent::query()->where('subject_id', $beta->id)->where('event', 'like', 'document.counterparty%')->orderBy('id')->pluck('event')->all());
    }

    public function test_switching_the_type_off_removes_the_automatic_counterparties_and_their_orphans_and_switching_on_waits_for_a_recomputation(): void
    {
        $order = $this->partyType('Objednávka');
        $auto = $this->withText("IČO: 41862739\n");
        $lonely = $this->withText("IČO: 59318274\n");
        $chosen = $this->withText("IČO: 63195728\n");
        $source = $this->withText("IČO: 47290615\n", $order);
        $this->links->refreshMany();
        $alfa = (int) $this->holder('company 41862739');
        $vrana = (int) $this->holder('company 47290615');
        $this->links->chooseCounterparties($this->requestBy($this->admin), $this->admin, $chosen, [$vrana]);
        $this->assertGreaterThan(0, DB::table('document_identifiers')->where('document_id', $auto->id)->count());

        $before = $this->links->participatingTypes();
        $this->invoice->forceFill(['counterparties' => false])->save();
        $this->assertSame(['queued' => false], $this->links->forgetRefreshed($this->invoice->id, $before, true));

        $this->assertSame([], $this->rowsOf($auto));
        $this->assertSame([], $this->rowsOf($lonely));
        $this->assertNull($this->holder('company 59318274'), 'An orphan goes with the automatic rows.');
        $this->assertNull($this->holder('company 41862739'));
        $this->assertNull(Counterparty::query()->find($alfa));
        $this->assertSame([$vrana => DocumentCounterparty::MANUAL], $this->rowsOf($chosen), 'A manual choice stays stored.');
        $this->assertSame([$vrana => DocumentCounterparty::AUTO], $this->rowsOf($source), 'Another type keeps its counterparties.');
        $this->assertSame(0, DB::table('document_identifiers')->where('document_id', $auto->id)->count(), 'No longer taking part: its identifiers go too (milestone 19).');
        $this->assertSame('off', $this->counterparties()->ofDocument($this->admin, $auto)['state']);
        $this->assertNotContains($this->invoice->id, $this->links->participatingTypes());

        $before = $this->links->participatingTypes();
        $this->invoice->forceFill(['counterparties' => true])->save();
        $this->assertSame(['queued' => false], $this->links->forgetRefreshed($this->invoice->id, $before, false));
        $this->assertSame(3, DB::table('documents')->where('document_type_id', $this->invoice->id)->whereNull('counterparties_refreshed_at')->whereNull('identifiers_refreshed_at')->count());
        $this->assertNotNull(DB::table('documents')->where('id', $source->id)->value('counterparties_refreshed_at'));
        $this->assertSame([], $this->rowsOf($auto), 'Switching on recomputes no counterparty by itself.');
        $this->assertSame('pending', $this->counterparties()->ofDocument($this->admin, $auto)['state']);
        $this->assertSame('manual', $this->counterparties()->ofDocument($this->admin, $chosen)['state']);

        Artisan::call('contexico:link-documents');
        $this->assertStringContainsString('Documents recomputed: 3.', Artisan::output());
        $this->assertSame([(int) $this->holder('company 41862739') => DocumentCounterparty::AUTO], $this->rowsOf($auto));
        $this->assertSame([$vrana => DocumentCounterparty::MANUAL], $this->rowsOf($chosen));
    }

    public function test_switching_the_type_rechecks_the_links_of_its_documents_with_a_manual_choice(): void
    {
        $order = $this->partyType('Objednávka');
        $chosen = $this->withText("Faktura bez dodavatele\nOdběratel: IČO 87654321\n");
        $cited = $this->withText("IČO: 41862739\n", $order);
        $this->links->refreshMany();
        $this->links->link($this->requestBy($this->admin), $this->admin, $chosen, $cited);
        $this->links->chooseCounterparties($this->requestBy($this->admin), $this->admin, $chosen, [(int) $this->holder('company 41862739')]);
        $this->assertSame(DocumentLink::SAME, $this->linkOf($chosen, $cited)->counterparty_check);

        $before = $this->links->participatingTypes();
        $this->invoice->forceFill(['counterparties' => false])->save();
        $this->links->forgetRefreshed($this->invoice->id, $before, true);
        $this->assertSame(DocumentLink::UNKNOWN, $this->linkOf($chosen, $cited)->counterparty_check, 'With the switch off the manual choice does not count: the document has no identifiers.');

        $before = $this->links->participatingTypes();
        $this->invoice->forceFill(['counterparties' => true])->save();
        $this->links->forgetRefreshed($this->invoice->id, $before, false);
        $this->assertSame(DocumentLink::SAME, $this->linkOf($chosen, $cited)->counterparty_check, 'Switched on again, the manual choice counts at once.');
    }

    public function test_a_change_of_our_company_synchronizes_every_document_again_and_an_empty_one_changes_nothing(): void
    {
        $this->noOurs();
        $document = $this->withText("Dodavatel: Úklidová firma Lesk s.r.o., IČO: 52714069\nOdběratel: Měřicí odběratel a.s., IČO: 87654321\n");
        $this->links->refreshMany();
        $this->assertSame([], $this->rowsOf($document), 'Without Naše firma the counterparty is unknown: nothing is assigned.');
        $this->assertSame(0, Counterparty::query()->count());
        $this->assertSame('our_company_missing', $this->counterparties()->ofDocument($this->admin, $document)['state']);
        $this->assertSame([], $this->counterpartyWrites(fn () => (new RecomputeLinkChecks)->handle($this->links)), 'An empty Naše firma changes nothing.');

        $this->ours();
        (new RecomputeLinkChecks)->handle($this->links);
        $lesk = (int) $this->holder('company 52714069');
        $this->assertSame([$lesk => DocumentCounterparty::AUTO], $this->rowsOf($document), 'From the stored identifiers, no text read.');
        $this->assertNull($this->holder('company 87654321'));

        $this->ours('52714069', null);
        (new RecomputeLinkChecks)->handle($this->links);
        $this->assertNull(Counterparty::query()->find($lesk), 'The new Naše firma lost its document and nothing kept it.');
        $this->assertSame([(int) $this->holder('company 87654321') => DocumentCounterparty::AUTO], $this->rowsOf($document), 'The former Naše firma is a firm like any other.');
        $this->assertSame([0, 1, 1], AuditEvent::query()->where('event', 'settings.link_checks_recomputed')->orderBy('id')->get()->map(fn (AuditEvent $event) => $event->context['counterparties'] ?? null)->all(),
            'The number of documents whose counterparties changed is in the event of the run.');

        $rows = $this->rowsOf($document);
        $this->assertNotSame([], $rows);
        $this->noOurs();
        $this->assertSame([], $this->counterpartyWrites(function () use ($document) {
            $this->links->refresh($document);
            $this->links->refreshMany();
            (new RecomputeLinkChecks)->handle($this->links);
        }), 'Emptied once counterparties exist, Naše firma changes nothing either: refresh(), refreshMany() and the recomputation of checks.');
        $this->assertSame($rows, $this->rowsOf($document));
        $this->assertSame(1, Counterparty::query()->count());
        $this->assertSame(0, AuditEvent::query()->where('event', 'settings.link_checks_recomputed')->orderByDesc('id')->firstOrFail()->context['counterparties'] ?? null);
    }

    public function test_missing_takes_documents_whose_counterparties_were_never_computed(): void
    {
        $document = $this->withText("IČO: 41862739\n");
        Artisan::call('contexico:link-documents');
        $this->assertStringContainsString('Documents recomputed: 1.', Artisan::output());
        Artisan::call('contexico:link-documents');
        $this->assertStringContainsString('Documents recomputed: 0.', Artisan::output());

        DocumentCounterparty::query()->delete();
        Counterparty::query()->delete();
        DB::table('documents')->update(['counterparties_refreshed_at' => null]);
        $this->assertNotNull(DB::table('documents')->where('id', $document->id)->value('identifiers_refreshed_at'), 'As on an archive recomputed by version 0.21.');
        $this->assertSame('pending', $this->counterparties()->ofDocument($this->admin, $document)['state']);
        Artisan::call('contexico:link-documents');
        $this->assertStringContainsString('Documents recomputed: 1.', Artisan::output());
        $this->assertSame([(int) $this->holder('company 41862739') => DocumentCounterparty::AUTO], $this->rowsOf($document));
        Artisan::call('contexico:link-documents');
        $this->assertStringContainsString('Documents recomputed: 0.', Artisan::output());
    }

    public function test_the_check_of_a_link_compares_the_chosen_counterparty_without_our_company_and_goes_back_after_restore(): void
    {
        $order = $this->partyType('Objednávka');
        $chosen = $this->withText("Faktura bez dodavatele\nOdběratel: Měřicí odběratel a.s., IČO: 87654321\n");
        $same = $this->withText("Dodavatel: Alfa s.r.o., IČO: 41862739\n", $order);
        $other = $this->withText("Supplier: Harrowgate Joinery Ltd, VAT No: GB294173658\n", $order);
        $this->links->refreshMany();
        $alfa = (int) $this->holder('company 41862739');
        $this->assertSame(['queued' => false], $this->links->addCounterpartyIdentifier($this->requestBy($this->admin), $this->admin, Counterparty::query()->findOrFail($alfa), 'vat', 'GB 318 4072 65'));
        $this->links->link($this->requestBy($this->admin), $this->admin, $chosen, $same);
        $this->links->link($this->requestBy($this->admin), $this->admin, $chosen, $other);
        $this->assertSame([DocumentLink::UNKNOWN, DocumentLink::UNKNOWN], [$this->linkOf($chosen, $same)->counterparty_check, $this->linkOf($chosen, $other)->counterparty_check], 'The invoice gives no counterparty of its own.');
        $this->assertArrayNotHasKey('counterparty_source', $this->checksSeenFrom($chosen, $same));

        $this->links->chooseCounterparties($this->requestBy($this->admin), $this->admin, $chosen, [$alfa]);
        $this->assertSame(DocumentLink::SAME, $this->linkOf($chosen, $same)->counterparty_check, 'unknown → same with the chosen counterparty.');
        $this->assertSame(DocumentLink::DIFFERENT, $this->linkOf($chosen, $other)->counterparty_check);
        $this->assertSame(['counterparty' => DocumentLink::DIFFERENT, 'currency' => DocumentLink::UNKNOWN,
            'identifiers' => ['document' => [['kind' => 'company', 'value' => '41862739'], ['kind' => 'vat', 'value' => 'GB318407265']], 'other' => [['kind' => 'vat', 'value' => 'GB294173658']]],
            'counterparty_source' => DocumentCounterparty::MANUAL], $this->checksSeenFrom($chosen, $other), 'Seen from the document with the manual choice: the identifiers of the chosen counterparty.');
        $this->assertSame(DocumentCounterparty::MANUAL, $this->checksSeenFrom($chosen, $same)['counterparty_source']);
        $this->assertArrayNotHasKey('counterparty_source', $this->checksSeenFrom($other, $chosen), 'The other document compares its own identifiers.');
        $this->assertSame([], $this->links->counterparty($chosen), 'The counterparty by the document stays its own.');

        app(AppSettings::class)->set(Request::create('/'), null, AppSettings::OUR_COMPANY, [['ico' => '87654321', 'dic' => null], ['ico' => '41862739', 'dic' => null]]);
        $this->links->recomputeChecks();
        $link = $this->linkOf($chosen, $other);
        $this->assertSame(DocumentLink::DIFFERENT, $link->counterparty_check, 'The VAT number of the chosen counterparty still compares.');
        $this->assertStringNotContainsString('41862739', (string) json_encode($link->counterparty_compared), 'An identifier of Naše firma never gets into the comparison.');
        $this->assertSame([['kind' => 'vat', 'value' => 'GB318407265']], $this->checksSeenFrom($chosen, $other)['identifiers']['document'] ?? null);
        $this->assertSame(DocumentLink::UNKNOWN, $this->linkOf($chosen, $same)->counterparty_check, 'The company identifier of the chosen counterparty is ours now.');

        $this->ours();
        $this->links->recomputeChecks();
        $this->assertSame(DocumentLink::SAME, $this->linkOf($chosen, $same)->counterparty_check);
        $this->links->restoreCounterparties($this->requestBy($this->admin), $chosen);
        $this->assertSame([DocumentLink::UNKNOWN, DocumentLink::UNKNOWN], [$this->linkOf($chosen, $same)->counterparty_check, $this->linkOf($chosen, $other)->counterparty_check], 'Back after restoring the automatic counterparties.');
        $this->assertArrayNotHasKey('counterparty_source', $this->checksSeenFrom($chosen, $same));
    }

    public function test_adding_and_removing_an_identifier_rechecks_the_documents_with_manual_rows_and_resynchronizes_the_automatic_ones(): void
    {
        $plain = DocumentType::factory()->create(['name' => 'Dodací list', 'counterparties' => false]);
        $this->configureLinking($plain);
        $supplier = $this->withText("Dodavatel: Alfa s.r.o., IČO: 41862739\n");
        $chosen = $this->withText("Faktura bez dodavatele\n");
        $delivery = $this->withText("Delivery note\nVAT No: GB318407265\n", $plain);
        $this->links->refreshMany();
        $alfa = Counterparty::query()->findOrFail((int) $this->holder('company 41862739'));
        $this->links->chooseCounterparties($this->requestBy($this->admin), $this->admin, $chosen, [$alfa->id]);
        $this->links->link($this->requestBy($this->admin), $this->admin, $chosen, $delivery);
        $this->assertSame(DocumentLink::UNKNOWN, $this->linkOf($chosen, $delivery)->counterparty_check, 'An IČO and a GB VAT number never compare.');
        $this->assertSame([], $this->rowsOf($delivery), 'Its type has no switch: its identifiers take part through Propojení only.');

        $this->assertSame(['queued' => false], $this->links->addCounterpartyIdentifier($this->requestBy($this->admin), $this->admin, $alfa, 'vat', 'GB318407265'));
        $this->assertSame(DocumentLink::SAME, $this->linkOf($chosen, $delivery)->counterparty_check, 'The document with the manual choice is checked again at once.');

        $joining = $this->withText("Invoice\nVAT No: GB318407265\n");
        $this->links->refresh($joining);
        $this->assertSame([$alfa->id => DocumentCounterparty::AUTO], $this->rowsOf($joining), 'The identifier a person added finds its documents.');

        $vat = (int) CounterpartyIdentifier::query()->where('counterparty_id', $alfa->id)->where('kind', 'vat')->value('id');
        $this->assertSame(['queued' => false], $this->links->removeCounterpartyIdentifier($this->requestBy($this->admin), $this->admin, $alfa, $vat));
        $this->assertSame(DocumentLink::UNKNOWN, $this->linkOf($chosen, $delivery)->counterparty_check);
        $own = (int) $this->holder('vat GB318407265');
        $this->assertNotSame($alfa->id, $own);
        $this->assertSame([$own => DocumentCounterparty::AUTO], $this->rowsOf($joining), 'The number removed gets a counterparty of its own at once.');
        $this->assertSame([$alfa->id => DocumentCounterparty::AUTO], $this->rowsOf($supplier));
        $this->assertSame(['counterparty.identifier_added', 'counterparty.identifier_removed'], AuditEvent::query()->where('event', 'like', 'counterparty.identifier%')->orderBy('id')->pluck('event')->all());
    }

    public function test_a_merge_rechecks_the_links_of_the_documents_with_manual_rows_of_the_target_at_once(): void
    {
        $order = $this->partyType('Objednávka');
        $supplier = $this->withText("Dodavatel: Alfa s.r.o., IČO: 41862739\n");
        $chosen = $this->withText("Faktura bez dodavatele\n");
        $cited = $this->withText("Dodavatel: Alfa Praha s.r.o., IČO: 52714069\n", $order);
        $this->links->refreshMany();
        $target = Counterparty::query()->findOrFail((int) $this->holder('company 41862739'));
        $source = Counterparty::query()->findOrFail((int) $this->holder('company 52714069'));
        $this->links->chooseCounterparties($this->requestBy($this->admin), $this->admin, $chosen, [$target->id]);
        $this->links->link($this->requestBy($this->admin), $this->admin, $chosen, $cited);
        $this->assertSame(DocumentLink::DIFFERENT, $this->linkOf($chosen, $cited)->counterparty_check, 'The chosen counterparty and the cited document give two firms.');

        $this->assertSame(['queued' => false], $this->links->mergeCounterparties($this->requestBy($this->admin), $this->admin, $source, $target));
        $this->assertSame(DocumentLink::SAME, $this->linkOf($chosen, $cited)->counterparty_check, 'The document with a manual row of the target compares the identifiers of the source at once.');
        $this->assertNull($this->linkOf($chosen, $cited)->counterparty_compared);
        $this->assertSame(DocumentCounterparty::MANUAL, $this->checksSeenFrom($chosen, $cited)['counterparty_source'] ?? null);
        $this->assertSame([$target->id => DocumentCounterparty::MANUAL], $this->rowsOf($chosen));
        $this->assertSame([$target->id => DocumentCounterparty::AUTO], $this->rowsOf($cited));
        $this->assertSame([$target->id => DocumentCounterparty::AUTO], $this->rowsOf($supplier));
    }

    public function test_a_counterparty_with_a_remembered_name_stays_when_the_recomputation_or_the_switch_takes_its_last_document(): void
    {
        $order = $this->partyType('Objednávka');
        $named = $this->withText("Dodavatel: IČO 41862739\n");
        $unnamed = $this->withText("Dodavatel: IČO 59318274\n");
        $namedOrder = $this->withText("Dodavatel: IČO 63195728\n", $order);
        $unnamedOrder = $this->withText("Dodavatel: IČO 47290615\n", $order);
        $this->links->refreshMany();
        $javor = (int) $this->holder('company 41862739');
        $dub = (int) $this->holder('company 63195728');
        $javorName = $this->links->createName($this->requestBy($this->admin), $this->admin, 'Truhlářství Javor', '41862739', null);
        $dubName = $this->links->createName($this->requestBy($this->admin), $this->admin, 'Pila Dub', '63195728', null);
        $this->assertNotNull($javorName);
        $this->assertNotNull($dubName);
        $this->assertSame([$javor, $dub], [RememberedName::query()->findOrFail($javorName->id)->counterparty_id, RememberedName::query()->findOrFail($dubName->id)->counterparty_id]);
        $this->assertNotNull($this->holder('company 59318274'));
        $this->assertNotNull($this->holder('company 47290615'));

        $this->replaceTexts([$named->id, $unnamed->id], "Dodavatel neuveden\n");
        $this->links->refreshMany(documentIds: [$named->id, $unnamed->id]);
        $this->assertSame([], $this->rowsOf($named));
        $this->assertSame([], $this->rowsOf($unnamed));
        $this->assertNotNull(Counterparty::query()->find($javor), 'Its remembered name keeps the counterparty without documents.');
        $this->assertNull($this->holder('company 59318274'), 'Without a remembered name the orphan goes.');
        $this->assertSame($javor, RememberedName::query()->findOrFail($javorName->id)->counterparty_id);

        $before = $this->links->participatingTypes();
        $order->forceFill(['counterparties' => false])->save();
        $this->assertSame(['queued' => false], $this->links->forgetRefreshed($order->id, $before, true));
        $this->assertSame([], $this->rowsOf($namedOrder));
        $this->assertSame([], $this->rowsOf($unnamedOrder));
        $this->assertNotNull(Counterparty::query()->find($dub), 'Switched off, the type takes the last row; the remembered name keeps the counterparty.');
        $this->assertNull($this->holder('company 47290615'), 'Without a remembered name the orphan goes with the switch.');
        $this->assertSame($dub, RememberedName::query()->findOrFail($dubName->id)->counterparty_id);
        $this->assertSame(['company 41862739'], $this->identifiersOf($javor));
        $this->assertSame(['company 63195728'], $this->identifiersOf($dub));
    }

    public function test_a_refusal_of_the_service_leaves_nothing_behind(): void
    {
        $document = $this->withText("IČO: 41862739\n");
        $this->links->refresh($document);
        $alfa = Counterparty::query()->findOrFail((int) $this->holder('company 41862739'));
        $writes = $this->writesOf(function () use ($alfa) {
            try {
                $this->links->addCounterpartyIdentifier($this->requestBy($this->admin), $this->admin, $alfa, 'company', '87654321');
                $this->fail('An identifier of Naše firma is refused.');
            } catch (CounterpartyException $e) {
                $this->assertSame('ours', $e->errorCode);
            }
        });
        $this->assertSame([], $writes);
    }

    public function test_more_than_five_hundred_documents_go_to_the_queue_once_per_counterparty_and_the_job_rechecks_them(): void
    {
        $plain = DocumentType::factory()->create(['name' => 'Dodací list', 'counterparties' => false]);
        $this->configureLinking($plain);
        $supplier = $this->withText("Dodavatel: Alfa s.r.o., IČO: 41862739\n");
        $chosen = $this->withText("Faktura bez dodavatele\n");
        $delivery = $this->withText("VAT No: GB318407265\n", $plain);
        $this->links->refreshMany();
        $alfa = Counterparty::query()->findOrFail((int) $this->holder('company 41862739'));
        $this->links->chooseCounterparties($this->requestBy($this->admin), $this->admin, $chosen, [$alfa->id]);
        $this->links->link($this->requestBy($this->admin), $this->admin, $chosen, $delivery);
        $this->rowsFor($this->manyDocuments($this->invoice, DocumentLinks::AT_ONCE), $alfa->id, DocumentCounterparty::MANUAL);
        $this->assertCount(DocumentLinks::AT_ONCE + 1, $this->counterparties()->documentsOf($alfa->id, DocumentCounterparty::MANUAL));

        $queue = Queue::fake();
        $this->assertSame(['queued' => true], $this->links->addCounterpartyIdentifier($this->requestBy($this->admin), $this->admin, $alfa, 'vat', 'GB318407265'));
        $this->assertSame(['queued' => true], $this->links->addCounterpartyIdentifier($this->requestBy($this->admin), $this->admin, $alfa, 'vat', 'CZ41862739'));
        $jobs = $queue->pushed(SyncCounterpartyDocuments::class);
        $this->assertCount(1, $jobs, 'Unique per counterparty until it starts.');
        $job = $jobs->first();
        $this->assertInstanceOf(SyncCounterpartyDocuments::class, $job);
        $this->assertSame([SyncCounterpartyDocuments::COUNTERPARTY, $alfa->id, 'counterparty:'.$alfa->id], [$job->scope, $job->id, $job->uniqueId()]);
        $this->assertSame(DocumentLink::UNKNOWN, $this->linkOf($chosen, $delivery)->counterparty_check, 'Not checked before the queue runs.');
        $this->assertSame(2, AuditEvent::query()->where('event', 'counterparty.identifier_added')->count(), 'The identifiers themselves are added at once.');

        $job->handle($this->links);
        $this->assertSame(DocumentLink::SAME, $this->linkOf($chosen, $delivery)->counterparty_check, 'The job checks every document of the counterparty.');
        $this->assertSame([$alfa->id => DocumentCounterparty::AUTO], $this->rowsOf($supplier));
    }

    public function test_switching_a_type_with_more_than_five_hundred_documents_goes_to_the_queue_once_per_type(): void
    {
        $documents = $this->manyDocuments($this->invoice, DocumentLinks::AT_ONCE + 1);
        $alfa = $this->counterpartyOn(Document::query()->findOrFail($documents[0]), 'company 41862739');
        $this->rowsFor(array_slice($documents, 1), $alfa, DocumentCounterparty::AUTO);
        $this->assertCount(DocumentLinks::AT_ONCE + 1, $this->counterparties()->documentsOf($alfa));

        $queue = Queue::fake();
        $before = $this->links->participatingTypes();
        $this->invoice->forceFill(['counterparties' => false])->save();
        $this->assertSame(['queued' => true], $this->links->forgetRefreshed($this->invoice->id, $before, true));
        $before = $this->links->participatingTypes();
        $this->invoice->forceFill(['counterparties' => true])->save();
        $this->assertSame(['queued' => true], $this->links->forgetRefreshed($this->invoice->id, $before, false));
        $before = $this->links->participatingTypes();
        $this->invoice->forceFill(['counterparties' => false])->save();
        $this->assertSame(['queued' => true], $this->links->forgetRefreshed($this->invoice->id, $before, true));
        $jobs = $queue->pushed(SyncCounterpartyDocuments::class);
        $this->assertCount(1, $jobs, 'Unique per type until it starts.');
        $job = $jobs->first();
        $this->assertInstanceOf(SyncCounterpartyDocuments::class, $job);
        $this->assertSame('type:'.$this->invoice->id, $job->uniqueId());
        $this->assertCount(DocumentLinks::AT_ONCE + 1, $this->documentsOf($alfa), 'Nothing is removed before the queue runs.');

        $job->handle($this->links);
        $this->assertSame(0, DocumentCounterparty::query()->count(), 'The job follows the switch as it is when it runs: off.');
        $this->assertNull(Counterparty::query()->find($alfa), 'The orphan goes with the rows.');
    }

    public function test_switching_off_a_type_that_takes_part_through_the_switch_alone_checks_its_links_once_and_not_before_the_queue(): void
    {
        $order = $this->partyType('Objednávka');
        $chosen = $this->withText("Faktura bez dodavatele\n");
        $cited = $this->withText("IČO: 41862739\n", $order);
        $this->links->refreshMany();
        $this->links->link($this->requestBy($this->admin), $this->admin, $chosen, $cited);
        $this->links->chooseCounterparties($this->requestBy($this->admin), $this->admin, $chosen, [(int) $this->holder('company 41862739')]);
        $this->assertSame(DocumentLink::SAME, $this->linkOf($chosen, $cited)->counterparty_check);
        $result = [];
        $switch = function (bool $on) use (&$result) {
            $before = $this->links->participatingTypes();
            $this->invoice->forceFill(['counterparties' => $on])->save();
            $result = $this->links->forgetRefreshed($this->invoice->id, $before, ! $on);
        };

        $this->assertSame(1, $this->linkChecks(fn () => $switch(false)), 'At most AT_ONCE documents: the checks of their links run once, not again after their identifiers went.');
        $this->assertSame(['queued' => false], $result);
        $this->assertNotContains($this->invoice->id, $this->links->participatingTypes());
        $this->assertSame(DocumentLink::UNKNOWN, $this->linkOf($chosen, $cited)->counterparty_check);
        $this->assertSame(1, $this->linkChecks(fn () => $switch(true)));
        $this->assertSame(DocumentLink::SAME, $this->linkOf($chosen, $cited)->counterparty_check);

        $this->manyDocuments($this->invoice, DocumentLinks::AT_ONCE);
        $queue = Queue::fake();
        $this->assertSame(0, $this->linkChecks(fn () => $switch(false)), 'More than AT_ONCE documents: no check of their links before the queue runs.');
        $this->assertSame(['queued' => true], $result);
        $this->assertSame(0, DB::table('document_identifiers')->whereIn('document_id', DB::table('documents')->select('id')->where('document_type_id', $this->invoice->id))->count(), 'No longer taking part: its identifiers go at once (milestone 19).');
        $this->assertSame(DocumentLink::SAME, $this->linkOf($chosen, $cited)->counterparty_check, 'Not checked before the queue runs.');
        $jobs = $queue->pushed(SyncCounterpartyDocuments::class);
        $this->assertCount(1, $jobs);
        $job = $jobs->first();
        $this->assertInstanceOf(SyncCounterpartyDocuments::class, $job);
        $this->assertSame(1, $this->linkChecks(fn () => $job->handle($this->links)));
        $this->assertSame(DocumentLink::UNKNOWN, $this->linkOf($chosen, $cited)->counterparty_check, 'The job checks the links of the documents of the type.');
    }

    public function test_a_queued_resynchronization_of_a_counterparty_merged_before_it_runs_goes_through_the_target(): void
    {
        $documents = $this->manyDocuments($this->invoice, DocumentLinks::AT_ONCE + 1);
        $alfa = Counterparty::query()->findOrFail($this->counterpartyOn(Document::query()->findOrFail($documents[0]), 'company 41862739'));
        $this->rowsFor(array_slice($documents, 1), $alfa->id, DocumentCounterparty::AUTO);
        $this->storedIdentifier($documents, 'company', '41862739');
        $this->assertSame(['queued' => false], $this->links->addCounterpartyIdentifier($this->requestBy($this->admin), $this->admin, $alfa, 'vat', 'GB318407265'));
        $british = $this->withText("Invoice\nVAT No: GB318407265\n");
        $beta = $this->withText("Dodavatel: Beta s.r.o., IČO: 52714069\n");
        $this->links->refresh($british);
        $this->links->refresh($beta);
        $target = Counterparty::query()->findOrFail((int) $this->holder('company 52714069'));
        $this->assertSame([$alfa->id => DocumentCounterparty::AUTO], $this->rowsOf($british));
        $this->assertCount(DocumentLinks::AT_ONCE + 2, $this->documentsOf($alfa->id));

        $queue = Queue::fake();
        $company = (int) CounterpartyIdentifier::query()->where('counterparty_id', $alfa->id)->where('kind', 'company')->value('id');
        $this->assertSame(['queued' => true], $this->links->removeCounterpartyIdentifier($this->requestBy($this->admin), $this->admin, $alfa, $company));
        $this->assertSame(['queued' => false], $this->links->mergeCounterparties($this->requestBy($this->admin), $this->admin, $alfa, $target));
        $this->assertSame($target->id, Counterparty::query()->findOrFail($alfa->id)->merged_into_id);
        $this->assertNull($this->holder('company 41862739'), 'The number is removed at once.');
        $jobs = $queue->pushed(SyncCounterpartyDocuments::class);
        $this->assertCount(1, $jobs);
        $job = $jobs->first();
        $this->assertInstanceOf(SyncCounterpartyDocuments::class, $job);
        $this->assertSame('counterparty:'.$alfa->id, $job->uniqueId());

        $job->handle($this->links);
        $own = $this->holder('company 41862739');
        $this->assertNotNull($own, 'The number removed gets a counterparty of its own, though its counterparty was merged before the queue ran.');
        $this->assertNotSame($target->id, $own);
        $this->assertSame($documents, $this->documentsOf($own));
        $this->assertSame([$target->id => DocumentCounterparty::AUTO], $this->rowsOf($british));
        $this->assertSame([$british->id, $beta->id], $this->documentsOf($target->id));
        $this->assertSame(['company 52714069', 'vat GB318407265'], $this->identifiersOf($target->id));
    }
}
