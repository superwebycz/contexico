<?php

namespace Tests\Feature;

use App\Documents\BatchActor;
use App\Documents\DocumentBatchAction;
use App\Documents\DocumentBatches;
use App\Documents\DocumentBatchProcessor;
use App\Documents\DocumentBatchRules;
use App\Documents\DocumentBatchSelection;
use App\Documents\DocumentBatchStarter;
use App\Jobs\ApplyDocumentBatch;
use App\Models\AuditEvent;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentBatch;
use App\Models\DocumentBatchItem;
use App\Models\User;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;
use Throwable;

/**
 * Milestone 31, part C (H17, T7 step 0, T9, T11): what ends a running change against the document in progress, with
 * the data committed (no RefreshDatabase transaction) and a second connection standing for another process. The
 * processing holds the lock of the row of the change for the whole transaction of a document; a stop, the end of a
 * dead change by another start and the end after the last attempt of a part (failed()) lock that row first, so each of
 * them, run by its own code on the second connection while the document is in its transaction, waits (here until its
 * short lock wait gives up, nothing written), and run again right after the commit of the document it goes through:
 * the document stays changed, the conditional write of the stop skips only the pending items, and the part ends at
 * its next document. The wait for a lock while documents are processed lasts lock_wait_seconds per attempt: a document
 * another process holds is skipped as conflict after three short waits, not after three times 50 s.
 */
class DocumentBatchStopConcurrencyTest extends TestCase
{
    use CommitsFulltextData;

    private const OTHER = 'document_batch_other_stop';

    private User $author;

    private Department $finance;

    private Department $sales;

    /**
     * The name of the default connection of the tests.
     */
    private string $default;

    /**
     * The author and two departments; the reports are faked.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->default = (string) config('database.default');
        Exceptions::fake();
        $this->author = User::factory()->create(['name' => 'Autorka Jana']);
        $this->finance = Department::factory()->create();
        $this->sales = Department::factory()->create();
    }

    /**
     * Puts the default connection back and drops the second one.
     */
    protected function tearDown(): void
    {
        DB::setDefaultConnection($this->default);
        DB::purge(self::OTHER);
        parent::tearDown();
    }

    /**
     * Drafts of the author in the first department, stored without the events of saving.
     *
     * @return list<Document>
     */
    private function drafts(int $count): array
    {
        return array_map(fn () => Document::withoutEvents(fn () => Document::factory()->ownedBy($this->author)->create(['department_id' => $this->finance->id])), range(1, $count));
    }

    /**
     * The change of the department of the documents to Obchod as the start writes it.
     *
     * @param  list<Document>  $documents
     * @return array{0: DocumentBatch, 1: DocumentBatchAction}
     */
    private function started(array $documents): array
    {
        $action = app(DocumentBatchRules::class)->action($this->author, DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id]);
        $selection = app(DocumentBatches::class)->selectIds($this->author, array_map(fn (Document $document) => $document->id, $documents), 500);

        return [app(DocumentBatchStarter::class)->start($this->author, null, $selection, $action), $action];
    }

    /**
     * Another Laravel connection to the same test database, whose statements wait at most one second for a lock.
     */
    private function otherConnection(): Connection
    {
        config(['database.connections.'.self::OTHER => config('database.connections.'.config('database.default'))]);
        $other = DB::connection(self::OTHER);
        $this->assertSame(DB::connection()->getDatabaseName(), $other->getDatabaseName());
        $other->statement('set session innodb_lock_wait_timeout = 1');

        return $other;
    }

    /**
     * Runs the code on the second connection (as another process would), the default connection put back afterwards.
     */
    private function elsewhere(Closure $end): mixed
    {
        DB::setDefaultConnection(self::OTHER);
        try {
            return $end();
        } finally {
            DB::setDefaultConnection($this->default);
        }
    }

    /**
     * Processes the change of three documents and ends it by $end on the second connection twice: while the second
     * document is in its transaction (after its row was locked), where $end must wait for the lock of the change and
     * give up without writing anything, and right after the commit of that document, where it goes through. Returns
     * the change, the documents and what the waiting attempt threw.
     *
     * @return array{0: DocumentBatch, 1: list<Document>, 2: Throwable|null, 3: float}
     */
    private function endWhileTheSecondDocumentIsInProgress(Closure $end): array
    {
        $documents = $this->drafts(3);
        [$batch, $action] = $this->started($documents);
        $this->otherConnection();
        $inProgress = false;
        $waited = null;
        $seconds = 0.0;
        DB::listen(function (QueryExecuted $query) use ($documents, $batch, $end, &$inProgress, &$waited, &$seconds) {
            if (! $inProgress && $query->connectionName === $this->default && $query->sql === 'select * from `documents` where `documents`.`id` = ? limit 1 for update' && $query->bindings === [$documents[1]->id]) {
                $inProgress = true;
                $start = microtime(true);
                try {
                    $this->elsewhere(fn () => $end($batch));
                } catch (Throwable $failure) {
                    $waited = $failure;
                }
                $seconds = microtime(true) - $start;
            }
        });
        $ended = false;
        Event::listen(TransactionCommitted::class, function (TransactionCommitted $event) use ($batch, $end, &$inProgress, &$ended) {
            if ($inProgress && ! $ended && $event->connectionName === $this->default && $event->connection->transactionLevel() === 0) {
                $ended = true;
                $this->elsewhere(fn () => $end($batch));
            }
        });

        $this->assertTrue(app(DocumentBatchProcessor::class)->process($batch, $action), 'The part ends at its next document.');

        $this->assertTrue($ended, 'The end went through right after the commit of the second document.');
        Exceptions::assertNothingReported();

        return [$batch, $documents, $waited, $seconds];
    }

    /**
     * The outcome and reason of every item by position.
     *
     * @return list<string>
     */
    private static function outcomes(DocumentBatch $batch): array
    {
        return array_values(array_map(fn (DocumentBatchItem $item) => $item->outcome.($item->reason === null ? '' : ':'.$item->reason), $batch->items()->get()->all()));
    }

    /**
     * The department of every document now.
     *
     * @param  list<Document>  $documents
     * @return list<int>
     */
    private static function departments(array $documents): array
    {
        return array_map(fn (Document $document) => (int) Document::query()->findOrFail($document->id)->department_id, $documents);
    }

    /**
     * The attempt during the transaction of the document waited for the lock of the change and gave up: a timeout of
     * the lock (after the three attempts of its transaction), nothing written.
     */
    private function assertWaitedForTheDocumentInProgress(?Throwable $waited, float $seconds): void
    {
        $this->assertInstanceOf(QueryException::class, $waited, 'It could not lock the change while the document was in its transaction.');
        $this->assertStringContainsString('Lock wait timeout exceeded', $waited->getMessage());
        $this->assertStringContainsString('`document_batches`', $waited->getMessage(), 'It waited for the row of the change first.');
        $this->assertGreaterThanOrEqual(2.5, $seconds, 'Three attempts of one second each.');
    }

    public function test_h17_a_stop_waits_for_the_document_in_progress_which_stays_changed(): void
    {
        $stopper = User::factory()->admin()->create();
        $answers = [];

        [$batch, $documents, $waited, $seconds] = $this->endWhileTheSecondDocumentIsInProgress(function (DocumentBatch $batch) use ($stopper, &$answers) {
            $answers[] = app(DocumentBatchProcessor::class)->stop($batch, $stopper, BatchActor::request($stopper, '203.0.113.5'));
        });

        $this->assertWaitedForTheDocumentInProgress($waited, $seconds);
        $this->assertSame([true], $answers, 'Only the stop after the commit answered.');
        $this->assertSame(['changed', 'changed', 'skipped:stopped'], self::outcomes($batch), 'The document in progress stays changed; only the pending one is stopped.');
        $this->assertSame([$this->sales->id, $this->sales->id, $this->finance->id], self::departments($documents));
        $stopped = DocumentBatch::query()->findOrFail($batch->id);
        $this->assertSame([DocumentBatch::STOPPED, $stopper->id, ['changed' => 2, 'unchanged' => 0, 'skipped' => ['stopped' => 1]]], [$stopped->status, $stopped->stopped_by, $stopped->counts]);
        $event = AuditEvent::query()->where('event', 'document_batch.stopped')->sole();
        $this->assertSame([2, 1, (int) $stopper->id], [$event->context['changed'] ?? null, $event->context['skipped'] ?? null, (int) $event->actor_id], 'The final counts after the document in progress.');
        $this->assertSame(2, AuditEvent::query()->where('event', 'document.updated')->count());
    }

    public function test_h17_a_dead_change_is_ended_by_another_start_only_after_the_document_in_progress(): void
    {
        config(['contexico.document_batches.dead_after_seconds' => -1]);
        $next = $this->drafts(1)[0];
        $starts = [];

        [$batch, $documents, $waited, $seconds] = $this->endWhileTheSecondDocumentIsInProgress(function () use ($next, &$starts) {
            $starts[] = app(DocumentBatchStarter::class)->start($this->author, null, new DocumentBatchSelection(DocumentBatch::SELECTION_IDS, [$next->id]), DocumentBatchAction::toDepartment($this->sales->id))->id;
        });

        $this->assertWaitedForTheDocumentInProgress($waited, $seconds);
        $this->assertCount(1, $starts, 'The other start went through after the commit, and only then.');
        $this->assertSame(['changed', 'changed', 'pending'], self::outcomes($batch), 'The document in progress stays changed; what was not processed stays pending.');
        $this->assertSame([$this->sales->id, $this->sales->id, $this->finance->id], self::departments($documents));
        $dead = DocumentBatch::query()->findOrFail($batch->id);
        $this->assertSame([DocumentBatch::FAILED, 'interrupted', ['changed' => 2, 'unchanged' => 0, 'skipped' => []]], [$dead->status, $dead->error, $dead->counts]);
        $this->assertSame(2, AuditEvent::query()->where('event', 'document_batch.failed')->sole()->context['changed'] ?? null);
        $this->assertSame([DocumentBatch::RUNNING, 1], [DocumentBatch::query()->findOrFail($starts[0])->status, DocumentBatch::query()->count() - 1], 'One new change.');
    }

    public function test_h17_the_last_attempt_of_a_part_fails_the_change_only_after_the_document_in_progress(): void
    {
        [$batch, $documents, $waited, $seconds] = $this->endWhileTheSecondDocumentIsInProgress(function (DocumentBatch $batch) {
            (new ApplyDocumentBatch($batch->id))->failed();
        });

        $this->assertWaitedForTheDocumentInProgress($waited, $seconds);
        $this->assertSame(['changed', 'changed', 'pending'], self::outcomes($batch));
        $this->assertSame([$this->sales->id, $this->sales->id, $this->finance->id], self::departments($documents));
        $failed = DocumentBatch::query()->findOrFail($batch->id);
        $this->assertSame([DocumentBatch::FAILED, 'exception', ['changed' => 2, 'unchanged' => 0, 'skipped' => []]], [$failed->status, $failed->error, $failed->counts]);
        $this->assertSame(1, AuditEvent::query()->where('event', 'document_batch.failed')->count());
    }

    public function test_a_document_another_process_holds_is_skipped_as_conflict_after_three_short_waits(): void
    {
        config(['contexico.document_batches.lock_wait_seconds' => 1]);
        $documents = $this->drafts(2);
        [$batch, $action] = $this->started($documents);
        $other = $this->otherConnection();
        $other->beginTransaction();
        $other->table('documents')->where('id', $documents[0]->id)->lockForUpdate()->first();
        DB::statement('set session innodb_lock_wait_timeout = 50');
        $start = microtime(true);

        try {
            $this->assertTrue(app(DocumentBatchProcessor::class)->process($batch, $action));
        } finally {
            $other->rollBack();
        }
        $seconds = microtime(true) - $start;

        $this->assertSame(['skipped:conflict', 'changed'], self::outcomes($batch));
        $this->assertSame([$this->finance->id, $this->sales->id], self::departments($documents));
        $this->assertGreaterThanOrEqual(2.5, $seconds, 'Three attempts waited for the document.');
        $this->assertLessThan(15.0, $seconds, 'Each attempt waited one second, not the 50 s of the session.');
        $this->assertSame(50, (int) (DB::selectOne('select @@session.innodb_lock_wait_timeout as seconds')->seconds ?? 0), 'The wait of the session is put back.');
        Exceptions::assertNothingReported();
    }
}
