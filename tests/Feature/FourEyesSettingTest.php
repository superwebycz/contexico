<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\Enums\DocumentStatus;
use App\Models\AuditEvent;
use App\Settings\AppSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsApprovals;
use Tests\Concerns\BuildsDocuments;
use Tests\TestCase;

class FourEyesSettingTest extends TestCase
{
    use BuildsApprovals, BuildsDocuments, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpApprovals();
    }

    private function switchFourEyes(bool $on): void
    {
        $this->actAs($this->admin)->putJson('/api/admin/settings', ['four_eyes' => $on])->assertOk()->assertJsonPath('data.four_eyes', $on);
    }

    public function test_four_eyes_is_on_by_default_and_only_the_admin_reads_or_changes_it(): void
    {
        $this->actAs($this->admin)->getJson('/api/admin/settings')->assertOk()->assertExactJson(['data' => ['four_eyes' => true, 'appearance' => ['theme' => 'teal'], 'our_company' => [], 'default_locale' => null], 'meta' => ['install_locale' => 'cs']]);

        $this->actAs($this->author)->getJson('/api/admin/settings')->assertForbidden();
        $this->actAs($this->author)->putJson('/api/admin/settings', ['four_eyes' => false])->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', '')->getJson('/api/admin/settings')->assertUnauthorized();
        $this->assertTrue(app(AppSettings::class)->fourEyes());
    }

    public function test_input_is_validated(): void
    {
        foreach ([[], ['four_eyes' => null], ['four_eyes' => 'ne'], ['four_eyes' => 1], ['four_eyes' => [true]]] as $body) {
            $this->actAs($this->admin)->putJson('/api/admin/settings', $body)->assertStatus(422)->assertJsonValidationErrors('four_eyes');
        }
        $this->actAs($this->admin)->postJson('/api/admin/settings', ['four_eyes' => false])->assertStatus(405);
    }

    public function test_change_is_stored_and_audited_once(): void
    {
        $this->switchFourEyes(false);
        $this->switchFourEyes(false);

        $this->assertFalse(app(AppSettings::class)->fourEyes());
        $this->assertSame($this->admin->id, DB::table('settings')->where('key', 'four_eyes')->value('updated_by'));
        $event = AuditEvent::query()->where('event', AuditEventType::SettingsUpdated->value)->sole();
        $this->assertSame(['key' => 'four_eyes', 'previous' => true, 'value' => false], $event->context, 'Saving the same value again is not a change.');
        $this->assertSame($this->admin->id, $event->actor_id);
    }

    public function test_with_four_eyes_on_the_author_as_the_only_approver_blocks_the_submission(): void
    {
        $this->makeWorkflow($this->department, [['Úroveň 1', [$this->author]]]);

        $this->actAs($this->author)->postJson("/api/documents/{$this->document->id}/submit")
            ->assertStatus(422)->assertJsonValidationErrors('workflow');
        $this->assertSame(DocumentStatus::Draft->value, $this->document->refresh()->status);
    }

    public function test_with_four_eyes_off_the_author_approves_own_document_when_the_workflow_names_them(): void
    {
        $this->switchFourEyes(false);
        $this->makeWorkflow($this->department, [['Úroveň 1', [$this->author]]]);

        $this->submit();
        $approval = $this->actAs($this->author)->getJson("/api/documents/{$this->document->id}/approval")->assertOk()->json('data');
        $this->assertTrue($approval['rounds'][0]['steps'][0]['can_decide']);
        $this->approve($this->author);

        $this->assertSame(DocumentStatus::Approved->value, $this->document->refresh()->status);
    }

    public function test_with_four_eyes_off_the_author_stays_among_other_approvers(): void
    {
        $this->switchFourEyes(false);
        $this->makeWorkflow($this->department, [['Úroveň 1', [$this->author, $this->first]]]);

        $this->submit();

        $approvers = $this->actAs($this->first)->getJson("/api/documents/{$this->document->id}/approval")->json('data.rounds.0.steps.0.approvers');
        $this->assertEqualsCanonicalizing([$this->author->id, $this->first->id], array_column($approvers, 'id'));
    }

    public function test_switching_the_rule_on_again_stops_the_author_from_deciding_a_running_approval(): void
    {
        $this->switchFourEyes(false);
        $this->makeWorkflow($this->department, [['Úroveň 1', [$this->author, $this->first]]]);
        $this->submit();
        $this->switchFourEyes(true);

        $this->assertFalse($this->actAs($this->author)->getJson("/api/documents/{$this->document->id}/approval")->json('data.rounds.0.steps.0.can_decide'));
        $this->actAs($this->author)->postJson("/api/documents/{$this->document->id}/approval/steps/{$this->stepId()}/approve")->assertForbidden();
        $this->approve($this->first);
        $this->assertSame(DocumentStatus::Approved->value, $this->document->refresh()->status);
    }

    public function test_admin_may_add_the_author_as_an_approver_only_with_four_eyes_off(): void
    {
        $this->submit();
        $uri = "/api/documents/{$this->document->id}/approval/steps/{$this->stepId()}/approvers";

        $this->actAs($this->admin)->postJson($uri, ['user_id' => $this->author->id])->assertStatus(422)->assertJsonValidationErrors('user_id');

        $this->switchFourEyes(false);
        $this->actAs($this->admin)->postJson($uri, ['user_id' => $this->author->id])->assertOk();
        $this->approve($this->author);
        $this->assertSame(1, AuditEvent::query()->where('event', AuditEventType::StepApproved->value)->where('actor_id', $this->author->id)->count());
    }

    public function test_settings_page_is_admin_only(): void
    {
        $this->actingAs($this->author)->get('/settings')->assertForbidden();
        $this->actingAs($this->admin)->get('/settings')->assertOk()->assertSee('Pravidlo čtyř očí')->assertSee("'/admin/settings'", false);
    }
}
