<?php

namespace Tests\Feature;

use App\Classification\RuleEngine;
use App\Classification\RuleSubject;
use App\Classification\ValueConverter;
use App\Enums\DocumentStatus;
use App\Enums\FieldType;
use App\Models\DocumentTypeField;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsApprovals;
use Tests\Concerns\BuildsClassification;
use Tests\Concerns\BuildsDocuments;
use Tests\TestCase;

class DeactivationEffectsTest extends TestCase
{
    use BuildsApprovals, BuildsClassification, BuildsDocuments, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpApprovals();
    }

    private function deactivate(User $user): void
    {
        $this->actAs($this->admin)->postJson("/api/admin/users/{$user->id}/deactivate")->assertOk();
        $user->refresh();
    }

    public function test_impact_tells_a_sole_approver_from_one_of_several(): void
    {
        $backup = User::factory()->create();
        $this->makeWorkflow($this->department, [['Vedouci', [$this->first, $backup]], ['Reditel', [$this->second]]]);
        $this->submit();
        $other = $this->documentIn($this->department);
        $this->makeWorkflow($this->department, [['Vedouci', [$this->first]]]);
        $this->submit($other);

        $impact = $this->actAs($this->admin)->getJson("/api/admin/users/{$this->first->id}/impact")->json('data');

        $this->assertSame(1, $impact['sole_approver_steps']);
        $this->assertSame(1, $impact['shared_approver_steps']);
        $this->assertSame(1, $impact['workflow_levels']);
        $this->assertSame(1, $impact['workflow_levels_without_approver']);
        $this->assertSame(0, $this->actAs($this->admin)->getJson("/api/admin/users/{$this->second->id}/impact")->json('data.sole_approver_steps'), 'Waiting steps are not active yet.');
    }

    public function test_submission_skips_inactive_approvers_and_refuses_a_level_left_empty(): void
    {
        $backup = User::factory()->create(['name' => 'Zástupce']);
        $this->makeWorkflow($this->department, [['Vedouci', [$this->first, $backup]], ['Reditel', [$this->second]]]);
        $this->deactivate($this->first);

        $this->submit();
        $approvers = $this->actAs($this->author)->getJson("/api/documents/{$this->document->id}/approval")->json('data.rounds.0.steps.0.approvers');
        $this->assertSame([$backup->id], array_column($approvers, 'id'));

        $this->deactivate($this->second);
        $other = $this->documentIn($this->department);
        $this->actAs($this->author)->postJson("/api/documents/{$other->id}/submit")->assertStatus(422)
            ->assertJsonPath('errors.workflow.0', __('dms.approval.errors.level_without_active_approver', ['level' => 2, 'name' => 'Reditel', 'reasons' => __('dms.approval.errors.reason_inactive')]));
        $this->assertSame(DocumentStatus::Draft->value, $other->refresh()->status);
    }

    public function test_the_reason_names_both_the_four_eyes_rule_and_the_inactive_user(): void
    {
        $this->makeWorkflow($this->department, [['Vedouci', [$this->author, $this->first]]]);
        $this->deactivate($this->first);

        $this->actAs($this->author)->postJson("/api/documents/{$this->document->id}/submit")->assertStatus(422)
            ->assertJsonPath('errors.workflow.0', __('dms.approval.errors.level_without_active_approver', ['level' => 1, 'name' => 'Vedouci', 'reasons' => __('dms.approval.errors.reason_author').', '.__('dms.approval.errors.reason_inactive')]));
    }

    public function test_workflow_with_an_inactive_user_is_refused_with_the_name(): void
    {
        $this->deactivate($this->second);

        $this->actAs($this->admin)->putJson("/api/departments/{$this->department->id}/workflow", ['levels' => [['level_order' => 1, 'name' => 'Jedna', 'approvers' => [$this->first->id, $this->second->id]]]])
            ->assertStatus(422)->assertJsonPath('errors', ['levels.0.approvers' => [__('dms.users.errors.inactive_users', ['names' => 'Druhy'])]]);

        $levels = $this->actAs($this->admin)->getJson("/api/departments/{$this->department->id}/workflow")->json('data.levels');
        $this->assertSame([['id' => $this->second->id, 'name' => 'Druhy', 'active' => false]], $levels[1]['approvers'], 'The existing definition stays and marks the user.');
    }

    public function test_a_stuck_step_is_listed_and_an_added_active_approver_finishes_it(): void
    {
        $this->submit();
        $this->assertSame([], $this->actAs($this->admin)->getJson('/api/admin/approvals/stuck')->assertOk()->json('data'));

        $this->deactivate($this->first);
        $stuck = $this->actAs($this->admin)->getJson('/api/admin/approvals/stuck')->assertOk()->json('data');
        $this->assertCount(1, $stuck);
        $this->assertSame(['id' => $this->document->id, 'name' => $this->document->name], $stuck[0]['document']);
        $this->assertSame(['id' => $this->stepId(), 'name' => 'Vedouci', 'level_order' => 1], $stuck[0]['step']);
        $this->assertSame(['id' => $this->department->id, 'name' => 'Finance'], $stuck[0]['department']);
        $this->assertNotNull($stuck[0]['waiting_since']);

        $uri = "/api/documents/{$this->document->id}/approval/steps/{$this->stepId()}/approvers";
        $inactive = User::factory()->inactive()->create();
        $this->actAs($this->admin)->postJson($uri, ['user_id' => $inactive->id])->assertStatus(422)->assertJsonValidationErrors('user_id');
        $this->actAs($this->admin)->postJson($uri, ['user_id' => $this->author->id])->assertStatus(422)->assertJsonValidationErrors('user_id');
        $helper = User::factory()->create();
        $this->actAs($this->admin)->postJson($uri, ['user_id' => $helper->id])->assertOk();

        $this->assertSame([], $this->actAs($this->admin)->getJson('/api/admin/approvals/stuck')->json('data'));
        $this->approve($helper);
        $this->approve($this->second, 2);
        $this->assertSame(DocumentStatus::Approved->value, $this->document->refresh()->status);
    }

    public function test_assignment_and_rules_accept_only_active_users_and_rules_with_inactive_users_are_skipped(): void
    {
        $inactive = User::factory()->inactive()->create();
        $targets = $this->ruleTargets();

        $this->actAs($this->admin)->postJson('/api/classification-rules', [
            'name' => 'Faktury', 'enabled' => true, 'document_type_id' => $targets['type']->id, 'assign_to_user_id' => $inactive->id,
            'conditions' => [['source' => 'text', 'operator' => 'contains_any', 'value' => 'faktura', 'negate' => false]],
        ])->assertStatus(422)->assertJsonValidationErrors('assign_to_user_id');

        $rule = $this->classificationRule('Faktury', [['text', 'contains_any', 'faktura']], ['document_type_id' => $targets['type']->id, 'assign_to_user_id' => $this->first->id]);
        $this->deactivate($this->first);

        $result = app(RuleEngine::class)->evaluate(new RuleSubject('a.pdf', 'faktura'))['results'][0];
        $this->assertSame([$rule->id, 'skipped', 'inactive_user'], [$result['rule']->id, $result['result'], $result['reason']]);
        $this->assertSame(__('dms.classification.skip_reasons.inactive_user'), __('dms.classification.skip_reasons.'.$result['reason']));
    }

    public function test_an_existing_inactive_user_value_stays_but_a_new_one_is_refused(): void
    {
        $type = $this->makeType([['key' => 'owner', 'name' => 'Vlastník', 'data_type' => 'user_ref', 'required' => true, 'options' => null]]);
        $document = $this->makeDocument($this->author, $type, ['owner' => $this->first->id]);
        $document->forceFill(['department_id' => $this->department->id])->save();
        $this->deactivate($this->first);
        $uri = "/api/documents/{$document->id}";

        $this->actAs($this->author)->putJson($uri, ['name' => 'Přejmenovaný', 'department_id' => $this->department->id, 'metadata' => ['owner' => $this->first->id]])->assertOk();
        $this->assertSame($this->first->id, $document->refresh()->metadata['owner']);

        $this->deactivate($this->second);
        $this->actAs($this->author)->putJson($uri, ['name' => 'Přejmenovaný', 'department_id' => $this->department->id, 'metadata' => ['owner' => $this->second->id]])->assertStatus(422)->assertJsonValidationErrors('metadata.owner');
        $this->actAs($this->author)->postJson('/api/documents', $this->documentPayload($type, $this->department, ['metadata' => ['owner' => $this->first->id]]))->assertStatus(422)->assertJsonValidationErrors('metadata.owner');

        $field = new DocumentTypeField(['key' => 'u', 'name' => 'U', 'data_type' => FieldType::UserRef, 'required' => false]);
        $this->assertNull(app(ValueConverter::class)->convert($field, 'Prvni'), 'Suggestions never propose an inactive user.');
        $this->assertSame($this->author->id, app(ValueConverter::class)->convert($field, 'Autor')['value'] ?? null);
    }
}
