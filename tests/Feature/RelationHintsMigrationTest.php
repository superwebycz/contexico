<?php

namespace Tests\Feature;

use App\Enums\InboxItemStatus;
use App\Enums\ModuleStatus;
use App\Models\ApiClient;
use App\Models\Module;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * The two migrations of milestone 19, part B2 (the checked mentions waiting with the suggestion of a module, and the
 * hints of documents with their rejections) come and go without touching the suggestions modules already sent, and
 * repeat safely with the same schema. DDL commits, so the test runs without the RefreshDatabase transaction and puts
 * the tables back whatever happens.
 */
class RelationHintsMigrationTest extends TestCase
{
    use CommitsFulltextData;

    private const RELATIONS = 'database/migrations/2026_11_02_100000_add_relations_to_inbox_item_external_suggestions.php';

    private const HINTS = 'database/migrations/2026_11_02_110000_create_document_relation_hints_table.php';

    protected function tearDown(): void
    {
        (require base_path(self::RELATIONS))->up();
        (require base_path(self::HINTS))->up();

        parent::tearDown();
    }

    /**
     * @return array<string, mixed>
     */
    private static function schema(): array
    {
        $schema = [];
        foreach (['document_relation_hints', 'document_hint_rejections', 'inbox_item_external_suggestions'] as $table) {
            $schema[$table] = [
                array_map(fn (array $column) => [$column['name'], $column['type'], $column['nullable']], Schema::getColumns($table)),
                collect(Schema::getForeignKeys($table))->map(fn (array $key) => [$key['columns'], $key['foreign_table'], strtolower((string) $key['on_delete'])])->sortBy(fn (array $key) => implode(',', $key[0]))->values()->all(),
                collect(Schema::getIndexes($table))->map(fn (array $index) => [$index['columns'], $index['unique']])->sortBy(fn (array $index) => implode(',', $index[0]).($index[1] ? '!' : ''))->values()->all(),
            ];
        }

        return $schema;
    }

    public function test_the_mentions_and_the_hints_come_and_go_and_the_suggestions_modules_sent_stay(): void
    {
        $module = (new Module)->forceFill(['slug' => 'ai', 'name' => 'Modul ai', 'status' => ModuleStatus::Active, 'manifest' => [], 'granted_scopes' => ['inbox:suggest'], 'granted_events' => [], 'activated_at' => now()]);
        $module->save();
        $client = (new ApiClient)->forceFill(['module_id' => $module->id, 'name' => 'ai', 'token_prefix' => 'ctx_ai', 'token_hash' => hash('sha256', 'ctx_ai-token'), 'scopes' => ['inbox:suggest']]);
        $client->save();
        $item = DB::table('inbox_items')->insertGetId(['original_name' => 'a.pdf', 'source_name' => 'a.pdf', 'source_fingerprint' => str_repeat('a', 64), 'status' => InboxItemStatus::New->value, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('inbox_item_external_suggestions')->insert(['inbox_item_id' => $item, 'api_client_id' => $client->id, 'fields' => json_encode(['invoice_number' => 'FV-1']), 'references' => json_encode([]), 'created_at' => now(), 'updated_at' => now()]);
        $suggestions = fn () => DB::table('inbox_item_external_suggestions')->get(['inbox_item_id', 'api_client_id', 'fields', 'references'])->map(fn ($row) => (array) $row)->all();
        $before = $suggestions();
        $schema = self::schema();

        (require base_path(self::HINTS))->down();
        (require base_path(self::RELATIONS))->down();
        $this->assertFalse(Schema::hasTable('document_relation_hints'));
        $this->assertFalse(Schema::hasTable('document_hint_rejections'));
        $this->assertFalse(Schema::hasColumn('inbox_item_external_suggestions', 'relations'));
        $this->assertSame($before, $suggestions(), 'The suggestions modules already sent stay as they were.');

        (require base_path(self::RELATIONS))->up();
        (require base_path(self::HINTS))->up();
        (require base_path(self::RELATIONS))->up();
        (require base_path(self::HINTS))->up();
        $this->assertSame($schema, self::schema(), 'The same columns, keys and indexes, also when run twice.');
        $this->assertSame($before, $suggestions());
        $this->assertSame([null], DB::table('inbox_item_external_suggestions')->pluck('relations')->all(), 'An older suggestion has no mentions.');
    }
}
