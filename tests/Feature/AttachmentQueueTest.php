<?php

namespace Tests\Feature;

use App\Extraction\FileTextProcessor;
use App\Extraction\InboxTextProcessor;
use App\Jobs\ArchiveCheckBatch;
use App\Jobs\ClassifyInboxItem;
use App\Jobs\ExtractFileText;
use App\Jobs\ExtractInboxItemText;
use App\Jobs\GenerateThumbnail;
use App\Jobs\Queues;
use App\Jobs\RecordQueueHeartbeat;
use App\Jobs\RefreshDocumentLinks;
use App\Models\Department;
use App\Models\DocumentFile;
use App\Models\User;
use App\System\SystemStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Attributes\Queue as QueueAttribute;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use ReflectionClass;
use Tests\Concerns\BuildsDocuments;
use Tests\Concerns\BuildsFileTexts;
use Tests\Concerns\BuildsInbox;
use Tests\Fakes\FakeTextExtractor;
use Tests\TestCase;

/**
 * Milestone 28, part B (T1, T2, clarification 13): text, OCR and thumbnails of attachments go to the attachment queue
 * from every place that queues them, every other job stays in the default queue; retry_after outlasts the longest
 * attachment job, so a second attachment worker never takes a running one again; failed and waiting attachment jobs
 * from before the update end in the attachment queue.
 */
class AttachmentQueueTest extends TestCase
{
    use BuildsDocuments, BuildsFileTexts, BuildsInbox, RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_11_23_100000_move_waiting_attachment_jobs_to_extraction_queue.php';

    private const LIGHT_JOBS = [ClassifyInboxItem::class, RecordQueueHeartbeat::class, RefreshDocumentLinks::class];

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config(['contexico.extraction.enabled' => true, 'contexico.thumbnails.enabled' => true]);
        $this->user = User::factory()->create();
        $this->fakeExtractor((new FakeTextExtractor)->returns('Faktura ze dne 15. 1. 2026'));
    }

    /**
     * Runs every place that queues work on attachments (upload, take-over from the folder, the thumbnails after the text
     * of an attachment and of an incoming item, filing an item with its text) and the light jobs that follow.
     *
     * @return array{upload: int, item: int, filed: int}
     */
    private function queueEverything(): array
    {
        Sanctum::actingAs($this->user);
        $document = $this->makeDocument($this->user);
        $this->postFile($document, self::upload('sample.pdf'))->assertCreated();
        $upload = DocumentFile::query()->where('document_id', $document->id)->sole()->id;

        $item = $this->newItem('sken.pdf');
        (new ExtractInboxItemText($item->id))->handle($this->app->make(InboxTextProcessor::class));
        (new ExtractFileText($upload))->handle($this->app->make(FileTextProcessor::class));

        $item->forceFill(['assigned_to' => $this->user->id])->save();
        $filedDocument = (int) $this->postJson("/api/inbox/$item->id/convert", $this->documentPayload($this->makeType(), Department::factory()->create()))->assertCreated()->json('data.document_id');
        $filed = DocumentFile::query()->where('document_id', $filedDocument)->sole()->id;

        $this->assertSame(0, Artisan::call('contexico:heartbeat'));
        RefreshDocumentLinks::dispatch($document->id);

        return ['upload' => $upload, 'item' => $item->id, 'filed' => $filed];
    }

    public function test_every_place_that_queues_work_on_attachments_uses_the_attachment_queue_and_light_jobs_stay_in_default(): void
    {
        Queue::fake();

        $ids = $this->queueEverything();

        Queue::assertPushedOn(Queues::EXTRACTION, ExtractFileText::class, fn (ExtractFileText $job) => $job->fileId === $ids['upload']);
        Queue::assertPushedOn(Queues::EXTRACTION, ExtractInboxItemText::class, fn (ExtractInboxItemText $job) => $job->itemId === $ids['item']);
        Queue::assertPushedOn(Queues::EXTRACTION, GenerateThumbnail::class, fn (GenerateThumbnail $job) => $job->kind === GenerateThumbnail::FILE && $job->id === $ids['upload']);
        Queue::assertPushedOn(Queues::EXTRACTION, GenerateThumbnail::class, fn (GenerateThumbnail $job) => $job->kind === GenerateThumbnail::INBOX && $job->id === $ids['item']);
        Queue::assertPushedOn(Queues::EXTRACTION, GenerateThumbnail::class, fn (GenerateThumbnail $job) => $job->kind === GenerateThumbnail::FILE && $job->id === $ids['filed']);
        foreach (Queues::EXTRACTION_JOBS as $job) {
            Queue::assertNotPushed($job, fn (object $pushed, ?string $queue) => $queue !== Queues::EXTRACTION);
        }
        foreach (self::LIGHT_JOBS as $job) {
            Queue::assertPushed($job, fn (object $pushed, ?string $queue) => $queue === null);
            Queue::assertNotPushed($job, fn (object $pushed, ?string $queue) => $queue !== null);
        }
    }

    public function test_on_the_database_connection_the_jobs_table_holds_attachment_work_in_extraction_and_the_rest_in_default(): void
    {
        config(['queue.default' => 'database']);

        $this->queueEverything();

        $queues = [];
        foreach (DB::table('jobs')->orderBy('id')->get(['queue', 'payload']) as $row) {
            $job = (string) json_decode((string) $row->payload, true)['displayName'];
            $queues[$job][] = (string) $row->queue;
            $this->assertSame(in_array($job, [...Queues::EXTRACTION_JOBS, ...Queues::ARCHIVE_JOBS], true) ? Queues::EXTRACTION : Queues::DEFAULT, $row->queue, $job);
        }
        $this->assertSame(['extraction'], array_values(array_unique($queues[ExtractFileText::class] ?? [])));
        $this->assertSame(['extraction'], array_values(array_unique($queues[ExtractInboxItemText::class] ?? [])));
        $this->assertSame(['extraction', 'extraction', 'extraction'], $queues[GenerateThumbnail::class] ?? [], 'The thumbnails of the upload, the incoming item and the filed attachment.');
        foreach (self::LIGHT_JOBS as $job) {
            $this->assertSame(['default'], array_values(array_unique($queues[$job] ?? [])), $job);
        }
    }

    public function test_only_the_attachment_jobs_and_the_archive_batches_declare_a_queue_on_their_class(): void
    {
        $declared = [];
        foreach (File::files(app_path('Jobs')) as $file) {
            $class = 'App\\Jobs\\'.$file->getFilenameWithoutExtension();
            if (! class_exists($class)) {
                $this->fail("$class is not a class");
            }
            foreach ((new ReflectionClass($class))->getAttributes(QueueAttribute::class) as $attribute) {
                $declared[$class] = $attribute->newInstance()->queue;
            }
        }
        ksort($declared);
        $expected = array_fill_keys([...Queues::EXTRACTION_JOBS, ...Queues::ARCHIVE_JOBS], Queues::EXTRACTION);
        ksort($expected);

        $this->assertSame([ArchiveCheckBatch::class, ExtractFileText::class, ExtractInboxItemText::class, GenerateThumbnail::class], array_keys($expected));
        $this->assertSame([ExtractFileText::class, ExtractInboxItemText::class, GenerateThumbnail::class], Queues::EXTRACTION_JOBS, 'The work on attachments stays three jobs (milestone 29, T7).');
        $this->assertSame([ArchiveCheckBatch::class], Queues::ARCHIVE_JOBS);
        $this->assertSame($expected, $declared);
    }

    public function test_the_database_connection_always_uses_the_default_queue_and_no_longer_reads_db_queue(): void
    {
        $this->assertSame(Queues::DEFAULT, config('queue.connections.database.queue'));
        $this->assertSame('default', Queues::DEFAULT);
        $this->assertSame('extraction', Queues::EXTRACTION);
        $this->assertSame(Queues::DEFAULT, $this->configWith(['DB_QUEUE' => 'elsewhere'])['queue']['connections']['database']['queue'], 'Another queue would leave the light jobs to no worker.');
    }

    public function test_retry_after_outlasts_every_attachment_job_also_with_longer_timeouts_and_db_queue_retry_after_still_wins(): void
    {
        $cases = [
            'defaults' => [['EXTRACTION_TIMEOUT_SECONDS' => null, 'THUMBNAILS_TIMEOUT_SECONDS' => null, 'DB_QUEUE_RETRY_AFTER' => null], 400],
            'longer OCR' => [['EXTRACTION_TIMEOUT_SECONDS' => '600', 'THUMBNAILS_TIMEOUT_SECONDS' => null, 'DB_QUEUE_RETRY_AFTER' => null], 700],
            'longer thumbnails' => [['EXTRACTION_TIMEOUT_SECONDS' => null, 'THUMBNAILS_TIMEOUT_SECONDS' => '300', 'DB_QUEUE_RETRY_AFTER' => null], 700],
            'short timeouts keep the floor' => [['EXTRACTION_TIMEOUT_SECONDS' => '60', 'THUMBNAILS_TIMEOUT_SECONDS' => '10', 'DB_QUEUE_RETRY_AFTER' => null], 400],
        ];

        foreach ($cases as $case => [$variables, $expected]) {
            $config = $this->configWith($variables);
            $retryAfter = $config['queue']['connections']['database']['retry_after'];
            $this->assertSame($expected, $retryAfter, $case);
            config(['contexico.extraction.timeout' => $config['contexico']['extraction']['timeout'], 'contexico.thumbnails.timeout' => $config['contexico']['thumbnails']['timeout']]);
            foreach ([new ExtractFileText(1), new ExtractInboxItemText(1), new GenerateThumbnail(GenerateThumbnail::FILE, 1)] as $job) {
                $this->assertGreaterThan($job->timeout, $retryAfter, "$case: ".$job::class);
            }
            $this->assertGreaterThan(330, $retryAfter, "$case: over the --timeout of the workers");
        }

        $this->assertSame(1234, $this->configWith(['DB_QUEUE_RETRY_AFTER' => '1234'])['queue']['connections']['database']['retry_after'], 'An explicit value still overrides the computed one.');
    }

    public function test_a_second_attachment_worker_leaves_a_running_job_alone_until_retry_after(): void
    {
        config(['queue.default' => 'database']);
        $retryAfter = (int) config('queue.connections.database.retry_after');
        ExtractInboxItemText::dispatch(999999, false);
        $job = DB::table('jobs')->sole();
        $this->assertSame(Queues::EXTRACTION, $job->queue);
        $work = ['connection' => 'database', '--queue' => Queues::EXTRACTION, '--once' => true, '--stop-when-empty' => true, '--sleep' => 0];

        DB::table('jobs')->where('id', $job->id)->update(['reserved_at' => now()->getTimestamp() - 100, 'attempts' => 1]);
        Artisan::call('queue:work', $work);
        $this->assertSame(1, (int) DB::table('jobs')->where('id', $job->id)->value('attempts'), 'Another worker took over an attachment job running for 100 s (H1: it would run twice).');

        DB::table('jobs')->where('id', $job->id)->update(['reserved_at' => now()->getTimestamp() - $retryAfter - 1]);
        Artisan::call('queue:work', $work);
        $this->assertSame(0, DB::table('jobs')->count(), 'After retry_after the job of a crashed worker runs again.');
    }

    public function test_retrying_failed_jobs_returns_the_work_on_attachments_to_its_queue_and_other_jobs_to_theirs(): void
    {
        foreach ([ExtractFileText::class, ClassifyInboxItem::class, GenerateThumbnail::class, ExtractInboxItemText::class, RecordQueueHeartbeat::class] as $job) {
            $this->failedJob($job);
        }
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->postJson('/api/admin/system-status/retry-failed')->assertOk()->assertJsonPath('data.retried', 5);

        $this->assertSame([
            ExtractFileText::class => Queues::EXTRACTION,
            ClassifyInboxItem::class => Queues::DEFAULT,
            GenerateThumbnail::class => Queues::EXTRACTION,
            ExtractInboxItemText::class => Queues::EXTRACTION,
            RecordQueueHeartbeat::class => Queues::DEFAULT,
        ], $this->queuedJobs());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_retrying_moves_only_the_chosen_failed_rows(): void
    {
        $rows = [];
        for ($i = 0; $i < SystemStatus::RETRY_LIMIT; $i++) {
            $rows[] = $this->failedRow(ClassifyInboxItem::class);
        }
        DB::table('failed_jobs')->insert($rows);
        $this->failedJob(ExtractFileText::class);

        $this->assertSame(SystemStatus::RETRY_LIMIT, $this->app->make(SystemStatus::class)->retryFailed());

        $left = DB::table('failed_jobs')->sole();
        $this->assertSame(Queues::DEFAULT, $left->queue, 'Beyond the limit: not retried now, so not moved either.');
        $this->assertSame([Queues::DEFAULT], DB::table('jobs')->distinct()->pluck('queue')->all());
    }

    public function test_the_migration_moves_only_waiting_attachment_jobs_and_down_returns_them(): void
    {
        $now = now()->getTimestamp();
        $ids = [
            'waiting text' => $this->jobRow(ExtractFileText::class, 'default'),
            'waiting inbox text' => $this->jobRow(ExtractInboxItemText::class, 'default'),
            'waiting thumbnail' => $this->jobRow(GenerateThumbnail::class, 'default'),
            'running text' => $this->jobRow(ExtractFileText::class, 'default', $now - 30),
            'light job' => $this->jobRow(ClassifyInboxItem::class, 'default'),
            'light job naming an attachment job' => $this->jobRow(RefreshDocumentLinks::class, 'default', null, 'O:8:"stdClass":1:{s:4:"next";s:24:"App\\Jobs\\ExtractFileText";}'),
            'other queue' => $this->jobRow(ExtractFileText::class, 'custom'),
        ];
        $migration = require base_path(self::MIGRATION);

        $migration->up();
        $this->assertSame([
            'waiting text' => 'extraction',
            'waiting inbox text' => 'extraction',
            'waiting thumbnail' => 'extraction',
            'running text' => 'default',
            'light job' => 'default',
            'light job naming an attachment job' => 'default',
            'other queue' => 'custom',
        ], $this->queuesOf($ids));
        $this->assertSame($now - 30, (int) DB::table('jobs')->where('id', $ids['running text'])->value('reserved_at'), 'The running job stays reserved for its worker.');

        $migration->up();
        $this->assertSame('extraction', $this->queuesOf($ids)['waiting text'], 'Running it again changes nothing.');

        $migration->down();
        $this->assertSame([
            'waiting text' => 'default',
            'waiting inbox text' => 'default',
            'waiting thumbnail' => 'default',
            'running text' => 'default',
            'light job' => 'default',
            'light job naming an attachment job' => 'default',
            'other queue' => 'custom',
        ], $this->queuesOf($ids));
    }

    /**
     * config/queue.php and config/contexico.php read again with the given environment (null = not set); the
     * environment is restored afterwards.
     *
     * @param  array<string, string|null>  $variables
     * @return array{queue: array<string, mixed>, contexico: array<string, mixed>}
     */
    private function configWith(array $variables): array
    {
        $saved = [];
        foreach ($variables as $name => $value) {
            $saved[$name] = [$_SERVER[$name] ?? null, $_ENV[$name] ?? null, getenv($name)];
            self::setVariable($name, $value, $value, $value ?? false);
        }

        try {
            return ['queue' => require config_path('queue.php'), 'contexico' => require config_path('contexico.php')];
        } finally {
            foreach ($saved as $name => [$server, $env, $process]) {
                self::setVariable($name, $server, $env, $process);
            }
        }
    }

    private static function setVariable(string $name, mixed $server, mixed $env, string|false $process): void
    {
        unset($_SERVER[$name], $_ENV[$name]);
        putenv($name);
        if ($server !== null) {
            $_SERVER[$name] = $server;
        }
        if ($env !== null) {
            $_ENV[$name] = $env;
        }
        if ($process !== false) {
            putenv("$name=$process");
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function failedRow(string $job): array
    {
        return [
            'uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default',
            'payload' => (string) json_encode(['uuid' => (string) Str::uuid(), 'displayName' => $job, 'job' => 'Illuminate\\Queue\\CallQueuedHandler@call', 'data' => ['commandName' => $job, 'command' => 'O:8:"stdClass":0:{}']]),
            'exception' => 'RuntimeException: failed', 'failed_at' => now(),
        ];
    }

    private function failedJob(string $job): void
    {
        DB::table('failed_jobs')->insert($this->failedRow($job));
    }

    /**
     * @return array<string, string> the queue of every queued job by its class
     */
    private function queuedJobs(): array
    {
        $queues = [];
        foreach (DB::table('jobs')->orderBy('id')->get(['queue', 'payload']) as $row) {
            $queues[(string) json_decode((string) $row->payload, true)['displayName']] = (string) $row->queue;
        }

        return $queues;
    }

    private function jobRow(string $job, string $queue, ?int $reservedAt = null, string $command = 'O:8:"stdClass":0:{}'): int
    {
        return DB::table('jobs')->insertGetId([
            'queue' => $queue,
            'payload' => (string) json_encode(['uuid' => (string) Str::uuid(), 'displayName' => $job, 'job' => 'Illuminate\\Queue\\CallQueuedHandler@call', 'data' => ['commandName' => $job, 'command' => $command]]),
            'attempts' => $reservedAt === null ? 0 : 1,
            'reserved_at' => $reservedAt,
            'available_at' => now()->getTimestamp(),
            'created_at' => now()->getTimestamp(),
        ]);
    }

    /**
     * @param  array<string, int>  $ids
     * @return array<string, string>
     */
    private function queuesOf(array $ids): array
    {
        $queues = DB::table('jobs')->pluck('queue', 'id');

        return array_map(fn (int $id) => (string) $queues[$id], $ids);
    }
}
