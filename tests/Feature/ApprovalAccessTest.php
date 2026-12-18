<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsApprovals;
use Tests\TestCase;

class ApprovalAccessTest extends TestCase
{
    use BuildsApprovals, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->onlyOwnDocuments();
        \Storage::fake('documents');
        $this->setUpApprovals();
    }

    /**
     * @return list<string>
     */
    private function readUrls(Document $document, int $fileId): array
    {
        return ["/api/documents/{$document->id}", "/api/documents/{$document->id}/approval", "/api/documents/{$document->id}/files/$fileId"];
    }

    private function withFile(): int
    {
        $this->actAs($this->author)->postFile($this->document, self::upload('sample.txt'))->assertCreated();

        return $this->document->files()->firstOrFail()->id;
    }

    public function test_approvers_see_the_document_only_after_it_enters_their_chain(): void
    {
        $fileId = $this->withFile();

        foreach ($this->readUrls($this->document, $fileId) as $url) {
            $this->actAs($this->first)->getJson($url)->assertNotFound();
        }

        $this->submit();

        foreach ([$this->first, $this->second] as $approver) {
            foreach ($this->readUrls($this->document, $fileId) as $url) {
                $this->actAs($approver)->get($url, ['Accept' => 'application/json'])->assertOk();
            }
        }
    }

    public function test_users_outside_the_chain_get_404_everywhere(): void
    {
        $fileId = $this->withFile();
        $this->submit();
        $stranger = User::factory()->create();

        foreach ($this->readUrls($this->document, $fileId) as $url) {
            $this->actAs($stranger)->getJson($url)->assertNotFound();
        }
        $this->postJson("/api/documents/{$this->document->id}/submit")->assertNotFound();
        $this->postJson("/api/documents/{$this->document->id}/approval/steps/{$this->stepId()}/approve")->assertNotFound();
        $this->assertSame([], $this->getJson('/api/documents')->json('data'));
        $this->assertSame([], $this->getJson('/api/approvals/pending')->json('data'));
    }

    public function test_a_past_approver_keeps_seeing_the_document_and_its_history(): void
    {
        $this->submit();
        $this->actAs($this->first)->postJson("/api/documents/{$this->document->id}/approval/steps/{$this->stepId()}/reject", ['comment' => 'Zamitnuto'])->assertOk();
        $this->actAs($this->author)->putJson("/api/documents/{$this->document->id}", ['name' => 'Opraveno', 'department_id' => $this->department->id])->assertOk();
        $this->makeWorkflow($this->department, [['Nova', [$this->admin]]]);
        $this->submit();

        $this->actAs($this->first)->getJson("/api/documents/{$this->document->id}")->assertOk()->assertJsonPath('data.name', 'Opraveno');
        $this->getJson("/api/documents/{$this->document->id}/approval")->assertOk()->assertJsonCount(2, 'data.rounds');
    }

    public function test_an_approver_added_by_the_admin_gains_visibility(): void
    {
        $this->submit();
        $extra = User::factory()->create();
        $this->actAs($extra)->getJson("/api/documents/{$this->document->id}")->assertNotFound();

        $this->actAs($this->admin)->postJson("/api/documents/{$this->document->id}/approval/steps/{$this->stepId()}/approvers", ['user_id' => $extra->id])->assertOk();

        $this->actAs($extra)->getJson("/api/documents/{$this->document->id}")->assertOk();
    }

    public function test_approvers_cannot_edit_or_manage_attachments(): void
    {
        $fileId = $this->withFile();
        $this->submit();
        $this->actAs($this->author)->postJson("/api/documents/{$this->document->id}/approval/steps/{$this->stepId()}/reject", ['comment' => 'Nejaky duvod'])->assertForbidden();
        $this->actAs($this->first)->postJson("/api/documents/{$this->document->id}/approval/steps/{$this->stepId()}/reject", ['comment' => 'Zamitnuto'])->assertOk();

        $this->putJson("/api/documents/{$this->document->id}", ['name' => 'Hack', 'department_id' => $this->department->id])->assertForbidden();
        $this->postFile($this->document, self::upload('sample.txt'))->assertForbidden();
        $this->deleteJson("/api/documents/{$this->document->id}/files/$fileId")->assertForbidden();
        $this->assertNotSame('Hack', $this->document->fresh()?->name);
        $this->assertSame(1, $this->document->activeFiles()->count());
    }

    public function test_the_author_cannot_approve_and_visible_non_authors_cannot_submit(): void
    {
        $this->submit();

        $this->actAs($this->author)->postJson("/api/documents/{$this->document->id}/approval/steps/{$this->stepId()}/approve")->assertForbidden();
        $this->actAs($this->second)->postJson("/api/documents/{$this->document->id}/submit")->assertForbidden();
    }

    public function test_the_approver_list_shows_documents_of_the_chain_and_the_status_filter_works(): void
    {
        $this->submit();
        $own = User::factory()->create();
        $this->documentIn($this->department, $own);

        $ids = fn (User $user, string $query = '') => array_column($this->actAs($user)->getJson('/api/documents'.$query)->assertOk()->json('data'), 'id');

        $this->assertSame([$this->document->id], $ids($this->first));
        $this->assertSame([$this->document->id], $ids($this->first, '?status=in_approval'));
        $this->assertSame([], $ids($this->first, '?status=draft'));
        $this->assertCount(2, $ids($this->admin));
        $this->assertSame([], $ids($this->first, '?status=approved'));
        $this->actAs($this->first)->getJson('/api/documents?created_by='.$this->author->id)->assertUnprocessable();
    }

    public function test_document_is_listed_once_even_with_several_rounds_and_steps(): void
    {
        $this->submit();
        $this->actAs($this->first)->postJson("/api/documents/{$this->document->id}/approval/steps/{$this->stepId()}/reject", ['comment' => 'Zamitnuto'])->assertOk();
        $this->submit();

        $this->assertCount(1, $this->actAs($this->first)->getJson('/api/documents')->json('data'));
        $this->assertSame(1, $this->getJson('/api/documents')->json('meta.total'));
    }

    public function test_pending_lists_only_my_active_tasks_ordered_by_waiting_time(): void
    {
        $second = $this->documentIn($this->department);
        $this->submit();
        $this->travel(5)->minutes();
        $this->submit($second);

        $response = $this->actAs($this->first)->getJson('/api/approvals/pending')->assertOk();

        $this->assertSame([$this->document->id, $second->id], array_column(array_column($response->json('data'), 'document'), 'id'));
        $this->assertSame(2, $response->json('meta.total'));
        $response->assertJsonPath('data.0.step.level_order', 1)->assertJsonPath('data.0.step.name', 'Vedouci')->assertJsonPath('data.0.round', 1)
            ->assertJsonPath('data.0.document.author', ['id' => $this->author->id, 'name' => 'Autor'])
            ->assertJsonPath('data.0.document.department.name', 'Finance')
            ->assertJsonStructure(['data' => [['document' => ['id', 'name', 'status', 'document_type' => ['id', 'name'], 'department' => ['id', 'name'], 'author' => ['id', 'name']], 'step' => ['id', 'level_order', 'name', 'activated_at'], 'round']], 'links', 'meta']);
        $this->assertSame([], $this->actAs($this->second)->getJson('/api/approvals/pending')->json('data'));
        $this->assertSame([], $this->actAs($this->admin)->getJson('/api/approvals/pending')->json('data'));
        $this->assertSame([], $this->actAs($this->author)->getJson('/api/approvals/pending')->json('data'));
    }

    public function test_pending_follows_the_active_level_and_disappears_after_a_decision(): void
    {
        $this->submit();
        $this->approve($this->first);

        $this->assertSame(0, $this->actAs($this->first)->getJson('/api/approvals/pending')->json('meta.total'));
        $this->assertSame(1, $this->actAs($this->second)->getJson('/api/approvals/pending')->json('meta.total'));

        $this->approve($this->second, 2);
        $this->assertSame(0, $this->actAs($this->second)->getJson('/api/approvals/pending')->json('meta.total'));
    }

    public function test_pending_paginates_and_validates_paging(): void
    {
        foreach (range(1, 3) as $ignored) {
            $this->submit($this->documentIn($this->department));
        }

        $this->actAs($this->first)->getJson('/api/approvals/pending?per_page=2')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.last_page', 2);
        $this->getJson('/api/approvals/pending?per_page=2&page=2')->assertJsonCount(1, 'data');
        foreach (['per_page=0', 'per_page=101', 'per_page=abc', 'page=0', 'page=x'] as $query) {
            $this->getJson('/api/approvals/pending?'.$query)->assertUnprocessable();
        }
        $this->getJson('/api/approvals/pending?per_page=100')->assertOk();
    }

    public function test_pending_requires_authentication_and_get(): void
    {
        $this->getJson('/api/approvals/pending')->assertUnauthorized();
        $this->actAs($this->first)->postJson('/api/approvals/pending')->assertStatus(405);
    }

    public function test_pending_count_uses_the_logged_in_user_and_ignores_user_id_in_the_query(): void
    {
        $this->submit();

        $this->actAs($this->second)->getJson('/api/approvals/pending?user_id='.$this->first->id)->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_per_task_permissions_are_reported_for_the_current_user(): void
    {
        $this->submit();
        $url = "/api/documents/{$this->document->id}/approval";

        $this->actAs($this->first)->getJson($url)->assertJsonPath('data.rounds.0.steps.0.can_decide', true)->assertJsonPath('data.rounds.0.steps.1.can_decide', false)->assertJsonPath('data.permissions.edit', false);
        $this->actAs($this->second)->getJson($url)->assertJsonPath('data.rounds.0.steps.0.can_decide', false)->assertJsonPath('data.rounds.0.steps.1.can_decide', false);
        $this->actAs($this->admin)->getJson($url)->assertJsonPath('data.permissions.add_approver', true)->assertJsonPath('data.rounds.0.steps.0.can_decide', false);
        $this->actAs($this->author)->getJson($url)->assertJsonPath('data.permissions.add_approver', false)->assertJsonPath('data.permissions.submit', false);
    }

    public function test_approval_of_a_never_submitted_document_is_empty(): void
    {
        $this->actAs($this->author)->getJson("/api/documents/{$this->document->id}/approval")->assertOk()
            ->assertJsonPath('data.rounds', [])->assertJsonPath('data.permissions', ['submit' => true, 'edit' => true, 'add_approver' => false]);
    }
}
