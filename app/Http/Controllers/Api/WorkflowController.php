<?php

namespace App\Http\Controllers\Api;

use App\Approvals\WorkflowService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\WorkflowRequest;
use App\Models\Department;
use App\Models\User;
use App\Models\WorkflowLevel;
use Illuminate\Http\JsonResponse;

class WorkflowController extends Controller
{
    public function __construct(private readonly WorkflowService $workflow) {}

    public function show(Department $department): JsonResponse
    {
        return response()->json(['data' => $this->payload($department)]);
    }

    public function update(WorkflowRequest $request, Department $department): JsonResponse
    {
        $this->workflow->replace($request, $department, $request->levels());

        return response()->json(['data' => $this->payload($department)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Department $department): array
    {
        return [
            'department_id' => $department->id,
            'levels' => WorkflowLevel::query()->with('approvers')->where('department_id', $department->id)->orderBy('level_order')->get()->map(fn (WorkflowLevel $level) => [
                'level_order' => $level->level_order,
                'name' => $level->name,
                'approvers' => $level->approvers->map(fn (User $user) => ['id' => $user->id, 'name' => $user->name, 'active' => $user->active])->values(),
            ])->values(),
        ];
    }
}
