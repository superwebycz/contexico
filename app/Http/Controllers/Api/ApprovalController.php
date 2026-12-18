<?php

namespace App\Http\Controllers\Api;

use App\Approvals\ApprovalService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\AddApproverRequest;
use App\Http\Requests\Api\ApproveStepRequest;
use App\Http\Requests\Api\ListPendingApprovalsRequest;
use App\Http\Requests\Api\RejectStepRequest;
use App\Http\Resources\ApprovalResource;
use App\Http\Resources\PendingApprovalResource;
use App\Models\ApprovalStep;
use App\Models\Document;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class ApprovalController extends Controller
{
    private const RELATIONS = ['approvalInstances.submitter', 'approvalInstances.steps.decider', 'approvalInstances.steps.approvers'];

    public function __construct(private readonly ApprovalService $approvals) {}

    public function submit(Request $request, Document $document): ApprovalResource
    {
        Gate::authorize('submit', $document);

        $this->approvals->submit($request, $document, $this->user($request));

        return $this->payload($document);
    }

    public function show(Document $document): ApprovalResource
    {
        return $this->payload($document);
    }

    public function approve(ApproveStepRequest $request, Document $document, int $stepId): ApprovalResource
    {
        $this->approvals->decide($request, $document, $stepId, $this->user($request), true, $request->comment());

        return $this->payload($document);
    }

    public function reject(RejectStepRequest $request, Document $document, int $stepId): ApprovalResource
    {
        $this->approvals->decide($request, $document, $stepId, $this->user($request), false, $request->comment());

        return $this->payload($document);
    }

    public function addApprover(AddApproverRequest $request, Document $document, int $stepId): ApprovalResource
    {
        $this->approvals->addApprover($request, $document, $stepId, $request->userId(), $this->user($request));

        return $this->payload($document);
    }

    public function pending(ListPendingApprovalsRequest $request): AnonymousResourceCollection
    {
        $steps = ApprovalStep::query()
            ->select('approval_steps.*')
            ->join('approval_step_approvers as asa', 'asa.approval_step_id', '=', 'approval_steps.id')
            ->join('approval_instances as i', 'i.id', '=', 'approval_steps.approval_instance_id')
            ->join('documents as d', 'd.id', '=', 'i.document_id')
            ->where('asa.user_id', $this->user($request)->id)
            ->where('approval_steps.status', 'active')
            ->where('i.status', 'in_progress')
            ->where('d.status', 'in_approval')
            ->with(['instance.document.type:id,name,color,icon', 'instance.document.department:id,name', 'instance.document.author:id,name'])
            ->orderBy('approval_steps.activated_at')
            ->orderBy('approval_steps.id')
            ->paginate($request->perPage())
            ->withQueryString();

        return PendingApprovalResource::collection($steps);
    }

    private function payload(Document $document): ApprovalResource
    {
        return new ApprovalResource($document->refresh()->load(self::RELATIONS));
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
