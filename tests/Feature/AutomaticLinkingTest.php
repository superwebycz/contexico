<?php

namespace Tests\Feature;

use App\Documents\DocumentLinks;
use App\Documents\LinkingSettings;
use App\Documents\ModuleReferences;
use App\Documents\ReferenceNumbers;
use App\Enums\ExtractionStatus;
use App\Enums\ModuleStatus;
use App\Jobs\RecomputeLinkChecks;
use App\Jobs\RefreshDocumentLinks;
use App\Models\ApiClient;
use App\Models\AuditEvent;
use App\Models\Document;
use App\Models\DocumentFileText;
use App\Models\DocumentIdentifier;
use App\Models\DocumentLink;
use App\Models\DocumentReference;
use App\Models\DocumentType;
use App\Models\Module;
use App\Models\User;
use App\Settings\AppSettings;
use Illuminate\Bus\UniqueLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsFileTexts;
use Tests\Concerns\BuildsLinks;
use Tests\TestCase;

/**
 * Milestone 18, part D: automatic linking without AI — the numbers from fields, attachment texts and names, the
 * deterministic match (one = a link, none = unresolved, several = ambiguous), both directions in time, the triggers
 * and contexico:link-documents; measured on the set in tests/Fixtures/linking with the recommended settings.
 */
class AutomaticLinkingTest extends TestCase
{
    use BuildsFileTexts, BuildsLinks, RefreshDatabase;

    private User $admin;

    private DocumentLinks $links;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        $this->links = $this->app->make(DocumentLinks::class);
    }

    /**
     * @return array{types: array<string, DocumentType>, documents: array<string, Document>, expected: array<string, mixed>}
     */
    private function measurementSet(string $mode = 'bulk'): array
    {
        return $this->loadMeasurementSet($this->admin, $mode);
    }

    /**
     * @param  array<string, Document>  $documents
     * @return list<string>
     */
    private static function linkedPairs(array $documents): array
    {
        $keys = array_flip(array_map(fn (Document $document) => $document->id, $documents));
        $pairs = [];
        foreach (DocumentLink::query()->whereNull('removed_at')->get() as $link) {
            $from = $link->cites($link->document_a_id) ? $link->document_a_id : $link->document_b_id;
            $pairs[] = $keys[$from].' → '.$keys[$link->other($from)];
        }
        sort($pairs);

        return $pairs;
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function modes(): array
    {
        return ['recomputed together (contexico:link-documents)' => ['bulk'], 'filed one by one, targets first' => ['sequential']];
    }

    #[DataProvider('modes')]
    public function test_the_measurement_set_links_exactly_the_expected_pairs_with_the_recommended_settings(string $mode): void
    {
        ['documents' => $documents, 'expected' => $expected] = $this->measurementSet($mode);
        $wanted = array_map(fn (array $link) => $link['from'].' → '.$link['to'], $expected['links']);
        sort($wanted);
        $found = self::linkedPairs($documents);

        $this->assertSame([], array_values(array_diff($found, $wanted)), 'No wrong automatic link (acceptance: 0).');
        $this->assertSame($wanted, $found, 'Every expected link.');
        $this->assertSame(0, DocumentLink::query()->whereNotNull('needs_review_at')->count());
    }

    /**
     * Part G: the references of the AI module go through the same matching. Without a generative model on the machine
     * the module's output is simulated from its evaluation cases (what the text cites) plus invented numbers, numbers
     * of another type and the document's own number; LINKING_AI_REFERENCES = the file of `bin/ai-suggest eval
     * --references FILE` measures a real model instead (its references go through the core check first, as at
     * PUT). The rules stay as they are (without their labels an amendment
     * would read the number of its framework contract as its own); the links are recomputed with both. A document whose
     * own number only its name gives gets no "own number" from the simulated module: a number a module cites is never
     * an own number from the name (as for the rules), so such a mistake of a model would cost that link (CP-80).
     */
    public function test_references_of_the_ai_module_through_the_same_matching_give_no_wrong_link(): void
    {
        ['types' => $types, 'documents' => $documents, 'expected' => $expected] = $this->measurementSet();
        DocumentLink::query()->delete();
        $module = (new Module)->forceFill(['slug' => 'ai-mereni', 'name' => 'AI měření', 'status' => ModuleStatus::Active, 'manifest' => [], 'granted_scopes' => [], 'granted_events' => []]);
        $module->save();
        $client = (new ApiClient)->forceFill(['module_id' => $module->id, 'name' => 'ai-mereni', 'token_prefix' => 'ctx_ai-merei', 'token_hash' => hash('sha256', 'ctx_ai-mereni-token'), 'scopes' => ['inbox:suggest']]);
        $client->save();
        $kinds = ['faktura' => 'invoice', 'objednavka' => 'order', 'smlouva' => 'contract'];

        $given = [];
        $real = getenv('LINKING_AI_REFERENCES');
        $fromNameOnly = DocumentReference::query()->where('kind', DocumentReference::OWN)->get(['document_id', 'source'])->groupBy('document_id')
            ->filter(fn ($rows) => $rows->every(fn (DocumentReference $row) => $row->source === DocumentReference::FROM_NAME))->keys()->all();
        foreach (glob(base_path('modules/ai-suggest/eval/fixtures/*-link-*/expected.json')) ?: [] as $file) {
            $key = (string) preg_replace('/^\d+-link-/', '', basename(dirname($file)));
            $case = json_decode((string) file_get_contents($file), true);
            $given[$key] = $case['references'];
            $given[$key][] = ['type_code' => 'objednavka', 'number' => 'OBJ-2026-9'.count($given)];
            if (! in_array($documents[$key]->id, $fromNameOnly, true)) {
                $given[$key][] = ['type_code' => 'smlouva', 'number' => $expected['own_numbers'][$key][0] ?? 'SML-2026-9999'];
                $given[$key][] = ['type_code' => $case['document_type_code'], 'number' => $expected['own_numbers'][$key][0] ?? 'FV-2026-9999'];
            }
        }
        if (is_string($real) && $real !== '') {
            $given = [];
            $check = $this->app->make(ModuleReferences::class);
            $evalCode = [];
            foreach ($kinds as $code => $kind) {
                $evalCode[$types[$kind]->id] = $code;
            }
            foreach ((array) json_decode((string) file_get_contents($real), true) as $name => $references) {
                $key = (string) preg_replace('/^\d+-link-/', '', (string) $name);
                $text = (string) file_get_contents(base_path('tests/Fixtures/linking/'.$expected['documents'][$key]['file']));
                $asCore = array_values(array_map(fn (array $reference) => [...$reference, 'type_code' => $kinds[$reference['type_code']] ?? ''], (array) $references));
                $given[$key] = array_map(fn (array $kept) => ['type_code' => $evalCode[$kept['type_id']], 'number' => $kept['number']], $check->check($documents[$key]->document_type_id, $text, $asCore)['kept']);
            }
        }
        $this->assertCount(count($documents), $given, 'Every document of the set is an evaluation case of the module.');
        foreach ($given as $key => $references) {
            foreach ($references as $reference) {
                DocumentReference::query()->create(['document_id' => $documents[$key]->id, 'kind' => DocumentReference::REFERENCE, 'type_id' => $types[$kinds[$reference['type_code']]]->id,
                    'number' => $reference['number'], 'canonical' => ReferenceNumbers::canonical($reference['number']), 'source' => DocumentReference::FROM_MODULE, 'client_id' => $client->id]);
            }
        }
        $this->links->forgetSettings();
        $this->links->refreshMany();
        $wanted = array_map(fn (array $link) => $link['from'].' → '.$link['to'], $expected['links']);
        $found = self::linkedPairs($documents);
        $this->assertSame([], array_values(array_diff($found, $wanted)), 'No wrong automatic link with the module (acceptance: 0).');
        sort($wanted);
        $this->assertSame($wanted, $found, 'Every expected link; invented numbers, numbers of another type and the own number add nothing.');
        $this->assertSame(0, DocumentLink::query()->whereNotNull('needs_review_at')->count());
    }

    public function test_filed_one_by_one_with_the_invoices_first_a_link_to_the_first_of_two_equal_orders_waits_for_review(): void
    {
        ['documents' => $documents, 'expected' => $expected] = $this->measurementSet('reversed');
        $wanted = array_map(fn (array $link) => $link['from'].' → '.$link['to'], $expected['links']);
        sort($wanted);
        $found = self::linkedPairs($documents);

        $this->assertSame(['fv-nejednoznacna → obj-dup-gama'], array_values(array_diff($found, $wanted)), 'When it was filed, the first order was the only candidate…');
        $this->assertSame([], array_values(array_diff($wanted, $found)));
        $flagged = DocumentLink::query()->whereNotNull('needs_review_at')->sole();
        $this->assertSame(DocumentLink::pair($documents['fv-nejednoznacna']->id, $documents['obj-dup-gama']->id), [$flagged->document_a_id, $flagged->document_b_id]);
        $this->assertTrue(collect($this->links->relatedFor($this->admin, $documents['fv-nejednoznacna'])['links'])->sole()['needs_review'], '…the second one marks the link for review instead of a silent guess.');
    }

    public function test_the_measurement_set_reports_unresolved_ambiguous_and_dropped_numbers_as_expected(): void
    {
        ['documents' => $documents, 'expected' => $expected] = $this->measurementSet();
        $byKey = fn (string $key) => $this->links->relatedFor($this->admin, $documents[$key]);

        foreach ($expected['unresolved'] as $unresolved) {
            $states = array_column($byKey($unresolved['document'])['references'], 'state', 'number');
            $this->assertSame('not_found', $states[$unresolved['number']] ?? null, $unresolved['document'].': '.$unresolved['number']);
        }
        foreach ($expected['ambiguous'] as $ambiguous) {
            $reference = collect($byKey($ambiguous['document'])['references'])->firstWhere('number', $ambiguous['number']);
            $this->assertSame('ambiguous', $reference['state'] ?? null);
            $this->assertEqualsCanonicalizing(array_map(fn (string $key) => $documents[$key]->id, $ambiguous['candidates']), array_column($reference['candidates'] ?? [], 'id'));
        }
        foreach ($expected['dropped'] as $dropped) {
            $this->assertNotContains($dropped['number'], DocumentReference::query()->where('document_id', $documents[$dropped['document']]->id)->where('kind', DocumentReference::REFERENCE)->pluck('number')->all(), $dropped['why']);
        }
        foreach ($expected['own_numbers'] as $key => $numbers) {
            foreach ($numbers as $number) {
                $this->assertContains(ReferenceNumbers::canonical($number), DocumentReference::query()->where('document_id', $documents[$key]->id)->where('kind', DocumentReference::OWN)->pluck('canonical')->all(), "$key own number");
            }
        }
        $this->assertSame([], DocumentReference::query()->whereIn('number', $expected['noise'])->pluck('number')->all(), 'IČO, DIČ, IBAN, variable symbols and dates never enter the register.');
    }

    /**
     * Milestone 19, part A3: the identifiers of every document of the set as expected.json declares them by hand (the
     * fields, then the attachment text in its order), from the same recomputation as the links; running it again
     * changes no row and never the metadata.
     */
    #[DataProvider('modes')]
    public function test_the_reader_reproduces_the_identifiers_of_every_document_of_the_measurement_set(string $mode): void
    {
        ['documents' => $documents, 'expected' => $expected] = $this->measurementSet($mode);
        $stored = fn () => DocumentIdentifier::query()->orderBy('id')->get()->groupBy('document_id')
            ->map(fn ($rows) => $rows->map(fn (DocumentIdentifier $row) => ['kind' => $row->kind, 'value' => $row->value, 'source' => $row->source])->all())->all();

        $found = $stored();
        foreach ($expected['identifiers'] as $key => $identifiers) {
            $this->assertSame($identifiers, $found[$documents[$key]->id] ?? [], "$key identifiers");
        }
        $rows = DocumentIdentifier::query()->orderBy('id')->get()->toArray();
        $metadata = DB::table('documents')->orderBy('id')->pluck('metadata', 'id')->all();
        $this->links->refreshMany();
        Artisan::call('contexico:link-documents', ['--all' => true]);
        $this->assertSame($rows, DocumentIdentifier::query()->orderBy('id')->get()->toArray(), 'A recomputation changes no row.');
        $this->assertSame($metadata, DB::table('documents')->orderBy('id')->pluck('metadata', 'id')->all(), 'Never the metadata (P-20).');
    }

    /**
     * Milestone 19, part A4: with Naše firma of the set (Měřicí odběratel a.s.) every link has the counterparty and
     * currency check expected.json declares — every deliberate conflict found, no false "different", only those
     * automatic links marked k ověření (jiná protistrana) — whether the checks come with the recomputation or from the
     * queued run after Naše firma was filled in (no text read then).
     */
    #[DataProvider('modes')]
    public function test_the_checks_of_every_link_of_the_measurement_set_are_as_expected(string $mode): void
    {
        $expectedSet = json_decode((string) file_get_contents(base_path('tests/Fixtures/linking/expected.json')), true);
        $ours = array_map(fn (array $row) => ['ico' => $row['ico'], 'dic' => $row['dic']], $expectedSet['our_company']);
        $settings = $this->app->make(AppSettings::class);
        if ($mode === 'sequential') {
            $settings->set(Request::create('/'), $this->admin, AppSettings::OUR_COMPANY, $ours);
        }
        ['documents' => $documents, 'expected' => $expected] = $this->measurementSet($mode);
        if ($mode === 'bulk') {
            $this->assertSame([], DocumentLink::query()->whereNotNull('counterparty_check')->pluck('id')->all(), 'Without Naše firma no counterparty is checked.');
            DocumentFileText::query()->update(['content' => null]);
            $settings->set(Request::create('/'), $this->admin, AppSettings::OUR_COMPANY, $ours);
            (new RecomputeLinkChecks)->handle($this->links);
        }

        $found = [];
        $wanted = [];
        foreach ($expected['links'] as $link) {
            $row = DocumentLink::query()->where('document_a_id', min($documents[$link['from']]->id, $documents[$link['to']]->id))->where('document_b_id', max($documents[$link['from']]->id, $documents[$link['to']]->id))->sole();
            $found[$link['from'].' → '.$link['to']] = [$row->counterparty_check, $row->currency_check, $row->counterparty_review_at !== null];
            $wanted[$link['from'].' → '.$link['to']] = [$link['counterparty'], $link['currency'], $link['counterparty'] === DocumentLink::DIFFERENT];
        }
        $this->assertSame($wanted, $found);
        $this->assertSame(['fv-objednavka-smlouva → sod-delta', 'fv-rozpor → obj-zeta-okna', 'fv-dic-jina-firma → obj-eta'], array_keys(array_filter($found, fn (array $checks) => $checks[0] === DocumentLink::DIFFERENT)), 'All deliberate conflicts, nothing else.');
        $this->assertSame(3, DocumentLink::query()->whereNotNull('counterparty_review_at')->count());
        if ($mode === 'bulk') {
            $withCounterparty = DB::table('document_counterparties')->distinct()->count('document_id');
            $this->assertGreaterThan(0, $withCounterparty, 'Milestone 22, part A4: the first Propojení switched Protistrany on, so the change of our company synchronized the documents.');
            $this->assertSame(['key' => AppSettings::OUR_COMPANY, 'count' => count($expected['links']), 'changed' => count($expected['links']), 'review' => 3, 'counterparties' => $withCounterparty], AuditEvent::query()->where('event', 'settings.link_checks_recomputed')->sole()->context);
        }
    }

    /**
     * Part A4 on the ambiguous number of the set: filed with the invoices first, the link to the first of two equal
     * orders is both ambiguous and in conflict (another supplier); the order of the right supplier has the same
     * counterparty when a person links it.
     */
    public function test_the_ambiguous_number_of_the_measurement_set_has_the_expected_checks_for_both_candidates(): void
    {
        $expectedSet = json_decode((string) file_get_contents(base_path('tests/Fixtures/linking/expected.json')), true);
        $this->app->make(AppSettings::class)->set(Request::create('/'), $this->admin, AppSettings::OUR_COMPANY, array_map(fn (array $row) => ['ico' => $row['ico'], 'dic' => $row['dic']], $expectedSet['our_company']));
        ['documents' => $documents, 'expected' => $expected] = $this->measurementSet('reversed');
        $ambiguous = $expected['ambiguous'][0];
        $citing = $documents[$ambiguous['document']];

        $flagged = DocumentLink::query()->whereNotNull('needs_review_at')->sole();
        $this->assertSame(DocumentLink::pair($citing->id, $documents['obj-dup-gama']->id), [$flagged->document_a_id, $flagged->document_b_id]);
        $this->assertSame([$ambiguous['counterparty']['obj-dup-gama'], true], [$flagged->counterparty_check, $flagged->counterparty_review_at !== null]);
        $row = collect($this->links->relatedFor($this->admin, $citing)['links'])->sole();
        $this->assertSame([true, true], [$row['needs_review'], $row['counterparty_review']], 'Both marks, each with its own Ponechat.');

        $this->links->link(Request::create('/'), $this->admin, $citing, $documents['obj-dup-beta']);
        $this->assertSame($ambiguous['counterparty']['obj-dup-beta'], $this->links->activeLink($citing, $documents['obj-dup-beta'])?->counterparty_check);
    }

    public function test_an_order_filed_after_its_invoice_links_and_a_new_duplicate_marks_the_link_without_removing_it(): void
    {
        $invoice = $this->linkType('Faktura', 'fa');
        $order = $this->linkType('Objednávka', 'obj');
        $this->configureLinking($invoice, [$order->id => ['fields' => ['order_number']]]);
        $this->configureLinking($order);

        $citing = $this->linkDocument($this->admin, $invoice, 'Faktura', ['order_number' => 'PO-7001']);
        $this->links->refresh($citing);
        $this->assertSame([], $this->activeLinks());

        $late = $this->linkDocument($this->admin, $order, 'Objednávka', ['number' => 'PO 7001']);
        $this->links->refresh($late);
        $this->assertSame([[$citing->id, $late->id]], $this->activeLinks(), 'The target arrived later; its own refresh links the invoice citing it.');
        $this->assertSame(DocumentLink::A_TO_B, DocumentLink::query()->sole()->direction);
        $this->assertSame(2, AuditEvent::query()->where('event', 'document.linked')->whereNull('actor_id')->count());

        $duplicate = $this->linkDocument($this->admin, $order, 'Druhá objednávka', ['number' => 'PO-7001']);
        $this->links->refresh($duplicate);
        $this->assertSame([[$citing->id, $late->id]], $this->activeLinks(), 'Ambiguous now: the link stays…');
        $this->assertNotNull(DocumentLink::query()->sole()->needs_review_at, '…marked for review.');

        $duplicate->forceFill(['metadata' => ['number' => 'PO-7002']])->save();
        $this->links->refresh($duplicate);
        $this->assertNull(DocumentLink::query()->sole()->needs_review_at, 'Unique again: the mark goes.');

        $late->forceFill(['metadata' => ['number' => 'PO-7999']])->save();
        $this->links->refresh($late);
        $this->assertSame([], $this->activeLinks(), 'The order lost the number: the automatic link goes.');
    }

    public function test_numbers_from_an_attachment_go_with_it_and_numbers_a_module_sent_survive_a_recomputation(): void
    {
        $invoice = $this->linkType('Faktura', 'fa');
        $order = $this->linkType('Objednávka', 'obj');
        $this->configureLinking($invoice, [$order->id => ['labels' => ['Číslo objednávky']]]);
        $this->configureLinking($order);
        $target = $this->linkDocument($this->admin, $order, 'Objednávka', ['number' => 'OBJ-8001']);
        $second = $this->linkDocument($this->admin, $order, 'Jiná objednávka', ['number' => 'OBJ-8002']);
        $this->links->refresh($target);
        $this->links->refresh($second);

        $citing = $this->linkDocument($this->admin, $invoice, 'Faktura');
        $file = $this->indexedFile($citing, "Faktura\nČíslo objednávky: OBJ-8001\n");
        $this->links->refresh($citing);
        $this->assertSame([[$target->id, $citing->id]], $this->activeLinks());
        $this->assertSame('text', DocumentReference::query()->where('document_id', $citing->id)->sole()->source);

        DocumentReference::query()->create(['document_id' => $citing->id, 'kind' => DocumentReference::REFERENCE, 'type_id' => $order->id, 'number' => 'OBJ-8002', 'canonical' => 'OBJ-8002', 'source' => DocumentReference::FROM_MODULE, 'document_file_id' => null]);
        $this->links->refresh($citing);
        $this->assertCount(2, $this->activeLinks(), 'The number the module sent stays through a recomputation and links too.');

        $file->forceFill(['removed_at' => now()])->save();
        $this->assertSame(['module'], DocumentReference::query()->where('document_id', $citing->id)->pluck('source')->all(), 'Numbers read from the removed attachment are gone in the same transaction.');
        $this->links->refresh($citing);
        $this->assertSame([[$second->id, $citing->id]], $this->activeLinks());
    }

    public function test_a_document_never_cites_itself_and_digits_alone_never_match_a_prefixed_number(): void
    {
        $invoice = $this->linkType('Faktura', 'fa');
        $order = $this->linkType('Objednávka', 'obj');
        $this->configureLinking($invoice, [$invoice->id => ['fields' => ['order_number']], $order->id => ['fields' => ['contract_number']]]);
        $this->configureLinking($order);
        $self = $this->linkDocument($this->admin, $invoice, 'Faktura', ['number' => 'FV-9001', 'order_number' => 'FV-9001']);
        $orderDocument = $this->linkDocument($this->admin, $order, 'Objednávka', ['number' => 'OBJ-2026-9001']);
        $digits = $this->linkDocument($this->admin, $invoice, 'Faktura s číslicemi', ['number' => 'FV-9002', 'contract_number' => '20269001']);
        foreach ([$self, $orderDocument, $digits] as $document) {
            $this->links->refresh($document);
        }

        $this->assertSame([], $this->activeLinks());
        $this->assertSame(0, DocumentReference::query()->where('document_id', $self->id)->where('kind', DocumentReference::REFERENCE)->count());
        $this->assertSame(['20269001'], DocumentReference::query()->where('document_id', $digits->id)->where('kind', DocumentReference::REFERENCE)->pluck('canonical')->all());
    }

    public function test_changes_queue_a_recomputation_only_where_linking_applies_and_it_changes_neither_state_nor_updated_at(): void
    {
        Queue::fake();
        $plain = $this->linkType('Dopis', 'dopis');
        $invoice = $this->linkType('Faktura', 'fa');
        $this->configureLinking($invoice, ownFields: ['number']);
        $this->links->forgetSettings();

        $letter = $this->linkDocument($this->admin, $plain, 'Dopis');
        Queue::assertNotPushed(RefreshDocumentLinks::class);
        $document = $this->linkDocument($this->admin, $invoice, 'Faktura', ['number' => 'FV-1001']);
        Queue::assertPushed(RefreshDocumentLinks::class, fn (RefreshDocumentLinks $job) => $job->documentId === $document->id);
        $this->indexedFile($document, 'Text');
        Queue::assertPushed(RefreshDocumentLinks::class, 1);
        $letter->forceFill(['name' => 'Dopis 2'])->save();
        Queue::assertPushed(RefreshDocumentLinks::class, 1);
        $quiet = (int) DB::table('documents')->insertGetId(['document_type_id' => $invoice->id, 'type_version' => 1, 'department_id' => $document->department_id, 'name' => 'Bez události', 'status' => 'draft', 'metadata' => '{}', 'created_by' => $this->admin->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->indexedFile(Document::query()->findOrFail($quiet), 'Text');
        Queue::assertPushed(RefreshDocumentLinks::class, fn (RefreshDocumentLinks $job) => $job->documentId === $quiet);
        Queue::assertPushed(RefreshDocumentLinks::class, 2);

        DB::table('documents')->where('id', $document->id)->update(['updated_at' => '2026-01-01 10:00:00']);
        (new RefreshDocumentLinks($document->id))->handle($this->links);
        $document->refresh();
        $this->assertSame(['draft', '2026-01-01 10:00:00'], [$document->status, $document->updated_at?->format('Y-m-d H:i:s')]);
        $this->assertNotNull(DB::table('documents')->where('id', $document->id)->value('links_refreshed_at'));
        $this->assertSame((string) $document->id, (new RefreshDocumentLinks($document->id))->uniqueId());
    }

    public function test_two_documents_citing_each_other_have_one_link_both_ways_and_it_returns_to_one_way(): void
    {
        $invoice = $this->linkType('Faktura', 'fa');
        $this->configureLinking($invoice, [$invoice->id => ['fields' => ['order_number']]]);
        $first = $this->linkDocument($this->admin, $invoice, 'Faktura 1', ['number' => 'FV-3101', 'order_number' => 'FV-3102']);
        $second = $this->linkDocument($this->admin, $invoice, 'Faktura 2', ['number' => 'FV-3102', 'order_number' => 'FV-3101']);
        $this->links->refreshMany();

        $this->assertSame(DocumentLink::BOTH, DocumentLink::query()->sole()->direction);
        $this->assertSame(['both'], array_column($this->links->relatedFor($this->admin, $first)['links'], 'direction'));
        $second->forceFill(['metadata' => ['number' => 'FV-3102']])->save();
        $this->links->refresh($second);
        $this->assertSame(DocumentLink::directionFrom($first->id, $second->id), DocumentLink::query()->sole()->direction);
        $this->assertSame(['cites'], array_column($this->links->relatedFor($this->admin, $first)['links'], 'direction'));
        $this->assertSame(['cited_by'], array_column($this->links->relatedFor($this->admin, $second)['links'], 'direction'));
    }

    public function test_a_number_a_module_sent_links_in_the_name_of_the_module(): void
    {
        $invoice = $this->linkType('Faktura', 'fa');
        $order = $this->linkType('Objednávka', 'obj');
        $this->configureLinking($invoice, [$order->id => ['labels' => ['Číslo objednávky']]]);
        $this->configureLinking($order);
        $module = (new Module)->forceFill(['slug' => 'ai-navrhy', 'name' => 'AI návrhy', 'status' => ModuleStatus::Active, 'manifest' => [], 'granted_scopes' => [], 'granted_events' => []]);
        $module->save();
        $client = (new ApiClient)->forceFill(['module_id' => $module->id, 'name' => 'ai-navrhy', 'token_prefix' => 'ctx_ai-navrh', 'token_hash' => hash('sha256', 'ctx_ai-navrhy-token'), 'scopes' => ['inbox:suggest']]);
        $client->save();
        $target = $this->linkDocument($this->admin, $order, 'Objednávka', ['number' => 'OBJ-3201']);
        $this->links->refresh($target);
        $citing = $this->linkDocument($this->admin, $invoice, 'Faktura');
        $this->cites($citing, $order, 'OBJ-3201', DocumentReference::FROM_MODULE, $client->id);
        $this->links->refresh($citing);

        $link = DocumentLink::query()->sole();
        $this->assertSame(['module', $client->id], [$link->origin, $link->client_id]);
        $this->assertSame('AI návrhy', $this->links->relatedFor($this->admin, $citing)['links'][0]['module']);
        foreach ([$citing, $target] as $document) {
            $event = AuditEvent::query()->where('event', 'document.linked')->where('subject_id', $document->id)->sole();
            $this->assertSame([null, $client->id, null], [$event->actor_id, $event->client_id, $event->ip_address], 'The actor is the module, not a person, without an address.');
        }
    }

    public function test_removing_the_attachment_with_an_own_number_removes_the_links_of_documents_citing_it(): void
    {
        $invoice = $this->linkType('Faktura', 'fa');
        $order = $this->linkType('Objednávka', 'obj');
        $this->configureLinking($invoice, [$order->id => ['fields' => ['order_number']]]);
        $this->configureLinking($order, ownLabels: ['Objednávka č.'], ownFields: []);
        $target = $this->linkDocument($this->admin, $order, 'Objednávka');
        $file = $this->indexedFile($target, "Objednávka č. OBJ-3301\n");
        $citing = $this->linkDocument($this->admin, $invoice, 'Faktura', ['order_number' => 'OBJ-3301']);
        $this->links->refreshMany();
        $this->assertCount(1, $this->activeLinks());

        $file->forceFill(['removed_at' => now()])->save();
        $this->links->refresh($target);
        $this->assertSame([], $this->activeLinks(), 'The citing invoice is resolved again through its link.');
        $this->assertSame(['OBJ-3301'], DocumentReference::query()->where('document_id', $citing->id)->pluck('number')->all(), 'Its number stays, now unresolved.');
    }

    public function test_reindexing_an_attachment_does_not_queue_a_recomputation_until_the_text_is_done_again(): void
    {
        $order = $this->linkType('Objednávka', 'obj');
        $this->configureLinking($order, ownLabels: ['Objednávka č.'], ownFields: []);
        $document = $this->linkDocument($this->admin, $order, 'Objednávka');
        $file = $this->indexedFile($document, "Objednávka č. OBJ-3401\n");
        $text = DocumentFileText::query()->where('document_file_id', $file->id)->sole();
        Queue::fake();
        (new UniqueLock(Cache::driver()))->release(new RefreshDocumentLinks($document->id));

        $text->forceFill(['status' => ExtractionStatus::Pending])->save();
        Queue::assertNotPushed(RefreshDocumentLinks::class);
        $text->forceFill(['status' => ExtractionStatus::Done])->save();
        Queue::assertPushed(RefreshDocumentLinks::class, 1);
    }

    public function test_after_a_change_of_the_settings_the_documents_of_the_type_count_as_never_recomputed(): void
    {
        $order = $this->linkType('Objednávka', 'obj');
        $this->linkDocument($this->admin, $order, 'Objednávka', ['number' => 'OBJ-3501']);
        Artisan::call('contexico:link-documents');
        $this->assertSame(0, DB::table('documents')->whereNull('links_refreshed_at')->count());

        $this->app->make(LinkingSettings::class)->save(Request::create('/'), $order, ['own_fields' => ['number']]);
        $this->assertSame(1, DB::table('documents')->whereNull('links_refreshed_at')->count());
        Artisan::call('contexico:link-documents', ['--type' => [$order->id], '--limit' => 3]);
        $this->assertStringContainsString('Documents recomputed: 1.', Artisan::output());
        $this->assertSame(['OBJ-3501'], DocumentReference::query()->pluck('number')->all());
    }

    public function test_the_command_recomputes_by_document_type_limit_or_missing_and_is_idempotent(): void
    {
        $invoice = $this->linkType('Faktura', 'fa');
        $order = $this->linkType('Objednávka', 'obj');
        $this->configureLinking($invoice, [$order->id => ['fields' => ['order_number']]]);
        $this->configureLinking($order);
        $orders = [];
        $invoices = [];
        foreach ([1, 2, 3] as $i) {
            $orders[$i] = $this->linkDocument($this->admin, $order, "Objednávka $i", ['number' => "OBJ-1000$i"]);
            $invoices[$i] = $this->linkDocument($this->admin, $invoice, "Faktura $i", ['order_number' => "OBJ-1000$i"]);
        }

        $this->assertSame(0, Artisan::call('contexico:link-documents', ['--document' => [$orders[1]->id, $invoices[1]->id]]));
        $this->assertStringContainsString('Documents recomputed: 2.', Artisan::output());
        $this->assertCount(1, $this->activeLinks());

        Artisan::call('contexico:link-documents', ['--type' => [$order->id], '--limit' => 1]);
        $this->assertStringContainsString('Documents recomputed: 1.', Artisan::output(), 'Only documents never recomputed, at most one.');
        Artisan::call('contexico:link-documents');
        $this->assertCount(3, $this->activeLinks());
        $events = AuditEvent::query()->count();
        Artisan::call('contexico:link-documents', ['--all' => true]);
        $this->assertStringContainsString('Documents recomputed: 6.', Artisan::output());
        $this->assertCount(3, $this->activeLinks());
        $this->assertSame($events, AuditEvent::query()->count(), 'Running again changes nothing.');
        Artisan::call('contexico:link-documents');
        $this->assertStringContainsString('Documents recomputed: 0.', Artisan::output());
    }
}
