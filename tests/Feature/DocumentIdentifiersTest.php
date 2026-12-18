<?php

namespace Tests\Feature;

use App\Documents\DocumentLinks;
use App\Documents\LinkingSettings;
use App\Jobs\RecomputeTypeLinks;
use App\Jobs\RefreshDocumentLinks;
use App\Models\AuditEvent;
use App\Models\Document;
use App\Models\DocumentIdentifier;
use App\Models\DocumentReference;
use App\Models\DocumentType;
use App\Models\Role;
use App\Models\User;
use App\Settings\AppSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Concerns\BuildsFileTexts;
use Tests\Concerns\BuildsLinks;
use Tests\TestCase;

/**
 * Milestone 19, part A3: the identifiers of documents of types that take part in linking (fields, attachment texts,
 * the name) stored by the recomputation of DocumentLinks only, removed with their attachment, never written into the
 * metadata, and the counterparty a document gives in its detail (only with Naše firma filled in).
 */
class DocumentIdentifiersTest extends TestCase
{
    use BuildsFileTexts, BuildsLinks, RefreshDatabase;

    private User $admin;

    private User $author;

    private DocumentLinks $links;

    private DocumentType $invoice;

    private DocumentType $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        $this->author = User::factory()->create();
        $this->links = $this->app->make(DocumentLinks::class);
        $this->invoice = DocumentType::factory()->create(['name' => 'Faktura', 'code' => 'fa']);
        $this->invoice->defineFields([
            ['key' => 'number', 'name' => 'Číslo', 'data_type' => 'text', 'required' => false, 'options' => null],
            ['key' => 'order_number', 'name' => 'Číslo objednávky', 'data_type' => 'text', 'required' => false, 'options' => null],
            ['key' => 'supplier_ico', 'name' => 'Dodavatel', 'data_type' => 'text', 'required' => false, 'options' => null],
            ['key' => 'counterparty_ico', 'name' => 'Protistrana', 'data_type' => 'text', 'required' => false, 'options' => null],
            ['key' => 'supplier_vat_id', 'name' => 'Dodavatel', 'data_type' => 'text', 'required' => false, 'options' => null],
            ['key' => 'partner', 'name' => 'IČO partnera', 'data_type' => 'text', 'required' => false, 'options' => null],
            ['key' => 'amount_vat', 'name' => 'DPH (VAT)', 'data_type' => 'amount', 'required' => false, 'options' => null],
            ['key' => 'vat_rate', 'name' => 'Sazba VAT', 'data_type' => 'number', 'required' => false, 'options' => null],
            ['key' => 'ic_old', 'name' => 'Staré IČ', 'data_type' => 'number', 'required' => false, 'options' => null],
        ]);
        $this->order = $this->linkType('Objednávka', 'obj');
        $this->configureLinking($this->invoice, [$this->order->id => ['fields' => ['order_number']]]);
    }

    /**
     * @return list<string>
     */
    private function stored(Document $document): array
    {
        return array_values(DB::table('document_identifiers')->where('document_id', $document->id)->orderBy('id')->get()
            ->map(fn ($row) => implode(' ', array_filter([$row->source, $row->source_key ?? ($row->document_file_id === null ? null : 'file'), $row->kind, $row->value])))->all());
    }

    private function setOurCompany(string $ico, ?string $dic = null): void
    {
        app(AppSettings::class)->set(Request::create('/'), $this->admin, AppSettings::OUR_COMPANY, [['ico' => $ico, 'dic' => $dic]]);
    }

    public function test_identifiers_come_from_text_fields_attachments_and_the_name_of_types_that_take_part_in_linking(): void
    {
        $plain = $this->linkType('Dopis', 'dopis');
        $invoice = $this->linkDocument($this->author, $this->invoice, 'Faktura FV-1, Company ID: 24681357', [
            'number' => 'FV-1', 'supplier_ico' => '5201937', 'counterparty_ico' => '12345678', 'supplier_vat_id' => 'cz 12345678', 'partner' => '70412583',
            'amount_vat' => ['value' => 2100, 'currency' => 'CZK'], 'vat_rate' => 21, 'ic_old' => 36925814,
        ]);
        $this->indexedFile($invoice, "Dodavatel: Nábytek Omikron s.r.o., IČO: 61835297, DIČ: CZ61835297\nIBAN: CZ00 1234 5678 9012 3456 7890");
        $order = $this->linkDocument($this->author, $this->order, 'Objednávka');
        $this->indexedFile($order, "Objednávka č. OBJ-1\nOdběratel: Měřicí odběratel a.s., IČO: 87654321");
        $letter = $this->linkDocument($this->author, $plain, 'Dopis, IČO: 11223344');
        $this->indexedFile($letter, 'IČO: 11223344');

        foreach ([$invoice, $order, $letter] as $document) {
            $this->links->refresh($document);
        }

        $this->assertSame(['field supplier_ico company 05201937', 'field counterparty_ico company 12345678', 'field supplier_vat_id vat CZ12345678', 'field partner company 70412583',
            'text file company 61835297', 'text file vat CZ61835297', 'name company 24681357'], $this->stored($invoice), 'Text fields by key or name; never amount_vat, vat_rate or another number field; no IBAN.');
        $this->assertSame(['text file company 87654321'], $this->stored($order), 'A link target of another type takes part without settings of its own.');
        $this->assertSame([], $this->stored($letter), 'A type outside linking has no identifiers.');
    }

    public function test_a_recomputation_is_idempotent_never_writes_the_metadata_and_runs_through_the_existing_recomputations(): void
    {
        $document = $this->linkDocument($this->author, $this->order, 'Objednávka');
        $this->indexedFile($document, 'Dodavatel: Gama servis, IČO: 24681357');
        $invoice = $this->linkDocument($this->author, $this->invoice, 'Faktura', ['number' => 'FV-2', 'supplier_ico' => '12345678']);
        DB::table('documents')->update(['updated_at' => '2026-01-01 10:00:00']);
        DB::table('document_identifiers')->delete();
        $before = DB::table('documents')->orderBy('id')->get(['id', 'metadata', 'status', 'type_version', 'updated_at', 'name'])->toArray();
        $events = AuditEvent::query()->count();

        Artisan::call('contexico:link-documents', ['--all' => true]);
        $first = DB::table('document_identifiers')->orderBy('id')->get()->toArray();
        $this->assertSame(['text file company 24681357'], $this->stored($document), 'Existing documents get their identifiers through contexico:link-documents --all.');
        $this->assertSame(['field supplier_ico company 12345678'], $this->stored($invoice));

        $this->links->refresh($document);
        $this->links->refreshMany();
        Artisan::call('contexico:link-documents', ['--all' => true]);
        $this->assertEquals($first, DB::table('document_identifiers')->orderBy('id')->get()->toArray(), 'Running again changes no row, not even its id.');
        $this->assertEquals($before, DB::table('documents')->orderBy('id')->get(['id', 'metadata', 'status', 'type_version', 'updated_at', 'name'])->toArray(), 'Never the metadata, state, version or updated_at (P-20).');
        $this->assertSame($events, AuditEvent::query()->count());

        DB::table('document_identifiers')->delete();
        (new RecomputeTypeLinks($this->order->id))->handle($this->links);
        $this->assertSame(['text file company 24681357'], $this->stored($document), 'The button Přepočítat existující doklady of the type recomputes them too.');
        $this->assertSame([], $this->stored($invoice), 'Only the documents of that type.');
    }

    public function test_removing_an_attachment_removes_its_identifiers_in_the_same_transaction(): void
    {
        $document = $this->linkDocument($this->author, $this->invoice, 'Faktura', ['supplier_ico' => '12345678']);
        $file = $this->indexedFile($document, 'IČO: 61835297');
        $other = $this->indexedFile($document, 'DIČ: CZ83057264', 'druha.pdf');
        $this->links->refresh($document);
        $this->assertSame(['field supplier_ico company 12345678', 'text file company 61835297', 'text file vat CZ83057264'], $this->stored($document));

        try {
            DB::transaction(function () use ($file) {
                $file->forceFill(['removed_at' => now()])->save();
                throw new RuntimeException('rolled back');
            });
        } catch (RuntimeException) {
        }
        $this->assertCount(3, $this->stored($document), 'A removal that does not happen keeps them.');

        $file->refresh()->forceFill(['removed_at' => now()])->save();
        $this->assertSame(['field supplier_ico company 12345678', 'text file vat CZ83057264'], $this->stored($document), 'Gone with the removal, before any recomputation.');
        $this->assertSame([$other->id], DB::table('document_identifiers')->whereNotNull('document_file_id')->pluck('document_file_id')->map(fn ($id) => (int) $id)->all());
        $this->links->refresh($document);
        $this->assertSame(['field supplier_ico company 12345678', 'text file vat CZ83057264'], $this->stored($document));
    }

    public function test_changes_queue_a_recomputation_for_link_targets_and_a_type_leaving_linking_loses_its_identifiers(): void
    {
        Queue::fake();
        $plain = $this->linkType('Dopis', 'dopis');
        $this->links->forgetSettings();

        $order = $this->linkDocument($this->author, $this->order, 'Objednávka', ['number' => 'OBJ-5']);
        Queue::assertPushed(RefreshDocumentLinks::class, fn (RefreshDocumentLinks $job) => $job->documentId === $order->id);
        $this->linkDocument($this->author, $plain, 'Dopis');
        Queue::assertPushed(RefreshDocumentLinks::class, 1);

        $this->indexedFile($order, 'IČO: 87654321');
        $this->links->refresh($order);
        $this->assertSame(['text file company 87654321'], $this->stored($order));
        $this->configureLinking($this->invoice, []);
        $this->links->forgetSettings();
        $this->links->refresh($order);
        $this->assertSame([], $this->stored($order), 'No longer a link target: its identifiers go.');
    }

    public function test_a_type_that_becomes_a_link_target_gets_its_identifiers_through_the_recomputation_and_loses_them_when_it_stops(): void
    {
        $this->setOurCompany('87654321');
        $receipt = $this->linkType('Dodací list', 'dl');
        $note = $this->linkDocument($this->author, $receipt, 'Dodací list');
        $this->indexedFile($note, 'Dodavatel: Gama servis, IČO: 24681357');
        $invoice = $this->linkDocument($this->author, $this->invoice, 'Faktura', ['supplier_ico' => '12345678']);
        Artisan::call('contexico:link-documents');
        $counterparty = fn () => $this->app->make(DocumentLinks::class)->counterparty($note);
        $this->assertSame([], $this->stored($note), 'A type outside linking has no identifiers.');
        $this->assertNull($counterparty());

        $settings = $this->app->make(LinkingSettings::class);
        $order = ['target_type_id' => $this->order->id, 'fields' => ['order_number']];
        $settings->save(Request::create('/'), $this->invoice, ['own_fields' => ['number'], 'targets' => [$order, ['target_type_id' => $receipt->id]]]);
        $this->assertSame([null, null], [DB::table('documents')->where('id', $note->id)->value('links_refreshed_at'), DB::table('documents')->where('id', $note->id)->value('identifiers_refreshed_at')]);
        $this->assertNull($counterparty(), 'A new target: its counterparty is unknown until it is recomputed, never "none".');

        (new RecomputeTypeLinks($this->invoice->id))->handle($this->app->make(DocumentLinks::class));
        $this->assertSame(['text file company 24681357'], $this->stored($note), 'Přepočítat existující doklady of the citing type computes the identifiers of its new target.');
        $this->assertSame([['kind' => 'company', 'value' => '24681357']], $counterparty());

        $settings->save(Request::create('/'), $this->invoice, ['own_fields' => ['number'], 'targets' => [$order]]);
        $this->assertTrue((bool) DB::table('document_types')->where('id', $receipt->id)->value('counterparties'), 'Milestone 22, part A4: becoming a target switched Protistrany on.');
        $this->assertSame(['text file company 24681357'], $this->stored($note), 'No longer a target, but it takes part through the switch.');

        $links = $this->app->make(DocumentLinks::class);
        $participating = $links->participatingTypes();
        DB::table('document_types')->where('id', $receipt->id)->update(['counterparties' => false]);
        $links->forgetRefreshed($receipt->id, $participating, true);
        $this->assertSame([], $this->stored($note), 'Switched off and no target: its identifiers go with the change.');
        $this->assertNull($counterparty());
        $this->assertSame(['field supplier_ico company 12345678'], $this->stored($invoice), 'The citing type keeps its own.');
        $this->assertNotNull(DB::table('documents')->where('id', $invoice->id)->value('identifiers_refreshed_at'), 'Its part in linking did not change.');
    }

    public function test_documents_recomputed_before_identifiers_existed_have_an_unknown_counterparty_until_the_command_picks_them_up(): void
    {
        $this->setOurCompany('87654321');
        $invoice = $this->linkDocument($this->author, $this->invoice, 'Faktura');
        $this->indexedFile($invoice, 'Dodavatel: Nábytek Omikron s.r.o., IČO: 61835297');
        $this->links->refresh($invoice);
        DB::table('document_identifiers')->delete();
        DB::table('documents')->update(['identifiers_refreshed_at' => null]);
        $counterparty = fn () => $this->actingAs($this->admin, 'sanctum')->getJson("/api/documents/{$invoice->id}/related")->assertOk()->json('data.counterparty');
        $this->assertNotNull(DB::table('documents')->where('id', $invoice->id)->value('links_refreshed_at'), 'As on an archive linked by version 0.18.');
        $this->assertNull($counterparty(), 'Never computed: unknown, not "none".');

        Artisan::call('contexico:link-documents');
        $this->assertStringContainsString('Documents recomputed: 1.', Artisan::output());
        $this->assertSame([['kind' => 'company', 'value' => '61835297']], $counterparty());
        Artisan::call('contexico:link-documents');
        $this->assertStringContainsString('Documents recomputed: 0.', Artisan::output());
    }

    public function test_the_detail_shows_the_counterparty_from_the_document_only_with_our_company_filled_in(): void
    {
        $invoice = $this->linkDocument($this->author, $this->invoice, 'Faktura');
        $this->indexedFile($invoice, "IČO: 87654321IČO: 61835297\nDIČ: CZ87654321DIČ: CZ61835297");
        $ours = $this->linkDocument($this->author, $this->invoice, 'Faktura bez protistrany');
        $this->indexedFile($ours, 'Odběratel: Měřicí odběratel a.s., IČO: 87654321');
        $plain = $this->linkDocument($this->author, $this->linkType('Dopis', 'dopis'), 'Dopis, IČO: 61835297');
        foreach ([$invoice, $ours, $plain] as $document) {
            $this->links->refresh($document);
        }
        $related = fn (User $user, Document $document) => $this->actingAs($user, 'sanctum')->getJson("/api/documents/{$document->id}/related")->assertOk()->json('data');

        $this->assertSame([null, true], [$related($this->admin, $invoice)['counterparty'], $related($this->admin, $invoice)['our_company_missing']], 'Without Naše firma the check is not done; the administrator is asked to fill it in.');
        $this->assertSame([null, false], [$related($this->author, $invoice)['counterparty'], $related($this->author, $invoice)['our_company_missing']], 'Only the administrator is asked.');
        $this->assertSame([null, false], [$related($this->admin, $plain)['counterparty'], $related($this->admin, $plain)['our_company_missing']], 'Nothing for a type outside linking.');

        $this->setOurCompany('87654321');
        $this->assertSame([['kind' => 'company', 'value' => '61835297'], ['kind' => 'vat', 'value' => 'CZ61835297']], $related($this->author, $invoice)['counterparty'], 'Our IČO goes and takes our Czech DIČ with it.');
        $this->assertFalse($related($this->admin, $invoice)['our_company_missing']);
        $this->assertSame([], $related($this->admin, $ours)['counterparty'], 'Only our company: no counterparty.');
        $this->assertNull($related($this->admin, $plain)['counterparty']);
        $this->assertSame(4, DocumentIdentifier::query()->where('document_id', $invoice->id)->count(), 'The stored identifiers never depend on the setting.');

        $stranger = User::factory()->create(['role_id' => Role::query()->create(['name' => 'Jen vlastní', 'name_key' => 'jen vlastni', 'all_types' => true, 'sees_all_documents' => false])->id]);
        $this->actingAs($stranger, 'sanctum')->getJson("/api/documents/{$invoice->id}/related")->assertNotFound();
        $this->actingAs($stranger, 'sanctum')->getJson('/api/documents/999999/related')->assertNotFound();
    }

    /**
     * Milestone 22, part A1: the identifiers of every document of tests/Fixtures/counterparties as expected.json
     * declares them by hand (the fields, then the attachment text in its order), from the recomputation of DocumentLinks.
     */
    public function test_the_reader_reproduces_the_identifiers_of_every_document_of_the_counterparties_set(): void
    {
        Storage::fake('documents');
        /** @var array{types: array<string, array{name: string, fields: list<array{key: string, name: string, data_type: string}>}>, documents: array<string, array{type: string, name: string, file: string, fields: array<string, string>}>, identifiers: array<string, list<array{kind: string, value: string, source: string}>>} $set */
        $set = json_decode((string) file_get_contents(base_path('tests/Fixtures/counterparties/expected.json')), true, 512, JSON_THROW_ON_ERROR);
        $types = [];
        foreach ($set['types'] as $kind => $type) {
            $types[$kind] = DocumentType::factory()->create(['name' => $type['name']]);
            $types[$kind]->defineFields(array_map(fn (array $field) => [...$field, 'required' => false, 'options' => null], $type['fields']));
        }
        $this->configureLinking($types['invoice'], [$types['order']->id => [], $types['contract']->id => []], [], ['invoice_number']);
        $this->links->forgetSettings();
        $documents = [];
        foreach ($set['documents'] as $key => $row) {
            $documents[$key] = $this->linkDocument($this->author, $types[$row['type']], $row['name'], $row['fields']);
            $this->indexedFile($documents[$key], (string) file_get_contents(base_path('tests/Fixtures/counterparties/'.$row['file'])), $key.'.txt');
            $this->links->refresh($documents[$key]);
        }

        $this->assertSame(array_keys($set['documents']), array_keys($set['identifiers']));
        foreach ($set['identifiers'] as $key => $identifiers) {
            $found = DocumentIdentifier::query()->where('document_id', $documents[$key]->id)->orderBy('id')->get()
                ->map(fn (DocumentIdentifier $row) => ['kind' => $row->kind, 'value' => $row->value, 'source' => $row->source])->all();
            $this->assertSame($identifiers, $found, "$key identifiers");
        }
    }

    /**
     * Milestone 22, part A1: the value of a field keyed or named EIN or ABN is an identifier, never a number of the
     * document (here from its name); the same value in another field stays a number.
     */
    public function test_an_ein_or_abn_field_is_never_a_number_of_the_document(): void
    {
        $type = DocumentType::factory()->create(['name' => 'Invoice']);
        $type->defineFields([
            ['key' => 'number', 'name' => 'Number', 'data_type' => 'text', 'required' => false, 'options' => null],
            ['key' => 'supplier_ein', 'name' => 'Supplier', 'data_type' => 'text', 'required' => false, 'options' => null],
            ['key' => 'partner', 'name' => 'ABN of the partner', 'data_type' => 'text', 'required' => false, 'options' => null],
            ['key' => 'vendor_abn', 'name' => 'Vendor', 'data_type' => 'text', 'required' => false, 'options' => null],
            ['key' => 'contractor', 'name' => 'EIN dodavatele', 'data_type' => 'text', 'required' => false, 'options' => null],
            ['key' => 'reference', 'name' => 'Reference', 'data_type' => 'text', 'required' => false, 'options' => null],
        ]);
        $this->configureLinking($type, [], [], ['number'], true);
        $this->links->forgetSettings();
        $ein = $this->linkDocument($this->author, $type, 'Invoice 12-3456789', ['supplier_ein' => '12-3456789']);
        $abn = $this->linkDocument($this->author, $type, 'Invoice 63418270935', ['partner' => '63 418 270 935']);
        $abnByKey = $this->linkDocument($this->author, $type, 'Invoice 63418270935', ['vendor_abn' => '63 418 270 935']);
        $einByName = $this->linkDocument($this->author, $type, 'Invoice 98-7654321', ['contractor' => '98-7654321']);
        $other = $this->linkDocument($this->author, $type, 'Invoice 12-3456789', ['reference' => '12-3456789']);
        foreach ([$ein, $abn, $abnByKey, $einByName, $other] as $document) {
            $this->links->refresh($document);
        }
        $own = fn (Document $document) => DB::table('document_references')->where('document_id', $document->id)->where('kind', DocumentReference::OWN)->orderBy('id')->pluck('number')->all();

        $this->assertSame([], $own($ein), 'The EIN of the field is not the number of the document.');
        $this->assertSame([], $own($abn), 'Nor the ABN.');
        $this->assertSame([], $own($abnByKey), 'A field keyed ABN.');
        $this->assertSame([], $own($einByName), 'A field named EIN.');
        $this->assertSame(['12-3456789'], $own($other), 'The same value outside an identifier field is a number from the name.');
        $this->assertSame(['field supplier_ein company 123456789'], $this->stored($ein));
        $this->assertSame(['field partner company 63418270935'], $this->stored($abn));
        $this->assertSame(['field vendor_abn company 63418270935'], $this->stored($abnByKey));
        $this->assertSame(['field contractor company 987654321'], $this->stored($einByName));
        $this->assertSame([], $this->stored($other));
    }

    /**
     * Milestone 22, part A1: every field the reader counts as an identifier field (CompanyIdentifiers::fieldKinds, also
     * Federal Tax ID with an EIN, Company Number and USt-IdNr.) is never a number of the document either; a German field
     * named with the word "Ein" is no EIN field, so the own number it holds stays.
     */
    public function test_every_identifier_field_of_the_reader_is_never_a_number_of_the_document(): void
    {
        $type = DocumentType::factory()->create(['name' => 'Rechnung']);
        $type->defineFields([
            ['key' => 'entry', 'name' => 'Ein-/Ausgangsnummer', 'data_type' => 'text', 'required' => false, 'options' => null],
            ['key' => 'tax', 'name' => 'Federal Tax ID', 'data_type' => 'text', 'required' => false, 'options' => null],
            ['key' => 'registration', 'name' => 'Company Number', 'data_type' => 'text', 'required' => false, 'options' => null],
            ['key' => 'ust', 'name' => 'USt-IdNr.', 'data_type' => 'text', 'required' => false, 'options' => null],
        ]);
        $this->configureLinking($type, [], [], ['entry'], true);
        $this->links->forgetSettings();
        $tax = $this->linkDocument($this->author, $type, 'Invoice 12-3456789', ['tax' => '12-3456789']);
        $registration = $this->linkDocument($this->author, $type, 'Invoice SC123456', ['registration' => 'SC123456']);
        $ust = $this->linkDocument($this->author, $type, 'Rechnung DE274961538', ['ust' => 'DE274961538']);
        $entry = $this->linkDocument($this->author, $type, 'Rechnung', ['entry' => 'EA-2024/0117']);
        foreach ([$tax, $registration, $ust, $entry] as $document) {
            $this->links->refresh($document);
        }
        $own = fn (Document $document) => DB::table('document_references')->where('document_id', $document->id)->where('kind', DocumentReference::OWN)->orderBy('id')->pluck('number')->all();

        $this->assertSame([[], [], []], [$own($tax), $own($registration), $own($ust)]);
        $this->assertSame(['field tax company 123456789'], $this->stored($tax));
        $this->assertSame(['field registration company SC123456'], $this->stored($registration));
        $this->assertSame(['field ust vat DE274961538'], $this->stored($ust));
        $this->assertSame(['EA-2024/0117'], $own($entry), 'The own number of the German field stays.');
        $this->assertSame([], $this->stored($entry));
    }

    public function test_the_type_linking_panel_and_the_detail_offer_the_settings_to_the_administrator(): void
    {
        $this->actingAs($this->admin, 'web')->get('/document-types/'.$this->invoice->id.'/edit')->assertOk()
            ->assertSee('id="linking-our-company"', false)->assertSee('Vyplňte Naši firmu v Nastavení')->assertSee('/settings#setting-our-company', false);
        $document = $this->linkDocument($this->author, $this->invoice, 'Faktura');
        $this->actingAs($this->admin, 'web')->get('/documents/'.$document->id)->assertOk()
            ->assertSee('id="related-counterparty"', false)->assertSee('id="related-our-company"', false)->assertSee('Obchodní partner podle dokladu: :identifiers');
    }
}
