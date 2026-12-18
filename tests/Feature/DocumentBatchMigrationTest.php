<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * Milestone 31, part B (T1): down() of the one migration of the bulk changes removes both tables (the items first) and
 * leaves the documents as they were; up() brings back the same schema. DDL commits, so the test runs on committed data.
 */
class DocumentBatchMigrationTest extends TestCase
{
    use CommitsFulltextData;

    private const MIGRATION = 'database/migrations/2026_11_28_100000_create_document_batches_tables.php';

    protected function tearDown(): void
    {
        if (! Schema::hasTable('document_batches')) {
            (require base_path(self::MIGRATION))->up();
        }

        parent::tearDown();
    }

    /**
     * Columns in their order, indexes and foreign keys of both tables.
     *
     * @return array<string, mixed>
     */
    private static function schema(): array
    {
        $schema = [];
        foreach (['document_batches', 'document_batch_items'] as $table) {
            $schema[$table] = [
                array_map(fn (array $column) => [$column['name'], $column['type'], $column['nullable']], Schema::getColumns($table)),
                collect(Schema::getIndexes($table))->map(fn (array $index) => [$index['columns'], $index['unique']])->sortBy(fn (array $index) => implode(',', $index[0]))->values()->all(),
                collect(Schema::getForeignKeys($table))->map(fn (array $key) => [$key['columns'], $key['foreign_table'], strtolower((string) $key['on_delete'])])->sortBy(fn (array $key) => implode(',', $key[0]))->values()->all(),
            ];
        }

        return $schema;
    }

    public function test_down_removes_both_tables_keeps_the_documents_and_up_brings_the_schema_back(): void
    {
        $before = self::schema();
        $user = User::factory()->create();
        $document = Document::factory()->ownedBy($user)->create(['name' => 'Faktura M31']);
        $change = DB::table('document_batches')->insertGetId(['user_id' => $user->id, 'action' => 'department', 'value' => '{"department_id":1}', 'selection' => 'ids', 'status' => 'done', 'total' => 1]);
        DB::table('document_batch_items')->insert(['document_batch_id' => $change, 'document_id' => $document->id, 'position' => 1, 'outcome' => 'changed']);

        (require base_path(self::MIGRATION))->down();

        $this->assertFalse(Schema::hasTable('document_batch_items'));
        $this->assertFalse(Schema::hasTable('document_batches'));
        $this->assertSame('Faktura M31', DB::table('documents')->where('id', $document->id)->value('name'), 'The document stays as it was.');

        (require base_path(self::MIGRATION))->up();

        $this->assertSame($before, self::schema());
        $this->assertSame([0, 0], [DB::table('document_batches')->count(), DB::table('document_batch_items')->count()]);
    }
}
