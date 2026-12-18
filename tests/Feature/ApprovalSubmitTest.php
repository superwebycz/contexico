<?php

namespace Tests\Feature;

use App\Models\ApprovalInstance;
use App\Models\ApprovalStep;
use App\Models\Department;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsApprovals;
use Tests\TestCase;

class ApprovalSubmitTest extends TestCase
{
    use BuildsApprovals, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->onlyOwnDocuments();
        $this->setUpApprovals();
    }

    private function submitUrl(): string
    {
        return "/api/documents/{$this->document->id}/submit";
    }

    public function test_author_submits_and_gets_the_first_level_activated(): void
    {
        $response = $this->actAs($this->author)->postJson($this->submitUrl())->assertOk();

        $response->assertJsonPath('data.document_id', $this->document->id)
            ->assertJsonPath('data.status', 'in_approval')
            ->assertJsonPath('data.rounds.0.round', 1)
            ->assertJsonPath('data.rounds.0.status', 'in_progress')
            ->assertJsonPath('data.rounds.0.submitted_by', ['id' => $this->author->id, 'name' => 'Autor'])
            ->assertJsonPath('data.rounds.0.steps.0.status', 'active')
            ->assertJsonPath('data.rounds.0.steps.0.name', 'Vedouci')
            ->assertJsonPath('data.rounds.0.steps.0.approvers', [['id' => $this->first->id, 'name' => 'Prvni']])
            ->assertJsonPath('data.rounds.0.steps.1.status', 'waiting')
            ->assertJsonPath('data.rounds.0.steps.1.activated_at', null)
            ->assertJsonPath('data.permissions', ['submit' => false, 'edit' => false, 'add_approver' => false]);
        $this->assertSame('in_approval', $this->document->fresh()?->status);
        $this->assertNotNull($response->json('data.rounds.0.steps.0.activated_at'));
    }

    public function test_admin_can_submit_someone_elses_document_and_is_excluded_from_approvers(): void
    {
        $this->makeWorkflow($this->department, [['Vedouci', [$this->admin, $this->first]]]);

        $response = $this->actAs($this->admin)->postJson($this->submitUrl())->assertOk();

        $this->assertSame([$this->first->id], array_column($response->json('data.rounds.0.steps.0.approvers'), 'id'));
        $this->assertSame($this->admin->id, ApprovalInstance::query()->firstOrFail()->submitted_by);
    }

    public function test_author_is_excluded_from_every_level_copy(): void
    {
        $this->makeWorkflow($this->department, [['Vedouci', [$this->author, $this->first]], ['Reditel', [$this->second, $this->author]]]);

        $response = $this->actAs($this->author)->postJson($this->submitUrl())->assertOk();

        $this->assertSame([$this->first->id], array_column($response->json('data.rounds.0.steps.0.approvers'), 'id'));
        $this->assertSame([$this->second->id], array_column($response->json('data.rounds.0.steps.1.approvers'), 'id'));
    }

    public function test_level_left_without_approvers_after_exclusion_rejects_the_submission_naming_the_level(): void
    {
        $this->makeWorkflow($this->department, [['Vedouci', [$this->first]], ['Sama sebe', [$this->author]]]);

        $this->actAs($this->author)->postJson($this->submitUrl())->assertUnprocessable()->assertJsonValidationErrors('workflow')
            ->assertJsonPath('errors.workflow.0', 'Úroveň 2 (Sama sebe) nemá po vyloučení autora a odesílatele žádného schvalovatele (pravidlo čtyř očí; lze vypnout v Administrace → Nastavení).');

        $this->assertSame('draft', $this->document->fresh()?->status);
        $this->assertSame(0, ApprovalInstance::query()->count());
        $this->assertSame(0, ApprovalStep::query()->count());
    }

    public function test_submitter_who_is_not_the_author_is_excluded_too(): void
    {
        $this->makeWorkflow($this->department, [['Jen admin', [$this->admin]]]);

        $this->actAs($this->admin)->postJson($this->submitUrl())->assertUnprocessable()->assertJsonValidationErrors('workflow');
        $this->assertSame('draft', $this->document->fresh()?->status);
    }

    public function test_department_without_workflow_cannot_be_submitted(): void
    {
        $this->makeWorkflow($this->department, []);

        $this->actAs($this->author)->postJson($this->submitUrl())->assertUnprocessable()->assertJsonValidationErrors('workflow');
        $this->assertSame('draft', $this->document->fresh()?->status);
    }

    public function test_inactive_department_cannot_be_submitted(): void
    {
        $this->department->update(['active' => false]);

        $this->actAs($this->author)->postJson($this->submitUrl())->assertUnprocessable()->assertJsonValidationErrors('workflow');
    }

    public function test_incomplete_metadata_is_revalidated_on_submit(): void
    {
        $this->document->forceFill(['metadata' => []])->save();

        $this->actAs($this->author)->postJson($this->submitUrl())->assertUnprocessable()->assertJsonValidationErrors('metadata.invoice_number');
        $this->assertSame('draft', $this->document->fresh()?->status);
    }

    public function test_document_of_a_deactivated_type_can_be_submitted(): void
    {
        $this->document->type()->firstOrFail()->update(['active' => false]);

        $this->actAs($this->author)->postJson($this->submitUrl())->assertOk();
    }

    public function test_submitting_twice_is_a_conflict_and_creates_nothing_more(): void
    {
        $this->actAs($this->author)->postJson($this->submitUrl())->assertOk();
        $this->postJson($this->submitUrl())->assertConflict();

        $this->assertSame(1, ApprovalInstance::query()->count());
        $this->assertSame(2, ApprovalStep::query()->count());
    }

    public function test_submit_requires_authentication_and_the_right_method(): void
    {
        $this->postJson($this->submitUrl())->assertUnauthorized();
        $this->actAs($this->author)->getJson($this->submitUrl())->assertStatus(405);
        $this->putJson($this->submitUrl())->assertStatus(405);
        $this->postJson('/api/documents/999999/submit')->assertNotFound();
        $this->postJson('/api/documents/abc/submit')->assertNotFound();
    }

    public function test_other_users_get_404_and_a_visible_non_author_gets_403(): void
    {
        $this->actAs($this->second)->postJson($this->submitUrl())->assertNotFound();

        $this->submit();
        $this->actAs($this->first)->postJson($this->submitUrl())->assertForbidden();
    }

    public function test_resubmission_after_rejection_starts_round_two_from_level_one_with_the_new_workflow(): void
    {
        $this->submit();
        $this->actAs($this->first)->postJson("/api/documents/{$this->document->id}/approval/steps/{$this->stepId()}/reject", ['comment' => 'Nedostatecne'])->assertOk();
        $this->assertSame('rejected', $this->document->fresh()?->status);

        $this->makeWorkflow($this->department, [['Nova uroven', [$this->second]]]);
        $response = $this->actAs($this->author)->postJson($this->submitUrl())->assertOk();

        $this->assertSame([1, 2], array_column($response->json('data.rounds'), 'round'));
        $this->assertSame('rejected', $response->json('data.rounds.0.status'));
        $this->assertSame('rejected', $response->json('data.rounds.0.steps.0.status'));
        $this->assertSame('cancelled', $response->json('data.rounds.0.steps.1.status'));
        $this->assertSame('in_progress', $response->json('data.rounds.1.status'));
        $this->assertSame(['Nova uroven'], array_column($response->json('data.rounds.1.steps'), 'name'));
        $this->assertSame('active', $response->json('data.rounds.1.steps.0.status'));
    }

    public function test_changing_the_workflow_does_not_touch_a_running_instance(): void
    {
        $this->submit();
        $this->makeWorkflow($this->department, [['Uplne jine', [$this->admin]]]);

        $response = $this->actAs($this->author)->getJson("/api/documents/{$this->document->id}/approval")->assertOk();

        $this->assertSame(['Vedouci', 'Reditel'], array_column($response->json('data.rounds.0.steps'), 'name'));
        $this->assertSame([$this->first->id], array_column($response->json('data.rounds.0.steps.0.approvers'), 'id'));
    }

    public function test_moving_a_document_between_departments_uses_the_current_department_workflow(): void
    {
        $other = Department::factory()->create();
        $this->makeWorkflow($other, [['Cizi oddeleni', [$this->second]]]);
        $this->document->forceFill(['department_id' => $other->id])->save();

        $response = $this->actAs($this->author)->postJson($this->submitUrl())->assertOk();

        $this->assertSame(['Cizi oddeleni'], array_column($response->json('data.rounds.0.steps'), 'name'));
        $this->assertSame($other->id, ApprovalInstance::query()->firstOrFail()->department_id);
    }

    public function test_submit_response_is_shared_with_the_approval_endpoint(): void
    {
        $submitted = $this->actAs($this->author)->postJson($this->submitUrl())->assertOk()->json();

        $this->assertSame($submitted, $this->getJson("/api/documents/{$this->document->id}/approval")->assertOk()->json());
    }
}
