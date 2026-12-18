<?php

namespace Tests\Feature;

use App\Documents\CounterpartyChange;
use App\Documents\CounterpartyException;
use App\Documents\DocumentBatchAction;
use App\Documents\DocumentBatches;
use App\Documents\DocumentBatchProcessor;
use App\Documents\DocumentBatchRules;
use App\Documents\DocumentBatchStarter;
use App\Documents\DocumentLinks;
use App\Documents\DocumentUpdater;
use App\Jobs\ApplyDocumentBatch;
use App\Models\AuditEvent;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentBatch;
use App\Models\DocumentBatchItem;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use PDOException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\BuildsCounterparties;
use Tests\TestCase;

/**
 * Milestone 31, part B (T7, T8, T15): the processing of a bulk change, document by document. Each document is one
 * transaction that locks the change, the item and the document in this order; the item is written in the same
 * transaction as the change of the document, so a failure before the commit leaves neither. A refusal of a service is
 * the reason of the skip (409 state, a validation, a refusal of the business partners, a deadlock as conflict); any
 * other error skips the document as error, is reported and the change goes on; three errors in a row end the run,
 * and the small change in the request then hands the rest over to the queue (T6, T7), or ends when nothing is left.
 * An error after the commit keeps the document changed. The author is read again before the run. A change no longer
 * active or an item no longer pending is left alone; a run ends early by its time budget or number of items. A change
 * ends once.
 */
class DocumentBatchProcessingTest extends TestCase
{
    use BuildsCounterparties, RefreshDatabase;

    private User $author;

    private Department $finance;

    private Department $sales;

    private DocumentType $invoice;

    /**
     * Faktura M31 with a required code and a note, two departments; the queue and the reports are faked.
     */
    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Exceptions::fake();
        $this->author = User::factory()->create(['name' => 'Autorka Jana']);
        $this->finance = Department::factory()->create(['name' => 'Účtárna']);
        $this->sales = Department::factory()->create(['name' => 'Obchod']);
        $this->invoice = DocumentType::factory()->create(['name' => 'Faktura M31', 'counterparties' => true]);
        $this->invoice->defineFields([
            ['key' => 'code', 'name' => 'Kód', 'data_type' => 'text', 'required' => true, 'options' => null],
            ['key' => 'note', 'name' => 'Poznámka', 'data_type' => 'text', 'required' => false, 'options' => null],
        ]);
    }

    /**
     * Drafts of Faktura M31 of the author in Účtárna.
     *
     * @return list<Document>
     */
    private function drafts(int $count): array
    {
        return array_map(fn (int $i) => Document::factory()->ownedBy($this->author)->create([
            'document_type_id' => $this->invoice->id, 'type_version' => $this->invoice->version, 'department_id' => $this->finance->id, 'name' => 'Faktura '.$i, 'metadata' => ['code' => 'K'.$i],
        ]), range(1, $count));
    }

    /**
     * The change of the action over the documents as the start writes it, with the action as the controller checked it.
     *
     * @param  list<Document>  $documents
     * @param  array<string, mixed>  $value
     * @return array{0: DocumentBatch, 1: DocumentBatchAction}
     */
    private function started(array $documents, string $action = DocumentBatch::DEPARTMENT, ?array $value = null): array
    {
        $checked = app(DocumentBatchRules::class)->action($this->author, $action, $value ?? ['department_id' => $this->sales->id]);
        $selection = app(DocumentBatches::class)->selectIds($this->author, array_map(fn (Document $document) => $document->id, $documents), 500);

        return [app(DocumentBatchStarter::class)->start($this->author, '198.51.100.1', $selection, $checked), $checked];
    }

    /**
     * Throws for the documents when DocumentUpdater saves them.
     *
     * @param  list<Document>  $documents
     */
    private static function failSaving(array $documents, \Closure $failure): void
    {
        $ids = array_map(fn (Document $document) => $document->id, $documents);
        Document::updating(function (Document $document) use ($ids, $failure) {
            if (in_array($document->id, $ids, true)) {
                throw $failure();
            }
        });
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

    public function test_one_document_locks_the_change_then_its_item_then_the_document(): void
    {
        [$batch, $action] = $this->started($this->drafts(1));
        $locks = [];
        DB::listen(function (QueryExecuted $query) use (&$locks) {
            if (str_ends_with($query->sql, 'for update') && preg_match('/^select .*? from `(\w+)`/', $query->sql, $table) === 1) {
                $locks[] = $table[1];
            }
        });

        $this->assertTrue(app(DocumentBatchProcessor::class)->process($batch, $action));

        $this->assertSame(['document_batches', 'document_batch_items', 'documents'], array_slice($locks, 0, 3), 'The same order everywhere: the change, the item, the document.');
        $this->assertSame(['changed'], self::outcomes($batch));
    }

    public function test_the_item_is_written_in_the_transaction_of_the_document(): void
    {
        $documents = $this->drafts(3);
        [$batch, $action] = $this->started($documents);
        $second = DocumentBatchItem::query()->where('document_id', $documents[1]->id)->value('id');
        DB::listen(function (QueryExecuted $query) use ($second) {
            if (str_starts_with($query->sql, 'update `document_batch_items` set `outcome` = ?, `previous_value`') && end($query->bindings) === $second) {
                throw new RuntimeException('The item could not be written.');
            }
        });

        app(DocumentBatchProcessor::class)->runInRequest($batch, $action);

        $this->assertSame(['changed', 'skipped:error', 'changed'], self::outcomes($batch));
        $this->assertSame([$this->sales->id, $this->finance->id, $this->sales->id], array_map(fn (Document $document) => (int) $document->fresh()?->department_id, $documents), 'Without its item the document is not changed either.');
        $this->assertSame([$documents[0]->id, $documents[2]->id], array_values(array_map('intval', AuditEvent::query()->where('event', 'document.updated')->orderBy('id')->pluck('subject_id')->all())));
        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'The item could not be written.');
        $this->assertSame(DocumentBatch::DONE, $batch->fresh()?->status);
    }

    public function test_an_error_after_the_commit_keeps_the_document_changed_and_is_only_reported(): void
    {
        $documents = $this->drafts(3);
        [$batch, $action] = $this->started($documents, DocumentBatch::FIELD, ['document_type_id' => $this->invoice->id, 'key' => 'note', 'value' => 'hromadně']);
        $rebuilds = 0;
        DB::listen(function (QueryExecuted $query) use (&$rebuilds) {
            if ($query->sql === 'select `id`, `name`, `search_text`, `summary` from `documents` where `id` = ? limit 1 for update') {
                $rebuilds++;
                throw new RuntimeException('The dates could not be rebuilt.');
            }
        });

        app(DocumentBatchProcessor::class)->runInRequest($batch, $action);

        $this->assertSame(3, $rebuilds, 'The rebuild of the dates runs after the commit of every document.');
        $this->assertSame(['changed', 'changed', 'changed'], self::outcomes($batch), 'An error after the commit changes nothing of the outcome and is no error of the document, also three times in a row.');
        $this->assertSame(['hromadně', 'hromadně', 'hromadně'], array_map(fn (Document $document) => $document->fresh()?->metadata['note'] ?? null, $documents));
        $this->assertSame(3, DocumentBatchItem::query()->whereNotNull('audit_event_id')->count());
        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'The dates could not be rebuilt.');
        $this->assertSame([DocumentBatch::DONE, ['changed' => 3, 'unchanged' => 0, 'skipped' => []]], [$batch->fresh()?->status, $batch->fresh()?->counts]);
    }

    public function test_an_unexpected_error_skips_the_document_and_the_change_goes_on(): void
    {
        $documents = $this->drafts(5);
        [$batch, $action] = $this->started($documents);
        self::failSaving([$documents[0], $documents[2], $documents[4]], fn () => new RuntimeException('A document fails.'));

        app(DocumentBatchProcessor::class)->runInRequest($batch, $action);

        $this->assertSame(['skipped:error', 'changed', 'skipped:error', 'changed', 'skipped:error'], self::outcomes($batch));
        Exceptions::assertReportedCount(3);
        $done = $batch->fresh();
        $this->assertSame([DocumentBatch::DONE, null, ['changed' => 2, 'unchanged' => 0, 'skipped' => ['error' => 3]]], [$done?->status, $done?->error, $done?->counts]);
    }

    public function test_three_errors_in_a_row_hand_the_rest_of_the_small_change_over_to_the_queue(): void
    {
        $documents = $this->drafts(5);
        [$batch, $action] = $this->started($documents);
        self::failSaving([$documents[1], $documents[2], $documents[3]], fn () => new RuntimeException('The database is gone.'));

        $this->assertFalse(app(DocumentBatchProcessor::class)->runInRequest($batch, $action), 'The queue goes on with the change.');

        $this->assertSame(['changed', 'skipped:error', 'skipped:error', 'skipped:error', 'pending'], self::outcomes($batch), 'The run ends before the rest; what is not processed stays pending.');
        $queued = $batch->fresh();
        $this->assertSame([DocumentBatch::QUEUED, null, null, null], [$queued?->status, $queued?->error, $queued?->counts, $queued?->finished_at]);
        Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), '3 documents in a row failed'));
        Queue::assertPushed(ApplyDocumentBatch::class, fn (ApplyDocumentBatch $job) => $job->batchId === $batch->id);
        Queue::assertPushed(ApplyDocumentBatch::class, 1);
        $this->assertSame(0, AuditEvent::query()->where('event', 'like', 'document_batch.%')->count(), 'No event before the end of the change.');
        $this->assertSame($this->finance->id, (int) $documents[4]->fresh()?->department_id);
    }

    public function test_three_errors_in_a_row_on_the_last_documents_end_the_small_change_in_the_request(): void
    {
        $documents = $this->drafts(4);
        [$batch, $action] = $this->started($documents);
        self::failSaving([$documents[1], $documents[2], $documents[3]], fn () => new RuntimeException('The database is gone.'));

        $this->assertTrue(app(DocumentBatchProcessor::class)->runInRequest($batch, $action), 'Nothing is left for the queue.');

        $this->assertSame(['changed', 'skipped:error', 'skipped:error', 'skipped:error'], self::outcomes($batch));
        $this->assertSame([DocumentBatch::DONE, null, ['changed' => 1, 'unchanged' => 0, 'skipped' => ['error' => 3]]], [$batch->fresh()?->status, $batch->fresh()?->error, $batch->fresh()?->counts]);
        Queue::assertNotPushed(ApplyDocumentBatch::class);
        $this->assertSame(1, AuditEvent::query()->where('event', 'document_batch.completed')->count());
    }

    public function test_a_failure_of_the_infrastructure_hands_the_small_change_over_to_the_queue_and_a_stop_meanwhile_ends_it(): void
    {
        $failing = fn () => $this->app->bind(DocumentBatchRules::class, fn () => throw new RuntimeException('The rules cannot be read.'));
        [$batch, $action] = $this->started($this->drafts(2));
        $failing();

        $this->assertFalse(app(DocumentBatchProcessor::class)->runInRequest($batch, $action));

        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'The rules cannot be read.');
        $this->assertSame([DocumentBatch::QUEUED, ['pending', 'pending']], [$batch->fresh()?->status, self::outcomes($batch)]);
        Queue::assertPushed(ApplyDocumentBatch::class, 1);

        DocumentBatch::query()->whereKey($batch->id)->update(['status' => DocumentBatch::DONE]);
        $this->app->bind(DocumentBatchRules::class, DocumentBatchRules::class);
        [$stopped, $action] = $this->started($this->drafts(1));
        $failing();
        $listening = true;
        DB::listen(function (QueryExecuted $query) use ($stopped, &$listening) {
            if ($listening && str_starts_with($query->sql, 'select exists(select * from `document_batch_items`')) {
                $listening = false;
                DocumentBatch::query()->whereKey($stopped->id)->update(['status' => DocumentBatch::STOPPED]);
            }
        });

        $this->assertTrue(app(DocumentBatchProcessor::class)->runInRequest($stopped, $action), 'A change stopped while the request read what is left is over: nothing is queued.');
        $this->assertSame(DocumentBatch::STOPPED, $stopped->fresh()?->status);
        Queue::assertPushed(ApplyDocumentBatch::class, 1);
    }

    public function test_a_refusal_of_the_detail_inside_the_unit_is_the_reason_of_the_skip(): void
    {
        $documents = $this->drafts(7);
        [$batch, $action] = $this->started($documents, DocumentBatch::FIELD, ['document_type_id' => $this->invoice->id, 'key' => 'note', 'value' => 'nová']);
        $failures = [
            fn () => new HttpException(409, 'Only draft or rejected documents can be changed.'),
            fn () => ValidationException::withMessages(['metadata.note' => ['neplatná']]),
            fn () => ValidationException::withMessages(['metadata.code' => ['neplatný']]),
            fn () => new DeadlockException('Deadlock found when trying to get lock; try restarting transaction'),
            fn () => new QueryException('mariadb', 'update documents', [], new PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction')),
            fn () => new HttpException(404),
            fn () => new RuntimeException('Something else.'),
        ];
        foreach ($documents as $index => $document) {
            self::failSaving([$document], $failures[$index]);
        }

        app(DocumentBatchProcessor::class)->runInRequest($batch, $action);

        $this->assertSame(['skipped:state', 'skipped:invalid_value', 'skipped:other_field_invalid', 'skipped:conflict', 'skipped:conflict', 'skipped:error', 'skipped:error'], self::outcomes($batch), 'Only an unexpected error is an error; the other answers of HTTP are not reported, as anywhere.');
        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'Something else.');
        Exceptions::assertReportedCount(1);
        $this->assertSame(0, AuditEvent::query()->where('event', 'document.updated')->count());
        $this->assertSame(DocumentBatch::DONE, $batch->fresh()?->status);
    }

    public function test_a_refusal_of_the_business_partners_inside_the_unit_is_the_reason_of_the_skip(): void
    {
        $this->ours();
        $documents = $this->drafts(5);
        $partner = $this->counterpartyOn($documents[0], 'company 41862739');
        [$batch, $action] = $this->started($documents, DocumentBatch::COUNTERPARTY_SET, ['counterparty_id' => $partner]);
        $codes = ['counterparties_off', 'our_company_missing', 'not_found', 'ours', 'max'];
        $this->app->instance(DocumentLinks::class, new class($codes) extends DocumentLinks
        {
            /**
             * The codes of the refusals, one per document.
             *
             * @param  list<string>  $codes
             */
            public function __construct(private array $codes) {}

            /**
             * Refuses the choice with the next code.
             */
            public function chooseCounterpartiesWithResult(Request $request, User $user, Document $document, array $counterpartyIds, array $context = []): CounterpartyChange
            {
                throw new CounterpartyException((string) array_shift($this->codes), 409);
            }
        });

        app(DocumentBatchProcessor::class)->runInRequest($batch, $action);

        $this->assertSame(['skipped:counterparties_off', 'skipped:our_company_missing', 'skipped:partner_unavailable', 'skipped:ours', 'skipped:error'], self::outcomes($batch));
        Exceptions::assertReportedCount(1);
    }

    public function test_a_service_that_finds_nothing_to_change_leaves_the_document_unchanged(): void
    {
        [$batch, $action] = $this->started($this->drafts(1));
        $this->app->instance(DocumentUpdater::class, new class extends DocumentUpdater
        {
            /**
             * Nothing to inject.
             */
            public function __construct() {}

            /**
             * Finds nothing to change.
             */
            public function update(Request $request, Document $document, string $name, int $departmentId, ?array $metadata, array $context = [], string|false|null $summary = false): ?AuditEvent
            {
                return null;
            }
        });

        app(DocumentBatchProcessor::class)->runInRequest($batch, $action);

        $this->assertSame(['unchanged'], self::outcomes($batch));
        $this->assertSame(['changed' => 0, 'unchanged' => 1, 'skipped' => []], $batch->fresh()?->counts);
    }

    public function test_a_document_gone_from_the_list_of_the_author_is_not_found(): void
    {
        $documents = $this->drafts(2);
        [$batch, $action] = $this->started($documents);
        $this->author->forceFill(['role_id' => $this->userOfTypes(DocumentType::factory()->create())->role_id])->save();

        app(DocumentBatchProcessor::class)->runInRequest($batch, $action);

        $this->assertSame(['skipped:not_found', 'skipped:not_found'], self::outcomes($batch), 'H14: the author still opens the documents, but the change counts only what the list shows.');
        $this->assertSame([$this->finance->id, $this->finance->id], array_map(fn (Document $document) => (int) $document->fresh()?->department_id, $documents));
    }

    public function test_an_author_who_may_no_longer_sign_in_skips_every_pending_document(): void
    {
        foreach ([['active' => false], ['must_change_password' => true]] as $state) {
            $this->author->forceFill(['active' => true, 'must_change_password' => false])->save();
            $documents = $this->drafts(2);
            [$batch, $action] = $this->started($documents);
            $this->author->forceFill($state)->save();

            app(DocumentBatchProcessor::class)->runInRequest($batch, $action);

            $this->assertSame(['skipped:actor_inactive', 'skipped:actor_inactive'], self::outcomes($batch));
            $this->assertSame([DocumentBatch::DONE, ['changed' => 0, 'unchanged' => 0, 'skipped' => ['actor_inactive' => 2]]], [$batch->fresh()?->status, $batch->fresh()?->counts]);
            $this->assertSame([$this->finance->id, $this->finance->id], array_map(fn (Document $document) => (int) $document->fresh()?->department_id, $documents));
        }
    }

    public function test_a_change_no_longer_active_and_an_item_no_longer_pending_are_left_alone(): void
    {
        $documents = $this->drafts(2);
        [$batch, $action] = $this->started($documents);
        DocumentBatch::query()->whereKey($batch->id)->update(['status' => DocumentBatch::STOPPED]);

        $this->assertTrue(app(DocumentBatchProcessor::class)->process($batch, $action), 'Nothing more to do for a change that is over.');
        $this->assertSame(['pending', 'pending'], self::outcomes($batch));

        DocumentBatch::query()->whereKey($batch->id)->update(['status' => DocumentBatch::RUNNING]);
        $first = DocumentBatchItem::query()->where('document_id', $documents[0]->id)->firstOrFail();
        $settled = false;
        DB::listen(function (QueryExecuted $query) use ($first, &$settled) {
            if (! $settled && $query->sql === 'select * from `document_batches` where `document_batches`.`id` = ? limit 1 for update') {
                $settled = true;
                DocumentBatchItem::query()->whereKey($first->id)->update(['outcome' => DocumentBatchItem::UNCHANGED]);
            }
        });
        $this->assertTrue(app(DocumentBatchProcessor::class)->process($batch, $action));

        $this->assertSame(['unchanged', 'changed'], self::outcomes($batch), 'An item another run settled is not processed again.');
        $this->assertSame($this->finance->id, (int) $documents[0]->fresh()?->department_id);
    }

    public function test_an_item_settled_by_another_run_while_its_document_failed_is_not_skipped_over_it(): void
    {
        $documents = $this->drafts(2);
        [$batch, $action] = $this->started($documents);
        self::failSaving([$documents[0]], fn () => ValidationException::withMessages(['metadata.code' => ['neplatný']]));
        $first = DocumentBatchItem::query()->where('document_id', $documents[0]->id)->firstOrFail();
        $settled = false;
        DB::listen(function (QueryExecuted $query) use ($first, &$settled) {
            if (! $settled && str_starts_with($query->sql, 'select `outcome` from `document_batch_items`')) {
                $settled = true;
                DB::table('document_batch_items')->where('id', $first->id)->update(['outcome' => DocumentBatchItem::UNCHANGED]);
            }
        });

        app(DocumentBatchProcessor::class)->process($batch, $action);

        $this->assertTrue($settled, 'The item was read again after the failure.');
        $this->assertSame(['unchanged', 'changed'], self::outcomes($batch), 'The write of the skip only touches a pending item.');
    }

    public function test_a_change_ended_while_its_document_failed_or_before_its_author_was_read_keeps_its_items(): void
    {
        $documents = $this->drafts(3);
        [$batch, $action] = $this->started($documents);
        self::failSaving([$documents[0]], fn () => new RuntimeException('A document fails.'));
        $ended = false;
        Event::listen(TransactionRolledBack::class, function (TransactionRolledBack $event) use ($batch, &$ended) {
            if (! $ended && $event->connection->transactionLevel() === 1) {
                $ended = true;
                DocumentBatch::query()->whereKey($batch->id)->update(['status' => DocumentBatch::FAILED, 'error' => 'interrupted']);
            }
        });

        $this->assertTrue(app(DocumentBatchProcessor::class)->process($batch, $action), 'A change another run ended is over for this run too.');

        $this->assertTrue($ended, 'The change ended after the unit of the first document was rolled back (back at the transaction of the test).');
        $this->assertSame(['pending', 'pending', 'pending'], self::outcomes($batch), 'The skip after a failure is written only while the change is queued or running: a failed change keeps what it did not process pending.');
        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'A document fails.');

        $this->author->forceFill(['active' => false])->save();
        foreach ([DocumentBatch::FAILED, DocumentBatch::STOPPED, DocumentBatch::DONE] as $status) {
            DocumentBatch::query()->whereKey($batch->id)->update(['status' => $status]);

            $this->assertTrue(app(DocumentBatchProcessor::class)->process($batch, $action));

            $this->assertSame(['pending', 'pending', 'pending'], self::outcomes($batch), "An inactive author skips nothing of a change that is $status.");
        }
        $this->assertSame([$this->finance->id, $this->finance->id, $this->finance->id], array_map(fn (Document $document) => (int) $document->fresh()?->department_id, $documents));
    }

    public function test_a_run_ends_early_by_its_time_budget_or_its_number_of_items(): void
    {
        [$batch, $action] = $this->started($this->drafts(4));
        $processor = app(DocumentBatchProcessor::class);

        $this->assertFalse($processor->process($batch, $action, 0.0), 'Past the time budget no further document starts, the first one always does.');
        $this->assertSame(['changed', 'pending', 'pending', 'pending'], self::outcomes($batch));
        $this->assertFalse($processor->process($batch, $action, null, 2));
        $this->assertSame(['changed', 'changed', 'changed', 'pending'], self::outcomes($batch));
        $this->assertTrue($processor->process($batch, $action, 60.0));
        $this->assertSame(['changed', 'changed', 'changed', 'changed'], self::outcomes($batch));
    }

    public function test_a_change_ends_once_with_one_event(): void
    {
        [$batch, $action] = $this->started($this->drafts(1));
        $processor = app(DocumentBatchProcessor::class);
        $processor->process($batch, $action);

        $processor->close($batch);
        $processor->close($batch);
        $processor->fail($batch, 'exception');

        $this->assertSame(1, AuditEvent::query()->where('event', 'like', 'document_batch.%')->count());
        $this->assertSame([DocumentBatch::DONE, null], [$batch->fresh()?->status, $batch->fresh()?->error], 'A change that is over does not fail afterwards.');
    }
}
