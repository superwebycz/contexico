<?php

namespace Tests\Feature;

use App\Documents\DocumentBatchAction;
use App\Documents\DocumentBatches;
use App\Documents\DocumentBatchException;
use App\Documents\DocumentBatchRules;
use App\Documents\DocumentBatchVerdict;
use App\Enums\DocumentBatchReason;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentBatch;
use App\Models\DocumentCounterparty;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use Tests\Concerns\BuildsCounterparties;
use Tests\TestCase;

/**
 * Milestone 31, part B (T5, T7, T12): the one check of a document that the dry run and the processing under the lock of
 * the document both call. What changes between the checks of the whole action and a document is found per document:
 * a department deactivated meanwhile (department_inactive), a business partner gone or holding an identifier of Naše
 * firma meanwhile (partner_unavailable, ours). An undo (expecting() the value the change wrote) finds a document that no
 * longer holds it changed_since, before any validation, and an emptied required field required_field; a document that
 * already has the value before the change is unchanged. The verdict of a change carries the value before, the value
 * written and, for a field, the whole metadata normalized.
 */
class DocumentBatchRulesTest extends TestCase
{
    use BuildsCounterparties, RefreshDatabase;

    private User $author;

    private Department $finance;

    private Department $sales;

    private DocumentType $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->author = User::factory()->create();
        $this->finance = Department::factory()->create(['name' => 'Účtárna']);
        $this->sales = Department::factory()->create(['name' => 'Obchod']);
        $this->invoice = DocumentType::factory()->create(['name' => 'Faktura M31', 'counterparties' => true]);
        $this->invoice->defineFields([
            ['key' => 'code', 'name' => 'Kód', 'data_type' => 'text', 'required' => true, 'options' => null],
            ['key' => 'note', 'name' => 'Poznámka', 'data_type' => 'text', 'required' => false, 'options' => null],
            ['key' => 'total', 'name' => 'Celkem', 'data_type' => 'amount', 'required' => false, 'options' => null],
        ]);
    }

    /**
     * A fresh instance of the rules, as one run has.
     */
    private function rules(): DocumentBatchRules
    {
        return app(DocumentBatchRules::class);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function document(array $metadata = ['code' => 'X'], ?Department $department = null, string $status = 'draft'): Document
    {
        $document = Document::factory()->ownedBy($this->author)->create(['document_type_id' => $this->invoice->id, 'type_version' => $this->invoice->version, 'department_id' => ($department ?? $this->finance)->id, 'metadata' => $metadata]);
        $document->forceFill(['status' => $status])->save();

        return $document->fresh() ?? $document;
    }

    /**
     * The outcome of the check as "outcome" or "skipped:reason".
     */
    private static function outcome(DocumentBatchVerdict $verdict): string
    {
        return $verdict->reason === null ? $verdict->outcome : 'skipped:'.$verdict->reason->value;
    }

    public function test_a_department_deactivated_after_the_check_of_the_whole_action_skips_the_documents_not_yet_in_it(): void
    {
        $rules = $this->rules();
        $action = $rules->action($this->author, DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id]);
        $elsewhere = $this->document();
        $there = $this->document(department: $this->sales);

        $change = $rules->check($this->author, $elsewhere, $action);
        $this->assertSame(['change', $this->finance->id, $this->sales->id, null], [$change->outcome, $change->previous, $change->written, $change->metadata]);
        $this->sales->forceFill(['active' => false])->save();

        $this->assertSame('skipped:department_inactive', self::outcome($rules->check($this->author, $elsewhere, $action)));
        $this->assertSame('unchanged', self::outcome($rules->check($this->author, $there, $action)), 'A document already in it holds the value.');
    }

    public function test_the_verdict_of_a_change_of_a_field_carries_the_value_before_the_value_written_and_the_metadata_normalized(): void
    {
        $rules = $this->rules();
        $document = $this->document(['note' => 'stará', 'code' => 'X']);
        $amount = $rules->action($this->author, DocumentBatch::FIELD, ['document_type_id' => $this->invoice->id, 'key' => 'total', 'value' => ['currency' => 'CZK', 'value' => 1250]]);
        $this->assertSame(['value' => 1250, 'currency' => 'CZK'], $amount->fieldValue(), 'The value of the action in its stored form.');

        $verdict = $rules->check($this->author, $document, $amount);
        $this->assertSame([DocumentBatchVerdict::CHANGE, null, ['value' => 1250, 'currency' => 'CZK']], [$verdict->outcome, $verdict->previous, $verdict->written]);
        $this->assertSame(['code' => 'X', 'note' => 'stará', 'total' => ['value' => 1250, 'currency' => 'CZK']], $verdict->metadata, 'In the order of the fields of the version.');

        $cleared = $rules->check($this->author, $document, $rules->action($this->author, DocumentBatch::FIELD, ['document_type_id' => $this->invoice->id, 'key' => 'note', 'value' => null]));
        $this->assertSame(['stará', null, ['code' => 'X']], [$cleared->previous, $cleared->written, $cleared->metadata], 'Clearing an optional field removes its key.');
    }

    public function test_a_business_partner_gone_or_holding_an_identifier_of_naše_firma_after_the_check_of_the_whole_action_is_found_per_document(): void
    {
        $this->ours();
        $document = $this->document();
        $other = $this->document();
        $partner = $this->counterpartyOn($document, 'company 41862739');
        $rules = $this->rules();
        $action = $rules->action($this->author, DocumentBatch::COUNTERPARTY_SET, ['counterparty_id' => $partner]);
        $this->assertSame([$partner], $action->counterpartyIds());
        $this->assertSame('change', self::outcome($rules->check($this->author, $other, $action)));

        $this->ours('41862739', null);
        $fresh = $this->rules();
        $this->assertSame('skipped:ours', self::outcome($fresh->check($this->author, $other, $action)));

        $this->ours();
        DB::table('document_counterparties')->where('counterparty_id', $partner)->delete();
        DB::table('counterparty_identifiers')->where('counterparty_id', $partner)->delete();
        DB::table('counterparties')->where('id', $partner)->delete();
        $gone = $this->rules();
        $this->assertSame('skipped:partner_unavailable', self::outcome($gone->check($this->author, $other, $action)));
        $this->assertSame('skipped:partner_unavailable', self::outcome($gone->check($this->author, $document, $action)), 'Checked once per choice and run.');

        $this->assertThrows(fn () => $this->rules()->action($this->author, DocumentBatch::COUNTERPARTY_SET, ['counterparty_id' => $partner]), DocumentBatchException::class);
    }

    public function test_an_undo_of_the_department_gives_back_only_documents_that_still_hold_what_the_change_wrote(): void
    {
        $rules = $this->rules();
        $undo = DocumentBatchAction::toDepartment($this->finance->id)->expecting($this->sales->id);
        $third = Department::factory()->create();

        $this->assertTrue($undo->isUndo());
        $this->assertSame($this->sales->id, $undo->expected());
        $this->assertSame('change', self::outcome($rules->check($this->author, $this->document(department: $this->sales), $undo)));
        $this->assertSame('unchanged', self::outcome($rules->check($this->author, $this->document(), $undo)), 'Already back, by an earlier stopped undo.');
        $this->assertSame('skipped:changed_since', self::outcome($rules->check($this->author, $this->document(department: $third), $undo)));
        $this->assertSame('skipped:state', self::outcome($rules->check($this->author, $this->document(department: $this->sales, status: 'approved'), $undo)));
        $this->finance->forceFill(['active' => false])->save();
        $this->assertSame('skipped:department_inactive', self::outcome($rules->check($this->author, $this->document(department: $this->sales), $undo)), 'Refinement 13: the department of before is no longer active.');
    }

    public function test_an_undo_of_a_field_gives_back_only_documents_that_still_hold_what_the_change_wrote(): void
    {
        $rules = $this->rules();
        $code = $this->invoice->fieldsAtVersion($this->invoice->version)->where('key', 'code')->firstOrFail();
        $note = $this->invoice->fieldsAtVersion($this->invoice->version)->where('key', 'note')->firstOrFail();
        $backToEmpty = DocumentBatchAction::toFieldValue($this->invoice, $note, null)->expecting('nová');

        $this->assertSame('change', self::outcome($rules->check($this->author, $this->document(['code' => 'X', 'note' => 'nová']), $backToEmpty)));
        $this->assertSame('unchanged', self::outcome($rules->check($this->author, $this->document(['code' => 'X']), $backToEmpty)));
        $this->assertSame('skipped:changed_since', self::outcome($rules->check($this->author, $this->document(['code' => 'X', 'note' => 'ručně']), $backToEmpty)));
        $this->assertSame('skipped:changed_since', self::outcome($rules->check($this->author, $this->document(['note' => 'ručně']), $backToEmpty)), 'Before any validation.');
        $this->assertSame('skipped:other_field_invalid', self::outcome($rules->check($this->author, $this->document(['note' => 'nová']), $backToEmpty)));

        $requiredBack = DocumentBatchAction::toFieldValue($this->invoice, $code, null)->expecting('Y');
        $this->assertSame('skipped:required_field', self::outcome($rules->check($this->author, $this->document(['code' => 'Y']), $requiredBack)));
        $this->assertSame('skipped:invalid_value', self::outcome($rules->check($this->author, $this->document(['code' => 'Y']), DocumentBatchAction::toFieldValue($this->invoice, $code, null))), 'Not an undo: the value does not fit.');
    }

    public function test_an_undo_of_the_business_partners_gives_back_the_choice_of_before_or_the_automatic_ones(): void
    {
        $this->ours();
        $request = $this->requestBy($this->author);
        $first = $this->document();
        $second = $this->document();
        $partner = $this->counterpartyOn($first, 'company 41862739');
        $other = $this->counterpartyOn($second, 'company 52714069');
        $rules = $this->rules();
        $written = ['source' => DocumentCounterparty::MANUAL, 'ids' => [$partner]];

        $backToAutomatic = DocumentBatchAction::toAutomaticCounterparties()->expecting($written);
        $stillChosen = $this->document();
        $this->counterparties()->choose($request, $this->author, $stillChosen, [$partner]);
        $chosenSince = $this->document();
        $this->counterparties()->choose($request, $this->author, $chosenSince, [$other]);
        $this->assertSame('change', self::outcome($rules->check($this->author, $stillChosen, $backToAutomatic)));
        $this->assertSame('skipped:changed_since', self::outcome($rules->check($this->author, $chosenSince, $backToAutomatic)));
        $this->assertSame('unchanged', self::outcome($rules->check($this->author, $first, $backToAutomatic)), 'No manual choice: already automatic.');

        $backToChoice = DocumentBatchAction::toCounterparties([$other, $partner])->expecting(['source' => DocumentCounterparty::AUTO, 'ids' => [$partner]]);
        $this->assertSame(['counterparty_ids' => [min($partner, $other), max($partner, $other)]], $backToChoice->value);
        $this->assertSame('change', self::outcome($rules->check($this->author, $first, $backToChoice)));
        $this->assertSame('skipped:changed_since', self::outcome($rules->check($this->author, $stillChosen, $backToChoice)), 'A manual choice came after the automatic ones.');
        $both = $this->document();
        $this->counterparties()->choose($request, $this->author, $both, [$partner, $other]);
        $this->assertSame('unchanged', self::outcome($rules->check($this->author, $both, $backToChoice)));
        $this->assertSame('skipped:changed_since', self::outcome($rules->check($this->author, $stillChosen, DocumentBatchAction::toCounterparties([$other])->expecting('broken'))), 'A written value it cannot read is no automatic one.');
    }

    public function test_the_check_runs_the_same_on_the_row_the_processing_locks(): void
    {
        $this->ours();
        $document = $this->document();
        $partner = $this->counterpartyOn($document, 'company 41862739');
        $rules = $this->rules();
        $action = $rules->action($this->author, DocumentBatch::COUNTERPARTY_SET, ['counterparty_id' => $partner]);

        $outcome = DB::transaction(function () use ($rules, $action, $document) {
            $locked = app(DocumentBatches::class)->lockForChange($this->author, $document->id);
            $this->assertInstanceOf(Document::class, $locked);

            return self::outcome($rules->check($this->author, $locked, $action));
        });

        $this->assertSame('change', $outcome);
        $this->assertSame([], DB::table('document_counterparties')->where('document_id', $document->id)->where('source', DocumentCounterparty::MANUAL)->pluck('counterparty_id')->all(), 'The check writes nothing.');
    }

    public function test_an_action_answers_only_for_what_it_changes(): void
    {
        $department = DocumentBatchAction::toDepartment(3);
        $restore = DocumentBatchAction::toAutomaticCounterparties();

        $this->assertSame(['action' => 'department', 'value' => ['department_id' => 3]], $department->subject());
        $this->assertSame(['action' => 'counterparty_restore', 'value' => []], $restore->subject());
        $this->assertSame([], $restore->counterpartyIds());
        $this->assertFalse($department->isUndo());
        $this->assertNull($department->expected());
        $this->assertNull($department->fieldValue());
        foreach ([fn () => $restore->departmentId(), fn () => $department->type(), fn () => $department->field(), fn () => DocumentBatchAction::toCounterparties([])] as $wrong) {
            $this->assertThrows($wrong, LogicException::class);
        }
        $this->assertThrows(fn () => $this->rules()->action($this->author, 'submit', []), InvalidArgumentException::class);
        $this->assertSame([DocumentBatchReason::Forbidden, DocumentBatchReason::State], array_slice(DocumentBatchReason::cases(), 0, 2));
    }
}
