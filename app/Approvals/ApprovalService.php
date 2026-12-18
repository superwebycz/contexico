<?php

namespace App\Approvals;

use App\Audit\AuditLog;
use App\Documents\MetadataSchema;
use App\Enums\ApprovalInstanceStatus;
use App\Enums\ApprovalStepStatus;
use App\Enums\AuditEventType;
use App\Enums\DocumentStatus;
use App\Models\ApprovalInstance;
use App\Models\ApprovalStep;
use App\Models\Department;
use App\Models\Document;
use App\Models\User;
use App\Models\WorkflowLevel;
use App\Settings\AppSettings;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ApprovalService
{
    public function __construct(private readonly AuditLog $audit, private readonly DocumentStateMachine $machine, private readonly AppSettings $settings) {}

    public function submit(Request $request, Document $document, User $submitter): ApprovalInstance
    {
        return DB::transaction(function () use ($request, $document, $submitter) {
            $locked = Document::query()->lockForUpdate()->findOrFail($document->id);
            $this->machine->assertCan($locked, DocumentStatus::InApproval);

            $this->validateContent($locked);
            $levels = $this->workflowFor($locked);
            $excluded = $this->settings->fourEyes() ? [$locked->created_by, $submitter->id] : [];

            $instance = ApprovalInstance::create([
                'document_id' => $locked->id,
                'round' => (int) ApprovalInstance::query()->where('document_id', $locked->id)->max('round') + 1,
                'department_id' => $locked->department_id,
                'status' => ApprovalInstanceStatus::InProgress,
                'submitted_by' => $submitter->id,
                'submitted_at' => now(),
            ]);

            foreach ($levels as $index => $level) {
                $active = $level->approvers->filter(fn (User $approver) => $approver->active);
                $approverIds = $active->pluck('id')->reject(fn (int $id) => in_array($id, $excluded, true))->values();

                if ($approverIds->isEmpty()) {
                    throw ValidationException::withMessages(['workflow' => $active->count() === $level->approvers->count()
                        ? __('dms.approval.errors.level_without_approver', ['level' => $level->level_order, 'name' => $level->name])
                        : __('dms.approval.errors.level_without_active_approver', ['level' => $level->level_order, 'name' => $level->name, 'reasons' => implode(', ', array_filter([
                            $active->isNotEmpty() ? __('dms.approval.errors.reason_author') : null,
                            __('dms.approval.errors.reason_inactive'),
                        ]))])]);
                }

                $step = $instance->steps()->create([
                    'level_order' => $level->level_order,
                    'name' => $level->name,
                    'status' => $index === 0 ? ApprovalStepStatus::Active : ApprovalStepStatus::Waiting,
                    'activated_at' => $index === 0 ? now() : null,
                ]);
                $step->approvers()->attach($approverIds->all());
            }

            $this->machine->transition($locked, DocumentStatus::InApproval);
            $this->audit->record($request, AuditEventType::DocumentSubmitted, $locked, ['approval_instance_id' => $instance->id, 'round' => $instance->round, 'department_id' => $instance->department_id]);

            return $instance;
        });
    }

    public function decide(Request $request, Document $document, int $stepId, User $user, bool $approve, ?string $comment): void
    {
        DB::transaction(function () use ($request, $document, $stepId, $user, $approve, $comment) {
            $locked = Document::query()->lockForUpdate()->findOrFail($document->id);
            $step = $this->lockStep($locked, $stepId);

            if (! $step->approvers()->where('users.id', $user->id)->exists()) {
                throw new AccessDeniedHttpException('Only an approver of this step can decide.');
            }

            $instance = $step->instance;
            $this->assertActive($locked, $instance, $step);

            if ($this->settings->fourEyes() && in_array($user->id, [$locked->created_by, $instance->submitted_by], true)) {
                throw new AccessDeniedHttpException('The author or submitter cannot decide while the four-eyes rule is on.');
            }

            $step->forceFill([
                'status' => $approve ? ApprovalStepStatus::Approved : ApprovalStepStatus::Rejected,
                'decided_by' => $user->id,
                'decided_at' => now(),
                'comment' => $comment,
            ])->save();

            $context = ['approval_instance_id' => $instance->id, 'round' => $instance->round, 'step_id' => $step->id, 'level_order' => $step->level_order];

            if (! $approve) {
                $instance->steps()->where('status', ApprovalStepStatus::Waiting->value)->update(['status' => ApprovalStepStatus::Cancelled->value]);
                $this->finish($instance, ApprovalInstanceStatus::Rejected);
                $this->machine->transition($locked, DocumentStatus::Rejected);
                $this->audit->record($request, AuditEventType::StepRejected, $locked, $context);
                $this->audit->record($request, AuditEventType::DocumentRejected, $locked, ['approval_instance_id' => $instance->id, 'round' => $instance->round]);

                return;
            }

            $this->audit->record($request, AuditEventType::StepApproved, $locked, $context);
            $next = $instance->steps()->where('status', ApprovalStepStatus::Waiting->value)->first();

            if ($next !== null) {
                $next->forceFill(['status' => ApprovalStepStatus::Active, 'activated_at' => now()])->save();

                return;
            }

            $this->finish($instance, ApprovalInstanceStatus::Approved);
            $this->machine->transition($locked, DocumentStatus::Approved);
            $this->audit->record($request, AuditEventType::DocumentApproved, $locked, ['approval_instance_id' => $instance->id, 'round' => $instance->round]);
        });
    }

    public function addApprover(Request $request, Document $document, int $stepId, int $userId, User $admin): void
    {
        DB::transaction(function () use ($request, $document, $stepId, $userId, $admin) {
            $locked = Document::query()->lockForUpdate()->findOrFail($document->id);
            $step = $this->lockStep($locked, $stepId);
            $instance = $step->instance;
            $this->assertActive($locked, $instance, $step);

            if ($this->settings->fourEyes() && in_array($userId, [$locked->created_by, $instance->submitted_by], true)) {
                throw ValidationException::withMessages(['user_id' => __('dms.approval.errors.author_cannot_approve')]);
            }

            if ($step->approvers()->where('users.id', $userId)->exists()) {
                throw ValidationException::withMessages(['user_id' => __('dms.approval.errors.already_approver')]);
            }

            $step->approvers()->attach($userId, ['added_by' => $admin->id]);
            $this->audit->record($request, AuditEventType::ApproverAdded, $locked, [
                'approval_instance_id' => $instance->id, 'round' => $instance->round, 'step_id' => $step->id, 'level_order' => $step->level_order, 'user_id' => $userId,
            ]);
        });
    }

    private function lockStep(Document $document, int $stepId): ApprovalStep
    {
        $step = ApprovalStep::query()
            ->whereKey($stepId)
            ->whereIn('approval_instance_id', ApprovalInstance::query()->select('id')->where('document_id', $document->id))
            ->lockForUpdate()
            ->first();

        if ($step === null) {
            throw new NotFoundHttpException;
        }

        return $step->load('instance');
    }

    private function assertActive(Document $document, ApprovalInstance $instance, ApprovalStep $step): void
    {
        if ($document->status !== DocumentStatus::InApproval->value || $instance->status !== ApprovalInstanceStatus::InProgress || $step->status !== ApprovalStepStatus::Active) {
            throw new ConflictHttpException('The approval step is not active.');
        }
    }

    private function finish(ApprovalInstance $instance, ApprovalInstanceStatus $status): void
    {
        $instance->forceFill(['status' => $status, 'finished_at' => now()])->save();
    }

    private function validateContent(Document $document): void
    {
        $schema = new MetadataSchema($document->type()->firstOrFail()->fieldsAtVersion($document->type_version)->get());
        $validator = Validator::make(['metadata' => $document->metadata], $schema->rules($schema->referencedDepartmentIds($document->metadata), $schema->referencedUserIds($document->metadata)), [], $schema->attributes());

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }
    }

    /**
     * @return Collection<int, WorkflowLevel>
     */
    private function workflowFor(Document $document): Collection
    {
        $department = Department::query()->findOrFail($document->department_id);

        if (! $department->active) {
            throw ValidationException::withMessages(['workflow' => __('dms.approval.errors.department_inactive')]);
        }

        $levels = WorkflowLevel::query()->with('approvers')->where('department_id', $department->id)->orderBy('level_order')->get();

        if ($levels->isEmpty()) {
            throw ValidationException::withMessages(['workflow' => __('dms.approval.errors.no_workflow')]);
        }

        return $levels;
    }
}
