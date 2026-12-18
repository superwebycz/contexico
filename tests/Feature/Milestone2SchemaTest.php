<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\DocumentType;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class Milestone2SchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_document_types_table_has_exactly_expected_columns(): void
    {
        $columns = Schema::getColumnListing('document_types');
        sort($columns);

        $this->assertSame(['active', 'code', 'color', 'counterparties', 'created_at', 'group_id', 'icon', 'id', 'name', 'updated_at', 'version'], $columns);
    }

    public function test_document_type_fields_table_has_exactly_expected_columns(): void
    {
        $columns = Schema::getColumnListing('document_type_fields');
        sort($columns);

        $this->assertSame(['created_at', 'data_type', 'document_type_id', 'id', 'key', 'name', 'options', 'position', 'required', 'updated_at', 'version'], $columns);
    }

    public function test_code_is_unique_and_field_key_is_unique_per_type_and_version(): void
    {
        $indexes = fn (string $table) => collect(Schema::getIndexes($table))->filter(fn (array $i) => $i['unique'])->map(fn (array $i) => $i['columns'])->all();

        $this->assertContains(['code'], $indexes('document_types'));
        $this->assertContains(['document_type_id', 'version', 'key'], $indexes('document_type_fields'));
    }

    public function test_database_rejects_duplicate_code_and_duplicate_field_key_in_the_same_version(): void
    {
        DocumentType::factory()->create(['code' => 'dup']);

        try {
            DocumentType::factory()->create(['code' => 'dup']);
            $this->fail('Duplicate code must be rejected.');
        } catch (QueryException) {
            $this->assertDatabaseCount('document_types', 1);
        }

        $type = DocumentType::firstOrFail();
        $type->fields()->create(['version' => 1, 'name' => 'A', 'key' => 'k', 'data_type' => 'text']);
        $type->fields()->create(['version' => 2, 'name' => 'A', 'key' => 'k', 'data_type' => 'text']);

        $this->expectException(QueryException::class);
        $type->fields()->create(['version' => 2, 'name' => 'B', 'key' => 'k', 'data_type' => 'text']);
    }

    public function test_document_type_fields_has_foreign_key_to_document_types(): void
    {
        $foreignKeys = Schema::getForeignKeys('document_type_fields');

        $this->assertCount(1, $foreignKeys);
        $this->assertSame('document_types', $foreignKeys[0]['foreign_table']);
        $this->assertSame(['document_type_id'], $foreignKeys[0]['columns']);
    }

    public function test_field_cannot_reference_missing_type(): void
    {
        $this->expectException(QueryException::class);

        DB::table('document_type_fields')->insert(['document_type_id' => 999, 'version' => 1, 'name' => 'A', 'key' => 'k', 'data_type' => 'text', 'position' => 0]);
    }

    public function test_defaults_for_new_rows(): void
    {
        DB::table('document_types')->insert(['name' => 'T', 'code' => 't']);
        DB::table('departments')->insert(['name' => 'D']);

        $this->assertSame(1, (int) DB::table('document_types')->value('version'));
        $this->assertSame(1, (int) DB::table('document_types')->value('active'));
        $this->assertSame(1, (int) DB::table('departments')->value('active'));
    }

    public function test_options_are_stored_as_json_array_and_null_for_other_types(): void
    {
        $type = DocumentType::factory()->create();
        $type->defineFields([
            ['key' => 'status', 'name' => 'Stav', 'data_type' => 'select', 'required' => false, 'options' => ['a', 'b']],
            ['key' => 'note', 'name' => 'Poznámka', 'data_type' => 'text', 'required' => false, 'options' => null],
        ]);

        $this->assertSame('["a","b"]', DB::table('document_type_fields')->where('key', 'status')->value('options'));
        $this->assertNull(DB::table('document_type_fields')->where('key', 'note')->value('options'));
    }

    public function test_departments_have_no_foreign_keys(): void
    {
        $this->assertSame([], Schema::getForeignKeys('departments'));
    }

    public function test_models_cast_flags_and_hide_nothing_sensitive(): void
    {
        $department = Department::factory()->create();
        $type = DocumentType::factory()->create();

        $this->assertTrue($department->fresh()?->active);
        $this->assertSame(1, $type->fresh()?->version);
        $this->assertTrue(DocumentType::findOrFail($type->id)->active);
    }
}
