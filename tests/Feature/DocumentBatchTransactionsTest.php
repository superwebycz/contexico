<?php

namespace Tests\Feature;

use App\Audit\AuditLog;
use App\Documents\BatchActor;
use App\Documents\Counterparties;
use App\Documents\CounterpartyChange;
use App\Documents\CounterpartyException;
use App\Documents\DocumentEditRules;
use App\Documents\DocumentLinks;
use App\Documents\DocumentUpdater;
use App\Enums\AuditEventType;
use App\Models\AuditEvent;
use App\Models\Document;
use App\Models\DocumentCounterparty;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use mysqli;
use mysqli_sql_exception;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Concerns\BuildsCounterparties;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;
use Throwable;

/**
 * Milestone 31, part A (H7, H15, T3, T7): one document in the transaction of a bulk change, played as T7 describes it
 * (part B builds it): DB::transaction(…, 3) around exactly one document, the document locked, the service of the
 * detail, the item written in the same transaction (a temporary table stands for document_batch_items until part B).
 * The data is committed (no RefreshDatabase transaction, so the outer transaction is the outermost one and is the one
 * that tries again) and a second connection stands for another run. H7: a deadlock of the first attempt inside the
 * nested transaction of the service is tried again by the outer transaction; the audit event, the item, the queued
 * RefreshDocumentLinks and the rebuild of the dates happen once (the callbacks of the attempt rolled back are dropped).
 * Deadlocks of every attempt end the unit with a DeadlockException and leave nothing (the conflict of T7). H15: a
 * refusal of the service (409, CounterpartyException) inside the outer transaction leaves nothing written and no audit;
 * the skipped item is written after the return. The state before a business partner action is read under the lock,
 * and the check of a partner choice locks the counterparties before the rows of the document, the order of a merge.
 */
class DocumentBatchTransactionsTest extends TestCase
{
    use BuildsCounterparties, CommitsFulltextData;

    private const OTHER = 'document_batch_other_run';

    private User $author;

    private DocumentType $type;

    private Request $request;

    private int $attempts = 0;

    private int $rebuilds = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->author = User::factory()->create();
        $this->ours();
        $this->type = $this->partyType('Faktura');
        $this->type->defineFields([['key' => 'note', 'name' => 'Poznámka', 'data_type' => 'text', 'required' => false, 'options' => null]]);
        $this->request = BatchActor::request($this->author, '203.0.113.9');
        DB::statement('CREATE TEMPORARY TABLE m31_items (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, document_id BIGINT UNSIGNED NOT NULL, outcome VARCHAR(12) NOT NULL, reason VARCHAR(32) NULL, audit_event_id BIGINT UNSIGNED NULL) ENGINE=InnoDB');
        DB::listen(function (QueryExecuted $query) {
            if (preg_match('/^select `id`, `name`, `search_text`, `summary` from `documents` where `id` = \? limit 1 for update$/', $query->sql) === 1) {
                $this->rebuilds++;
            }
        });
    }

    protected function tearDown(): void
    {
        DB::statement('DROP TEMPORARY TABLE IF EXISTS m31_items');
        DB::purge(self::OTHER);
        parent::tearDown();
    }

    /**
     * A document of the type with the switch Protistrany (it takes part in linking, so a change of its metadata queues
     * RefreshDocumentLinks), stored without the events of saving: no recomputation is queued or locked beforehand.
     */
    private function noted(string $note, string $status = 'draft'): Document
    {
        return Document::withoutEvents(function () use ($note, $status) {
            $document = $this->partyDocument($this->type, $this->author, 'Faktura '.$note, ['note' => $note]);
            $document->forceFill(['status' => $status])->save();

            return $document;
        });
    }

    /**
     * Thirty documents the other run changes first, so that MariaDB picks this run as the victim.
     *
     * @return list<int>
     */
    private function heavier(): array
    {
        return array_map(fn () => $this->noted('x')->id, range(1, 30));
    }

    /**
     * One document in the transaction of the bulk change (T7): tried at most three times, the document locked, the
     * service of the detail (its audit event id or null), the item written in the same transaction.
     *
     * @param  callable(Document): ?int  $service
     * @param  callable(int): void|null  $beforeAttempt
     */
    private function changeOne(Document $document, callable $service, ?callable $beforeAttempt = null): ?int
    {
        return DB::transaction(function () use ($document, $service, $beforeAttempt) {
            $this->attempts++;
            if ($beforeAttempt !== null) {
                $beforeAttempt($this->attempts);
            }
            $locked = Document::query()->lockForUpdate()->findOrFail($document->id);
            $eventId = $service($locked);
            DB::table('m31_items')->insert(['document_id' => $locked->id, 'outcome' => 'changed', 'audit_event_id' => $eventId]);

            return $eventId;
        }, 3);
    }

    /**
     * The item of a document skipped, written after the return of the unit (T7), by its own short write.
     */
    private function skip(Document $document, string $reason): void
    {
        DB::table('m31_items')->insert(['document_id' => $document->id, 'outcome' => 'skipped', 'reason' => $reason]);
    }

    /**
     * @return list<array{outcome: string, reason: string|null, audit_event_id: int|null}>
     */
    private function items(): array
    {
        return array_values(array_map(fn ($row) => ['outcome' => (string) $row->outcome, 'reason' => $row->reason === null ? null : (string) $row->reason, 'audit_event_id' => $row->audit_event_id === null ? null : (int) $row->audit_event_id],
            DB::table('m31_items')->orderBy('id')->get()->all()));
    }

    /**
     * @return array<string, int>
     */
    private function queuedJobs(): array
    {
        return DB::table('jobs')->get(['payload'])->map(fn ($row) => (string) (json_decode((string) $row->payload, true)['displayName'] ?? '?'))->countBy()->all();
    }

    private function deadlocks(): int
    {
        return (int) (DB::selectOne("SHOW GLOBAL STATUS LIKE 'Innodb_deadlocks'")->Value ?? -1);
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
     * Another Laravel connection to the same test database, waiting at most a second for a lock.
     */
    private function otherConnection(): Connection
    {
        config(['database.connections.'.self::OTHER => config('database.connections.'.config('database.default'))]);
        $other = DB::connection(self::OTHER);
        $this->assertSame(DB::connection()->getDatabaseName(), $other->getDatabaseName());
        $other->statement('SET SESSION innodb_lock_wait_timeout = 1');

        return $other;
    }

    /**
     * Plays a deadlock in the first $times attempts: right after the unit locked the document, the other run changes
     * thirty other documents one by one (by the primary key, so it never scans the locked one), takes the gap of new
     * audit events and then waits for the document; the unit then inserts its audit event and waits for the other run.
     * MariaDB rolls the lighter one, the unit, back. Before the next attempt the other run gets the document, and it is
     * rolled back (release()).
     *
     * @param  list<int>  $heavier
     */
    private function deadlockAfterTheLock(mysqli $other, Document $document, array $heavier, int $times, bool &$waiting): void
    {
        $maxAudit = (int) DB::table('audit_events')->max('id');
        $set = 0;
        DB::listen(function (QueryExecuted $query) use ($other, $document, $heavier, $times, $maxAudit, &$set, &$waiting) {
            if ($set < $times && $this->attempts > $set && $query->connectionName === config('database.default')
                && preg_match('/^select \* from `documents` where `documents`.`id` = \? limit 1 for update$/', $query->sql) === 1) {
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
     * The answer of the query the other run sent without waiting, when it comes within the time: '' for its rows, the
     * message of MariaDB for a refusal (a deadlock, a timeout of a lock); null while the query keeps waiting.
     */
    private function answerOf(mysqli $other, float $seconds): ?string
    {
        $ready = [$other];
        $errors = $rejected = [];
        if (mysqli::poll($ready, $errors, $rejected, (int) $seconds, (int) (fmod($seconds, 1) * 1000000)) < 1) {
            return null;
        }
        try {
            $other->reap_async_query();
        } catch (mysqli_sql_exception $e) {
            return $e->getMessage();
        }

        return '';
    }

    /**
     * The other run takes the answer it still waits for, if any, and ends without a change.
     *
     * @param  list<string|null>  $answers
     */
    private function endRun(mysqli $other, bool &$pending, array &$answers): void
    {
        if ($pending) {
            $answers[] = $this->answerOf($other, 5);
            $pending = false;
        }
        $other->query('ROLLBACK');
    }

    /**
     * @return callable(Document): ?int
     */
    private function noteChange(string $note): callable
    {
        return fn (Document $locked) => app(DocumentUpdater::class)->update($this->request, $locked, $locked->name, $locked->department_id, app(DocumentEditRules::class)->validateMetadata($locked, [...$locked->metadata, 'note' => $note]), ['batch_id' => 31])?->id;
    }

    public function test_h7_a_deadlock_of_the_first_attempt_of_a_field_change_is_tried_again_and_recorded_once(): void
    {
        $document = $this->noted('a');
        $heavier = $this->heavier();
        config(['queue.default' => 'database']);
        DB::statement('SET SESSION innodb_lock_wait_timeout = 5');
        $other = $this->waitingRun();
        $waiting = false;
        $this->deadlockAfterTheLock($other, $document, $heavier, 1, $waiting);
        $before = $this->deadlocks();

        try {
            $eventId = $this->changeOne($document, $this->noteChange('b'), function (int $attempt) use ($other, &$waiting) {
                if ($attempt > 1) {
                    $this->release($other, $waiting);
                }
            });
        } finally {
            $other->close();
        }

        $this->assertGreaterThan($before, $this->deadlocks(), 'MariaDB found a deadlock (not a timeout of a lock).');
        $this->assertSame(2, $this->attempts, 'The nested transaction of the service does not try again; the outer one does.');
        $event = AuditEvent::query()->where('event', 'document.updated')->sole();
        $this->assertSame($event->id, $eventId);
        $this->assertSame([['field' => 'metadata.note', 'from' => 'a', 'to' => 'b']], $event->context['changes']);
        $this->assertSame(31, $event->context['batch_id']);
        $this->assertSame([['outcome' => 'changed', 'reason' => null, 'audit_event_id' => $event->id]], $this->items(), 'The item of the attempt rolled back went with it.');
        $this->assertSame(['note' => 'b'], Document::query()->findOrFail($document->id)->metadata);
        $this->assertSame(['App\Jobs\RefreshDocumentLinks' => 1], $this->queuedJobs(), 'The recomputation is queued once: the attempt rolled back dropped its callback and released its unique lock.');
        $this->assertSame(1, $this->rebuilds, 'The dates are rebuilt once, after the commit of the attempt that went through.');
    }

    public function test_h7_a_deadlock_of_the_first_attempt_of_a_partner_choice_is_tried_again_and_recorded_once(): void
    {
        $chosen = $this->counterpartyOn($this->noted('c'), 'company 41862739');
        $document = $this->noted('a');
        $heavier = $this->heavier();
        config(['queue.default' => 'database']);
        DB::statement('SET SESSION innodb_lock_wait_timeout = 5');
        $other = $this->waitingRun();
        $waiting = false;
        $this->deadlockAfterTheLock($other, $document, $heavier, 1, $waiting);
        $before = $this->deadlocks();
        $change = null;

        try {
            $eventId = $this->changeOne($document, function (Document $locked) use ($chosen, &$change) {
                $change = app(DocumentLinks::class)->chooseCounterpartiesWithResult($this->request, $this->author, $locked, [$chosen], ['batch_id' => 32]);

                return $change->auditEventId;
            }, function (int $attempt) use ($other, &$waiting) {
                if ($attempt > 1) {
                    $this->release($other, $waiting);
                }
            });
        } finally {
            $other->close();
        }

        $this->assertGreaterThan($before, $this->deadlocks());
        $this->assertSame(2, $this->attempts, 'The deadlock in Counterparties (two nested transactions deep) is tried again by the outer transaction.');
        $event = AuditEvent::query()->where('event', 'document.counterparty_set')->sole();
        $this->assertSame([$event->id, ['counterparty_ids' => [$chosen], 'previous_source' => null, 'count' => 1, 'batch_id' => 32]], [$eventId, $event->context]);
        $this->assertInstanceOf(CounterpartyChange::class, $change);
        $this->assertSame([true, null, [], [$chosen]], [$change->changed, $change->previousSource, $change->previousIds, $change->ids], 'The state before is the one under the lock of the attempt that went through.');
        $this->assertSame([['outcome' => 'changed', 'reason' => null, 'audit_event_id' => $event->id]], $this->items());
        $this->assertSame([$chosen => DocumentCounterparty::MANUAL], $this->rowsOf($document));
        $this->assertSame([], $this->queuedJobs());
    }

    public function test_deadlocks_of_every_attempt_end_the_unit_as_a_conflict_without_a_trace(): void
    {
        $document = $this->noted('a');
        $heavier = $this->heavier();
        config(['queue.default' => 'database']);
        DB::statement('SET SESSION innodb_lock_wait_timeout = 5');
        $other = $this->waitingRun();
        $waiting = false;
        $this->deadlockAfterTheLock($other, $document, $heavier, 3, $waiting);
        $failure = null;

        try {
            $this->changeOne($document, $this->noteChange('b'), function (int $attempt) use ($other, &$waiting) {
                if ($attempt > 1) {
                    $this->release($other, $waiting);
                }
            });
        } catch (Throwable $e) {
            $failure = $e;
        } finally {
            $this->release($other, $waiting);
            $other->close();
        }
        $this->skip($document, 'conflict');

        $this->assertInstanceOf(DeadlockException::class, $failure, 'After the third deadlock the unit ends with the exception of the deadlock (T7: conflict).');
        $this->assertStringContainsString('Deadlock found when trying to get lock', $failure->getMessage());
        $this->assertSame(3, $this->attempts);
        $this->assertSame(0, AuditEvent::query()->where('event', 'like', 'document.%')->count(), 'No event of a document.');
        $this->assertSame([['outcome' => 'skipped', 'reason' => 'conflict', 'audit_event_id' => null]], $this->items(), 'Only the item written after the return.');
        $this->assertSame(['note' => 'a'], Document::query()->findOrFail($document->id)->metadata);
        $this->assertSame([], $this->queuedJobs());
        $this->assertSame(0, $this->rebuilds);
    }

    public function test_h15_a_refusal_of_the_detail_inside_the_unit_leaves_nothing_and_the_skip_is_written_after(): void
    {
        $document = $this->noted('a', 'approved');
        config(['queue.default' => 'database']);
        $refused = null;

        try {
            $this->changeOne($document, function (Document $locked) {
                DB::table('m31_items')->insert(['document_id' => $locked->id, 'outcome' => 'touched']);

                return $this->noteChange('b')($locked);
            });
        } catch (HttpExceptionInterface $e) {
            $refused = $e->getStatusCode();
            $this->skip($document, 'state');
        }

        $this->assertSame(409, $refused, 'DocumentUpdater refuses a document that is not a draft or a rejected one under its lock.');
        $this->assertSame(1, $this->attempts, 'A refusal is not tried again.');
        $this->assertSame([['outcome' => 'skipped', 'reason' => 'state', 'audit_event_id' => null]], $this->items(), 'What the unit wrote went with it.');
        $this->assertSame(0, AuditEvent::query()->where('event', 'like', 'document.%')->count(), 'No event of a document.');
        $this->assertSame(['note' => 'a'], Document::query()->findOrFail($document->id)->metadata);
        $this->assertSame([], $this->queuedJobs());
        $this->assertSame(0, $this->rebuilds);
    }

    public function test_h15_a_refusal_of_counterparties_inside_the_unit_leaves_nothing_and_the_skip_is_written_after(): void
    {
        $chosen = $this->counterpartyOn($this->noted('c'), 'company 41862739');
        $target = $this->counterpartyOn($this->noted('d'), 'company 47290615');
        $off = $this->partyType('Smlouva', false);
        $offDocument = Document::withoutEvents(fn () => $this->partyDocument($off, $this->author));
        $document = $this->noted('a');
        $choose = function (Document $locked) use ($chosen) {
            DB::table('m31_items')->insert(['document_id' => $locked->id, 'outcome' => 'touched']);

            return app(DocumentLinks::class)->chooseCounterpartiesWithResult($this->request, $this->author, $locked, [$chosen], ['batch_id' => 33])->auditEventId;
        };
        $codes = [];

        try {
            $this->changeOne($offDocument, $choose);
        } catch (CounterpartyException $e) {
            $codes[] = [$e->errorCode, $e->status];
            $this->skip($offDocument, $e->errorCode);
        }

        $other = $this->otherConnection();
        $merged = false;
        DB::listen(function (QueryExecuted $query) use ($other, $chosen, $target, &$merged) {
            if (! $merged && $query->connectionName !== self::OTHER && preg_match('/^select `id` from `documents` where `id` = \? limit 1 for update$/', $query->sql) === 1) {
                $merged = true;
                $other->table('counterparties')->where('id', $chosen)->update(['merged_into_id' => $target, 'merged_by' => $this->author->id, 'merged_at' => Carbon::now()]);
            }
        });
        try {
            $this->changeOne($document, $choose);
        } catch (CounterpartyException $e) {
            $codes[] = [$e->errorCode, $e->status];
            $this->skip($document, 'partner_unavailable');
        }

        $this->assertTrue($merged, 'The counterparty was merged by another run after the check of visibility, inside the transaction of Counterparties.');
        $this->assertSame([['counterparties_off', 409], ['not_found', 422]], $codes);
        $this->assertSame(2, $this->attempts);
        $this->assertSame([['outcome' => 'skipped', 'reason' => 'counterparties_off', 'audit_event_id' => null], ['outcome' => 'skipped', 'reason' => 'partner_unavailable', 'audit_event_id' => null]], $this->items());
        $this->assertSame(0, AuditEvent::query()->where('event', 'like', 'document.%')->count());
        $this->assertSame([], $this->rowsOf($offDocument));
        $this->assertSame([], $this->rowsOf($document));
    }

    /**
     * Called on its own (no outer transaction, as the old controller path calls it), the result methods keep the three
     * attempts of choose() and restore(): a deadlock of the first attempt in the audit write is tried again, the
     * audit event is written once and the answer is the one of the successful attempt.
     */
    public function test_the_result_methods_called_on_their_own_try_a_deadlock_again(): void
    {
        $document = $this->noted('a');
        $first = $this->counterpartyOn($this->noted('c'), 'company 41862739');
        $audit = new class extends AuditLog
        {
            public int $calls = 0;

            public function record(Request $request, AuditEventType $event, Document $document, array $context = []): AuditEvent
            {
                if ($this->calls++ === 0) {
                    throw new DeadlockException('Deadlock found when trying to get lock; try restarting transaction');
                }

                return parent::record($request, $event, $document, $context);
            }
        };
        $this->app->instance(AuditLog::class, $audit);
        $this->app->forgetInstance(Counterparties::class);
        $this->app->forgetInstance(DocumentLinks::class);

        $change = $this->app->make(Counterparties::class)->chooseWithResult($this->request, $this->author, $document, [$first], ['batch_id' => 1]);
        $this->assertSame([2, true, [$first]], [$audit->calls, $change->changed, $change->ids], 'Counterparties tries again on its own.');
        $this->assertSame(1, AuditEvent::query()->where('event', 'document.counterparty_set')->count());

        $audit->calls = 0;
        $restored = $this->app->make(Counterparties::class)->restoreWithResult($this->request, $document, null);
        $this->assertSame([2, true], [$audit->calls, $restored->changed], 'The restore of Counterparties tries again on its own.');
        $audit->calls = 0;
        $links = $this->app->make(DocumentLinks::class);
        $change = $links->chooseCounterpartiesWithResult($this->request, $this->author, $document, [$first], ['batch_id' => 2]);
        $this->assertSame([2, true, [$first]], [$audit->calls, $change->changed, $change->ids], 'DocumentLinks tries again on its own.');
        $this->assertSame(2, AuditEvent::query()->where('event', 'document.counterparty_set')->count());

        $audit->calls = 0;
        $change = $links->restoreCounterpartiesWithResult($this->request, $document, ['batch_id' => 3]);
        $this->assertSame([2, true], [$audit->calls, $change->changed], 'The restore of DocumentLinks tries again on its own.');
        $this->assertSame(2, AuditEvent::query()->where('event', 'document.counterparty_cleared')->count());
    }

    public function test_the_state_before_a_partner_action_is_read_under_the_lock_not_from_the_snapshot(): void
    {
        $first = $this->counterpartyOn($this->noted('c'), 'company 41862739');
        $second = $this->counterpartyOn($this->noted('d'), 'company 47290615');
        $document = $this->noted('a');
        $register = $this->counterparties();
        $register->choose($this->request, $this->author, $document, [$first]);
        $other = $this->otherConnection();
        $meanwhile = function () use ($other, $document, $second) {
            $other->table('document_counterparties')->where('document_id', $document->id)->delete();
            $other->table('document_counterparties')->insert(['document_id' => $document->id, 'counterparty_id' => $second, 'source' => DocumentCounterparty::MANUAL, 'set_by' => $this->author->id, 'created_at' => Carbon::now()]);
        };

        $chosen = DB::transaction(function () use ($register, $document, $first, $second, $meanwhile) {
            $this->assertSame([$first], array_map('intval', DB::table('document_counterparties')->where('document_id', $document->id)->pluck('counterparty_id')->all()));
            $meanwhile();
            $this->assertSame([$first], array_map('intval', DB::table('document_counterparties')->where('document_id', $document->id)->pluck('counterparty_id')->all()), 'A plain read still sees the snapshot of the transaction.');
            $this->assertSame([$second], $register->manualChoice($document->id), 'manualChoice() reads what is committed now.');
            $this->assertFalse($register->wouldChange($document, [$second]));
            $this->assertTrue($register->wouldChange($document, [$first]));

            return $register->chooseWithResult($this->request, $this->author, $document, [$first], ['batch_id' => 34]);
        });

        $this->assertSame([true, DocumentCounterparty::MANUAL, [$second], [$first]], [$chosen->changed, $chosen->previousSource, $chosen->previousIds, $chosen->ids], 'The choice another person committed meanwhile is the state before, not the snapshot.');

        $restored = DB::transaction(function () use ($register, $document, $first, $meanwhile) {
            $this->assertSame([$first], array_map('intval', DB::table('document_counterparties')->where('document_id', $document->id)->pluck('counterparty_id')->all()));
            $meanwhile();

            return $register->restoreWithResult($this->request, $document, [], [], [], ['batch_id' => 35]);
        });

        $this->assertSame([true, DocumentCounterparty::MANUAL, [$second], []], [$restored->changed, $restored->previousSource, $restored->previousIds, $restored->ids]);
        $this->assertSame(['count' => 0, 'batch_id' => 35], AuditEvent::query()->where('event', 'document.counterparty_cleared')->sole()->context);
        $this->assertSame([], $this->rowsOf($document));
    }

    /**
     * The check of a partner choice (wouldChange(), T5 step of T7) inside the unit takes its locks in the order of
     * choose() and merge(): the counterparties first, then the rows of the document. A merge of the counterparty the
     * document has into the chosen one, started by another run right after the check, waits for the unit and goes on
     * after its commit; neither is rolled back by a deadlock. (A check that locked only the rows of the document would
     * let the merge take both counterparties and wait for those rows while choose() waits for the counterparty.)
     */
    public function test_the_check_of_a_partner_choice_locks_in_the_order_of_a_merge(): void
    {
        $document = $this->noted('a');
        $source = $this->counterpartyOn($document, 'company 41862739');
        $target = $this->counterpartyOn($this->noted('t'), 'company 47290615');
        $register = $this->counterparties();
        DB::statement('SET SESSION innodb_lock_wait_timeout = 5');
        $merge = $this->waitingRun();
        $pending = false;
        $waited = null;
        $answers = [];
        $would = null;
        $change = null;

        try {
            $this->changeOne($document, function (Document $locked) use ($register, $merge, $source, $target, &$pending, &$waited, &$answers, &$would, &$change) {
                $would = $register->wouldChange($locked, [$target]);
                if ($waited === null) {
                    $merge->query('START TRANSACTION');
                    $merge->query("SELECT id FROM counterparties WHERE id IN ($source, $target) ORDER BY id FOR UPDATE", MYSQLI_ASYNC);
                    $answer = $this->answerOf($merge, 0.5);
                    $waited = $answer === null;
                    if ($answer !== null) {
                        $answers[] = $answer;
                        $merge->query("SELECT id FROM document_counterparties WHERE counterparty_id = $source FOR UPDATE", MYSQLI_ASYNC);
                        usleep(200000);
                    }
                    $pending = true;
                }
                $change = app(DocumentLinks::class)->chooseCounterpartiesWithResult($this->request, $this->author, $locked, [$target], ['batch_id' => 36]);

                return $change->auditEventId;
            }, function (int $attempt) use ($merge, &$pending, &$answers) {
                if ($attempt > 1) {
                    $this->endRun($merge, $pending, $answers);
                }
            });
            $this->endRun($merge, $pending, $answers);
        } finally {
            $this->endRun($merge, $pending, $answers);
            $merge->close();
        }

        $this->assertSame(1, $this->attempts, 'The unit was not rolled back by a deadlock (answers of the merge: '.json_encode($answers).').');
        $this->assertSame([''], $answers, 'The merge was not rolled back by a deadlock: it got the counterparties once the unit committed.');
        $this->assertTrue($waited, 'The merge waited for the counterparty the check holds, before it locked any row of a document.');
        $this->assertTrue($would);
        $this->assertInstanceOf(CounterpartyChange::class, $change);
        $this->assertSame([true, DocumentCounterparty::AUTO, [$source], [$target]], [$change->changed, $change->previousSource, $change->previousIds, $change->ids]);
        $this->assertSame([$target => DocumentCounterparty::MANUAL], $this->rowsOf($document));
    }
}
