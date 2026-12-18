<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\Models\ApprovalInstance;
use App\Models\AuditEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsApprovals;
use Tests\TestCase;

class ApprovalAuditTest extends TestCase
{
    use BuildsApprovals, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpApprovals();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.5']);
    }

    /**
     * @return array<int, string>
     */
    private function events(): array
    {
        return AuditEvent::query()->orderBy('id')->get()->map(fn (AuditEvent $event) => $event->event)->all();
    }

    public function test_the_full_approval_is_audited_in_order_with_actor_ip_and_step(): void
    {
        $this->submit();
        $this->approve($this->first);
        $this->approve($this->second, 2);

        $this->assertSame(['document.submitted', 'approval.step_approved', 'approval.step_approved', 'document.approved'], $this->events());

        $submitted = AuditEvent::query()->orderBy('id')->firstOrFail();
        $this->assertSame($this->author->id, $submitted->actor_id);
        $this->assertSame('document', $submitted->subject_type);
        $this->assertSame($this->document->id, $submitted->subject_id);
        $this->assertSame('203.0.113.5', $submitted->ip_address);
        $this->assertSame(['approval_instance_id' => ApprovalInstance::query()->firstOrFail()->id, 'round' => 1, 'department_id' => $this->department->id], $submitted->context);

        $step = AuditEvent::query()->where('event', 'approval.step_approved')->orderBy('id')->firstOrFail();
        $this->assertSame($this->first->id, $step->actor_id);
        $this->assertSame(['approval_instance_id', 'round', 'step_id', 'level_order'], array_keys($step->context));
        $this->assertSame(1, $step->context['level_order']);
    }

    public function test_rejection_writes_step_and_document_events_without_the_comment(): void
    {
        $this->submit();
        $this->actAs($this->first)->postJson("/api/documents/{$this->document->id}/approval/steps/{$this->stepId()}/reject", ['comment' => 'Tajny duvod zamitnuti'])->assertOk();

        $this->assertSame(['document.submitted', 'approval.step_rejected', 'document.rejected'], $this->events());
        foreach (AuditEvent::query()->get() as $event) {
            $this->assertStringNotContainsString('Tajny', json_encode($event->context, JSON_THROW_ON_ERROR));
            $this->assertArrayNotHasKey('comment', $event->context);
        }
    }

    public function test_approver_added_event_names_the_user_id_only(): void
    {
        $this->submit();
        $extra = User::factory()->create(['name' => 'Tajne Jmeno']);

        $this->actAs($this->admin)->postJson("/api/documents/{$this->document->id}/approval/steps/{$this->stepId()}/approvers", ['user_id' => $extra->id])->assertOk();

        $event = AuditEvent::query()->latest('id')->firstOrFail();
        $this->assertSame('approval.approver_added', $event->event);
        $this->assertSame($this->admin->id, $event->actor_id);
        $this->assertSame($extra->id, $event->context['user_id']);
        $this->assertStringNotContainsString('Tajne', json_encode($event->context, JSON_THROW_ON_ERROR));
    }

    public function test_refused_actions_write_nothing(): void
    {
        $this->submit();
        $before = AuditEvent::query()->count();

        $this->actAs($this->second)->postJson("/api/documents/{$this->document->id}/approval/steps/{$this->stepId()}/approve")->assertForbidden();
        $this->actAs($this->first)->postJson("/api/documents/{$this->document->id}/approval/steps/{$this->stepId()}/reject", [])->assertUnprocessable();
        $this->actAs($this->author)->postJson("/api/documents/{$this->document->id}/submit")->assertConflict();

        $this->assertSame($before, AuditEvent::query()->count());
    }

    public function test_the_audit_table_stays_append_only(): void
    {
        $this->submit();

        $this->expectException(\LogicException::class);
        AuditEvent::query()->firstOrFail()->update(['event' => 'x']);
    }

    public function test_event_names_match_the_specification(): void
    {
        $this->assertSame(
            ['workflow.updated', 'document.submitted', 'approval.step_approved', 'approval.step_rejected', 'approval.approver_added', 'document.approved', 'document.rejected'],
            array_map(fn (AuditEventType $type) => $type->value, array_slice(AuditEventType::cases(), 5, 7)),
        );
    }
}
