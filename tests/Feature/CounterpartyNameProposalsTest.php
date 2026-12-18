<?php

namespace Tests\Feature;

use App\Audit\AuditLog;
use App\Documents\CounterpartyException;
use App\Documents\DocumentLinks;
use App\Models\AuditEvent;
use App\Models\Counterparty;
use App\Models\Document;
use App\Models\DocumentCounterparty;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsCounterparties;
use Tests\Concerns\BuildsLinks;
use Tests\TestCase;

/**
 * Milestone 22, part A3b (the decision of the user of 2026-11-13): when the automatic assignment gives a document a
 * counterparty without a name, the text field that belongs to the identifier field of the same document (supplier for
 * supplier_ico or supplier_dic, counterparty for counterparty_ico) proposes its name — never a text of an attachment.
 * The proposal waits for a person: the first one stays until a person confirms or corrects it, a name of a person or of
 * the system is never overwritten, anyone who sees the counterparty confirms or corrects a proposal (a person's name
 * then) and only the administrator renames a confirmed name; a merge prefers a final name; our company never gets a
 * proposal; a proposal writes no audit and the audit never keeps a name.
 */
class CounterpartyNameProposalsTest extends TestCase
{
    use BuildsCounterparties, BuildsLinks, RefreshDatabase;

    private const WRITES = '/^\s*(insert(?: ignore)? into|update|delete from) `(counterparties|counterparty_identifiers|document_counterparties)`/i';

    private const JAVOR = 'Truhlářství Javor s.r.o.';

    private User $admin;

    private DocumentType $invoice;

    private DocumentType $contract;

    private DocumentType $english;

    private DocumentLinks $links;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('documents');
        $this->admin = User::factory()->admin()->create();
        $this->invoice = $this->typeWithFields('Faktura', [['invoice_number', 'Číslo faktury'], ['supplier', 'Dodavatel'], ['supplier_ico', 'IČO dodavatele'],
            ['supplier_dic', 'DIČ dodavatele'], ['customer', 'Odběratel'], ['customer_ico', 'IČO odběratele']]);
        $this->contract = $this->typeWithFields('Smlouva', [['contract_number', 'Číslo smlouvy'], ['counterparty', 'Protistrana'], ['counterparty_ico', 'IČO protistrany']]);
        $this->english = $this->typeWithFields('Invoice', [['invoice_number', 'Invoice No'], ['supplier', 'Supplier'], ['supplier_vat_id', 'Supplier VAT ID']]);
        $this->ours();
        $this->links = $this->app->make(DocumentLinks::class);
    }

    /**
     * A type with the switch Protistrany and the fields (key, name, data type: text unless given) of its version.
     *
     * @param  list<array{0: string, 1: string, 2?: string}>  $fields
     */
    private function typeWithFields(string $name, array $fields): DocumentType
    {
        $type = $this->partyType($name);
        $type->defineFields(array_map(fn (array $field) => ['key' => $field[0], 'name' => $field[1], 'data_type' => $field[2] ?? 'text', 'required' => false, 'options' => null], $fields));

        return $type;
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function filed(DocumentType $type, array $metadata, ?User $owner = null): Document
    {
        return $this->linkDocument($owner ?? $this->admin, $type, 'Doklad', $metadata);
    }

    /**
     * New values of fields of the document, saved as an edit saves them; the recomputation reads them next.
     *
     * @param  array<string, mixed>  $values
     */
    private function edit(Document $document, array $values): void
    {
        $document->forceFill(['metadata' => [...$document->metadata, ...$values]])->save();
    }

    private function holderOf(string $written): Counterparty
    {
        return Counterparty::query()->findOrFail((int) $this->holder($written));
    }

    /**
     * The name of the counterparty holding the identifier, where it comes from and who gave it.
     *
     * @return array{0: string|null, 1: string|null, 2: int|null}
     */
    private function nameOf(string $written): array
    {
        $counterparty = $this->holderOf($written);

        return [$counterparty->name, $counterparty->name_source, $counterparty->named_by];
    }

    private function refusal(callable $action): CounterpartyException
    {
        try {
            $action();
        } catch (CounterpartyException $e) {
            return $e;
        }
        $this->fail('The action is refused.');
    }

    /**
     * The writes of the action to the tables of counterparties.
     *
     * @return list<string>
     */
    private function counterpartyWrites(callable $action): array
    {
        return array_values(preg_grep(self::WRITES, $this->writesOf($action)) ?: []);
    }

    private function counterpartyEvents(): int
    {
        return AuditEvent::query()->where('event', 'like', 'counterparty.%')->count();
    }

    /**
     * @return array{0: string|null, 1: int, 2: int|null}
     */
    private function lastEvent(string $event): array
    {
        $audit = AuditEvent::query()->where('event', $event)->latest('id')->firstOrFail();

        return [$audit->subject_type, (int) $audit->subject_id, $audit->actor_id === null ? null : (int) $audit->actor_id];
    }

    public function test_an_invoice_and_a_contract_propose_the_name_of_the_field_that_belongs_to_their_identifier_field(): void
    {
        $invoice = $this->filed($this->invoice, ['invoice_number' => 'FV-1', 'supplier' => "  <b>Truhlářství</b>\n Javor\u{200B} s.r.o. ", 'supplier_ico' => '41862739',
            'supplier_dic' => 'CZ41862739', 'customer' => 'Měřicí odběratel a.s.', 'customer_ico' => '87654321']);
        $contract = $this->filed($this->contract, ['contract_number' => 'SML-1', 'counterparty' => 'Elektro Rybník s.r.o.', 'counterparty_ico' => '63195728']);
        $english = $this->filed($this->english, ['invoice_number' => 'INV-1', 'supplier' => 'Harrowgate Joinery Ltd', 'supplier_vat_id' => 'GB318407265']);
        $updated = DB::table('documents')->orderBy('id')->get(['id', 'metadata', 'updated_at', 'status'])->map(fn ($row) => (array) $row)->all();

        foreach ([$invoice, $contract, $english] as $document) {
            $this->links->refresh($document);
        }

        $javor = $this->holderOf('company 41862739');
        $this->assertSame(['company 41862739', 'vat CZ41862739'], $this->identifiersOf($javor->id));
        $this->assertSame([self::JAVOR, Counterparty::NAME_FROM_DOCUMENT, null], $this->nameOf('company 41862739'), 'Faktura: supplier_ico and supplier_dic propose supplier, cleaned like a name; no person.');
        $this->assertSame(['Elektro Rybník s.r.o.', Counterparty::NAME_FROM_DOCUMENT, null], $this->nameOf('company 63195728'), 'Smlouva: counterparty_ico proposes counterparty.');
        $this->assertSame(['Harrowgate Joinery Ltd', Counterparty::NAME_FROM_DOCUMENT, null], $this->nameOf('vat GB318407265'), 'supplier_vat_id proposes supplier.');
        $this->assertTrue($javor->nameProposed());
        $this->assertSame([$javor->id => DocumentCounterparty::AUTO], $this->rowsOf($invoice));
        $this->assertSame(3, Counterparty::query()->count());
        $this->assertNull($this->holder('company 87654321'), 'Our company is never a counterparty.');
        $this->assertFalse(Counterparty::query()->where('name', 'Měřicí odběratel a.s.')->exists(), 'The name of our company in customer is never proposed.');
        $this->assertSame(0, $this->counterpartyEvents(), 'A proposal is derived data: no audit.');
        $this->assertSame($updated, DB::table('documents')->orderBy('id')->get(['id', 'metadata', 'updated_at', 'status'])->map(fn ($row) => (array) $row)->all(), 'The documents themselves never change.');

        $invoices = $this->userOfTypes($this->invoice);
        $this->assertSame([[$javor->id, self::JAVOR, true]], array_map(fn (array $row) => [$row['id'], $row['name'], $row['name_proposed']], $this->counterparties()->listFor($invoices, null)->items()));
        $detail = $this->counterparties()->detailFor($invoices, $javor);
        $this->assertSame([self::JAVOR, true, true, false, false], [$detail['name'], $detail['name_proposed'], $detail['can_name'], $detail['can_rename'], $detail['can_manage']], 'Whoever sees it may confirm or correct the proposal.');
        $admin = $this->counterparties()->detailFor($this->admin, $javor);
        $this->assertSame([true, true, false, true], [$admin['name_proposed'], $admin['can_name'], $admin['can_rename'], $admin['can_manage']], 'A proposal is named, not renamed, also by the administrator.');
        $this->assertSame([[self::JAVOR, true]], array_map(fn (array $row) => [$row['name'], $row['name_proposed']], $this->counterparties()->forDocuments($invoices, [$invoice->id])[$invoice->id]));
        $this->assertSame([[self::JAVOR, true, true]], array_map(fn (array $row) => [$row['name'], $row['name_proposed'], $row['visible']], $this->counterparties()->ofDocument($invoices, $invoice)['counterparties']));
    }

    public function test_a_second_recomputation_writes_nothing_and_the_proposal_stays(): void
    {
        $invoice = $this->filed($this->invoice, ['supplier' => self::JAVOR, 'supplier_ico' => '41862739', 'supplier_dic' => 'CZ41862739']);
        $contract = $this->filed($this->contract, ['counterparty' => 'Elektro Rybník s.r.o.', 'counterparty_ico' => '63195728']);
        $this->links->refreshMany();

        $this->assertSame([], $this->counterpartyWrites(function () use ($invoice, $contract) {
            $this->links->refresh($invoice);
            $this->links->refresh($contract);
            $this->links->refreshMany();
            $this->links->recomputeChecks();
        }), 'refresh(), refreshMany() and a change of Naše firma write nothing to the counterparties again.');
        $this->assertSame([self::JAVOR, Counterparty::NAME_FROM_DOCUMENT, null], $this->nameOf('company 41862739'));
        $this->assertSame(0, $this->counterpartyEvents());
    }

    public function test_an_identifier_only_in_the_text_of_an_attachment_proposes_no_name(): void
    {
        $document = $this->filed($this->invoice, ['invoice_number' => 'FV-2', 'supplier' => self::JAVOR]);
        $this->indexedFile($document, "Faktura FV-2\nDodavatel: Truhlářství Javor s.r.o., IČO: 41862739, DIČ: CZ41862739\nOdběratel: Měřicí odběratel a.s., IČO: 87654321\n", 'faktura.txt');

        $this->links->refresh($document);

        $javor = $this->holderOf('company 41862739');
        $this->assertSame([$javor->id => DocumentCounterparty::AUTO], $this->rowsOf($document), 'The text gives the counterparty.');
        $this->assertSame([null, null, null], $this->nameOf('company 41862739'), 'Its name never comes from the text, nor from a field without its identifier field.');
    }

    public function test_a_name_field_without_its_identifier_field_another_field_or_an_unusable_value_proposes_no_name(): void
    {
        $plain = $this->typeWithFields('Bez páru', [['supplier', 'Dodavatel'], ['ico', 'IČO']]);
        $dated = $this->typeWithFields('Datum', [['supplier', 'Dodavatel', 'date'], ['supplier_ico', 'IČO dodavatele']]);
        $older = $this->typeWithFields('Starší verze', [['supplier_ico', 'IČO dodavatele']]);
        $documents = [
            $this->filed($plain, ['supplier' => 'Alfa s.r.o.', 'ico' => '41862739']),
            $this->filed($this->invoice, ['supplier' => 'Beta s.r.o.', 'customer_ico' => '52714069']),
            $this->filed($this->invoice, ['supplier' => ' – ', 'supplier_ico' => '63195728']),
            $this->filed($this->invoice, ['supplier' => 'A', 'supplier_ico' => '59318274']),
            $this->filed($this->invoice, ['supplier' => "\u{200B} <b></b> ", 'supplier_ico' => '47290615']),
            $this->filed($this->invoice, ['supplier' => ['value' => 'Gama s.r.o.'], 'supplier_ico' => '24681357']),
            $this->filed($dated, ['supplier' => '2026-11-13', 'supplier_ico' => '07294613']),
            $this->filed($older, ['supplier' => 'Stará firma s.r.o.', 'supplier_ico' => '13572468']),
        ];

        $this->links->refreshMany(documentIds: array_map(fn (Document $document) => $document->id, $documents));

        foreach (['41862739' => 'a key ico without a name part', '52714069' => 'customer_ico and an empty customer, never the supplier', '63195728' => 'no letter or digit',
            '59318274' => 'fewer than two characters', '47290615' => 'nothing left after the cleaning', '24681357' => 'not a text', '07294613' => 'the name field is no text field',
            '13572468' => 'no name field in the version of the document'] as $ico => $why) {
            $this->assertNotNull($this->holder("company $ico"), "$why: the identifier still gives its counterparty.");
            $this->assertSame([null, null, null], $this->nameOf("company $ico"), "$why: no proposal.");
        }
    }

    /**
     * An identifier field (key, name, value), the identifier it gives and the key of the name field whose value it
     * proposes; null when the key has no identifier part and only the name of the field makes it an identifier field.
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: string|null}>
     */
    public static function identifierFields(): array
    {
        return [
            'EIN' => ['supplier_ein', 'Supplier EIN', '12-3456789', 'company 123456789', 'supplier'],
            'ABN' => ['supplier_abn', 'Supplier ABN', '51 824 753 556', 'company 51824753556', 'supplier'],
            'IC' => ['supplier_ic', 'IČ dodavatele', '41862739', 'company 41862739', 'supplier'],
            'Tax ID' => ['supplier_tax_id', 'Supplier Tax ID', 'GB318407265', 'vat GB318407265', 'supplier'],
            'Company No' => ['supplier_company_no', 'Supplier Company No', '08123456', 'company 08123456', 'supplier'],
            'Company Number of another party' => ['seller_company_number', 'Seller Company Number', '07294613', 'company 07294613', 'seller'],
            'VAT Number' => ['supplier_vat_number', 'Supplier VAT Number', 'DE811907980', 'vat DE811907980', 'supplier'],
            'ABN only in the name of the field' => ['supplier_number', 'Supplier ABN', '51 824 753 556', 'company 51824753556', null],
        ];
    }

    #[DataProvider('identifierFields')]
    public function test_an_identifier_field_proposes_the_name_field_its_key_belongs_to(string $key, string $label, string $value, string $written, ?string $nameKey): void
    {
        $type = $this->typeWithFields('Bill', [['invoice_number', 'Invoice No'], ['supplier', 'Supplier'], ['seller', 'Seller'], [$key, $label]]);
        $names = ['supplier' => 'Harrowgate Joinery Ltd', 'seller' => 'Kestrel Freight Pty Ltd'];
        $document = $this->filed($type, ['invoice_number' => 'INV-7', ...$names, $key => $value]);

        $this->links->refresh($document);

        $this->assertSame([$this->holderOf($written)->id => DocumentCounterparty::AUTO], $this->rowsOf($document), 'The field gives its identifier and so the counterparty.');
        $this->assertSame($nameKey === null ? [null, null, null] : [$names[$nameKey], Counterparty::NAME_FROM_DOCUMENT, null], $this->nameOf($written));
        $this->assertSame(1, Counterparty::query()->count());
    }

    public function test_the_first_proposal_stays_over_a_later_document_with_another_name_until_a_person_decides(): void
    {
        $first = $this->filed($this->invoice, ['supplier' => self::JAVOR, 'supplier_ico' => '41862739']);
        $second = $this->filed($this->contract, ['counterparty' => 'Javor a syn', 'counterparty_ico' => '41862739']);
        $this->links->refresh($first);
        $this->links->refresh($second);

        $javor = $this->holderOf('company 41862739');
        $this->assertSame([$first->id, $second->id], $this->documentsOf($javor->id));
        $this->assertSame([self::JAVOR, Counterparty::NAME_FROM_DOCUMENT, null], $this->nameOf('company 41862739'), 'The later document proposes nothing over the first proposal.');
        $this->edit($first, ['supplier' => 'Truhlářství Javor a.s.']);
        $this->links->refresh($first);
        $this->assertSame([self::JAVOR, Counterparty::NAME_FROM_DOCUMENT, null], $this->nameOf('company 41862739'), 'Not even the document that proposed it changes it.');

        $firstById = $this->filed($this->contract, ['counterparty' => 'Rybník Elektro', 'counterparty_ico' => '63195728']);
        $secondById = $this->filed($this->invoice, ['supplier' => 'Elektro Rybník s.r.o.', 'supplier_ico' => '63195728']);
        $this->filed($this->invoice, ['supplier' => 'Úklidová firma Lesk s.r.o.', 'supplier_ico' => '52714069', 'supplier_dic' => 'CZ52714069']);
        $this->links->refreshMany(documentIds: [$secondById->id, $firstById->id]);
        $this->assertSame(['Rybník Elektro', Counterparty::NAME_FROM_DOCUMENT, null], $this->nameOf('company 63195728'), 'In one batch the first document by id wins.');
        $this->links->refreshMany();
        $this->assertSame(['Úklidová firma Lesk s.r.o.', Counterparty::NAME_FROM_DOCUMENT, null], $this->nameOf('vat CZ52714069'), 'Two identifier fields of one firm propose the same name once.');
        $this->assertSame(0, $this->counterpartyEvents());
    }

    public function test_a_name_of_a_person_or_of_the_system_is_never_overwritten_by_a_recomputation(): void
    {
        $person = User::factory()->create();
        $document = $this->filed($this->invoice, ['supplier_ico' => '41862739'], $person);
        $this->links->refresh($document);
        $this->assertSame([null, null, null], $this->nameOf('company 41862739'));
        $this->counterparties()->name($this->requestBy($person), $person, $this->holderOf('company 41862739'), 'Javor');
        $this->assertSame(['Javor', Counterparty::NAME_FROM_PERSON, $person->id], $this->nameOf('company 41862739'));

        $this->edit($document, ['supplier' => self::JAVOR]);
        $this->assertSame([], $this->counterpartyWrites(function () use ($document) {
            $this->links->refresh($document);
            $this->links->refreshMany();
        }), 'A name of a person stays and nothing is written.');
        $this->assertSame(['Javor', Counterparty::NAME_FROM_PERSON, $person->id], $this->nameOf('company 41862739'));

        $demo = $this->filed($this->invoice, ['supplier' => 'Jiná dodávka s.r.o.', 'supplier_ico' => '12345678']);
        $this->counterparties()->nameByIdentifier('company', '12345678', 'Ukázková dodávka s.r.o.');
        $this->links->refresh($demo);
        $this->links->refreshMany();
        $this->assertSame(['Ukázková dodávka s.r.o.', Counterparty::NAME_FROM_SYSTEM, null], $this->nameOf('company 12345678'), 'The name of the demo data is final, never a proposal.');
        $this->assertFalse($this->holderOf('company 12345678')->nameProposed());

        $proposed = $this->filed($this->invoice, ['supplier' => 'Úklidová firma Lesk s.r.o.', 'supplier_ico' => '52714069']);
        $this->links->refresh($proposed);
        $lesk = $this->holderOf('company 52714069');
        $this->assertSame($lesk->id, $this->counterparties()->nameByIdentifier('company', '52714069', 'Úklidová firma Lesk s.r.o.'));
        $this->assertSame(['Úklidová firma Lesk s.r.o.', Counterparty::NAME_FROM_SYSTEM, null], $this->nameOf('company 52714069'), 'The system naming confirms a proposal of the same name.');
        $this->assertSame([AuditLog::SUBJECT_COUNTERPARTY, $lesk->id, null], $this->lastEvent('counterparty.named'));
    }

    public function test_whoever_sees_a_proposal_confirms_it_as_the_person_s_name_and_the_audit_keeps_no_name(): void
    {
        $document = $this->filed($this->invoice, ['supplier' => self::JAVOR, 'supplier_ico' => '41862739']);
        $this->links->refresh($document);
        $javor = $this->holderOf('company 41862739');
        $invoices = $this->userOfTypes($this->invoice);
        $contracts = $this->userOfTypes($this->contract);

        $hidden = $this->refusal(fn () => $this->counterparties()->name($this->requestBy($contracts), $contracts, $javor, self::JAVOR));
        $this->assertSame(['not_found', 404], [$hidden->errorCode, $hidden->status], 'Only who sees the counterparty (listedFor) confirms it.');

        $confirmed = $this->counterparties()->name($this->requestBy($invoices), $invoices, $javor, "  Truhlářství   Javor s.r.o.\u{200B} ");
        $this->assertSame([self::JAVOR, Counterparty::NAME_FROM_PERSON, $invoices->id], [$confirmed->name, $confirmed->name_source, $confirmed->named_by]);
        $this->assertSame([self::JAVOR, Counterparty::NAME_FROM_PERSON, $invoices->id], $this->nameOf('company 41862739'), 'The same name confirms the proposal as the name of the person.');
        $this->assertSame([AuditLog::SUBJECT_COUNTERPARTY, $javor->id, $invoices->id], $this->lastEvent('counterparty.named'));
        $this->assertSame([[]], AuditEvent::query()->where('event', 'like', 'counterparty.%')->pluck('context')->all(), 'Only the event, with no context.');
        $this->assertStringNotContainsString('Javor', (string) json_encode(AuditEvent::query()->get()->map->context), 'The audit never keeps a name.');
        $detail = $this->counterparties()->detailFor($invoices, $javor->refresh());
        $this->assertSame([false, false, false], [$detail['name_proposed'], $detail['can_name'], $detail['can_rename']]);

        $this->assertSame([], $this->writesOf(fn () => $this->counterparties()->name($this->requestBy($this->admin), $this->admin, $javor, self::JAVOR)), 'Confirmed, the same name again changes nothing.');
        $renaming = $this->refusal(fn () => $this->counterparties()->name($this->requestBy($invoices), $invoices, $javor, 'Javor a syn'));
        $this->assertSame(['not_allowed', 403], [$renaming->errorCode, $renaming->status], 'A confirmed name is renamed only by the administrator.');
    }

    public function test_a_user_corrects_a_proposal_and_only_the_administrator_renames_the_corrected_name(): void
    {
        $document = $this->filed($this->invoice, ['supplier' => 'Truhlářství Javr s.r.o.', 'supplier_ico' => '41862739']);
        $this->links->refresh($document);
        $javor = $this->holderOf('company 41862739');
        $invoices = $this->userOfTypes($this->invoice);

        $this->counterparties()->name($this->requestBy($invoices), $invoices, $javor, self::JAVOR);
        $this->assertSame([self::JAVOR, Counterparty::NAME_FROM_PERSON, $invoices->id], $this->nameOf('company 41862739'), 'A user corrects a proposal like an unnamed counterparty.');
        $this->assertSame([AuditLog::SUBJECT_COUNTERPARTY, $javor->id, $invoices->id], $this->lastEvent('counterparty.named'));
        $this->assertSame(0, AuditEvent::query()->where('event', 'counterparty.renamed')->count(), 'Correcting a proposal is naming, not renaming.');

        $renaming = $this->refusal(fn () => $this->counterparties()->name($this->requestBy($invoices), $invoices, $javor, 'Javor a syn'));
        $this->assertSame(['not_allowed', 403], [$renaming->errorCode, $renaming->status]);
        $this->counterparties()->name($this->requestBy($this->admin), $this->admin, $javor, 'Javor a syn');
        $this->assertSame(['Javor a syn', Counterparty::NAME_FROM_PERSON, $this->admin->id], $this->nameOf('company 41862739'));
        $this->assertSame([AuditLog::SUBJECT_COUNTERPARTY, $javor->id, $this->admin->id], $this->lastEvent('counterparty.renamed'));
        $this->links->refresh($document);
        $this->assertSame(['Javor a syn', Counterparty::NAME_FROM_PERSON, $this->admin->id], $this->nameOf('company 41862739'));
    }

    public function test_the_administrator_confirming_or_correcting_a_proposal_names_it_and_never_renames_it(): void
    {
        $this->filed($this->invoice, ['supplier' => self::JAVOR, 'supplier_ico' => '41862739']);
        $this->filed($this->invoice, ['supplier' => 'Úklidová firma Lesk s.r.o.', 'supplier_ico' => '52714069']);
        $this->links->refreshMany();
        $javor = $this->holderOf('company 41862739');
        $lesk = $this->holderOf('company 52714069');
        $this->assertSame([true, true], [$javor->nameProposed(), $lesk->nameProposed()]);

        $this->counterparties()->name($this->requestBy($this->admin), $this->admin, $javor, self::JAVOR);
        $this->assertSame([self::JAVOR, Counterparty::NAME_FROM_PERSON, $this->admin->id], $this->nameOf('company 41862739'), 'The same name confirms the proposal.');
        $this->assertSame([AuditLog::SUBJECT_COUNTERPARTY, $javor->id, $this->admin->id], $this->lastEvent('counterparty.named'));

        $this->counterparties()->name($this->requestBy($this->admin), $this->admin, $lesk, 'Jiné s.r.o.');
        $this->assertSame(['Jiné s.r.o.', Counterparty::NAME_FROM_PERSON, $this->admin->id], $this->nameOf('company 52714069'), 'Another name corrects the proposal.');
        $this->assertSame([AuditLog::SUBJECT_COUNTERPARTY, $lesk->id, $this->admin->id], $this->lastEvent('counterparty.named'));
        $this->assertSame([2, 0], [AuditEvent::query()->where('event', 'counterparty.named')->count(), AuditEvent::query()->where('event', 'counterparty.renamed')->count()],
            'Confirming or correcting a proposal is naming, also by the administrator.');
    }

    /**
     * The name of the target and of the source before a merge (none, a proposal of a document, a person's, the
     * system's) and the name the target keeps, with where it comes from.
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function merges(): array
    {
        return [
            'unnamed target, proposed source' => ['none', 'document', 'Zdroj s.r.o.', 'document'],
            'unnamed target, named source' => ['none', 'person', 'Zdroj s.r.o.', 'person'],
            'proposed target, named source' => ['document', 'person', 'Zdroj s.r.o.', 'person'],
            'proposed target, source named by the system' => ['document', 'system', 'Zdroj s.r.o.', 'system'],
            'proposed target, proposed source' => ['document', 'document', 'Cíl s.r.o.', 'document'],
            'proposed target, unnamed source' => ['document', 'none', 'Cíl s.r.o.', 'document'],
            'named target, proposed source' => ['person', 'document', 'Cíl s.r.o.', 'person'],
            'named target, named source' => ['person', 'person', 'Cíl s.r.o.', 'person'],
            'target named by the system, named source' => ['system', 'person', 'Cíl s.r.o.', 'system'],
        ];
    }

    #[DataProvider('merges')]
    public function test_a_merge_prefers_a_final_name_and_keeps_the_proposal_of_the_target(string $target, string $source, string $name, string $from): void
    {
        $person = User::factory()->create();
        $make = function (string $state, string $written, string $name) use ($person): Counterparty {
            $document = $this->partyDocument($this->invoice, $person);
            $identifier = self::identifier($written);
            $this->counterparties()->sync([$document->id => [$identifier]], [], $state === 'document' ? [$document->id => [[...$identifier, 'name' => $name]]] : []);
            if ($state === 'person') {
                $this->counterparties()->name($this->requestBy($person), $person, $this->holderOf($written), $name);
            } elseif ($state === 'system') {
                $this->counterparties()->nameByIdentifier($identifier['kind'], $identifier['value'], $name);
            }

            return $this->holderOf($written);
        };
        $into = $make($target, 'company 41862739', 'Cíl s.r.o.');
        $merged = $make($source, 'vat GB318407265', 'Zdroj s.r.o.');
        $this->assertSame($target === 'none' ? null : $target, $into->name_source);
        $this->assertSame($source === 'none' ? null : $source, $merged->name_source);

        $this->counterparties()->merge($this->requestBy($this->admin), $this->admin, $merged, $into);

        $into->refresh();
        $this->assertSame([$name, $from, $from === 'person' ? $person->id : null], [$into->name, $into->name_source, $into->named_by]);
        $this->assertStringNotContainsString('s.r.o.', (string) json_encode(AuditEvent::query()->where('event', 'counterparty.merged')->sole()->context), 'The audit of the merge keeps counts only.');
    }

    public function test_our_company_never_gets_a_proposal(): void
    {
        $first = $this->filed($this->invoice, ['supplier_ico' => '41862739']);
        $this->links->refresh($first);
        $held = $this->holderOf('company 41862739');
        $this->counterparties()->addIdentifier($this->requestBy($this->admin), $this->admin, $held, 'vat', 'GB318407265');
        $this->ours('41862739', null);

        $english = $this->filed($this->english, ['supplier' => 'Harrowgate Joinery Ltd', 'supplier_vat_id' => 'GB318407265']);
        $this->links->refresh($english);
        $this->assertSame([$held->id => DocumentCounterparty::AUTO], $this->rowsOf($english), 'The VAT number of the counterparty still assigns it.');
        $this->assertSame([null, null, null], $this->nameOf('vat GB318407265'), 'A counterparty that holds an identifier of Naše firma (changed after it was made) gets no proposal.');

        $this->ours();
        $ours = $this->filed($this->invoice, ['customer' => 'Měřicí odběratel a.s.', 'customer_ico' => '87654321', 'supplier' => 'Měřicí odběratel a.s.', 'supplier_ico' => '87654321']);
        $this->links->refresh($ours);
        $this->assertSame([], $this->rowsOf($ours));
        $this->assertNull($this->holder('company 87654321'), 'Our own identifier makes no counterparty and so no proposal.');

        $this->noOurs();
        $unknown = $this->filed($this->invoice, ['supplier' => 'Elektro Rybník s.r.o.', 'supplier_ico' => '63195728']);
        $this->links->refresh($unknown);
        $this->assertNull($this->holder('company 63195728'), 'Without Naše firma nothing is assigned and nothing proposed.');
    }

    public function test_a_counterparty_with_only_a_proposal_goes_as_an_orphan_and_a_confirmed_one_stays(): void
    {
        $document = $this->filed($this->invoice, ['supplier' => self::JAVOR, 'supplier_ico' => '41862739']);
        $this->links->refresh($document);
        $proposed = $this->holderOf('company 41862739');

        $this->edit($document, ['supplier_ico' => '41862793']);
        $this->links->refresh($document);
        $this->assertNull(Counterparty::query()->find($proposed->id), 'A proposal keeps nothing: the counterparty without documents goes.');
        $this->assertSame([self::JAVOR, Counterparty::NAME_FROM_DOCUMENT, null], $this->nameOf('company 41862793'), 'The new counterparty of the document gets the proposal.');

        $confirmed = $this->holderOf('company 41862793');
        $this->counterparties()->name($this->requestBy($this->admin), $this->admin, $confirmed, self::JAVOR);
        $this->edit($document, ['supplier_ico' => '41862739']);
        $this->links->refresh($document);
        $this->assertSame([self::JAVOR, Counterparty::NAME_FROM_PERSON, $this->admin->id], [$confirmed->refresh()->name, $confirmed->name_source, $confirmed->named_by], 'A confirmed name keeps the counterparty without documents.');
        $this->assertSame([], $this->documentsOf($confirmed->id));
        $this->assertSame([self::JAVOR, Counterparty::NAME_FROM_DOCUMENT, null], $this->nameOf('company 41862739'));
    }

    public function test_restoring_the_automatic_counterparties_proposes_the_name_and_a_manual_choice_proposes_none(): void
    {
        $document = $this->filed($this->invoice, ['supplier_ico' => '41862739']);
        $other = $this->filed($this->contract, ['counterparty_ico' => '52714069']);
        $this->links->refresh($document);
        $this->links->refresh($other);
        $javor = $this->holderOf('company 41862739');
        $chosen = $this->holderOf('company 52714069');
        $this->links->chooseCounterparties($this->requestBy($this->admin), $this->admin, $document, [$chosen->id]);

        $this->edit($document, ['supplier' => self::JAVOR]);
        $this->links->refresh($document);
        $this->assertSame([$chosen->id => DocumentCounterparty::MANUAL], $this->rowsOf($document));
        $this->assertSame([[null, null], [null, null]], [[$javor->refresh()->name, $javor->name_source], [$chosen->refresh()->name, $chosen->name_source]], 'A manual choice is no automatic assignment: no proposal.');

        $this->assertSame(1, $this->links->restoreCounterparties($this->requestBy($this->admin), $document));
        $this->assertSame([$javor->id => DocumentCounterparty::AUTO], $this->rowsOf($document));
        $this->assertSame([self::JAVOR, Counterparty::NAME_FROM_DOCUMENT, null], $this->nameOf('company 41862739'), 'Back to the automatic assignment, the document proposes the name.');
    }

    public function test_a_switched_off_document_and_a_manual_choice_in_the_batch_propose_nothing_before_an_automatic_document(): void
    {
        $delivery = $this->partyType('Dodací list', false);
        $delivery->defineFields([['key' => 'number', 'name' => 'Číslo', 'data_type' => 'text', 'required' => false, 'options' => null],
            ['key' => 'supplier', 'name' => 'Dodavatel', 'data_type' => 'text', 'required' => false, 'options' => null],
            ['key' => 'supplier_ico', 'name' => 'IČO dodavatele', 'data_type' => 'text', 'required' => false, 'options' => null]]);
        $this->configureLinking($delivery);
        $other = $this->filed($this->contract, ['counterparty_ico' => '52714069']);
        $this->links->refresh($other);
        $chosen = $this->holderOf('company 52714069');

        $off = $this->filed($delivery, ['number' => 'DL-1', 'supplier' => 'Vypnutý typ s.r.o.', 'supplier_ico' => '41862739']);
        $manual = $this->filed($this->invoice, ['supplier' => 'Ruční výběr s.r.o.', 'supplier_ico' => '63195728']);
        $this->links->chooseCounterparties($this->requestBy($this->admin), $this->admin, $manual, [$chosen->id]);
        $automatic = $this->filed($this->invoice, ['supplier' => self::JAVOR, 'supplier_ico' => '41862739']);
        $alsoAutomatic = $this->filed($this->contract, ['counterparty' => 'Elektro Rybník s.r.o.', 'counterparty_ico' => '63195728']);
        $this->assertTrue($off->id < $manual->id && $manual->id < $automatic->id, 'Both come first by id, where the first proposal would win.');

        $this->links->refreshMany(documentIds: [$off->id, $manual->id, $automatic->id, $alsoAutomatic->id]);

        $javor = $this->holderOf('company 41862739');
        $rybnik = $this->holderOf('company 63195728');
        $this->assertSame(['company 41862739'], DB::table('document_identifiers')->where('document_id', $off->id)->get(['kind', 'value'])->map(fn ($row) => $row->kind.' '.$row->value)->all(),
            'The switched-off type takes part in linking (Propojení), so its identifiers are computed.');
        $this->assertSame([[], [$chosen->id => DocumentCounterparty::MANUAL], [$javor->id => DocumentCounterparty::AUTO], [$rybnik->id => DocumentCounterparty::AUTO]],
            [$this->rowsOf($off), $this->rowsOf($manual), $this->rowsOf($automatic), $this->rowsOf($alsoAutomatic)]);
        $this->assertSame([[self::JAVOR, Counterparty::NAME_FROM_DOCUMENT, null], ['Elektro Rybník s.r.o.', Counterparty::NAME_FROM_DOCUMENT, null]],
            [$this->nameOf('company 41862739'), $this->nameOf('company 63195728')], 'Neither a switched-off document nor one with a manual choice proposes a name for its own identifier.');
        $this->assertSame([null, null], [$chosen->refresh()->name, $chosen->name_source], 'Nor for the counterparty chosen by hand.');
    }

    public function test_a_name_edited_before_the_identifiers_are_recomputed_goes_only_to_the_counterparty_its_identifier_field_still_gives(): void
    {
        $document = $this->filed($this->invoice, ['invoice_number' => 'FV-3', 'supplier_ico' => '41862739']);
        $this->links->refresh($document);
        $alfa = $this->holderOf('company 41862739');

        $this->edit($document, ['supplier' => 'Beta s.r.o.', 'supplier_ico' => '52714069']);
        $this->links->recomputeChecks();
        $this->assertSame([$alfa->id => DocumentCounterparty::AUTO], $this->rowsOf($document), 'Until the queued recomputation the stored identifier still gives the old counterparty.');
        $this->assertSame([null, null, null], $this->nameOf('company 41862739'), 'The name next to the new value never goes to the counterparty of the old one.');
        $this->links->chooseCounterparties($this->requestBy($this->admin), $this->admin, $document, [$alfa->id]);
        $this->assertSame(1, $this->links->restoreCounterparties($this->requestBy($this->admin), $document));
        $this->assertSame([null, null, null], $this->nameOf('company 41862739'), 'Nor through Vrátit automatiku.');

        $this->links->refresh($document);
        $this->assertSame(['Beta s.r.o.', Counterparty::NAME_FROM_DOCUMENT, null], $this->nameOf('company 52714069'), 'Recomputed, the new identifier gets the name.');
        $this->assertNull(Counterparty::query()->find($alfa->id), 'The old counterparty without a name and documents goes.');

        $named = $this->filed($this->invoice, ['invoice_number' => 'FV-4', 'supplier_ico' => '63195728']);
        $this->links->refresh($named);
        $this->edit($named, ['supplier' => 'Elektro Rybník s.r.o.']);
        $this->links->recomputeChecks();
        $this->assertSame(['Elektro Rybník s.r.o.', Counterparty::NAME_FROM_DOCUMENT, null], $this->nameOf('company 63195728'), 'An identifier field that still gives the stored identifier proposes the edited name at once.');
        $this->assertSame(0, $this->counterpartyEvents());
    }
}
