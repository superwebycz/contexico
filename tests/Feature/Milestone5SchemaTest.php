<?php

namespace Tests\Feature;

use App\Models\DocumentFileText;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsDocuments;
use Tests\Concerns\BuildsFileTexts;
use Tests\TestCase;

class Milestone5SchemaTest extends TestCase
{
    use BuildsDocuments, BuildsFileTexts, RefreshDatabase;

    /**
     * @return array<string, array{columns: list<string>, unique: bool, type: string}>
     */
    private function indexes(string $table): array
    {
        $indexes = [];

        foreach (Schema::getIndexes($table) as $index) {
            $indexes[$index['name']] = ['columns' => $index['columns'], 'unique' => $index['unique'], 'type' => strtolower((string) $index['type'])];
        }

        return $indexes;
    }

    public function test_document_file_texts_has_exactly_the_specified_columns(): void
    {
        $columns = Schema::getColumnListing('document_file_texts');
        sort($columns);

        $this->assertSame(['attempts', 'content', 'content_truncated', 'created_at', 'document_file_id', 'error_code', 'finished_at', 'id', 'method', 'pages', 'started_at', 'status', 'updated_at'], $columns);
        $this->assertSame('longtext', Schema::getColumnType('document_file_texts', 'content'));
    }

    public function test_column_nullability_follows_the_specification(): void
    {
        $nullable = collect(Schema::getColumns('document_file_texts'))->mapWithKeys(fn (array $c) => [$c['name'] => $c['nullable']])->all();

        foreach (['method', 'pages', 'content', 'error_code', 'started_at', 'finished_at'] as $column) {
            $this->assertTrue($nullable[$column], $column);
        }
        foreach (['document_file_id', 'status', 'content_truncated', 'attempts'] as $column) {
            $this->assertFalse($nullable[$column], $column);
        }

        $search = collect(Schema::getColumns('documents'))->firstWhere('name', 'search_text');
        $this->assertNotNull($search);
        $this->assertTrue($search['nullable']);
        $this->assertSame('text', $search['type_name']);
    }

    public function test_fulltext_and_lookup_indexes_exist(): void
    {
        $texts = $this->indexes('document_file_texts');
        $documents = $this->indexes('documents');

        $this->assertSame(['columns' => ['content'], 'unique' => false, 'type' => 'fulltext'], $texts['document_file_texts_content_fulltext']);
        $this->assertSame(['columns' => ['document_file_id'], 'unique' => true, 'type' => 'btree'], $texts['document_file_texts_document_file_id_unique']);
        $this->assertSame(['status'], $texts['document_file_texts_status_index']['columns']);
        $this->assertSame(['columns' => ['name', 'search_text'], 'unique' => false, 'type' => 'fulltext'], $documents['documents_name_search_text_fulltext']);
    }

    public function test_indexed_columns_use_a_case_and_accent_insensitive_collation(): void
    {
        $collations = collect(DB::select("select table_name as t, column_name as c, collation_name as k from information_schema.columns where table_schema = database() and ((table_name = 'documents' and column_name in ('name', 'search_text')) or (table_name = 'document_file_texts' and column_name = 'content'))"))
            ->mapWithKeys(fn (object $row) => [((array) $row)['t'].'.'.((array) $row)['c'] => (string) ((array) $row)['k']])->sortKeys()->all();

        $this->assertSame(['document_file_texts.content' => 'utf8mb4_unicode_ci', 'documents.name' => 'utf8mb4_unicode_ci', 'documents.search_text' => 'utf8mb4_unicode_ci'], $collations);
        $this->assertSame(3, (int) DB::selectOne('select @@innodb_ft_min_token_size as s')->s);
    }

    public function test_one_record_per_attachment_and_restricted_delete(): void
    {
        Storage::fake('documents');
        $file = $this->storedFile($this->makeDocument(User::factory()->create()));
        $this->textFor($file);

        $this->assertThrows(fn () => $this->textFor($file), QueryException::class);
        $this->assertThrows(fn () => DB::table('document_files')->where('id', $file->id)->delete(), QueryException::class);
        $this->assertSame('document_files', collect(Schema::getForeignKeys('document_file_texts'))->sole()['foreign_table']);
    }

    public function test_defaults_of_a_new_record(): void
    {
        Storage::fake('documents');
        $file = $this->storedFile($this->makeDocument(User::factory()->create()));
        DB::table('document_file_texts')->insert(['document_file_id' => $file->id, 'status' => 'pending']);

        $row = DocumentFileText::query()->sole();
        $this->assertSame(0, $row->attempts);
        $this->assertFalse($row->content_truncated);
        $this->assertNull($row->content);
    }

    public function test_audit_actor_is_nullable_for_system_events(): void
    {
        $actor = collect(Schema::getColumns('audit_events'))->firstWhere('name', 'actor_id');

        $this->assertNotNull($actor);
        $this->assertTrue($actor['nullable']);
    }

    public function test_jobs_tables_exist_for_the_database_queue(): void
    {
        $this->assertTrue(Schema::hasTable('jobs'));
        $this->assertTrue(Schema::hasTable('failed_jobs'));
    }
}
