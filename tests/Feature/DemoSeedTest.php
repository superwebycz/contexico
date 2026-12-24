<?php

namespace Tests\Feature;

use App\Documents\CompanyIdentifiers;
use App\Documents\DocumentLinks;
use App\Models\ApprovalStep;
use App\Models\AuditEvent;
use App\Models\ClassificationRule;
use App\Models\Counterparty;
use App\Models\CounterpartyIdentifier;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentCounterparty;
use App\Models\DocumentGroup;
use App\Models\DocumentLink;
use App\Models\DocumentType;
use App\Models\DocumentTypeLinking;
use App\Models\FieldExtractionRule;
use App\Models\Role;
use App\Models\User;
use App\Settings\AppSettings;
use App\System\DemoData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsDocuments;
use Tests\TestCase;

class DemoSeedTest extends TestCase
{
    use BuildsDocuments, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create(['email' => 'spravce@example.test']);
    }

    /**
     * @param  array<string, string>  $options
     * @return array{0: int, 1: string}
     */
    private function demoSeed(array $options = []): array
    {
        $code = Artisan::call('contexico:demo-seed', $options);

        return [$code, Artisan::output()];
    }

    public function test_a_fresh_installation_gets_fictitious_data_in_every_state(): void
    {
        [$code, $output] = $this->demoSeed();

        $this->assertSame(0, $code, $output);
        $this->assertEqualsCanonicalizing(['Finanční', 'Obchodní', 'IT'], Department::query()->pluck('name')->all());
        $this->assertEqualsCanonicalizing(['faktura', 'smlouva', 'objednavka'], DocumentType::query()->pluck('code')->all());
        $this->assertSame(['Faktury' => ['Faktura'], 'Smlouvy' => ['Smlouva'], 'Objednávky' => ['Objednávka']], DocumentGroup::query()->orderBy('sort_order')->get()
            ->mapWithKeys(fn (DocumentGroup $group) => [$group->name => $group->types()->pluck('name')->all()])->all(), 'Groups of the menu (milestone 14).');
        $referent = Role::query()->where('name', 'Referent')->sole();
        $vedouci = Role::query()->where('name', 'Vedoucí')->sole();
        $this->assertSame([['Faktura'], true], [$referent->documentTypes()->pluck('name')->all(), $referent->can_process_inbox]);
        $this->assertEqualsCanonicalizing(['Faktura', 'Objednávka', 'Smlouva'], $vedouci->documentTypes()->pluck('name')->all());
        $this->assertSame([$referent->id, $vedouci->id], [User::query()->where('email', 'demo.ucetni@example.test')->value('role_id'), User::query()->where('email', 'demo.vedouci@example.test')->value('role_id')]);
        $this->assertEqualsCanonicalizing(['draft', 'draft', 'draft', 'in_approval', 'approved', 'rejected'], Document::query()->pluck('status')->map(fn ($s) => is_string($s) ? $s : $s->value)->all());
        $this->assertSame([3, 12], [ClassificationRule::query()->count(), FieldExtractionRule::query()->count()]);
        $this->assertSame(['OBJ-2026-0001', 'OBJ-2026-0002'], Document::query()->whereHas('type', fn ($q) => $q->where('code', 'objednavka'))->orderBy('id')->get()
            ->map(fn (Document $document) => $document->metadata['order_number'] ?? null)->all(), 'Orders the demo invoices cite (milestone 18).');
        $this->assertSame([['OBJ-2026-0001', null], ['OBJ-2026-0002', 'KS-2026-0001'], ['OBJ-2026-0099', null]], Document::query()->whereHas('type', fn ($q) => $q->where('code', 'faktura'))->orderBy('id')->get()
            ->map(fn (Document $document) => [$document->metadata['order_number'] ?? null, $document->metadata['contract_number'] ?? null])->all(), 'Two orders, a contract and one order that does not exist.');
        $this->assertSame(3, DocumentTypeLinking::query()->count(), 'The three demo types have the recommended linking.');

        app(DocumentLinks::class)->refreshMany();
        $names = Document::query()->pluck('name', 'id');
        $pairs = DocumentLink::query()->get()->map(function (DocumentLink $link) use ($names) {
            $pair = [$names[$link->document_a_id], $names[$link->document_b_id]];
            sort($pair);

            return implode(' – ', $pair);
        })->sort()->values()->all();
        $this->assertSame([
            'Faktura FV-2026-0001 (koncept) – Objednávka OBJ-2026-0001',
            'Faktura FV-2026-0002 (ke schválení) – Objednávka OBJ-2026-0002',
            'Faktura FV-2026-0002 (ke schválení) – Smlouva KS-2026-0001 (zamítnutá)',
        ], $pairs, 'Two invoices with their orders, one with its contract.');
        $approved = Document::query()->where('name', 'Faktura FV-2026-0003 (schválená)')->sole();
        $this->assertSame(['not_found'], array_column(app(DocumentLinks::class)->relatedFor($this->admin, $approved)['references'], 'state'), 'OBJ-2026-0099 is not in the archive.');
        $this->assertSame(1, FieldExtractionRule::query()->where('occurrence', 2)->count(), 'An occurrence example.');
        $this->assertSame(1, FieldExtractionRule::query()->whereNotNull('scope_after')->count(), 'A scope example.');

        $demo = User::query()->whereKeyNot($this->admin->id)->get();
        $this->assertCount(4, $demo);
        foreach ($demo as $user) {
            $this->assertStringEndsWith('@example.test', $user->email);
            $this->assertFalse($user->isAdmin());
            $this->assertMatchesRegularExpression('/'.preg_quote($user->email, '/').'\s+(\S+)/', $output);
            preg_match('/'.preg_quote($user->email, '/').'\s+(\S+)/', $output, $match);
            $printed = $match[1] ?? '';
            $this->assertTrue(Hash::check($printed, $user->password), 'The printed password works.');
            $this->assertNotSame($printed, $user->password, 'Stored only hashed.');
        }
        foreach (User::query()->pluck('email') as $email) {
            $this->assertStringEndsWith('@example.test', $email);
        }
    }

    public function test_the_demo_fills_in_our_company_so_the_detail_shows_the_counterparty(): void
    {
        $this->demoSeed();

        $this->assertSame([['ico' => DemoData::OUR_COMPANY_ICO, 'dic' => null]], app(AppSettings::class)->ourCompany(), 'Naše firma = the demo customer Demo odběratel a.s.');
        $event = AuditEvent::query()->where('event', 'settings.our_company_updated')->sole();
        $this->assertSame([['key' => 'our_company', 'previous_count' => 0, 'count' => 1], $this->admin->id], [$event->context, $event->actor_id]);
        app(DocumentLinks::class)->refreshMany();
        $invoice = Document::query()->where('name', 'Faktura FV-2026-0001 (koncept)')->sole();
        Sanctum::actingAs($this->admin);
        $this->getJson("/api/documents/{$invoice->id}/related")->assertOk()
            ->assertJsonPath('data.counterparty', [['kind' => 'company', 'value' => DemoData::SUPPLIER_ICO]])->assertJsonPath('data.our_company_missing', false);
    }

    public function test_the_demo_switches_counterparties_on_and_names_the_supplier_of_its_invoices(): void
    {
        [$code, $output] = $this->demoSeed();
        $this->assertSame(0, $code, $output);

        $this->assertSame(['Faktura' => true, 'Objednávka' => true, 'Smlouva' => true], DocumentType::query()->orderBy('name')->get()
            ->mapWithKeys(fn (DocumentType $type) => [$type->name => $type->counterparties])->all(), 'Protistrany on for the three demo types (milestone 22, part C).');
        $switched = AuditEvent::query()->where('event', 'document_type.updated')->orderBy('id')->get()->filter(fn (AuditEvent $event) => isset($event->context['changes']['counterparties']));
        $this->assertEqualsCanonicalizing(DocumentType::query()->pluck('id')->all(), $switched->pluck('subject_id')->all(), 'Each type switched on once.');
        foreach ($switched as $event) {
            $this->assertSame([['counterparties' => ['from' => false, 'to' => true]], $this->admin->id], [$event->context['changes'], $event->actor_id], 'Switched the way the form of the type does, by the administrator, before Propojení could switch it by default.');
        }

        $supplier = Counterparty::query()->sole();
        $this->assertSame(['Ukázková dodávka s.r.o.', Counterparty::NAME_FROM_SYSTEM, null, null], [$supplier->name, $supplier->name_source, $supplier->named_by, $supplier->merged_into_id], 'The supplier of the demo invoices is the one counterparty, named by the system; our company is none.');
        $this->assertSame([[CompanyIdentifiers::COMPANY, DemoData::SUPPLIER_ICO]], CounterpartyIdentifier::query()->where('counterparty_id', $supplier->id)->get()
            ->map(fn (CounterpartyIdentifier $identifier) => [$identifier->kind, $identifier->value])->all());
        $names = Document::query()->pluck('name', 'id');
        $this->assertSame(['Faktura FV-2026-0001 (koncept)', 'Faktura FV-2026-0002 (ke schválení)', 'Faktura FV-2026-0003 (schválená)'], DocumentCounterparty::query()
            ->where('counterparty_id', $supplier->id)->where('source', DocumentCounterparty::AUTO)->orderBy('document_id')->pluck('document_id')->map(fn ($id) => $names[$id])->all(),
            'The demo assigns its counterparty at once (no queue in the tests); orders give only a name in a field, contracts nothing.');
        $this->assertSame(0, Document::query()->whereNull('counterparties_refreshed_at')->count(), 'Every demo document is recomputed in the seed.');
        $named = AuditEvent::query()->where('event', 'counterparty.named')->sole();
        $this->assertSame([$supplier->id, null], [$named->subject_id, $named->actor_id], 'A system name, through Counterparties::nameByIdentifier.');

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/me')->assertOk()->assertJsonPath('meta.counterparties_available', true);
        $this->getJson('/api/counterparties')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $supplier->id)
            ->assertJsonPath('data.0.name', 'Ukázková dodávka s.r.o.')->assertJsonPath('data.0.name_proposed', false)->assertJsonPath('data.0.documents_count', 3);
        $order = Document::query()->where('name', 'Objednávka OBJ-2026-0001')->sole();
        $invoice = Document::query()->where('name', 'Faktura FV-2026-0001 (koncept)')->sole();
        $this->getJson("/api/documents/{$order->id}/counterparty")->assertOk()->assertJsonPath('data.state', 'none');
        $this->getJson("/api/documents/{$invoice->id}/counterparty")->assertOk()->assertJsonPath('data.state', 'auto')->assertJsonPath('data.counterparties.0.name', 'Ukázková dodávka s.r.o.');
    }

    public function test_running_again_changes_nothing(): void
    {
        $this->demoSeed();
        $counts = [User::query()->count(), Document::query()->count(), Department::query()->count()];

        [$code, $output] = $this->demoSeed();

        $this->assertSame(0, $code);
        $this->assertStringContainsString('Ukázková data už jsou v databázi', $output);
        $this->assertSame($counts, [User::query()->count(), Document::query()->count(), Department::query()->count()]);
    }

    public function test_a_database_with_real_data_is_refused_untouched(): void
    {
        foreach ([
            'users' => fn () => User::factory()->create(),
            'document_types' => fn () => DocumentType::create(['name' => 'Skutečný typ', 'code' => 'real', 'version' => 1, 'active' => true]),
            'documents' => fn () => $this->makeDocument($this->admin),
        ] as $reason => $create) {
            $this->refreshDatabase();
            $this->admin = User::factory()->admin()->create();
            $create();
            $before = [User::query()->count(), DocumentType::query()->count(), Department::query()->count()];

            [$code, $output] = $this->demoSeed();

            $this->assertSame(1, $code, $reason);
            $this->assertStringContainsString('migrate:fresh', $output);
            $this->assertSame($reason, app(DemoData::class)->refusal());
            $this->assertSame($before, [User::query()->count(), DocumentType::query()->count(), Department::query()->count()], $reason);
            $this->assertSame([], app(AppSettings::class)->ourCompany(), "$reason: Naše firma stays empty.");
        }

    }

    public function test_without_an_administrator_the_demo_is_refused_and_the_first_setup_stays_open(): void
    {
        $this->admin->delete();

        [$code, $output] = $this->demoSeed();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Nejdřív založte správce', $output);
        $this->assertStringNotContainsString('migrate:fresh', $output, 'The database is already clean.');
        $this->assertSame([0, 0], [User::query()->count(), Department::query()->count()]);
        $this->get('/login')->assertRedirect('/setup');
    }

    public function test_the_demo_rules_suggest_the_type_and_values_of_the_demo_files(): void
    {
        $this->demoSeed();
        Sanctum::actingAs($this->admin);

        $invoice = "Faktura – daňový doklad\nDodavatel: Ukázková dodávka s.r.o., IČO: 12345678\nOdběratel: Demo odběratel a.s., IČO: 87654321\nČíslo faktury: FV-2026-1001\nVariabilní symbol: 20261001\nDatum vystavení: 1. 10. 2026\nDatum splatnosti: 15. 10. 2026\nCelkem k úhradě: 24 200,00 Kč\n";
        $result = $this->postJson('/api/classification/test', ['text' => $invoice])->assertOk()->json('data');

        $this->assertSame('Faktury (ukázka)', $result['winner']['name']);
        $values = array_column($result['fields'], 'value', 'key');
        $this->assertSame('FV-2026-1001', $values['invoice_number']);
        $this->assertSame('2026-10-15', $values['due_date']);
        $this->assertEquals(['value' => 24200, 'currency' => 'CZK'], $values['amount_total']);
        $this->assertSame(['12345678', '87654321'], [$values['supplier_ico'], $values['customer_ico']]);

        $contract = "Kupní smlouva č. KS-2026-0042\nProdávající: Ukázková dodávka s.r.o.\nPlatnost do: 31. 12. 2027\n";
        $result = $this->postJson('/api/classification/test', ['text' => $contract])->assertOk()->json('data');
        $this->assertSame('Smlouvy (ukázka)', $result['winner']['name']);
        $this->assertSame('KS-2026-0042', array_column($result['fields'], 'value', 'key')['contract_number'] ?? null);
    }

    public function test_the_demo_rules_suggest_the_type_and_reference_numbers_of_the_linked_demo_files(): void
    {
        $this->demoSeed();
        Sanctum::actingAs($this->admin);
        $script = str_replace('\n', "\n", (string) file_get_contents(base_path('examples/demo-files/make-demo-files.sh')));

        foreach ([
            'demo-objednavka' => ["Objednávka č. OBJ-DEMO-0101\nDodavatel: Ukázková dodávka s.r.o., IČO: 12345678\nOdběratel: Demo odběratel a.s., IČO: 87654321\nNa základě rámcové smlouvy č. SML-DEMO-007 u Vás objednáváme:\n20 ks kancelářská židle\nDatum objednávky: 1. 10. 2026\nCelkem: 60 500,00 Kč\n", 'Objednávky (ukázka)', ['order_number' => 'OBJ-DEMO-0101']],
            'demo-ramcova-smlouva' => ["Rámcová smlouva č. SML-DEMO-007\nProdávající: Ukázková dodávka s.r.o., IČO: 12345678\nKupující: Demo odběratel a.s., IČO: 87654321\nPředmět: průběžné dodávky kancelářského nábytku\nDatum podpisu: 1. 9. 2026\nPlatnost do: 31. 12. 2027\n", 'Smlouvy (ukázka)', ['contract_number' => 'SML-DEMO-007']],
            'demo-faktura-k-objednavce' => ["Faktura – daňový doklad\nDodavatel: Ukázková dodávka s.r.o., IČO: 12345678\nOdběratel: Demo odběratel a.s., IČO: 87654321\nČíslo faktury: FV-DEMO-0042\nČíslo objednávky: OBJ-DEMO-0101\nDle smlouvy č. SML-DEMO-007\nDatum splatnosti: 20. 10. 2026\nCelkem k úhradě: 60 500,00 Kč\n", 'Faktury (ukázka)', ['invoice_number' => 'FV-DEMO-0042', 'order_number' => 'OBJ-DEMO-0101', 'contract_number' => 'SML-DEMO-007']],
            'demo-dobropis' => ["Opravný daňový doklad č. DB-DEMO-0044\nDodavatel: Ukázková dodávka s.r.o., IČO: 12345678\nOpravný daňový doklad k dokladu č. FV-DEMO-0042\nDůvod opravy: vrácení 2 ks židle\nCelkem: -6 050,00 Kč\n", 'Faktury (ukázka)', []],
            'demo-purchase-order' => ["PURCHASE ORDER\nPO Number: PO-DEMO-0102\nVendor: Demo Supplies Ltd.\nShip to: Demo Customer Inc.\nOrder date: 2026-10-02\nItems: 5 standing desks\nTotal: 2 400.00 EUR\n", 'Objednávky (ukázka)', ['order_number' => 'PO-DEMO-0102']],
            'demo-invoice' => ["INVOICE\nInvoice No.: INV-DEMO-0043\nVendor: Demo Supplies Ltd.\nYour PO number: PO-DEMO-0102\nInvoice date: 2026-10-09\nTotal due: 2 400.00 EUR\n", 'Faktury (ukázka)', ['order_number' => 'PO-DEMO-0102']],
        ] as $file => [$text, $rule, $values]) {
            $this->assertStringContainsString($text, $script, $file.': the test text is the text of the demo file.');
            $result = $this->postJson('/api/classification/test', ['text' => $text, 'filename' => $file.'.pdf'])->assertOk()->json('data');
            $this->assertSame($rule, $result['winner']['name'], $file);
            $suggested = array_column($result['fields'], 'value', 'key');
            foreach ($values as $key => $value) {
                $this->assertSame($value, $suggested[$key] ?? null, $file.': '.$key);
            }
        }
    }

    public function test_an_english_installation_gets_the_demo_data_in_english(): void
    {
        config(['app.locale' => 'en']);

        [$code, $output] = $this->demoSeed();

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('(English)', $output);
        $this->assertStringContainsString('examples/demo-files/en', $output);
        $this->assertEqualsCanonicalizing(['Finance', 'Sales', 'IT'], Department::query()->pluck('name')->all());
        $this->assertEqualsCanonicalizing(['invoice', 'contract', 'purchase_order'], DocumentType::query()->pluck('code')->all());
        $this->assertSame(['Invoices' => ['Invoice'], 'Contracts' => ['Contract'], 'Purchase orders' => ['Purchase order']], DocumentGroup::query()->orderBy('sort_order')->get()
            ->mapWithKeys(fn (DocumentGroup $group) => [$group->name => $group->types()->pluck('name')->all()])->all());
        $clerk = Role::query()->where('name', 'Clerk')->sole();
        $manager = Role::query()->where('name', 'Manager')->sole();
        $this->assertSame([['Invoice'], true, 'clerk'], [$clerk->documentTypes()->pluck('name')->all(), $clerk->can_process_inbox, $clerk->name_key]);
        $this->assertEqualsCanonicalizing(['Invoice', 'Purchase order', 'Contract'], $manager->documentTypes()->pluck('name')->all());
        $this->assertEqualsCanonicalizing(['demo.accountant@example.test', 'demo.sales@example.test', 'demo.manager@example.test', 'demo.director@example.test'], User::query()->whereKeyNot($this->admin->id)->pluck('email')->all());
        $this->assertSame([$clerk->id, $manager->id], [User::query()->where('email', 'demo.accountant@example.test')->value('role_id'), User::query()->where('email', 'demo.manager@example.test')->value('role_id')]);
        $this->assertSame([3, 12], [ClassificationRule::query()->count(), FieldExtractionRule::query()->count()]);
        $this->assertSame(['Contract' => true, 'Invoice' => true, 'Purchase order' => true], DocumentType::query()->orderBy('name')->get()
            ->mapWithKeys(fn (DocumentType $type) => [$type->name => $type->counterparties])->all());
        $this->assertSame(['EUR', 'EUR', 'USD'], Document::query()->whereHas('type', fn ($q) => $q->where('code', 'invoice'))->orderBy('id')->get()
            ->map(fn (Document $document) => $document->metadata['amount_total']['currency'] ?? null)->all(), 'Two invoices in euros, one in dollars.');
        $this->assertEqualsCanonicalizing(['Approved (demo).', 'The price quote attachment is missing (demo).'], ApprovalStep::query()->whereNotNull('comment')->pluck('comment')->all());

        app(DocumentLinks::class)->refreshMany();
        $names = Document::query()->pluck('name', 'id');
        $pairs = DocumentLink::query()->get()->map(function (DocumentLink $link) use ($names) {
            $pair = [$names[$link->document_a_id], $names[$link->document_b_id]];
            sort($pair);

            return implode(' – ', $pair);
        })->sort()->values()->all();
        $this->assertSame([
            'Contract CT-2026-0001 (rejected) – Invoice INV-2026-0002 (awaiting approval)',
            'Invoice INV-2026-0001 (draft) – Purchase order PO-2026-0001',
            'Invoice INV-2026-0002 (awaiting approval) – Purchase order PO-2026-0002',
        ], $pairs);
        $approved = Document::query()->where('name', 'Invoice INV-2026-0003 (approved)')->sole();
        $this->assertSame(['not_found'], array_column(app(DocumentLinks::class)->relatedFor($this->admin, $approved)['references'], 'state'), 'PO-2026-0099 is not in the archive.');
        $supplier = Counterparty::query()->sole();
        $this->assertSame(['Demo Supplies Ltd.', Counterparty::NAME_FROM_SYSTEM], [$supplier->name, $supplier->name_source]);
        $this->assertSame([['ico' => DemoData::OUR_COMPANY_ICO, 'dic' => null]], app(AppSettings::class)->ourCompany());
    }

    public function test_the_demo_follows_the_default_language_set_in_administration(): void
    {
        app(AppSettings::class)->set(Request::create('/', 'PUT'), $this->admin, AppSettings::DEFAULT_LOCALE, 'en');

        [$code, $output] = $this->demoSeed();

        $this->assertSame([0, ['Contract', 'Invoice', 'Purchase order']], [$code, DocumentType::query()->orderBy('name')->pluck('name')->all()], $output);
    }

    public function test_the_locale_option_overrides_the_language_of_the_instance(): void
    {
        config(['app.locale' => 'en']);

        [$code, $output] = $this->demoSeed(['--locale' => 'cs']);

        $this->assertSame([0, ['Faktura', 'Objednávka', 'Smlouva']], [$code, DocumentType::query()->orderBy('name')->pluck('name')->all()], $output);
        $this->assertStringContainsString('examples/demo-files ', $output);
    }

    public function test_an_unknown_locale_is_refused_untouched(): void
    {
        [$code, $output] = $this->demoSeed(['--locale' => 'de']);

        $this->assertSame([1, 0, 0, false], [$code, Department::query()->count(), DocumentType::query()->count(), app(DemoData::class)->alreadySeeded()]);
        $this->assertStringContainsString('cs, en', $output);
    }

    public function test_the_english_demo_rules_suggest_the_type_and_values_of_the_english_demo_files(): void
    {
        $this->demoSeed(['--locale' => 'en']);
        Sanctum::actingAs($this->admin);
        $script = str_replace('\n', "\n", (string) file_get_contents(base_path('examples/demo-files/make-demo-files.sh')));

        foreach ([
            'demo-invoice' => ["Invoice\nSupplier: Demo Supplies Ltd., Company ID: 12345678\nCustomer: Demo Customer Inc., Company ID: 87654321\nInvoice No.: INV-2026-1001\nPayment reference: 20261001\nInvoice date: 1 October 2026\nDue date: 15 October 2026\nTotal due: EUR 24,200.00\n", 'Invoices (demo)',
                ['invoice_number' => 'INV-2026-1001', 'variable_symbol' => '20261001', 'due_date' => '2026-10-15', 'amount_total' => ['value' => 24200, 'currency' => 'EUR'], 'supplier_ico' => '12345678', 'customer_ico' => '87654321']],
            'demo-contract' => ["Purchase Contract No. CT-2026-0042\nSeller: Demo Supplies Ltd., Company ID: 12345678\nBuyer: Demo Customer Inc., Company ID: 87654321\nSubject: supply of office furniture\nPurchase price: EUR 150,000.00\nDate of signature: 2 October 2026\nValid until: 31 December 2027\n", 'Contracts (demo)',
                ['contract_number' => 'CT-2026-0042', 'valid_to' => '2027-12-31']],
            'demo-invoice-two-columns' => ["Invoice No. INV-2026-1002\nSupplier:                               Customer:\nDemo Supplies Ltd.                      Demo Customer Inc.\nCompany ID: 12345678                    Company ID: 87654321\nInvoice No.: INV-2026-1002              Due date: 30 October 2026\nTotal                                   EUR 1,000.00\nTotal due                               EUR 12,100.00\n", 'Invoices (demo)',
                ['invoice_number' => 'INV-2026-1002', 'due_date' => '2026-10-30', 'amount_total' => ['value' => 12100, 'currency' => 'EUR'], 'supplier_ico' => '12345678', 'customer_ico' => '87654321']],
            'demo-purchase-order' => ["Purchase Order No. PO-DEMO-0101\nSupplier: Demo Supplies Ltd., Company ID: 12345678\nCustomer: Demo Customer Inc., Company ID: 87654321\nUnder the framework agreement No. AGR-DEMO-007 we order:\n20 office chairs\nOrder date: 1 October 2026\nTotal: EUR 60,500.00\n", 'Purchase orders (demo)',
                ['order_number' => 'PO-DEMO-0101']],
            'demo-framework-agreement' => ["Framework Agreement No. AGR-DEMO-007\nSeller: Demo Supplies Ltd., Company ID: 12345678\nBuyer: Demo Customer Inc., Company ID: 87654321\nSubject: ongoing supplies of office furniture\nDate of signature: 1 September 2026\nValid until: 31 December 2027\n", 'Contracts (demo)',
                ['contract_number' => 'AGR-DEMO-007', 'valid_to' => '2027-12-31']],
            'demo-invoice-for-order' => ["Invoice\nSupplier: Demo Supplies Ltd., Company ID: 12345678\nCustomer: Demo Customer Inc., Company ID: 87654321\nInvoice No.: INV-DEMO-0042\nYour PO number: PO-DEMO-0101\nUnder agreement No. AGR-DEMO-007\nDue date: 20 October 2026\nTotal due: EUR 60,500.00\n", 'Invoices (demo)',
                ['invoice_number' => 'INV-DEMO-0042', 'order_number' => 'PO-DEMO-0101', 'contract_number' => 'AGR-DEMO-007']],
            'demo-credit-note' => ["Credit Note No. CN-DEMO-0044\nSupplier: Demo Supplies Ltd., Company ID: 12345678\nCredit note for invoice INV-DEMO-0042\nReason: return of 2 office chairs\nTotal: EUR -6,050.00\n", 'Invoices (demo)',
                ['invoice_number' => null, 'amount_total' => null]],
        ] as $file => [$text, $rule, $values]) {
            $this->assertStringContainsString($text, $script, $file.': the test text is the text of the demo file.');
            $this->assertFileExists(base_path('examples/demo-files/en/'.$file.'.pdf'));
            $result = $this->postJson('/api/classification/test', ['text' => $text, 'filename' => $file.'.pdf'])->assertOk()->json('data');
            $this->assertSame($rule, $result['winner']['name'], $file);
            $suggested = array_column($result['fields'], 'value', 'key');
            foreach ($values as $key => $value) {
                $this->assertEquals($value, $suggested[$key] ?? null, $file.': '.$key);
            }
        }
    }
}
