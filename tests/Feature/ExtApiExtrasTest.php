<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\Enums\ExtractionStatus;
use App\Enums\ModuleStatus;
use App\Models\ApiClient;
use App\Models\AuditEvent;
use App\Models\DocumentFile;
use App\Models\InboxItemText;
use App\Models\Module;
use App\Storage\DocumentStorage;
use App\Storage\StoredFileMissing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsApprovals;
use Tests\Concerns\BuildsDocuments;
use Tests\Concerns\BuildsInbox;
use Tests\Fakes\FailingDocumentStorage;
use Tests\TestCase;

class ExtApiExtrasTest extends TestCase
{
    use BuildsApprovals, BuildsDocuments, BuildsInbox, RefreshDatabase;

    private const TOKEN = 'ctx_dalsi-testovaci-token-0123456789abcdefghijklmnop';

    private ApiClient $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpApprovals();
        $module = (new Module)->forceFill(['slug' => 'pomocnik', 'name' => 'Pomocník', 'status' => ModuleStatus::Active, 'manifest' => [], 'granted_scopes' => [], 'granted_events' => []]);
        $module->save();
        $this->client = (new ApiClient)->forceFill(['module_id' => $module->id, 'name' => 'Pomocník', 'token_prefix' => 'ctx_dalsi-te', 'token_hash' => hash('sha256', self::TOKEN), 'scopes' => ['approvals:read', 'files:read', 'inbox:read', 'inbox:text']]);
        $this->client->save();
    }

    private function ext(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.self::TOKEN);
    }

    public function test_approval_progress_is_readable_without_comments(): void
    {
        $this->submit();
        $this->actAs($this->first)->postJson("/api/documents/{$this->document->id}/approval/steps/{$this->stepId()}/reject", ['comment' => 'Tajný důvod zamítnutí'])->assertOk();

        $response = $this->ext()->getJson("/api/ext/v1/documents/{$this->document->id}/approval")->assertOk();

        $this->assertSame('rejected', $response->json('data.status'));
        $this->assertSame(['rejected', 'cancelled'], array_column($response->json('data.rounds.0.steps'), 'status'));
        $this->assertStringNotContainsString('Tajný důvod', (string) $response->getContent());
        $this->assertSame(['level_order', 'name', 'status', 'decided_by', 'decided_at', 'approvers'], array_keys($response->json('data.rounds.0.steps.0')));
    }

    public function test_download_streams_the_file_and_audits_the_client_as_the_author(): void
    {
        Storage::fake('documents');
        $this->actAs($this->author);
        $file = $this->postFile($this->document, self::upload('sample.pdf'))->assertCreated()->json('data');

        $response = $this->ext()->get("/api/ext/v1/documents/{$this->document->id}/files/{$file['id']}/download")->assertOk();

        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertNotSame('', $response->streamedContent());
        $event = AuditEvent::query()->where('event', AuditEventType::FileDownloaded->value)->sole();
        $this->assertSame([null, $this->client->id], [$event->actor_id, $event->client_id], 'The author of the event is the client, not a user.');
        $this->ext()->get("/api/ext/v1/documents/{$this->document->id}/files/999999/download")->assertNotFound();
    }

    public function test_download_of_a_missing_file_answers_410_file_missing_in_the_envelope_without_audit(): void
    {
        Exceptions::fake();
        $this->actAs($this->author);
        $fileId = (int) $this->postFile($this->document, self::upload('sample.pdf'))->assertCreated()->json('data.id');
        Storage::disk('documents')->delete(DocumentFile::query()->findOrFail($fileId)->storage_key);

        $this->ext()->get("/api/ext/v1/documents/{$this->document->id}/files/{$fileId}/download")
            ->assertStatus(410)
            ->assertExactJson(['error' => ['code' => 'file_missing', 'message' => 'The stored file is missing.']]);

        $this->assertSame(0, AuditEvent::query()->where('event', AuditEventType::FileDownloaded->value)->count());
        Exceptions::assertNotReported(StoredFileMissing::class);
    }

    public function test_download_during_a_storage_outage_answers_503_storage_unavailable_in_the_envelope(): void
    {
        $this->actAs($this->author);
        $file = $this->postFile($this->document, self::upload('sample.pdf'))->assertCreated()->json('data');
        $this->app->instance(DocumentStorage::class, new FailingDocumentStorage);

        $this->ext()->get("/api/ext/v1/documents/{$this->document->id}/files/{$file['id']}/download")
            ->assertStatus(503)
            ->assertExactJson(['error' => ['code' => 'storage_unavailable', 'message' => 'File storage is unavailable.']]);

        $this->assertSame(0, AuditEvent::query()->where('event', AuditEventType::FileDownloaded->value)->count());
    }

    public function test_incoming_items_are_listed_without_paths_and_the_text_only_when_ready(): void
    {
        $item = $this->newItem('faktura.pdf');

        $list = $this->ext()->getJson('/api/ext/v1/inbox')->assertOk();
        $this->assertSame([$item->id], array_column($list->json('data'), 'id'));
        $this->assertSame(['id', 'name', 'size', 'mime_type', 'status', 'text_status', 'received_at', 'source'], array_keys($list->json('data.0')));
        $this->assertSame(['kind' => 'folder'], $list->json('data.0.source'), 'Only the kind of the source, milestone 30 (P-22).');
        $this->assertStringNotContainsString('scenario', (string) $list->getContent());
        $this->assertStringNotContainsString((string) $item->storage_key, (string) $list->getContent());

        $this->ext()->getJson("/api/ext/v1/inbox/{$item->id}/text")->assertStatus(409)->assertJsonPath('error.code', 'text_not_ready');
        InboxItemText::query()->updateOrCreate(['inbox_item_id' => $item->id], ['status' => ExtractionStatus::Done, 'content' => 'Faktura – daňový doklad']);
        $this->ext()->getJson("/api/ext/v1/inbox/{$item->id}/text")->assertOk()->assertExactJson(['data' => ['inbox_item_id' => $item->id, 'text' => 'Faktura – daňový doklad']]);
        $this->ext()->getJson("/api/ext/v1/inbox/{$item->id}")->assertOk()->assertJsonPath('data.text_status', 'done');

        $this->client->forceFill(['scopes' => ['inbox:read']])->save();
        $this->ext()->getJson("/api/ext/v1/inbox/{$item->id}/text")->assertForbidden()->assertJsonPath('error.code', 'scope_missing');
        $this->ext()->getJson("/api/ext/v1/documents/{$this->document->id}/approval")->assertForbidden();
    }
}
