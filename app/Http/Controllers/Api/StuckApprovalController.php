<?php

namespace App\Http\Controllers\Api;

use App\Enums\ApprovalInstanceStatus;
use App\Enums\ApprovalStepStatus;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Active approval steps without a single active approver (all of them were deactivated); the administrator
 * adds an active approver on the document.
 */
class StuckApprovalController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate(['per_page' => ['nullable', 'integer', 'min:1', 'max:'.config('contexico.users.max_per_page')], 'page' => ['nullable', 'integer', 'min:1']]);

        $page = DB::table('approval_steps as s')
            ->join('approval_instances as i', 'i.id', '=', 's.approval_instance_id')
            ->join('documents as d', 'd.id', '=', 'i.document_id')
            ->join('departments as dep', 'dep.id', '=', 'i.department_id')
            ->where('s.status', ApprovalStepStatus::Active->value)
            ->where('i.status', ApprovalInstanceStatus::InProgress->value)
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('approval_step_approvers as a')
                ->join('users as u', 'u.id', '=', 'a.user_id')
                ->whereColumn('a.approval_step_id', 's.id')
                ->where('u.active', true))
            ->orderBy('s.activated_at')->orderBy('s.id')
            ->select(['s.id as step_id', 's.name as step_name', 's.level_order', 's.activated_at', 'd.id as document_id', 'd.name as document_name', 'dep.id as department_id', 'dep.name as department_name'])
            ->paginate((int) ($request->input('per_page') ?? config('contexico.users.per_page')));

        return response()->json([
            'data' => collect($page->items())->map(fn (stdClass $row) => [
                'document' => ['id' => (int) $row->document_id, 'name' => $row->document_name],
                'step' => ['id' => (int) $row->step_id, 'name' => $row->step_name, 'level_order' => (int) $row->level_order],
                'department' => ['id' => (int) $row->department_id, 'name' => $row->department_name],
                'waiting_since' => $row->activated_at === null ? null : Carbon::parse($row->activated_at)->toJSON(),
            ])->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }
}
