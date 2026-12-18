<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\BuildsDocuments;
use Tests\TestCase;

class Milestone3SchemaTest extends TestCase
{
    use BuildsDocuments, RefreshDatabase;

    /**
     * @return list<string>
     */
    private function columns(string $table): array
    {
        $columns = Schema::getColumnListing($table);
        sort($columns);

        return $columns;
    }

    /**
     * @return array<string, string>
     */
    private function foreignKeys(string $table): array
    {
        return collect(Schema::getForeignKeys($table))->mapWithKeys(fn (array $fk) => [implode(',', $fk['columns']) => $fk['foreign_table']])->sortKeys()->all();
    }

    /**
     * @return list<list<string>>
     */
    private function indexedColumns(string $table, bool $uniqueOnly = false): array
    {
        $columns = [];

        foreach (Schema::getIndexes($table) as $index) {
            if (! $uniqueOnly || $index['unique']) {
                $columns[] = $index['columns'];
            }
        }

        return $columns;
    }

    public function test_documents_table_has_exactly_expected_columns(): void
    {
        $this->assertSame(['counterparties_refreshed_at', 'created_at', 'created_by', 'created_via_client_id', 'department_id', 'document_type_id', 'id', 'identifiers_refreshed_at', 'links_refreshed_at', 'metadata', 'name', 'search_text', 'status', 'summary', 'type_version', 'updated_at'], $this->columns('documents'));
    }

    public function test_document_files_table_has_exactly_expected_columns(): void
    {
        $this->assertSame(['created_at', 'document_id', 'id', 'mime_type', 'original_name', 'removed_at', 'sha256', 'size', 'storage_key', 'thumbnail', 'updated_at', 'uploaded_by', 'verified_at'], $this->columns('document_files'));
    }

    public function test_audit_events_table_has_exactly_expected_columns_without_updated_at(): void
    {
        $this->assertSame(['actor_id', 'client_id', 'context', 'created_at', 'event', 'id', 'ip_address', 'subject_id', 'subject_type'], $this->columns('audit_events'));
    }

    public function test_documents_have_the_required_indexes(): void
    {
        $indexes = $this->indexedColumns('documents');

        foreach ([['created_by'], ['document_type_id'], ['department_id'], ['status'], ['created_at']] as $columns) {
            $this->assertContains($columns, $indexes, implode(',', $columns).' must be indexed');
        }
        $this->assertNotContains(['metadata'], $indexes);
    }

    public function test_file_storage_key_is_unique_and_files_and_audit_are_indexed(): void
    {
        $this->assertContains(['storage_key'], $this->indexedColumns('document_files', true));
        $this->assertContains(['document_id'], $this->indexedColumns('document_files'));
        $this->assertContains(['subject_type', 'subject_id'], $this->indexedColumns('audit_events'));
        $this->assertContains(['event'], $this->indexedColumns('audit_events'));
    }

    public function test_foreign_keys(): void
    {
        $this->assertSame(['created_by' => 'users', 'created_via_client_id' => 'api_clients', 'department_id' => 'departments', 'document_type_id' => 'document_types'], $this->foreignKeys('documents'));
        $this->assertSame(['document_id' => 'documents', 'uploaded_by' => 'users'], $this->foreignKeys('document_files'));
        $this->assertSame(['actor_id' => 'users', 'client_id' => 'api_clients'], $this->foreignKeys('audit_events'));
    }

    public function test_defaults_status_is_draft_and_removed_at_is_null(): void
    {
        $user = User::factory()->create();
        $type = DocumentType::factory()->create();
        $department = Department::factory()->create();

        $id = DB::table('documents')->insertGetId(['document_type_id' => $type->id, 'type_version' => 1, 'department_id' => $department->id, 'name' => 'D', 'metadata' => '{}', 'created_by' => $user->id]);
        $fileId = DB::table('document_files')->insertGetId(['document_id' => $id, 'original_name' => 'a.pdf', 'storage_key' => 'k', 'sha256' => str_repeat('a', 64), 'size' => 1, 'mime_type' => 'application/pdf', 'uploaded_by' => $user->id]);
        $eventId = DB::table('audit_events')->insertGetId(['event' => 'document.created', 'subject_type' => 'document', 'subject_id' => $id, 'context' => '{}']);

        $this->assertSame('draft', DB::table('documents')->where('id', $id)->value('status'));
        $this->assertNull(DB::table('document_files')->where('id', $fileId)->value('removed_at'));
        $this->assertNotNull(DB::table('audit_events')->where('id', $eventId)->value('created_at'));
        $this->assertNull(DB::table('audit_events')->where('id', $eventId)->value('actor_id'));
    }

    public function test_document_cannot_reference_missing_type_department_or_user(): void
    {
        $user = User::factory()->create();
        $type = DocumentType::factory()->create();
        $department = Department::factory()->create();
        $row = ['document_type_id' => $type->id, 'type_version' => 1, 'department_id' => $department->id, 'name' => 'D', 'metadata' => '{}', 'created_by' => $user->id];

        foreach (['document_type_id', 'department_id', 'created_by'] as $column) {
            try {
                DB::table('documents')->insert([$column => 999999] + $row);
                $this->fail("$column must be a foreign key");
            } catch (QueryException) {
                $this->assertDatabaseCount('documents', 0);
            }
        }
    }

    public function test_duplicate_storage_key_is_rejected(): void
    {
        $document = $this->makeDocument(User::factory()->create());
        $row = ['original_name' => 'a.pdf', 'storage_key' => 'aa/key', 'sha256' => str_repeat('a', 64), 'size' => 1, 'mime_type' => 'application/pdf', 'uploaded_by' => $document->created_by];
        $document->files()->create($row);

        $this->expectException(QueryException::class);
        $document->files()->create($row);
    }

    public function test_type_with_documents_cannot_be_deleted_at_database_level(): void
    {
        $document = $this->makeDocument(User::factory()->create());

        $this->expectException(QueryException::class);
        DB::table('document_types')->where('id', $document->document_type_id)->delete();
    }

    public function test_field_definition_of_every_older_type_version_is_retrievable_unchanged(): void
    {
        $type = $this->makeType();
        $v1 = $type->fieldsAtVersion(1)->get()->map->toDefinition()->all();

        $type->replaceFields([...self::invoiceFields(), ['key' => 'note', 'name' => 'Poznámka', 'data_type' => 'text', 'required' => false, 'options' => null]]);
        $v2 = $type->fieldsAtVersion(2)->get()->map->toDefinition()->all();
        $type->replaceFields([['key' => 'note', 'name' => 'Poznámka', 'data_type' => 'text', 'required' => true, 'options' => null]]);
        $type->replaceFields([['key' => 'note', 'name' => 'Přejmenovaná poznámka', 'data_type' => 'text', 'required' => true, 'options' => null]]);

        $this->assertSame(3, $type->fresh()?->version);
        $this->assertSame($v1, $type->fieldsAtVersion(1)->get()->map->toDefinition()->all());
        $this->assertSame($v2, $type->fieldsAtVersion(2)->get()->map->toDefinition()->all());
        $this->assertSame(['Přejmenovaná poznámka'], $type->fieldsAtVersion(3)->pluck('name')->all());
        $this->assertCount(7, $v1);
        $this->assertCount(8, $v2);
    }
}
