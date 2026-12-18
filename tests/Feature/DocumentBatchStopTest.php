<?php

namespace Tests\Feature;

use App\Audit\AuditLog;
use App\Documents\DocumentBatchProcessor;
use App\Documents\DocumentBatchRules;
use App\Jobs\ApplyDocumentBatch;
use App\Models\AuditEvent;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentBatch;
use App\Models\DocumentBatchItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsDocumentBatches;
use Tests\TestCase;

/**
 * Milestone 31, part C (T11, refinement 11, T15): the stop of a queued or running bulk change over the API, by its
 * author or an administrator (anyone else gets 404, never 403). The documents already changed stay changed, every
 * pending one is skipped as stopped, the counts come from the items and the event document_batch.stopped names who
 * stopped it with the address of the stop. A part of a stopped change does nothing; a change no longer queued or
 * running answers 409 not_active. A stopped undo frees the change it undoes for another undo.
 */
class DocumentBatchStopTest extends TestCase
{
    use BuildsDocumentBatches, RefreshDatabase;

    private User $author;

    private User $admin;

    private Department $finance;

    private Department $sales;

    /**
     * The faked queue of the test.
     */
    private QueueFake $queue;

    /**
     * The author, an administrator and two departments; the queue is faked.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->queue = Queue::fake();
        $this->author = User::factory()->create(['name' => 'Autorka Jana']);
        $this->admin = User::factory()->admin()->create(['name' => 'Správce Karel']);
        $this->finance = Department::factory()->create(['name' => 'Účtárna']);
        $this->sales = Department::factory()->create(['name' => 'Obchod']);
    }

    /**
     * Drafts of the author in Účtárna.
     *
     * @return list<Document>
     */
    private function drafts(int $count): array
    {
        return array_values(Document::factory()->ownedBy($this->author)->count($count)->create(['department_id' => $this->finance->id])->all());
    }

    /**
     * The change of the department of the documents to Obchod, queued by the author (above a small change).
     *
     * @param  list<Document>  $documents
     */
    private function queuedChange(array $documents): DocumentBatch
    {
        config(['contexico.document_batches.sync_max' => 1]);
        $this->startBatch($this->author, ['mode' => 'ids', 'ids' => array_map(fn (Document $document) => $document->id, $documents)], DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id])->assertStatus(202);

        return DocumentBatch::query()->latest('id')->firstOrFail();
    }

    /**
     * Runs every part the queue holds, as the worker would.
     */
    private function runQueue(int $from = 0): void
    {
        foreach ($this->queue->pushed(ApplyDocumentBatch::class)->values()->slice($from) as $job) {
            $this->assertInstanceOf(ApplyDocumentBatch::class, $job);
            $job->handle(app(DocumentBatchProcessor::class), app(DocumentBatchRules::class));
        }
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

    public function test_a_waiting_change_is_stopped_by_its_author_and_its_part_then_does_nothing(): void
    {
        $documents = $this->drafts(3);
        $batch = $this->queuedChange($documents);

        $answer = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.44'])->postJson('/api/document-batches/'.$batch->id.'/stop')->assertOk();

        $this->assertSame(['stopped', 3, 3, ['changed' => 0, 'unchanged' => 0, 'skipped' => ['stopped' => 3]], false, false, false], [
            $answer->json('data.status'), $answer->json('data.total'), $answer->json('data.processed'), $answer->json('data.counts'), $answer->json('data.waiting'), $answer->json('data.can_stop'), $answer->json('data.can_undo'),
        ], 'Nothing changed: nothing to undo.');
        $this->assertSame(['skipped:stopped', 'skipped:stopped', 'skipped:stopped'], self::outcomes($batch));
        $stopped = $batch->fresh();
        $this->assertSame([DocumentBatch::STOPPED, $this->author->id, null, ['changed' => 0, 'unchanged' => 0, 'skipped' => ['stopped' => 3]]], [$stopped?->status, $stopped?->stopped_by, $stopped?->error, $stopped?->counts]);
        $this->assertNotNull($stopped?->finished_at);
        $event = AuditEvent::query()->where('event', 'document_batch.stopped')->sole();
        $this->assertSame([AuditLog::SUBJECT_DOCUMENT_BATCH, $batch->id, $this->author->id, '203.0.113.44'], [$event->subject_type, (int) $event->subject_id, (int) $event->actor_id, $event->ip_address], 'The event names who stopped the change, from the address of the stop.');
        $this->assertSame(['batch_id' => $batch->id, 'action' => 'department', 'total' => 3, 'changed' => 0, 'unchanged' => 0, 'skipped' => 3, 'skipped_by_reason' => ['stopped' => 3], 'undo_of' => null, 'error' => null], $event->context);

        $this->runQueue();

        $this->assertSame(['skipped:stopped', 'skipped:stopped', 'skipped:stopped'], self::outcomes($batch), 'The part of a stopped change does nothing.');
        $this->assertSame([$this->finance->id, $this->finance->id, $this->finance->id], array_map(fn (Document $document) => (int) $document->fresh()?->department_id, $documents));
        $this->assertSame(1, $this->queue->pushed(ApplyDocumentBatch::class)->count(), 'No successor.');
        $this->assertSame(1, AuditEvent::query()->count(), 'Only the event of the stop.');
    }

    public function test_a_running_change_stopped_by_an_administrator_keeps_the_documents_it_changed(): void
    {
        config(['contexico.document_batches.part_size' => 1]);
        $documents = $this->drafts(3);
        $batch = $this->queuedChange($documents);
        $this->runQueue();
        $this->assertSame(['changed', 'pending', 'pending'], self::outcomes($batch));
        Sanctum::actingAs($this->admin);

        $answer = $this->postJson('/api/document-batches/'.$batch->id.'/stop')->assertOk();

        $this->assertSame(['stopped', 3, ['changed' => 1, 'unchanged' => 0, 'skipped' => ['stopped' => 2]], true], [$answer->json('data.status'), $answer->json('data.processed'), $answer->json('data.counts'), $answer->json('data.can_undo')], 'The changed document can be undone.');
        $this->assertSame(['changed', 'skipped:stopped', 'skipped:stopped'], self::outcomes($batch));
        $this->assertSame($this->admin->id, $batch->fresh()?->stopped_by);
        $this->assertSame([$this->sales->id, $this->finance->id, $this->finance->id], array_map(fn (Document $document) => (int) $document->fresh()?->department_id, $documents));
        $event = AuditEvent::query()->where('event', 'document_batch.stopped')->sole();
        $this->assertSame([$this->admin->id, 1, ['stopped' => 2]], [(int) $event->actor_id, $event->context['changed'] ?? null, $event->context['skipped_by_reason'] ?? null]);
        $row = collect((array) $this->getJson('/api/audit?event=document_batch.')->assertOk()->json('data'))->sole();
        $this->assertSame('Správce Karel – zastavení hromadné změny (Oddělení): změněno 1, beze změny 0, přeskočeno 2 z 3', $row['sentence']);

        $this->runQueue(1);
        $this->assertSame(['changed', 'skipped:stopped', 'skipped:stopped'], self::outcomes($batch), 'The successor of the part does nothing for a stopped change.');
        $this->assertSame(2, $this->queue->pushed(ApplyDocumentBatch::class)->count());
    }

    public function test_only_the_author_or_an_administrator_stops_a_change_and_only_while_it_is_queued_or_running(): void
    {
        $batch = $this->queuedChange($this->drafts(2));
        $other = User::factory()->create();

        Sanctum::actingAs($other);
        $this->postJson('/api/document-batches/'.$batch->id.'/stop')->assertNotFound();
        $this->postJson('/api/document-batches/999999/stop')->assertNotFound();
        $this->assertSame(DocumentBatch::QUEUED, $batch->fresh()?->status, 'Someone else does not even learn that the change exists.');

        Sanctum::actingAs($this->author);
        $this->postJson('/api/document-batches/'.$batch->id.'/stop')->assertOk();
        $this->postJson('/api/document-batches/'.$batch->id.'/stop')->assertStatus(409)
            ->assertExactJson(['message' => 'Změna už neběží.', 'error' => ['code' => 'not_active', 'message' => 'Změna už neběží.']]);
        $this->author->forceFill(['locale' => 'en'])->save();
        $this->postJson('/api/document-batches/'.$batch->id.'/stop')->assertStatus(409)->assertJsonPath('error.message', 'The change is no longer running.');
        foreach ([DocumentBatch::DONE, DocumentBatch::FAILED] as $status) {
            $batch->forceFill(['status' => $status])->save();
            $this->postJson('/api/document-batches/'.$batch->id.'/stop')->assertStatus(409)->assertJsonPath('error.code', 'not_active');
            $this->assertSame($status, $batch->fresh()?->status);
        }
        $this->assertSame(1, AuditEvent::query()->where('event', 'document_batch.stopped')->count());

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/document-batches/'.$batch->id.'/stop')->assertUnauthorized();
    }

    public function test_a_stopped_undo_frees_the_change_it_undoes_for_another_undo(): void
    {
        $original = $this->leftBatch($this->author, $this->drafts(2), DocumentBatch::DONE, processed: 2);
        $undo = $this->leftBatch($this->author, $this->drafts(2), DocumentBatch::RUNNING, processed: 1);
        $undo->forceFill(['undo_of' => $original->id, 'active_undo_of' => $original->id])->save();
        Sanctum::actingAs($this->author);
        $this->getJson('/api/document-batches/'.$original->id)->assertOk()->assertJsonPath('data.can_undo', false)->assertJsonPath('data.undone_by', $undo->id);

        $this->postJson('/api/document-batches/'.$undo->id.'/stop')->assertOk()->assertJsonPath('data.status', 'stopped')->assertJsonPath('data.undo_of', $original->id);

        $this->assertSame([null, $original->id], [$undo->fresh()?->active_undo_of, $undo->fresh()?->undo_of]);
        $this->getJson('/api/document-batches/'.$original->id)->assertOk()->assertJsonPath('data.can_undo', true)->assertJsonPath('data.undone_by', null);
        $this->assertSame($original->id, AuditEvent::query()->where('event', 'document_batch.stopped')->sole()->context['undo_of'] ?? null);
    }
}
