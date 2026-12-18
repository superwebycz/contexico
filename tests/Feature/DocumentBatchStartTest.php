<?php

namespace Tests\Feature;

use App\Audit\AuditLog;
use App\Documents\DocumentBatches;
use App\Documents\DocumentBatchStarter;
use App\Enums\ModuleStatus;
use App\Jobs\ApplyDocumentBatch;
use App\Models\AuditEvent;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentBatch;
use App\Models\DocumentBatchItem;
use App\Models\DocumentCounterparty;
use App\Models\DocumentType;
use App\Models\Module;
use App\Models\User;
use App\Models\WebhookEvent;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsCounterparties;
use Tests\Concerns\BuildsDocumentBatches;
use Tests\TestCase;

/**
 * Milestone 31, part B (T4, T6, T7, T13, T15, H6): the start of a bulk change over the API and its processing in the
 * request. The selection is evaluated once, before the lock of the start, and its ids are exactly the items; the
 * start changes nothing when the selection or the action differ from the dry run (fingerprint and expected count).
 * One change at a time is kept by the state in the database under the lock of the start (the array store of the
 * locks in PHPUnit): an active change answers 409 batch_running with its progress (the author only for an
 * administrator), a start that does not get the lock answers 409 without the progress, a dead change fails as
 * interrupted with its event. Every document changes through the services of the detail in the name of the author with
 * batch_id in its audit, its item in the same transaction; the change ends with its one event. At most sync_max
 * documents run in the request (200); a larger change is written queued, its first part queued, and answers 202.
 */
class DocumentBatchStartTest extends TestCase
{
    use BuildsCounterparties, BuildsDocumentBatches, RefreshDatabase;

    private User $author;

    private User $other;

    private Department $finance;

    private Department $sales;

    private Department $closed;

    private DocumentType $invoice;

    /**
     * Three departments (one inactive) and Faktura M31 in two versions; the queue is faked.
     */
    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->author = User::factory()->create(['name' => 'Autorka Jana']);
        $this->other = User::factory()->create(['name' => 'Kolega Petr']);
        $this->finance = Department::factory()->create(['name' => 'Účtárna']);
        $this->sales = Department::factory()->create(['name' => 'Obchod']);
        $this->closed = Department::factory()->inactive()->create(['name' => 'Stará pobočka']);
        $this->invoice = DocumentType::factory()->create(['name' => 'Faktura M31', 'counterparties' => true]);
        $this->invoice->defineFields(self::fields(1));
        $this->invoice->replaceFields(self::fields(2));
        $this->invoice->refresh();
    }

    /**
     * The fields of Faktura M31: version 1 has the required text code and the text note; version 2 adds the date due
     * and the amount total.
     *
     * @return list<array{key: string, name: string, data_type: string, required: bool, options: list<string>|null}>
     */
    private static function fields(int $version): array
    {
        return [
            ['key' => 'code', 'name' => 'Kód', 'data_type' => 'text', 'required' => true, 'options' => null],
            ['key' => 'note', 'name' => 'Poznámka', 'data_type' => 'text', 'required' => false, 'options' => null],
            ...($version === 2 ? [
                ['key' => 'due', 'name' => 'Splatnost', 'data_type' => 'date', 'required' => false, 'options' => null],
                ['key' => 'total', 'name' => 'Celkem', 'data_type' => 'amount', 'required' => false, 'options' => null],
            ] : []),
        ];
    }

    /**
     * A document of Faktura M31 in the version, the state, the department and with the metadata as given.
     *
     * @param  array<string, mixed>  $metadata
     */
    private function document(string $name, array $metadata = ['code' => 'X'], int $version = 2, string $status = 'draft', ?User $owner = null, ?Department $department = null): Document
    {
        $document = Document::factory()->ownedBy($owner ?? $this->author)->create([
            'document_type_id' => $this->invoice->id, 'type_version' => $version, 'department_id' => ($department ?? $this->finance)->id, 'name' => $name, 'metadata' => $metadata,
        ]);
        $document->forceFill(['status' => $status])->save();

        return $document;
    }

    /**
     * @param  list<Document>  $documents
     * @return array{mode: string, ids: list<int>}
     */
    private static function ticked(array $documents): array
    {
        return ['mode' => 'ids', 'ids' => array_map(fn (Document $document) => $document->id, $documents)];
    }

    /**
     * The items of the change by position: document, outcome, reason, value before, value written.
     *
     * @return list<array{0: int, 1: string, 2: string|null, 3: mixed, 4: mixed}>
     */
    private function items(DocumentBatch $batch): array
    {
        return array_values(array_map(fn (DocumentBatchItem $item) => [$item->document_id, $item->outcome, $item->reason, $item->previous_value, $item->written_value], $batch->items()->get()->all()));
    }

    /**
     * Everything a start could write.
     *
     * @return array{batches: int, items: int, audit: int}
     */
    private function written(): array
    {
        return ['batches' => DocumentBatch::query()->count(), 'items' => DocumentBatchItem::query()->count(), 'audit' => AuditEvent::query()->count()];
    }

    public function test_a_change_of_the_department_runs_in_the_request_and_answers_the_finished_change(): void
    {
        $first = $this->document('První');
        $second = $this->document('Druhý');
        $approved = $this->document('Schválený', status: 'approved');
        $foreign = $this->document('Cizí', owner: $this->other);
        $there = $this->document('Už v obchodě', department: $this->sales);

        $answer = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->startBatch($this->author, self::ticked([$there, $foreign, $approved, $second, $first]), DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id])->assertOk();

        $batch = DocumentBatch::query()->sole();
        $answer->assertExactJson(['data' => [
            'id' => $batch->id, 'action' => 'department', 'summary' => 'Oddělení → Obchod', 'status' => 'done', 'total' => 5, 'processed' => 5,
            'counts' => ['changed' => 2, 'unchanged' => 1, 'skipped' => ['state' => 1, 'forbidden' => 1]],
            'waiting' => false, 'worker_ok' => false, 'can_stop' => false, 'can_undo' => true, 'undo_of' => null, 'undone_by' => null,
            'user' => ['id' => $this->author->id, 'name' => 'Autorka Jana'], 'created_at' => $batch->created_at?->toJSON(), 'finished_at' => $batch->finished_at?->toJSON(),
            'skipped_samples' => [['id' => $approved->id, 'name' => 'Schválený', 'reason' => 'state'], ['id' => $foreign->id, 'name' => 'Cizí', 'reason' => 'forbidden']],
        ]]);
        $this->assertSame(['changed' => 2, 'unchanged' => 1, 'skipped' => ['forbidden' => 1, 'state' => 1]], $batch->counts, 'The final counts are stored, the skipped ones in the order of the reasons.');
        $this->assertSame([DocumentBatch::DONE, DocumentBatch::SELECTION_IDS, null, ['department_id' => $this->sales->id], '203.0.113.7', null], [$batch->status, $batch->selection, $batch->criteria, $batch->value, $batch->ip_address, $batch->error]);
        $this->assertNotNull($batch->started_at);
        $updates = AuditEvent::query()->where('event', 'document.updated')->orderBy('id')->get();
        $this->assertSame([
            [$first->id, 'changed', null, $this->finance->id, $this->sales->id],
            [$second->id, 'changed', null, $this->finance->id, $this->sales->id],
            [$approved->id, 'skipped', 'state', null, null],
            [$foreign->id, 'skipped', 'forbidden', null, null],
            [$there->id, 'unchanged', null, null, null],
        ], $this->items($batch), 'The items are the documents ascending by id; the changed ones keep the value before and the value written.');
        $this->assertSame($updates->pluck('id')->all(), array_values(array_map('intval', DocumentBatchItem::query()->whereNotNull('audit_event_id')->orderBy('position')->pluck('audit_event_id')->all())));
        foreach ($updates as $index => $event) {
            $this->assertSame([[$first, $second][$index]->id, $this->author->id, null, '203.0.113.7'], [(int) $event->subject_id, (int) $event->actor_id, $event->client_id, $event->ip_address], 'H6: the person of the start with its address, no module client.');
            $this->assertSame(['changed' => ['department_id'], 'changes' => [['field' => 'department_id', 'from' => $this->finance->id, 'to' => $this->sales->id]], 'batch_id' => $batch->id], $event->context);
        }
        $this->assertSame([$this->sales->id, $this->sales->id, $this->finance->id, $this->finance->id, $this->sales->id], array_map(fn (Document $document) => (int) $document->fresh()?->department_id, [$first, $second, $approved, $foreign, $there]));

        $event = AuditEvent::query()->where('event', 'document_batch.completed')->sole();
        $this->assertSame([AuditLog::SUBJECT_DOCUMENT_BATCH, $batch->id, $this->author->id, '203.0.113.7'], [$event->subject_type, (int) $event->subject_id, (int) $event->actor_id, $event->ip_address]);
        $this->assertSame(['batch_id' => $batch->id, 'action' => 'department', 'total' => 5, 'changed' => 2, 'unchanged' => 1, 'skipped' => 2, 'skipped_by_reason' => ['forbidden' => 1, 'state' => 1], 'undo_of' => null, 'error' => null], $event->context);
        $this->assertSame(3, AuditEvent::query()->count(), 'Two events of documents and one of the change, nothing for the skipped and unchanged ones.');
        $this->assertStringNotContainsString('previous_value', (string) $answer->getContent());
        $this->assertStringNotContainsString('written_value', (string) $answer->getContent());
    }

    public function test_h6_the_events_of_the_documents_go_to_every_module_without_an_origin(): void
    {
        config(['contexico.modules.enabled' => true]);
        $module = (new Module)->forceFill(['slug' => 'odberatel', 'name' => 'Odběratel', 'status' => ModuleStatus::Active, 'manifest' => [], 'granted_scopes' => ['documents:read'], 'granted_events' => ['document.updated'], 'webhook_url' => 'http://93.184.216.34/hook', 'webhook_secret' => 'whsec_test']);
        $module->save();
        $documents = [$this->document('A'), $this->document('B'), $this->document('C')];

        $this->startBatch($this->author, self::ticked($documents), DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id])->assertOk()->assertJsonPath('data.counts.changed', 3);

        $webhooks = WebhookEvent::query()->orderBy('id')->get();
        $this->assertSame(array_fill(0, 3, null), $webhooks->pluck('origin_client_id')->all(), 'One webhook per changed document, none with a module as its origin.');
        $this->assertSame(array_map(fn (Document $document) => ['document_id' => $document->id], $documents), $webhooks->map(fn (WebhookEvent $event) => $event->payload['data'])->all(), 'No batch_id goes to a module.');
    }

    public function test_a_change_of_a_field_merges_the_value_into_the_locked_metadata_and_validates_the_whole_of_it(): void
    {
        $change = $this->document('Mění se', ['code' => 'A', 'note' => 'n']);
        $holds = $this->document('Už má', ['code' => 'B', 'due' => '2026-12-31']);
        $invalid = $this->document('Chybí kód', ['note' => 'bez kódu']);
        $older = $this->document('Starší verze', ['code' => 'C'], 1);

        $this->startBatch($this->author, self::ticked([$change, $holds, $invalid, $older]), DocumentBatch::FIELD, ['document_type_id' => $this->invoice->id, 'key' => 'due', 'value' => '2026-12-31'])->assertOk()
            ->assertJsonPath('data.summary', 'Splatnost → 2026-12-31')->assertJsonPath('data.counts', ['changed' => 1, 'unchanged' => 1, 'skipped' => ['field_missing' => 1, 'other_field_invalid' => 1]]);

        $batch = DocumentBatch::query()->sole();
        $this->assertSame([[$change->id, 'changed', null, null, '2026-12-31'], [$holds->id, 'unchanged', null, null, null], [$invalid->id, 'skipped', 'other_field_invalid', null, null], [$older->id, 'skipped', 'field_missing', null, null]], $this->items($batch));
        $this->assertSame(['code' => 'A', 'note' => 'n', 'due' => '2026-12-31'], $change->fresh()?->metadata, 'The value joins the stored metadata in the order of the fields.');
        $this->assertSame(['note' => 'bez kódu'], $invalid->fresh()?->metadata, 'A document the detail would not save stays as it is.');
        $event = AuditEvent::query()->where('event', 'document.updated')->sole();
        $this->assertSame([['field' => 'metadata.due', 'from' => null, 'to' => '2026-12-31']], $event->context['changes']);
        $this->assertSame($batch->id, $event->context['batch_id']);

        $this->startBatch($this->author, self::ticked([$change]), DocumentBatch::FIELD, ['document_type_id' => $this->invoice->id, 'key' => 'note', 'value' => null])->assertOk()
            ->assertJsonPath('data.summary', 'Poznámka → vymazat hodnotu')->assertJsonPath('data.counts.changed', 1);
        $this->assertSame(['code' => 'A', 'due' => '2026-12-31'], Document::query()->findOrFail($change->id)->metadata, 'A cleared field leaves the metadata as in the detail.');
        $this->assertSame([[$change->id, 'changed', null, 'n', null]], $this->items(DocumentBatch::query()->latest('id')->firstOrFail()));

        $this->startBatch($this->author, self::ticked([$change]), DocumentBatch::FIELD, ['document_type_id' => $this->invoice->id, 'key' => 'total', 'value' => ['currency' => 'CZK', 'value' => 1250]])->assertOk()
            ->assertJsonPath('data.summary', 'Celkem → 1250 CZK')->assertJsonPath('data.counts.changed', 1);
        $this->assertSame([[$change->id, 'changed', null, null, ['value' => 1250, 'currency' => 'CZK']]], $this->items(DocumentBatch::query()->latest('id')->firstOrFail()), 'The value written is the normalized one.');
    }

    public function test_a_business_partner_is_set_in_every_state_and_the_automatic_ones_come_back(): void
    {
        $this->ours();
        $auto = $this->document('Automatický');
        $approved = $this->document('Schválený', status: 'approved');
        $foreign = $this->document('Cizí', owner: $this->other);
        $partner = $this->counterpartyOn($auto, 'company 41862739');
        DB::table('counterparties')->where('id', $partner)->update(['name' => 'Dodavatel s.r.o.']);

        $this->startBatch($this->author, self::ticked([$auto, $approved, $foreign]), DocumentBatch::COUNTERPARTY_SET, ['counterparty_id' => $partner])->assertOk()
            ->assertJsonPath('data.summary', 'Obchodní partner → Dodavatel s.r.o.')->assertJsonPath('data.counts', ['changed' => 2, 'unchanged' => 0, 'skipped' => ['forbidden' => 1]]);

        $set = DocumentBatch::query()->sole();
        $this->assertSame([
            [$auto->id, 'changed', null, ['source' => 'auto', 'ids' => [$partner]], ['source' => 'manual', 'ids' => [$partner]]],
            [$approved->id, 'changed', null, ['source' => null, 'ids' => []], ['source' => 'manual', 'ids' => [$partner]]],
            [$foreign->id, 'skipped', 'forbidden', null, null],
        ], $this->items($set));
        $this->assertSame([[$partner => DocumentCounterparty::MANUAL], [$partner => DocumentCounterparty::MANUAL], []], [$this->rowsOf($auto), $this->rowsOf($approved), $this->rowsOf($foreign)]);
        $events = AuditEvent::query()->where('event', 'document.counterparty_set')->orderBy('id')->get();
        $this->assertSame([$set->id, $set->id], $events->map(fn (AuditEvent $event) => $event->context['batch_id'])->all());
        $this->assertSame(['counterparty_ids' => [$partner], 'previous_source' => 'auto', 'count' => 1, 'batch_id' => $set->id], $events->first()?->context);

        $this->startBatch($this->author, self::ticked([$auto, $approved]), DocumentBatch::COUNTERPARTY_RESTORE, [])->assertOk()
            ->assertJsonPath('data.summary', 'Obchodní partner → automaticky určení')->assertJsonPath('data.counts.changed', 2);
        $restore = DocumentBatch::query()->latest('id')->firstOrFail();
        $this->assertSame([
            [$auto->id, 'changed', null, ['source' => 'manual', 'ids' => [$partner]], ['source' => null, 'ids' => []]],
            [$approved->id, 'changed', null, ['source' => 'manual', 'ids' => [$partner]], ['source' => null, 'ids' => []]],
        ], $this->items($restore));
        $this->assertSame([$restore->id, $restore->id], AuditEvent::query()->where('event', 'document.counterparty_cleared')->orderBy('id')->get()->map(fn (AuditEvent $event) => $event->context['batch_id'])->all());
        $this->assertSame(0, WebhookEvent::query()->count(), 'A change of the business partners sends no webhook.');
    }

    public function test_the_selection_by_a_filter_is_evaluated_once_and_its_ids_are_the_items(): void
    {
        $documents = [$this->document('A'), $this->document('B'), $this->document('C')];
        $this->document('Jinde', department: $this->sales);
        $filter = ['mode' => 'filter', 'filter' => ['department_id' => (string) $this->finance->id], 'tz' => 'Europe/Prague'];
        $dryRun = $this->dryRun($this->author, $filter, DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id]);
        $counts = 0;
        DB::listen(function (QueryExecuted $query) use (&$counts) {
            if (str_starts_with($query->sql, 'select count(*) as `aggregate` from `documents`')) {
                $counts++;
            }
        });

        $this->postJson('/api/document-batches', ['selection' => $filter, 'action' => DocumentBatch::DEPARTMENT, 'value' => ['department_id' => $this->sales->id], 'expected_count' => 3, 'fingerprint' => $dryRun['fingerprint']])
            ->assertOk()->assertJsonPath('data.counts.changed', 3);

        $this->assertSame(1, $counts, 'The filter is evaluated once at the start, never again while the documents change.');
        $batch = DocumentBatch::query()->sole();
        $ids = array_map(fn (Document $document) => $document->id, $documents);
        $this->assertSame($dryRun['fingerprint'], DocumentBatches::fingerprint($ids, ['action' => 'department', 'value' => ['department_id' => $this->sales->id]]));
        $this->assertSame([[$ids[0], 1], [$ids[1], 2], [$ids[2], 3]], array_values(array_map(fn (DocumentBatchItem $item) => [$item->document_id, $item->position], $batch->items()->get()->all())), 'The items are the ids of the fingerprint in their order.');
        $this->assertSame([DocumentBatch::SELECTION_FILTER, ['department_id' => (string) $this->finance->id]], [$batch->selection, $batch->criteria], 'The criteria are kept only for the record.');
    }

    public function test_a_selection_or_an_action_other_than_in_the_dry_run_answers_409_and_writes_nothing(): void
    {
        $documents = [$this->document('A'), $this->document('B')];
        $filter = ['mode' => 'filter', 'filter' => ['department_id' => (string) $this->finance->id]];
        $value = ['department_id' => $this->sales->id];
        $dryRun = $this->dryRun($this->author, $filter, DocumentBatch::DEPARTMENT, $value);
        $start = fn (array $body) => $this->postJson('/api/document-batches', [...['selection' => $filter, 'action' => DocumentBatch::DEPARTMENT, 'value' => $value, 'expected_count' => 2, 'fingerprint' => $dryRun['fingerprint']], ...$body]);
        $before = $this->written();

        $start(['expected_count' => 1])->assertStatus(409)->assertExactJson(['message' => 'Výběr se mezitím změnil, zkontrolujte náhled znovu.', 'error' => ['code' => 'selection_changed', 'message' => 'Výběr se mezitím změnil, zkontrolujte náhled znovu.']]);
        $start(['value' => ['department_id' => $this->finance->id]])->assertStatus(409)->assertJsonPath('error.code', 'selection_changed');
        $added = $this->document('Přibyl');
        $start([])->assertStatus(409)->assertJsonPath('error.code', 'selection_changed');
        $start(['expected_count' => 3])->assertStatus(409)->assertJsonPath('error.code', 'selection_changed');
        $documents[0]->forceFill(['department_id' => $this->sales->id])->save();
        $start([])->assertStatus(409)->assertJsonPath('error.code', 'selection_changed');
        $this->assertSame($before, $this->written());

        $added->forceFill(['department_id' => $this->sales->id])->save();
        $documents[0]->forceFill(['department_id' => $this->finance->id])->save();
        $start([])->assertOk()->assertJsonPath('data.total', 2);
    }

    public function test_a_selection_without_any_document_of_the_list_is_a_change_of_nothing_that_cannot_be_undone(): void
    {
        $kept = $this->document('Účtárna');
        $dryRun = $this->dryRun($this->author, ['mode' => 'ids', 'ids' => [999999]], DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id]);
        $this->assertSame([0, 0, 1], [$dryRun['total'], $dryRun['expected_count'], $dryRun['not_found']]);

        foreach ([['mode' => 'ids', 'ids' => [999999]], ['mode' => 'filter', 'filter' => ['department_id' => (string) $this->sales->id]]] as $index => $selection) {
            $data = $this->startBatch($this->author, $selection, DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id])->assertOk()->json('data');

            $this->assertSame([DocumentBatch::DONE, 0, 0, ['changed' => 0, 'unchanged' => 0, 'skipped' => []], false], [$data['status'], $data['total'], $data['processed'], $data['counts'], $data['can_undo']], 'The brief does not refuse an empty selection: it ends at once as a change of nothing.');
            $this->assertSame([$index + 1, 0, $index + 1], [DocumentBatch::query()->count(), DocumentBatchItem::query()->count(), AuditEvent::query()->where('event', 'document_batch.completed')->count()], 'One row of the change and its one event, no item.');
        }
        $this->assertSame($this->finance->id, (int) $kept->fresh()?->department_id);
    }

    public function test_more_documents_than_a_small_change_are_queued_and_answer_202_without_changing_anything_yet(): void
    {
        config(['contexico.document_batches.sync_max' => 2]);
        $documents = [$this->document('A'), $this->document('B'), $this->document('C')];

        $answer = $this->startBatch($this->author, self::ticked($documents), DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id])->assertStatus(202);

        $batch = DocumentBatch::query()->sole();
        $this->assertSame(['queued', 3, 0, true, false, true], [$answer->json('data.status'), $answer->json('data.total'), $answer->json('data.processed'), $answer->json('data.waiting'), $answer->json('data.can_undo'), $answer->json('data.can_stop')]);
        $this->assertSame([DocumentBatch::QUEUED, null, ['pending', 'pending', 'pending']], [$batch->status, $batch->finished_at, array_column($this->items($batch), 1)]);
        Queue::assertPushed(ApplyDocumentBatch::class, fn (ApplyDocumentBatch $job) => $job->batchId === $batch->id);
        Queue::assertPushed(ApplyDocumentBatch::class, 1);
        $this->assertSame([$this->finance->id, $this->finance->id, $this->finance->id], array_map(fn (Document $document) => (int) $document->fresh()?->department_id, $documents), 'Nothing changes in the request of a large change.');
        $this->assertSame(0, AuditEvent::query()->count());

        $batch->forceFill(['status' => DocumentBatch::DONE])->save();
        $this->startBatch($this->author, self::ticked([$documents[0], $documents[1]]), DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id])->assertOk()->assertJsonPath('data.status', 'done');
        Queue::assertPushed(ApplyDocumentBatch::class, 1);
    }

    public function test_an_active_change_answers_409_with_its_progress_and_the_author_only_for_an_administrator(): void
    {
        $document = $this->document('A');
        $running = $this->leftBatch($this->other, [$this->document('X', owner: $this->other), $this->document('Y', owner: $this->other), $this->document('Z', owner: $this->other)], processed: 1);
        $body = self::ticked([$document]);
        $before = $this->written();

        $this->startBatch($this->author, $body, DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id])->assertStatus(409)
            ->assertExactJson(['message' => 'Právě probíhá jiná hromadná změna (zpracováno 1 z 3). Zkuste to po jejím dokončení.', 'error' => ['code' => 'batch_running', 'message' => 'Právě probíhá jiná hromadná změna (zpracováno 1 z 3). Zkuste to po jejím dokončení.', 'processed' => 1, 'total' => 3]]);
        $admin = User::factory()->admin()->create();
        $this->startBatch($admin, $body, DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id])->assertStatus(409)
            ->assertJsonPath('error', ['code' => 'batch_running', 'message' => 'Právě probíhá jiná hromadná změna uživatele Kolega Petr (zpracováno 1 z 3). Zkuste to po jejím dokončení.', 'processed' => 1, 'total' => 3, 'author' => 'Kolega Petr']);
        $running->forceFill(['status' => DocumentBatch::QUEUED])->save();
        $this->author->forceFill(['locale' => 'en'])->save();
        $this->startBatch($this->author, $body, DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id])->assertStatus(409)
            ->assertJsonPath('error.message', 'Another bulk change is running (1 of 3 processed). Try again when it has finished.');
        $this->assertSame($before, $this->written());

        $running->forceFill(['status' => DocumentBatch::DONE])->save();
        $this->startBatch($this->author, $body, DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id])->assertOk();
        $this->startBatch($this->author, $body, DocumentBatch::DEPARTMENT, ['department_id' => $this->finance->id])->assertOk()->assertJsonPath('data.counts.changed', 1);
        $this->assertSame(0, DocumentBatch::query()->whereIn('status', DocumentBatch::ACTIVE)->count(), 'Two starts in a row: each change ended before the next one began.');
    }

    public function test_a_change_started_after_the_check_without_the_lock_is_found_again_under_the_lock(): void
    {
        $document = $this->document('A');
        $others = [$this->document('X', owner: $this->other), $this->document('Y', owner: $this->other)];
        $dryRun = $this->dryRun($this->author, self::ticked([$document]), DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id]);
        $started = false;
        DB::listen(function (QueryExecuted $query) use ($others, &$started) {
            if (! $started && str_contains($query->sql, 'from `documents`') && str_contains($query->sql, '`documents`.`id` in')) {
                $started = true;
                $this->leftBatch($this->other, $others);
            }
        });

        $this->postJson('/api/document-batches', ['selection' => self::ticked([$document]), 'action' => DocumentBatch::DEPARTMENT, 'value' => ['department_id' => $this->sales->id], 'expected_count' => 1, 'fingerprint' => $dryRun['fingerprint']])
            ->assertStatus(409)->assertJsonPath('error', ['code' => 'batch_running', 'message' => 'Právě probíhá jiná hromadná změna (zpracováno 0 z 2). Zkuste to po jejím dokončení.', 'processed' => 0, 'total' => 2]);

        $this->assertTrue($started, 'Another start wrote its change while this one evaluated its selection.');
        $this->assertSame(1, DocumentBatch::query()->count(), 'Only the other change.');
        $this->assertSame($this->finance->id, (int) $document->fresh()?->department_id);
    }

    public function test_a_start_that_does_not_get_the_lock_answers_409_without_the_progress(): void
    {
        $document = $this->document('A');
        $lock = Cache::lock(DocumentBatchStarter::START_LOCK, 30);
        $this->assertTrue($lock->get());
        $before = $this->written();

        try {
            $this->startBatch($this->author, self::ticked([$document]), DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id])->assertStatus(409)
                ->assertExactJson(['message' => 'Právě začíná jiná hromadná změna. Zkuste to za chvíli.', 'error' => ['code' => 'batch_running', 'message' => 'Právě začíná jiná hromadná změna. Zkuste to za chvíli.']]);
            $this->author->forceFill(['locale' => 'en'])->save();
            $this->startBatch($this->author, self::ticked([$document]), DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id])->assertStatus(409)
                ->assertJsonPath('error.message', 'Another bulk change is starting right now. Try again in a moment.');
        } finally {
            $lock->release();
        }

        $this->assertSame($before, $this->written());
        $this->startBatch($this->author, self::ticked([$document]), DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id])->assertOk();
        $this->assertTrue(Cache::lock(DocumentBatchStarter::START_LOCK, 30)->get(), 'The start released its lock.');
    }

    public function test_a_dead_change_fails_as_interrupted_with_its_event_and_the_start_goes_on(): void
    {
        config(['contexico.document_batches.dead_after_seconds' => 900]);
        $document = $this->document('A');
        $others = [$this->document('X', owner: $this->other), $this->document('Y', owner: $this->other), $this->document('Z', owner: $this->other)];
        $moving = $this->leftBatch($this->other, $others, processed: 1, secondsAgo: 890);
        $body = self::ticked([$document]);

        $this->startBatch($this->author, $body, DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id])->assertStatus(409)->assertJsonPath('error.code', 'batch_running');
        DocumentBatch::query()->whereKey($moving->id)->update(['updated_at' => Carbon::now()->subSeconds(910)]);
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => time(), 'created_at' => time()]);
        $this->startBatch($this->author, $body, DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id])->assertStatus(409)->assertJsonPath('error.code', 'batch_running');
        $this->assertSame(0, AuditEvent::query()->where('event', 'like', 'document_batch.%')->count());

        DB::table('jobs')->delete();
        $this->startBatch($this->author, $body, DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id])->assertOk()->assertJsonPath('data.status', 'done');

        $dead = $moving->fresh();
        $this->assertNotNull($dead);
        $this->assertSame([DocumentBatch::FAILED, 'interrupted', ['changed' => 1, 'unchanged' => 0, 'skipped' => []]], [$dead->status, $dead->error, $dead->counts]);
        $this->assertNotNull($dead->finished_at);
        $this->assertSame([DocumentBatchItem::CHANGED, DocumentBatchItem::PENDING, DocumentBatchItem::PENDING], $dead->items()->pluck('outcome')->all(), 'The items not processed stay pending.');
        $event = AuditEvent::query()->where('event', 'document_batch.failed')->sole();
        $this->assertSame([$dead->id, $this->other->id, '198.51.100.20'], [(int) $event->subject_id, (int) $event->actor_id, $event->ip_address], 'The event of the dead change names its author.');
        $this->assertSame(['batch_id' => $dead->id, 'action' => 'department', 'total' => 3, 'changed' => 1, 'unchanged' => 0, 'skipped' => 0, 'skipped_by_reason' => [], 'undo_of' => null, 'error' => 'interrupted'], $event->context);
        $this->assertSame(1, AuditEvent::query()->where('event', 'document_batch.completed')->count());
    }

    public function test_the_errors_of_the_start_come_in_the_order_of_t13(): void
    {
        $this->noOurs();
        $draft = $this->document('Koncept');
        $running = $this->leftBatch($this->other, [$this->document('X', owner: $this->other)]);
        Sanctum::actingAs($this->author);
        $send = fn (array $body) => $this->postJson('/api/document-batches', $body);
        $ticked = self::ticked([$draft]);
        $fingerprint = str_repeat('0', 64);

        $send(['selection' => ['mode' => 'filter', 'filter' => ['related_to' => '999999']], 'action' => 'submit'])->assertNotFound();
        $send(['selection' => $ticked, 'action' => DocumentBatch::COUNTERPARTY_RESTORE, 'value' => []])->assertUnprocessable()->assertJsonValidationErrors(['expected_count', 'fingerprint'])->assertJsonMissingPath('error');
        $send(['selection' => $ticked, 'action' => DocumentBatch::COUNTERPARTY_RESTORE, 'value' => [], 'expected_count' => 1, 'fingerprint' => 'abc'])->assertUnprocessable()->assertJsonValidationErrors(['fingerprint']);
        $send(['selection' => ['mode' => 'filter', 'filter' => []], 'action' => DocumentBatch::COUNTERPARTY_RESTORE, 'value' => [], 'expected_count' => 1, 'fingerprint' => $fingerprint])->assertStatus(409)->assertJsonPath('error.code', 'our_company_missing');
        $this->ours();
        $send(['selection' => ['mode' => 'filter', 'filter' => []], 'action' => DocumentBatch::DEPARTMENT, 'value' => ['department_id' => $this->closed->id], 'expected_count' => 1, 'fingerprint' => $fingerprint])->assertStatus(409)->assertJsonPath('error.code', 'batch_running');
        $running->forceFill(['status' => DocumentBatch::DONE])->save();
        $send(['selection' => ['mode' => 'filter', 'filter' => []], 'action' => DocumentBatch::DEPARTMENT, 'value' => ['department_id' => $this->closed->id], 'expected_count' => 1, 'fingerprint' => $fingerprint])->assertUnprocessable()->assertJsonPath('error.code', 'criteria_empty');
        $send(['selection' => $ticked, 'action' => DocumentBatch::DEPARTMENT, 'value' => ['department_id' => $this->closed->id], 'expected_count' => 1, 'fingerprint' => $fingerprint])->assertUnprocessable()->assertJsonPath('error.code', 'department_inactive');
        $lock = Cache::lock(DocumentBatchStarter::START_LOCK, 30);
        $lock->get();
        try {
            $send(['selection' => $ticked, 'action' => DocumentBatch::DEPARTMENT, 'value' => ['department_id' => $this->sales->id], 'expected_count' => 1, 'fingerprint' => $fingerprint])->assertStatus(409)->assertJsonPath('error.code', 'selection_changed');
            $right = DocumentBatches::fingerprint([$draft->id], ['action' => 'department', 'value' => ['department_id' => $this->sales->id]]);
            $send(['selection' => $ticked, 'action' => DocumentBatch::DEPARTMENT, 'value' => ['department_id' => $this->sales->id], 'expected_count' => 1, 'fingerprint' => $right])->assertStatus(409)->assertJsonPath('error.code', 'batch_running')->assertJsonMissingPath('error.total');
        } finally {
            $lock->release();
        }
        $this->assertSame(1, DocumentBatch::query()->count(), 'Only the change that ran before.');
        $this->assertSame(0, AuditEvent::query()->where('event', 'like', 'document%')->count());
    }
}
