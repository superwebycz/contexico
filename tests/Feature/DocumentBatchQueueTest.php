<?php

namespace Tests\Feature;

use App\Documents\DocumentBatches;
use App\Documents\DocumentBatchProcessor;
use App\Documents\DocumentBatchRules;
use App\Documents\DocumentBatchStarter;
use App\Jobs\ApplyDocumentBatch;
use App\Models\AuditEvent;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentBatch;
use App\Models\DocumentBatchItem;
use App\Models\DocumentType;
use App\Models\User;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;
use LogicException;
use RuntimeException;
use Tests\Concerns\BuildsDocumentBatches;
use Tests\TestCase;

/**
 * Milestone 31, part C (R4, T6, T7, T8, T9, P0-T2): a bulk change in the queue default. A start above sync_max writes
 * the change queued and queues its first part after the commit (202); a small change runs in the request for at most
 * sync_seconds and hands the rest over to the queue (202). A part does nothing for a change no longer queued or
 * running, marks it running, processes at most part_size items for at most part_seconds, reads the author again first
 * (actor_inactive), and queues exactly one successor while items are left, or ends the change with its event. A part
 * tried again takes only the pending items; after the last attempt the change fails with its event. The queue is
 * faked and the parts are run by hand, as the worker would.
 */
class DocumentBatchQueueTest extends TestCase
{
    use BuildsDocumentBatches, RefreshDatabase;

    private User $author;

    private Department $finance;

    private Department $sales;

    private DocumentType $invoice;

    /**
     * The parts already run by hand.
     */
    private int $ran = 0;

    /**
     * The faked queue of the test.
     */
    private QueueFake $queue;

    /**
     * Faktura M31 with a required code and a note, two departments.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->author = User::factory()->create(['name' => 'Autorka Jana']);
        $this->finance = Department::factory()->create(['name' => 'Účtárna']);
        $this->sales = Department::factory()->create(['name' => 'Obchod']);
        $this->invoice = DocumentType::factory()->create(['name' => 'Faktura M31']);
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
     * The change of the department of the documents to Obchod started over the API by the author.
     *
     * @param  list<Document>  $documents
     */
    private function startDepartment(array $documents, int $status = 202): DocumentBatch
    {
        $this->startBatch($this->author, ['mode' => 'ids', 'ids' => array_map(fn (Document $document) => $document->id, $documents)], DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id])->assertStatus($status);

        return DocumentBatch::query()->latest('id')->firstOrFail();
    }

    /**
     * Runs the next part the queue holds, as the worker would; false when every queued part already ran.
     */
    private function runPart(): bool
    {
        $job = $this->queue->pushed(ApplyDocumentBatch::class)->values()->get($this->ran);
        if (! $job instanceof ApplyDocumentBatch) {
            return false;
        }
        $this->ran++;
        self::handle($job);

        return true;
    }

    /**
     * Runs one part as the worker does, with the services from the container.
     */
    private static function handle(ApplyDocumentBatch $job): void
    {
        $job->handle(app(DocumentBatchProcessor::class), app(DocumentBatchRules::class));
    }

    /**
     * The parts queued so far.
     */
    private function queued(): int
    {
        return $this->queue->pushed(ApplyDocumentBatch::class)->count();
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
        return array_map(fn (Document $document) => (int) $document->fresh()?->department_id, $documents);
    }

    /**
     * Throws for the documents when DocumentUpdater saves them.
     *
     * @param  list<Document>  $documents
     */
    private static function failSaving(array $documents, Closure $failure): void
    {
        $ids = array_map(fn (Document $document) => $document->id, $documents);
        Document::updating(function (Document $document) use ($ids, $failure) {
            if (in_array($document->id, $ids, true)) {
                throw $failure();
            }
        });
    }

    public function test_a_large_change_waits_in_the_queue_default_for_its_first_part_queued_after_the_commit(): void
    {
        config(['queue.default' => 'database', 'contexico.document_batches.sync_max' => 1]);
        $documents = $this->drafts(2);

        $batch = $this->startDepartment($documents);

        $row = DB::table('jobs')->sole();
        $payload = json_decode((string) $row->payload, true);
        $this->assertSame(['default', ApplyDocumentBatch::class, 3, 300, '30'], [$row->queue, $payload['displayName'], $payload['maxTries'], $payload['timeout'], $payload['backoff']], 'The queue default, three attempts, 300 s, 30 s between the attempts (T9).');
        $job = unserialize($payload['data']['command']);
        $this->assertInstanceOf(ApplyDocumentBatch::class, $job);
        $this->assertSame($batch->id, $job->batchId);
        $this->assertSame([DocumentBatch::QUEUED, ['pending', 'pending']], [$batch->status, self::outcomes($batch)]);

        DB::table('jobs')->delete();
        $batch->forceFill(['status' => DocumentBatch::DONE])->save();
        $action = app(DocumentBatchRules::class)->action($this->author, DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id]);
        $selection = app(DocumentBatches::class)->selectIds($this->author, [$documents[0]->id, $documents[1]->id], 500);
        $queuedInside = null;
        try {
            DB::transaction(function () use ($action, $selection, &$queuedInside) {
                $this->assertSame(DocumentBatch::QUEUED, app(DocumentBatchStarter::class)->start($this->author, null, $selection, $action)->status);
                $queuedInside = DB::table('jobs')->count();

                throw new LogicException('The surrounding work fails.');
            });
        } catch (LogicException $failure) {
            $this->assertSame('The surrounding work fails.', $failure->getMessage());
        }
        $this->assertSame([0, 0, 1], [$queuedInside, DB::table('jobs')->count(), DocumentBatch::query()->count()], 'Not before the commit: a start rolled back queues no part.');
    }

    public function test_the_parts_of_a_change_run_one_after_another_with_exactly_one_successor(): void
    {
        $this->queue = Queue::fake();
        config(['contexico.document_batches.sync_max' => 1, 'contexico.document_batches.part_size' => 2]);
        $documents = $this->drafts(5);
        $batch = $this->startDepartment($documents);
        $this->assertSame(1, $this->queued());

        $this->assertTrue($this->runPart());
        $this->assertSame(['changed', 'changed', 'pending', 'pending', 'pending'], self::outcomes($batch));
        $this->assertSame([DocumentBatch::RUNNING, 2], [$batch->fresh()?->status, $this->queued()], 'Running, and one successor at the end of the queue.');

        $this->assertTrue($this->runPart());
        $this->assertSame(['changed', 'changed', 'changed', 'changed', 'pending'], self::outcomes($batch));
        $this->assertSame(3, $this->queued());
        $this->assertSame(0, AuditEvent::query()->where('event', 'like', 'document_batch.%')->count());

        $this->assertTrue($this->runPart());
        $this->assertFalse($this->runPart(), 'The last part queues no successor.');
        $done = $batch->fresh();
        $this->assertSame([DocumentBatch::DONE, ['changed' => 5, 'unchanged' => 0, 'skipped' => []], 3], [$done?->status, $done?->counts, $this->queued()]);
        $this->assertNotNull($done?->finished_at);
        $this->assertSame(array_fill(0, 5, $this->sales->id), self::departments($documents));
        $event = AuditEvent::query()->where('event', 'document_batch.completed')->sole();
        $this->assertSame([$this->author->id, '127.0.0.1'], [(int) $event->actor_id, $event->ip_address], 'The event of a change ended in the queue names its author with the address of the start.');
        Queue::assertPushed(ApplyDocumentBatch::class, fn (ApplyDocumentBatch $job) => $job->batchId === $batch->id);
    }

    public function test_a_part_ends_after_its_time_budget_and_its_successor_goes_on(): void
    {
        $this->queue = Queue::fake();
        config(['contexico.document_batches.sync_max' => 1, 'contexico.document_batches.part_seconds' => 0]);
        $documents = $this->drafts(3);
        $batch = $this->startDepartment($documents);

        $this->assertTrue($this->runPart());
        $this->assertSame(['changed', 'pending', 'pending'], self::outcomes($batch), 'Past the time budget the part ends after its document.');
        $this->assertTrue($this->runPart());
        $this->assertSame(['changed', 'changed', 'pending'], self::outcomes($batch));
        $this->assertTrue($this->runPart());
        $this->assertFalse($this->runPart());

        $this->assertSame([DocumentBatch::DONE, 3], [$batch->fresh()?->status, $this->queued()]);
    }

    public function test_a_small_change_over_its_time_budget_hands_the_rest_to_the_queue_and_answers_202(): void
    {
        $this->queue = Queue::fake();
        config(['contexico.document_batches.sync_seconds' => 0]);
        $documents = $this->drafts(3);

        $answer = $this->startBatch($this->author, ['mode' => 'ids', 'ids' => array_map(fn (Document $document) => $document->id, $documents)], DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id])->assertStatus(202);

        $batch = DocumentBatch::query()->sole();
        $this->assertSame(['queued', 3, 1, ['changed' => 1, 'unchanged' => 0, 'skipped' => []], false, true], [$answer->json('data.status'), $answer->json('data.total'), $answer->json('data.processed'), $answer->json('data.counts'), $answer->json('data.waiting'), $answer->json('data.can_stop')]);
        $this->assertSame(['changed', 'pending', 'pending'], self::outcomes($batch));
        $this->assertSame(1, $this->queued());

        $this->assertTrue($this->runPart());
        $this->assertFalse($this->runPart());
        $this->assertSame([DocumentBatch::DONE, ['changed' => 3, 'unchanged' => 0, 'skipped' => []]], [$batch->fresh()?->status, $batch->fresh()?->counts]);
        $this->assertSame(1, AuditEvent::query()->where('event', 'document_batch.completed')->count());
        $this->assertSame(3, AuditEvent::query()->where('event', 'document.updated')->count());
    }

    public function test_a_part_whose_change_ended_while_it_ran_queues_no_successor(): void
    {
        $this->queue = Queue::fake();
        config(['contexico.document_batches.sync_max' => 1, 'contexico.document_batches.part_seconds' => 0]);
        $documents = $this->drafts(3);
        $batch = $this->startDepartment($documents);
        $ended = false;
        DB::listen(function (QueryExecuted $query) use ($batch, &$ended) {
            if (! $ended && str_starts_with($query->sql, 'update `document_batch_items` set `outcome` = ?, `previous_value`')) {
                $ended = true;
                DocumentBatch::query()->whereKey($batch->id)->update(['status' => DocumentBatch::FAILED, 'error' => 'interrupted']);
            }
        });

        $this->assertTrue($this->runPart());

        $this->assertTrue($ended, 'Another run ended the change while the part changed its first document.');
        $this->assertSame(['changed', 'pending', 'pending'], self::outcomes($batch), 'The part left items, but the change is over.');
        $this->assertSame([DocumentBatch::FAILED, 1], [$batch->fresh()?->status, $this->queued()], 'No successor for a change that is no longer active.');
    }

    public function test_a_part_of_a_change_no_longer_queued_or_running_does_nothing(): void
    {
        $this->queue = Queue::fake();
        foreach ([DocumentBatch::DONE, DocumentBatch::STOPPED, DocumentBatch::FAILED] as $status) {
            $documents = $this->drafts(2);
            $batch = $this->leftBatch($this->author, $documents, $status);
            DocumentBatch::query()->whereKey($batch->id)->update(['value' => json_encode(['department_id' => $this->sales->id])]);

            self::handle(new ApplyDocumentBatch($batch->id));

            $this->assertSame(['pending', 'pending'], self::outcomes($batch), "A part of a change that is $status changes nothing.");
            $this->assertSame([$status, null], [$batch->fresh()?->status, $batch->fresh()?->finished_at]);
            $this->assertSame([$this->finance->id, $this->finance->id], self::departments($documents));
        }
        self::handle(new ApplyDocumentBatch(999999));

        $this->assertSame(0, $this->queued(), 'No successor.');
        $this->assertSame(0, AuditEvent::query()->count());
    }

    public function test_a_part_already_running_when_its_change_ends_changes_no_further_document(): void
    {
        $this->queue = Queue::fake();
        foreach ([DocumentBatch::DONE, DocumentBatch::STOPPED, DocumentBatch::FAILED] as $status) {
            $documents = $this->drafts(2);
            $batch = $this->leftBatch($this->author, $documents, $status);
            DocumentBatch::query()->whereKey($batch->id)->update(['value' => json_encode(['department_id' => $this->sales->id])]);

            $over = app(DocumentBatchProcessor::class)->process($batch->refresh(), app(DocumentBatchRules::class)->stored($batch));

            $this->assertTrue($over, "A part that finds its change $status halts.");
            $this->assertSame(['pending', 'pending'], self::outcomes($batch), "No item of a change that is $status is processed.");
            $this->assertSame([$this->finance->id, $this->finance->id], self::departments($documents));
        }
    }

    public function test_the_last_attempt_fails_an_active_change_with_its_event_and_a_retried_part_then_does_nothing(): void
    {
        $this->queue = Queue::fake();
        foreach ([DocumentBatch::QUEUED, DocumentBatch::RUNNING] as $index => $status) {
            $documents = $this->drafts(3);
            $batch = $this->leftBatch($this->author, $documents, $status, processed: 1);

            (new ApplyDocumentBatch($batch->id))->failed(new RuntimeException('The database is gone.'));
            (new ApplyDocumentBatch($batch->id))->failed(new RuntimeException('The database is gone.'));

            $failed = $batch->fresh();
            $this->assertSame([DocumentBatch::FAILED, 'exception', ['changed' => 1, 'unchanged' => 0, 'skipped' => []]], [$failed?->status, $failed?->error, $failed?->counts]);
            $this->assertNotNull($failed?->finished_at);
            $this->assertSame(['changed', 'pending', 'pending'], self::outcomes($batch), 'The items not processed stay pending.');
            $events = AuditEvent::query()->where('event', 'document_batch.failed')->orderBy('id')->get();
            $this->assertCount($index + 1, $events, 'One event for a change, also after a second failure.');
            $this->assertSame([$batch->id, $this->author->id, '198.51.100.20'], [(int) $events->last()?->subject_id, (int) $events->last()?->actor_id, $events->last()?->ip_address]);
            $this->assertSame(['batch_id' => $batch->id, 'action' => 'department', 'total' => 3, 'changed' => 1, 'unchanged' => 0, 'skipped' => 0, 'skipped_by_reason' => [], 'undo_of' => null, 'error' => 'exception'], $events->last()?->context);

            self::handle(new ApplyDocumentBatch($batch->id));

            $this->assertSame(['changed', 'pending', 'pending'], self::outcomes($batch), 'Retry failed jobs puts the part back; it does nothing for a failed change.');
            $this->assertSame(DocumentBatch::FAILED, $batch->fresh()?->status);
        }

        $done = $this->leftBatch($this->author, $this->drafts(1), DocumentBatch::DONE);
        (new ApplyDocumentBatch($done->id))->failed();
        (new ApplyDocumentBatch(999999))->failed();
        $this->assertSame([DocumentBatch::DONE, null], [$done->fresh()?->status, $done->fresh()?->error], 'A change that is over does not fail afterwards.');
        $this->assertSame(2, AuditEvent::query()->where('event', 'like', 'document_batch.%')->count());
        $this->assertSame(0, $this->queued());
    }

    public function test_a_failed_undo_frees_the_change_it_undoes(): void
    {
        $original = $this->leftBatch($this->author, $this->drafts(1), DocumentBatch::DONE, processed: 1);
        $undo = $this->leftBatch($this->author, $this->drafts(1), DocumentBatch::RUNNING);
        $undo->forceFill(['undo_of' => $original->id, 'active_undo_of' => $original->id])->save();

        (new ApplyDocumentBatch($undo->id))->failed();

        $this->assertSame([DocumentBatch::FAILED, null, $original->id], [$undo->fresh()?->status, $undo->fresh()?->active_undo_of, $undo->fresh()?->undo_of]);
        $this->assertSame($original->id, AuditEvent::query()->where('event', 'document_batch.failed')->sole()->context['undo_of'] ?? null);
    }

    public function test_a_part_tried_again_changes_no_document_twice(): void
    {
        $this->queue = Queue::fake();
        Exceptions::fake();
        config(['contexico.document_batches.sync_max' => 1]);
        $documents = $this->drafts(6);
        $batch = $this->startDepartment($documents);
        self::failSaving([$documents[1], $documents[2], $documents[3]], fn () => new RuntimeException('The database is gone.'));
        $part = $this->queue->pushed(ApplyDocumentBatch::class)->sole();
        $this->assertInstanceOf(ApplyDocumentBatch::class, $part);

        $this->assertThrows(fn () => self::handle($part), RuntimeException::class, 'Bulk change '.$batch->id.': 3 documents in a row failed.');
        $this->assertSame(['changed', 'skipped:error', 'skipped:error', 'skipped:error', 'pending', 'pending'], self::outcomes($batch));
        $this->assertSame([DocumentBatch::RUNNING, 1], [$batch->fresh()?->status, $this->queued()], 'A part that fails queues no successor; the queue tries it again.');

        self::handle($part);

        $this->assertSame(['changed', 'skipped:error', 'skipped:error', 'skipped:error', 'changed', 'changed'], self::outcomes($batch));
        $updates = AuditEvent::query()->where('event', 'document.updated')->get()->countBy(fn (AuditEvent $event) => (int) $event->subject_id)->all();
        $this->assertSame([$documents[0]->id => 1, $documents[4]->id => 1, $documents[5]->id => 1], $updates, 'Every changed document has exactly one event.');
        $this->assertSame([DocumentBatch::DONE, 1], [$batch->fresh()?->status, $this->queued()]);
    }

    public function test_an_author_deactivated_between_two_parts_skips_the_rest_as_actor_inactive(): void
    {
        $this->queue = Queue::fake();
        config(['contexico.document_batches.sync_max' => 1, 'contexico.document_batches.part_size' => 2]);
        $documents = $this->drafts(4);
        $batch = $this->startDepartment($documents);
        $this->assertTrue($this->runPart());
        $this->author->forceFill(['active' => false])->save();

        $this->assertTrue($this->runPart());

        $this->assertFalse($this->runPart());
        $this->assertSame(['changed', 'changed', 'skipped:actor_inactive', 'skipped:actor_inactive'], self::outcomes($batch));
        $this->assertSame([$this->sales->id, $this->sales->id, $this->finance->id, $this->finance->id], self::departments($documents));
        $this->assertSame([DocumentBatch::DONE, ['changed' => 2, 'unchanged' => 0, 'skipped' => ['actor_inactive' => 2]]], [$batch->fresh()?->status, $batch->fresh()?->counts]);
        $this->assertSame(['changed' => 2, 'skipped' => 2, 'skipped_by_reason' => ['actor_inactive' => 2]], array_intersect_key((array) AuditEvent::query()->where('event', 'document_batch.completed')->sole()->context, ['changed' => 0, 'skipped' => 0, 'skipped_by_reason' => 0]));
    }

    public function test_a_part_rebuilds_the_action_from_the_stored_value_of_the_change(): void
    {
        $rules = app(DocumentBatchRules::class);
        $row = function (string $action, array $value, ?DocumentBatch $undoes = null): DocumentBatch {
            $batch = new DocumentBatch;
            $batch->forceFill(['user_id' => $this->author->id, 'action' => $action, 'value' => $value, 'selection' => DocumentBatch::SELECTION_IDS, 'status' => DocumentBatch::QUEUED, 'total' => 0, 'undo_of' => $undoes?->id])->save();

            return $batch;
        };
        foreach ([
            [DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id]],
            [DocumentBatch::COUNTERPARTY_SET, ['counterparty_id' => 7]],
            [DocumentBatch::COUNTERPARTY_RESTORE, []],
            [DocumentBatch::FIELD, ['document_type_id' => $this->invoice->id, 'key' => 'note', 'value' => 'hromadně']],
        ] as [$action, $value]) {
            $this->assertSame(['action' => $action, 'value' => $value], $rules->stored($row($action, $value))->subject(), "The stored $action is the subject the fingerprint covered.");
        }
        $field = $row(DocumentBatch::FIELD, ['document_type_id' => $this->invoice->id, 'key' => 'note', 'value' => null]);
        $this->assertSame([1, null, false], [$rules->stored($field)->field()->version, $rules->stored($field)->fieldValue(), $rules->stored($field)->isUndo()]);

        $this->invoice->replaceFields([['key' => 'code', 'name' => 'Kód', 'data_type' => 'text', 'required' => true, 'options' => null]]);
        $this->assertSame([2, 1], [$this->invoice->refresh()->version, app(DocumentBatchRules::class)->stored($field)->field()->version], 'A newer version dropped the field: the newest version that has it.');
        $this->invoice->replaceFields([['key' => 'code', 'name' => 'Kód', 'data_type' => 'text', 'required' => true, 'options' => null], ['key' => 'note', 'name' => 'Poznámka', 'data_type' => 'date', 'required' => false, 'options' => null]]);
        $this->assertSame([3, 'date'], [app(DocumentBatchRules::class)->stored($field)->field()->version, app(DocumentBatchRules::class)->stored($field)->field()->data_type->value], 'The field of the current version.');

        $this->assertThrows(fn () => app(DocumentBatchRules::class)->stored($row(DocumentBatch::FIELD, ['document_type_id' => $this->invoice->id, 'key' => 'missing', 'value' => 'x'])), LogicException::class, 'No version of the type has the field missing.');
        $undo = app(DocumentBatchRules::class)->stored($row(DocumentBatch::FIELD, [], $field));
        $this->assertSame([true, null, ['action' => 'field', 'value' => ['document_type_id' => $this->invoice->id, 'key' => 'note', 'value' => null]], 3], [$undo->isUndo(), $undo->expected(), $undo->subject(), $undo->field()->version], 'An undo is the action of the change it undoes as an undo (T12); each document takes its own value from its item.');
        $back = $undo->backTo('stará', 'hromadně');
        $this->assertSame([true, 'stará', 'hromadně', 'note'], [$back->isUndo(), $back->fieldValue(), $back->expected(), $back->field()->key]);
    }

    public function test_a_change_of_a_field_waiting_while_its_type_drops_the_field_still_changes_the_documents_of_the_version_that_has_it(): void
    {
        $this->queue = Queue::fake();
        config(['contexico.document_batches.sync_max' => 1]);
        $documents = $this->drafts(2);
        $this->startBatch($this->author, ['mode' => 'ids', 'ids' => [$documents[0]->id, $documents[1]->id]], DocumentBatch::FIELD, ['document_type_id' => $this->invoice->id, 'key' => 'note', 'value' => 'hromadně'])->assertStatus(202);
        $this->invoice->replaceFields([['key' => 'code', 'name' => 'Kód', 'data_type' => 'text', 'required' => true, 'options' => null]]);

        $this->assertTrue($this->runPart());

        $this->assertSame([['code' => 'K1', 'note' => 'hromadně'], ['code' => 'K2', 'note' => 'hromadně']], array_map(fn (Document $document) => $document->fresh()?->metadata, $documents));
        $this->assertSame(DocumentBatch::DONE, DocumentBatch::query()->sole()->status);
    }

    public function test_the_wait_for_a_lock_is_short_while_documents_are_processed_and_put_back_afterwards(): void
    {
        $this->queue = Queue::fake();
        Exceptions::fake();
        config(['contexico.document_batches.lock_wait_seconds' => 4]);
        $documents = $this->drafts(4);
        $first = $this->leftBatch($this->author, [$documents[0]]);
        $first->forceFill(['value' => ['department_id' => $this->sales->id]])->save();
        $waits = [];
        DB::listen(function (QueryExecuted $query) use (&$waits) {
            if (str_starts_with($query->sql, 'select * from `documents` where `documents`.`id` = ? limit 1 for update')) {
                $waits[] = (int) DB::selectOne('select @@session.innodb_lock_wait_timeout as seconds')->seconds;
            }
        });
        DB::statement('set session innodb_lock_wait_timeout = 7');

        $this->assertTrue(app(DocumentBatchProcessor::class)->process($first, app(DocumentBatchRules::class)->stored($first)));
        $this->assertNotSame([], $waits);
        $this->assertSame([[4], 7], [array_values(array_unique($waits)), (int) DB::selectOne('select @@session.innodb_lock_wait_timeout as seconds')->seconds], 'Short while a document is locked, as before afterwards.');

        $first->forceFill(['status' => DocumentBatch::DONE])->save();
        $second = $this->leftBatch($this->author, [$documents[1], $documents[2], $documents[3]]);
        $second->forceFill(['value' => ['department_id' => $this->sales->id]])->save();
        self::failSaving([$documents[1], $documents[2], $documents[3]], fn () => new RuntimeException('The database is gone.'));
        $this->assertThrows(fn () => app(DocumentBatchProcessor::class)->process($second, app(DocumentBatchRules::class)->stored($second)), RuntimeException::class);
        $this->assertSame(7, (int) DB::selectOne('select @@session.innodb_lock_wait_timeout as seconds')->seconds, 'Put back also when the run ends with an exception.');
        DB::statement('set session innodb_lock_wait_timeout = 50');
    }
}
