<?php

namespace Database\Seeders;

use App\Documents\CompanyIdentifiers;
use App\Documents\Counterparties;
use App\Documents\MetadataSchema;
use App\Models\DocumentType;
use App\Models\Role;
use App\Models\User;
use App\Settings\AppSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Synthetic dataset for measuring the filters of the Dokumenty list of milestone 23 (scripts/filter-benchmark.sh). Only
 * for a throw-away test database. It is the dataset of the reports (20 000 documents over 18 months, 8 000 invoices in
 * three versions of the type, 5 000 approval steps) with what the filters read: the invoice fields supplier and vs
 * (text) in every version and payment (a choice) in version 3, amounts as JSON numbers, search_text, a contract type
 * whose due_date is text, Naše firma, 400 business partners through Counterparties::sync() for 70 % of the invoices, and
 * the users of the measurement: an administrator, R1 (only invoices, all of them) and R2 (only invoices, own ones and
 * those to approve).
 */
class FilterBenchmarkSeeder extends ReportBenchmarkSeeder
{
    public const PARTNERS = 400;

    public const ADMIN_EMAIL = 'filter.admin@example.test';

    public const R1_EMAIL = 'filter.r1@example.test';

    public const R1_ROLE = 'Jen faktury, všechny';

    public const R2_ROLE = 'Jen faktury, vlastní';

    public const CONTRACT_CODE = 'sml';

    /**
     * The first word of a supplier: each one is shared by 20 suppliers, so a word finds about 5 % of the invoices.
     */
    public const WORDS = ['Netkraj', 'Datavir', 'Alpako', 'Brodex', 'Cetris', 'Dalmat', 'Elvona', 'Fortan', 'Gravis', 'Hostal', 'Inkora', 'Jasmin', 'Kovona', 'Lumida', 'Mertex', 'Novaro', 'Ortex', 'Pragon', 'Ruvia', 'Stavmont'];

    private const SECOND_WORDS = ['Studio', 'Systems', 'Trade', 'Servis', 'Group', 'Logistik', 'Stavby', 'Energie', 'Media', 'Consulting', 'Technik', 'Partners', 'Invest', 'Market', 'Solutions', 'Holding', 'Design', 'Data', 'Print', 'Transport'];

    private const OUR_ICO = '87654321';

    private int $invoiceType = 0;

    public function run(): void
    {
        parent::run();
        $this->searchText();
        $this->contracts();
        $this->partners();
        $this->users();
    }

    /**
     * The supplier of invoice n (0 … 7 999) and the IČO of its business partner.
     *
     * @return array{name: string, ico: string}
     */
    public static function supplier(int $n): array
    {
        $index = ($n * 7919) % self::PARTNERS;

        return [
            'name' => self::WORDS[intdiv($index, count(self::SECOND_WORDS))].' '.self::SECOND_WORDS[$index % count(self::SECOND_WORDS)].' s.r.o.',
            'ico' => (string) (10000000 + $index),
        ];
    }

    protected function invoiceType(): int
    {
        $type = parent::invoiceType();
        DB::table('document_types')->where('id', $type)->update(['counterparties' => true]);
        $fields = [];
        foreach ([1, 2, 3] as $version) {
            $fields[] = ['document_type_id' => $type, 'version' => $version, 'name' => 'Dodavatel', 'key' => 'supplier', 'data_type' => 'text', 'required' => false, 'position' => 3, 'options' => null];
            $fields[] = ['document_type_id' => $type, 'version' => $version, 'name' => 'Variabilní symbol', 'key' => 'vs', 'data_type' => 'text', 'required' => false, 'position' => 4, 'options' => null];
        }
        $fields[] = ['document_type_id' => $type, 'version' => 3, 'name' => 'Úhrada', 'key' => 'payment', 'data_type' => 'select', 'required' => false, 'position' => 5, 'options' => (string) json_encode(['zaplaceno', 'nezaplaceno'])];
        DB::table('document_type_fields')->insert($fields);
        $this->invoiceType = $type;

        return $type;
    }

    /**
     * The invoice of the reports with the amount as a JSON number (as the API stores it, numeric:strict), the supplier,
     * a unique variable symbol and in version 3 the payment.
     *
     * @return array<string, mixed>
     */
    protected function invoiceRow(int $n, Carbon $today): array
    {
        $row = parent::invoiceRow($n, $today);
        $metadata = (array) json_decode((string) $row['metadata'], true);
        if (is_array($metadata['amount_due'] ?? null)) {
            $metadata['amount_due']['value'] = round((float) $metadata['amount_due']['value'], 2);
        }
        $supplier = self::supplier($n)['name'];
        $metadata['supplier'] = $supplier;
        $metadata['vs'] = sprintf('2026%05d', $n);
        if ($row['type_version'] === 3) {
            $metadata['payment'] = $n % 2 === 0 ? 'zaplaceno' : 'nezaplaceno';
        }

        return [...$row, 'name' => sprintf('Faktura %s %05d', $supplier, $n), 'metadata' => (string) json_encode($metadata, JSON_UNESCAPED_UNICODE)];
    }

    /**
     * search_text of the invoices through MetadataSchema::searchText, as DocumentCreator writes it.
     */
    private function searchText(): void
    {
        $type = DocumentType::query()->findOrFail($this->invoiceType);
        $schemas = [];
        DB::table('documents')->where('document_type_id', $this->invoiceType)->select(['id', 'type_version', 'metadata'])
            ->chunkById(500, function (Collection $rows) use ($type, &$schemas) {
                $cases = [];
                $bindings = [];
                $ids = [];
                foreach ($rows as $row) {
                    $version = (int) $row->type_version;
                    $schemas[$version] ??= new MetadataSchema($type->fieldsAtVersion($version)->get());
                    $cases[] = 'WHEN ? THEN ?';
                    array_push($bindings, (int) $row->id, $schemas[$version]->searchText((array) json_decode((string) $row->metadata, true)));
                    $ids[] = (int) $row->id;
                }
                DB::update('UPDATE documents SET search_text = CASE id '.implode(' ', $cases).' END WHERE id IN ('.implode(',', array_fill(0, count($ids), '?')).')', [...$bindings, ...$ids]);
            });
    }

    /**
     * One of the other types becomes a contract whose due_date is text (the same key, another data type).
     */
    private function contracts(): void
    {
        $type = DocumentType::query()->whereKeyNot($this->invoiceType)->orderBy('id')->firstOrFail();
        $type->forceFill(['name' => 'Smlouva', 'code' => self::CONTRACT_CODE])->save();
        DB::table('document_type_fields')->insert(['document_type_id' => $type->id, 'version' => $type->version, 'name' => 'Splatnost', 'key' => 'due_date', 'data_type' => 'text', 'required' => false, 'position' => 1]);
        DB::table('documents')->where('document_type_id', $type->id)->update(['metadata' => DB::raw("JSON_OBJECT('due_date', CONCAT('do 30 dnů od podpisu ', id))")]);
    }

    /**
     * Naše firma, then the business partners of 70 % of the invoices (blocks of 400 invoices, 14 of every 20), so all
     * 400 partners have documents.
     */
    private function partners(): void
    {
        app(AppSettings::class)->set(Request::create('/'), null, AppSettings::OUR_COMPANY, [['ico' => self::OUR_ICO, 'dic' => 'CZ'.self::OUR_ICO]]);
        $parties = [];
        foreach (DB::table('documents')->where('document_type_id', $this->invoiceType)->orderBy('id')->pluck('id')->values() as $n => $id) {
            if (intdiv($n, self::PARTNERS) % 10 < 7) {
                $parties[(int) $id] = [['kind' => CompanyIdentifiers::COMPANY, 'value' => self::supplier($n)['ico']]];
            }
        }
        foreach (array_chunk($parties, 500, true) as $batch) {
            app(Counterparties::class)->sync($batch);
        }
        DB::table('documents')->where('document_type_id', $this->invoiceType)->update(['counterparties_refreshed_at' => Carbon::now()]);
    }

    /**
     * The administrator, R1 (only invoices, all of them) and R2: the approver with the most steps gets the role with
     * only own documents and those to approve, so the list of R2 needs the EXISTS over the approval steps.
     */
    private function users(): void
    {
        User::factory()->admin()->create(['email' => self::ADMIN_EMAIL]);
        $all = Role::query()->create(['name' => self::R1_ROLE, 'name_key' => 'filter r1', 'all_types' => false, 'sees_all_documents' => true]);
        $own = Role::query()->create(['name' => self::R2_ROLE, 'name_key' => 'filter r2', 'all_types' => false, 'sees_all_documents' => false]);
        $all->documentTypes()->sync([$this->invoiceType]);
        $own->documentTypes()->sync([$this->invoiceType]);
        User::factory()->create(['email' => self::R1_EMAIL, 'role_id' => $all->id]);
        $approver = (int) DB::table('approval_step_approvers')->groupBy('user_id')->orderByRaw('COUNT(*) DESC')->orderBy('user_id')->value('user_id');
        DB::table('users')->where('id', $approver)->update(['role_id' => $own->id]);
    }
}
