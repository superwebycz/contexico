<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class Milestone6SchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_inbox_items_has_exactly_the_specified_columns(): void
    {
        $columns = Schema::getColumnListing('inbox_items');
        sort($columns);

        $this->assertSame([
            'archive_kind', 'archive_path', 'assigned_at', 'assigned_by', 'assigned_to', 'attempts', 'converted_at', 'converted_by', 'created_at',
            'document_id', 'duplicate_of_item_id', 'error_code', 'id', 'imported_at', 'mail_account_id', 'mail_date', 'mail_forwarded_by',
            'mail_from_address', 'mail_from_name', 'mail_message_id', 'mail_subject', 'mime_type', 'original_name', 'sha256', 'size_bytes',
            'source_fingerprint', 'source_kind', 'source_name', 'status', 'storage_key', 'thumbnail', 'updated_at', 'verified_at',
        ], $columns);
        $this->assertSame('varbinary', Schema::getColumnType('inbox_items', 'source_name'), 'Names on disk are kept byte for byte.');
    }

    public function test_column_nullability_follows_the_specification(): void
    {
        $nullable = collect(Schema::getColumns('inbox_items'))->mapWithKeys(fn (array $c) => [$c['name'] => $c['nullable']])->all();

        foreach (['archive_kind', 'archive_path', 'mime_type', 'size_bytes', 'sha256', 'storage_key', 'error_code', 'assigned_to', 'assigned_by', 'assigned_at', 'document_id', 'converted_by', 'converted_at', 'duplicate_of_item_id', 'imported_at', 'thumbnail', 'verified_at', 'mail_account_id', 'mail_message_id', 'mail_from_address', 'mail_from_name', 'mail_forwarded_by', 'mail_subject', 'mail_date'] as $column) {
            $this->assertTrue($nullable[$column], $column);
        }
        foreach (['status', 'original_name', 'source_name', 'source_fingerprint', 'source_kind', 'attempts'] as $column) {
            $this->assertFalse($nullable[$column], $column);
        }
    }

    public function test_required_indexes_and_foreign_keys_exist(): void
    {
        $indexed = collect(Schema::getIndexes('inbox_items'))->pluck('columns')->map(fn (array $columns) => implode(',', $columns))->all();

        foreach (['status', 'assigned_to', 'sha256', 'source_fingerprint', 'document_id', 'storage_key', 'verified_at,id'] as $column) {
            $this->assertContains($column, $indexed, $column);
        }

        $foreign = collect(Schema::getForeignKeys('inbox_items'))->mapWithKeys(fn (array $key) => [$key['columns'][0] => $key['foreign_table'].'/'.strtolower((string) $key['on_delete'])])->sortKeys()->all();
        $this->assertSame([
            'assigned_by' => 'users/restrict', 'assigned_to' => 'users/restrict', 'converted_by' => 'users/restrict',
            'document_id' => 'documents/restrict', 'duplicate_of_item_id' => 'inbox_items/restrict',
            'mail_account_id' => 'mail_accounts/restrict', 'mail_message_id' => 'mail_messages/restrict',
        ], $foreign);
    }

    public function test_users_with_items_cannot_be_deleted(): void
    {
        $user = User::factory()->create();
        DB::table('inbox_items')->insert(['status' => 'new', 'original_name' => 'a.pdf', 'source_name' => 'a.pdf', 'source_fingerprint' => str_repeat('a', 64), 'assigned_to' => $user->id, 'attempts' => 0]);

        $this->assertThrows(fn () => DB::table('users')->where('id', $user->id)->delete(), QueryException::class);
    }

    public function test_new_migrations_sort_after_milestone_5_and_run_no_import(): void
    {
        $migrations = array_map('basename', glob(database_path('migrations/*.php')) ?: []);
        sort($migrations);
        $inbox = array_values(array_filter($migrations, fn (string $name) => str_contains($name, 'inbox')));

        $this->assertNotEmpty($inbox);
        foreach ($inbox as $name) {
            $this->assertGreaterThan('2026_10_07_100000', substr($name, 0, 17), $name);
            $this->assertDoesNotMatchRegularExpression('/InboxScanner|InboxImporter|Artisan::call|->run\(/', (string) file_get_contents(database_path("migrations/$name")));
        }
        $this->assertSame(0, DB::table('inbox_items')->count());
    }
}
