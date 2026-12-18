<?php

namespace Tests\Feature;

use App\Models\Counterparty;
use App\Models\CounterpartyIdentifier;
use App\Models\DocumentCounterparty;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\BuildsLinks;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * The two migrations of milestone 22, part A2 (the counterparties with their identifiers and documents, the switch
 * Protistrany of a type, and the counterparty of a remembered name) and the one of part A3b (where the name of a
 * counterparty comes from) come and go without touching documents, their identifiers, types or remembered names, assign
 * no counterparty, and repeat safely with the same schema. The switch
 * of an existing type follows the frozen rule of the migration once, when the column comes. The column of the names
 * goes first, because its key would keep the table of counterparties. DDL commits, so the test runs without the
 * RefreshDatabase transaction and puts the tables back whatever happens.
 */
class CounterpartiesMigrationTest extends TestCase
{
    use BuildsLinks, CommitsFulltextData;

    private const TABLES = 'database/migrations/2026_11_12_100000_create_counterparties_tables.php';

    private const NAMES = 'database/migrations/2026_11_12_100100_add_counterparty_id_to_remembered_names_table.php';

    private const SOURCE = 'database/migrations/2026_11_13_100000_add_name_source_to_counterparties_table.php';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    protected function tearDown(): void
    {
        (require base_path(self::TABLES))->up();
        (require base_path(self::NAMES))->up();
        (require base_path(self::SOURCE))->up();

        parent::tearDown();
    }

    private function rollBack(): void
    {
        (require base_path(self::SOURCE))->down();
        (require base_path(self::NAMES))->down();
        (require base_path(self::TABLES))->down();
    }

    private function migrate(): void
    {
        (require base_path(self::TABLES))->up();
        (require base_path(self::NAMES))->up();
        (require base_path(self::SOURCE))->up();
    }

    /**
     * @return array<string, mixed>
     */
    private static function schema(): array
    {
        $schema = [];
        foreach (['counterparties', 'counterparty_identifiers', 'document_counterparties', 'remembered_names', 'documents', 'document_types'] as $table) {
            $schema[$table] = [
                array_map(fn (array $column) => [$column['name'], $column['type'], $column['nullable'], $column['default']], Schema::getColumns($table)),
                collect(Schema::getForeignKeys($table))->map(fn (array $key) => [$key['columns'], $key['foreign_table'], strtolower((string) $key['on_delete'])])->sortBy(fn (array $key) => implode(',', $key[0]))->values()->all(),
                collect(Schema::getIndexes($table))->map(fn (array $index) => [$index['columns'], $index['unique'], $index['type']])->sortBy(fn (array $index) => implode(',', $index[0]).($index[1] ? '!' : '').$index[2])->values()->all(),
            ];
        }

        return $schema;
    }

    /**
     * @param  list<array{int, string, string, string}>  $fields  version, key, name, data type
     */
    private static function typeWith(string $name, int $version = 1, array $fields = []): int
    {
        $type = DocumentType::factory()->create(['name' => $name, 'version' => $version]);
        foreach ($fields as $position => [$at, $key, $label, $dataType]) {
            DB::table('document_type_fields')->insert(['document_type_id' => $type->id, 'version' => $at, 'name' => $label, 'key' => $key, 'data_type' => $dataType, 'required' => false, 'position' => $position, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $type->id;
    }

    public function test_the_tables_and_columns_come_and_go_and_documents_identifiers_types_and_names_stay(): void
    {
        $admin = User::factory()->admin()->create();
        $type = DocumentType::factory()->create(['name' => 'Faktura']);
        $document = $this->linkDocument($admin, $type, 'Faktura FV-1');
        DB::table('document_identifiers')->insert(['document_id' => $document->id, 'kind' => 'company', 'value' => '12345678', 'source' => 'field', 'source_key' => 'supplier_ico', 'created_at' => now()]);
        $counterparty = Counterparty::query()->create(['name' => 'Alfa s.r.o.', 'named_by' => $admin->id]);
        $counterparty->counterpartyIdentifiers()->create(['kind' => 'company', 'value' => '12345678']);
        $counterparty->counterpartyIdentifiers()->create(['kind' => 'vat', 'value' => 'CZ12345678', 'added_by' => $admin->id]);
        $merged = Counterparty::query()->create(['merged_into_id' => $counterparty->id, 'merged_by' => $admin->id, 'merged_at' => now()]);
        $counterparty->documentRows()->create(['document_id' => $document->id, 'source' => DocumentCounterparty::MANUAL, 'set_by' => $admin->id]);
        DB::table('remembered_names')->insert(['name' => 'Alfa', 'folded' => 'alfa', 'ico' => '12345678', 'counterparty_id' => $counterparty->id, 'approved_by' => $admin->id, 'approved_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('documents')->update(['counterparties_refreshed_at' => now()]);
        DB::table('document_types')->update(['counterparties' => true]);

        $this->assertSame(['company 12345678', 'vat CZ12345678'], $counterparty->counterpartyIdentifiers->map(fn (CounterpartyIdentifier $identifier) => $identifier->kind.' '.$identifier->value)->all());
        $this->assertSame([null, $admin->id], $counterparty->counterpartyIdentifiers->map(fn (CounterpartyIdentifier $identifier) => $identifier->added_by)->all(), 'From a document, added by a person.');
        $this->assertSame($counterparty->id, $merged->mergedInto?->id);
        $this->assertNull($counterparty->mergedInto);
        $this->assertSame([[$document->id, DocumentCounterparty::MANUAL, $admin->id]], $counterparty->documentRows->map(fn (DocumentCounterparty $row) => [$row->document_id, $row->source, $row->set_by])->all());
        $this->assertSame('Alfa s.r.o.', DocumentCounterparty::query()->sole()->counterparty->name);
        $this->assertSame($counterparty->id, CounterpartyIdentifier::query()->where('kind', 'vat')->sole()->counterparty->id);
        $this->assertTrue($merged->fresh()?->merged_at?->isToday());

        $kept = fn () => [
            DB::table('documents')->orderBy('id')->get(['id', 'name', 'status', 'updated_at'])->map(fn ($row) => (array) $row)->all(),
            DB::table('document_identifiers')->orderBy('id')->get(['document_id', 'kind', 'value', 'source'])->map(fn ($row) => (array) $row)->all(),
            DB::table('document_types')->orderBy('id')->get(['id', 'version', 'updated_at'])->map(fn ($row) => (array) $row)->all(),
            DB::table('remembered_names')->orderBy('id')->get(['id', 'name', 'ico', 'approved_at'])->map(fn ($row) => (array) $row)->all(),
        ];
        $before = $kept();
        $schema = self::schema();

        $this->rollBack();
        foreach (['counterparties', 'counterparty_identifiers', 'document_counterparties'] as $table) {
            $this->assertFalse(Schema::hasTable($table), "$table goes.");
        }
        $this->assertFalse(Schema::hasColumn('documents', 'counterparties_refreshed_at'));
        $this->assertFalse(Schema::hasColumn('document_types', 'counterparties'));
        $this->assertFalse(Schema::hasColumn('remembered_names', 'counterparty_id'));
        $this->assertSame($before, $kept(), 'Documents, their identifiers, types and remembered names stay as they were.');

        $this->migrate();
        $this->migrate();
        $this->assertSame($schema, self::schema(), 'The same columns, keys and indexes, also when run twice.');
        $this->assertSame($before, $kept());
        $this->assertSame([0, 0, 0], [DB::table('counterparties')->count(), DB::table('counterparty_identifiers')->count(), DB::table('document_counterparties')->count()], 'The migration assigns no counterparty, also to a document with an identifier.');
        $this->assertSame([null], DB::table('documents')->pluck('counterparties_refreshed_at')->unique()->values()->all(), 'Every document waits for its first recomputation.');
        $this->assertSame([null], DB::table('remembered_names')->pluck('counterparty_id')->all());
        $this->assertSame([false], DocumentType::query()->pluck('counterparties')->all(), 'A type without linking or an identifier field gets the switch off.');
    }

    public function test_the_switch_is_on_for_types_with_linking_a_link_target_or_an_identifier_field_of_their_version(): void
    {
        $types = [
            'IČO field' => self::typeWith('IČO field', fields: [[1, 'supplier_ico', 'IČO dodavatele', 'text']]),
            'EIN named field' => self::typeWith('EIN named field', fields: [[1, 'supplier_tax_number', 'EIN dodavatele', 'text']]),
            'ein keyed field' => self::typeWith('ein keyed field', fields: [[1, 'supplier_ein', 'Dodavatel', 'text']]),
            'ABN named field' => self::typeWith('ABN named field', fields: [[1, 'supplier_number', 'Supplier ABN', 'text']]),
            'Company No field' => self::typeWith('Company No field', fields: [[1, 'registration', 'Company No', 'text']]),
            'USt-IdNr. field' => self::typeWith('USt-IdNr. field', fields: [[1, 'ust', 'USt-IdNr.', 'text']]),
            'Tax ID field' => self::typeWith('Tax ID field', fields: [[1, 'tax', 'Tax ID', 'text']]),
            'field of the current version' => self::typeWith('field of the current version', 2, [[1, 'note', 'Poznámka', 'text'], [2, 'dic', 'DIČ', 'text']]),
            'field of an older version only' => self::typeWith('field of an older version only', 2, [[1, 'ico', 'IČO', 'text'], [2, 'note', 'Poznámka', 'text']]),
            'identifier key of an amount' => self::typeWith('identifier key of an amount', fields: [[1, 'amount_vat', 'DPH', 'amount']]),
            'German Ein-/Ausgang' => self::typeWith('German Ein-/Ausgang', fields: [[1, 'eingang', 'Ein-/Ausgangsnummer', 'text']]),
            'lower-case ein' => self::typeWith('lower-case ein', fields: [[1, 'feld', 'ein Feld', 'text']]),
            'ordinary fields' => self::typeWith('ordinary fields', fields: [[1, 'number', 'Číslo', 'text'], [1, 'note', 'Poznámka', 'text']]),
            'linking' => self::typeWith('linking', fields: [[1, 'number', 'Číslo', 'text']]),
            'link target' => self::typeWith('link target'),
            'neither' => self::typeWith('neither'),
        ];
        $this->configureLinking(DocumentType::query()->findOrFail($types['linking']), [$types['link target'] => ['labels' => ['Číslo objednávky']]]);
        $versions = fn () => DB::table('document_types')->orderBy('id')->get(['id', 'version', 'updated_at'])->map(fn ($row) => (array) $row)->all();
        $before = $versions();
        $switches = fn () => array_map(fn (int $id) => (int) DB::table('document_types')->where('id', $id)->value('counterparties') === 1, $types);

        $this->rollBack();
        $this->migrate();

        $this->assertSame([
            'IČO field' => true,
            'EIN named field' => true,
            'ein keyed field' => true,
            'ABN named field' => true,
            'Company No field' => true,
            'USt-IdNr. field' => true,
            'Tax ID field' => true,
            'field of the current version' => true,
            'field of an older version only' => false,
            'identifier key of an amount' => false,
            'German Ein-/Ausgang' => false,
            'lower-case ein' => false,
            'ordinary fields' => false,
            'linking' => true,
            'link target' => true,
            'neither' => false,
        ], $switches());
        $this->assertSame($before, $versions(), 'No type got a new version or another update time.');

        DB::table('document_types')->where('id', $types['IČO field'])->update(['counterparties' => false]);
        DB::table('document_types')->where('id', $types['neither'])->update(['counterparties' => true]);
        $this->migrate();
        $this->assertSame([false, true], [$switches()['IČO field'], $switches()['neither']], 'Run again, the migration keeps what an administrator switched.');
    }

    public function test_the_source_of_a_name_comes_and_goes_and_a_name_stored_before_is_a_person_s_or_the_system_s(): void
    {
        $admin = User::factory()->admin()->create();
        $person = Counterparty::query()->create(['name' => 'Alfa s.r.o.', 'named_by' => $admin->id]);
        $system = Counterparty::query()->create(['name' => 'Ukázková dodávka s.r.o.']);
        $unnamed = Counterparty::query()->create();
        DB::table('counterparties')->update(['updated_at' => '2026-11-01 10:00:00']);
        $rows = fn () => DB::table('counterparties')->orderBy('id')->get(['id', 'name', 'named_by', 'updated_at'])->map(fn ($row) => (array) $row)->all();
        $sources = fn () => DB::table('counterparties')->orderBy('id')->pluck('name_source', 'id')->all();
        $before = $rows();
        $schema = self::schema();

        (require base_path(self::SOURCE))->down();
        (require base_path(self::SOURCE))->down();
        $this->assertFalse(Schema::hasColumn('counterparties', 'name_source'));
        $this->assertSame($before, $rows(), 'The names stay without their source.');

        (require base_path(self::SOURCE))->up();
        $this->assertSame([$person->id => 'person', $system->id => 'system', $unnamed->id => null], $sources(), 'A name with who gave it is a person\'s, without the system\'s; no name, no source.');
        $this->assertSame($before, $rows(), 'Names, who gave them and the update time stay.');
        $this->assertSame($schema, self::schema());

        DB::table('counterparties')->where('id', $unnamed->id)->update(['name' => 'Beta s.r.o.', 'name_source' => 'document']);
        DB::table('counterparties')->where('id', $person->id)->update(['name_source' => 'system']);
        (require base_path(self::SOURCE))->up();
        $this->assertSame([$person->id => 'system', $system->id => 'system', $unnamed->id => 'document'], $sources(), 'Run again, the migration keeps every source stored.');
        $this->assertSame($schema, self::schema());
    }

    public function test_rows_go_with_their_document_or_counterparty_and_names_merges_and_accounts_stay(): void
    {
        $admin = User::factory()->admin()->create();
        $person = User::factory()->create();
        $type = DocumentType::factory()->create(['name' => 'Faktura']);
        $first = $this->linkDocument($admin, $type, 'Faktura FV-1');
        $second = $this->linkDocument($admin, $type, 'Faktura FV-2');
        $alfa = Counterparty::query()->create(['name' => 'Alfa s.r.o.', 'named_by' => $person->id]);
        $alfa->counterpartyIdentifiers()->create(['kind' => 'company', 'value' => '12345678', 'added_by' => $person->id]);
        $merged = Counterparty::query()->create(['merged_into_id' => $alfa->id, 'merged_by' => $person->id, 'merged_at' => now()]);
        $alfa->documentRows()->create(['document_id' => $first->id, 'source' => DocumentCounterparty::AUTO]);
        $alfa->documentRows()->create(['document_id' => $second->id, 'source' => DocumentCounterparty::MANUAL, 'set_by' => $person->id]);
        DB::table('remembered_names')->insert(['name' => 'Alfa', 'folded' => 'alfa', 'ico' => '12345678', 'counterparty_id' => $alfa->id, 'created_at' => now(), 'updated_at' => now()]);

        DB::table('documents')->where('id', $first->id)->delete();
        $this->assertSame([$second->id], DocumentCounterparty::query()->pluck('document_id')->all(), 'The rows of a document go with it.');

        DB::table('users')->where('id', $person->id)->delete();
        $this->assertSame([null, null, null, null], [$alfa->fresh()?->named_by, $merged->fresh()?->merged_by, CounterpartyIdentifier::query()->value('added_by'), DocumentCounterparty::query()->value('set_by')], 'Who named, merged, added or chose goes with the account.');
        $this->assertSame([$alfa->id, $merged->id], Counterparty::query()->orderBy('id')->pluck('id')->all(), 'The counterparties stay.');

        DB::table('counterparties')->where('id', $alfa->id)->delete();
        $this->assertSame([0, 0], [CounterpartyIdentifier::query()->count(), DocumentCounterparty::query()->count()], 'The identifiers and rows of a counterparty go with it.');
        $this->assertNull($merged->fresh()?->merged_into_id, 'A counterparty merged into it stays.');
        $this->assertSame([['Alfa', null]], DB::table('remembered_names')->get(['name', 'counterparty_id'])->map(fn ($row) => [$row->name, $row->counterparty_id])->all(), 'A remembered name is a rule of its own and stays.');
    }
}
