<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\Enums\DocumentStatus;
use App\Enums\ExtractionStatus;
use App\Enums\InboxError;
use App\Enums\InboxItemStatus;
use App\Inbox\InboxImporter;
use App\Inbox\InboxScanner;
use App\Jobs\RetryInboxItem;
use App\Jobs\ScanInbox;
use App\Models\AuditEvent;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentFileText;
use App\Models\DocumentType;
use App\Models\InboxItem;
use App\Models\User;
use App\Storage\DocumentStorage;
use App\Storage\StoredFileMissing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsDocuments;
use Tests\Concerns\BuildsInbox;
use Tests\Fakes\FailingDocumentStorage;
use Tests\TestCase;

class InboxApiTest extends TestCase
{
    use BuildsDocuments, BuildsInbox, RefreshDatabase;

    private User $admin;

    private User $user;

    private User $stranger;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->admin = User::factory()->admin()->create();
        $this->user = User::factory()->create(['name' => 'Přiřazená']);
        $this->stranger = User::factory()->create();
    }

    private function assigned(string $name = 'faktura.pdf'): InboxItem
    {
        $item = $this->newItem($name);
        $item->forceFill(['assigned_to' => $this->user->id, 'assigned_by' => $this->admin->id, 'assigned_at' => now()])->save();

        return $item;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function convertPayload(?DocumentType $type = null, array $overrides = []): array
    {
        return $this->documentPayload($type ?? $this->makeType(), null, $overrides + ['name' => 'Faktura z adresáře']);
    }

    public function test_every_endpoint_requires_authentication(): void
    {
        $item = $this->newItem();

        foreach ([['getJson', '/api/inbox'], ['getJson', "/api/inbox/$item->id"], ['getJson', "/api/inbox/$item->id/file"], ['postJson', "/api/inbox/$item->id/assign"], ['postJson', "/api/inbox/$item->id/convert"], ['postJson', "/api/inbox/$item->id/discard"], ['postJson', "/api/inbox/$item->id/retry"], ['getJson', '/api/admin/inbox/status'], ['postJson', '/api/admin/inbox/scan']] as [$method, $uri]) {
            $this->{$method}($uri)->assertUnauthorized();
        }
    }

    public function test_wrong_methods_are_rejected(): void
    {
        $item = $this->newItem();
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/inbox')->assertStatus(405);
        $this->deleteJson("/api/inbox/$item->id")->assertStatus(405);
        $this->putJson("/api/inbox/$item->id")->assertStatus(405);
        $this->getJson("/api/inbox/$item->id/convert")->assertStatus(405);
        $this->getJson('/api/admin/inbox/scan')->assertStatus(405);
        $this->postJson('/api/admin/inbox/status')->assertStatus(405);
        $this->getJson('/api/inbox/abc')->assertNotFound();
    }

    public function test_admin_sees_every_new_item_and_a_user_only_the_items_assigned_to_them(): void
    {
        $mine = $this->assigned('moje.pdf');
        $unassigned = $this->newItem('nikoho.pdf');
        $other = $this->newItem('ciziho.pdf');
        $other->forceFill(['assigned_to' => $this->stranger->id])->save();

        Sanctum::actingAs($this->admin);
        $this->assertEqualsCanonicalizing([$mine->id, $unassigned->id, $other->id], array_column($this->getJson('/api/inbox')->assertOk()->json('data'), 'id'));

        Sanctum::actingAs($this->user);
        $response = $this->getJson('/api/inbox')->assertOk();
        $this->assertSame([$mine->id], array_column($response->json('data'), 'id'));
        $this->assertSame(1, $response->json('meta.total'));
        $this->getJson('/api/inbox?assigned_to='.$this->stranger->id)->assertStatus(422);
    }

    public function test_me_reports_the_number_of_new_items_the_user_sees(): void
    {
        $this->assigned('moje.pdf');
        $this->newItem('nikoho.pdf');
        $discarded = $this->assigned('zahozena.pdf');
        $discarded->forceFill(['status' => InboxItemStatus::Discarded])->save();

        Sanctum::actingAs($this->user);
        $this->getJson('/api/me')->assertOk()->assertJsonPath('meta.inbox_new', 1);
        Sanctum::actingAs($this->admin);
        $this->getJson('/api/me')->assertOk()->assertJsonPath('meta.inbox_new', 2);
        Sanctum::actingAs($this->stranger);
        $this->getJson('/api/me')->assertOk()->assertJsonPath('meta.inbox_new', 0);
    }

    public function test_item_has_the_exact_shape_without_any_system_path(): void
    {
        $item = $this->assigned();
        Sanctum::actingAs($this->user);

        $data = $this->getJson("/api/inbox/$item->id")->assertOk()->json('data');

        $this->assertSame(['id', 'status', 'original_name', 'mime_type', 'size', 'error_code', 'attempts', 'assigned_to', 'assigned_at', 'document_id', 'converted_at', 'duplicate_of_item_id', 'has_file', 'has_thumbnail', 'text_status', 'suggestion', 'imported_at', 'created_at', 'source', 'permissions'], array_keys($data));
        $this->assertSame(['kind' => 'folder'], $data['source'], 'An item from the watched folder has no sender, subject or mailbox (milestone 30, T13).');
        $this->assertSame(['id' => $this->user->id, 'name' => 'Přiřazená'], $data['assigned_to']);
        $this->assertSame(['convert' => true, 'assign' => false, 'discard' => false, 'retry' => false], $data['permissions']);
        $json = (string) json_encode($data);
        $this->assertStringNotContainsString($this->inbox, $json);
        $this->assertStringNotContainsString('_zpracovano', $json);
        $this->assertStringNotContainsString((string) $item->storage_key, $json);
    }

    public function test_default_list_shows_only_new_items_and_the_status_filter_finds_the_others(): void
    {
        $new = $this->newItem('nova.pdf');
        $discarded = $this->newItem('zahozena.pdf');
        $discarded->forceFill(['status' => InboxItemStatus::Discarded])->save();
        $this->dropFixture('program.exe', 'spatny.pdf');
        $this->scan();
        Sanctum::actingAs($this->admin);

        $this->assertSame([$new->id], array_column($this->getJson('/api/inbox')->json('data'), 'id'));
        $this->assertSame([$discarded->id], array_column($this->getJson('/api/inbox?status=discarded')->json('data'), 'id'));
        $this->assertSame(['spatny.pdf'], array_column($this->getJson('/api/inbox?status=failed')->json('data'), 'original_name'));
        $this->getJson('/api/inbox?status=deleted')->assertStatus(422);
        $this->getJson('/api/inbox?per_page=101')->assertStatus(422);
        $this->getJson('/api/inbox?per_page=0')->assertStatus(422);
    }

    public function test_foreign_or_unassigned_item_is_not_found_for_a_user_including_the_file(): void
    {
        $unassigned = $this->newItem('nikoho.pdf');
        $foreign = $this->assigned('cizi.pdf');
        Sanctum::actingAs($this->stranger);

        foreach ([$unassigned, $foreign] as $item) {
            foreach (['show' => "/api/inbox/$item->id", 'file' => "/api/inbox/$item->id/file"] as $uri) {
                $this->getJson($uri)->assertNotFound();
            }
            foreach (['assign', 'convert', 'discard', 'retry'] as $action) {
                $this->postJson("/api/inbox/$item->id/$action", ['user_id' => $this->stranger->id])->assertNotFound();
            }
        }
    }

    public function test_file_download_has_the_attachment_protections(): void
    {
        $item = $this->assigned('<img onerror=x>faktura.pdf');
        Sanctum::actingAs($this->user);

        $response = $this->get("/api/inbox/$item->id/file")->assertOk();

        $this->assertSame((string) file_get_contents(base_path('tests/Fixtures/files/sample.pdf')), $response->streamedContent());
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('attachment;', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('sandbox', (string) $response->headers->get('Content-Security-Policy'));
    }

    public function test_a_missing_stored_file_of_an_item_answers_410_and_head_without_body(): void
    {
        Exceptions::fake();
        $item = $this->assigned();
        Storage::disk('documents')->delete((string) $item->storage_key);
        Sanctum::actingAs($this->user);

        $this->assertSame('', $this->call('HEAD', "/api/inbox/$item->id/file")->assertStatus(410)->getContent());
        $this->getJson("/api/inbox/$item->id/file")->assertStatus(410)->assertExactJson(['message' => 'The stored file is missing.', 'code' => 'file_missing']);
        Exceptions::assertNotReported(StoredFileMissing::class);
    }

    public function test_a_storage_outage_of_an_item_file_stays_503(): void
    {
        $item = $this->assigned();
        $this->app->instance(DocumentStorage::class, new FailingDocumentStorage);
        Sanctum::actingAs($this->user);

        $this->assertSame('', $this->call('HEAD', "/api/inbox/$item->id/file")->assertStatus(503)->getContent());
        $this->getJson("/api/inbox/$item->id/file")->assertStatus(503)->assertExactJson(['message' => 'File storage is unavailable.']);
    }

    public function test_item_without_a_file_has_no_download(): void
    {
        $this->dropFixture('program.exe', 'spatny.pdf');
        $this->scan();
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/inbox/'.InboxItem::query()->sole()->id.'/file')->assertNotFound();
    }

    public function test_only_the_admin_assigns_a_new_item_and_can_reassign_it(): void
    {
        $item = $this->newItem();
        Sanctum::actingAs($this->admin);

        $this->postJson("/api/inbox/$item->id/assign", ['user_id' => $this->user->id])->assertOk()->assertJsonPath('data.assigned_to.id', $this->user->id);
        $this->postJson("/api/inbox/$item->id/assign", ['user_id' => $this->stranger->id])->assertOk()->assertJsonPath('data.assigned_to.id', $this->stranger->id);

        $item->refresh();
        $this->assertSame($this->admin->id, $item->assigned_by);
        $this->assertNotNull($item->assigned_at);
        $event = AuditEvent::query()->where('event', AuditEventType::InboxItemAssigned->value)->latest('id')->firstOrFail();
        $this->assertSame($this->admin->id, $event->actor_id);
        $this->assertSame(['item_id' => $item->id, 'assigned_to' => $this->stranger->id, 'previous_assigned_to' => $this->user->id], $event->context);

        Sanctum::actingAs($this->stranger);
        $this->postJson("/api/inbox/$item->id/assign", ['user_id' => $this->stranger->id])->assertForbidden();
    }

    public function test_assign_validates_the_user_and_the_state(): void
    {
        $item = $this->newItem();
        Sanctum::actingAs($this->admin);

        foreach ([[], ['user_id' => null], ['user_id' => 'abc'], ['user_id' => 999999], ['user_id' => [1]], ['user_id' => 1.5]] as $body) {
            $this->postJson("/api/inbox/$item->id/assign", $body)->assertStatus(422)->assertJsonValidationErrors('user_id');
        }

        $item->forceFill(['status' => InboxItemStatus::Converted])->save();
        $this->postJson("/api/inbox/$item->id/assign", ['user_id' => $this->user->id])->assertStatus(409);
    }

    public function test_assigned_user_files_the_item_as_a_draft_with_one_attachment_through_the_document_service(): void
    {
        $item = $this->assigned();
        $type = $this->makeType();
        $department = Department::factory()->create();
        Sanctum::actingAs($this->user);

        $response = $this->postJson("/api/inbox/$item->id/convert", $this->documentPayload($type, $department, ['name' => 'Faktura z adresáře', 'metadata' => ['invoice_number' => 'FV-2026-0042']]))->assertCreated();

        $document = Document::query()->sole();
        $this->assertSame($document->id, $response->json('data.document_id'));
        $this->assertSame('converted', $response->json('data.status'));
        $this->assertSame('Faktura z adresáře', $document->name);
        $this->assertSame($this->user->id, $document->created_by, 'The author is the person who files.');
        $this->assertSame(DocumentStatus::Draft->value, $document->status);
        $this->assertSame($type->version, $document->type_version);
        $this->assertSame(['invoice_number' => 'FV-2026-0042'], $document->metadata);
        $this->assertStringContainsString('FV-2026-0042', (string) $document->search_text);

        $file = $document->files()->sole();
        $item->refresh();
        $this->assertSame($item->storage_key, $file->storage_key, 'The stored file is referenced, not duplicated.');
        $this->assertSame($item->sha256, $file->sha256);
        $this->assertSame('faktura.pdf', $file->original_name);
        $this->assertSame($this->user->id, $file->uploaded_by);
        $this->assertCount(1, Storage::disk('documents')->allFiles());
        $this->assertSame(InboxItemStatus::Converted, $item->status);
        $this->assertSame($document->id, $item->document_id);
        $this->assertSame($this->user->id, $item->converted_by);
        $this->assertNotNull($item->converted_at);
        $this->assertSame(ExtractionStatus::Pending, DocumentFileText::query()->where('document_file_id', $file->id)->sole()->status, 'Text extraction starts the usual way after the commit.');

        $events = AuditEvent::query()->where('actor_id', $this->user->id)->orderBy('id')->pluck('event')->all();
        $this->assertSame([AuditEventType::DocumentCreated->value, AuditEventType::FileUploaded->value, AuditEventType::InboxItemConverted->value], $events);
        $this->assertSame(['item_id' => $item->id, 'document_id' => $document->id, 'rule_id' => null, 'suggested_fields' => 0, 'accepted_fields' => 0, 'changed_fields' => 0, 'summary' => 'none'], AuditEvent::query()->where('event', AuditEventType::InboxItemConverted->value)->sole()->context);
    }

    public function test_admin_may_file_any_item_including_an_unassigned_one(): void
    {
        $item = $this->newItem();
        Sanctum::actingAs($this->admin);

        $this->postJson("/api/inbox/$item->id/convert", $this->convertPayload())->assertCreated();
        $this->assertSame($this->admin->id, Document::query()->sole()->created_by);
    }

    public function test_filing_twice_returns_conflict_and_creates_one_document(): void
    {
        $item = $this->assigned();
        $payload = $this->convertPayload();
        Sanctum::actingAs($this->user);

        $this->postJson("/api/inbox/$item->id/convert", $payload)->assertCreated();
        $this->postJson("/api/inbox/$item->id/convert", $payload)->assertStatus(409);
        $this->postJson("/api/inbox/$item->id/convert", [])->assertStatus(409);

        $this->assertSame(1, Document::query()->count());
    }

    public function test_concurrent_filing_is_serialized_by_the_row_lock(): void
    {
        $controller = (string) file_get_contents(app_path('Http/Controllers/Api/InboxController.php'));

        $this->assertMatchesRegularExpression('/function convert.*?DB::transaction.*?lockNew\(/s', $controller);
        $this->assertStringContainsString('InboxItem::query()->lockForUpdate()->findOrFail($item->id)', $controller);
        $this->assertStringContainsString('abort_unless($locked->status === InboxItemStatus::New, 409', $controller);
    }

    public function test_validation_error_changes_nothing(): void
    {
        $item = $this->assigned();
        $type = $this->makeType();
        Sanctum::actingAs($this->user);

        $this->postJson("/api/inbox/$item->id/convert", $this->convertPayload($type, ['metadata' => []]))->assertStatus(422)->assertJsonValidationErrors('metadata.invoice_number');
        $this->postJson("/api/inbox/$item->id/convert", $this->convertPayload($type, ['name' => '']))->assertStatus(422)->assertJsonValidationErrors('name');
        $this->postJson("/api/inbox/$item->id/convert", $this->convertPayload($type, ['metadata' => ['unknown' => 'x', 'invoice_number' => 'A']]))->assertStatus(422);

        $this->assertSame(InboxItemStatus::New, $item->refresh()->status);
        $this->assertSame(0, Document::query()->count());
        $this->assertSame(0, AuditEvent::query()->where('event', AuditEventType::InboxItemConverted->value)->count());
    }

    public function test_deactivated_type_or_department_is_rejected(): void
    {
        $item = $this->assigned();
        $inactiveType = $this->makeType(null, false);
        $department = Department::factory()->create(['active' => false]);
        Sanctum::actingAs($this->user);

        $this->postJson("/api/inbox/$item->id/convert", $this->convertPayload($inactiveType))->assertStatus(422)->assertJsonValidationErrors('document_type_id');
        $this->postJson("/api/inbox/$item->id/convert", $this->documentPayload($this->makeType(), $department))->assertStatus(422)->assertJsonValidationErrors('department_id');
        $this->assertSame(0, Document::query()->count());
    }

    public function test_user_who_sees_the_item_but_lost_the_assignment_cannot_file_it(): void
    {
        $item = $this->assigned();
        Sanctum::actingAs($this->user);
        $this->getJson("/api/inbox/$item->id")->assertOk();

        $item->forceFill(['assigned_to' => $this->stranger->id])->save();

        $this->postJson("/api/inbox/$item->id/convert", $this->convertPayload())->assertNotFound();
    }

    public function test_only_the_admin_discards_and_the_file_is_kept(): void
    {
        $item = $this->assigned();
        $archived = $this->processed($item);

        Sanctum::actingAs($this->user);
        $this->postJson("/api/inbox/$item->id/discard")->assertForbidden();

        Sanctum::actingAs($this->admin);
        $this->postJson("/api/inbox/$item->id/discard")->assertOk()->assertJsonPath('data.status', 'discarded');
        $this->postJson("/api/inbox/$item->id/discard")->assertStatus(409);
        $this->postJson("/api/inbox/$item->id/convert", $this->convertPayload())->assertStatus(409);

        $this->assertFileExists($archived);
        $this->assertTrue(Storage::disk('documents')->exists((string) $item->storage_key));
        $this->assertSame(1, AuditEvent::query()->where('event', AuditEventType::InboxItemDiscarded->value)->where('actor_id', $this->admin->id)->count());
        $this->assertSame([], $this->getJson('/api/inbox')->json('data'));
        $this->assertSame([$item->id], array_column($this->getJson('/api/inbox?status=discarded')->json('data'), 'id'));
    }

    public function test_retry_continues_a_retryable_failure_and_refuses_permanent_ones(): void
    {
        $this->app->instance(DocumentStorage::class, new FailingDocumentStorage);
        $this->dropFixture('sample.pdf', 'faktura.pdf');
        $this->dropFixture('program.exe', 'program.pdf');
        $this->scan();
        $this->app->forgetInstance(DocumentStorage::class);
        $storageFailed = InboxItem::query()->where('error_code', InboxError::StorageFailed->value)->sole();
        $rejected = InboxItem::query()->where('error_code', InboxError::UnsupportedType->value)->sole();

        Sanctum::actingAs($this->user);
        $this->postJson("/api/inbox/$storageFailed->id/retry")->assertNotFound();

        Sanctum::actingAs($this->admin);
        $this->postJson("/api/inbox/$rejected->id/retry")->assertStatus(409);
        Queue::fake();
        $this->postJson("/api/inbox/$storageFailed->id/retry")->assertStatus(202)->assertJsonPath('data.status', 'importing');

        $this->assertSame(InboxItemStatus::Importing, $storageFailed->refresh()->status, 'The request only queues the retry.');
        Queue::assertPushed(RetryInboxItem::class, fn (RetryInboxItem $job) => $job->itemId === $storageFailed->id);
        (new RetryInboxItem($storageFailed->id))->handle($this->app->make(InboxImporter::class));
        $this->assertSame(InboxItemStatus::New, $storageFailed->refresh()->status);
        $this->assertSame(0, $storageFailed->attempts);
        $this->assertSame(1, AuditEvent::query()->where('event', AuditEventType::InboxItemRetryRequested->value)->count());
        $this->postJson("/api/inbox/$storageFailed->id/retry")->assertStatus(409);
    }

    public function test_admin_status_reports_configuration_last_run_counts_and_failures(): void
    {
        $this->newItem('dobry.pdf');
        $this->dropFixture('program.exe', 'spatny.pdf');
        $this->scan();
        Sanctum::actingAs($this->admin);

        $data = $this->getJson('/api/admin/inbox/status')->assertOk()->json('data');

        $this->assertSame(['enabled', 'path', 'active', 'problems', 'warnings', 'last_run', 'scan_requested_at', 'scan_started_at', 'scan_finished_at', 'counts', 'failed'], array_keys($data));
        $this->assertTrue($data['enabled']);
        $this->assertTrue($data['active'], 'The folder alone puts the inbox in operation (milestone 30, T15).');
        $this->assertSame($this->inbox, $data['path']);
        $this->assertSame([], $data['problems']);
        $this->assertSame(['importing' => 0, 'new' => 1, 'converted' => 0, 'discarded' => 0, 'failed' => 1], $data['counts']);
        $this->assertSame('ok', $data['last_run']['result']);
        $this->assertSame(1, $data['last_run']['rejected']);
        $this->assertSame(['id', 'original_name', 'error_code', 'attempts', 'archive', 'source', 'retryable', 'updated_at'], array_keys($data['failed'][0]));
        $this->assertSame('rejected', $data['failed'][0]['archive']);
        $this->assertSame(['kind' => 'folder'], $data['failed'][0]['source']);
        $this->assertStringNotContainsString('_odmitnuto/', (string) json_encode($data['failed']));

        config(['contexico.inbox.path' => 'relativni']);
        $this->assertSame([['target' => 'inbox', 'code' => 'not_absolute'], ['target' => 'processed', 'code' => 'not_absolute'], ['target' => 'rejected', 'code' => 'not_absolute']], $this->getJson('/api/admin/inbox/status')->json('data.problems'));
    }

    public function test_admin_endpoints_are_admin_only(): void
    {
        Sanctum::actingAs($this->user);

        $this->getJson('/api/admin/inbox/status')->assertForbidden();
        $this->postJson('/api/admin/inbox/scan')->assertForbidden();
        $this->assertSame(0, AuditEvent::query()->count());
    }

    public function test_manual_scan_is_queued_and_audited(): void
    {
        Queue::fake();
        $this->dropFixture('sample.pdf', 'faktura.pdf');
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/admin/inbox/scan')->assertStatus(202)->assertJsonPath('data.result', 'started');

        $this->assertSame(0, InboxItem::query()->count(), 'The request never scans by itself.');
        Queue::assertPushed(ScanInbox::class);
        $lock = InboxScanner::lock();
        $this->assertTrue($lock->get(), 'The request does not keep the lock.');
        $lock->release();

        (new ScanInbox)->handle($this->app->make(InboxScanner::class));
        $this->assertSame(1, InboxItem::query()->count());
        $this->assertTrue($lock->get(), 'The lock is released after the scan.');
        $lock->release();
        $event = AuditEvent::query()->where('event', AuditEventType::InboxScanRequested->value)->sole();
        $this->assertSame($this->admin->id, $event->actor_id);
    }

    public function test_manual_scan_while_another_scan_runs_or_waits_is_reported_without_an_error(): void
    {
        Queue::fake();
        $lock = InboxScanner::lock();
        $lock->get();
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/admin/inbox/scan')->assertOk()->assertJsonPath('data.result', 'already_running')->assertJsonPath('message', __('dms.inbox.import.already_running'));
        $lock->release();
        Queue::assertNothingPushed();

        $this->postJson('/api/admin/inbox/scan')->assertStatus(202);
        $this->postJson('/api/admin/inbox/scan')->assertOk()->assertJsonPath('data.result', 'already_running');
        Queue::assertPushed(ScanInbox::class, 1);
        $this->assertSame(1, AuditEvent::query()->where('event', AuditEventType::InboxScanRequested->value)->count());
    }

    public function test_status_tracks_when_a_scan_was_requested_started_and_finished(): void
    {
        Queue::fake();
        Sanctum::actingAs($this->admin);
        $this->assertNull($this->getJson('/api/admin/inbox/status')->json('data.scan_requested_at'));

        Carbon::setTestNow('2026-10-11 08:00:00');
        $this->postJson('/api/admin/inbox/scan')->assertStatus(202);
        $data = $this->getJson('/api/admin/inbox/status')->json('data');
        $this->assertSame('2026-10-11T08:00:00.000+00:00', $data['scan_requested_at']);
        $this->assertNull($data['scan_started_at']);

        Carbon::setTestNow('2026-10-11 08:00:05');
        (new ScanInbox)->handle($this->app->make(InboxScanner::class));
        $data = $this->getJson('/api/admin/inbox/status')->json('data');
        $this->assertSame('2026-10-11T08:00:05.000+00:00', $data['scan_started_at']);
        $this->assertSame('2026-10-11T08:00:05.000+00:00', $data['scan_finished_at']);
        $this->assertFalse(InboxScanner::requestPending());

        Carbon::setTestNow('2026-10-11 08:01:00');
        $this->postJson('/api/admin/inbox/scan')->assertStatus(202);
        Carbon::setTestNow('2026-10-11 08:30:00');
        $this->assertFalse(InboxScanner::requestPending(), 'A request older than the lock time no longer blocks a new one.');
        $this->postJson('/api/admin/inbox/scan')->assertStatus(202);
        Carbon::setTestNow();
    }

    public function test_manual_scan_with_the_import_disabled_releases_the_lock(): void
    {
        config(['contexico.inbox.enabled' => false, 'queue.default' => 'sync']);
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/admin/inbox/scan')->assertStatus(202);

        $lock = InboxScanner::lock();
        $this->assertTrue($lock->get());
        $lock->release();
    }

    public function test_inbox_endpoints_are_rate_limited(): void
    {
        config(['contexico.inbox.admin_per_minute' => 2]);
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/admin/inbox/status')->assertOk();
        $this->getJson('/api/admin/inbox/status')->assertOk();
        $this->getJson('/api/admin/inbox/status')->assertStatus(429);
    }
}
