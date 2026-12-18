<?php

namespace Tests\Feature;

use App\Documents\DocumentBatches;
use App\Documents\DocumentBatchProcessor;
use App\Documents\DocumentBatchRules;
use App\Documents\DocumentBatchSettings;
use App\Documents\DocumentBatchStarter;
use App\Documents\DocumentLinks;
use App\Enums\DocumentBatchReason;
use App\Jobs\ApplyDocumentBatch;
use App\Models\AuditEvent;
use App\Models\Counterparty;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentBatch;
use App\Models\DocumentBatchItem;
use App\Models\DocumentCounterparty;
use App\Models\DocumentFileText;
use App\Models\DocumentType;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsCounterparties;
use Tests\Concerns\BuildsDocumentBatches;
use Tests\Concerns\BuildsFileTexts;
use Tests\TestCase;

/**
 * Milestone 31, part C (R5, T12, refinements 12 to 14, H9): the undo of a bulk change. It is a new change of the
 * documents the change changed, in the name of who undoes it, through the same check and the same services: a
 * document that still holds the value the change wrote gets back the value it had before, one that has it already is
 * unchanged, one changed since is skipped as changed_since; the department of before must be active (refinement 13),
 * an emptied required field is required_field, a manual choice of business partners of before comes back by the
 * choice of the detail (a merged partner as the target of the merge) and the automatic ones otherwise (refinement 14),
 * computed from the identifiers the document has now (H9). A change is undone once, an undo never; a stopped undo, and
 * an undo whose author may no longer sign in (it fails as actor_inactive), frees the change, and the next undo finds
 * the documents already given back unchanged; the limit of the settings does not apply; a change that changed nothing
 * cannot be undone; only the author and an administrator reach it. The events of the documents carry batch_id and
 * batch_undo_of, the undo ends with document_batch.undone.
 */
class DocumentBatchUndoTest extends TestCase
{
    use BuildsCounterparties, BuildsDocumentBatches, BuildsFileTexts, RefreshDatabase;

    private User $author;

    private User $other;

    private User $admin;

    private Department $finance;

    private Department $sales;

    private Department $store;

    private DocumentType $invoice;

    /**
     * The faked queue of the test.
     */
    private QueueFake $queue;

    /**
     * The author, a colleague, an administrator, three departments, Naše firma and Faktura M31 with business partners,
     * a required code and a note.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->queue = Queue::fake();
        Storage::fake('documents');
        $this->author = User::factory()->create(['name' => 'Autorka Jana']);
        $this->other = User::factory()->create(['name' => 'Kolega Petr']);
        $this->admin = User::factory()->admin()->create(['name' => 'Správce Karel']);
        $this->finance = Department::factory()->create(['name' => 'Účtárna']);
        $this->sales = Department::factory()->create(['name' => 'Obchod']);
        $this->store = Department::factory()->create(['name' => 'Sklad']);
        $this->invoice = DocumentType::factory()->create(['name' => 'Faktura M31', 'counterparties' => true]);
        $this->invoice->defineFields([
            ['key' => 'code', 'name' => 'Kód', 'data_type' => 'text', 'required' => true, 'options' => null],
            ['key' => 'note', 'name' => 'Poznámka', 'data_type' => 'text', 'required' => false, 'options' => null],
        ]);
        $this->ours();
    }

    /**
     * A draft of Faktura M31 in Účtárna.
     *
     * @param  array<string, mixed>  $metadata
     */
    private function draft(string $name, array $metadata = ['code' => 'X'], ?User $owner = null, ?DocumentType $type = null): Document
    {
        return Document::factory()->ownedBy($owner ?? $this->author)->create([
            'document_type_id' => ($type ?? $this->invoice)->id, 'type_version' => ($type ?? $this->invoice)->version, 'department_id' => $this->finance->id, 'name' => $name, 'metadata' => $metadata,
        ]);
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
     * The change of the action over the documents, started over the API by the user and finished in the request.
     *
     * @param  list<Document>  $documents
     * @param  array<string, mixed>  $value
     */
    private function changed(array $documents, string $action, array $value, ?User $by = null): DocumentBatch
    {
        $this->startBatch($by ?? $this->author, self::ticked($documents), $action, $value)->assertOk()->assertJsonPath('data.status', 'done');

        return $this->newest();
    }

    /**
     * The change started last.
     */
    private function newest(): DocumentBatch
    {
        return DocumentBatch::query()->latest('id')->firstOrFail();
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
     * The items of the change by position: document, outcome, value before, value written.
     *
     * @return list<array{0: int, 1: string, 2: mixed, 3: mixed}>
     */
    private static function values(DocumentBatch $batch): array
    {
        return array_values(array_map(fn (DocumentBatchItem $item) => [$item->document_id, $item->outcome, $item->previous_value, $item->written_value], $batch->items()->get()->all()));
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
     * The context of the events of the documents of the change: batch_id and batch_undo_of, by event.
     *
     * @return list<array<string, mixed>>
     */
    private static function batchContexts(string $event, DocumentBatch $batch): array
    {
        return array_values(array_map(fn (AuditEvent $row) => array_intersect_key((array) $row->context, ['batch_id' => 0, 'batch_undo_of' => 0]),
            AuditEvent::query()->where('event', $event)->orderBy('id')->get()->filter(fn (AuditEvent $row) => ($row->context['batch_id'] ?? null) === $batch->id)->all()));
    }

    /**
     * Gives the document the text of an attachment and computes its identifiers and automatic business partners, as
     * the extraction of a file does.
     */
    private function withText(Document $document, string $text): void
    {
        $this->indexedFile($document, $text, 'priloha.txt');
        app(DocumentLinks::class)->refresh($document);
    }

    /**
     * Runs the next part the queue holds, as the worker would.
     */
    private function runPart(int $index): void
    {
        $job = $this->queue->pushed(ApplyDocumentBatch::class)->values()->get($index);
        $this->assertInstanceOf(ApplyDocumentBatch::class, $job);
        $job->handle(app(DocumentBatchProcessor::class), app(DocumentBatchRules::class));
    }

    public function test_an_undo_of_the_department_gives_back_the_documents_that_still_hold_it_and_skips_one_changed_since(): void
    {
        $documents = [$this->draft('První'), $this->draft('Druhý'), $this->draft('Třetí')];
        $ids = array_map(fn (Document $document) => $document->id, $documents);
        $batch = $this->changed($documents, DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id]);
        Sanctum::actingAs($this->author);
        $this->putJson('/api/documents/'.$documents[1]->id, ['name' => 'Druhý', 'department_id' => $this->store->id])->assertOk();
        $before = [DocumentBatch::query()->count(), DocumentBatchItem::query()->count(), AuditEvent::query()->count()];

        $this->assertSame([
            'total' => 3, 'not_found' => 0, 'change' => 2, 'unchanged' => 0, 'skipped' => ['changed_since' => 1],
            'samples' => ['change' => [['id' => $ids[0], 'name' => 'První'], ['id' => $ids[2], 'name' => 'Třetí']], 'skipped' => [['id' => $ids[1], 'name' => 'Druhý', 'reason' => 'changed_since']]],
            'expected_count' => 3, 'fingerprint' => DocumentBatches::fingerprint($ids, ['undo_of' => $batch->id]),
        ], $this->undoDryRun($this->author, $batch));
        $this->assertSame($before, [DocumentBatch::query()->count(), DocumentBatchItem::query()->count(), AuditEvent::query()->count()], 'The dry run of an undo writes nothing.');

        $answer = $this->startUndo($this->author, $batch)->assertOk();
        $undo = $this->newest();
        $answer->assertJsonPath('data.id', $undo->id)->assertJsonPath('data.status', 'done')->assertJsonPath('data.undo_of', $batch->id)->assertJsonPath('data.summary', 'Vrácení: Oddělení → Obchod')
            ->assertJsonPath('data.counts', ['changed' => 2, 'unchanged' => 0, 'skipped' => ['changed_since' => 1]])->assertJsonPath('data.can_undo', false)->assertJsonPath('data.can_stop', false);

        $this->assertSame([$this->finance->id, $this->store->id, $this->finance->id], self::departments($documents), 'The document changed by hand since keeps its department (acceptance 5).');
        $this->assertSame([$this->author->id, 'department', [], 'ids', null, $batch->id, $batch->id, 3, '127.0.0.1'], [$undo->user_id, $undo->action, $undo->value, $undo->selection, $undo->criteria, $undo->undo_of, $undo->active_undo_of, $undo->total, $undo->ip_address]);
        $this->assertSame([
            [$ids[0], 'changed', $this->sales->id, $this->finance->id], [$ids[1], 'skipped', $this->sales->id, $this->finance->id], [$ids[2], 'changed', $this->sales->id, $this->finance->id],
        ], self::values($undo), 'The items of the undo are those of the change with the values swapped.');
        $this->assertSame(['changed', 'skipped:changed_since', 'changed'], self::outcomes($undo));
        $this->assertSame([['batch_id' => $undo->id, 'batch_undo_of' => $batch->id], ['batch_id' => $undo->id, 'batch_undo_of' => $batch->id]], self::batchContexts('document.updated', $undo));
        $this->assertSame([['batch_id' => $batch->id], ['batch_id' => $batch->id], ['batch_id' => $batch->id]], self::batchContexts('document.updated', $batch), 'A change that is no undo names no undone change.');
        $event = AuditEvent::query()->where('event', 'document_batch.undone')->sole();
        $this->assertSame([$undo->id, $this->author->id], [(int) $event->subject_id, (int) $event->actor_id]);
        $this->assertSame(['batch_id' => $undo->id, 'action' => 'department', 'total' => 3, 'changed' => 2, 'unchanged' => 0, 'skipped' => 1, 'skipped_by_reason' => ['changed_since' => 1], 'undo_of' => $batch->id, 'error' => null], $event->context);
        $this->assertSame(0, AuditEvent::query()->where('event', 'document_batch.completed')->where('subject_id', $undo->id)->count());

        $this->assertSame(['document.updated', ['id' => $undo->id, 'undo' => true]], [$this->getJson('/api/documents/'.$ids[0].'/history')->assertOk()->json('data.0.event'), $this->getJson('/api/documents/'.$ids[0].'/history')->json('data.0.batch')], 'The history of the document labels the undo.');
        $this->getJson('/api/document-batches/'.$batch->id)->assertOk()->assertJsonPath('data.can_undo', false)->assertJsonPath('data.undone_by', $undo->id);
    }

    public function test_an_undo_into_a_department_no_longer_active_skips_the_documents(): void
    {
        $documents = [$this->draft('První'), $this->draft('Druhý')];
        $batch = $this->changed($documents, DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id]);
        $this->finance->forceFill(['active' => false])->save();

        $this->assertSame(['department_inactive' => 2], $this->undoDryRun($this->author, $batch)['skipped']);
        $this->startUndo($this->author, $batch)->assertOk()->assertJsonPath('data.counts', ['changed' => 0, 'unchanged' => 0, 'skipped' => ['department_inactive' => 2]]);

        $this->assertSame([$this->sales->id, $this->sales->id], self::departments($documents), 'Refinement 13: the detail moves no document into an inactive department, nor does the undo.');
        $this->assertSame(['Původní oddělení už není aktivní', 'The original department is no longer active', 'Oddělení už není aktivní'], [
            __('dms.document_batches.undo_reasons.department_inactive', locale: 'cs'), __('dms.document_batches.undo_reasons.department_inactive', locale: 'en'), __('dms.document_batches.reasons.department_inactive', locale: 'cs'),
        ], 'An undo names the department as the original one in the words of refinement 13; a change keeps the shared text.');
        $this->assertSame([], array_diff(array_keys((array) __('dms.document_batches.undo_reasons', locale: 'en')), array_map(fn (DocumentBatchReason $reason) => $reason->value, DocumentBatchReason::cases())), 'Every text of an undo is a reason code.');
    }

    public function test_an_undo_of_a_field_gives_back_the_value_before_and_removes_a_value_that_was_missing(): void
    {
        $documents = [$this->draft('Stará', ['code' => 'A', 'note' => 'stará']), $this->draft('Bez poznámky', ['code' => 'B']), $this->draft('Už má', ['code' => 'C', 'note' => 'hromadně']), $this->draft('Ručně', ['code' => 'D'])];
        $batch = $this->changed($documents, DocumentBatch::FIELD, ['document_type_id' => $this->invoice->id, 'key' => 'note', 'value' => 'hromadně']);
        $this->assertSame(['changed', 'changed', 'unchanged', 'changed'], self::outcomes($batch));
        Sanctum::actingAs($this->author);
        $this->putJson('/api/documents/'.$documents[3]->id, ['name' => 'Ručně', 'department_id' => $this->finance->id, 'metadata' => ['code' => 'D', 'note' => 'ručně']])->assertOk();

        $this->startUndo($this->author, $batch)->assertOk()->assertJsonPath('data.total', 3)->assertJsonPath('data.counts', ['changed' => 2, 'unchanged' => 0, 'skipped' => ['changed_since' => 1]]);

        $this->assertSame([['code' => 'A', 'note' => 'stará'], ['code' => 'B'], ['code' => 'C', 'note' => 'hromadně'], ['code' => 'D', 'note' => 'ručně']], array_map(fn (Document $document) => $document->fresh()?->metadata, $documents), 'The value before comes back; a value that was missing is removed again.');
        $undo = $this->newest();
        $this->assertSame([[$documents[0]->id, 'changed', 'hromadně', 'stará'], [$documents[1]->id, 'changed', 'hromadně', null], [$documents[3]->id, 'skipped', 'hromadně', null]], self::values($undo));
        $this->assertSame(['metadata.note'], AuditEvent::query()->where('event', 'document.updated')->where('subject_id', $documents[1]->id)->latest('id')->firstOrFail()->context['changed'] ?? null);
    }

    public function test_an_undo_that_would_empty_a_required_field_skips_the_document_as_required_field(): void
    {
        $documents = [$this->draft('Kód měl', ['code' => 'A']), $this->draft('Kód neměl', ['note' => 'bez kódu'])];
        $batch = $this->changed($documents, DocumentBatch::FIELD, ['document_type_id' => $this->invoice->id, 'key' => 'code', 'value' => 'K1']);

        $this->assertSame(['required_field' => 1], $this->undoDryRun($this->author, $batch)['skipped']);
        $this->startUndo($this->author, $batch)->assertOk()->assertJsonPath('data.counts', ['changed' => 1, 'unchanged' => 0, 'skipped' => ['required_field' => 1]]);

        $this->assertSame([['code' => 'A'], ['code' => 'K1', 'note' => 'bez kódu']], array_map(fn (Document $document) => $document->fresh()?->metadata, $documents), 'The detail would not save the document without its required field either.');
    }

    public function test_an_undo_of_a_business_partner_gives_back_the_manual_choice_of_before_or_the_automatic_ones(): void
    {
        $request = $this->requestBy($this->author);
        $holder = $this->draft('Držitel');
        $before = $this->counterpartyOn($holder, 'company 12345678');
        $set = $this->counterpartyOn($this->draft('Druhý držitel'), 'company 77777777');
        $chosen = $this->draft('Ruční');
        $this->counterparties()->choose($request, $this->author, $chosen, [$before]);
        $automatic = $this->draft('Automatický');
        $this->withText($automatic, "Dodavatel: Beta s.r.o., IČO: 52714069\n");
        $own = (int) $this->holder('company 52714069');
        $none = $this->draft('Bez partnera');
        $since = $this->draft('Změněný');
        $this->assertSame([$own => DocumentCounterparty::AUTO], $this->rowsOf($automatic));

        $batch = $this->changed([$chosen, $automatic, $none, $since], DocumentBatch::COUNTERPARTY_SET, ['counterparty_id' => $set]);
        $this->assertSame([
            [$chosen->id, 'changed', ['source' => 'manual', 'ids' => [$before]], ['source' => 'manual', 'ids' => [$set]]],
            [$automatic->id, 'changed', ['source' => 'auto', 'ids' => [$own]], ['source' => 'manual', 'ids' => [$set]]],
            [$none->id, 'changed', ['source' => null, 'ids' => []], ['source' => 'manual', 'ids' => [$set]]],
            [$since->id, 'changed', ['source' => null, 'ids' => []], ['source' => 'manual', 'ids' => [$set]]],
        ], self::values($batch));
        $this->counterparties()->choose($request, $this->author, $since, [$before]);

        $this->startUndo($this->author, $batch)->assertOk()->assertJsonPath('data.counts', ['changed' => 3, 'unchanged' => 0, 'skipped' => ['changed_since' => 1]]);

        $this->assertSame([[$before => DocumentCounterparty::MANUAL], [$own => DocumentCounterparty::AUTO], [], [$before => DocumentCounterparty::MANUAL]], [$this->rowsOf($chosen), $this->rowsOf($automatic), $this->rowsOf($none), $this->rowsOf($since)], 'Refinement 14: the choice of a person comes back, the others get their automatic partners; the document chosen since keeps its choice.');
        $undo = $this->newest();
        $this->assertSame([
            [$chosen->id, 'changed', ['source' => 'manual', 'ids' => [$set]], ['source' => 'manual', 'ids' => [$before]]],
            [$automatic->id, 'changed', ['source' => 'manual', 'ids' => [$set]], ['source' => 'auto', 'ids' => [$own]]],
            [$none->id, 'changed', ['source' => 'manual', 'ids' => [$set]], ['source' => null, 'ids' => []]],
            [$since->id, 'skipped', ['source' => 'manual', 'ids' => [$set]], ['source' => null, 'ids' => []]],
        ], self::values($undo));
        $this->assertSame([['batch_id' => $undo->id, 'batch_undo_of' => $batch->id]], self::batchContexts('document.counterparty_set', $undo));
        $this->assertSame([['batch_id' => $undo->id, 'batch_undo_of' => $batch->id], ['batch_id' => $undo->id, 'batch_undo_of' => $batch->id]], self::batchContexts('document.counterparty_cleared', $undo));
        $this->assertSame(['action' => 'counterparty_set', 'undo_of' => $batch->id], array_intersect_key((array) AuditEvent::query()->where('event', 'document_batch.undone')->sole()->context, ['undo_of' => 0, 'action' => 0]));
    }

    public function test_an_undo_gives_a_merged_partner_back_as_the_target_of_the_merge_and_a_merge_of_the_written_one_is_no_change(): void
    {
        $request = $this->requestBy($this->author);
        $before = $this->counterpartyOn($this->draft('Držitel'), 'company 12345678');
        $target = $this->counterpartyOn($this->draft('Cíl'), 'company 11223344');
        $set = $this->counterpartyOn($this->draft('Zapsaný'), 'company 77777777');
        $written = $this->counterpartyOn($this->draft('Cíl zapsaného'), 'company 22334455');
        $document = $this->draft('Ruční');
        $this->counterparties()->choose($request, $this->author, $document, [$before]);
        $batch = $this->changed([$document], DocumentBatch::COUNTERPARTY_SET, ['counterparty_id' => $set]);
        $merge = fn (int $from, int $into) => $this->counterparties()->merge($this->requestBy($this->admin), $this->admin, Counterparty::query()->findOrFail($from), Counterparty::query()->findOrFail($into));
        $merge($set, $written);
        $merge($before, $target);
        $this->assertSame([$written => DocumentCounterparty::MANUAL], $this->rowsOf($document), 'The merge moved the written choice.');

        $this->assertSame(['change' => 1, 'skipped' => []], array_intersect_key($this->undoDryRun($this->author, $batch), ['change' => 0, 'skipped' => 0]), 'A merge is no change by a person: the document still holds what the change wrote.');
        $this->startUndo($this->author, $batch)->assertOk()->assertJsonPath('data.counts.changed', 1);

        $this->assertSame([$target => DocumentCounterparty::MANUAL], $this->rowsOf($document), 'Refinement 14: the merged partner of before comes back as the target of its merge.');
    }

    public function test_an_undo_of_restored_automatic_partners_gives_back_the_manual_choice_and_skips_a_choice_made_since(): void
    {
        $request = $this->requestBy($this->author);
        $before = $this->counterpartyOn($this->draft('Držitel'), 'company 12345678');
        $other = $this->counterpartyOn($this->draft('Jiný'), 'company 77777777');
        $documents = [$this->draft('První'), $this->draft('Druhý')];
        foreach ($documents as $document) {
            $this->counterparties()->choose($request, $this->author, $document, [$before]);
        }
        $batch = $this->changed($documents, DocumentBatch::COUNTERPARTY_RESTORE, []);
        $this->assertSame([[], []], [$this->rowsOf($documents[0]), $this->rowsOf($documents[1])]);
        $this->counterparties()->choose($request, $this->author, $documents[1], [$other]);

        $this->startUndo($this->author, $batch)->assertOk()->assertJsonPath('data.counts', ['changed' => 1, 'unchanged' => 0, 'skipped' => ['changed_since' => 1]]);

        $this->assertSame([[$before => DocumentCounterparty::MANUAL], [$other => DocumentCounterparty::MANUAL]], [$this->rowsOf($documents[0]), $this->rowsOf($documents[1])]);
        $this->assertSame([['batch_id' => $this->newest()->id, 'batch_undo_of' => $batch->id]], self::batchContexts('document.counterparty_set', $this->newest()));
    }

    public function test_h9_the_automatic_partners_given_back_are_those_of_the_identifiers_the_document_has_now(): void
    {
        $set = $this->counterpartyOn($this->draft('Držitel'), 'company 12345678');
        $document = $this->draft('Faktura');
        $this->withText($document, "Dodavatel: Alfa s.r.o., IČO: 41862739\n");
        $first = (int) $this->holder('company 41862739');
        $this->assertSame([$first => DocumentCounterparty::AUTO], $this->rowsOf($document));
        $batch = $this->changed([$document], DocumentBatch::COUNTERPARTY_SET, ['counterparty_id' => $set]);
        DocumentFileText::query()->whereIn('document_file_id', $document->files()->pluck('id'))->update(['content' => "Dodavatel: Beta s.r.o., IČO: 52714069\n"]);
        app(DocumentLinks::class)->refresh($document);
        $this->assertSame([$set => DocumentCounterparty::MANUAL], $this->rowsOf($document), 'The manual choice survives the new identifiers.');

        $this->startUndo($this->author, $batch)->assertOk()->assertJsonPath('data.counts.changed', 1);

        $now = (int) $this->holder('company 52714069');
        $this->assertNotSame($first, $now);
        $this->assertSame([$now => DocumentCounterparty::AUTO], $this->rowsOf($document), 'H9: restoring the automatic partners computes them from the identifiers of today, not those of before the change.');
        $this->assertSame([['source' => 'auto', 'ids' => [$first]], ['source' => 'auto', 'ids' => [$now]]], [$batch->items()->sole()->previous_value, $this->newest()->items()->sole()->written_value], 'The item of the change keeps the partners of before, the item of the undo those it gave.');
    }

    public function test_a_change_is_undone_once_and_an_undo_is_never_undone(): void
    {
        $batch = $this->changed([$this->draft('První')], DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id]);
        $this->startUndo($this->author, $batch)->assertOk();
        $undo = $this->newest();
        $refused = ['message' => 'Tuto změnu nelze vrátit.', 'error' => ['code' => 'undo_not_allowed', 'message' => 'Tuto změnu nelze vrátit.']];
        $body = ['expected_count' => 1, 'fingerprint' => DocumentBatches::fingerprint([$this->draft('X')->id], ['undo_of' => $batch->id])];

        foreach ([$batch, $undo] as $change) {
            $this->postJson('/api/document-batches/preview', ['undo_of' => $change->id])->assertStatus(409)->assertExactJson($refused);
            $this->postJson('/api/document-batches/'.$change->id.'/undo', $body)->assertStatus(409)->assertExactJson($refused);
        }
        $this->author->forceFill(['locale' => 'en'])->save();
        $this->postJson('/api/document-batches/'.$batch->id.'/undo', $body)->assertStatus(409)->assertJsonPath('error.message', 'This change cannot be undone.');

        $this->assertSame(2, DocumentBatch::query()->count());
        $this->getJson('/api/document-batches/'.$undo->id)->assertOk()->assertJsonPath('data.can_undo', false)->assertJsonPath('data.undone_by', null)->assertJsonPath('data.undo_of', $batch->id);
    }

    public function test_a_stopped_undo_can_be_started_again_and_the_documents_it_already_gave_back_are_unchanged(): void
    {
        $documents = [$this->draft('První'), $this->draft('Druhý'), $this->draft('Třetí')];
        $batch = $this->changed($documents, DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id]);
        config(['contexico.document_batches.sync_max' => 2, 'contexico.document_batches.part_size' => 1]);

        $this->startUndo($this->author, $batch)->assertStatus(202)->assertJsonPath('data.status', 'queued')->assertJsonPath('data.waiting', true);
        $first = $this->newest();
        $this->runPart(0);
        $this->assertSame([$this->finance->id, $this->sales->id, $this->sales->id], self::departments($documents));
        $this->postJson('/api/document-batches/'.$first->id.'/stop')->assertOk()->assertJsonPath('data.status', 'stopped');
        $this->assertSame([['changed', 'skipped:stopped', 'skipped:stopped'], null, $batch->id], [self::outcomes($first), $first->fresh()?->active_undo_of, $first->fresh()?->undo_of]);
        $this->getJson('/api/document-batches/'.$batch->id)->assertOk()->assertJsonPath('data.can_undo', true)->assertJsonPath('data.undone_by', null);
        $this->runPart(1);
        $this->assertSame([$this->finance->id, $this->sales->id, $this->sales->id], self::departments($documents), 'The successor of the stopped undo does nothing.');

        $this->assertSame(['total' => 3, 'change' => 2, 'unchanged' => 1], array_intersect_key($this->undoDryRun($this->author, $batch), ['total' => 0, 'change' => 0, 'unchanged' => 0]));
        config(['contexico.document_batches.sync_max' => 50]);
        $this->startUndo($this->author, $batch)->assertOk()->assertJsonPath('data.status', 'done');

        $second = $this->newest();
        $this->assertSame(['unchanged', 'changed', 'changed'], self::outcomes($second), 'The document the stopped undo gave back is unchanged.');
        $this->assertSame([$this->finance->id, $this->finance->id, $this->finance->id], self::departments($documents));
        $this->assertSame([$batch->id, $batch->id], [$second->active_undo_of, $second->undo_of]);
        $this->assertSame([1, 1], [AuditEvent::query()->where('event', 'document_batch.stopped')->count(), AuditEvent::query()->where('event', 'document_batch.undone')->count()]);
    }

    public function test_an_undo_whose_author_may_no_longer_sign_in_fails_and_frees_the_change_for_another_undo(): void
    {
        $documents = [$this->draft('První'), $this->draft('Druhý'), $this->draft('Třetí')];
        $batch = $this->changed($documents, DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id]);
        config(['contexico.document_batches.sync_max' => 2, 'contexico.document_batches.part_size' => 1]);
        $this->startUndo($this->author, $batch)->assertStatus(202)->assertJsonPath('data.status', 'queued');
        $first = $this->newest();
        $this->runPart(0);
        $this->author->forceFill(['must_change_password' => true])->save();

        $this->runPart(1);

        $first->refresh();
        $this->assertSame([DocumentBatch::FAILED, 'actor_inactive', null, $batch->id], [$first->status, $first->error, $first->active_undo_of, $first->undo_of], 'The undo ends failed, so the change it undoes is free again (T1, refinement 12).');
        $this->assertSame([['changed', 'skipped:actor_inactive', 'skipped:actor_inactive'], ['changed' => 1, 'unchanged' => 0, 'skipped' => ['actor_inactive' => 2]]], [self::outcomes($first), $first->counts]);
        $this->assertSame([$this->finance->id, $this->sales->id, $this->sales->id], self::departments($documents));
        $this->assertCount(2, $this->queue->pushed(ApplyDocumentBatch::class), 'No successor after the end.');
        $this->assertSame(['batch_id' => $first->id, 'action' => 'department', 'total' => 3, 'changed' => 1, 'unchanged' => 0, 'skipped' => 2, 'skipped_by_reason' => ['actor_inactive' => 2], 'undo_of' => $batch->id, 'error' => 'actor_inactive'],
            AuditEvent::query()->where('event', 'document_batch.failed')->where('subject_id', $first->id)->sole()->context);
        $this->assertSame(0, AuditEvent::query()->where('event', 'document_batch.undone')->count());

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/document-batches/'.$batch->id)->assertOk()->assertJsonPath('data.can_undo', true)->assertJsonPath('data.undone_by', null);
        config(['contexico.document_batches.sync_max' => 50]);
        $this->startUndo($this->admin, $batch)->assertOk()->assertJsonPath('data.status', 'done');

        $second = $this->newest();
        $this->assertSame([['unchanged', 'changed', 'changed'], $batch->id, $this->admin->id], [self::outcomes($second), $second->active_undo_of, $second->user_id], 'The next undo gives back only the documents left.');
        $this->assertSame([$this->finance->id, $this->finance->id, $this->finance->id], self::departments($documents));
    }

    public function test_a_change_whose_author_may_no_longer_sign_in_stays_done_and_its_undo_needs_its_author_or_an_administrator(): void
    {
        $documents = [$this->draft('První'), $this->draft('Druhý')];
        config(['contexico.document_batches.sync_max' => 1, 'contexico.document_batches.part_size' => 1]);
        $this->startBatch($this->author, self::ticked($documents), DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id])->assertStatus(202);
        $batch = $this->newest();
        $this->runPart(0);
        $this->author->forceFill(['active' => false])->save();

        $this->runPart(1);

        $batch->refresh();
        $this->assertSame([DocumentBatch::DONE, null, ['changed', 'skipped:actor_inactive']], [$batch->status, $batch->error, self::outcomes($batch)], 'Only an undo fails for its author: a change that is no undo ends done (T8).');
        $this->assertSame(1, AuditEvent::query()->where('event', 'document_batch.completed')->where('subject_id', $batch->id)->count());
        $this->startUndo($this->admin, $batch)->assertOk()->assertJsonPath('data.status', 'done')->assertJsonPath('data.counts.changed', 1);
        $this->assertSame([$this->finance->id, $this->finance->id], self::departments($documents));
    }

    public function test_a_large_undo_runs_in_the_queue_with_the_action_of_each_item(): void
    {
        $documents = [$this->draft('První', ['code' => 'A', 'note' => 'a']), $this->draft('Druhý', ['code' => 'B', 'note' => 'b']), $this->draft('Třetí', ['code' => 'C'])];
        $batch = $this->changed($documents, DocumentBatch::FIELD, ['document_type_id' => $this->invoice->id, 'key' => 'note', 'value' => 'hromadně']);
        config(['contexico.document_batches.sync_max' => 1, 'contexico.document_batches.part_size' => 2]);

        $this->startUndo($this->author, $batch)->assertStatus(202)->assertJsonPath('data.status', 'queued');
        $this->assertCount(1, $this->queue->pushed(ApplyDocumentBatch::class));
        $this->runPart(0);
        $this->assertCount(2, $this->queue->pushed(ApplyDocumentBatch::class));
        $this->runPart(1);

        $undo = $this->newest();
        $this->assertSame([DocumentBatch::DONE, ['changed', 'changed', 'changed']], [$undo->status, self::outcomes($undo)]);
        $this->assertSame([['code' => 'A', 'note' => 'a'], ['code' => 'B', 'note' => 'b'], ['code' => 'C']], array_map(fn (Document $document) => $document->fresh()?->metadata, $documents));
        $this->assertSame(1, AuditEvent::query()->where('event', 'document_batch.undone')->where('subject_id', $undo->id)->count());
    }

    public function test_an_undo_is_not_held_by_a_lowered_limit(): void
    {
        $documents = [$this->draft('První'), $this->draft('Druhý'), $this->draft('Třetí')];
        $batch = $this->changed($documents, DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id]);
        app(DocumentBatchSettings::class)->setLimit(Request::create('/'), $this->admin, 1);
        Sanctum::actingAs($this->author);
        $this->postJson('/api/document-batches/preview', ['selection' => self::ticked($documents), 'action' => DocumentBatch::DEPARTMENT, 'value' => ['department_id' => $this->finance->id]])->assertUnprocessable()->assertJsonPath('error.code', 'too_many');

        $this->assertSame(3, $this->undoDryRun($this->author, $batch)['total']);
        $this->startUndo($this->author, $batch)->assertOk()->assertJsonPath('data.total', 3)->assertJsonPath('data.counts.changed', 3);

        $this->assertSame([$this->finance->id, $this->finance->id, $this->finance->id], self::departments($documents), 'The limit of the settings does not apply to an undo (T12).');
    }

    public function test_a_change_that_changed_no_document_cannot_be_undone(): void
    {
        $there = $this->draft('Už tam');
        $there->forceFill(['department_id' => $this->sales->id])->save();
        $unchanged = $this->changed([$there], DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id]);
        $empty = $this->changed([$this->draft('Cizí', owner: $this->other)], DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id]);
        $this->assertSame([['changed' => 0, 'unchanged' => 1, 'skipped' => []], ['changed' => 0, 'unchanged' => 0, 'skipped' => ['forbidden' => 1]]], [$unchanged->fresh()?->counts, $empty->fresh()?->counts]);

        foreach ([$unchanged, $empty] as $batch) {
            $this->postJson('/api/document-batches/preview', ['undo_of' => $batch->id])->assertStatus(409)->assertJsonPath('error.code', 'undo_not_allowed');
            $this->postJson('/api/document-batches/'.$batch->id.'/undo', ['expected_count' => 0, 'fingerprint' => str_repeat('0', 64)])->assertStatus(409)->assertJsonPath('error.code', 'undo_not_allowed');
        }
        $this->assertSame(2, DocumentBatch::query()->count());
    }

    public function test_only_the_author_or_an_administrator_undoes_a_change_and_the_undo_is_in_the_name_of_who_undoes_it(): void
    {
        $documents = [$this->draft('První'), $this->draft('Druhý')];
        $batch = $this->changed($documents, DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id]);

        Sanctum::actingAs($this->other);
        $this->postJson('/api/document-batches/preview', ['undo_of' => $batch->id])->assertNotFound();
        $this->postJson('/api/document-batches/'.$batch->id.'/undo', ['expected_count' => 2, 'fingerprint' => DocumentBatches::fingerprint(self::ticked($documents)['ids'], ['undo_of' => $batch->id])])->assertNotFound();
        $this->postJson('/api/document-batches/preview', ['undo_of' => 999999])->assertNotFound();
        $this->assertSame([$this->sales->id, $this->sales->id], self::departments($documents));
        $this->assertSame([false, true, true], [$batch->undoableBy($this->other), $batch->undoableBy($this->author), $batch->undoableBy($this->admin)], 'The rule itself, behind the 404 of the binding (T10).');

        $this->startUndo($this->admin, $batch)->assertOk()->assertJsonPath('data.user', ['id' => $this->admin->id, 'name' => 'Správce Karel'])->assertJsonPath('data.counts.changed', 2);

        $undo = $this->newest();
        $this->assertSame([$this->finance->id, $this->finance->id], self::departments($documents));
        $this->assertSame([$this->admin->id, $this->admin->id], array_map('intval', AuditEvent::query()->where('event', 'document.updated')->whereIn('id', $undo->items()->pluck('audit_event_id'))->pluck('actor_id')->all()), 'Who undoes is the actor of every document (T8).');
        Sanctum::actingAs($this->author);
        $this->getJson('/api/document-batches/'.$batch->id)->assertOk()->assertJsonPath('data.undone_by', $undo->id);
        $this->getJson('/api/document-batches/'.$undo->id)->assertNotFound();
    }

    public function test_the_dry_run_of_an_undo_names_only_the_documents_the_reader_lists_today(): void
    {
        $contract = DocumentType::factory()->create(['name' => 'Smlouva M31']);
        $documents = [$this->draft('Faktura'), $this->draft('Smlouva', [], type: $contract)];
        $batch = $this->changed($documents, DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id]);
        $role = Role::query()->create(['name' => 'Jen faktury', 'name_key' => 'jen faktury m31', 'all_types' => false, 'sees_all_documents' => true]);
        $role->documentTypes()->sync([$this->invoice->id]);
        $this->author->forceFill(['role_id' => $role->id])->save();
        $this->author->refresh();

        $dryRun = $this->undoDryRun($this->author, $batch);
        $this->assertSame([1, 1, 1, 2, [['id' => $documents[0]->id, 'name' => 'Faktura']], []], [$dryRun['total'], $dryRun['not_found'], $dryRun['change'], $dryRun['expected_count'], $dryRun['samples']['change'], $dryRun['samples']['skipped']]);
        $this->assertStringNotContainsString('Smlouva', (string) json_encode($dryRun));
        $this->startUndo($this->author, $batch)->assertOk()->assertJsonPath('data.counts', ['changed' => 1, 'unchanged' => 0, 'skipped' => ['not_found' => 1]])->assertJsonPath('data.skipped_samples', []);

        $this->assertSame([$this->finance->id, $this->sales->id], self::departments($documents));
    }

    public function test_the_answers_of_an_undo_come_in_the_order_of_t13(): void
    {
        $holder = $this->draft('Držitel');
        $partner = $this->counterpartyOn($holder, 'company 12345678');
        $documents = [$this->draft('První'), $this->draft('Druhý')];
        $batch = $this->changed($documents, DocumentBatch::COUNTERPARTY_SET, ['counterparty_id' => $partner]);
        $right = DocumentBatches::fingerprint(self::ticked($documents)['ids'], ['undo_of' => $batch->id]);
        $send = fn (array $body) => $this->postJson('/api/document-batches/'.$batch->id.'/undo', $body);
        $before = [DocumentBatch::query()->count(), AuditEvent::query()->where('event', 'like', 'document%')->count()];

        $this->app['auth']->forgetGuards();
        $send([])->assertUnauthorized();
        Sanctum::actingAs($this->other);
        $send([])->assertNotFound();
        Sanctum::actingAs($this->author);
        $send([])->assertUnprocessable()->assertJsonValidationErrors(['expected_count', 'fingerprint'])->assertJsonMissingPath('error');
        $send(['expected_count' => '2', 'fingerprint' => 'abc'])->assertUnprocessable()->assertJsonValidationErrors(['expected_count', 'fingerprint']);
        $this->postJson('/api/document-batches/preview', ['undo_of' => 'abc'])->assertUnprocessable()->assertJsonValidationErrors(['undo_of']);
        $this->postJson('/api/document-batches/preview', ['undo_of' => $batch->id, 'selection' => self::ticked($documents)])->assertUnprocessable()->assertJsonPath('errors.undo_of.0', 'Pole vracená změna nelze vyplnit spolu s polem výběr / akce / hodnota.');
        $this->postJson('/api/document-batches', ['undo_of' => $batch->id, 'selection' => self::ticked($documents), 'action' => DocumentBatch::DEPARTMENT, 'value' => ['department_id' => $this->sales->id], 'expected_count' => 2, 'fingerprint' => $right])
            ->assertUnprocessable()->assertJsonValidationErrors(['undo_of']);
        $this->noOurs();
        $this->postJson('/api/document-batches/preview', ['undo_of' => $batch->id])->assertStatus(409)->assertJsonPath('error.code', 'our_company_missing');
        $send(['expected_count' => 2, 'fingerprint' => $right])->assertStatus(409)->assertJsonPath('error.code', 'our_company_missing');
        $this->ours();
        $running = $this->leftBatch($this->other, [$this->draft('Y', owner: $this->other)]);
        $send(['expected_count' => 2, 'fingerprint' => $right])->assertStatus(409)->assertJsonPath('error.code', 'batch_running');
        $send(['expected_count' => 1, 'fingerprint' => $right])->assertStatus(409)->assertJsonPath('error', ['code' => 'batch_running', 'message' => 'Právě probíhá jiná hromadná změna (zpracováno 0 z 1). Zkuste to po jejím dokončení.', 'processed' => 0, 'total' => 1]);
        $this->assertSame(2, $this->undoDryRun($this->author, $batch)['change'], 'The dry run of an undo may run while another change runs.');
        $running->forceFill(['status' => DocumentBatch::DONE])->save();
        $send(['expected_count' => 1, 'fingerprint' => $right])->assertStatus(409)->assertJsonPath('error.code', 'selection_changed');
        $send(['expected_count' => 2, 'fingerprint' => DocumentBatches::fingerprint(self::ticked($documents)['ids'], ['undo_of' => $running->id])])->assertStatus(409)->assertJsonPath('error.code', 'selection_changed');
        $lock = Cache::lock(DocumentBatchStarter::START_LOCK, 30);
        $lock->get();
        try {
            $send(['expected_count' => 2, 'fingerprint' => $right])->assertStatus(409)->assertJsonPath('error.code', 'batch_running')->assertJsonMissingPath('error.total');
        } finally {
            $lock->release();
        }
        $this->assertSame([$before[0] + 1, $before[1]], [DocumentBatch::query()->count(), AuditEvent::query()->where('event', 'like', 'document%')->count()], 'Only the other change was written.');

        $undone = false;
        DB::listen(function (QueryExecuted $query) use ($batch, &$undone) {
            if (! $undone && str_contains($query->sql, 'from `document_batch_items`') && str_contains($query->sql, '`outcome` = ?') && in_array(DocumentBatchItem::CHANGED, $query->bindings, true) && in_array($batch->id, $query->bindings, true)) {
                $undone = true;
                $this->leftBatch($this->other, [$this->draft('Z', owner: $this->other)], DocumentBatch::DONE)->forceFill(['undo_of' => $batch->id, 'active_undo_of' => $batch->id])->save();
            }
        });
        $send(['expected_count' => 2, 'fingerprint' => $right])->assertStatus(409)->assertJsonPath('error.code', 'undo_not_allowed');
        $this->assertTrue($undone, 'Another undo of the change was written after the check without the lock.');
        $this->assertSame(0, DocumentBatch::query()->where('user_id', $this->author->id)->whereNotNull('undo_of')->count(), 'Under the lock of the start the change was found undone: nothing written.');
        $this->assertSame([[$partner => DocumentCounterparty::MANUAL], [$partner => DocumentCounterparty::MANUAL]], [$this->rowsOf($documents[0]), $this->rowsOf($documents[1])]);
        $this->noOurs();
        $send(['expected_count' => 2, 'fingerprint' => $right])->assertStatus(409)->assertJsonPath('error.code', 'undo_not_allowed');
        $this->postJson('/api/document-batches/preview', ['undo_of' => $batch->id])->assertStatus(409)->assertJsonPath('error.code', 'undo_not_allowed');
    }
}
