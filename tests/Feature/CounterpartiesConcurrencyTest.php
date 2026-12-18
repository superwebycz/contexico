<?php

namespace Tests\Feature;

use App\Documents\DocumentLinks;
use App\Models\AuditEvent;
use App\Models\Counterparty;
use App\Models\CounterpartyIdentifier;
use App\Models\DocumentCounterparty;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use mysqli;
use mysqli_sql_exception;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsCounterparties;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * Milestone 22, part A2: two synchronizations at once (a queued recomputation and a person's action) meet at the
 * unique index of identifiers. A second connection stands for the other run while the first one is inside its
 * transaction: the locked lookup keeps it from adding the identifier being looked up, and it reads what the other run
 * committed after this transaction began, so no second counterparty arises for one identifier. The data is committed
 * (no RefreshDatabase transaction) and the tables are truncated after every test.
 */
class CounterpartiesConcurrencyTest extends TestCase
{
    use BuildsCounterparties, CommitsFulltextData;

    private const OTHER = 'counterparties_other_run';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        $this->ours();
    }

    protected function tearDown(): void
    {
        DB::purge(self::OTHER);
        parent::tearDown();
    }

    /**
     * Another connection to the same test database, waiting at most a second for a lock.
     */
    private function otherRun(): Connection
    {
        config(['database.connections.'.self::OTHER => config('database.connections.'.config('database.default'))]);
        $other = DB::connection(self::OTHER);
        $this->assertSame(DB::connection()->getDatabaseName(), $other->getDatabaseName());
        $other->statement('SET SESSION innodb_lock_wait_timeout = 1');

        return $other;
    }

    /**
     * Runs the action of the other connection once, right after the first query of the synchronization that matches.
     */
    private function meanwhile(string $pattern, callable $action): void
    {
        $done = false;
        DB::listen(function (QueryExecuted $query) use (&$done, $pattern, $action) {
            if (! $done && $query->connectionName !== self::OTHER && preg_match($pattern, $query->sql) === 1) {
                $done = true;
                $action();
            }
        });
    }

    /**
     * @return array{counterparty_id: int, kind: string, value: string, created_at: Carbon}
     */
    private static function row(int $counterpartyId, string $written): array
    {
        return ['counterparty_id' => $counterpartyId, ...self::identifier($written), 'created_at' => Carbon::now()];
    }

    public function test_while_a_run_looks_an_identifier_up_another_cannot_add_it(): void
    {
        $document = $this->partyDocument($this->partyType('Faktura'), $this->admin);
        $other = $this->otherRun();
        $refused = null;
        $this->meanwhile('/^select .* from `counterparty_identifiers` .* for update$/', function () use ($other, &$refused) {
            $other->beginTransaction();
            try {
                $id = (int) $other->table('counterparties')->insertGetId(['created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
                $other->table('counterparty_identifiers')->insert(self::row($id, 'company 41862739'));
                $refused = false;
            } catch (QueryException $e) {
                $refused = $e->errorInfo[1] ?? $e->getCode();
            } finally {
                $other->rollBack();
            }
        });

        $this->counterparties()->sync([$document->id => self::party('company 41862739')]);

        $this->assertSame(1205, $refused, 'The other run waits for the lock of the lookup until it gives up.');
        $counterparty = Counterparty::query()->sole();
        $this->assertSame(['company 41862739'], $this->identifiersOf($counterparty->id));
        $this->assertSame([$counterparty->id => DocumentCounterparty::AUTO], $this->rowsOf($document));
    }

    public function test_a_run_holds_its_documents_so_another_run_or_a_manual_choice_waits(): void
    {
        $document = $this->partyDocument($this->partyType('Faktura'), $this->admin);
        $other = $this->otherRun();
        $refused = null;
        $this->meanwhile('/^select .* from `documents` where `id` in .* for update$/', function () use ($other, $document, &$refused) {
            $other->beginTransaction();
            try {
                $other->table('documents')->where('id', $document->id)->lockForUpdate()->value('id');
                $refused = false;
            } catch (QueryException $e) {
                $refused = $e->errorInfo[1] ?? $e->getCode();
            } finally {
                $other->rollBack();
            }
        });

        $this->counterparties()->sync([$document->id => self::party('company 41862739')]);

        $this->assertSame(1205, $refused, 'The rows of a document change under the lock of the document, like a manual choice.');
        $this->assertCount(1, $this->rowsOf($document));
    }

    public function test_an_identifier_another_run_committed_meanwhile_is_found_and_never_doubled(): void
    {
        $document = $this->partyDocument($this->partyType('Faktura'), $this->admin);
        $other = $this->otherRun();
        $theirs = null;
        $this->meanwhile('/^select .* from `document_types` /', function () use ($other, &$theirs) {
            $theirs = (int) $other->table('counterparties')->insertGetId(['created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
            $other->table('counterparty_identifiers')->insert(self::row($theirs, 'vat CZ41862739'));
        });

        $this->counterparties()->sync([$document->id => self::party('company 41862739', 'vat CZ41862739')]);

        $this->assertNotNull($theirs);
        $this->assertSame([$theirs], array_values(array_map('intval', Counterparty::query()->pluck('id')->all())), 'The run committed after the first read of this transaction is seen by the locked lookup: one counterparty.');
        $this->assertSame(['company 41862739', 'vat CZ41862739'], $this->identifiersOf($theirs), 'The IČO joins the counterparty of its DIČ.');
        $this->assertSame([$theirs => DocumentCounterparty::AUTO], $this->rowsOf($document));
        $this->assertSame(2, CounterpartyIdentifier::query()->count());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function keepersCommittedMeanwhile(): array
    {
        return [
            'an automatic row of another document' => [DocumentCounterparty::AUTO],
            'a manual choice of another document' => [DocumentCounterparty::MANUAL],
            'an identifier a person added' => ['identifier'],
            'a merge into it' => ['merge'],
        ];
    }

    #[DataProvider('keepersCommittedMeanwhile')]
    public function test_what_another_run_committed_meanwhile_keeps_the_counterparty_that_lost_its_last_row(string $keeper): void
    {
        $type = $this->partyType('Faktura');
        $first = $this->partyDocument($type, $this->admin);
        $second = $this->partyDocument($type, $this->admin);
        $counterparty = $this->counterpartyOn($first, 'company 41862739');
        $other = $this->otherRun();
        $merged = null;
        $this->meanwhile('/^select .* from `document_types` /', function () use ($other, $keeper, $second, $counterparty, &$merged) {
            $now = Carbon::now();
            match ($keeper) {
                DocumentCounterparty::AUTO, DocumentCounterparty::MANUAL => $other->table('document_counterparties')->insert(['document_id' => $second->id, 'counterparty_id' => $counterparty, 'source' => $keeper, 'set_by' => $keeper === DocumentCounterparty::MANUAL ? $this->admin->id : null, 'created_at' => $now]),
                'identifier' => $other->table('counterparty_identifiers')->insert([...self::row($counterparty, 'vat GB318407265'), 'added_by' => $this->admin->id]),
                default => $merged = (int) $other->table('counterparties')->insertGetId(['merged_into_id' => $counterparty, 'merged_by' => $this->admin->id, 'merged_at' => $now, 'created_at' => $now, 'updated_at' => $now]),
            };
        });

        $this->counterparties()->sync([$first->id => []]);

        $this->assertSame([], $this->rowsOf($first));
        $this->assertNotNull(Counterparty::query()->find($counterparty), 'The orphan is judged by what is committed now, not by what this transaction saw first.');
        $this->assertSame($keeper === 'identifier' ? ['company 41862739', 'vat GB318407265'] : ['company 41862739'], $this->identifiersOf($counterparty));
        $this->assertSame(in_array($keeper, [DocumentCounterparty::AUTO, DocumentCounterparty::MANUAL], true) ? [$counterparty => $keeper] : [], $this->rowsOf($second));
        if ($merged !== null) {
            $this->assertSame($counterparty, Counterparty::query()->findOrFail($merged)->merged_into_id, 'The merged one still points to its target.');
        }
    }

    public function test_restoring_the_automatic_counterparties_reads_the_rows_committed_before_the_lock(): void
    {
        $type = $this->partyType('Faktura');
        $javor = $this->counterpartyOn($this->partyDocument($type, $this->admin), 'company 41862739');
        $chosen = $this->counterpartyOn($this->partyDocument($type, $this->admin), 'company 52714069');
        $meanwhile = $this->counterpartyOn($this->partyDocument($type, $this->admin), 'company 47290615');
        $document = $this->partyDocument($type, $this->admin);
        $this->counterparties()->choose($this->requestBy($this->admin), $this->admin, $document, [$chosen]);
        $other = $this->otherRun();

        $restored = DB::transaction(function () use ($other, $document, $meanwhile) {
            DB::table('documents')->where('id', $document->id)->value('id');
            $other->table('document_counterparties')->where('document_id', $document->id)->delete();
            $other->table('document_counterparties')->insert(['document_id' => $document->id, 'counterparty_id' => $meanwhile, 'source' => DocumentCounterparty::MANUAL, 'set_by' => $this->admin->id, 'created_at' => Carbon::now()]);

            return $this->counterparties()->restore($this->requestBy($this->admin), $document, self::party('company 41862739'));
        });

        $this->assertSame([$javor => DocumentCounterparty::AUTO], $this->rowsOf($document), 'The manual choice committed by another person after the first read of the caller ends too, and the automatic counterparty comes back.');
        $this->assertSame(1, $restored);
        $this->assertSame(['count' => 1], AuditEvent::query()->where('event', 'document.counterparty_cleared')->sole()->context);
    }

    public function test_a_manual_choice_compares_with_the_rows_committed_before_the_lock(): void
    {
        $type = $this->partyType('Faktura');
        $chosen = $this->counterpartyOn($this->partyDocument($type, $this->admin), 'company 52714069');
        $meanwhile = $this->counterpartyOn($this->partyDocument($type, $this->admin), 'company 47290615');
        $document = $this->partyDocument($type, $this->admin);
        $request = $this->requestBy($this->admin);
        $this->counterparties()->choose($request, $this->admin, $document, [$chosen]);
        $other = $this->otherRun();
        $this->meanwhile('/^select `kind`, `value` from `counterparty_identifiers`/', function () use ($other, $document, $meanwhile) {
            $other->table('document_counterparties')->where('document_id', $document->id)->delete();
            $other->table('document_counterparties')->insert(['document_id' => $document->id, 'counterparty_id' => $meanwhile, 'source' => DocumentCounterparty::MANUAL, 'set_by' => $this->admin->id, 'created_at' => Carbon::now()]);
        });

        $result = DB::transaction(fn () => $this->counterparties()->choose($request, $this->admin, $document, [$chosen]));

        $this->assertSame([$chosen], $result);
        $this->assertSame([$chosen => DocumentCounterparty::MANUAL], $this->rowsOf($document), 'The choice another person committed meanwhile is replaced, not taken for this one.');
        $this->assertSame(2, AuditEvent::query()->where('event', 'document.counterparty_set')->count());
    }

    /**
     * Part A3b: what another run proposes for the same counterparty and commits after this run began (another document
     * of the firm with another name) stays; this run never overwrites it.
     */
    public function test_a_name_another_run_proposed_meanwhile_stays_and_is_never_overwritten(): void
    {
        $document = $this->partyDocument($this->partyType('Faktura'), $this->admin);
        $counterparty = $this->counterpartyOn($document, 'company 41862739');
        $other = $this->otherRun();
        $this->meanwhile('/^select .* from `documents` where `id` in .* for update$/', function () use ($other, $counterparty) {
            $other->table('counterparties')->where('id', $counterparty)->whereNull('name')->update(['name' => 'Beta s.r.o.', 'name_source' => Counterparty::NAME_FROM_DOCUMENT, 'updated_at' => Carbon::now()]);
        });

        $this->counterparties()->sync([$document->id => self::party('company 41862739')], [], [$document->id => [['kind' => 'company', 'value' => '41862739', 'name' => 'Alfa s.r.o.']]]);

        $named = Counterparty::query()->findOrFail($counterparty);
        $this->assertSame(['Beta s.r.o.', Counterparty::NAME_FROM_DOCUMENT, null], [$named->name, $named->name_source, $named->named_by], 'Of two proposals at once only the one committed first stays.');
        $this->assertSame([$counterparty => DocumentCounterparty::AUTO], $this->rowsOf($document));
    }

    /**
     * Part A3b: while this run proposes a name, it holds the counterparty, so another run proposing another name waits
     * until this one ends and then finds it named.
     */
    public function test_a_run_proposing_a_name_holds_the_counterparty_so_another_run_waits_and_finds_it_named(): void
    {
        $document = $this->partyDocument($this->partyType('Faktura'), $this->admin);
        $counterparty = $this->counterpartyOn($document, 'company 41862739');
        $other = $this->otherRun();
        $propose = fn () => $other->table('counterparties')->where('id', $counterparty)->whereNull('name')->update(['name' => 'Beta s.r.o.', 'name_source' => Counterparty::NAME_FROM_DOCUMENT, 'updated_at' => Carbon::now()]);
        $refused = null;
        $this->meanwhile('/^select `id` from `counterparties` where `id` in .* and `name` is null /', function () use ($propose, &$refused) {
            try {
                $propose();
                $refused = false;
            } catch (QueryException $e) {
                $refused = $e->errorInfo[1] ?? $e->getCode();
            }
        });

        $this->counterparties()->sync([$document->id => self::party('company 41862739')], [], [$document->id => [['kind' => 'company', 'value' => '41862739', 'name' => 'Alfa s.r.o.']]]);

        $this->assertSame(1205, $refused, 'The other run waits for the lock of the proposal until it gives up.');
        $named = Counterparty::query()->findOrFail($counterparty);
        $this->assertSame(['Alfa s.r.o.', Counterparty::NAME_FROM_DOCUMENT], [$named->name, $named->name_source]);
        $this->assertSame(0, $propose(), 'Tried again, the other run finds the counterparty named and changes nothing.');
        $this->assertSame('Alfa s.r.o.', Counterparty::query()->findOrFail($counterparty)->name);
    }

    /**
     * A connection outside Laravel that sends a query without waiting for its answer (mysqli), for a run that waits for a
     * lock while this one goes on.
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
     * Part A3 (the hypothesis of CP-130): a merge locks the counterparties, moves their identifiers and then wants the
     * rows of their documents, while a synchronization locks the rows of its documents and then looks the identifiers
     * up. Played with a second connection that holds the rows of the document and waits for the identifier the merge
     * moved, the two wait for each other; MariaDB ends the deadlock by rolling one of them back. The other run changed
     * more rows, so the merge is rolled back — and the one transaction of DocumentLinks::mergeCounterparties() tries it
     * again and finishes, its audit event once.
     */
    public function test_a_deadlock_of_a_merge_and_a_synchronization_is_tried_again_by_the_transaction_of_the_merge(): void
    {
        $type = $this->partyType('Faktura');
        $document = $this->partyDocument($type, $this->admin);
        $source = $this->counterpartyOn($document, 'company 41862739');
        $target = $this->counterpartyOn($this->partyDocument($type, $this->admin), 'company 52714069');
        $heavier = implode(',', array_map(fn () => $this->partyDocument($type, $this->admin)->id, range(1, 30)));
        DB::statement('SET SESSION innodb_lock_wait_timeout = 5');
        $other = $this->waitingRun();
        $attempts = 0;
        $answered = null;
        DB::listen(function (QueryExecuted $query) use ($other, $document, $heavier, &$attempts, &$answered) {
            if (preg_match('/^select \* from `counterparties` where `id` in .* for update$/', $query->sql) === 1) {
                $attempts++;
                if ($attempts === 2) {
                    $ready = [$other];
                    $errors = $rejected = [];
                    mysqli::poll($ready, $errors, $rejected, 5);
                    try {
                        $other->reap_async_query();
                        $answered = 'locked';
                    } catch (mysqli_sql_exception $e) {
                        $answered = $e->getCode();
                    }
                    $other->query('ROLLBACK');
                }
            }
            if ($attempts === 1 && preg_match('/^update `counterparty_identifiers` set `counterparty_id`/', $query->sql) === 1) {
                $other->query('START TRANSACTION');
                $other->query("UPDATE documents SET counterparties_refreshed_at = NOW() WHERE id IN ($heavier)");
                $other->query("SELECT id FROM document_counterparties WHERE document_id = {$document->id} FOR UPDATE");
                $other->query("SELECT counterparty_id FROM counterparty_identifiers WHERE kind = 'company' AND value = '41862739' FOR UPDATE", MYSQLI_ASYNC);
                usleep(200000);
            }
        });

        $deadlocks = fn () => (int) (DB::selectOne("SHOW GLOBAL STATUS LIKE 'Innodb_deadlocks'")->Value ?? -1);
        $before = $deadlocks();
        try {
            $result = $this->app->make(DocumentLinks::class)->mergeCounterparties($this->requestBy($this->admin), $this->admin, Counterparty::query()->findOrFail($source), Counterparty::query()->findOrFail($target));
        } finally {
            $other->close();
        }

        $this->assertGreaterThan($before, $deadlocks(), 'MariaDB found a deadlock (not a timeout of a lock).');
        $this->assertSame(2, $attempts, 'The merge was the victim of the deadlock and was tried again.');
        $this->assertSame('locked', $answered, 'The other run got its lock once the merge was rolled back.');
        $this->assertSame(['queued' => false], $result);
        $this->assertSame($target, Counterparty::query()->findOrFail($source)->merged_into_id);
        $this->assertSame([$target => DocumentCounterparty::AUTO], $this->rowsOf($document));
        $this->assertSame(['company 41862739', 'company 52714069'], $this->identifiersOf($target));
        $this->assertSame(1, AuditEvent::query()->where('event', 'counterparty.merged')->count(), 'The audit of the rolled back attempt went with it.');
    }
}
