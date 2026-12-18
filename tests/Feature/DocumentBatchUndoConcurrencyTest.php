<?php

namespace Tests\Feature;

use App\Documents\DocumentBatches;
use App\Documents\DocumentBatchProcessor;
use App\Documents\DocumentBatchRules;
use App\Documents\DocumentBatchStarter;
use App\Models\AuditEvent;
use App\Models\DocumentBatch;
use App\Models\DocumentBatchItem;
use App\Models\DocumentCounterparty;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use mysqli;
use mysqli_sql_exception;
use Tests\Concerns\BuildsCounterparties;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * Milestone 31, part C (T12, refinement 14, P-32): the undo of a business partner that gives a document back the
 * manual choice of before locks in the order of merge(). The data is committed (no RefreshDatabase transaction, so the
 * transaction of the document in the processing is the outermost one) and a connection outside Laravel stands for an
 * administrator who merges the business partner the change wrote into the one of before at the same time. The check of
 * the document locks the counterparties of the choice (wouldChange()) before it reads the rows of the document for
 * what the change wrote (hasManualChoice(), which locks only those rows); the merge, which locks the counterparties and
 * then the rows of the documents of the merged one, waits for the document and goes on after its commit. Neither is
 * rolled back by a deadlock. (Reading the rows of the document first would let the merge take both counterparties and
 * wait for those rows while the choice waits for its counterparty.)
 */
class DocumentBatchUndoConcurrencyTest extends TestCase
{
    use BuildsCounterparties, CommitsFulltextData;

    private User $author;

    private DocumentType $type;

    /**
     * The author, Naše firma and a type with business partners; the reports are faked.
     */
    protected function setUp(): void
    {
        parent::setUp();
        Exceptions::fake();
        $this->author = User::factory()->create(['name' => 'Autorka Jana']);
        $this->ours();
        $this->type = $this->partyType('Faktura M31');
    }

    /**
     * A connection outside Laravel that sends a query without waiting for its answer (mysqli), for the merge.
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
     * The answer of the query the merge sent without waiting, when it comes within the time: '' for its rows, the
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
     * The merge takes the answer it still waits for, if any, and ends without a change.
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

    public function test_the_undo_of_a_choice_locks_its_counterparties_before_the_rows_of_the_document_while_a_merge_runs(): void
    {
        $before = $this->counterpartyOn($this->partyDocument($this->type, $this->author, 'Držitel'), 'company 12345678');
        $written = $this->counterpartyOn($this->partyDocument($this->type, $this->author, 'Druhý držitel'), 'company 77777777');
        $document = $this->partyDocument($this->type, $this->author, 'Ruční');
        $this->counterparties()->choose($this->requestBy($this->author), $this->author, $document, [$before]);
        $rules = app(DocumentBatchRules::class);
        $action = $rules->action($this->author, DocumentBatch::COUNTERPARTY_SET, ['counterparty_id' => $written]);
        $original = app(DocumentBatchStarter::class)->start($this->author, null, app(DocumentBatches::class)->selectIds($this->author, [$document->id], 500), $action);
        $this->assertTrue(app(DocumentBatchProcessor::class)->runInRequest($original, $action));
        $this->assertSame([$written => DocumentCounterparty::MANUAL], $this->rowsOf($document));
        $undo = app(DocumentBatchRules::class)->undo($original->refresh());
        $batch = app(DocumentBatchStarter::class)->startUndo($this->author, null, $undo);

        $merge = $this->waitingRun();
        $armed = true;
        $pending = false;
        $waited = null;
        $answers = [];
        $attempts = 0;
        DB::listen(function (QueryExecuted $query) use ($merge, $before, $written, &$armed, &$pending, &$waited, &$answers, &$attempts) {
            if ($query->connectionName !== config('database.default')) {
                return;
            }
            if ($query->sql === 'select * from `document_batch_items` where `document_batch_items`.`id` = ? limit 1 for update') {
                $attempts++;
                if ($attempts > 1) {
                    $this->endRun($merge, $pending, $answers);
                }
            }
            if ($armed && preg_match('/ from `(?:counterparties|document_counterparties)` .*for update$/', $query->sql) === 1) {
                $armed = false;
                $merge->query('START TRANSACTION');
                $merge->query("SELECT id FROM counterparties WHERE id IN ($written, $before) ORDER BY id FOR UPDATE", MYSQLI_ASYNC);
                $answer = $this->answerOf($merge, 0.5);
                $waited = $answer === null;
                if ($answer !== null) {
                    $answers[] = $answer;
                    $merge->query("SELECT id FROM document_counterparties WHERE counterparty_id = $written FOR UPDATE", MYSQLI_ASYNC);
                    usleep(200000);
                }
                $pending = true;
            }
        });

        try {
            $over = app(DocumentBatchProcessor::class)->process($batch, $undo->action);
            $this->endRun($merge, $pending, $answers);
        } finally {
            $this->endRun($merge, $pending, $answers);
            $merge->close();
        }

        $this->assertSame(1, $attempts, 'The document was not rolled back by a deadlock (answers of the merge: '.json_encode($answers).').');
        $this->assertSame([''], $answers, 'The merge was not rolled back by a deadlock: it got the counterparties once the document committed.');
        $this->assertTrue($waited, 'The merge waited for the counterparty the check of the undo holds, before the undo read any row of the document.');
        $this->assertTrue($over);
        $item = DocumentBatchItem::query()->where('document_batch_id', $batch->id)->sole();
        $this->assertSame([DocumentBatchItem::CHANGED, ['source' => 'manual', 'ids' => [$written]], ['source' => 'manual', 'ids' => [$before]]], [$item->outcome, $item->previous_value, $item->written_value]);
        $this->assertSame([$before => DocumentCounterparty::MANUAL], $this->rowsOf($document), 'Refinement 14: the choice of before is back.');
        $event = AuditEvent::query()->whereKey($item->audit_event_id)->sole();
        $this->assertSame(['document.counterparty_set', $batch->id, $original->id], [$event->event, $event->context['batch_id'] ?? null, $event->context['batch_undo_of'] ?? null]);
    }
}
