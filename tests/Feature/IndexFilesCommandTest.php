<?php

namespace Tests\Feature;

use App\Classification\InboxClassifier;
use App\Enums\ExtractionError;
use App\Enums\ExtractionMethod;
use App\Enums\ExtractionStatus;
use App\Enums\ModuleStatus;
use App\Extraction\InboxTextProcessor;
use App\Jobs\ClassifyInboxItem;
use App\Jobs\ExtractFileText;
use App\Jobs\ExtractInboxItemText;
use App\Models\Document;
use App\Models\DocumentFile;
use App\Models\DocumentFileText;
use App\Models\InboxItemText;
use App\Models\Module;
use App\Models\User;
use App\Models\WebhookEvent;
use Illuminate\Bus\UniqueLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\PendingCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\BuildsDocuments;
use Tests\Concerns\BuildsFileTexts;
use Tests\Concerns\BuildsPackages;
use Tests\Concerns\BuildsPackageTextCases;
use Tests\Concerns\PackageTextCases;
use Tests\TestCase;

class IndexFilesCommandTest extends TestCase
{
    use BuildsDocuments, BuildsFileTexts, BuildsPackages, BuildsPackageTextCases, RefreshDatabase;

    private Document $document;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('documents');
        Queue::fake();
        $this->document = $this->makeDocument(User::factory()->create(), null, ['invoice_number' => 'FV-555', 'quantity' => 3, 'payment_method' => 'cash']);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function index(array $options = []): PendingCommand
    {
        $command = $this->artisan('contexico:index-files', $options);
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }

    public function test_missing_mode_queues_attachments_without_record_or_failed_and_backfills_search_text(): void
    {
        $new = $this->storedFile($this->document);
        $failed = $this->storedFile($this->document);
        $this->textFor($failed, ['status' => ExtractionStatus::Failed, 'error_code' => ExtractionError::Timeout, 'attempts' => 3]);
        $done = $this->indexedFile($this->document, 'hotovo');
        $skipped = $this->storedFile($this->document);
        $this->textFor($skipped, ['status' => ExtractionStatus::Skipped, 'error_code' => ExtractionError::UnsupportedType]);
        $removed = $this->storedFile($this->document);
        $removed->forceFill(['removed_at' => now()])->save();
        $this->assertNull($this->document->refresh()->search_text);

        $this->index()->expectsOutput('Queued 2 attachment(s), recalculated search text of 1 document(s).')->assertSuccessful();

        $this->assertSame(ExtractionStatus::Pending, $this->textOf($new)->status);
        $this->assertSame(ExtractionStatus::Pending, $this->textOf($failed)->status);
        $this->assertSame(0, $this->textOf($failed)->attempts);
        $this->assertNull($this->textOf($failed)->error_code);
        $this->assertSame('hotovo', $this->textOf($done)->content);
        $this->assertSame(ExtractionStatus::Skipped, $this->textOf($skipped)->status);
        $this->assertSame(0, DocumentFileText::query()->where('document_file_id', $removed->id)->count());
        Queue::assertPushed(ExtractFileText::class, 2);
        $this->assertSame('FV-555 3 cash', $this->document->refresh()->search_text);
    }

    public function test_missing_mode_queues_a_missing_file_only_once_it_is_back_and_all_mode_always(): void
    {
        $gone = $this->storedFile($this->document);
        $this->textFor($gone, ['status' => ExtractionStatus::Failed, 'error_code' => ExtractionError::FileMissing, 'attempts' => 1]);
        Storage::disk('documents')->delete($gone->storage_key);
        $restored = $this->storedFile($this->document);
        $this->textFor($restored, ['status' => ExtractionStatus::Failed, 'error_code' => ExtractionError::FileMissing, 'attempts' => 1]);

        $this->index()
            ->expectsOutput('Queued 1 attachment(s), recalculated search text of 1 document(s).')
            ->expectsOutput('Skipped 1 failed attachment(s) whose stored file is still missing; restore the file(s) and run the command again.')
            ->assertSuccessful();

        $this->assertSame([ExtractionStatus::Failed, ExtractionError::FileMissing], [$this->textOf($gone)->status, $this->textOf($gone)->error_code]);
        $this->assertSame([ExtractionStatus::Pending, null], [$this->textOf($restored)->status, $this->textOf($restored)->error_code]);
        Queue::assertNotPushed(ExtractFileText::class, fn (ExtractFileText $job) => $job->fileId === $gone->id);

        $this->index(['--all' => true])->expectsOutput('Queued 2 attachment(s), recalculated search text of 1 document(s).')->doesntExpectOutputToContain('still missing')->assertSuccessful();
        $this->assertSame(ExtractionStatus::Pending, $this->textOf($gone)->status);
    }

    public function test_stuck_mode_queues_every_stuck_and_unprocessed_text_without_a_cap_and_nothing_else(): void
    {
        config(['contexico.extraction.retry_failed_limit' => 1]);
        $stuck = [];
        foreach ([ExtractionStatus::Processing, ExtractionStatus::Pending, ExtractionStatus::Processing] as $status) {
            $file = $this->storedFile($this->document);
            $this->textFor($file, ['status' => $status, 'attempts' => 2]);
            $stuck[] = $file->id;
        }
        DB::table('document_file_texts')->update(['updated_at' => now()->subHours(2)]);
        $unprocessed = $this->storedFile($this->document, 'text', 'text/plain', 'poznamka.txt');
        $failed = $this->storedFile($this->document);
        $this->textFor($failed, ['status' => ExtractionStatus::Failed, 'error_code' => ExtractionError::Timeout, 'attempts' => 3]);
        $young = $this->storedFile($this->document);
        $this->textFor($young, ['status' => ExtractionStatus::Processing]);
        $item = DB::table('inbox_items')->insertGetId([
            'status' => 'new', 'original_name' => 'faktura.pdf', 'source_name' => 'faktura.pdf', 'source_fingerprint' => hash('sha256', 'faktura'), 'mime_type' => 'application/pdf',
            'size_bytes' => 4, 'sha256' => hash('sha256', 'item'), 'storage_key' => 'ab/'.Str::uuid(), 'attempts' => 0, 'imported_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $documents = DB::table('documents')->orderBy('id')->get()->all();
        $queue = Queue::fake();

        $this->index(['--stuck' => true, '--chunk' => '1'])->expectsOutput('Queued 4 attachment(s) and 1 incoming item(s) whose text was stuck or unprocessed.')->assertSuccessful();

        $this->assertSame([...$stuck, $unprocessed->id], $queue->pushed(ExtractFileText::class)->map(fn (ExtractFileText $job) => $job->fileId)->sort()->values()->all(), 'No cap in the terminal.');
        $queue->assertPushed(ExtractInboxItemText::class, fn (ExtractInboxItemText $job) => $job->itemId === $item && $job->allowAssign === false);
        $this->assertSame([ExtractionStatus::Pending, 0], [$this->textOf($unprocessed)->status, $this->textOf(DocumentFile::query()->findOrFail($stuck[0]))->attempts]);
        $this->assertSame([ExtractionStatus::Failed, ExtractionStatus::Processing], [$this->textOf($failed)->status, $this->textOf($young)->status], 'Failed texts have their own retry; a text processed for less than an hour is not stuck.');
        $this->assertEquals($documents, DB::table('documents')->orderBy('id')->get()->all(), 'No search text is rebuilt.');

        $this->index(['--stuck' => true])->expectsOutput('Queued 0 attachment(s) and 0 incoming item(s) whose text was stuck or unprocessed.')->assertSuccessful();
        $this->assertCount(4, $queue->pushed(ExtractFileText::class));
    }

    public function test_command_is_idempotent(): void
    {
        $this->storedFile($this->document);
        $this->storedFile($this->document);

        $this->index(['--missing' => true])->assertSuccessful();
        $this->index(['--missing' => true])->expectsOutput('Queued 0 attachment(s), recalculated search text of 0 document(s).')->assertSuccessful();

        $this->assertSame(2, DocumentFileText::query()->count());
        Queue::assertPushed(ExtractFileText::class, 2);
    }

    public function test_all_mode_reprocesses_every_active_attachment(): void
    {
        $done = $this->indexedFile($this->document, 'hotovo');
        $new = $this->storedFile($this->document);
        $this->document->forceFill(['search_text' => 'stale'])->save();

        $this->index(['--all' => true])->expectsOutput('Queued 2 attachment(s), recalculated search text of 1 document(s).')->assertSuccessful();

        $this->assertSame(ExtractionStatus::Pending, $this->textOf($done)->status);
        $this->assertSame(ExtractionStatus::Pending, $this->textOf($new)->status);
        $this->assertSame(2, DocumentFileText::query()->count());
        $this->assertSame('FV-555 3 cash', $this->document->refresh()->search_text);
    }

    public function test_command_works_in_batches(): void
    {
        foreach (range(1, 5) as $i) {
            $this->storedFile($this->document);
        }
        $selects = [];
        DB::listen(function ($query) use (&$selects) {
            if (str_starts_with($query->sql, 'select * from `document_files`')) {
                $selects[] = $query->sql;
            }
        });

        $this->index(['--chunk' => 2])->expectsOutputToContain('Queued 5 attachment(s)')->assertSuccessful();

        $this->assertCount(3, $selects, 'Five rows in batches of two need three reads.');
        foreach ($selects as $sql) {
            $this->assertStringContainsString('limit 2', $sql);
        }
        $this->assertSame(5, DocumentFileText::query()->count());
    }

    public function test_invalid_chunk_falls_back_to_one(): void
    {
        $this->storedFile($this->document);

        $this->index(['--chunk' => 'abc'])->expectsOutputToContain('Queued 1 attachment(s)')->assertSuccessful();
    }

    public function test_command_does_not_change_documents_status_or_timestamps(): void
    {
        $this->storedFile($this->document);
        DB::table('documents')->where('id', $this->document->id)->update(['status' => 'approved', 'updated_at' => '2026-01-01 00:00:00']);

        $this->index()->assertSuccessful();

        $row = DB::table('documents')->where('id', $this->document->id)->first();
        $this->assertNotNull($row);
        $this->assertSame('approved', $row->status);
        $this->assertSame('2026-01-01 00:00:00', $row->updated_at);
    }

    /**
     * Every text row of attachments and incoming items, to compare the rows a run must leave alone.
     *
     * @return array{files: array<int, mixed>, items: array<int, mixed>, inbox: array<int, mixed>, documents: array<int, mixed>}
     */
    private function snapshot(): array
    {
        return [
            'files' => DB::table('document_file_texts')->orderBy('id')->get()->all(),
            'items' => DB::table('inbox_item_texts')->orderBy('id')->get()->all(),
            'inbox' => DB::table('inbox_items')->orderBy('id')->get()->all(),
            'documents' => DB::table('documents')->orderBy('id')->get()->all(),
        ];
    }

    /**
     * @param  list<int>  $ids
     */
    private function assertQueuedAgain(string $table, string $column, array $ids): void
    {
        foreach ($ids as $id) {
            $row = DB::table($table)->where($column, $id)->sole();
            $this->assertSame(['pending', 0, null, null, null], [$row->status, (int) $row->attempts, $row->error_code, $row->started_at, $row->finished_at], "$table $id");
        }
    }

    public function test_skipped_mode_queues_exactly_the_office_texts_of_refinement_13_without_assigning(): void
    {
        $cases = $this->buildPackageTextCases();
        $before = $this->snapshot();
        $ignored = fn () => [
            DB::table('document_file_texts')->whereNotIn('document_file_id', $cases->selectedAttachmentIds())->orderBy('id')->get()->all(),
            DB::table('inbox_item_texts')->whereNotIn('inbox_item_id', $cases->selectedItemIds())->orderBy('id')->get()->all(),
        ];
        $ignoredBefore = $ignored();
        $queue = Queue::fake();

        $this->index(['--skipped' => true])->expectsOutput('Queued 6 attachment(s) and 4 incoming item(s) for Office text.')->assertSuccessful();

        $this->assertSame($cases->selectedAttachmentIds(), $queue->pushed(ExtractFileText::class)->map(fn (ExtractFileText $job) => $job->fileId)->sort()->values()->all());
        $items = $queue->pushed(ExtractInboxItemText::class);
        $this->assertSame($cases->selectedItemIds(), $items->map(fn (ExtractInboxItemText $job) => $job->itemId)->sort()->values()->all());
        $this->assertSame([false], $items->map(fn (ExtractInboxItemText $job) => $job->allowAssign)->unique()->values()->all(), 'Queued without automatic assignment (refinement 13).');
        $this->assertQueuedAgain('document_file_texts', 'document_file_id', $cases->selectedAttachmentIds());
        $this->assertQueuedAgain('inbox_item_texts', 'inbox_item_id', $cases->selectedItemIds());

        $after = $this->snapshot();
        $this->assertEquals($ignoredBefore, $ignored(), 'PDF without OCR, disabled extraction, old Word, failed, done, pending, without text, removed and items not new stay as they are.');
        $this->assertEquals($before['inbox'], $after['inbox'], 'Items keep their state and their manual assignment.');
        $this->assertEquals($before['documents'], $after['documents'], 'search_text is not recalculated.');
        $this->assertNull(Document::query()->findOrFail($this->document->id)->search_text);

        $this->index(['--skipped' => true])->expectsOutput('Queued 0 attachment(s) and 0 incoming item(s) for Office text.')->assertSuccessful();
        $this->assertCount(6, $queue->pushed(ExtractFileText::class));
        $this->assertCount(4, $queue->pushed(ExtractInboxItemText::class));
    }

    public function test_limit_takes_at_most_n_records_in_total_attachments_first(): void
    {
        $cases = $this->buildPackageTextCases();
        $queue = Queue::fake();
        $attachments = $cases->selectedAttachmentIds();
        $items = $cases->selectedItemIds();

        $this->index(['--skipped' => true, '--limit' => 3])->expectsOutput('Queued 3 attachment(s) and 0 incoming item(s) for Office text.')->assertSuccessful();
        $this->assertSame(array_slice($attachments, 0, 3), $queue->pushed(ExtractFileText::class)->map(fn (ExtractFileText $job) => $job->fileId)->sort()->values()->all(), 'The three oldest attachments for the trial.');
        $this->assertSame(3, DocumentFileText::query()->whereIn('document_file_id', $attachments)->where('status', ExtractionStatus::Skipped->value)->count());
        Queue::assertNotPushed(ExtractInboxItemText::class);

        $this->index(['--skipped' => true, '--limit' => '5', '--chunk' => '2'])->expectsOutput('Queued 3 attachment(s) and 2 incoming item(s) for Office text.')->assertSuccessful();
        $this->assertSame(array_slice($items, 0, 2), $queue->pushed(ExtractInboxItemText::class)->map(fn (ExtractInboxItemText $job) => $job->itemId)->sort()->values()->all());

        $this->index(['--skipped' => true, '--chunk' => '1'])->expectsOutput('Queued 0 attachment(s) and 2 incoming item(s) for Office text.')->assertSuccessful();
        $this->assertCount(6, $queue->pushed(ExtractFileText::class));
        $this->assertCount(4, $queue->pushed(ExtractInboxItemText::class));
    }

    public function test_a_record_another_process_changed_after_the_selection_is_left_alone(): void
    {
        $cases = $this->buildPackageTextCases();
        $queue = Queue::fake();
        [$file] = $cases->selectedAttachmentIds();
        [$item] = $cases->selectedItemIds();
        $changes = [
            'select `document_files`.`id` from `document_files`' => fn () => DB::table('document_file_texts')->where('document_file_id', $file)->update(['status' => ExtractionStatus::Processing->value, 'error_code' => null]),
            'select `inbox_items`.`id` from `inbox_items`' => fn () => DB::table('inbox_items')->where('id', $item)->update(['status' => 'discarded']),
        ];
        DB::listen(function ($query) use (&$changes) {
            foreach ($changes as $start => $change) {
                if (str_starts_with($query->sql, $start)) {
                    unset($changes[$start]);
                    $change();
                }
            }
        });

        $this->index(['--skipped' => true])->expectsOutput('Queued 5 attachment(s) and 3 incoming item(s) for Office text.')->assertSuccessful();

        $this->assertSame([], $changes, 'Both changes happened right after the first selection.');
        $this->assertNotContains($file, $queue->pushed(ExtractFileText::class)->map(fn (ExtractFileText $job) => $job->fileId)->all(), 'A reindex that started meanwhile keeps its row.');
        $this->assertNotContains($item, $queue->pushed(ExtractInboxItemText::class)->map(fn (ExtractInboxItemText $job) => $job->itemId)->all(), 'An item discarded meanwhile is not queued.');
        $this->assertSame('processing', DB::table('document_file_texts')->where('document_file_id', $file)->value('status'));
        $this->assertSame('skipped', DB::table('inbox_item_texts')->where('inbox_item_id', $item)->value('status'));
    }

    /**
     * @return array<string, array{array<string, mixed>, string, bool}>
     */
    public static function refusedOptions(): array
    {
        return [
            'limit without skipped' => [['--limit' => '3'], 'The --limit option works only with --skipped.', true],
            'skipped with all' => [['--skipped' => true, '--all' => true], 'The --skipped option cannot be combined with --all or --dates.', true],
            'skipped with dates' => [['--skipped' => true, '--dates' => true], 'The --skipped option cannot be combined with --all or --dates.', true],
            'zero limit' => [['--skipped' => true, '--limit' => '0'], 'The --limit option must be a positive whole number.', true],
            'negative limit' => [['--skipped' => true, '--limit' => '-2'], 'The --limit option must be a positive whole number.', true],
            'limit that is no number' => [['--skipped' => true, '--limit' => '3x'], 'The --limit option must be a positive whole number.', true],
            'empty limit' => [['--skipped' => true, '--limit' => ''], 'The --limit option must be a positive whole number.', true],
            'zero limit as a number' => [['--skipped' => true, '--limit' => 0], 'The --limit option must be a positive whole number.', true],
            'negative limit as a number' => [['--skipped' => true, '--limit' => -2], 'The --limit option must be a positive whole number.', true],
            'disabled extraction' => [['--skipped' => true, '--limit' => '3'], 'Text extraction is disabled (EXTRACTION_ENABLED=false); nothing was queued.', false],
            'stuck with all' => [['--stuck' => true, '--all' => true], 'The --stuck option cannot be combined with --all, --dates, --missing, --skipped or --limit.', true],
            'stuck with dates' => [['--stuck' => true, '--dates' => true], 'The --stuck option cannot be combined with --all, --dates, --missing, --skipped or --limit.', true],
            'stuck with missing' => [['--stuck' => true, '--missing' => true], 'The --stuck option cannot be combined with --all, --dates, --missing, --skipped or --limit.', true],
            'stuck with skipped' => [['--stuck' => true, '--skipped' => true], 'The --stuck option cannot be combined with --all, --dates, --missing, --skipped or --limit.', true],
            'stuck with limit' => [['--stuck' => true, '--limit' => '3'], 'The --stuck option cannot be combined with --all, --dates, --missing, --skipped or --limit.', true],
        ];
    }

    /**
     * @param  array<string, mixed>  $options
     */
    #[DataProvider('refusedOptions')]
    public function test_wrong_options_and_disabled_extraction_change_nothing(array $options, string $error, bool $extraction): void
    {
        $this->buildPackageTextCases();
        config(['contexico.extraction.enabled' => $extraction]);
        $before = $this->snapshot();
        Queue::fake();

        $this->index($options)->expectsOutput($error)->doesntExpectOutputToContain('Queued')->assertFailed();

        $this->assertEquals($before, $this->snapshot(), 'No row changes, not even to "extraction disabled".');
        Queue::assertNothingPushed();
    }

    #[Group('extraction-binaries')]
    public function test_filled_in_texts_are_read_and_modules_get_only_identifiers(): void
    {
        $this->requirePackageReader();
        $temp = storage_path('framework/testing/index-files-'.getmypid());
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($temp));
        config(['contexico.modules.enabled' => true, 'contexico.extraction.temp_dir' => $temp]);
        (new Module)->forceFill(['slug' => 'odberatel', 'name' => 'Odběratel', 'status' => ModuleStatus::Active, 'manifest' => [], 'granted_scopes' => ['documents:read', 'inbox:read'],
            'granted_events' => ['file.text_extracted', 'inbox.item_text_ready'], 'webhook_url' => 'http://93.184.216.34/hook', 'webhook_secret' => 'whsec_odberatel'])->save();
        $file = $this->storedFile($this->document, (string) file_get_contents(self::fixture('package-text.docx')), PackageTextCases::DOCX, 'smlouva-o-dilo.docx');
        $this->textFor($file, ['status' => ExtractionStatus::Skipped, 'error_code' => ExtractionError::UnsupportedType, 'attempts' => 1, 'finished_at' => now()]);
        $item = $this->newItem('cenik-dodavatele.xlsx', 'package-sheet.xlsx');
        (new UniqueLock(Cache::driver()))->release(new ExtractInboxItemText($item->id));
        InboxItemText::query()->where('inbox_item_id', $item->id)->sole()->forceFill(['status' => ExtractionStatus::Skipped, 'error_code' => ExtractionError::UnsupportedType, 'attempts' => 1, 'finished_at' => now()])->save();
        $assignee = User::factory()->create();
        $item->forceFill(['assigned_to' => $assignee->id, 'assigned_by' => $this->document->created_by, 'assigned_at' => now()])->save();
        $this->assertSame(0, WebhookEvent::query()->count());
        $queue = Queue::fake();

        $this->index(['--skipped' => true])->expectsOutput('Queued 1 attachment(s) and 1 incoming item(s) for Office text.')->assertSuccessful();
        foreach ($queue->pushed(ExtractFileText::class) as $job) {
            $this->runExtraction($job->fileId);
        }
        foreach ($queue->pushed(ExtractInboxItemText::class) as $job) {
            $job->handle($this->app->make(InboxTextProcessor::class));
        }
        foreach ($queue->pushed(ClassifyInboxItem::class) as $job) {
            $this->assertFalse($job->allowAssign);
            $job->handle($this->app->make(InboxClassifier::class));
        }

        $text = $this->textOf($file);
        $this->assertSame([ExtractionStatus::Done, ExtractionMethod::Office], [$text->status, $text->method]);
        $this->assertStringContainsString('šafránovka', (string) $text->content);
        $itemText = InboxItemText::query()->where('inbox_item_id', $item->id)->sole();
        $this->assertSame([ExtractionStatus::Done, ExtractionMethod::Office], [$itemText->status, $itemText->method]);
        $this->assertStringContainsString('jantarek', (string) $itemText->content);
        $this->assertSame($assignee->id, $item->refresh()->assigned_to, 'The manual assignment stays.');

        $events = WebhookEvent::query()->orderBy('id')->get();
        $this->assertSame([
            ['file.text_extracted', ['document_id' => $this->document->id, 'file_id' => $file->id]],
            ['inbox.item_text_ready', ['inbox_item_id' => $item->id]],
        ], $events->map(fn (WebhookEvent $event) => [$event->type, $event->payload['data']])->all());
        $payloads = (string) json_encode($events->pluck('payload')->all(), JSON_UNESCAPED_UNICODE);
        foreach (['šafránovka', 'jantarek', 'smlouva-o-dilo', 'cenik-dodavatele', 'Přehled', '12345670'] as $private) {
            $this->assertStringNotContainsString($private, $payloads, 'Webhooks carry identifiers only, never text or names.');
        }
    }
}
