<?php

namespace Tests\Concerns;

use App\Models\Department;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Loads the report set tests/Fixtures/reports/fixtures.json (milestone 20) straight into the tables — the times exactly
 * as UTC strings, as the application writes them, without model events — and maps its keys (F01, T1, U1, D1) to ids.
 */
trait BuildsReportFixtures
{
    /**
     * @var array<string, int>
     */
    protected array $ids = [];

    /**
     * @return array<string, mixed>
     */
    protected static function reportSet(string $file): array
    {
        return (array) json_decode((string) file_get_contents(base_path('tests/Fixtures/reports/'.$file)), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, int> key => id
     */
    protected function loadReportFixtures(): array
    {
        $set = self::reportSet('fixtures.json');
        foreach ($set['departments'] as $department) {
            $this->ids[$department['key']] = Department::factory()->create(['name' => $department['name']])->id;
        }
        foreach ($set['users'] as $user) {
            $this->ids[$user['key']] = User::factory()->create(['name' => $user['name'], 'active' => $user['active']])->id;
        }
        foreach ($set['document_types'] as $type) {
            $model = DocumentType::factory()->create(['name' => $type['name'], 'code' => $type['code'], 'version' => $type['version']]);
            $this->ids[$type['key']] = $model->id;
            foreach ($type['versions'] as $version => $fields) {
                foreach ($fields as $position => $field) {
                    DB::table('document_type_fields')->insert(['document_type_id' => $model->id, 'version' => (int) $version, 'position' => $position, 'key' => $field['key'], 'name' => $field['name'], 'data_type' => $field['data_type'], 'required' => false, 'options' => null, 'created_at' => '2026-07-01 00:00:00', 'updated_at' => '2026-07-01 00:00:00']);
                }
            }
        }
        foreach ($set['documents'] as $document) {
            $this->ids[$document['key']] = (int) DB::table('documents')->insertGetId([
                'document_type_id' => $this->ids[$document['type']], 'type_version' => $document['version'], 'department_id' => $this->ids[$document['department']],
                'name' => 'Doklad sady '.$document['key'], 'status' => $document['status'], 'metadata' => json_encode($document['metadata'], JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
                'created_by' => $this->ids[$document['author']], 'created_at' => $document['created_at'], 'updated_at' => $document['created_at'],
            ]);
        }
        foreach ($set['approval_rounds'] as $round) {
            $instance = (int) DB::table('approval_instances')->insertGetId([
                'document_id' => $this->ids[$round['document']], 'round' => $round['round'], 'department_id' => $this->ids[$round['department']], 'status' => $round['status'],
                'submitted_by' => $this->ids[$round['submitted_by']], 'submitted_at' => $round['submitted_at'], 'finished_at' => $round['finished_at'], 'created_at' => $round['submitted_at'], 'updated_at' => $round['submitted_at'],
            ]);
            foreach ($round['steps'] as $step) {
                $stepId = (int) DB::table('approval_steps')->insertGetId([
                    'approval_instance_id' => $instance, 'level_order' => $step['level_order'], 'name' => $step['name'], 'status' => $step['status'], 'activated_at' => $step['activated_at'],
                    'decided_by' => $step['decided_by'] === null ? null : $this->ids[$step['decided_by']], 'decided_at' => $step['decided_at'], 'comment' => null, 'created_at' => $round['submitted_at'], 'updated_at' => $round['submitted_at'],
                ]);
                foreach ($step['approvers'] as $approver) {
                    DB::table('approval_step_approvers')->insert(['approval_step_id' => $stepId, 'user_id' => $this->ids[$approver], 'added_by' => null, 'created_at' => $round['submitted_at'], 'updated_at' => $round['submitted_at']]);
                }
            }
        }

        return $this->ids;
    }

    /**
     * Replaces the keys of the set in an expected value by the ids of the loaded set (values of id fields and of
     * approver_ids).
     */
    protected function withIds(mixed $value, ?string $field = null): mixed
    {
        if (is_array($value)) {
            $mapped = [];
            foreach ($value as $key => $item) {
                $mapped[$key] = $this->withIds($item, is_string($key) ? $key : $field);
            }

            return $mapped;
        }
        if (is_string($value) && $field !== null && (str_ends_with($field, '_id') || str_ends_with($field, '_ids')) && isset($this->ids[$value])) {
            return $this->ids[$value];
        }

        return $value;
    }
}
