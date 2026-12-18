<?php

namespace App\Http\Resources;

use App\Approvals\DocumentStateMachine;
use App\Enums\ApprovalStepStatus;
use App\Enums\DocumentStatus;
use App\Models\ApprovalInstance;
use App\Models\ApprovalStep;
use App\Models\Document;
use App\Models\User;
use App\Settings\AppSettings;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Document
 */
class ApprovalResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $user = $request->user();
        $user = $user instanceof User ? $user : null;
        $machine = app(DocumentStateMachine::class);
        $owns = $user !== null && ($user->isAdmin() || $user->id === $this->created_by);
        $fourEyes = app(AppSettings::class)->fourEyes();

        return [
            'document_id' => $this->id,
            'status' => $this->status,
            'permissions' => [
                'submit' => $owns && $machine->can($this->resource, DocumentStatus::InApproval),
                'edit' => $owns && $this->isEditable(),
                'add_approver' => $user?->isAdmin() === true && $this->status === DocumentStatus::InApproval->value,
            ],
            'rounds' => $this->approvalInstances->map(fn (ApprovalInstance $instance) => [
                'round' => $instance->round,
                'status' => $instance->status->value,
                'submitted_by' => ['id' => $instance->submitter->id, 'name' => $instance->submitter->name],
                'submitted_at' => $instance->submitted_at,
                'finished_at' => $instance->finished_at,
                'steps' => $instance->steps->map(fn (ApprovalStep $step) => [
                    'id' => $step->id,
                    'level_order' => $step->level_order,
                    'name' => $step->name,
                    'status' => $step->status->value,
                    'activated_at' => $step->activated_at,
                    'decided_by' => $step->decider === null ? null : ['id' => $step->decider->id, 'name' => $step->decider->name],
                    'decided_at' => $step->decided_at,
                    'comment' => $step->comment,
                    'approvers' => $step->approvers->map(fn (User $approver) => ['id' => $approver->id, 'name' => $approver->name])->values(),
                    'can_decide' => $user !== null
                        && $step->status === ApprovalStepStatus::Active
                        && $this->status === DocumentStatus::InApproval->value
                        && $step->approvers->contains('id', $user->id)
                        && ! ($fourEyes && in_array($user->id, [$this->created_by, $instance->submitted_by], true)),
                ])->values(),
            ])->values(),
        ];
    }
}
