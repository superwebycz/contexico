<?php

namespace Tests\Concerns;

use App\Models\Counterparty;
use App\Models\Currency;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentGroup;
use App\Models\DocumentType;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The verification set of milestone 26 (part 0 of the brief) in the test database, built through the helpers of the
 * earlier milestones: a role with only the type Faktura that sees only own documents, its two users and the
 * administrator; Faktura in four versions (1: a date, two numbers, an amount, a choice and three texts; 2: without the
 * text note; 3: amount_due a number → an amount and reference a date → a text; 4: the choice payment without card and
 * with cheque); Smlouva without the switch of business partners and Objednávka outside the role, a deactivated type and
 * department; a group with one type, a group with two types and a deleted group; business partners visible to the role,
 * hidden from it (only on the document of the colleague), deleted (the row deleted) and merged into the visible one;
 * the inactive currency DocumentFilterCases::INACTIVE_CURRENCY (active again when the test ends). Every document has
 * its business partners computed (counterparties_refreshed_at), so "without a business partner" can list it.
 */
trait BuildsDocumentFilterCases
{
    use BuildsCounterparties, BuildsLinks, BuildsListFilters;

    protected function buildDocumentFilterCases(): DocumentFilterCases
    {
        $this->ours();
        $department = Department::factory()->create(['name' => 'Účtárna']);
        $closedDepartment = Department::factory()->inactive()->create(['name' => 'Stará pobočka']);

        $invoice = DocumentType::factory()->create(['name' => 'Faktura', 'code' => 'faktura', 'counterparties' => true]);
        $invoice->defineFields(self::filterCaseInvoiceFields(1));
        foreach ([2, 3, 4] as $version) {
            $invoice->replaceFields(self::filterCaseInvoiceFields($version));
        }
        $invoice->refresh();
        $this->configureLinking($invoice, ownFields: ['reference'], words: ['faktura', 'faktury', 'faktuře', 'fakturu', 'invoice', 'invoices']);
        $contract = DocumentType::factory()->create(['name' => 'Smlouva', 'code' => 'smlouva', 'counterparties' => false]);
        $contract->defineFields([
            ['key' => 'contract_number', 'name' => 'Číslo smlouvy', 'data_type' => 'text', 'required' => false, 'options' => null],
            ['key' => 'signed_on', 'name' => 'Datum podpisu', 'data_type' => 'date', 'required' => false, 'options' => null],
            ['key' => 'contract_kind', 'name' => 'Druh smlouvy', 'data_type' => 'select', 'required' => false, 'options' => ['service', 'lease']],
        ]);
        $order = DocumentType::factory()->create(['name' => 'Objednávka', 'code' => 'objednavka', 'counterparties' => true]);
        $order->defineFields([['key' => 'order_number', 'name' => 'Číslo objednávky', 'data_type' => 'text', 'required' => false, 'options' => null]]);
        $archive = DocumentType::factory()->inactive()->create(['name' => 'Archiv faktur', 'code' => 'archiv_faktur', 'counterparties' => false]);
        $archive->defineFields([['key' => 'archive_number', 'name' => 'Archivní číslo', 'data_type' => 'text', 'required' => false, 'options' => null]]);

        $oneTypeGroup = $this->filterCaseGroup('Faktury', 1, $invoice);
        $twoTypeGroup = $this->filterCaseGroup('Smlouvy a objednávky', 2, $contract, $order);
        $deletedGroup = $this->filterCaseGroup('Zrušená skupina', 3);
        $deletedGroupId = $deletedGroup->id;
        $deletedGroup->delete();

        $invoiceRole = Role::query()->create(['name' => 'Účetní – jen faktury', 'name_key' => Role::key('Účetní – jen faktury'), 'all_types' => false, 'sees_all_documents' => false]);
        $invoiceRole->documentTypes()->sync([$invoice->id]);
        $admin = User::factory()->admin()->create(['name' => 'Správce Filtrů']);
        $accountant = User::factory()->create(['name' => 'Účetní Jana', 'role_id' => $invoiceRole->id]);
        $colleague = User::factory()->create(['name' => 'Účetní Petr', 'role_id' => $invoiceRole->id]);

        $current = ['due_date' => '2026-11-16', 'quantity' => 4, 'amount_due' => ['value' => 12500, 'currency' => 'CZK'], 'total' => ['value' => 15125, 'currency' => 'CZK'],
            'payment' => 'transfer', 'supplier' => 'Netkraj Studio s.r.o.', 'reference' => 'OBJ-17'];
        $documents = [
            'own-current' => $this->filterCaseDocument($invoice, $accountant, $department, 'Faktura Netkraj kancelářské židle', $current),
            'own-old-choice' => $this->filterCaseDocument($invoice, $accountant, $department, 'Faktura Netkraj toner', ['due_date' => '2026-10-05', 'quantity' => 2, 'amount_due' => 900,
                'total' => ['value' => 1089, 'currency' => 'CZK'], 'payment' => 'card', 'supplier' => 'Netkraj Studio s.r.o.', 'note' => 'urgentní', 'reference' => '2026-10-01'], 1),
            'own-closed-department' => $this->filterCaseDocument($invoice, $accountant, $closedDepartment, 'Faktura Datavir servis', ['supplier' => 'Datavir s.r.o.', 'payment' => 'cash']),
            'colleague' => $this->filterCaseDocument($invoice, $colleague, $department, 'Faktura Netkraj monitory', ['supplier' => 'Netkraj Studio s.r.o.', 'payment' => 'transfer']),
            'admin-invoice' => $this->filterCaseDocument($invoice, $admin, $department, 'Faktura Netkraj nábytek', ['supplier' => 'Netkraj Studio s.r.o.', 'payment' => 'cheque']),
            'admin-closed-department' => $this->filterCaseDocument($invoice, $admin, $closedDepartment, 'Faktura Datavir úklid', ['supplier' => 'Datavir s.r.o.']),
            'contract' => $this->filterCaseDocument($contract, $admin, $department, 'Smlouva Netkraj rámcová', ['contract_number' => 'SML-2026-0107', 'contract_kind' => 'service']),
            'order' => $this->filterCaseDocument($order, $admin, $department, 'Objednávka Netkraj židle', ['order_number' => 'OBJ-17']),
            'archive' => $this->filterCaseDocument($archive, $admin, $department, 'Archivní faktura Netkraj', ['archive_number' => 'A-1']),
        ];
        $this->ownNumber($documents['own-current'], DocumentFilterCases::OWN_NUMBER);

        $visible = $this->counterpartyOn($documents['own-current'], 'company 41862739');
        $hidden = $this->counterpartyOn($documents['colleague'], 'company 52714069');
        $merged = $this->counterpartyOn($documents['admin-invoice'], 'company 47290615');
        $deleted = $this->counterpartyOn($documents['admin-closed-department'], 'company 63195728');
        $this->counterparties()->merge($this->requestBy($admin), $admin, Counterparty::query()->findOrFail($merged), Counterparty::query()->findOrFail($visible));
        Counterparty::query()->findOrFail($hidden)->forceFill(['name' => DocumentFilterCases::HIDDEN_COUNTERPARTY_NAME, 'name_source' => Counterparty::NAME_FROM_PERSON, 'named_by' => $admin->id])->save();
        $mergedIntoHidden = Counterparty::query()->create(['name' => DocumentFilterCases::MERGED_INTO_HIDDEN_NAME, 'name_source' => Counterparty::NAME_FROM_PERSON, 'named_by' => $admin->id]);
        $this->counterparties()->merge($this->requestBy($admin), $admin, $mergedIntoHidden, Counterparty::query()->findOrFail($hidden));
        DB::table('counterparties')->where('id', $deleted)->delete();
        DB::table('documents')->whereIn('id', array_values(array_map(fn (Document $document) => $document->id, $documents)))->update(['counterparties_refreshed_at' => now()]);

        Currency::query()->whereKey(DocumentFilterCases::INACTIVE_CURRENCY)->update(['active' => false]);
        $this->beforeApplicationDestroyed(fn () => Currency::query()->whereKey(DocumentFilterCases::INACTIVE_CURRENCY)->where('active', false)->update(['active' => true]));

        return new DocumentFilterCases($admin, $accountant, $colleague, $invoiceRole, $department, $closedDepartment, $invoice, $contract, $order, $archive,
            $oneTypeGroup, $twoTypeGroup, $deletedGroupId, $visible, $hidden, $deleted, $merged, $mergedIntoHidden->id, $documents);
    }

    /**
     * The fields of Faktura in the version: 1 has a date, the numbers quantity and amount_due, the amount total, the
     * choice payment (transfer, cash, card) and the texts supplier, note and reference (a date in versions 1 and 2);
     * 2 drops note; 3 makes amount_due an amount and reference a text; 4 offers cheque instead of card.
     *
     * @return list<array{key: string, name: string, data_type: string, required: bool, options: list<string>|null}>
     */
    protected static function filterCaseInvoiceFields(int $version): array
    {
        $fields = [
            ['key' => 'due_date', 'name' => 'Datum splatnosti', 'data_type' => 'date', 'required' => false, 'options' => null],
            ['key' => 'quantity', 'name' => 'Množství', 'data_type' => 'number', 'required' => false, 'options' => null],
            ['key' => 'amount_due', 'name' => 'Celkem k úhradě', 'data_type' => $version >= 3 ? 'amount' : 'number', 'required' => false, 'options' => null],
            ['key' => 'total', 'name' => 'Částka celkem', 'data_type' => 'amount', 'required' => false, 'options' => null],
            ['key' => 'payment', 'name' => 'Způsob úhrady', 'data_type' => 'select', 'required' => false, 'options' => $version >= 4 ? ['transfer', 'cash', 'cheque'] : ['transfer', 'cash', 'card']],
            ['key' => 'supplier', 'name' => 'Dodavatel', 'data_type' => 'text', 'required' => false, 'options' => null],
            ['key' => 'note', 'name' => 'Poznámka', 'data_type' => 'text', 'required' => false, 'options' => null],
            ['key' => 'reference', 'name' => 'Reference', 'data_type' => $version >= 3 ? 'text' : 'date', 'required' => false, 'options' => null],
        ];

        return $version >= 2 ? array_values(array_filter($fields, fn (array $field) => $field['key'] !== 'note')) : $fields;
    }

    /**
     * A document of the type in the version (the current one when null) in the department.
     *
     * @param  array<string, mixed>  $metadata
     */
    private function filterCaseDocument(DocumentType $type, User $owner, Department $department, string $name, array $metadata, ?int $version = null): Document
    {
        $document = $this->filterDocument($type, $owner, $metadata, $version, $name);
        $document->forceFill(['department_id' => $department->id])->save();

        return $document;
    }

    /**
     * The criteria as the array cast of Eloquent stores them in a column: json_encode without flags, so every character
     * outside ASCII is a \uXXXX escape (one outside the basic plane two of them).
     *
     * @param  array<string, mixed>  $criteria
     */
    protected static function filterCaseStored(array $criteria): string
    {
        $model = self::filterCaseModel();
        $model->setAttribute('criteria', $criteria);
        $stored = $model->getAttributes()['criteria'] ?? null;

        return is_string($stored) ? $stored : throw new LogicException('The array cast stored no text.');
    }

    /**
     * The criteria as the array cast of Eloquent reads them back from the stored text.
     *
     * @return array<array-key, mixed>
     */
    protected static function filterCaseRead(string $stored): array
    {
        $model = self::filterCaseModel();
        $model->setRawAttributes(['criteria' => $stored]);

        return (array) $model->getAttribute('criteria');
    }

    /**
     * A model without a table whose attribute criteria has the array cast.
     */
    private static function filterCaseModel(): Model
    {
        return new class extends Model
        {
            /**
             * @return array<string, string>
             */
            protected function casts(): array
            {
                return ['criteria' => 'array'];
            }
        };
    }

    /**
     * A group of the menu with the types, at the position.
     */
    private function filterCaseGroup(string $name, int $order, DocumentType ...$types): DocumentGroup
    {
        $group = DocumentGroup::query()->create(['name' => $name, 'name_key' => Role::key($name), 'sort_order' => $order]);
        foreach ($types as $type) {
            $type->forceFill(['group_id' => $group->id])->save();
        }

        return $group;
    }
}
