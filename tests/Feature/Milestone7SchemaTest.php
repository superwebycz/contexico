<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class Milestone7SchemaTest extends TestCase
{
    use RefreshDatabase;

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
        return collect(Schema::getForeignKeys($table))->mapWithKeys(fn (array $key) => [$key['columns'][0] => $key['foreign_table'].'/'.strtolower((string) $key['on_delete'])])->sortKeys()->all();
    }

    public function test_tables_have_the_specified_columns(): void
    {
        $this->assertSame(['attempts', 'content', 'content_truncated', 'created_at', 'error_code', 'finished_at', 'id', 'inbox_item_id', 'method', 'pages', 'started_at', 'status', 'updated_at'], $this->columns('inbox_item_texts'));
        $this->assertSame(['assign_to_user_id', 'created_at', 'department_id', 'document_type_id', 'enabled', 'id', 'last_error', 'last_error_at', 'last_matched_at', 'matched_count', 'name', 'priority', 'updated_at'], $this->columns('classification_rules'));
        $this->assertSame(['classification_rule_id', 'id', 'negate', 'operator', 'position', 'source', 'value'], $this->columns('classification_rule_conditions'));
        $this->assertSame(['created_at', 'document_type_id', 'field_key', 'id', 'labels', 'last_error', 'last_error_at', 'method', 'occurrence', 'pattern', 'priority', 'read', 'scope_after', 'scope_before', 'updated_at'], $this->columns('field_extraction_rules'));
        $this->assertSame(['assigned_user_id', 'computed_at', 'created_at', 'department_id', 'document_type_id', 'id', 'inbox_item_id', 'provider', 'rule_id', 'status', 'updated_at'], $this->columns('inbox_item_suggestions'));
    }

    public function test_indexes_and_foreign_keys(): void
    {
        $indexes = collect(Schema::getIndexes('classification_rules'))->mapWithKeys(fn (array $i) => [implode(',', $i['columns']) => $i['unique']])->all();
        $this->assertTrue($indexes['name']);
        $this->assertArrayHasKey('enabled,priority', $indexes);
        $this->assertTrue(collect(Schema::getIndexes('inbox_item_texts'))->contains(fn (array $i) => $i['columns'] === ['inbox_item_id'] && $i['unique']));
        $this->assertTrue(collect(Schema::getIndexes('inbox_item_suggestions'))->contains(fn (array $i) => $i['columns'] === ['inbox_item_id'] && $i['unique']));
        $this->assertFalse(collect(Schema::getIndexes('inbox_item_texts'))->contains(fn (array $i) => strtolower((string) $i['type']) === 'fulltext'), 'Incoming texts are never searched.');

        $this->assertSame(['classification_rule_id' => 'classification_rules/cascade'], $this->foreignKeys('classification_rule_conditions'));
        $this->assertSame(['assign_to_user_id' => 'users/restrict', 'department_id' => 'departments/restrict', 'document_type_id' => 'document_types/restrict'], $this->foreignKeys('classification_rules'));
        $this->assertSame(['assigned_user_id' => 'users/restrict', 'department_id' => 'departments/restrict', 'document_type_id' => 'document_types/restrict', 'inbox_item_id' => 'inbox_items/restrict', 'rule_id' => 'classification_rules/set null'], $this->foreignKeys('inbox_item_suggestions'));
        $this->assertSame(['document_type_id' => 'document_types/restrict'], $this->foreignKeys('field_extraction_rules'));
    }

    public function test_migrations_sort_after_milestone_6_and_compute_nothing(): void
    {
        $migrations = array_map('basename', glob(database_path('migrations/*.php')) ?: []);
        $classification = array_values(array_filter($migrations, fn (string $name) => str_contains($name, 'classification')));

        $this->assertNotEmpty($classification);
        foreach ($classification as $name) {
            $this->assertGreaterThan('2026_10_08_100000', substr($name, 0, 17));
            $this->assertDoesNotMatchRegularExpression('/Classifier|RuleEngine|dispatch|Artisan::call/', (string) file_get_contents(database_path("migrations/$name")));
        }
        foreach (['inbox_item_texts', 'inbox_item_suggestions', 'classification_rules', 'field_extraction_rules'] as $table) {
            $this->assertSame(0, DB::table($table)->count());
        }
    }
}
