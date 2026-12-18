<?php

namespace Tests\Feature;

use App\Audit\AuditLog;
use App\Enums\AuditEventType;
use App\Models\ApprovalInstance;
use App\Models\ApprovalStep;
use App\Models\AuditEvent;
use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\BuildsApprovals;
use Tests\TestCase;

class ApprovalDecisionTest extends TestCase
{
    use BuildsApprovals, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->onlyOwnDocuments();
        $this->setUpApprovals();
    }

    private function stepUrl(string $action, ?int $stepId = null, ?Document $document = null): string
    {
        return '/api/documents/'.($document ?? $this->document)->id.'/approval/steps/'.($stepId ?? $this->stepId()).'/'.$action;
    }

    public function test_approvals_walk_through_the_levels_and_approve_the_document(): void
    {
        $this->submit();

        $first = $this->actAs($this->first)->postJson($this->stepUrl('approve'), ['comment' => 'V poradku'])->assertOk();
        $first->assertJsonPath('data.status', 'in_approval')
            ->assertJsonPath('data.rounds.0.steps.0.status', 'approved')
            ->assertJsonPath('data.rounds.0.steps.0.comment', 'V poradku')
            ->assertJsonPath('data.rounds.0.steps.0.decided_by', ['id' => $this->first->id, 'name' => 'Prvni'])
            ->assertJsonPath('data.rounds.0.steps.1.status', 'active');
        $this->assertNotNull($first->json('data.rounds.0.steps.0.decided_at'));
        $this->assertNotNull($first->json('data.rounds.0.steps.1.activated_at'));

        $last = $this->actAs($this->second)->postJson($this->stepUrl('approve', $this->stepId(null, 2)))->assertOk();
        $last->assertJsonPath('data.status', 'approved')->assertJsonPath('data.rounds.0.status', 'approved')->assertJsonPath('data.rounds.0.steps.1.comment', null);
        $this->assertNotNull($last->json('data.rounds.0.finished_at'));
        $this->assertSame('approved', $this->document->fresh()?->status);
    }

    public function test_rejection_cancels_the_rest_and_the_document_becomes_rejected(): void
    {
        $this->submit();

        $response = $this->actAs($this->first)->postJson($this->stepUrl('reject'), ['comment' => 'Chybi priloha'])->assertOk();

        $response->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.rounds.0.status', 'rejected')
            ->assertJsonPath('data.rounds.0.steps.0.status', 'rejected')
            ->assertJsonPath('data.rounds.0.steps.0.comment', 'Chybi priloha')
            ->assertJsonPath('data.rounds.0.steps.1.status', 'cancelled')
            ->assertJsonPath('data.permissions', ['submit' => false, 'edit' => false, 'add_approver' => false]);
        $this->assertNotNull($response->json('data.rounds.0.finished_at'));
        $this->actAs($this->author)->getJson("/api/documents/{$this->document->id}/approval")->assertJsonPath('data.permissions', ['submit' => true, 'edit' => true, 'add_approver' => false]);
    }

    /**
     * @return array<string, array{0: mixed, 1: int}>
     */
    public static function rejectComments(): array
    {
        return [
            'missing' => [null, 422],
            'empty' => ['', 422],
            'blank' => ['     ', 422],
            'four chars' => ['abcd', 422],
            'five chars' => ['abcde', 200],
            'array' => [['abcde'], 422],
            'max length' => [str_repeat('a', 2000), 200],
            'too long' => [str_repeat('a', 2001), 422],
        ];
    }

    #[DataProvider('rejectComments')]
    public function test_reject_comment_rules(mixed $comment, int $status): void
    {
        $this->submit();

        $this->actAs($this->first)->postJson($this->stepUrl('reject'), $comment === null ? [] : ['comment' => $comment])->assertStatus($status);

        $this->assertSame($status === 200 ? 'rejected' : 'in_approval', $this->document->fresh()?->status);
    }

    public function test_approve_comment_is_optional_but_limited(): void
    {
        $this->submit();

        $this->actAs($this->first)->postJson($this->stepUrl('approve'), ['comment' => str_repeat('a', 2001)])->assertUnprocessable()->assertJsonValidationErrors('comment');
        $this->postJson($this->stepUrl('approve'), ['comment' => ['x']])->assertUnprocessable();
        $this->postJson($this->stepUrl('approve'), ['comment' => str_repeat('a', 2000)])->assertOk();
    }

    public function test_comments_are_stored_and_returned_verbatim_never_executed(): void
    {
        $this->submit();
        $payload = '<script>alert(1)</script> \'; DROP TABLE users; --';

        $this->actAs($this->first)->postJson($this->stepUrl('reject'), ['comment' => $payload])->assertOk()->assertJsonPath('data.rounds.0.steps.0.comment', $payload);
        $this->assertSame(1, User::query()->where('id', $this->first->id)->count());
    }

    public function test_only_a_listed_approver_of_the_step_may_decide(): void
    {
        $this->submit();

        foreach (['approve', 'reject'] as $action) {
            foreach ([$this->author, $this->admin, $this->second] as $user) {
                $this->actAs($user)->postJson($this->stepUrl($action), ['comment' => 'Nejaky komentar'])->assertForbidden();
            }
        }
        $this->assertSame('in_approval', $this->document->fresh()?->status);
        $this->assertSame('active', ApprovalStep::query()->findOrFail($this->stepId())->status->value);
    }

    public function test_admin_listed_as_approver_may_decide_but_admin_role_alone_is_not_enough(): void
    {
        $this->makeWorkflow($this->department, [['Vedouci', [$this->admin, $this->first]]]);
        $this->submit($this->document, $this->author);

        $this->actAs($this->admin)->postJson($this->stepUrl('approve'))->assertOk()->assertJsonPath('data.status', 'approved');
    }

    public function test_a_decision_is_final(): void
    {
        $this->submit();
        $this->actAs($this->first)->postJson($this->stepUrl('approve'))->assertOk();

        $this->postJson($this->stepUrl('approve'))->assertConflict();
        $this->postJson($this->stepUrl('reject'), ['comment' => 'Premyslel jsem to'])->assertConflict();
        $this->assertSame('approved', ApprovalStep::query()->findOrFail($this->stepId())->status->value);
    }

    public function test_decision_after_rejection_is_a_conflict_and_changes_nothing(): void
    {
        $this->submit();
        $this->actAs($this->first)->postJson($this->stepUrl('reject'), ['comment' => 'Zamitnuto'])->assertOk();

        $this->postJson($this->stepUrl('approve'))->assertConflict();
        $this->actAs($this->second)->postJson($this->stepUrl('approve', $this->stepId(null, 2)))->assertConflict();
        $this->assertSame('rejected', $this->document->fresh()?->status);
    }

    public function test_a_waiting_step_cannot_be_decided_early(): void
    {
        $this->submit();

        $this->actAs($this->second)->postJson($this->stepUrl('approve', $this->stepId(null, 2)))->assertConflict();
        $this->postJson($this->stepUrl('reject', $this->stepId(null, 2)), ['comment' => 'Predcasne'])->assertConflict();
        $this->assertSame('waiting', ApprovalStep::query()->findOrFail($this->stepId(null, 2))->status->value);
    }

    public function test_step_ids_of_other_documents_or_unknown_ids_cannot_be_used(): void
    {
        $other = $this->documentIn($this->department);
        $this->submit();
        $this->submit($other);

        $this->actAs($this->first)->postJson($this->stepUrl('approve', $this->stepId($other)))->assertNotFound();
        $this->postJson($this->stepUrl('approve', 999999))->assertNotFound();
        $this->postJson("/api/documents/{$this->document->id}/approval/steps/abc/approve")->assertNotFound();
        $this->assertSame('active', ApprovalStep::query()->findOrFail($this->stepId($other))->status->value);
    }

    public function test_an_approver_of_another_document_does_not_even_see_this_one(): void
    {
        $this->submit();
        $stranger = User::factory()->create();

        $this->actAs($stranger)->postJson($this->stepUrl('approve'))->assertNotFound();
        $this->getJson("/api/documents/{$this->document->id}/approval")->assertNotFound();
    }

    public function test_decisions_require_authentication_and_post(): void
    {
        $this->submit();

        $this->app['auth']->forgetGuards();
        $this->postJson($this->stepUrl('approve'))->assertUnauthorized();
        $this->actAs($this->first)->getJson($this->stepUrl('approve'))->assertStatus(405);
        $this->putJson($this->stepUrl('reject'))->assertStatus(405);
    }

    public function test_never_more_than_one_active_step_or_running_instance(): void
    {
        $this->submit();
        $this->approve($this->first);

        $this->assertSame(1, ApprovalStep::query()->where('status', 'active')->count());
        $this->assertSame(1, ApprovalInstance::query()->where('status', 'in_progress')->count());
    }

    public function test_failed_audit_write_rolls_the_whole_decision_back(): void
    {
        $this->submit();
        $this->app->bind(AuditLog::class, fn () => new class extends AuditLog
        {
            public function record(Request $request, AuditEventType $event, Document $document, array $context = []): AuditEvent
            {
                throw new RuntimeException('audit down');
            }
        });

        $this->actAs($this->first)->postJson($this->stepUrl('approve'))->assertStatus(500);

        $this->assertSame('active', ApprovalStep::query()->findOrFail($this->stepId())->status->value);
        $this->assertSame('waiting', ApprovalStep::query()->findOrFail($this->stepId(null, 2))->status->value);
        $this->assertSame('in_approval', $this->document->fresh()?->status);
    }

    public function test_failed_audit_write_rolls_the_submission_back(): void
    {
        $this->app->bind(AuditLog::class, fn () => new class extends AuditLog
        {
            public function record(Request $request, AuditEventType $event, Document $document, array $context = []): AuditEvent
            {
                throw new RuntimeException('audit down');
            }
        });

        $this->actAs($this->author)->postJson("/api/documents/{$this->document->id}/submit")->assertStatus(500);

        $this->assertSame('draft', $this->document->fresh()?->status);
        $this->assertSame(0, ApprovalInstance::query()->count());
        $this->assertSame(0, ApprovalStep::query()->count());
    }

    public function test_admin_adds_an_approver_to_the_active_step(): void
    {
        $this->submit();
        $extra = User::factory()->create(['name' => 'Zastup']);

        $response = $this->actAs($this->admin)->postJson($this->stepUrl('approvers'), ['user_id' => $extra->id])->assertOk();

        $this->assertEqualsCanonicalizing([$this->first->id, $extra->id], array_column($response->json('data.rounds.0.steps.0.approvers'), 'id'));
        $this->assertSame($this->admin->id, \DB::table('approval_step_approvers')->where('user_id', $extra->id)->value('added_by'));
        $this->assertNull(\DB::table('approval_step_approvers')->where('user_id', $this->first->id)->value('added_by'));
        $this->actAs($extra)->postJson($this->stepUrl('approve'))->assertOk();
    }

    public function test_added_approver_rules(): void
    {
        $this->submit();
        $extra = User::factory()->create();
        $url = $this->stepUrl('approvers');

        $this->actAs($this->author)->postJson($url, ['user_id' => $extra->id])->assertForbidden();
        $this->actAs($this->first)->postJson($url, ['user_id' => $extra->id])->assertForbidden();
        $this->actAs($this->admin)->postJson($url, ['user_id' => $this->author->id])->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->postJson($url, ['user_id' => $this->first->id])->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->postJson($url, ['user_id' => 999999])->assertUnprocessable();
        $this->postJson($url, ['user_id' => 'x'])->assertUnprocessable();
        $this->postJson($url, [])->assertUnprocessable();
        $this->postJson($this->stepUrl('approvers', $this->stepId(null, 2)), ['user_id' => $extra->id])->assertConflict();
        $this->postJson("/api/documents/{$this->document->id}/approval/steps/999999/approvers", ['user_id' => $extra->id])->assertNotFound();
        $this->assertSame(1, \DB::table('approval_step_approvers')->where('approval_step_id', $this->stepId())->count());
    }

    public function test_the_submitter_cannot_be_added_as_an_approver(): void
    {
        $this->makeWorkflow($this->department, [['Vedouci', [$this->first]]]);
        $this->submit($this->document, $this->admin);

        $this->actAs($this->admin)->postJson($this->stepUrl('approvers'), ['user_id' => $this->admin->id])->assertUnprocessable()->assertJsonValidationErrors('user_id');
    }

    public function test_approvers_cannot_be_added_to_a_finished_approval(): void
    {
        $this->submit();
        $this->actAs($this->first)->postJson($this->stepUrl('reject'), ['comment' => 'Zamitnuto'])->assertOk();

        $this->actAs($this->admin)->postJson($this->stepUrl('approvers'), ['user_id' => $this->second->id])->assertConflict();
    }
}
