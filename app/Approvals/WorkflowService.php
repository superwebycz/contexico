<?php

namespace App\Approvals;

use App\Audit\AuditLog;
use App\Enums\AuditEventType;
use App\Models\Department;
use App\Models\WorkflowLevel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class WorkflowService
{
    public function __construct(private readonly AuditLog $audit) {}

    /**
     * @param  list<array{level_order: int, name: string, approvers: list<int>}>  $levels
     */
    public function replace(Request $request, Department $department, array $levels): void
    {
        DB::transaction(function () use ($request, $department, $levels) {
            Department::query()->lockForUpdate()->findOrFail($department->id);

            WorkflowLevel::query()->where('department_id', $department->id)->delete();

            foreach ($levels as $definition) {
                $level = WorkflowLevel::create(['department_id' => $department->id, 'level_order' => $definition['level_order'], 'name' => $definition['name']]);
                $level->approvers()->attach($definition['approvers']);
            }

            $this->audit->recordDepartment($request, AuditEventType::WorkflowUpdated, $department, [
                'levels' => count($levels),
                'approvers' => array_map(fn (array $level) => count($level['approvers']), $levels),
            ]);
        });
    }
}
