<?php

namespace Tests\Feature;

use App\Documents\DocumentBatchAction;
use App\Documents\DocumentBatches;
use App\Documents\DocumentBatchProcessor;
use App\Documents\DocumentBatchRules;
use App\Documents\DocumentBatchStarter;
use App\Models\AuditEvent;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentBatch;
use App\Models\DocumentBatchItem;
use App\Models\User;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Laravel\Sanctum\Sanctum;
use mysqli;
use mysqli_sql_exception;
use Tests\Concerns\BuildsDocumentBatches;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * Milestone 31, part B (H7, T6, T7): the processing and the start of a bulk change against another run of the
 * database, with the data committed (no RefreshDatabase transaction, so the transaction of a document is the
 * outermost one and is the one that tries again) and a second connection standing for another process. A deadlock of
 * the first attempt is tried again and the document, its item and its event come once; deadlocks of every attempt
 * skip the document as conflict and leave no trace of it. Two starts at once: one holding the lock of the start (the
 * database store of the locks, as in production) makes the other answer 409 without the progress; a change another
 * start committed after the check without the lock is found under the lock.
 */
class DocumentBatchConcurrencyTest extends TestCase
{
    use BuildsDocumentBatches, CommitsFulltextData;

    private const OTHER = 'document_batch_other_start';

    private User $author;

    private Department $finance;

    private Department $sales;

    private int $attempts = 0;

    /**
     * The author, two departments and the count of the attempts of the unit of a document (each one locks the change first).
     */
    protected function setUp(): void
    {
        parent::setUp();
        Exceptions::fake();
        $this->author = User::factory()->create(['name' => 'Autorka Jana']);
        $this->finance = Department::factory()->create();
        $this->sales = Department::factory()->create();
        DB::listen(function (QueryExecuted $query) {
            if ($query->connectionName === config('database.default') && $query->sql === 'select * from `document_batches` where `document_batches`.`id` = ? limit 1 for update') {
                $this->attempts++;
            }
        });
    }

    /**
     * Drops the second connection.
     */
    protected function tearDown(): void
    {
        DB::purge(self::OTHER);
        parent::tearDown();
    }

    /**
     * A draft of the author in the first department, stored without the events of saving.
     */
    private function draft(): Document
    {
        return Document::withoutEvents(fn () => Document::factory()->ownedBy($this->author)->create(['department_id' => $this->finance->id]));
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
     * A connection outside Laravel that sends a query without waiting for its answer (mysqli), for the other run.
     */
    private function waitingRun(): mysqli
    {
        $config = config('database.connections.'.config('database.default'));
        $other = mysqli_init();
        $this->assertInstanceOf(mysqli::class, $other);
        $other->real_connect($config['host'], $config['username'], $config['password'], DB::connection()->getDatabaseName(), (int) $config['port'], $config['unix_socket'] !== '' ? $config['unix_socket'] : null);
        $other->query('SET SESSION innodb_lock_wait_timeout = 5');

        return $other;
    }

    /**
     * Another Laravel connection to the same test database.
     */
    private function otherConnection(): Connection
    {
        config(['database.connections.'.self::OTHER => config('database.connections.'.config('database.default'))]);
        $other = DB::connection(self::OTHER);
        $this->assertSame(DB::connection()->getDatabaseName(), $other->getDatabaseName());

        return $other;
    }

    /**
     * Plays a deadlock in the first $times attempts of the unit of the document (as DocumentBatchTransactionsTest):
     * right after the unit locked the document, the other run changes thirty other documents, takes the gap of new
     * audit events and waits for the document; the unit then inserts its audit event and waits for the other run, and
     * MariaDB rolls the lighter one, the unit, back. When the next attempt has locked the change, the other run takes
     * its answer and rolls back.
     *
     * @param  list<int>  $heavier
     */
    private function deadlocks(mysqli $other, Document $document, array $heavier, int $times, bool &$waiting): void
    {
        $maxAudit = (int) DB::table('audit_events')->max('id');
        $set = 0;
        DB::listen(function (QueryExecuted $query) use ($other, $document, $heavier, $times, $maxAudit, &$set, &$waiting) {
            if ($query->connectionName !== config('database.default')) {
                return;
            }
            if ($waiting && $set < $times + 1 && $query->sql === 'select * from `document_batches` where `document_batches`.`id` = ? limit 1 for update' && $this->attempts > $set) {
                $this->release($other, $waiting);
            }
            if ($set < $times && $this->attempts > $set && $query->sql === 'select * from `documents` where `documents`.`id` = ? limit 1 for update') {
                $set++;
                $other->query('START TRANSACTION');
                foreach ($heavier as $id) {
                    $other->query("UPDATE documents SET counterparties_refreshed_at = NOW() WHERE id = $id");
                }
                $other->query("SELECT id FROM audit_events WHERE id > $maxAudit FOR UPDATE");
                $other->query("SELECT id FROM documents WHERE id = {$document->id} FOR UPDATE", MYSQLI_ASYNC);
                $waiting = true;
                usleep(200000);
            }
        });
    }

    /**
     * The other run takes its answer (the lock of the document, granted once the unit was rolled back) and ends.
     */
    private function release(mysqli $other, bool &$waiting): void
    {
        if ($waiting) {
            $ready = [$other];
            $errors = $rejected = [];
            mysqli::poll($ready, $errors, $rejected, 5);
            try {
                $other->reap_async_query();
            } catch (mysqli_sql_exception) {
                //
            }
            $waiting = false;
        }
        $other->query('ROLLBACK');
    }

    /**
     * The deadlocks InnoDB found since the server started.
     */
    private function innodbDeadlocks(): int
    {
        return (int) (DB::selectOne("SHOW GLOBAL STATUS LIKE 'Innodb_deadlocks'")->Value ?? -1);
    }

    public function test_h7_a_deadlock_of_the_first_attempt_is_tried_again_and_the_document_changes_once(): void
    {
        $document = $this->draft();
        $heavier = array_map(fn () => $this->draft()->id, range(1, 30));
        [$batch, $action] = $this->started([$document]);
        DB::statement('SET SESSION innodb_lock_wait_timeout = 5');
        $other = $this->waitingRun();
        $waiting = false;
        $this->deadlocks($other, $document, $heavier, 1, $waiting);
        $before = $this->innodbDeadlocks();

        try {
            $this->assertTrue(app(DocumentBatchProcessor::class)->process($batch, $action));
        } finally {
            $this->release($other, $waiting);
            $other->close();
        }
        $attempts = $this->attempts;
        app(DocumentBatchProcessor::class)->close($batch);

        $this->assertGreaterThan($before, $this->innodbDeadlocks(), 'MariaDB found a deadlock (not a timeout of a lock).');
        $this->assertSame(2, $attempts, 'The transaction of the document tried again once.');
        $event = AuditEvent::query()->where('event', 'document.updated')->sole();
        $item = DocumentBatchItem::query()->sole();
        $this->assertSame([DocumentBatchItem::CHANGED, $event->id, $this->finance->id, $this->sales->id], [$item->outcome, $item->audit_event_id, $item->previous_value, $item->written_value]);
        $this->assertSame($batch->id, $event->context['batch_id']);
        $this->assertSame($this->sales->id, (int) Document::query()->findOrFail($document->id)->department_id);
        $this->assertSame([DocumentBatch::DONE, ['changed' => 1, 'unchanged' => 0, 'skipped' => []]], [$batch->fresh()?->status, $batch->fresh()?->counts]);
        Exceptions::assertNothingReported();
    }

    public function test_deadlocks_of_every_attempt_skip_the_document_as_a_conflict_without_a_trace(): void
    {
        $document = $this->draft();
        $heavier = array_map(fn () => $this->draft()->id, range(1, 30));
        [$batch, $action] = $this->started([$document]);
        DB::statement('SET SESSION innodb_lock_wait_timeout = 5');
        $other = $this->waitingRun();
        $waiting = false;
        $this->deadlocks($other, $document, $heavier, 3, $waiting);

        try {
            $this->assertTrue(app(DocumentBatchProcessor::class)->process($batch, $action));
        } finally {
            $this->release($other, $waiting);
            $other->close();
        }
        $this->assertSame(3, $this->attempts, 'Three attempts, then the conflict.');
        app(DocumentBatchProcessor::class)->close($batch);

        $this->assertSame([DocumentBatchItem::SKIPPED, 'conflict', null], [DocumentBatchItem::query()->sole()->outcome, DocumentBatchItem::query()->sole()->reason, DocumentBatchItem::query()->sole()->audit_event_id]);
        $this->assertSame(0, AuditEvent::query()->where('event', 'document.updated')->count(), 'No event of the document.');
        $this->assertSame($this->finance->id, (int) Document::query()->findOrFail($document->id)->department_id);
        $this->assertSame(['changed' => 0, 'unchanged' => 0, 'skipped' => ['conflict' => 1]], $batch->fresh()?->counts);
        Exceptions::assertNothingReported();
    }

    public function test_a_start_while_another_holds_the_lock_of_the_start_answers_409_without_the_progress(): void
    {
        config(['cache.default' => 'database']);
        $document = $this->draft();
        $store = Cache::store('database')->getStore();
        $this->assertInstanceOf(DatabaseStore::class, $store);
        $other = $this->otherConnection();
        $other->table('cache_locks')->insert(['key' => $store->getPrefix().DocumentBatchStarter::START_LOCK, 'owner' => 'another-web-process', 'expiration' => Carbon::now()->addSeconds(30)->getTimestamp()]);
        $body = ['mode' => 'ids', 'ids' => [$document->id]];

        $this->startBatch($this->author, $body, DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id])->assertStatus(409)
            ->assertExactJson(['message' => 'Právě začíná jiná hromadná změna. Zkuste to za chvíli.', 'error' => ['code' => 'batch_running', 'message' => 'Právě začíná jiná hromadná změna. Zkuste to za chvíli.']]);
        $this->assertSame(0, DocumentBatch::query()->count());
        $this->assertSame(1, DB::table('cache_locks')->count(), 'The lock of the other start stays its own.');

        $other->table('cache_locks')->delete();
        $this->startBatch($this->author, $body, DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id])->assertOk()->assertJsonPath('data.status', 'done');
        $this->assertSame(0, DB::table('cache_locks')->count(), 'The start released its lock.');
    }

    public function test_a_change_another_start_committed_after_the_check_without_the_lock_is_found_under_the_lock(): void
    {
        $document = $this->draft();
        $foreign = Document::withoutEvents(fn () => Document::factory()->create(['department_id' => $this->finance->id]));
        $other = $this->otherConnection();
        $body = ['mode' => 'ids', 'ids' => [$document->id]];
        $dryRun = $this->dryRun($this->author, $body, DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id]);
        $committed = false;
        DB::listen(function (QueryExecuted $query) use ($other, $foreign, &$committed) {
            if (! $committed && $query->connectionName === config('database.default') && str_contains($query->sql, 'from `documents`') && str_contains($query->sql, '`documents`.`id` in')) {
                $committed = true;
                $id = $other->table('document_batches')->insertGetId(['user_id' => $foreign->created_by, 'action' => 'department', 'value' => '{"department_id":1}', 'selection' => 'ids', 'status' => 'running', 'total' => 1, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
                $other->table('document_batch_items')->insert(['document_batch_id' => $id, 'document_id' => $foreign->id, 'position' => 1, 'outcome' => 'pending', 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
            }
        });
        Sanctum::actingAs($this->author);

        $this->postJson('/api/document-batches', ['selection' => $body, 'action' => DocumentBatch::DEPARTMENT, 'value' => ['department_id' => $this->sales->id], 'expected_count' => 1, 'fingerprint' => $dryRun['fingerprint']])
            ->assertStatus(409)->assertJsonPath('error', ['code' => 'batch_running', 'message' => 'Právě probíhá jiná hromadná změna (zpracováno 0 z 1). Zkuste to po jejím dokončení.', 'processed' => 0, 'total' => 1]);

        $this->assertTrue($committed, 'The other start committed its change while this one evaluated its selection, before its lock.');
        $this->assertSame(1, DocumentBatch::query()->count(), 'Only the change of the other start.');
        $this->assertSame($this->finance->id, (int) Document::query()->findOrFail($document->id)->department_id);
    }
}
