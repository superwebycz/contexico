<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\Enums\DocumentStatus;
use App\Enums\InboxItemStatus;
use App\Models\ApprovalInstance;
use App\Models\AuditEvent;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentFile;
use App\Models\InboxItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\BuildsApprovals;
use Tests\Concerns\BuildsInbox;
use Tests\TestCase;

class InboxSubmitTest extends TestCase
{
    use BuildsApprovals, BuildsInbox, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->setUpApprovals();
    }

    private function assignedTo(User $user): InboxItem
    {
        $item = $this->newItem();
        $item->forceFill(['assigned_to' => $user->id, 'assigned_by' => $this->admin->id, 'assigned_at' => now()])->save();

        return $item;
    }

    public function test_filing_with_submit_sends_the_new_document_for_approval_in_the_same_step(): void
    {
        $item = $this->assignedTo($this->author);

        $response = $this->actAs($this->author)->postJson("/api/inbox/$item->id/convert", $this->documentPayload($this->makeType(), $this->department, ['name' => 'Faktura z Příchozích', 'submit' => true]))
            ->assertCreated()->assertJsonPath('data.status', 'converted');

        $document = Document::query()->findOrFail((int) $response->json('data.document_id'));
        $this->assertSame(DocumentStatus::InApproval->value, $document->status);
        $this->assertSame($this->author->id, $document->created_by);
        $this->assertSame(InboxItemStatus::Converted, $item->refresh()->status);

        $instance = ApprovalInstance::query()->where('document_id', $document->id)->sole();
        $this->assertSame([1, $this->author->id, $this->department->id], [$instance->round, $instance->submitted_by, $instance->department_id]);
        $this->assertSame([[1, 'active', [$this->first->id]], [2, 'waiting', [$this->second->id]]], $instance->steps()->orderBy('level_order')->get()
            ->map(fn ($step) => [$step->level_order, $step->status->value, $step->approvers()->pluck('users.id')->all()])->all(), 'The same steps as POST /documents/{id}/submit.');

        $events = AuditEvent::query()->where('actor_id', $this->author->id)->orderBy('id')->pluck('event')->all();
        $this->assertSame([AuditEventType::DocumentCreated->value, AuditEventType::FileUploaded->value, AuditEventType::InboxItemConverted->value, AuditEventType::DocumentSubmitted->value], $events);

        $this->actAs($this->first)->getJson('/api/approvals/pending')->assertOk()->assertJsonPath('data.0.document.id', $document->id);
    }

    public function test_without_submit_the_filed_document_stays_a_draft(): void
    {
        $item = $this->assignedTo($this->author);

        $response = $this->actAs($this->author)->postJson("/api/inbox/$item->id/convert", $this->documentPayload($this->makeType(), $this->department, ['submit' => false]))->assertCreated();

        $this->assertSame(DocumentStatus::Draft->value, Document::query()->findOrFail((int) $response->json('data.document_id'))->status);
        $this->assertSame(0, ApprovalInstance::query()->count());
    }

    public function test_when_the_document_cannot_be_submitted_nothing_is_filed(): void
    {
        $item = $this->assignedTo($this->author);
        $withoutWorkflow = Department::factory()->create();
        $onlyTheAuthor = Department::factory()->create();
        $this->makeWorkflow($onlyTheAuthor, [['Sama sebe', [$this->author]]]);
        $type = $this->makeType();
        $this->actAs($this->author);

        $this->postJson("/api/inbox/$item->id/convert", $this->documentPayload($type, $withoutWorkflow, ['submit' => true]))->assertUnprocessable()
            ->assertJsonPath('errors.workflow.0', 'Oddělení dokladu nemá schvalovací workflow, doklad nelze odeslat ke schválení.');
        $this->postJson("/api/inbox/$item->id/convert", $this->documentPayload($type, $onlyTheAuthor, ['submit' => true]))->assertUnprocessable()
            ->assertJsonPath('errors.workflow.0', 'Úroveň 1 (Sama sebe) nemá po vyloučení autora a odesílatele žádného schvalovatele (pravidlo čtyř očí; lze vypnout v Administrace → Nastavení).');
        $this->postJson("/api/inbox/$item->id/convert", $this->documentPayload($type, $this->department, ['submit' => 'ano']))->assertUnprocessable()->assertJsonValidationErrors('submit');

        $item->refresh();
        $this->assertSame(InboxItemStatus::New, $item->status);
        $this->assertNull($item->document_id);
        $this->assertSame(1, Document::query()->count(), 'Only the document of the approval fixture.');
        $this->assertSame(0, DocumentFile::query()->where('storage_key', $item->storage_key)->count());
        $this->assertSame(0, ApprovalInstance::query()->count());
        $this->assertSame(0, AuditEvent::query()->whereIn('event', [AuditEventType::InboxItemConverted->value, AuditEventType::DocumentSubmitted->value])->count());

        $this->postJson("/api/inbox/$item->id/convert", $this->documentPayload($type, $withoutWorkflow))->assertCreated();
        $this->assertSame(InboxItemStatus::Converted, $item->refresh()->status, 'Filing as a draft still works for the same item.');
    }
}
