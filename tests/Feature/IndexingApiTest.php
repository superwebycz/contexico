<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\Enums\ExtractionError;
use App\Enums\ExtractionStatus;
use App\Jobs\ExtractFileText;
use App\Jobs\ExtractInboxItemText;
use App\Models\AuditEvent;
use App\Models\Document;
use App\Models\DocumentFile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\PendingCommand;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\BuildsDocuments;
use Tests\Concerns\BuildsFileTexts;
use Tests\Concerns\BuildsPackages;
use Tests\Concerns\BuildsPackageTextCases;
use Tests\TestCase;

class IndexingApiTest extends TestCase
{
    use BuildsDocuments, BuildsFileTexts, BuildsPackages, BuildsPackageTextCases, RefreshDatabase;

    private User $admin;

    private User $user;

    private Document $document;

    protected function setUp(): void
    {
        parent::setUp();
        $this->onlyOwnDocuments();
        Storage::fake('documents');
        Queue::fake();
        $this->admin = User::factory()->admin()->create();
        $this->user = User::factory()->create();
        $this->document = $this->makeDocument($this->user);
    }

    private function failedFile(?Document $document = null, ExtractionError $error = ExtractionError::CorruptFile, string $name = 'vadny.pdf'): DocumentFile
    {
        $file = $this->storedFile($document ?? $this->document, 'x', 'application/pdf', $name);
        $this->textFor($file, ['status' => ExtractionStatus::Failed, 'error_code' => $error, 'attempts' => 3]);

        return $file;
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function adminEndpoints(): array
    {
        return [
            'overview' => ['get', '/api/admin/indexing'],
            'retry failed' => ['post', '/api/admin/indexing/retry-failed'],
            'requeue stuck' => ['post', '/api/admin/indexing/requeue-stuck'],
        ];
    }

    #[DataProvider('adminEndpoints')]
    public function test_administration_requires_authentication_and_the_admin_role(string $method, string $uri): void
    {
        $this->json($method, $uri)->assertUnauthorized();
        Sanctum::actingAs($this->user);
        $this->json($method, $uri)->assertForbidden();
    }

    public function test_reindex_requires_authentication_and_the_admin_role(): void
    {
        $file = $this->failedFile();
        $uri = "/api/documents/{$this->document->id}/files/{$file->id}/reindex";

        $this->postJson($uri)->assertUnauthorized();
        Sanctum::actingAs($this->user);
        $this->postJson($uri)->assertForbidden();
        $this->assertSame(ExtractionStatus::Failed, $this->textOf($file)->status);
        Queue::assertNothingPushed();
    }

    public function test_wrong_methods_are_rejected(): void
    {
        Sanctum::actingAs($this->admin);
        $file = $this->failedFile();

        $this->postJson('/api/admin/indexing')->assertStatus(405);
        $this->deleteJson('/api/admin/indexing')->assertStatus(405);
        $this->getJson('/api/admin/indexing/retry-failed')->assertStatus(405);
        $this->getJson('/api/admin/indexing/requeue-stuck')->assertStatus(405);
        $this->getJson("/api/documents/{$this->document->id}/files/{$file->id}/reindex")->assertStatus(405);
        $this->putJson("/api/documents/{$this->document->id}/files")->assertStatus(405);
    }

    public function test_overview_counts_every_status_and_lists_failed_attachments(): void
    {
        Sanctum::actingAs($this->admin);
        $other = $this->makeDocument(User::factory()->create());
        $older = $this->failedFile($this->document, ExtractionError::PasswordProtected, 'heslo.pdf');
        $newer = $this->failedFile($other, ExtractionError::Timeout, '<b>cas</b>.pdf');
        $this->textOf($newer)->forceFill(['updated_at' => now()->addMinute()])->save();
        $removed = $this->failedFile();
        $removed->forceFill(['removed_at' => now()])->save();
        $this->indexedFile($this->document, 'hotovo');
        $this->textFor($this->storedFile($this->document));

        $response = $this->getJson('/api/admin/indexing')->assertOk();

        $this->assertSame(['pending' => 1, 'processing' => 0, 'done' => 1, 'failed' => 3, 'skipped' => 0, 'removed' => 0], $response->json('data.counts'));
        $this->assertSame([
            ['document_id' => $other->id, 'document_name' => $other->name, 'file_id' => $newer->id, 'file_name' => '<b>cas</b>.pdf', 'error_code' => 'timeout', 'attempts' => 3],
            ['document_id' => $this->document->id, 'document_name' => $this->document->name, 'file_id' => $older->id, 'file_name' => 'heslo.pdf', 'error_code' => 'password_protected', 'attempts' => 3],
        ], array_map(fn (array $row) => array_diff_key($row, ['finished_at' => true]), $response->json('data.failed')));
        $this->assertSame(['extraction_enabled', 'ocr_enabled', 'counts', 'failed', 'tools', 'ocr_languages', 'office', 'stuck', 'retryable'], array_keys($response->json('data')));
        $this->assertSame(['pdftotext', 'pdftoppm', 'tesseract'], array_keys($response->json('data.tools')));
        $this->assertSame(['required', 'installed', 'missing'], array_keys($response->json('data.ocr_languages')));
        $this->assertSame(['ces', 'eng'], $response->json('data.ocr_languages.required'));
        $this->assertStringNotContainsString('hotovo', (string) $response->getContent(), 'No text is ever returned.');
    }

    public function test_overview_lists_at_most_50_failed_attachments(): void
    {
        Sanctum::actingAs($this->admin);
        $document = $this->makeDocument($this->user);

        foreach (range(1, 52) as $i) {
            $this->failedFile($document, ExtractionError::CorruptFile, "f$i.pdf");
        }

        $this->getJson('/api/admin/indexing')->assertOk()->assertJsonCount(50, 'data.failed')->assertJsonPath('data.counts.failed', 52);
    }

    public function test_overview_reports_missing_tools_and_languages_without_shell_details(): void
    {
        Sanctum::actingAs($this->admin);
        $fake = storage_path('framework/testing/fake-tesseract-'.getmypid());
        file_put_contents($fake, "#!/bin/sh\necho 'List of available languages in \"/secret/tessdata/\" (2):'\necho eng\necho osd\n");
        chmod($fake, 0755);
        config([
            'contexico.extraction.pdftotext' => '/nonexistent/pdftotext',
            'contexico.extraction.pdftoppm' => '',
            'contexico.extraction.tesseract' => $fake,
            'contexico.extraction.enabled' => false,
            'contexico.extraction.ocr_enabled' => false,
        ]);

        try {
            $response = $this->getJson('/api/admin/indexing')->assertOk();
        } finally {
            unlink($fake);
        }

        $response->assertJsonPath('data.tools', ['pdftotext' => false, 'pdftoppm' => false, 'tesseract' => true])
            ->assertJsonPath('data.ocr_languages', ['required' => ['ces', 'eng'], 'installed' => ['eng', 'osd'], 'missing' => ['ces']])
            ->assertJsonPath('data.extraction_enabled', false)->assertJsonPath('data.ocr_enabled', false);
        $this->assertStringNotContainsString('secret', (string) $response->getContent());
    }

    public function test_overview_says_whether_office_text_is_read_by_running_the_check_of_the_reader_without_paths(): void
    {
        Sanctum::actingAs($this->admin);
        $directory = storage_path('framework/testing/office-check-'.getmypid().'-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($directory);
        $fake = $directory.'/php-for-office';
        $results = [];

        try {
            foreach (['extensions' => "printf '%s\\n' \"$@\" > '$directory/args.txt'\nexit 7", 'start' => 'exit 1', 'signal' => 'kill -SEGV $$', 'ok' => 'exit 0'] as $case => $body) {
                File::put($fake, "#!/bin/sh\n$body\n");
                chmod($fake, 0755);
                config(['contexico.extraction.php' => $fake]);
                $results[$case] = $this->getJson('/api/admin/indexing')->assertOk();
            }
            config(['contexico.extraction.php' => $directory.'/no-such-php']);
            $results['missing'] = $this->getJson('/api/admin/indexing')->assertOk();
            $arguments = explode("\n", trim(File::get($directory.'/args.txt')));
        } finally {
            File::deleteDirectory($directory);
        }

        $skipped = ['attachments' => 0, 'inbox_items' => 0];
        $this->assertSame(['available' => false, 'problem' => 'extensions', 'skipped' => $skipped], $results['extensions']->json('data.office'));
        $this->assertSame(['available' => false, 'problem' => 'start', 'skipped' => $skipped], $results['start']->json('data.office'));
        $this->assertSame(['available' => false, 'problem' => 'start', 'skipped' => $skipped], $results['signal']->json('data.office'));
        $this->assertSame(['available' => false, 'problem' => 'start', 'skipped' => $skipped], $results['missing']->json('data.office'));
        $this->assertSame(['available' => true, 'problem' => null, 'skipped' => $skipped], $results['ok']->json('data.office'));
        $this->assertSame(['-d', 'memory_limit=256M', '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-d', 'html_errors=0', base_path('bin/package-text.php'), '--check'], $arguments, 'The same command as reading.');
        foreach ($results as $case => $response) {
            $this->assertStringNotContainsString($directory, (string) $response->getContent(), $case);
            $this->assertStringNotContainsString('package-text.php', (string) $response->getContent(), $case);
        }
    }

    #[Group('extraction-binaries')]
    public function test_overview_with_the_php_of_the_queue_reads_office_text(): void
    {
        $this->requirePackageReader();
        Sanctum::actingAs($this->admin);
        config(['contexico.extraction.php' => PHP_BINARY]);

        $this->getJson('/api/admin/indexing')->assertOk()
            ->assertJsonPath('data.office', ['available' => true, 'problem' => null, 'skipped' => ['attachments' => 0, 'inbox_items' => 0]]);
    }

    public function test_overview_counts_what_the_skipped_option_of_the_command_would_queue(): void
    {
        $cases = $this->buildPackageTextCases();
        Sanctum::actingAs($cases->admin);

        $this->getJson('/api/admin/indexing')->assertOk()
            ->assertJsonPath('data.office.skipped', ['attachments' => count($cases->selectedAttachmentIds()), 'inbox_items' => count($cases->selectedItemIds())]);
        $this->assertSame([6, 4], [count($cases->selectedAttachmentIds()), count($cases->selectedItemIds())]);

        $command = $this->artisan('contexico:index-files', ['--skipped' => true]);
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->assertSuccessful()->run();

        $this->getJson('/api/admin/indexing')->assertOk()->assertJsonPath('data.office.skipped', ['attachments' => 0, 'inbox_items' => 0]);
    }

    public function test_overview_without_tesseract_reports_every_language_as_missing(): void
    {
        Sanctum::actingAs($this->admin);
        config(['contexico.extraction.tesseract' => 'surely-not-installed-tesseract']);

        $this->getJson('/api/admin/indexing')->assertOk()
            ->assertJsonPath('data.tools.tesseract', false)
            ->assertJsonPath('data.ocr_languages.missing', ['ces', 'eng']);
    }

    public function test_retry_failed_requeues_only_failed_attachments_and_audits_the_count(): void
    {
        Sanctum::actingAs($this->admin);
        $failed = [$this->failedFile(), $this->failedFile()];
        $done = $this->indexedFile($this->document, 'hotovo');
        $skipped = $this->storedFile($this->document);
        $this->textFor($skipped, ['status' => ExtractionStatus::Skipped, 'error_code' => ExtractionError::UnsupportedType]);

        $this->postJson('/api/admin/indexing/retry-failed')->assertStatus(202)->assertExactJson(['data' => ['requeued' => 2]]);

        foreach ($failed as $file) {
            $text = $this->textOf($file);
            $this->assertSame(ExtractionStatus::Pending, $text->status);
            $this->assertSame(0, $text->attempts);
            $this->assertNull($text->error_code);
            Queue::assertPushed(ExtractFileText::class, fn (ExtractFileText $job) => $job->fileId === $file->id);
        }
        Queue::assertPushed(ExtractFileText::class, 2);
        $this->assertSame(ExtractionStatus::Done, $this->textOf($done)->status);
        $this->assertSame(ExtractionStatus::Skipped, $this->textOf($skipped)->status);

        $event = AuditEvent::query()->where('event', 'indexing.retry_failed_requested')->sole();
        $this->assertSame($this->admin->id, $event->actor_id);
        $this->assertSame('indexing', $event->subject_type);
        $this->assertSame(['count' => 2], $event->context);

        $this->postJson('/api/admin/indexing/retry-failed')->assertStatus(202)->assertExactJson(['data' => ['requeued' => 0]]);
    }

    public function test_retry_failed_is_limited_per_request(): void
    {
        Sanctum::actingAs($this->admin);
        config(['contexico.extraction.retry_failed_limit' => 2]);
        $files = [$this->failedFile(), $this->failedFile(), $this->failedFile()];

        $this->postJson('/api/admin/indexing/retry-failed')->assertStatus(202)->assertJsonPath('data.requeued', 2);

        $this->assertSame(ExtractionStatus::Failed, $this->textOf($files[2])->status);
    }

    public function test_retry_failed_skips_missing_files_already_in_the_query_so_the_limit_takes_only_retryable_errors(): void
    {
        Sanctum::actingAs($this->admin);
        config(['contexico.extraction.retry_failed_limit' => 2]);
        $missing = [$this->failedFile(null, ExtractionError::FileMissing), $this->failedFile(null, ExtractionError::FileMissing), $this->failedFile(null, ExtractionError::FileMissing)];
        $retryable = [$this->failedFile(null, ExtractionError::Timeout), $this->failedFile(null, ExtractionError::CorruptFile), $this->failedFile(null, ExtractionError::Unexpected)];

        $this->postJson('/api/admin/indexing/retry-failed')->assertStatus(202)->assertExactJson(['data' => ['requeued' => 2]]);
        $this->assertSame([ExtractionStatus::Pending, ExtractionStatus::Pending, ExtractionStatus::Failed], array_map(fn (DocumentFile $file) => $this->textOf($file)->status, $retryable));
        $this->postJson('/api/admin/indexing/retry-failed')->assertStatus(202)->assertExactJson(['data' => ['requeued' => 1]]);
        $this->postJson('/api/admin/indexing/retry-failed')->assertStatus(202)->assertExactJson(['data' => ['requeued' => 0]]);

        foreach ($missing as $file) {
            $this->assertSame([ExtractionStatus::Failed, ExtractionError::FileMissing], [$this->textOf($file)->status, $this->textOf($file)->error_code]);
            Queue::assertNotPushed(ExtractFileText::class, fn (ExtractFileText $job) => $job->fileId === $file->id);
        }
        Queue::assertPushed(ExtractFileText::class, 3);
        $this->assertSame(['count' => 0], AuditEvent::query()->where('event', 'indexing.retry_failed_requested')->latest('id')->firstOrFail()->context);
        $this->getJson('/api/admin/indexing')->assertOk()->assertJsonPath('data.counts.failed', 3)->assertJsonPath('data.failed.0.error_code', 'file_missing')->assertJsonPath('data.retryable', 0);
    }

    public function test_overview_counts_the_failures_retry_takes_so_the_page_can_tell_why_the_button_does_nothing(): void
    {
        Sanctum::actingAs($this->admin);
        $this->failedFile(null, ExtractionError::FileMissing);
        $this->failedFile(null, ExtractionError::FileMissing);

        $this->getJson('/api/admin/indexing')->assertOk()->assertJsonPath('data.counts.failed', 2)->assertJsonPath('data.retryable', 0);

        $this->failedFile(null, ExtractionError::Timeout);
        $this->textFor($this->storedFile($this->document), ['status' => ExtractionStatus::Failed, 'attempts' => 3]);
        $this->getJson('/api/admin/indexing')->assertOk()->assertJsonPath('data.counts.failed', 4)->assertJsonPath('data.retryable', 2);
        $this->postJson('/api/admin/indexing/retry-failed')->assertStatus(202)->assertJsonPath('data.requeued', 2);
        $this->getJson('/api/admin/indexing')->assertOk()->assertJsonPath('data.retryable', 0);

        $this->actingAs($this->admin, 'web')->get('/indexing')->assertOk()
            ->assertSee(':disabled="busy || info.retryable === 0"', false)->assertSee('id="indexing-retry-missing"', false)->assertSee(__('dms.indexing.retry_skips_missing'));
    }

    /**
     * A new incoming item with a stored file of a type with text and its text record ($status null: none).
     */
    private function newInboxItem(?ExtractionStatus $status, int $minutesAgo = 120): int
    {
        $item = (int) DB::table('inbox_items')->insertGetId([
            'status' => 'new', 'original_name' => 'faktura.pdf', 'source_name' => 'faktura.pdf', 'source_fingerprint' => hash('sha256', Str::uuid()->toString()), 'mime_type' => 'application/pdf',
            'size_bytes' => 4, 'sha256' => hash('sha256', 'item'), 'storage_key' => 'ab/'.Str::uuid(), 'attempts' => 0, 'imported_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($status !== null) {
            DB::table('inbox_item_texts')->insert(['inbox_item_id' => $item, 'status' => $status->value, 'attempts' => 1, 'content_truncated' => false, 'created_at' => now()->subMinutes($minutesAgo), 'updated_at' => now()->subMinutes($minutesAgo)]);
        }

        return $item;
    }

    private function stuckFile(ExtractionStatus $status = ExtractionStatus::Processing, int $minutesAgo = 120): DocumentFile
    {
        $file = $this->storedFile($this->document);
        $this->textFor($file, ['status' => $status, 'attempts' => 1]);
        DB::table('document_file_texts')->where('document_file_id', $file->id)->update(['updated_at' => now()->subMinutes($minutesAgo)]);

        return $file;
    }

    public function test_requeue_stuck_queues_stuck_and_unprocessed_texts_and_audits_only_the_counts(): void
    {
        Sanctum::actingAs($this->admin);
        $processing = $this->stuckFile();
        $pending = $this->stuckFile(ExtractionStatus::Pending);
        $young = $this->stuckFile(ExtractionStatus::Processing, 30);
        $unprocessed = $this->storedFile($this->document, 'text', 'text/plain', 'poznamka.txt');
        $failed = $this->failedFile();
        $item = $this->newInboxItem(ExtractionStatus::Processing);
        $newItem = $this->newInboxItem(null);

        $this->getJson('/api/admin/indexing')->assertOk()->assertJsonPath('data.stuck', ['attachments' => ['stuck' => 2, 'unprocessed' => 1], 'inbox_items' => ['stuck' => 1, 'unprocessed' => 1]]);

        $response = $this->postJson('/api/admin/indexing/requeue-stuck')->assertStatus(202)->assertExactJson(['data' => ['queued' => ['attachments' => 3, 'inbox_items' => 2], 'remaining' => 0]]);

        foreach ([$processing, $pending, $unprocessed] as $file) {
            Queue::assertPushed(ExtractFileText::class, fn (ExtractFileText $job) => $job->fileId === $file->id);
        }
        Queue::assertPushed(ExtractFileText::class, 3);
        Queue::assertPushed(ExtractInboxItemText::class, 2);
        Queue::assertNotPushed(ExtractInboxItemText::class, fn (ExtractInboxItemText $job) => $job->allowAssign);
        $this->assertSame([ExtractionStatus::Processing, ExtractionStatus::Failed], [$this->textOf($young)->status, $this->textOf($failed)->status]);
        foreach ([$item, $newItem] as $id) {
            $this->assertSame('pending', DB::table('inbox_item_texts')->where('inbox_item_id', $id)->value('status'));
        }

        $event = AuditEvent::query()->where('event', AuditEventType::IndexingStuckRequeued->value)->sole();
        $this->assertSame([$this->admin->id, 'indexing'], [$event->actor_id, $event->subject_type]);
        $this->assertSame(['count' => 5, 'attachments' => 3, 'inbox_items' => 2], $event->context);
        foreach (['cs' => 'nové zařazení uvízlých a nezpracovaných textů (5)', 'en' => 'requeued stuck and unprocessed texts (5)'] as $locale => $sentence) {
            $this->assertStringContainsString($sentence, trans('dms.audit.events.indexing.stuck_requeued', ['actor' => 'Správce', 'count' => 5], $locale));
        }
        $this->getJson('/api/audit?event=indexing.stuck_requeued')->assertOk()->assertJsonPath('data.0.sentence', $this->admin->name.' – nové zařazení uvízlých a nezpracovaných textů (5)');
        foreach ([(string) $response->getContent(), (string) json_encode($event->context)] as $json) {
            foreach ([...DB::table('document_files')->pluck('storage_key')->all(), ...DB::table('inbox_items')->pluck('storage_key')->all(), 'storage_key', storage_path(), base_path()] as $secret) {
                $this->assertStringNotContainsString((string) $secret, $json);
            }
        }

        $this->getJson('/api/admin/indexing')->assertOk()->assertJsonPath('data.stuck', ['attachments' => ['stuck' => 0, 'unprocessed' => 0], 'inbox_items' => ['stuck' => 0, 'unprocessed' => 0]]);
        $this->postJson('/api/admin/indexing/requeue-stuck')->assertStatus(202)->assertExactJson(['data' => ['queued' => ['attachments' => 0, 'inbox_items' => 0], 'remaining' => 0]]);
        $this->assertSame(['count' => 0, 'attachments' => 0, 'inbox_items' => 0], AuditEvent::query()->where('event', AuditEventType::IndexingStuckRequeued->value)->latest('id')->firstOrFail()->context);
    }

    public function test_requeue_stuck_takes_at_most_the_limit_a_click_and_tells_how_many_remain(): void
    {
        Sanctum::actingAs($this->admin);
        config(['contexico.extraction.retry_failed_limit' => 2]);
        $files = [$this->stuckFile(), $this->stuckFile(), $this->stuckFile()];
        $item = $this->newInboxItem(null);

        $this->postJson('/api/admin/indexing/requeue-stuck')->assertStatus(202)->assertExactJson(['data' => ['queued' => ['attachments' => 2, 'inbox_items' => 0], 'remaining' => 2]]);
        $this->assertSame(ExtractionStatus::Processing, $this->textOf($files[2])->status);
        $this->postJson('/api/admin/indexing/requeue-stuck')->assertStatus(202)->assertExactJson(['data' => ['queued' => ['attachments' => 1, 'inbox_items' => 1], 'remaining' => 0]]);
        Queue::assertPushed(ExtractFileText::class, 3);
        Queue::assertPushed(ExtractInboxItemText::class, fn (ExtractInboxItemText $job) => $job->itemId === $item);
        $this->assertSame([2, 2], AuditEvent::query()->where('event', AuditEventType::IndexingStuckRequeued->value)->orderBy('id')->get()->map(fn (AuditEvent $event) => $event->context['count'])->all());
    }

    public function test_the_indexing_page_shows_the_stuck_block_with_a_confirmed_button_in_both_languages(): void
    {
        foreach (['cs' => ['Uvízlé a nezpracované', 'Znovu zařadit uvízlé a nezpracované přílohy'], 'en' => ['Stuck and unprocessed', 'Requeue stuck and unprocessed attachments']] as $locale => [$title, $button]) {
            $this->admin->forceFill(['locale' => $locale])->save();
            $this->actingAs($this->admin, 'web')->get('/indexing')->assertOk()
                ->assertSee('id="indexing-stuck"', false)->assertSee($title)->assertSee($button)
                ->assertSee(':disabled="busy || stuckTotal === 0"', false)->assertSee("await dms.confirm(t.stuckConfirm, 'warning')", false)->assertSee("'/admin/indexing/requeue-stuck'", false);
        }
    }

    public function test_default_limits_follow_the_specification(): void
    {
        $this->assertSame(500, config('contexico.extraction.retry_failed_limit'));
        $this->assertSame(50, config('contexico.extraction.failed_list_limit'));
        $this->assertLessThan((int) config('contexico.search.per_minute'), (int) config('contexico.search.indexing_per_minute'), 'Administration is throttled more strictly than search.');
    }

    public function test_reindex_queues_the_attachment_and_audits_the_admin(): void
    {
        Sanctum::actingAs($this->admin);
        $file = $this->indexedFile($this->document, 'stary text');

        $this->postJson("/api/documents/{$this->document->id}/files/{$file->id}/reindex")->assertStatus(202)
            ->assertExactJson(['data' => ['file_id' => $file->id, 'text_status' => 'pending']]);

        $text = $this->textOf($file);
        $this->assertSame(ExtractionStatus::Pending, $text->status);
        $this->assertSame(0, $text->attempts);
        Queue::assertPushed(ExtractFileText::class, fn (ExtractFileText $job) => $job->fileId === $file->id);
        $event = AuditEvent::query()->where('event', 'file.reindex_requested')->sole();
        $this->assertSame($this->admin->id, $event->actor_id);
        $this->assertSame($this->document->id, $event->subject_id);
        $this->assertSame(['file_id' => $file->id], $event->context);

        $this->postJson("/api/documents/{$this->document->id}/files/{$file->id}/reindex")->assertStatus(409);
        $this->assertSame(1, AuditEvent::query()->where('event', 'file.reindex_requested')->count());
    }

    public function test_reindex_of_an_attachment_without_record_creates_it(): void
    {
        Sanctum::actingAs($this->admin);
        $file = $this->storedFile($this->document);

        $this->postJson("/api/documents/{$this->document->id}/files/{$file->id}/reindex")->assertStatus(202);

        $this->assertSame(ExtractionStatus::Pending, $this->textOf($file)->status);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function busyStatuses(): array
    {
        return ['pending' => ['pending'], 'processing' => ['processing']];
    }

    #[DataProvider('busyStatuses')]
    public function test_reindex_conflicts_while_the_attachment_is_processed(string $status): void
    {
        Sanctum::actingAs($this->admin);
        $file = $this->storedFile($this->document);
        $this->textFor($file, ['status' => $status]);

        $this->postJson("/api/documents/{$this->document->id}/files/{$file->id}/reindex")->assertStatus(409);
        Queue::assertNothingPushed();
    }

    public function test_reindex_of_a_removed_attachment_conflicts(): void
    {
        Sanctum::actingAs($this->admin);
        $file = $this->failedFile();
        $file->forceFill(['removed_at' => now()])->save();

        $this->postJson("/api/documents/{$this->document->id}/files/{$file->id}/reindex")->assertStatus(409);
        $this->assertSame(ExtractionStatus::Failed, $this->textOf($file)->status);
    }

    public function test_reindex_rejects_an_attachment_of_another_document(): void
    {
        Sanctum::actingAs($this->admin);
        $other = $this->makeDocument($this->user);
        $file = $this->failedFile($other);

        $this->postJson("/api/documents/{$this->document->id}/files/{$file->id}/reindex")->assertNotFound();
        $this->postJson("/api/documents/{$this->document->id}/files/999999/reindex")->assertNotFound();
        $this->postJson('/api/documents/999999/files/'.$file->id.'/reindex')->assertNotFound();
        $this->assertSame(ExtractionStatus::Failed, $this->textOf($file)->status);
    }

    public function test_reindex_works_for_documents_in_any_state(): void
    {
        Sanctum::actingAs($this->admin);
        $file = $this->failedFile();
        $this->document->forceFill(['status' => 'approved'])->save();

        $this->postJson("/api/documents/{$this->document->id}/files/{$file->id}/reindex")->assertStatus(202);
        $this->assertSame('approved', $this->document->refresh()->status);
    }

    public function test_attachment_list_exposes_the_text_status_without_the_text(): void
    {
        Sanctum::actingAs($this->user);
        $done = $this->indexedFile($this->document, 'tajny obsah prilohy');
        $this->textOf($done)->forceFill(['content_truncated' => true])->save();
        $failed = $this->failedFile();
        $plain = $this->storedFile($this->document, 'x', 'text/plain', 'a.txt');
        $removed = $this->indexedFile($this->document, 'odebrano');
        $removed->forceFill(['removed_at' => now()])->save();

        $response = $this->getJson("/api/documents/{$this->document->id}/files")->assertOk();

        $this->assertSame([$done->id, $failed->id, $plain->id], array_column($response->json('data'), 'id'));
        $this->assertSame(['done', 'text_layer', null, true, true], [
            $response->json('data.0.text_status'), $response->json('data.0.text_method'), $response->json('data.0.error_code'), $response->json('data.0.has_text'), $response->json('data.0.content_truncated'),
        ]);
        $this->assertSame(['failed', 'corrupt_file'], [$response->json('data.1.text_status'), $response->json('data.1.error_code')]);
        $this->assertNull($response->json('data.2.text_status'));
        $this->assertStringNotContainsString('tajny obsah', (string) $response->getContent());
        $this->assertArrayNotHasKey('content', $response->json('data.0'));
    }

    public function test_attachment_list_of_an_invisible_document_is_not_found(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson("/api/documents/{$this->document->id}/files")->assertNotFound();
        $this->getJson('/api/documents/999999/files')->assertNotFound();
    }

    public function test_document_detail_includes_the_text_status_of_attachments(): void
    {
        Sanctum::actingAs($this->user);
        $this->failedFile();

        $this->getJson("/api/documents/{$this->document->id}")->assertOk()
            ->assertJsonPath('data.files.0.text_status', 'failed')
            ->assertJsonPath('data.files.0.error_code', 'corrupt_file');
    }

    public function test_administration_endpoints_are_rate_limited(): void
    {
        Sanctum::actingAs($this->admin);
        config(['contexico.search.indexing_per_minute' => 2]);

        $this->getJson('/api/admin/indexing')->assertOk();
        $this->postJson('/api/admin/indexing/retry-failed')->assertStatus(202);
        $this->getJson('/api/admin/indexing')->assertStatus(429);
        $this->postJson('/api/admin/indexing/requeue-stuck')->assertStatus(429);
    }
}
