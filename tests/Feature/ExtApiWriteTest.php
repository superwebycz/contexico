<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\Enums\ModuleStatus;
use App\Models\ApiClient;
use App\Models\AuditEvent;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Module;
use App\Models\User;
use App\Storage\DocumentStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsDocuments;
use Tests\Fakes\FailingDocumentStorage;
use Tests\TestCase;

class ExtApiWriteTest extends TestCase
{
    use BuildsDocuments, RefreshDatabase;

    private const TOKEN = 'ctx_zapisovaci-token-modulu-0123456789abcdefghijklmn';

    private ApiClient $client;

    private User $user;

    private DocumentType $type;

    private Department $department;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('documents');
        $module = (new Module)->forceFill(['slug' => 'zapisovac', 'name' => 'Zapisovač', 'status' => ModuleStatus::Active, 'manifest' => [], 'granted_scopes' => [], 'granted_events' => []]);
        $module->save();
        $this->client = (new ApiClient)->forceFill(['module_id' => $module->id, 'name' => 'Zapisovač', 'token_prefix' => 'ctx_zapisova', 'token_hash' => hash('sha256', self::TOKEN), 'scopes' => ['documents:create', 'documents:update', 'files:write']]);
        $this->client->save();
        $this->user = User::factory()->create(['name' => 'Jana']);
        $this->type = $this->makeType();
        $this->department = Department::factory()->create();
    }

    private function ext(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.self::TOKEN);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [...$this->documentPayload($this->type, $this->department), 'on_behalf_of_user_id' => $this->user->id, ...$overrides];
    }

    private function created(): Document
    {
        $id = (int) $this->ext()->postJson('/api/ext/v1/documents', $this->payload())->assertCreated()->json('data.id');

        return Document::query()->whereKey($id)->firstOrFail();
    }

    public function test_a_draft_is_created_on_behalf_of_an_active_user_who_becomes_the_author(): void
    {
        $document = $this->created();

        $this->assertSame([$this->user->id, $this->client->id, 'draft'], [$document->created_by, $document->created_via_client_id, $document->status]);
        $event = AuditEvent::query()->where('event', AuditEventType::DocumentCreated->value)->sole();
        $this->assertSame([null, $this->client->id, $this->user->id], [$event->actor_id, $event->client_id, $event->context['on_behalf_of_user_id']]);

        Sanctum::actingAs($this->user);
        $this->assertSame([$document->id], array_column($this->getJson('/api/documents')->json('data'), 'id'), 'The draft is the user\'s own.');
    }

    public function test_creation_uses_the_same_validation_as_the_web_ui(): void
    {
        $inactive = User::factory()->inactive()->create();

        $this->ext()->postJson('/api/ext/v1/documents', $this->payload(['on_behalf_of_user_id' => $inactive->id]))->assertStatus(422)->assertJsonPath('error.code', 'validation_failed')->assertJsonStructure(['error' => ['fields' => ['on_behalf_of_user_id']]]);
        $this->ext()->postJson('/api/ext/v1/documents', $this->payload(['on_behalf_of_user_id' => null]))->assertStatus(422);
        $this->ext()->postJson('/api/ext/v1/documents', $this->payload(['metadata' => []]))->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['metadata.invoice_number']]]);
        $this->ext()->postJson('/api/ext/v1/documents', $this->payload(['department_id' => 999999]))->assertStatus(422);
        $this->assertSame(0, Document::query()->count());
    }

    public function test_idempotency_key_returns_the_same_draft_and_refuses_a_different_request(): void
    {
        $first = $this->ext()->withHeader('Idempotency-Key', 'klic-12345')->postJson('/api/ext/v1/documents', $this->payload())->assertCreated()->json('data.id');

        $this->ext()->withHeader('Idempotency-Key', 'klic-12345')->postJson('/api/ext/v1/documents', $this->payload())->assertOk()->assertJsonPath('data.id', $first);
        $this->ext()->withHeader('Idempotency-Key', 'klic-12345')->postJson('/api/ext/v1/documents', $this->payload(['name' => 'Jiný']))->assertStatus(422)->assertJsonPath('error.code', 'idempotency_key_reuse');
        $this->ext()->withHeader('Idempotency-Key', 'kratky')->postJson('/api/ext/v1/documents', $this->payload())->assertStatus(422)->assertJsonPath('error.code', 'invalid_idempotency_key');
        $this->assertSame(1, Document::query()->count());
    }

    public function test_only_own_drafts_can_be_edited_with_the_change_audited(): void
    {
        $document = $this->created();

        $this->ext()->putJson("/api/ext/v1/documents/{$document->id}", ['name' => 'Opraveno', 'department_id' => $this->department->id, 'metadata' => ['invoice_number' => 'FV-2']])->assertOk()->assertJsonPath('data.name', 'Opraveno');
        $event = AuditEvent::query()->where('event', AuditEventType::DocumentUpdated->value)->sole();
        $this->assertSame([$this->client->id, $this->user->id], [$event->client_id, $event->context['on_behalf_of_user_id']]);
        $this->assertSame(['field' => 'metadata.invoice_number', 'from' => 'FV-1', 'to' => 'FV-2'], $event->context['changes'][1]);

        $foreign = $this->makeDocument($this->user);
        $this->ext()->putJson("/api/ext/v1/documents/{$foreign->id}", ['name' => 'X', 'department_id' => $this->department->id])->assertNotFound();
        $document->forceFill(['status' => 'approved'])->saveQuietly();
        $this->ext()->putJson("/api/ext/v1/documents/{$document->id}", ['name' => 'Y', 'department_id' => $this->department->id])->assertStatus(409)->assertJsonPath('error.code', 'conflict');
    }

    public function test_attachments_go_through_the_same_checks_and_only_to_own_drafts(): void
    {
        $document = $this->created();

        $this->ext()->post("/api/ext/v1/documents/{$document->id}/files", ['file' => self::upload('sample.pdf')], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.mime_type', 'application/pdf');
        $this->ext()->post("/api/ext/v1/documents/{$document->id}/files", ['file' => self::upload('program.exe', 'program.pdf')], ['Accept' => 'application/json'])->assertStatus(422);
        $this->assertSame($this->user->id, $document->activeFiles()->sole()->uploaded_by);
        $this->assertSame($this->client->id, AuditEvent::query()->where('event', AuditEventType::FileUploaded->value)->sole()->client_id);

        $foreign = $this->makeDocument($this->user);
        $this->ext()->post("/api/ext/v1/documents/{$foreign->id}/files", ['file' => self::upload('sample.pdf')], ['Accept' => 'application/json'])->assertNotFound();
    }

    public function test_a_storage_outage_on_upload_answers_503_storage_unavailable_in_the_envelope(): void
    {
        $document = $this->created();
        $this->app->instance(DocumentStorage::class, new FailingDocumentStorage);

        $this->ext()->post("/api/ext/v1/documents/{$document->id}/files", ['file' => self::upload('sample.pdf')], ['Accept' => 'application/json'])
            ->assertStatus(503)
            ->assertExactJson(['error' => ['code' => 'storage_unavailable', 'message' => 'File storage is unavailable.']]);

        $this->assertSame(0, $document->files()->count());
        $this->assertSame(0, AuditEvent::query()->where('event', AuditEventType::FileUploaded->value)->count());
    }

    public function test_every_write_needs_its_scope(): void
    {
        $document = $this->created();
        $this->client->forceFill(['scopes' => []])->save();

        $this->ext()->postJson('/api/ext/v1/documents', $this->payload())->assertForbidden()->assertJsonPath('error.code', 'scope_missing');
        $this->ext()->putJson("/api/ext/v1/documents/{$document->id}", ['name' => 'X', 'department_id' => $this->department->id])->assertForbidden();
        $this->ext()->post("/api/ext/v1/documents/{$document->id}/files", ['file' => self::upload('sample.pdf')], ['Accept' => 'application/json'])->assertForbidden();
    }

    public function test_the_audit_names_the_module_and_the_user_it_acted_for(): void
    {
        $document = $this->created();
        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin);

        $rows = $this->withHeader('Authorization', '')->getJson('/api/audit?client_id='.$this->client->id)->assertOk()->json('data');

        $this->assertSame(['document.created'], array_column($rows, 'event'));
        $this->assertSame('Modul Zapisovač jménem Jana – založení dokladu „'.$document->name.'“', $rows[0]['sentence']);
        $this->assertSame(['id' => $this->client->id, 'module' => 'Zapisovač'], $rows[0]['client']);
        $this->assertNull($rows[0]['actor']);
        $this->assertSame([], $this->getJson('/api/audit?client_id=999999')->json('data'));
    }
}
