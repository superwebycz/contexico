<?php

namespace Tests\Feature;

use App\Documents\DocumentLinks;
use App\Models\DocumentIdentifier;
use App\Models\User;
use App\Settings\AppSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsLinks;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * The migration of milestone 19, part B3 (the remembered names and the column of the identifiers a name gave) comes and
 * goes: going, it takes the identifiers the names gave with it, so none stays behind as an ordinary identifier, and
 * leaves those of labels, fields and names of documents as they were; it repeats safely with the same schema. DDL
 * commits, so the test runs without the RefreshDatabase transaction and puts the tables back whatever happens.
 */
class RememberedNamesMigrationTest extends TestCase
{
    use BuildsLinks, CommitsFulltextData;

    private const MIGRATION = 'database/migrations/2026_11_08_100000_create_remembered_names_table.php';

    /**
     * Milestone 22, part A2: the column of the counterparty of a name, added by a migration of its own that repeats
     * safely. The table comes back from MIGRATION without it, and DDL is never rolled back, so the rest of the suite
     * would miss the column, its key and its index.
     */
    private const COUNTERPARTY = 'database/migrations/2026_11_12_100100_add_counterparty_id_to_remembered_names_table.php';

    protected function tearDown(): void
    {
        (require base_path(self::MIGRATION))->up();
        (require base_path(self::COUNTERPARTY))->up();

        parent::tearDown();
    }

    /**
     * @return array<string, mixed>
     */
    private static function schema(): array
    {
        $schema = [];
        foreach (['remembered_names', 'document_identifiers'] as $table) {
            $schema[$table] = [
                array_map(fn (array $column) => [$column['name'], $column['type'], $column['nullable']], Schema::getColumns($table)),
                collect(Schema::getForeignKeys($table))->map(fn (array $key) => [$key['columns'], $key['foreign_table'], strtolower((string) $key['on_delete'])])->sortBy(fn (array $key) => implode(',', $key[0]))->values()->all(),
                collect(Schema::getIndexes($table))->map(fn (array $index) => [$index['columns'], $index['unique']])->sortBy(fn (array $index) => implode(',', $index[0]).($index[1] ? '!' : ''))->values()->all(),
            ];
        }

        return $schema;
    }

    public function test_the_names_come_and_go_with_the_identifiers_they_gave_and_the_others_stay(): void
    {
        $admin = User::factory()->admin()->create();
        $invoice = $this->linkType('Faktura', 'fa');
        $this->configureLinking($invoice, ownLabels: ['Číslo faktury']);
        app(AppSettings::class)->set(Request::create('/'), $admin, AppSettings::OUR_COMPANY, [['ico' => '87654321', 'dic' => null]]);
        Queue::fake();
        Sanctum::actingAs($admin);
        $this->postJson('/api/admin/remembered-names', ['name' => 'Lambda Facility', 'ico' => '49261735'])->assertCreated();
        foreach ([
            ['Faktura jen se jménem', "Faktura\nOdběratel: Měřicí odběratel a.s., IČO: 87654321\nDodavatel: Lambda Facility s.r.o.\n"],
            ['Faktura se štítkem', "Faktura\nOdběratel: Měřicí odběratel a.s., IČO: 87654321\nDodavatel: Beta Servis s.r.o., IČO: 11223344, DIČ: CZ11223344\n"],
        ] as [$name, $text]) {
            $document = $this->linkDocument($admin, $invoice, $name);
            $this->indexedFile($document, $text);
            app(DocumentLinks::class)->refresh($document);
        }
        $rows = fn () => DB::table('document_identifiers')->orderBy('id')->get(['document_id', 'kind', 'value', 'source', 'document_file_id'])->map(fn ($row) => (array) $row)->all();
        $before = $rows();
        $this->assertSame(1, DB::table('document_identifiers')->where('source', DocumentIdentifier::FROM_REMEMBERED)->count(), 'The name gave its identifier.');
        $others = array_values(array_filter($before, fn (array $row) => $row['source'] !== DocumentIdentifier::FROM_REMEMBERED));
        $this->assertCount(4, $others, 'Our IČO in both, the IČO and the DIČ of the label.');
        $schema = self::schema();

        (require base_path(self::MIGRATION))->down();
        $this->assertFalse(Schema::hasTable('remembered_names'));
        $this->assertFalse(Schema::hasColumn('document_identifiers', 'remembered_name_id'));
        $this->assertSame($others, $rows(), 'The identifiers the name gave go with it, the others stay as they were.');

        (require base_path(self::MIGRATION))->up();
        (require base_path(self::MIGRATION))->up();
        $this->assertFalse(Schema::hasColumn('remembered_names', 'counterparty_id'), 'The table of milestone 19 comes back without the column of milestone 22.');
        (require base_path(self::COUNTERPARTY))->up();
        (require base_path(self::COUNTERPARTY))->up();
        $this->assertSame($schema, self::schema(), 'The same columns, keys and indexes, also when run twice.');
        $this->assertSame($others, $rows());
    }
}
