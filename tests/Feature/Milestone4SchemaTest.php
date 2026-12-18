<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Document;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\BuildsDocuments;
use Tests\TestCase;

class Milestone4SchemaTest extends TestCase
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
    private function indexes(string $table, bool $uniqueOnly = false): array
    {
        $columns = [];

        foreach (Schema::getIndexes($table) as $index) {
            if (! $uniqueOnly || $index['unique']) {
                $columns[] = $index['columns'];
            }
        }

        return $columns;
    }

    public function test_tables_have_exactly_the_specified_columns(): void
    {
        $this->assertSame(['created_at', 'department_id', 'id', 'level_order', 'name', 'updated_at'], $this->columns('workflow_levels'));
        $this->assertSame(['created_at', 'id', 'updated_at', 'user_id', 'workflow_level_id'], $this->columns('workflow_level_approvers'));
        $this->assertSame(['created_at', 'department_id', 'document_id', 'finished_at', 'id', 'round', 'status', 'submitted_at', 'submitted_by', 'updated_at'], $this->columns('approval_instances'));
        $this->assertSame(['activated_at', 'approval_instance_id', 'comment', 'created_at', 'decided_at', 'decided_by', 'id', 'level_order', 'name', 'status', 'updated_at'], $this->columns('approval_steps'));
        $this->assertSame(['added_by', 'approval_step_id', 'created_at', 'id', 'updated_at', 'user_id'], $this->columns('approval_step_approvers'));
    }

    public function test_unique_indexes(): void
    {
        $this->assertContains(['department_id', 'level_order'], $this->indexes('workflow_levels', true));
        $this->assertContains(['workflow_level_id', 'user_id'], $this->indexes('workflow_level_approvers', true));
        $this->assertContains(['document_id', 'round'], $this->indexes('approval_instances', true));
        $this->assertContains(['approval_step_id', 'user_id'], $this->indexes('approval_step_approvers', true));
    }

    public function test_pending_query_indexes_exist(): void
    {
        $this->assertContains(['user_id'], $this->indexes('approval_step_approvers'));
        $this->assertContains(['status'], $this->indexes('approval_steps'));
        $this->assertContains(['approval_instance_id'], $this->indexes('approval_steps'));
        $this->assertContains(['document_id'], $this->indexes('approval_instances'));
    }

    public function test_foreign_keys(): void
    {
        $this->assertSame(['department_id' => 'departments'], $this->foreignKeys('workflow_levels'));
        $this->assertSame(['user_id' => 'users', 'workflow_level_id' => 'workflow_levels'], $this->foreignKeys('workflow_level_approvers'));
        $this->assertSame(['department_id' => 'departments', 'document_id' => 'documents', 'submitted_by' => 'users'], $this->foreignKeys('approval_instances'));
        $this->assertSame(['approval_instance_id' => 'approval_instances', 'decided_by' => 'users'], $this->foreignKeys('approval_steps'));
        $this->assertSame(['added_by' => 'users', 'approval_step_id' => 'approval_steps', 'user_id' => 'users'], $this->foreignKeys('approval_step_approvers'));
    }

    public function test_documents_status_is_a_string_column_that_accepts_the_new_states(): void
    {
        $this->assertSame('varchar', Schema::getColumns('documents')[array_search('status', array_column(Schema::getColumns('documents'), 'name'), true)]['type_name']);

        $document = Document::factory()->create();
        foreach (['in_approval', 'approved', 'rejected', 'draft'] as $status) {
            DB::table('documents')->where('id', $document->id)->update(['status' => $status]);
            $this->assertSame($status, DB::table('documents')->where('id', $document->id)->value('status'));
        }
    }

    public function test_duplicate_round_level_and_approver_rows_are_refused(): void
    {
        $department = Department::factory()->create();
        $user = User::factory()->create();
        $document = Document::factory()->create();
        $now = now();

        DB::table('workflow_levels')->insert(['department_id' => $department->id, 'level_order' => 1, 'name' => 'A', 'created_at' => $now]);
        $instance = ['document_id' => $document->id, 'round' => 1, 'department_id' => $department->id, 'status' => 'in_progress', 'submitted_by' => $user->id, 'submitted_at' => $now];
        DB::table('approval_instances')->insert($instance);

        foreach ([['workflow_levels', ['department_id' => $department->id, 'level_order' => 1, 'name' => 'B']], ['approval_instances', $instance]] as [$table, $row]) {
            try {
                DB::table($table)->insert($row);
                $this->fail("$table must reject duplicates");
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_existing_documents_stay_drafts_after_the_migrations(): void
    {
        $this->assertSame('draft', Document::factory()->create()->refresh()->status);
    }
}
