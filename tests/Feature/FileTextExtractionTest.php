<?php

namespace Tests\Feature;

use App\Enums\ExtractionError;
use App\Enums\ExtractionMethod;
use App\Enums\ExtractionStatus;
use App\Extraction\FileTextProcessor;
use App\Extraction\RetryExtraction;
use App\Jobs\ExtractFileText;
use App\Models\AuditEvent;
use App\Models\Document;
use App\Models\DocumentFile;
use App\Models\DocumentFileText;
use App\Models\User;
use App\Storage\DocumentStorage;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsDocuments;
use Tests\Concerns\BuildsFileTexts;
use Tests\Fakes\FailingDocumentStorage;
use Tests\TestCase;

class FileTextExtractionTest extends TestCase
{
    use BuildsDocuments, BuildsFileTexts, RefreshDatabase;

    private User $user;

    private Document $document;

    private string $tempRoot;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('documents');
        $this->tempRoot = storage_path('framework/testing/extraction-'.getmypid());
        config(['contexico.extraction.temp_dir' => $this->tempRoot]);
        $this->user = User::factory()->create();
        Sanctum::actingAs($this->user);
        $this->document = $this->makeDocument($this->user);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tempRoot);
        parent::tearDown();
    }

    private function pendingFile(string $content = 'raw', string $mime = 'application/pdf', string $name = 'smlouva.pdf'): DocumentFile
    {
        $file = $this->storedFile($this->document, $content, $mime, $name);
        $this->textFor($file);

        return $file;
    }

    /**
     * @return list<string>
     */
    private function tempEntries(): array
    {
        return is_dir($this->tempRoot) ? array_values(array_diff(scandir($this->tempRoot) ?: [], ['.', '..'])) : [];
    }

    public function test_upload_creates_pending_record_and_dispatches_a_unique_job_after_commit(): void
    {
        Queue::fake();
        $fake = $this->fakeExtractor();

        $this->postFile($this->document, self::upload('sample.pdf'))->assertCreated()
            ->assertJsonPath('data.text_status', 'pending')->assertJsonPath('data.has_text', false);

        $file = DocumentFile::query()->sole();
        $this->assertSame(ExtractionStatus::Pending, $this->textOf($file)->status);
        $this->assertSame(0, $this->textOf($file)->attempts);
        Queue::assertPushed(ExtractFileText::class, fn (ExtractFileText $job) => $job->fileId === $file->id && $job->uniqueId() === (string) $file->id);
        Queue::assertPushed(ExtractFileText::class, 1);
        $this->assertSame([], $fake->calls, 'Upload does not wait for the extraction.');
    }

    public function test_job_is_unique_queued_retried_three_times_with_growing_backoff_and_longer_timeout(): void
    {
        $job = new ExtractFileText(5);

        $this->assertInstanceOf(ShouldQueue::class, $job);
        $this->assertInstanceOf(ShouldBeUnique::class, $job);
        $this->assertSame(3, $job->tries);
        $this->assertGreaterThan((int) config('contexico.extraction.timeout'), $job->timeout);
        $backoff = $job->backoff();
        $this->assertCount(2, $backoff);
        $this->assertGreaterThan($backoff[0], $backoff[1]);
    }

    public function test_upload_succeeds_when_the_queue_is_unavailable(): void
    {
        config(['queue.default' => 'missing-connection']);

        $this->postFile($this->document, self::upload('sample.pdf'))->assertCreated()->assertJsonPath('data.text_status', 'pending');

        $this->assertSame(ExtractionStatus::Pending, $this->textOf(DocumentFile::query()->sole())->status);
    }

    public function test_upload_succeeds_when_the_tools_are_missing_and_the_queue_runs_synchronously(): void
    {
        config(['queue.default' => 'sync', 'contexico.extraction.pdftotext' => '/nonexistent/pdftotext']);

        $this->postFile($this->document, self::upload('sample.pdf'))->assertCreated();

        $text = $this->textOf(DocumentFile::query()->sole());
        $this->assertContains($text->status, [ExtractionStatus::Pending, ExtractionStatus::Failed]);
        $this->assertSame(ExtractionError::BinaryMissing, $text->error_code);
        $this->assertNull($text->content);
    }

    public function test_successful_extraction_stores_normalized_text_and_writes_a_system_audit_event(): void
    {
        $fake = $this->fakeExtractor()->returns("  Příliš\x00  žluťoučký\r\n\n kůň \x07úpěl  ", ExtractionMethod::TextLayer, 3);
        $file = $this->pendingFile('%PDF original', 'application/pdf', 'tajna <smlouva>.pdf');

        $this->runExtraction($file);

        $text = $this->textOf($file);
        $this->assertSame(ExtractionStatus::Done, $text->status);
        $this->assertSame(ExtractionMethod::TextLayer, $text->method);
        $this->assertSame(3, $text->pages);
        $this->assertSame("Příliš žluťoučký\nkůň úpěl", $text->content, 'White space is collapsed within a line, lines are kept.');
        $this->assertFalse($text->content_truncated);
        $this->assertNull($text->error_code);
        $this->assertSame(1, $text->attempts);
        $this->assertNotNull($text->started_at);
        $this->assertNotNull($text->finished_at);

        $this->assertCount(1, $fake->calls);
        $this->assertSame('%PDF original', $fake->calls[0]['content']);
        $this->assertSame('application/pdf', $fake->calls[0]['mime']);
        $this->assertStringNotContainsString('smlouva', $fake->calls[0]['path'], 'The tool never sees the user supplied name.');
        $this->assertStringStartsWith($this->tempRoot.'/', $fake->calls[0]['path']);
        $this->assertMatchesRegularExpression('#/[0-9a-f-]{36}/[0-9a-f]{16}$#', $fake->calls[0]['path']);

        $event = AuditEvent::query()->where('event', 'file.text_extracted')->sole();
        $this->assertNull($event->actor_id);
        $this->assertNull($event->ip_address);
        $this->assertSame('document', $event->subject_type);
        $this->assertSame($this->document->id, $event->subject_id);
        $this->assertSame(['file_id' => $file->id, 'method' => 'text_layer', 'pages' => 3, 'truncated' => false, 'bytes' => strlen('Příliš žluťoučký kůň úpěl')], $event->context);
        $this->assertStringNotContainsString('kůň', json_encode($event->context, JSON_UNESCAPED_UNICODE) ?: '');
    }

    public function test_extractor_receives_the_mime_type_detected_on_upload_not_the_file_name(): void
    {
        $fake = $this->fakeExtractor()->returns('text', ExtractionMethod::Plain, null);
        $file = $this->pendingFile('plain text', 'text/plain', 'looks-like.pdf');

        $this->runExtraction($file);

        $this->assertSame('text/plain', $fake->calls[0]['mime']);
        $this->assertSame(ExtractionMethod::Plain, $this->textOf($file)->method);
        $this->assertNull($this->textOf($file)->pages);
    }

    public function test_temporary_directory_is_unique_and_removed_after_success_failure_and_crash(): void
    {
        config(['contexico.extraction.tries' => 1]);
        $fake = $this->fakeExtractor()->returns('one')->fails(ExtractionError::CorruptFile)->crashes();

        foreach (range(1, 3) as $i) {
            $file = $this->pendingFile("content $i");
            $this->runExtraction($file);
            $this->assertTrue($fake->calls[$i - 1]['dir_exists']);
            $this->assertSame([], $this->tempEntries(), "Temp directory cleaned after run $i.");
        }

        $this->assertCount(3, array_unique(array_map(fn (array $call) => dirname($call['path']), $fake->calls)));
    }

    public function test_temporary_directory_is_removed_when_the_storage_fails(): void
    {
        Log::spy();
        $this->fakeExtractor();
        $file = $this->pendingFile();
        $this->app->instance(DocumentStorage::class, new FailingDocumentStorage);

        try {
            $this->runExtraction($file);
            $this->fail('Unexpected errors are retried.');
        } catch (RetryExtraction) {
        }

        $this->assertSame([], $this->tempEntries());
        $this->assertSame(ExtractionError::Unexpected, $this->textOf($file)->error_code);
    }

    public function test_a_deleted_file_fails_at_once_as_file_missing_without_retries(): void
    {
        Log::spy();
        $fake = $this->fakeExtractor();
        $file = $this->pendingFile();
        Storage::disk('documents')->delete($file->storage_key);

        $this->runExtraction($file);

        $text = $this->textOf($file);
        $this->assertSame([ExtractionStatus::Failed, ExtractionError::FileMissing, 1], [$text->status, $text->error_code, $text->attempts], 'Trying again does not help until the file is restored.');
        $this->assertSame([], $fake->calls);
        $this->assertSame([], $this->tempEntries());
        $this->assertSame(['file_id' => $file->id, 'error_code' => 'file_missing'], AuditEvent::query()->where('event', 'file.extraction_failed')->sole()->context);
        $this->assertFalse(ExtractionError::FileMissing->isTransient());
        $this->assertFalse(ExtractionError::FileMissing->isSkip());
    }

    public function test_file_without_recognisable_text_is_done_without_content(): void
    {
        $this->fakeExtractor()->returns("  \n\t \x00 ", ExtractionMethod::Ocr, 1);
        $file = $this->pendingFile();

        $this->runExtraction($file);

        $text = $this->textOf($file);
        $this->assertSame(ExtractionStatus::Done, $text->status);
        $this->assertNull($text->content);
        $this->assertSame(0, AuditEvent::query()->where('event', 'file.text_extracted')->sole()->context['bytes']);
        $this->getJson("/api/documents/{$this->document->id}/files")->assertOk()
            ->assertJsonPath('data.0.text_status', 'done')->assertJsonPath('data.0.has_text', false);
    }

    public function test_a_type_the_extractor_does_not_read_is_skipped_without_calling_it(): void
    {
        $fake = $this->fakeExtractor();
        $file = $this->pendingFile('PK', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'a.docx');

        $this->runExtraction($file);

        $text = $this->textOf($file);
        $this->assertSame(ExtractionStatus::Skipped, $text->status);
        $this->assertSame(ExtractionError::UnsupportedType, $text->error_code);
        $this->assertSame([], $fake->calls);
        $this->assertSame(0, AuditEvent::query()->where('event', 'like', 'file.%')->count());
    }

    /**
     * @return array<string, array{ExtractionError}>
     */
    public static function permanentErrors(): array
    {
        return [
            'corrupt' => [ExtractionError::CorruptFile],
            'password' => [ExtractionError::PasswordProtected],
            'too large' => [ExtractionError::TooLarge],
        ];
    }

    #[DataProvider('permanentErrors')]
    public function test_permanent_errors_fail_immediately_and_are_not_retried(ExtractionError $error): void
    {
        $fake = $this->fakeExtractor()->fails($error);
        $file = $this->pendingFile();

        $this->runExtraction($file);

        $text = $this->textOf($file);
        $this->assertSame(ExtractionStatus::Failed, $text->status);
        $this->assertSame($error, $text->error_code);
        $this->assertSame(1, $text->attempts);
        $this->assertNull($text->content);
        $this->assertCount(1, $fake->calls);

        $event = AuditEvent::query()->where('event', 'file.extraction_failed')->sole();
        $this->assertNull($event->actor_id);
        $this->assertSame(['file_id' => $file->id, 'error_code' => $error->value], $event->context);

        $this->runExtraction($file);
        $this->assertCount(1, $fake->calls, 'A failed attachment is not processed again by a stray job.');
    }

    /**
     * @return array<string, array{ExtractionError}>
     */
    public static function transientErrors(): array
    {
        return [
            'binary missing' => [ExtractionError::BinaryMissing],
            'timeout' => [ExtractionError::Timeout],
            'ocr failed' => [ExtractionError::OcrFailed],
        ];
    }

    #[DataProvider('transientErrors')]
    public function test_transient_errors_are_retried_and_fail_after_the_last_attempt(ExtractionError $error): void
    {
        $fake = $this->fakeExtractor()->fails($error)->fails($error)->fails($error);
        $file = $this->pendingFile();

        foreach ([1, 2] as $attempt) {
            try {
                $this->runExtraction($file);
                $this->fail('The job must be released for another attempt.');
            } catch (RetryExtraction $e) {
                $this->assertSame($error->value, $e->getMessage());
            }

            $text = $this->textOf($file);
            $this->assertSame(ExtractionStatus::Pending, $text->status);
            $this->assertSame($attempt, $text->attempts);
            $this->assertSame($error, $text->error_code);
            $this->assertSame(0, AuditEvent::query()->where('event', 'file.extraction_failed')->count());
        }

        $this->runExtraction($file);

        $text = $this->textOf($file);
        $this->assertSame(ExtractionStatus::Failed, $text->status);
        $this->assertSame(3, $text->attempts);
        $this->assertSame($error, $text->error_code);
        $this->assertCount(3, $fake->calls);
        $this->assertSame(1, AuditEvent::query()->where('event', 'file.extraction_failed')->count());
    }

    public function test_transient_error_followed_by_success_ends_done(): void
    {
        $this->fakeExtractor()->fails(ExtractionError::Timeout)->returns('druhy pokus');
        $file = $this->pendingFile();

        try {
            $this->runExtraction($file);
        } catch (RetryExtraction) {
        }
        $this->runExtraction($file);

        $text = $this->textOf($file);
        $this->assertSame(ExtractionStatus::Done, $text->status);
        $this->assertSame(2, $text->attempts);
        $this->assertNull($text->error_code);
        $this->assertSame('druhy pokus', $text->content);
    }

    public function test_crash_is_reported_as_unexpected_without_leaking_details(): void
    {
        $log = Log::spy();
        config(['contexico.extraction.tries' => 1]);
        $this->fakeExtractor()->crashes();
        $file = $this->pendingFile();

        $this->runExtraction($file);

        $text = $this->textOf($file);
        $this->assertSame(ExtractionStatus::Failed, $text->status);
        $this->assertSame(ExtractionError::Unexpected, $text->error_code);
        $this->assertStringNotContainsString('secret', json_encode(AuditEvent::query()->pluck('context')) ?: '');
        $log->shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => ! str_contains((string) json_encode($context), 'secret'));
    }

    /**
     * @return array<string, array{ExtractionError}>
     */
    public static function skipErrors(): array
    {
        return ['ocr disabled' => [ExtractionError::OcrDisabled], 'unsupported' => [ExtractionError::UnsupportedType]];
    }

    #[DataProvider('skipErrors')]
    public function test_skip_errors_from_the_extractor_end_skipped_without_audit(ExtractionError $error): void
    {
        $this->fakeExtractor()->fails($error);
        $file = $this->pendingFile('img', 'image/png', 'scan.png');

        $this->runExtraction($file);

        $this->assertSame(ExtractionStatus::Skipped, $this->textOf($file)->status);
        $this->assertSame($error, $this->textOf($file)->error_code);
        $this->assertSame(0, AuditEvent::query()->where('event', 'file.extraction_failed')->count());
    }

    public function test_disabled_extraction_skips_without_calling_the_extractor(): void
    {
        config(['contexico.extraction.enabled' => false]);
        $fake = $this->fakeExtractor();
        $file = $this->pendingFile();

        $this->runExtraction($file);

        $this->assertSame(ExtractionStatus::Skipped, $this->textOf($file)->status);
        $this->assertSame(ExtractionError::ExtractionDisabled, $this->textOf($file)->error_code);
        $this->assertSame([], $fake->calls);
    }

    public function test_truncation_flag_from_the_extractor_is_kept(): void
    {
        $this->fakeExtractor()->returns('prvnich padesat stran', ExtractionMethod::Ocr, 80, true);
        $file = $this->pendingFile();

        $this->runExtraction($file);

        $this->assertTrue($this->textOf($file)->content_truncated);
        $this->assertTrue(AuditEvent::query()->where('event', 'file.text_extracted')->sole()->context['truncated']);
    }

    public function test_text_is_truncated_to_the_byte_limit_on_a_character_boundary(): void
    {
        config(['contexico.extraction.max_text_bytes' => 10]);
        $this->fakeExtractor()->returns('ččččččč');
        $file = $this->pendingFile();

        $this->runExtraction($file);

        $text = $this->textOf($file);
        $this->assertSame('ččččč', $text->content);
        $this->assertTrue($text->content_truncated);
        $this->assertTrue(mb_check_encoding((string) $text->content, 'UTF-8'));
    }

    public function test_attachment_removed_before_processing_is_not_extracted(): void
    {
        $fake = $this->fakeExtractor();
        $file = $this->pendingFile();
        $file->forceFill(['removed_at' => now()])->save();

        $this->runExtraction($file);

        $this->assertSame(ExtractionStatus::Removed, $this->textOf($file)->status);
        $this->assertSame([], $fake->calls);
    }

    public function test_attachment_removed_during_processing_gets_no_text(): void
    {
        $file = $this->pendingFile();
        $this->fakeExtractor()->returns('tajny obsah')->during(function () use ($file) {
            $this->deleteJson("/api/documents/{$this->document->id}/files/{$file->id}")->assertNoContent();
        });

        $this->runExtraction($file);

        $text = $this->textOf($file);
        $this->assertSame(ExtractionStatus::Removed, $text->status);
        $this->assertNull($text->content);
        $this->assertSame(0, AuditEvent::query()->where('event', 'file.text_extracted')->count());
    }

    public function test_attachment_removed_during_a_failing_run_records_no_failure(): void
    {
        $file = $this->pendingFile();
        $this->fakeExtractor()->fails(ExtractionError::CorruptFile)->during(function () use ($file) {
            $file->forceFill(['removed_at' => now()])->save();
        });

        $this->runExtraction($file);

        $this->assertSame(ExtractionStatus::Removed, $this->textOf($file)->status);
        $this->assertSame(0, AuditEvent::query()->where('event', 'file.extraction_failed')->count());
    }

    public function test_removing_an_attachment_clears_its_text_in_the_same_request(): void
    {
        $file = $this->indexedFile($this->document, 'obsah k odebrani');

        $this->deleteJson("/api/documents/{$this->document->id}/files/{$file->id}")->assertNoContent();

        $text = $this->textOf($file);
        $this->assertSame(ExtractionStatus::Removed, $text->status);
        $this->assertNull($text->content);
    }

    public function test_failed_removal_keeps_the_text(): void
    {
        $file = $this->indexedFile($this->document, 'obsah zustava');
        DB::table('documents')->where('id', $this->document->id)->update(['status' => 'in_approval']);

        $this->deleteJson("/api/documents/{$this->document->id}/files/{$file->id}")->assertStatus(409);

        $this->assertSame('obsah zustava', $this->textOf($file)->content);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function lockedStatuses(): array
    {
        return ['in approval' => ['in_approval'], 'approved' => ['approved'], 'rejected' => ['rejected'], 'draft' => ['draft']];
    }

    #[DataProvider('lockedStatuses')]
    public function test_extraction_runs_in_every_document_state_and_does_not_touch_the_document(string $status): void
    {
        $this->fakeExtractor()->returns('text v kazdem stavu');
        $file = $this->pendingFile();
        $past = Carbon::parse('2026-01-01 10:00:00');
        DB::table('documents')->where('id', $this->document->id)->update(['status' => $status, 'updated_at' => $past]);

        $this->travel(1)->hours();
        $this->runExtraction($file);

        $this->assertSame(ExtractionStatus::Done, $this->textOf($file)->status);
        $row = DB::table('documents')->where('id', $this->document->id)->first();
        $this->assertNotNull($row);
        $this->assertSame($status, $row->status);
        $this->assertSame($past->toDateTimeString(), Carbon::parse($row->updated_at)->toDateTimeString());
    }

    public function test_job_without_record_or_with_finished_record_does_nothing(): void
    {
        $fake = $this->fakeExtractor();
        $orphan = $this->storedFile($this->document);
        $done = $this->indexedFile($this->document, 'hotovo');

        $this->runExtraction($orphan);
        $this->runExtraction($done);
        $this->runExtraction(999999);

        $this->assertSame([], $fake->calls);
        $this->assertSame(0, DocumentFileText::query()->where('document_file_id', $orphan->id)->count());
        $this->assertSame('hotovo', $this->textOf($done)->content);
    }

    public function test_failed_job_marks_a_stuck_record_as_failed_but_keeps_finished_ones(): void
    {
        $stuck = $this->pendingFile();
        $this->textOf($stuck)->forceFill(['status' => ExtractionStatus::Processing])->save();
        $done = $this->indexedFile($this->document, 'hotovo');

        (new ExtractFileText($stuck->id))->failed();
        (new ExtractFileText($done->id))->failed();
        (new ExtractFileText(999999))->failed();

        $this->assertSame(ExtractionStatus::Failed, $this->textOf($stuck)->status);
        $this->assertSame(ExtractionError::Unexpected, $this->textOf($stuck)->error_code);
        $this->assertSame(ExtractionStatus::Done, $this->textOf($done)->status);
    }

    public function test_failed_job_keeps_the_error_code_of_the_last_attempt(): void
    {
        $file = $this->pendingFile();
        $this->textOf($file)->forceFill(['status' => ExtractionStatus::Pending, 'error_code' => ExtractionError::Timeout, 'attempts' => 3])->save();

        (new ExtractFileText($file->id))->failed();

        $this->assertSame(ExtractionStatus::Failed, $this->textOf($file)->status);
        $this->assertSame(ExtractionError::Timeout, $this->textOf($file)->error_code);
        $this->assertSame(['file_id' => $file->id, 'error_code' => 'timeout'], AuditEvent::query()->where('event', 'file.extraction_failed')->sole()->context);
    }

    public function test_processing_record_left_by_a_killed_worker_is_picked_up_again(): void
    {
        $this->fakeExtractor()->returns('znovu');
        $file = $this->pendingFile();
        $this->textOf($file)->forceFill(['status' => ExtractionStatus::Processing, 'attempts' => 1])->save();

        $this->runExtraction($file);

        $this->assertSame(ExtractionStatus::Done, $this->textOf($file)->status);
        $this->assertSame(2, $this->textOf($file)->attempts);
    }

    public function test_job_handle_resolves_the_processor(): void
    {
        $this->fakeExtractor()->returns('pres kontejner');
        $file = $this->pendingFile();

        $this->app->call([new ExtractFileText($file->id), 'handle']);

        $this->assertSame('pres kontejner', $this->textOf($file)->content);
        $this->assertInstanceOf(FileTextProcessor::class, $this->app->make(FileTextProcessor::class));
    }
}
