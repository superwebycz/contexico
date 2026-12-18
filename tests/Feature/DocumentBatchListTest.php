<?php

namespace Tests\Feature;

use App\Documents\DocumentBatchPresenter;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentBatch;
use App\Models\DocumentBatchItem;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsCounterparties;
use Tests\Concerns\BuildsDocumentBatches;
use Tests\TestCase;

/**
 * Milestone 31, part C (T10, refinements 12 and 16): the overview lists the last twenty changes of the reader, the
 * newest first (an administrator sees every change, with its author), each as the detail without the samples and
 * without whether the worker runs, next to the active change of the installation and the limit. The skipped documents
 * of a change come page by page, twenty-five a page in the order of the processing, with their name and reason only
 * when the reader lists them today; the others are only counted as not_found. Someone else's change is 404. The
 * overview reads the undos of all its rows with one query, the detail with one.
 */
class DocumentBatchListTest extends TestCase
{
    use BuildsCounterparties, BuildsDocumentBatches, RefreshDatabase;

    private User $author;

    private User $other;

    private User $admin;

    private Department $finance;

    private DocumentType $invoice;

    /**
     * The author (who lists only Faktura M31), a colleague, an administrator and Účtárna; the queue is faked.
     */
    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->invoice = DocumentType::factory()->create(['name' => 'Faktura M31']);
        $this->author = $this->userOfTypes($this->invoice);
        $this->author->forceFill(['name' => 'Autorka Jana'])->save();
        $this->other = User::factory()->create(['name' => 'Kolega Petr']);
        $this->admin = User::factory()->admin()->create(['name' => 'Správce Karel']);
        $this->finance = Department::factory()->create(['name' => 'Účtárna']);
    }

    /**
     * A done change of the department of the user with the counts, as the end leaves it.
     *
     * @param  array{changed: int, unchanged: int, skipped: array<string, int>}  $counts
     */
    private function done(User $user, array $counts = ['changed' => 1, 'unchanged' => 0, 'skipped' => []]): DocumentBatch
    {
        $batch = new DocumentBatch;
        $batch->forceFill(['user_id' => $user->id, 'action' => DocumentBatch::DEPARTMENT, 'value' => ['department_id' => $this->finance->id], 'selection' => DocumentBatch::SELECTION_IDS,
            'status' => DocumentBatch::DONE, 'total' => DocumentBatch::processed($counts), 'counts' => $counts, 'finished_at' => now()])->save();

        return $batch;
    }

    /**
     * An undo of the change by its author in the state, holding the change (active_undo_of) while queued, running or
     * done, as the start and the end leave it.
     */
    private function undoOf(DocumentBatch $original, string $status): DocumentBatch
    {
        $undo = new DocumentBatch;
        $undo->forceFill(['user_id' => $original->user_id, 'action' => $original->action, 'value' => [], 'selection' => DocumentBatch::SELECTION_IDS, 'undo_of' => $original->id,
            'active_undo_of' => in_array($status, [DocumentBatch::QUEUED, DocumentBatch::RUNNING, DocumentBatch::DONE], true) ? $original->id : null,
            'status' => $status, 'total' => 1, 'counts' => $status === DocumentBatch::RUNNING ? null : ['changed' => 1, 'unchanged' => 0, 'skipped' => []]])->save();

        return $undo;
    }

    public function test_the_overview_lists_the_last_twenty_changes_of_the_reader_and_every_change_for_an_administrator(): void
    {
        $own = array_map(fn () => $this->done($this->author), range(1, DocumentBatchPresenter::RECENT + 1));
        $foreign = $this->done($this->other);
        $documents = [Document::factory()->ownedBy($this->author)->create(['document_type_id' => $this->invoice->id]), Document::factory()->ownedBy($this->author)->create(['document_type_id' => $this->invoice->id])];
        $running = $this->leftBatch($this->author, $documents, processed: 1);
        Sanctum::actingAs($this->author);

        $answer = $this->getJson('/api/document-batches')->assertOk();

        $this->assertSame([$running->id, ...array_map(fn (DocumentBatch $batch) => $batch->id, array_slice(array_reverse($own), 0, DocumentBatchPresenter::RECENT - 1))], $answer->json('data.*.id'), 'The newest twenty of the author, without the change of a colleague.');
        $answer->assertJsonPath('data.0', [
            'id' => $running->id, 'action' => 'department', 'summary' => 'Oddělení → '.$documents[0]->department?->name, 'status' => 'running', 'total' => 2, 'processed' => 1,
            'counts' => ['changed' => 1, 'unchanged' => 0, 'skipped' => []], 'waiting' => false, 'can_stop' => true, 'can_undo' => false, 'undo_of' => null, 'undone_by' => null,
            'user' => ['id' => $this->author->id, 'name' => 'Autorka Jana'], 'created_at' => $running->created_at?->toJSON(), 'finished_at' => null,
        ]);
        $answer->assertJsonPath('data.1.can_undo', true)->assertJsonPath('data.1.can_stop', false)->assertJsonPath('active', ['status' => 'running', 'processed' => 1, 'total' => 2])->assertJsonPath('meta', ['limit' => 500, 'sync_max' => 50]);
        $this->assertStringNotContainsString('skipped_samples', (string) $answer->getContent());
        $this->assertStringNotContainsString('Kolega Petr', (string) $answer->getContent());

        Sanctum::actingAs($this->admin);
        $rows = collect((array) $this->getJson('/api/document-batches')->assertOk()->json('data'));
        $this->assertSame([$running->id, $foreign->id], $rows->take(2)->pluck('id')->all(), 'An administrator sees every change, the newest first.');
        $this->assertSame([DocumentBatchPresenter::RECENT, 'Kolega Petr', true, true], [$rows->count(), $rows[1]['user']['name'] ?? null, $rows[0]['can_stop'], $rows[1]['can_undo']]);

        Sanctum::actingAs($this->other);
        $this->assertSame([$foreign->id], array_column((array) $this->getJson('/api/document-batches')->assertOk()->json('data'), 'id'));
    }

    public function test_the_overview_and_the_detail_read_the_undos_of_their_changes_with_one_query(): void
    {
        $changes = array_map(fn () => $this->done($this->author), range(1, 4));
        $undone = $this->undoOf($changes[1], DocumentBatch::DONE);
        $running = $this->undoOf($changes[2], DocumentBatch::RUNNING);
        $this->undoOf($changes[3], DocumentBatch::STOPPED);
        $reads = 0;
        DB::listen(function (QueryExecuted $query) use (&$reads) {
            $reads += str_contains($query->sql, 'active_undo_of') ? 1 : 0;
        });
        Sanctum::actingAs($this->author);

        $rows = collect((array) $this->getJson('/api/document-batches')->assertOk()->json('data'))->keyBy('id');

        $this->assertSame(1, $reads, 'One query for the undos of every row, not two a row.');
        $this->assertSame([[true, null], [false, $undone->id], [false, $running->id], [true, null], [false, null]], array_map(
            fn (DocumentBatch $batch) => [data_get($rows, $batch->id.'.can_undo', 'missing'), data_get($rows, $batch->id.'.undone_by', 'missing')], [...$changes, $undone]));
        foreach ([[$changes[0], true, null], [$changes[1], false, $undone->id]] as [$batch, $canUndo, $undoneBy]) {
            $reads = 0;
            $this->getJson('/api/document-batches/'.$batch->id)->assertOk()->assertJsonPath('data.can_undo', $canUndo)->assertJsonPath('data.undone_by', $undoneBy);
            $this->assertSame(1, $reads, 'The detail reads the undo of its change once.');
        }

        $loaded = $changes[0]->load('activeUndo');
        $late = $this->undoOf($changes[0], DocumentBatch::QUEUED);
        $this->assertSame([null, $late->id, false], [$loaded->activeUndoId(), $loaded->refresh()->activeUndoId(), $loaded->undoableBy($this->author)], 'refresh(), as the start of an undo calls it under its lock, reads a loaded undo again.');
    }

    public function test_the_skipped_documents_of_a_change_come_page_by_page_and_are_named_only_when_listed_today(): void
    {
        $contract = DocumentType::factory()->create(['name' => 'Smlouva']);
        $documents = [];
        foreach (range(1, 30) as $i) {
            $documents[] = Document::factory()->ownedBy($this->author)->create(['document_type_id' => in_array($i, [3, 17, 29], true) ? $contract->id : $this->invoice->id, 'name' => 'Doklad '.$i]);
        }
        $changed = Document::factory()->ownedBy($this->author)->create(['document_type_id' => $this->invoice->id, 'name' => 'Změněný']);
        $batch = $this->leftBatch($this->author, [...$documents, $changed], DocumentBatch::DONE);
        $reasons = ['state', 'forbidden', 'other_field_invalid'];
        foreach ($documents as $index => $document) {
            DocumentBatchItem::query()->where('document_batch_id', $batch->id)->where('document_id', $document->id)->update(['outcome' => DocumentBatchItem::SKIPPED, 'reason' => $reasons[$index % 3]]);
        }
        DocumentBatchItem::query()->where('document_batch_id', $batch->id)->where('document_id', $changed->id)->update(['outcome' => DocumentBatchItem::CHANGED]);
        $listed = array_values(array_filter($documents, fn (Document $document) => $document->document_type_id === $this->invoice->id));
        $row = fn (Document $document) => ['id' => $document->id, 'name' => $document->name, 'reason' => $reasons[array_search($document, $documents, true) % 3]];
        Sanctum::actingAs($this->author);

        $first = $this->getJson('/api/document-batches/'.$batch->id.'/items?outcome=skipped')->assertOk();
        $first->assertExactJson(['data' => array_map($row, array_slice($listed, 0, DocumentBatchPresenter::ITEMS_PER_PAGE)), 'meta' => ['current_page' => 1, 'last_page' => 2, 'per_page' => 25, 'total' => 27, 'not_found' => 3]]);
        $this->getJson('/api/document-batches/'.$batch->id.'/items?outcome=skipped&page=2')->assertOk()
            ->assertExactJson(['data' => array_map($row, array_slice($listed, DocumentBatchPresenter::ITEMS_PER_PAGE)), 'meta' => ['current_page' => 2, 'last_page' => 2, 'per_page' => 25, 'total' => 27, 'not_found' => 3]]);
        $this->getJson('/api/document-batches/'.$batch->id.'/items?outcome=skipped&page=3')->assertOk()->assertJsonPath('data', [])->assertJsonPath('meta.not_found', 3);
        $this->getJson('/api/document-batches/'.$batch->id.'/items?outcome=skipped&page='.PHP_INT_MAX)->assertOk()->assertJsonPath('data', []);
        foreach ([$first, $this->getJson('/api/document-batches/'.$batch->id.'/items?outcome=skipped&page=2')] as $page) {
            foreach (['Doklad 3"', 'Doklad 17', 'Doklad 29', 'Změněný', 'previous_value'] as $hidden) {
                $this->assertStringNotContainsString($hidden, (string) $page->getContent(), 'Neither a document the reader no longer lists nor a changed one nor a value is named.');
            }
        }

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/document-batches/'.$batch->id.'/items?outcome=skipped&page=2')->assertOk()->assertJsonCount(5, 'data')->assertJsonPath('meta.total', 30)->assertJsonPath('meta.not_found', 0)->assertJsonPath('data.0.name', 'Doklad 26');
    }

    public function test_the_page_of_skipped_documents_refuses_another_outcome_and_someone_else_gets_404(): void
    {
        $batch = $this->leftBatch($this->author, [Document::factory()->ownedBy($this->author)->create(['document_type_id' => $this->invoice->id])], DocumentBatch::DONE);
        Sanctum::actingAs($this->author);

        $this->getJson('/api/document-batches/'.$batch->id.'/items')->assertUnprocessable()->assertJsonPath('errors.outcome.0', 'Pole výsledek dokladů je povinné.');
        $this->getJson('/api/document-batches/'.$batch->id.'/items?outcome=changed')->assertUnprocessable()->assertJsonValidationErrors(['outcome']);
        $this->getJson('/api/document-batches/'.$batch->id.'/items?outcome=skipped&page=0')->assertUnprocessable()->assertJsonValidationErrors(['page']);
        $this->getJson('/api/document-batches/'.$batch->id.'/items?outcome=skipped&page=x')->assertUnprocessable()->assertJsonValidationErrors(['page']);
        $this->getJson('/api/document-batches/'.$batch->id.'/items?outcome=skipped')->assertOk()->assertExactJson(['data' => [], 'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 25, 'total' => 0, 'not_found' => 0]]);

        Sanctum::actingAs($this->other);
        $this->getJson('/api/document-batches/'.$batch->id.'/items?outcome=skipped')->assertNotFound();
        $this->getJson('/api/document-batches/999999/items?outcome=skipped')->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/document-batches/'.$batch->id.'/items?outcome=skipped')->assertUnauthorized();
    }
}
