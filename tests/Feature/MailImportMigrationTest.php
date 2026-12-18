<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * Milestone 30, part A (T2): down() of the one migration of the import from email removes both tables and the eight
 * columns, their keys and the index of inbox_items, and leaves the items of the watched folder as they were; up()
 * brings back the same schema. DDL commits, so the test runs on committed data.
 */
class MailImportMigrationTest extends TestCase
{
    use CommitsFulltextData;

    private const MIGRATION = 'database/migrations/2026_11_26_100000_create_mail_import_tables.php';

    private const REMOVAL = 'database/migrations/2026_11_28_120000_remove_microsoft_365_from_mail_accounts.php';

    private const MICROSOFT = 'database/migrations/2026_12_05_100000_add_microsoft_sign_in_to_mail_accounts.php';

    private const COLUMNS = ['source_kind', 'mail_account_id', 'mail_message_id', 'mail_from_address', 'mail_from_name', 'mail_forwarded_by', 'mail_subject', 'mail_date'];

    protected function tearDown(): void
    {
        if (! Schema::hasTable('mail_accounts')) {
            (require base_path(self::MIGRATION))->up();
            (require base_path(self::REMOVAL))->up();
            (require base_path(self::MICROSOFT))->up();
        }

        parent::tearDown();
    }

    /**
     * Columns in their order, indexes and foreign keys of inbox_items and of both new tables.
     *
     * @return array<string, mixed>
     */
    private static function schema(): array
    {
        $schema = [];
        foreach (['inbox_items', 'mail_accounts', 'mail_messages'] as $table) {
            $schema[$table] = [
                array_map(fn (array $column) => [$column['name'], $column['type'], $column['nullable'], $column['collation']], Schema::getColumns($table)),
                collect(Schema::getIndexes($table))->map(fn (array $index) => [$index['columns'], $index['unique']])->sortBy(fn (array $index) => implode(',', $index[0]))->values()->all(),
                collect(Schema::getForeignKeys($table))->map(fn (array $key) => [$key['columns'], $key['foreign_table'], strtolower((string) $key['on_delete'])])->sortBy(fn (array $key) => implode(',', $key[0]))->values()->all(),
            ];
        }

        return $schema;
    }

    public function test_down_removes_the_tables_and_columns_keeps_the_folder_items_and_up_brings_the_schema_back(): void
    {
        $before = self::schema();
        $user = User::factory()->create();
        $account = DB::table('mail_accounts')->insertGetId(['name' => 'Faktury', 'auth' => 'password', 'host' => 'imap.example.test', 'port' => 993, 'encryption' => 'ssl', 'username' => 'faktury@example.test', 'fetch_from' => '2026-11-19', 'created_by' => $user->id]);
        $item = ['status' => 'new', 'original_name' => 'faktura.pdf', 'source_name' => 'faktura.pdf', 'source_fingerprint' => str_repeat('a', 64), 'attempts' => 0];
        DB::table('inbox_items')->insert($item);
        DB::table('inbox_items')->insert(['status' => 'failed', 'original_name' => 'priloha.pdf', 'source_name' => 'mail:1/1/1/2', 'source_fingerprint' => str_repeat('b', 64), 'attempts' => 0, 'source_kind' => 'mail', 'mail_account_id' => $account]);

        (require base_path(self::MIGRATION))->down();

        $this->assertFalse(Schema::hasTable('mail_accounts'));
        $this->assertFalse(Schema::hasTable('mail_messages'));
        $this->assertSame([], array_values(array_intersect(self::COLUMNS, Schema::getColumnListing('inbox_items'))));
        $this->assertSame(
            ['assigned_by', 'assigned_to', 'converted_by', 'document_id', 'duplicate_of_item_id'],
            collect(Schema::getForeignKeys('inbox_items'))->map(fn (array $key) => implode(',', $key['columns']))->sort()->values()->all(),
        );
        $this->assertFalse(collect(Schema::getIndexes('inbox_items'))->contains(fn (array $index) => in_array('source_kind', $index['columns'], true)));
        $this->assertSame($item, (array) DB::table('inbox_items')->where('source_name', 'faktura.pdf')->first(array_keys($item)), 'The item of the watched folder stays as it was.');

        (require base_path(self::MIGRATION))->up();
        (require base_path(self::REMOVAL))->up();
        (require base_path(self::MICROSOFT))->up();

        $this->assertSame($before, self::schema());
    }
}
