<?php

namespace Tests\Feature;

use App\Enums\ExtractionError;
use App\Enums\ExtractionStatus;
use App\Enums\InboxItemStatus;
use App\Extraction\StuckTexts;
use App\Jobs\ArchiveCheckBatch;
use App\Jobs\ExtractFileText;
use App\Jobs\ExtractInboxItemText;
use App\Jobs\Queues;
use App\Models\User;
use Illuminate\Bus\UniqueLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Illuminate\Testing\PendingCommand;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsArchive;
use Tests\TestCase;

/**
 * Milestone 29, part B (refinements 7 and 8, T11): the one definition of stuck and unprocessed texts, read by the
 * archive check and the row Archiv. Processing for more than an hour, or pending for more than an hour while no
 * attachment job waits (waiting archive batches never count, even two after a crash); unprocessed: a type with text
 * and no record. Done, failed, skipped (all three reasons), removed texts and removed attachments never count.
 */
class StuckTextsTest extends TestCase
{
    use BuildsArchive, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
    }

    private function text(int $file, ExtractionStatus $status, int $minutesAgo, ?ExtractionError $error = null): void
    {
        $at = Carbon::now()->subMinutes($minutesAgo);
        DB::table('document_file_texts')->insert(['document_file_id' => $file, 'status' => $status->value, 'error_code' => $error?->value, 'attempts' => 0, 'content_truncated' => false, 'created_at' => $at, 'updated_at' => $at]);
    }

    private function itemText(int $item, ExtractionStatus $status, int $minutesAgo): void
    {
        $at = Carbon::now()->subMinutes($minutesAgo);
        DB::table('inbox_item_texts')->insert(['inbox_item_id' => $item, 'status' => $status->value, 'attempts' => 0, 'content_truncated' => false, 'created_at' => $at, 'updated_at' => $at]);
    }

    /**
     * @return list<int>
     */
    private function pushedFiles(QueueFake $queue): array
    {
        return array_values($queue->pushed(ExtractFileText::class)->map(fn (ExtractFileText $job) => $job->fileId)->sort()->all());
    }

    /**
     * @return list<int>
     */
    private function pushedItems(QueueFake $queue): array
    {
        return array_values($queue->pushed(ExtractInboxItemText::class)->map(fn (ExtractInboxItemText $job) => $job->itemId)->sort()->all());
    }

    private function job(string $class, int $availableIn = 0, ?int $reservedAgo = null): void
    {
        DB::table('jobs')->insert(['queue' => Queues::EXTRACTION, 'payload' => (string) json_encode(['displayName' => $class]), 'attempts' => 0,
            'reserved_at' => $reservedAgo === null ? null : time() - $reservedAgo, 'available_at' => time() + $availableIn, 'created_at' => time()]);
    }

    /**
     * @return array{attachments: array{stuck: int, unprocessed: int}, inbox_items: array{stuck: int, unprocessed: int}}
     */
    private function counts(): array
    {
        return app(StuckTexts::class)->counts();
    }

    public function test_unprocessed_are_active_attachments_and_new_items_of_a_type_with_text_without_a_record(): void
    {
        $this->attachment('a', ['mime_type' => 'application/pdf']);
        $this->attachment('b', ['mime_type' => 'text/plain']);
        $this->attachment('c', ['mime_type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document']);
        $this->attachment('d', ['mime_type' => 'application/x-test']);
        $this->attachment('e', ['mime_type' => 'application/pdf', 'removed_at' => Carbon::now()]);
        $done = $this->attachment('f', ['mime_type' => 'application/pdf']);
        $this->text($done, ExtractionStatus::Done, 600);
        $this->inboxItem('g', ['mime_type' => 'image/png']);
        $this->inboxItem('h', ['mime_type' => 'image/png', 'status' => InboxItemStatus::Converted->value]);
        $this->inboxItem(null, ['mime_type' => 'image/png']);

        $this->assertSame(['attachments' => ['stuck' => 0, 'unprocessed' => 3], 'inbox_items' => ['stuck' => 0, 'unprocessed' => 1]], $this->counts());
    }

    public function test_processing_is_stuck_after_more_than_an_hour_since_the_last_change(): void
    {
        foreach ([59, 60, 61, 300] as $minutes) {
            $this->text($this->attachment("$minutes", ['mime_type' => 'application/pdf']), ExtractionStatus::Processing, $minutes);
        }
        $this->text($this->attachment('removed', ['mime_type' => 'application/pdf', 'removed_at' => Carbon::now()]), ExtractionStatus::Processing, 300);
        $this->job('App\Jobs\ExtractFileText');

        $this->assertSame(['stuck' => 2, 'unprocessed' => 0], $this->counts()['attachments'], 'Processing counts even while attachment jobs wait; exactly an hour is not more.');
    }

    public function test_finished_failed_skipped_and_removed_texts_never_count(): void
    {
        foreach ([[ExtractionStatus::Done, null], [ExtractionStatus::Failed, ExtractionError::Unexpected], [ExtractionStatus::Failed, ExtractionError::FileMissing], [ExtractionStatus::Skipped, ExtractionError::UnsupportedType],
            [ExtractionStatus::Skipped, ExtractionError::ExtractionDisabled], [ExtractionStatus::Skipped, ExtractionError::OcrDisabled], [ExtractionStatus::Removed, null]] as [$status, $error]) {
            $this->text($this->attachment($status->value.$error?->value, ['mime_type' => 'application/pdf']), $status, 600, $error);
        }

        $this->assertSame(['attachments' => ['stuck' => 0, 'unprocessed' => 0], 'inbox_items' => ['stuck' => 0, 'unprocessed' => 0]], $this->counts());
    }

    public function test_pending_is_stuck_only_while_no_attachment_job_waits_and_archive_batches_never_count(): void
    {
        $this->text($this->attachment('pending', ['mime_type' => 'application/pdf']), ExtractionStatus::Pending, 120);
        $this->text($this->attachment('young', ['mime_type' => 'application/pdf']), ExtractionStatus::Pending, 30);
        $item = $this->inboxItem('item', ['mime_type' => 'application/pdf']);
        DB::table('inbox_item_texts')->insert(['inbox_item_id' => $item, 'status' => 'pending', 'attempts' => 0, 'content_truncated' => false, 'created_at' => Carbon::now()->subHours(2), 'updated_at' => Carbon::now()->subHours(2)]);
        $stuck = fn () => [$this->counts()['attachments']['stuck'], $this->counts()['inbox_items']['stuck']];

        $this->assertSame([1, 1], $stuck(), 'An empty attachment queue.');

        $this->job('App\Jobs\GenerateThumbnail', reservedAgo: 10);
        $this->assertSame([1, 1], $stuck(), 'A running job is not waiting.');

        $this->job(ArchiveCheckBatch::class);
        $this->assertSame([1, 1], $stuck(), 'Only one batch of the archive check waits.');

        $this->job(ArchiveCheckBatch::class, availableIn: 60);
        $this->assertSame([1, 1], $stuck(), 'Two waiting batches after a crash: its retry (delayed) and its successor.');

        $this->job('App\Jobs\ExtractInboxItemText');
        $this->assertSame([0, 0], $stuck(), 'A waiting attachment job: a batch may hold the text legitimately.');

        DB::table('jobs')->where('payload', 'like', '%ExtractInboxItemText%')->delete();
        $this->job(ArchiveCheckBatch::class);
        $this->job(ArchiveCheckBatch::class);
        $this->assertSame([0, 0], $stuck(), 'Four and more waiting rows are taken as an attachment job waiting.');
    }

    public function test_requeue_puts_stuck_texts_back_to_pending_and_queues_them_with_the_unprocessed_ones_and_items_without_assignment(): void
    {
        $queue = Queue::fake();
        $processing = $this->attachment('processing', ['mime_type' => 'application/pdf']);
        $this->text($processing, ExtractionStatus::Processing, 120);
        DB::table('document_file_texts')->where('document_file_id', $processing)->update(['attempts' => 2, 'started_at' => Carbon::now()->subMinutes(120)]);
        $pending = $this->attachment('pending', ['mime_type' => 'application/pdf']);
        $this->text($pending, ExtractionStatus::Pending, 90);
        $unprocessed = $this->attachment('unprocessed', ['mime_type' => 'text/plain']);
        $this->text($this->attachment('young', ['mime_type' => 'application/pdf']), ExtractionStatus::Processing, 30);
        $this->text($this->attachment('done', ['mime_type' => 'application/pdf']), ExtractionStatus::Done, 600);
        $this->text($this->attachment('failed', ['mime_type' => 'application/pdf']), ExtractionStatus::Failed, 600, ExtractionError::Unexpected);
        $this->text($this->attachment('skipped', ['mime_type' => 'application/pdf']), ExtractionStatus::Skipped, 600, ExtractionError::OcrDisabled);
        $this->text($this->attachment('removed', ['mime_type' => 'application/pdf', 'removed_at' => Carbon::now()]), ExtractionStatus::Processing, 120);
        $this->attachment('no text', ['mime_type' => 'application/x-test']);
        $item = $this->inboxItem('item', ['mime_type' => 'application/pdf']);
        $this->itemText($item, ExtractionStatus::Processing, 120);
        $newItem = $this->inboxItem('new item', ['mime_type' => 'image/png']);
        $this->inboxItem('filed', ['mime_type' => 'application/pdf', 'status' => InboxItemStatus::Converted->value]);
        $this->inboxItem(null, ['mime_type' => 'application/pdf']);
        $untouched = DB::table('document_file_texts')->whereNotIn('document_file_id', [$processing, $pending])->orderBy('id')->get()->all();

        $this->assertSame(['queued' => ['attachments' => 3, 'inbox_items' => 2], 'remaining' => 0], app(StuckTexts::class)->requeue());

        $this->assertSame([$processing, $pending, $unprocessed], $this->pushedFiles($queue));
        $this->assertSame([$item, $newItem], $this->pushedItems($queue));
        $queue->assertPushed(ExtractInboxItemText::class, fn (ExtractInboxItemText $job) => $job->allowAssign === false);
        $queue->assertNotPushed(ExtractInboxItemText::class, fn (ExtractInboxItemText $job) => $job->allowAssign);
        foreach ([$processing, $pending, $unprocessed] as $file) {
            $text = DB::table('document_file_texts')->where('document_file_id', $file)->sole();
            $this->assertSame(['pending', 0, null, null, null, Carbon::now()->toDateTimeString()], [$text->status, (int) $text->attempts, $text->error_code, $text->started_at, $text->finished_at, $text->updated_at], "Attachment $file is pending again from now.");
        }
        $this->assertSame(['pending', 'pending'], DB::table('inbox_item_texts')->whereIn('inbox_item_id', [$item, $newItem])->orderBy('inbox_item_id')->pluck('status')->all());
        $this->assertEquals($untouched, DB::table('document_file_texts')->whereNotIn('document_file_id', [$processing, $pending, $unprocessed])->orderBy('id')->get()->all(), 'Nothing else changes.');

        $this->assertSame(['attachments' => ['stuck' => 0, 'unprocessed' => 0], 'inbox_items' => ['stuck' => 0, 'unprocessed' => 0]], $this->counts(), 'The queued texts are no longer stuck.');
        $this->assertSame(['queued' => ['attachments' => 0, 'inbox_items' => 0], 'remaining' => 0], app(StuckTexts::class)->requeue(), 'Nothing is queued twice.');
        $this->assertCount(3, $queue->pushed(ExtractFileText::class));
    }

    /**
     * @return array<string, array{list<array{string, int}>, int}>
     */
    public static function waitingJobs(): array
    {
        return [
            'a waiting attachment job' => [[['App\Jobs\ExtractFileText', 0]], 0],
            'a waiting thumbnail behind a batch' => [[[ArchiveCheckBatch::class, 0], ['App\Jobs\GenerateThumbnail', 0]], 0],
            'only one batch of the archive check' => [[[ArchiveCheckBatch::class, 0]], 1],
            'two batches after a crash: the retry delayed and the successor' => [[[ArchiveCheckBatch::class, 60], [ArchiveCheckBatch::class, 0]], 1],
            'no jobs' => [[], 1],
        ];
    }

    /**
     * @param  list<array{string, int}>  $jobs
     */
    #[DataProvider('waitingJobs')]
    public function test_requeue_takes_a_pending_text_only_while_no_attachment_job_waits(array $jobs, int $pending): void
    {
        $queue = Queue::fake();
        $file = $this->attachment('pending', ['mime_type' => 'application/pdf']);
        $this->text($file, ExtractionStatus::Pending, 120);
        $processing = $this->attachment('processing', ['mime_type' => 'application/pdf']);
        $this->text($processing, ExtractionStatus::Processing, 120);
        $item = $this->inboxItem('item', ['mime_type' => 'application/pdf']);
        $this->itemText($item, ExtractionStatus::Pending, 120);
        foreach ($jobs as [$class, $availableIn]) {
            $this->job($class, $availableIn);
        }

        $this->assertSame(['queued' => ['attachments' => 1 + $pending, 'inbox_items' => $pending], 'remaining' => 0], app(StuckTexts::class)->requeue());

        $this->assertSame($pending === 1 ? [$file, $processing] : [$processing], $this->pushedFiles($queue), 'Processing for more than an hour is always stuck.');
        $this->assertSame($pending === 1 ? [$item] : [], $this->pushedItems($queue));
        $this->assertSame($pending === 1 ? Carbon::now()->toDateTimeString() : Carbon::now()->subMinutes(120)->toDateTimeString(), DB::table('document_file_texts')->where('document_file_id', $file)->value('updated_at'), 'A pending text that waits legitimately is left alone.');
    }

    public function test_a_record_another_process_changed_after_the_selection_is_left_alone(): void
    {
        $queue = Queue::fake();
        $changed = $this->attachment('changed', ['mime_type' => 'application/pdf']);
        $this->text($changed, ExtractionStatus::Processing, 120);
        $kept = $this->attachment('kept', ['mime_type' => 'application/pdf']);
        $this->text($kept, ExtractionStatus::Processing, 120);
        $started = $this->attachment('started', ['mime_type' => 'application/pdf']);
        $discarded = $this->inboxItem('discarded', ['mime_type' => 'application/pdf']);
        $this->itemText($discarded, ExtractionStatus::Processing, 120);
        $changes = [
            'select `document_files`.`id` as `id`, `document_file_texts`.`status` as `text_status`' => fn () => DB::table('document_file_texts')->where('document_file_id', $changed)->update(['status' => 'done', 'updated_at' => Carbon::now()]),
            'select `document_files`.`id` as `id` from' => fn () => DB::table('document_file_texts')->insert(['document_file_id' => $started, 'status' => 'processing', 'attempts' => 1, 'content_truncated' => false, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]),
            'select `inbox_items`.`id` as `id`, `inbox_item_texts`.`status` as `text_status`' => fn () => DB::table('inbox_items')->where('id', $discarded)->update(['status' => InboxItemStatus::Discarded->value]),
        ];
        DB::listen(function ($query) use (&$changes) {
            foreach ($changes as $start => $change) {
                if (str_starts_with($query->sql, $start)) {
                    unset($changes[$start]);
                    $change();
                }
            }
        });

        $this->assertSame(['queued' => ['attachments' => 1, 'inbox_items' => 0], 'remaining' => 0], app(StuckTexts::class)->requeue());

        $this->assertSame([], $changes, 'Every change happened right after a selection.');
        $this->assertSame([$kept], $this->pushedFiles($queue));
        $this->assertSame([], $this->pushedItems($queue));
        $this->assertSame(['done', 'pending', 'processing'], DB::table('document_file_texts')->whereIn('document_file_id', [$changed, $kept, $started])->orderBy('document_file_id')->pluck('status')->all(), 'A finished text and a text another process started keep their state.');
        $this->assertSame('processing', DB::table('inbox_item_texts')->where('inbox_item_id', $discarded)->value('status'), 'A discarded item is not queued.');
    }

    public function test_requeue_releases_the_unique_lock_of_exactly_the_jobs_it_queues(): void
    {
        $queue = Queue::fake();
        $stuck = $this->attachment('stuck', ['mime_type' => 'application/pdf']);
        $this->text($stuck, ExtractionStatus::Processing, 120);
        $unprocessed = $this->attachment('unprocessed', ['mime_type' => 'application/pdf']);
        $item = $this->inboxItem('item', ['mime_type' => 'application/pdf']);
        $this->itemText($item, ExtractionStatus::Processing, 120);
        $done = $this->attachment('done', ['mime_type' => 'application/pdf']);
        $this->text($done, ExtractionStatus::Done, 120);
        $young = $this->attachment('young', ['mime_type' => 'application/pdf']);
        $this->text($young, ExtractionStatus::Processing, 30);
        $doneItem = $this->inboxItem('done item', ['mime_type' => 'application/pdf']);
        $this->itemText($doneItem, ExtractionStatus::Done, 120);
        $jobs = [new ExtractFileText($stuck), new ExtractFileText($unprocessed), new ExtractInboxItemText($item), new ExtractFileText($done), new ExtractFileText($young), new ExtractInboxItemText($doneItem)];
        foreach ($jobs as $job) {
            $this->assertTrue(Cache::lock(UniqueLock::getKey($job), 86400)->get(), 'A lock left by a job that disappeared from the queue by hand.');
        }
        ExtractFileText::dispatch($stuck);
        ExtractInboxItemText::dispatch($item, false);
        $queue->assertNothingPushed();

        $this->assertSame(['attachments' => 2, 'inbox_items' => 1], app(StuckTexts::class)->requeue()['queued']);

        $this->assertSame([$stuck, $unprocessed], $this->pushedFiles($queue), 'Released right before the job is queued.');
        $this->assertSame([$item], $this->pushedItems($queue));
        foreach ([new ExtractFileText($done), new ExtractFileText($young), new ExtractInboxItemText($doneItem)] as $job) {
            $this->assertFalse(Cache::lock(UniqueLock::getKey($job))->get(), 'The lock of a job that is not repaired stays.');
        }
    }

    public function test_on_the_database_cache_a_lock_left_by_a_cleared_queue_is_released_by_its_prefixed_key_and_the_job_reaches_the_queue(): void
    {
        config(['cache.default' => 'database', 'queue.default' => 'database']);
        $this->app->forgetInstance('cache.store');
        $stuck = $this->attachment('stuck', ['mime_type' => 'application/pdf']);
        $done = $this->attachment('done', ['mime_type' => 'application/pdf']);
        $this->text($done, ExtractionStatus::Done, 120);
        $item = $this->inboxItem('item', ['mime_type' => 'application/pdf']);
        ExtractFileText::dispatch($stuck);
        ExtractFileText::dispatch($done);
        ExtractInboxItemText::dispatch($item, false);
        $this->assertSame(3, DB::table('jobs')->where('queue', Queues::EXTRACTION)->count());
        DB::table('jobs')->delete();
        $prefix = (string) config('cache.prefix').'laravel_unique_job:App\Jobs\\';
        $owners = DB::table('cache_locks')->pluck('owner', 'key')->all();
        $this->assertEqualsCanonicalizing([$prefix.'ExtractFileText:'.$stuck, $prefix.'ExtractFileText:'.$done, $prefix.'ExtractInboxItemText:inbox-'.$item], array_keys($owners), 'The locks stay with the prefix of the cache after the queue was cleared by hand.');
        ExtractFileText::dispatch($stuck);
        $this->assertSame(0, DB::table('jobs')->count(), 'A new dispatch is dropped silently while the lock hangs.');
        $this->text($stuck, ExtractionStatus::Processing, 120);
        $this->itemText($item, ExtractionStatus::Processing, 120);

        $this->assertSame(['queued' => ['attachments' => 1, 'inbox_items' => 1], 'remaining' => 0], app(StuckTexts::class)->requeue());

        $queued = DB::table('jobs')->orderBy('id')->pluck('payload')->map(fn (string $payload) => unserialize(json_decode($payload, true)['data']['command']))->all();
        $this->assertCount(2, $queued, 'The repaired jobs reach the attachment queue.');
        $this->assertInstanceOf(ExtractFileText::class, $queued[0]);
        $this->assertSame($stuck, $queued[0]->fileId);
        $this->assertInstanceOf(ExtractInboxItemText::class, $queued[1]);
        $this->assertSame([$item, false], [$queued[1]->itemId, $queued[1]->allowAssign]);
        $after = DB::table('cache_locks')->pluck('owner', 'key')->all();
        $this->assertSame($owners[$prefix.'ExtractFileText:'.$done], $after[$prefix.'ExtractFileText:'.$done], 'The lock of a text that is not repaired is left alone.');
        $this->assertNotSame($owners[$prefix.'ExtractFileText:'.$stuck], $after[$prefix.'ExtractFileText:'.$stuck], 'The queued job holds a new lock.');
        $this->assertNotSame($owners[$prefix.'ExtractInboxItemText:inbox-'.$item], $after[$prefix.'ExtractInboxItemText:inbox-'.$item]);
    }

    private function indexStuck(): PendingCommand
    {
        $command = $this->artisan('contexico:index-files', ['--stuck' => true]);
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }

    public function test_three_old_pending_texts_wait_behind_an_attachment_job_and_the_terminal_and_the_button_queue_them_once_only_batches_or_nothing_wait(): void
    {
        config(['queue.default' => 'database']);
        $files = [];
        foreach (['a', 'b', 'c'] as $name) {
            $files[] = $file = $this->attachment($name, ['mime_type' => 'application/pdf']);
            $this->text($file, ExtractionStatus::Pending, 120);
        }
        Sanctum::actingAs(User::factory()->admin()->create());
        $stuck = fn () => $this->getJson('/api/admin/indexing')->assertOk()->json('data.stuck.attachments.stuck');
        $queued = function (): array {
            $ids = [];
            foreach (DB::table('jobs')->where('queue', Queues::EXTRACTION)->orderBy('id')->pluck('payload') as $payload) {
                $job = unserialize(json_decode((string) $payload, true)['data']['command']);
                $this->assertInstanceOf(ExtractFileText::class, $job);
                $ids[] = $job->fileId;
            }

            return $ids;
        };
        $none = ['data' => ['queued' => ['attachments' => 0, 'inbox_items' => 0], 'remaining' => 0]];

        $this->job(ExtractFileText::class);
        $this->assertSame(0, $stuck(), 'An attachment job waits: the texts may wait behind it legitimately.');
        $this->indexStuck()->expectsOutput('Queued 0 attachment(s) and 0 incoming item(s) whose text was stuck or unprocessed.')->assertSuccessful();
        $this->postJson('/api/admin/indexing/requeue-stuck')->assertStatus(202)->assertExactJson($none);

        DB::table('jobs')->delete();
        $this->job(ArchiveCheckBatch::class);
        $this->assertSame(3, $stuck(), 'Only one batch of the archive check waits.');
        $this->job(ArchiveCheckBatch::class, availableIn: 60);
        $this->assertSame(3, $stuck(), 'Two batches after a crash: its retry (delayed) and its successor.');

        DB::table('jobs')->delete();
        $this->assertSame(3, $stuck(), 'Nothing waits.');
        $this->indexStuck()->expectsOutput('Queued 3 attachment(s) and 0 incoming item(s) whose text was stuck or unprocessed.')->assertSuccessful();
        $this->assertSame($files, $queued(), 'The terminal queues them on the attachment queue.');
        $this->assertSame(0, $stuck(), 'They wait behind their own jobs now.');
        $this->postJson('/api/admin/indexing/requeue-stuck')->assertStatus(202)->assertExactJson($none);

        DB::table('jobs')->delete();
        DB::table('document_file_texts')->update(['updated_at' => Carbon::now()->subHours(2)]);
        $this->assertSame(3, $stuck(), 'Their jobs were cleared by hand two hours ago.');
        ExtractFileText::dispatch($files[0]);
        $this->assertSame([], $queued(), 'A new dispatch is dropped silently while the lock of the cleared job hangs.');
        $this->postJson('/api/admin/indexing/requeue-stuck')->assertStatus(202)->assertExactJson(['data' => ['queued' => ['attachments' => 3, 'inbox_items' => 0], 'remaining' => 0]]);
        $this->assertSame($files, $queued(), 'The button releases the locks of exactly these jobs and queues them.');
    }

    public function test_requeue_takes_at_most_the_limit_attachments_first_and_tells_how_many_remain(): void
    {
        $queue = Queue::fake();
        $files = [];
        foreach (['a', 'b', 'c'] as $name) {
            $files[] = $file = $this->attachment($name, ['mime_type' => 'application/pdf']);
            $this->text($file, ExtractionStatus::Processing, 120);
        }
        $items = [$this->inboxItem('d', ['mime_type' => 'application/pdf']), $this->inboxItem('e', ['mime_type' => 'application/pdf'])];
        $texts = app(StuckTexts::class);

        $this->assertSame(['queued' => ['attachments' => 2, 'inbox_items' => 0], 'remaining' => 3], $texts->requeue(2, 1));
        $this->assertSame([$files[0], $files[1]], $this->pushedFiles($queue), 'The oldest attachments first.');
        $this->assertSame(['queued' => ['attachments' => 1, 'inbox_items' => 1], 'remaining' => 1], $texts->requeue(2));
        $this->assertSame([$items[0]], $this->pushedItems($queue));
        $this->assertSame(['queued' => ['attachments' => 0, 'inbox_items' => 1], 'remaining' => 0], $texts->requeue(2));
        $this->assertSame(['queued' => ['attachments' => 0, 'inbox_items' => 0], 'remaining' => 0], $texts->requeue(2));
        $this->assertSame($files, $this->pushedFiles($queue));
        $this->assertSame($items, $this->pushedItems($queue));
    }
}
