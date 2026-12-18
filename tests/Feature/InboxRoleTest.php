<?php

namespace Tests\Feature;

use App\Enums\InboxItemStatus;
use App\Models\Department;
use App\Models\DocumentType;
use App\Models\InboxItem;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsDocuments;
use Tests\Concerns\BuildsInbox;
use Tests\TestCase;

/**
 * Milestone 14, part D: Příchozí only for the administrator and the roles that process incoming items;
 * filing only into a type the role allows.
 */
class InboxRoleTest extends TestCase
{
    use BuildsDocuments, BuildsInbox, RefreshDatabase;

    private User $admin;

    private User $worker;

    private User $outsider;

    private DocumentType $invoice;

    private DocumentType $contract;

    private InboxItem $item;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->admin = User::factory()->admin()->create();
        $this->invoice = $this->makeType();
        $this->contract = $this->makeType();
        $clerk = Role::query()->create(['name' => 'Podatelna', 'name_key' => 'podatelna', 'can_process_inbox' => true]);
        $clerk->documentTypes()->sync([$this->invoice->id]);
        $reader = Role::query()->create(['name' => 'Čtenář', 'name_key' => 'ctenar']);
        $this->worker = User::factory()->create(['role_id' => $clerk->id]);
        $this->outsider = User::factory()->create(['role_id' => $reader->id]);
        $this->item = $this->newItem();
        $this->item->forceFill(['assigned_to' => $this->worker->id, 'assigned_by' => $this->admin->id, 'assigned_at' => now()])->save();
    }

    public function test_a_role_without_incoming_items_sees_no_incoming_at_all(): void
    {
        $foreign = $this->newItem('cizi.pdf');
        $foreign->forceFill(['assigned_to' => $this->outsider->id])->save();
        Sanctum::actingAs($this->outsider);

        foreach ([['GET', '/api/inbox'], ['GET', "/api/inbox/$foreign->id"], ['GET', '/api/inbox/999999'], ['GET', "/api/inbox/$foreign->id/file"], ['GET', "/api/inbox/$foreign->id/suggestion"],
            ['GET', "/api/inbox/$foreign->id/field-suggestions?document_type_id={$this->invoice->id}"], ['POST', "/api/inbox/$foreign->id/convert"], ['POST', "/api/inbox/$foreign->id/reclassify"]] as [$method, $uri]) {
            $this->json($method, $uri, $this->documentPayload($this->invoice))->assertForbidden();
        }
        $this->getJson('/api/me')->assertOk()->assertJsonPath('data.can_process_inbox', false)->assertJsonPath('meta.inbox_new', 0);
        $this->actingAs($this->outsider, 'web')->get('/inbox')->assertForbidden();
        $this->actingAs($this->outsider, 'web')->get("/inbox/$foreign->id")->assertForbidden();
        $this->assertSame(InboxItemStatus::New, $foreign->refresh()->status);
    }

    public function test_a_processing_role_files_only_into_a_type_it_allows(): void
    {
        Sanctum::actingAs($this->worker);
        $this->getJson('/api/me')->assertJsonPath('data.can_process_inbox', true)->assertJsonPath('meta.inbox_new', 1);
        $this->getJson('/api/inbox')->assertOk()->assertJsonPath('data.0.id', $this->item->id);
        $this->assertSame([$this->invoice->id], array_column((array) $this->getJson('/api/document-types?active=1')->json('data'), 'id'), 'The type choice offers only allowed types.');

        $department = Department::factory()->create();
        $this->postJson("/api/inbox/{$this->item->id}/convert", $this->documentPayload($this->contract, $department))->assertUnprocessable()
            ->assertJsonPath('errors.document_type_id.0', __('dms.validation.type_not_allowed'));
        $this->assertSame(InboxItemStatus::New, $this->item->refresh()->status);
        $this->postJson("/api/inbox/{$this->item->id}/convert", $this->documentPayload($this->invoice, $department))->assertCreated();
    }

    public function test_items_go_only_to_someone_who_processes_incoming_items_and_the_administrator_always_may(): void
    {
        $other = $this->newItem('dalsi.pdf');
        Sanctum::actingAs($this->admin);

        $this->postJson("/api/inbox/$other->id/assign", ['user_id' => $this->outsider->id])->assertUnprocessable()
            ->assertJsonPath('errors.user_id.0', __('dms.inbox.errors_assign.cannot_process'));
        $this->postJson("/api/inbox/$other->id/assign", ['user_id' => $this->worker->id])->assertOk();
        $this->postJson("/api/inbox/$other->id/assign", ['user_id' => $this->admin->id])->assertOk();
        $this->getJson('/api/inbox')->assertOk()->assertJsonCount(2, 'data');
        $this->actingAs($this->admin, 'web')->get('/inbox')->assertOk();
    }

    public function test_menu_dashboard_and_suggestions_follow_the_role(): void
    {
        $this->actingAs($this->worker, 'web')->get('/dashboard')->assertOk()
            ->assertSee('x-show="user && user.can_process_inbox"', false)
            ->assertSee('x-data="inboxCard" x-show="show" x-cloak @dms-me.window="read($event.detail)"', false)
            ->assertSee('this.show = !!me.data.can_process_inbox;', false);
        $this->actingAs($this->worker, 'web')->get("/inbox/{$this->item->id}")->assertOk()->assertSee('suggestedTypeNotAllowed()', false);
    }
}
