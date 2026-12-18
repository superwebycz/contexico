<?php

namespace Tests\Feature;

use App\Audit\AuditLog;
use App\Documents\BatchActor;
use App\Documents\DocumentBatchPresenter;
use App\Documents\DocumentBatchSettings;
use App\Enums\AuditEventType;
use App\Models\AuditEvent;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentBatch;
use App\Models\DocumentBatchItem;
use App\Models\DocumentType;
use App\Models\User;
use App\System\Heartbeat;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsCounterparties;
use Tests\Concerns\BuildsDocumentBatches;
use Tests\TestCase;

/**
 * Milestone 31, part B (T10, T15, refinement 10): what the API says about a bulk change. The detail is for its author
 * and the administrators only; anyone else gets 404, never 403. It tells the progress, the counts, whether it waits and
 * whether the worker runs, whether the reader may stop or undo it, a text of the action and its value, and the skipped
 * documents named only when the reader lists them today; never a value before or written. The overview gives every
 * signed-in user the limit and the size of a small change and the active change of the installation only as its state
 * and progress. The one event of a change is for administrators, with its counts in the sentence; every row of the
 * audit tells the change it belongs to, from the context of its event.
 */
class DocumentBatchDetailTest extends TestCase
{
    use BuildsCounterparties, BuildsDocumentBatches, RefreshDatabase;

    private User $author;

    private User $other;

    private User $admin;

    private Department $finance;

    private Department $sales;

    private DocumentType $invoice;

    /**
     * The author, a colleague, an administrator, two departments and Faktura M31 with a field of every kind the summary shows.
     */
    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->author = User::factory()->create(['name' => 'Autorka Jana']);
        $this->other = User::factory()->create(['name' => 'Kolega Petr']);
        $this->admin = User::factory()->admin()->create(['name' => 'Správce Karel']);
        $this->finance = Department::factory()->create(['name' => 'Účtárna']);
        $this->sales = Department::factory()->create(['name' => 'Obchod']);
        $this->invoice = DocumentType::factory()->create(['name' => 'Faktura M31', 'counterparties' => true]);
        $this->invoice->defineFields([
            ['key' => 'code', 'name' => 'Kód', 'data_type' => 'text', 'required' => false, 'options' => null],
            ['key' => 'total', 'name' => 'Celkem', 'data_type' => 'amount', 'required' => false, 'options' => null],
            ['key' => 'cost', 'name' => 'Nákladové oddělení', 'data_type' => 'department_ref', 'required' => false, 'options' => null],
            ['key' => 'approver', 'name' => 'Schvalovatel', 'data_type' => 'user_ref', 'required' => false, 'options' => null],
        ]);
    }

    /**
     * A document of Faktura M31 in Účtárna of the owner (the author) in the state.
     */
    private function document(string $name, ?User $owner = null, string $status = 'draft'): Document
    {
        $document = Document::factory()->ownedBy($owner ?? $this->author)->create(['document_type_id' => $this->invoice->id, 'type_version' => $this->invoice->version, 'department_id' => $this->finance->id, 'name' => $name, 'metadata' => []]);
        $document->forceFill(['status' => $status])->save();

        return $document;
    }

    /**
     * A finished change of the author: two documents changed to Obchod, one skipped as someone else's.
     */
    private function finished(): DocumentBatch
    {
        $documents = [$this->document('První'), $this->document('Cizí', $this->other), $this->document('Druhý')];
        $this->startBatch($this->author, ['mode' => 'ids', 'ids' => array_map(fn (Document $document) => $document->id, $documents)], DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id])->assertOk();

        return DocumentBatch::query()->latest('id')->firstOrFail();
    }

    /**
     * A change row with the action and value, done, for the texts of the summary.
     *
     * @param  array<string, mixed>  $value
     */
    private function row(string $action, array $value, ?DocumentBatch $undoes = null): DocumentBatch
    {
        $batch = new DocumentBatch;
        $batch->forceFill(['user_id' => $this->author->id, 'action' => $action, 'value' => $value, 'selection' => DocumentBatch::SELECTION_IDS, 'status' => DocumentBatch::DONE, 'total' => 0, 'undo_of' => $undoes?->id])->save();

        return $batch;
    }

    public function test_the_author_and_an_administrator_see_a_change_and_anyone_else_gets_404(): void
    {
        $batch = $this->finished();

        Sanctum::actingAs($this->author);
        $this->getJson('/api/document-batches/'.$batch->id)->assertOk()->assertJsonPath('data.id', $batch->id)->assertJsonPath('data.user', ['id' => $this->author->id, 'name' => 'Autorka Jana']);
        Sanctum::actingAs($this->admin);
        $this->getJson('/api/document-batches/'.$batch->id)->assertOk()->assertJsonPath('data.can_undo', true)->assertJsonPath('data.user.name', 'Autorka Jana');
        Sanctum::actingAs($this->other);
        $this->getJson('/api/document-batches/'.$batch->id)->assertNotFound();
        $this->getJson('/api/document-batches/999999')->assertNotFound();
        $this->getJson('/api/document-batches/abc')->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/document-batches/'.$batch->id)->assertUnauthorized();
    }

    public function test_the_detail_of_a_running_or_a_queued_change_tells_its_progress(): void
    {
        $documents = [$this->document('A'), $this->document('B'), $this->document('C')];
        $running = $this->leftBatch($this->author, $documents, processed: 1);
        Sanctum::actingAs($this->author);

        $this->getJson('/api/document-batches/'.$running->id)->assertOk()->assertExactJson(['data' => [
            'id' => $running->id, 'action' => 'department', 'summary' => 'Oddělení → Účtárna', 'status' => 'running', 'total' => 3, 'processed' => 1,
            'counts' => ['changed' => 1, 'unchanged' => 0, 'skipped' => []], 'waiting' => false, 'worker_ok' => false, 'can_stop' => true, 'can_undo' => false,
            'undo_of' => null, 'undone_by' => null, 'user' => ['id' => $this->author->id, 'name' => 'Autorka Jana'], 'created_at' => $running->created_at?->toJSON(), 'finished_at' => null, 'skipped_samples' => [],
        ]]);

        $running->forceFill(['status' => DocumentBatch::QUEUED])->save();
        DocumentBatchItem::query()->update(['outcome' => DocumentBatchItem::PENDING]);
        app(Heartbeat::class)->stamp(Heartbeat::QUEUE);
        $this->getJson('/api/document-batches/'.$running->id)->assertOk()->assertJsonPath('data.waiting', true)->assertJsonPath('data.processed', 0)->assertJsonPath('data.worker_ok', true)->assertJsonPath('data.can_stop', true);
    }

    public function test_a_change_may_be_undone_once_it_is_over_changed_something_and_has_no_active_undo(): void
    {
        $batch = $this->finished();
        Sanctum::actingAs($this->author);
        $detail = fn (DocumentBatch $batch) => $this->getJson('/api/document-batches/'.$batch->id)->assertOk();

        $detail($batch)->assertJsonPath('data.can_undo', true)->assertJsonPath('data.can_stop', false);
        foreach ([DocumentBatch::STOPPED, DocumentBatch::FAILED] as $status) {
            $batch->forceFill(['status' => $status])->save();
            $detail($batch)->assertJsonPath('data.can_undo', true);
        }
        $undo = $this->row(DocumentBatch::DEPARTMENT, [], $batch);
        $undo->forceFill(['active_undo_of' => $batch->id])->save();
        $detail($batch)->assertJsonPath('data.can_undo', false)->assertJsonPath('data.undone_by', $undo->id);
        $detail($undo)->assertJsonPath('data.can_undo', false)->assertJsonPath('data.undo_of', $batch->id)->assertJsonPath('data.summary', 'Vrácení: Oddělení → Obchod');
        $undo->forceFill(['active_undo_of' => null, 'status' => DocumentBatch::STOPPED])->save();
        $detail($batch)->assertJsonPath('data.can_undo', true)->assertJsonPath('data.undone_by', null);

        $batch->forceFill(['counts' => ['changed' => 0, 'unchanged' => 3, 'skipped' => []]])->save();
        $detail($batch)->assertJsonPath('data.can_undo', false)->assertJsonPath('data.processed', 3)->assertJsonPath('data.counts', ['changed' => 0, 'unchanged' => 3, 'skipped' => []]);
    }

    public function test_the_skipped_documents_are_named_only_when_the_reader_lists_them_today(): void
    {
        $documents = [$this->document('Cizí 1', $this->other), $this->document('Schválený', status: 'approved'), $this->document('Cizí 2', $this->other), $this->document('Koncept')];
        $this->startBatch($this->author, ['mode' => 'ids', 'ids' => array_map(fn (Document $document) => $document->id, $documents)], DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id])
            ->assertOk()->assertJsonPath('data.skipped_samples', [
                ['id' => $documents[0]->id, 'name' => 'Cizí 1', 'reason' => 'forbidden'],
                ['id' => $documents[1]->id, 'name' => 'Schválený', 'reason' => 'state'],
                ['id' => $documents[2]->id, 'name' => 'Cizí 2', 'reason' => 'forbidden'],
            ]);
        $batch = DocumentBatch::query()->sole();
        config(['contexico.document_batches.samples' => 2]);
        $this->getJson('/api/document-batches/'.$batch->id)->assertOk()->assertJsonPath('data.skipped_samples.1.id', $documents[1]->id)->assertJsonCount(2, 'data.skipped_samples');

        $this->author->forceFill(['role_id' => $this->userOfTypes(DocumentType::factory()->create())->role_id])->save();
        $this->author->refresh();
        $hidden = $this->getJson('/api/document-batches/'.$batch->id)->assertOk()->assertJsonPath('data.skipped_samples', [])->assertJsonPath('data.counts.skipped', ['forbidden' => 2, 'state' => 1]);
        $this->assertStringNotContainsString('Cizí', (string) $hidden->getContent(), 'A document the reader no longer lists is not named.');
        Sanctum::actingAs($this->admin);
        $this->getJson('/api/document-batches/'.$batch->id)->assertOk()->assertJsonCount(2, 'data.skipped_samples');
        $this->assertStringNotContainsString('previous_value', (string) $this->getJson('/api/document-batches/'.$batch->id)->getContent());
    }

    public function test_the_summary_names_the_action_and_its_value_in_both_languages(): void
    {
        $this->ours();
        $presenter = app(DocumentBatchPresenter::class);
        $named = $this->counterpartyOn($this->document('S partnerem'), 'company 41862739');
        DB::table('counterparties')->where('id', $named)->update(['name' => 'Dodavatel s.r.o.']);
        $unnamed = $this->counterpartyOn($this->document('S jiným'), 'company 52714069');
        $field = fn (string $key, mixed $value) => $this->row(DocumentBatch::FIELD, ['document_type_id' => $this->invoice->id, 'key' => $key, 'value' => $value]);
        $rows = [
            [$this->row(DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id]), 'Oddělení → Obchod', 'Department → Obchod'],
            [$this->row(DocumentBatch::DEPARTMENT, ['department_id' => 999999]), 'Oddělení → odstraněný záznam', 'Department → deleted record'],
            [$field('code', 'FV-1'), 'Kód → FV-1', 'Kód → FV-1'],
            [$field('code', null), 'Kód → vymazat hodnotu', 'Kód → clear the value'],
            [$field('total', ['value' => 1250.5, 'currency' => 'EUR']), 'Celkem → 1250.5 EUR', 'Celkem → 1250.5 EUR'],
            [$field('cost', $this->finance->id), 'Nákladové oddělení → Účtárna', 'Nákladové oddělení → Účtárna'],
            [$field('cost', 999999), 'Nákladové oddělení → odstraněný záznam', 'Nákladové oddělení → deleted record'],
            [$field('approver', $this->other->id), 'Schvalovatel → Kolega Petr', 'Schvalovatel → Kolega Petr'],
            [$field('approver', 999999), 'Schvalovatel → odstraněný záznam', 'Schvalovatel → deleted record'],
            [$field('gone', ['x']), 'gone → ', 'gone → '],
            [$this->row(DocumentBatch::FIELD, ['document_type_id' => 999999, 'key' => 'code', 'value' => 7]), 'code → 7', 'code → 7'],
            [$this->row(DocumentBatch::COUNTERPARTY_SET, ['counterparty_id' => $named]), 'Obchodní partner → Dodavatel s.r.o.', 'Business partner → Dodavatel s.r.o.'],
            [$this->row(DocumentBatch::COUNTERPARTY_SET, ['counterparty_id' => $unnamed]), 'Obchodní partner → partner bez názvu', 'Business partner → partner without a name'],
            [$this->row(DocumentBatch::COUNTERPARTY_RESTORE, []), 'Obchodní partner → automaticky určení', 'Business partner → determined automatically'],
        ];
        $rows[] = [$this->row(DocumentBatch::DEPARTMENT, [], $rows[0][0]), 'Vrácení: Oddělení → Obchod', 'Undo: Department → Obchod'];

        foreach (['cs' => 1, 'en' => 2] as $locale => $column) {
            App::setLocale($locale);
            $this->assertSame(array_column($rows, $column), array_map(fn (array $row) => $presenter->summary($row[0], $this->author), $rows));
        }
        $this->assertSame('Business partner → partner without a name', $presenter->summary($rows[11][0], $this->userOfTypes(DocumentType::factory()->create())), 'A business partner the reader does not see is not named.');
    }

    public function test_the_overview_tells_every_user_the_limit_and_only_the_progress_of_the_active_change(): void
    {
        Sanctum::actingAs($this->author);
        $this->getJson('/api/document-batches')->assertOk()->assertExactJson(['data' => [], 'active' => null, 'meta' => ['limit' => 500, 'sync_max' => 50]]);
        $this->putJson('/api/admin/document-batches/settings', ['limit' => 10])->assertForbidden();

        app(DocumentBatchSettings::class)->setLimit(Request::create('/'), $this->admin, 10);
        $this->leftBatch($this->other, [$this->document('X', $this->other), $this->document('Y', $this->other), $this->document('Z', $this->other)], processed: 2);
        $this->getJson('/api/document-batches')->assertOk()->assertExactJson(['data' => [], 'active' => ['status' => 'running', 'processed' => 2, 'total' => 3], 'meta' => ['limit' => 10, 'sync_max' => 50]]);

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/document-batches')->assertUnauthorized();
    }

    public function test_the_event_of_the_change_is_for_administrators_and_every_row_tells_its_change(): void
    {
        $batch = $this->finished();
        $changed = (int) DocumentBatchItem::query()->where('outcome', 'changed')->orderBy('position')->value('document_id');

        Sanctum::actingAs($this->admin);
        $row = collect((array) $this->getJson('/api/audit')->assertOk()->json('data'))->firstWhere('event', 'document_batch.completed');
        $this->assertIsArray($row);
        $this->assertSame(['Autorka Jana – hromadná změna (Oddělení): změněno 2, beze změny 0, přeskočeno 1 z 3', ['id' => $batch->id, 'undo' => false], ['id' => $this->author->id, 'name' => 'Autorka Jana'], null], [$row['sentence'], $row['batch'], $row['actor'], $row['document']]);
        $this->admin->forceFill(['locale' => 'en'])->save();
        $this->assertSame('Autorka Jana – bulk change (Department): changed 2, unchanged 0, skipped 1 of 3', collect((array) $this->getJson('/api/audit?event=document_batch.')->assertOk()->json('data'))->sole()['sentence']);

        Sanctum::actingAs($this->author);
        $this->getJson('/api/audit')->assertForbidden();
        $activity = collect((array) $this->getJson('/api/activity')->assertOk()->json('data'));
        $this->assertSame([], $activity->where('event', 'document_batch.completed')->all(), 'Not even its author sees the event of the change.');
        $this->assertSame(['id' => $batch->id, 'undo' => false], $activity->firstWhere('event', 'document.updated')['batch'] ?? null);
        $history = $this->getJson('/api/documents/'.$changed.'/history')->assertOk()->json('data.0');
        $this->assertSame(['document.updated', ['id' => $batch->id, 'undo' => false]], [$history['event'], $history['batch']], 'The history of the document tells the change.');
    }

    public function test_the_label_of_the_change_comes_from_the_context_of_the_events_without_a_query_of_the_changes(): void
    {
        $batch = $this->finished();
        $changed = (int) DocumentBatchItem::query()->where('outcome', 'changed')->orderBy('position')->value('document_id');
        $event = (int) AuditEvent::query()->where('event', 'document_batch.completed')->value('id');
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            if (str_contains($query->sql, 'document_batch')) {
                $queries[] = $query->sql;
            }
        });

        Sanctum::actingAs($this->admin);
        $rows = [
            ...(array) $this->getJson('/api/audit')->assertOk()->json('data'),
            $this->getJson('/api/audit/'.$event)->assertOk()->json('data'),
            ...(array) $this->getJson('/api/documents/'.$changed.'/audit')->assertOk()->json('data'),
        ];
        Sanctum::actingAs($this->author);
        $rows = [...$rows, ...(array) $this->getJson('/api/activity')->assertOk()->json('data'), ...(array) $this->getJson('/api/documents/'.$changed.'/history')->assertOk()->json('data')];

        $labelled = array_filter($rows, fn (mixed $row) => is_array($row) && ($row['batch'] ?? null) === ['id' => $batch->id, 'undo' => false]);
        $this->assertGreaterThanOrEqual(6, count($labelled), 'The rows of the change and of its documents tell the change in the audit, its detail, the audit of a document, the activity and the history.');
        $this->assertSame([], $queries, 'The label is built from the context of each event only (T15): no query of the changes or their items, also not one per row.');
    }

    public function test_the_sentences_of_every_final_state_and_the_label_of_an_undo(): void
    {
        $audit = app(AuditLog::class);
        $request = BatchActor::request($this->author, null);
        $document = $this->document('Faktura');
        $batch = $this->row(DocumentBatch::FIELD, ['document_type_id' => $this->invoice->id, 'key' => 'code', 'value' => 'X']);
        $undo = $this->row(DocumentBatch::FIELD, [], $batch);
        $counts = ['total' => 9, 'changed' => 5, 'unchanged' => 1, 'skipped' => 3, 'skipped_by_reason' => ['state' => 3], 'error' => null];
        $audit->recordBatch($request, AuditEventType::DocumentBatchUndone, $undo, ['action' => 'field', ...$counts, 'undo_of' => $batch->id]);
        $audit->recordBatch($request, AuditEventType::DocumentBatchStopped, $batch, ['action' => 'counterparty_set', ...$counts, 'undo_of' => null]);
        $audit->recordBatch($request, AuditEventType::DocumentBatchFailed, $batch, ['action' => 'counterparty_restore', ...$counts, 'undo_of' => null]);
        $audit->recordBatch($request, AuditEventType::DocumentBatchCompleted, $batch, ['action' => 'unknown', ...$counts, 'undo_of' => null]);
        $audit->record($request, AuditEventType::DocumentUpdated, $document, ['changed' => ['metadata.code'], 'changes' => [], 'batch_id' => $undo->id, 'batch_undo_of' => $batch->id]);
        $audit->record($request, AuditEventType::DocumentUpdated, $document, ['changed' => ['metadata.code'], 'changes' => [], 'action' => 'department', 'total' => 1]);
        Sanctum::actingAs($this->admin);

        $rows = array_reverse((array) $this->getJson('/api/audit')->assertOk()->json('data'));
        $this->assertSame([
            ['Autorka Jana – vrácení hromadné změny (Hodnota pole): vráceno 5, beze změny 1, přeskočeno 3 z 9', ['id' => $undo->id, 'undo' => true]],
            ['Autorka Jana – zastavení hromadné změny (Nastavit partnera): změněno 5, beze změny 1, přeskočeno 3 z 9', ['id' => $batch->id, 'undo' => false]],
            ['Autorka Jana – hromadná změna (Vrátit automaticky určené partnery) selhala: změněno 5, beze změny 1, přeskočeno 3 z 9', ['id' => $batch->id, 'undo' => false]],
            ['Autorka Jana – hromadná změna (unknown): změněno 5, beze změny 1, přeskočeno 3 z 9', ['id' => $batch->id, 'undo' => false]],
            [__('dms.audit.events.document.updated', ['actor' => 'Autorka Jana', 'document' => 'Faktura']), ['id' => $undo->id, 'undo' => true]],
            [__('dms.audit.events.document.updated', ['actor' => 'Autorka Jana', 'document' => 'Faktura']), null],
        ], array_map(fn (array $row) => [$row['sentence'], $row['batch']], $rows));
        $this->assertSame(4, AuditEvent::query()->where('subject_type', AuditLog::SUBJECT_DOCUMENT_BATCH)->count());

        $this->admin->forceFill(['locale' => 'en'])->save();
        $this->assertSame([
            'Autorka Jana – undo of a bulk change (Field value): restored 5, unchanged 1, skipped 3 of 9',
            'Autorka Jana – bulk change stopped (Set business partner): changed 5, unchanged 1, skipped 3 of 9',
            'Autorka Jana – bulk change (Restore automatically determined partners) failed: changed 5, unchanged 1, skipped 3 of 9',
        ], array_slice(array_map(fn (array $row) => $row['sentence'], array_reverse((array) $this->getJson('/api/audit')->json('data'))), 0, 3));
    }
}
