<?php

namespace Tests\Feature;

use App\Audit\AuditLog;
use App\Enums\AuditEventType;
use App\Models\AuditEvent;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentFile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Tests\Concerns\BuildsDocuments;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    use BuildsDocuments, RefreshDatabase;

    private User $user;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('documents');
        $this->user = User::factory()->create();
        $this->token = $this->user->createToken('t')->plainTextToken;
        $this->withToken($this->token)->withServerVariables(['REMOTE_ADDR' => '203.0.113.7']);
    }

    private function lastEvent(): AuditEvent
    {
        return AuditEvent::query()->latest('id')->firstOrFail();
    }

    private function assertEvent(string $event, Document $document): AuditEvent
    {
        $audit = $this->lastEvent();

        $this->assertSame($event, $audit->event);
        $this->assertSame($this->user->id, $audit->actor_id);
        $this->assertSame('document', $audit->subject_type);
        $this->assertSame($document->id, $audit->subject_id);
        $this->assertSame('203.0.113.7', $audit->ip_address);
        $this->assertNotNull($audit->created_at);

        return $audit;
    }

    private function createDocument(): Document
    {
        $id = (int) $this->postJson('/api/documents', $this->documentPayload($this->makeType()))->assertCreated()->json('data.id');

        return Document::findOrFail($id);
    }

    private function uploadFile(Document $document): DocumentFile
    {
        $id = (int) $this->post("/api/documents/{$document->id}/files", ['file' => self::upload('sample.pdf', 'Smlouva.pdf')], ['Accept' => 'application/json'])->assertCreated()->json('data.id');

        return DocumentFile::findOrFail($id);
    }

    public function test_document_created_is_recorded(): void
    {
        $document = $this->createDocument();

        $audit = $this->assertEvent('document.created', $document);
        $this->assertSame(['document_type_id' => $document->document_type_id, 'type_version' => 1, 'department_id' => $document->department_id, 'name' => $document->name, 'metadata' => $document->metadata], $audit->context, 'Initial values for the administrator audit of the document (M8, user decision).');
        $this->assertDatabaseCount('audit_events', 1);
    }

    public function test_document_updated_records_the_changed_keys_with_previous_and_new_values(): void
    {
        $document = $this->createDocument();
        $department = Department::factory()->create();

        $this->putJson("/api/documents/{$document->id}", ['name' => 'Nový název', 'department_id' => $department->id, 'metadata' => ['invoice_number' => 'FV-1', 'quantity' => 42, 'payment_method' => 'cash']])->assertOk();

        $audit = $this->assertEvent('document.updated', $document);
        $this->assertSame(['changed' => ['name', 'department_id', 'metadata.payment_method', 'metadata.quantity'], 'changes' => [
            ['field' => 'name', 'from' => 'Faktura FV-1', 'to' => 'Nový název'],
            ['field' => 'department_id', 'from' => $document->department_id, 'to' => $department->id],
            ['field' => 'metadata.payment_method', 'from' => null, 'to' => 'cash'],
            ['field' => 'metadata.quantity', 'from' => null, 'to' => 42],
        ]], $audit->context);
    }

    public function test_removed_metadata_value_is_reported_as_changed_key(): void
    {
        $document = $this->createDocument();
        $this->putJson("/api/documents/{$document->id}", ['name' => 'Faktura FV-1', 'department_id' => $document->department_id, 'metadata' => ['invoice_number' => 'FV-1', 'quantity' => 1]])->assertOk();

        $this->putJson("/api/documents/{$document->id}", ['name' => 'Faktura FV-1', 'department_id' => $document->department_id, 'metadata' => ['invoice_number' => 'FV-1']])->assertOk();

        $this->assertSame(['changed' => ['metadata.quantity'], 'changes' => [['field' => 'metadata.quantity', 'from' => 1, 'to' => null]]], $this->lastEvent()->context);
    }

    public function test_file_upload_download_and_removal_are_recorded_without_content(): void
    {
        $document = $this->createDocument();

        $file = $this->uploadFile($document);
        $uploaded = $this->assertEvent('document.file_uploaded', $document);

        $this->get("/api/documents/{$document->id}/files/{$file->id}")->assertOk()->streamedContent();
        $downloaded = $this->assertEvent('document.file_downloaded', $document);

        $this->deleteJson("/api/documents/{$document->id}/files/{$file->id}")->assertNoContent();
        $removed = $this->assertEvent('document.file_removed', $document);

        $expected = ['file_id' => $file->id, 'original_name' => 'Smlouva.pdf', 'mime_type' => 'application/pdf', 'size' => $file->size];
        foreach ([$uploaded, $downloaded, $removed] as $audit) {
            $this->assertSame($expected, $audit->context);
            $this->assertStringNotContainsString('%PDF', (string) json_encode($audit->getAttributes()));
            $this->assertStringNotContainsString($file->storage_key, (string) json_encode($audit->getAttributes()));
        }
        $this->assertDatabaseCount('audit_events', 4);
    }

    public function test_head_request_on_a_file_is_not_recorded_as_download(): void
    {
        $document = $this->createDocument();
        $file = $this->uploadFile($document);

        $this->call('HEAD', "/api/documents/{$document->id}/files/{$file->id}")->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->assertSame(0, AuditEvent::where('event', 'document.file_downloaded')->count());
    }

    public function test_rejected_actions_are_not_recorded(): void
    {
        $document = $this->createDocument();
        $before = AuditEvent::count();

        $this->putJson("/api/documents/{$document->id}", ['name' => ''])->assertUnprocessable();
        $this->post("/api/documents/{$document->id}/files", ['file' => self::upload('page.html', 'x.pdf')], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->getJson("/api/documents/{$document->id}/files/999999")->assertNotFound();

        $this->assertSame($before, AuditEvent::count());
    }

    public function test_audit_never_contains_passwords_tokens_or_secrets(): void
    {
        $document = $this->createDocument();
        $file = $this->uploadFile($document);
        $this->get("/api/documents/{$document->id}/files/{$file->id}")->assertOk()->streamedContent();
        $this->putJson("/api/documents/{$document->id}", ['name' => 'X', 'department_id' => $document->department_id, 'metadata' => ['invoice_number' => 'FV-2']])->assertOk();

        $dump = (string) json_encode(AuditEvent::all()->map->getAttributes()->all());

        foreach ([$this->token, explode('|', $this->token)[1], (string) $this->user->password, (string) config('app.key'), 'password', 'token', 'secret'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $dump);
        }
    }

    public function test_events_are_append_only(): void
    {
        $this->createDocument();
        $audit = $this->lastEvent();

        try {
            $audit->update(['event' => 'tampered']);
            $this->fail('Audit events must not be updated.');
        } catch (LogicException) {
            $this->assertSame('document.created', $audit->fresh()?->event);
        }

        $this->expectException(LogicException::class);
        $audit->delete();
    }

    public function test_event_is_kept_when_the_actor_account_is_deleted(): void
    {
        $document = $this->makeDocument(User::factory()->create());
        $actor = User::factory()->create();
        $this->actingAs($actor);
        app(AuditLog::class)->record(request(), AuditEventType::DocumentUpdated, $document, ['changed' => ['name']]);

        $actor->delete();

        $audit = $this->lastEvent();
        $this->assertNull($audit->actor_id);
        $this->assertSame('document.updated', $audit->event);
    }
}
