<?php

namespace Tests\Feature;

use App\Documents\DocumentBatchAction;
use App\Documents\DocumentBatches;
use App\Models\AuditEvent;
use App\Models\Counterparty;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentBatch;
use App\Models\DocumentBatchItem;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\BuildsCounterparties;
use Tests\TestCase;

/**
 * Milestone 31, part B (T5, T13, refinements 5 to 9): the dry run of a bulk change. Every document of the selection
 * goes through the one check of a document and is counted as a change, unchanged or skipped by its reason, with at
 * most 20 names of each ascending by id; a document that already holds the value is unchanged before its metadata is
 * validated. The whole action is checked before any document (the department, the type, the field and the value as
 * the detail validates it, a number as text "1250" too, the business partner and Naše firma), in the order of T13.
 * Nothing is written. The schema of a type version is read once per run.
 */
class DocumentBatchDryRunTest extends TestCase
{
    use BuildsCounterparties, RefreshDatabase;

    private User $author;

    private User $other;

    private Department $finance;

    private Department $sales;

    private Department $closed;

    private DocumentType $invoice;

    private DocumentType $contract;

    protected function setUp(): void
    {
        parent::setUp();
        $this->author = User::factory()->create(['name' => 'Autorka Jana']);
        $this->other = User::factory()->create(['name' => 'Kolega Petr']);
        $this->finance = Department::factory()->create(['name' => 'Účtárna']);
        $this->sales = Department::factory()->create(['name' => 'Obchod']);
        $this->closed = Department::factory()->inactive()->create(['name' => 'Stará pobočka']);
        $this->invoice = DocumentType::factory()->create(['name' => 'Faktura M31', 'counterparties' => true]);
        $this->invoice->defineFields(self::fields(1));
        $this->invoice->replaceFields(self::fields(2));
        $this->invoice->refresh();
        $this->contract = DocumentType::factory()->create(['name' => 'Smlouva M31', 'counterparties' => false]);
        $this->contract->defineFields([['key' => 'code', 'name' => 'Kód', 'data_type' => 'text', 'required' => false, 'options' => null]]);
    }

    /**
     * The fields of Faktura M31: version 1 has the required text code, the number qty, total a number and the choice
     * kind (a, b); version 2 adds the date due and the reference cost, makes total an amount and offers kind c too.
     *
     * @return list<array{key: string, name: string, data_type: string, required: bool, options: list<string>|null}>
     */
    private static function fields(int $version): array
    {
        $fields = [
            ['key' => 'code', 'name' => 'Kód', 'data_type' => 'text', 'required' => true, 'options' => null],
            ['key' => 'qty', 'name' => 'Množství', 'data_type' => 'number', 'required' => false, 'options' => null],
            ['key' => 'total', 'name' => 'Celkem', 'data_type' => $version === 1 ? 'number' : 'amount', 'required' => false, 'options' => null],
            ['key' => 'kind', 'name' => 'Druh', 'data_type' => 'select', 'required' => false, 'options' => $version === 1 ? ['a', 'b'] : ['a', 'b', 'c']],
        ];
        if ($version === 2) {
            $fields[] = ['key' => 'due', 'name' => 'Splatnost', 'data_type' => 'date', 'required' => false, 'options' => null];
            $fields[] = ['key' => 'cost', 'name' => 'Nákladové oddělení', 'data_type' => 'department_ref', 'required' => false, 'options' => null];
        }

        return $fields;
    }

    /**
     * A document of Faktura M31 (or the type) in the version, the state, the department and with the metadata as given.
     *
     * @param  array<string, mixed>  $metadata
     */
    private function document(string $name, array $metadata = ['code' => 'X'], int $version = 2, string $status = 'draft', ?User $owner = null, ?Department $department = null, ?DocumentType $type = null): Document
    {
        $document = Document::factory()->ownedBy($owner ?? $this->author)->create([
            'document_type_id' => ($type ?? $this->invoice)->id, 'type_version' => $version, 'department_id' => ($department ?? $this->finance)->id, 'name' => $name, 'metadata' => $metadata,
        ]);
        $document->forceFill(['status' => $status])->save();

        return $document;
    }

    /**
     * The dry run of the action and value over the ticked documents.
     *
     * @param  list<Document|int>  $documents
     * @param  array<string, mixed>  $value
     * @return TestResponse<Response>
     */
    private function preview(array $documents, string $action, array $value, ?User $user = null): TestResponse
    {
        Sanctum::actingAs($user ?? $this->author);

        return $this->postJson('/api/document-batches/preview', [
            'selection' => ['mode' => 'ids', 'ids' => array_map(fn (Document|int $document) => $document instanceof Document ? $document->id : $document, $documents)],
            'action' => $action, 'value' => $value,
        ]);
    }

    /**
     * The value of a change of a field of Faktura M31.
     *
     * @return array{document_type_id: int, key: string, value: mixed}
     */
    private function field(string $key, mixed $value): array
    {
        return ['document_type_id' => $this->invoice->id, 'key' => $key, 'value' => $value];
    }

    /**
     * The number of rows of everything a change could write.
     *
     * @return array{audit: int, batches: int, items: int, updated: list<string|null>}
     */
    private function written(): array
    {
        return ['audit' => AuditEvent::query()->count(), 'batches' => DocumentBatch::query()->count(), 'items' => DocumentBatchItem::query()->count(),
            'updated' => array_values(array_map(fn (mixed $at) => is_string($at) ? $at : null, DB::table('documents')->orderBy('id')->pluck('updated_at')->all()))];
    }

    public function test_a_change_of_a_field_counts_every_reason_and_finds_documents_holding_the_value_unchanged_before_validating_them(): void
    {
        $change = $this->document('Mění se');
        $holds = $this->document('Už má', ['code' => 'X', 'due' => '2026-12-31']);
        $holdsInvalid = $this->document('Už má, neplatný jinak', ['due' => '2026-12-31']);
        $invalid = $this->document('Chybí kód', ['qty' => 2]);
        $older = $this->document('Starší verze', ['code' => 'X'], 1);
        $inApproval = $this->document('Ve schvalování', status: 'in_approval');
        $approved = $this->document('Schválený', status: 'approved');
        $foreign = $this->document('Cizí', owner: $this->other);
        $contract = $this->document('Smlouva', ['code' => 'S'], 1, type: $this->contract);
        $before = $this->written();

        $answer = $this->preview([$foreign, $contract, $approved, $inApproval, $older, $invalid, $holdsInvalid, $holds, $change, 999999], DocumentBatch::FIELD, $this->field('due', '2026-12-31'))->assertOk();

        $ids = [$change->id, $holds->id, $holdsInvalid->id, $invalid->id, $older->id, $inApproval->id, $approved->id, $foreign->id, $contract->id];
        sort($ids);
        $answer->assertExactJson(['data' => [
            'total' => 9, 'not_found' => 1, 'change' => 1, 'unchanged' => 2,
            'skipped' => ['forbidden' => 1, 'state' => 2, 'other_type' => 1, 'field_missing' => 1, 'other_field_invalid' => 1],
            'samples' => [
                'change' => [['id' => $change->id, 'name' => 'Mění se']],
                'skipped' => [
                    ['id' => $invalid->id, 'name' => 'Chybí kód', 'reason' => 'other_field_invalid'],
                    ['id' => $older->id, 'name' => 'Starší verze', 'reason' => 'field_missing'],
                    ['id' => $inApproval->id, 'name' => 'Ve schvalování', 'reason' => 'state'],
                    ['id' => $approved->id, 'name' => 'Schválený', 'reason' => 'state'],
                    ['id' => $foreign->id, 'name' => 'Cizí', 'reason' => 'forbidden'],
                    ['id' => $contract->id, 'name' => 'Smlouva', 'reason' => 'other_type'],
                ],
            ],
            'expected_count' => 9,
            'fingerprint' => DocumentBatches::fingerprint($ids, ['action' => 'field', 'value' => ['document_type_id' => $this->invoice->id, 'key' => 'due', 'value' => '2026-12-31']]),
        ]]);
        $this->assertSame($before, $this->written(), 'A dry run writes nothing.');
        $this->assertSame(['due' => '2026-12-31'], $holdsInvalid->fresh()?->metadata);
    }

    public function test_a_field_of_another_data_type_or_a_choice_the_version_does_not_know_is_skipped_by_its_own_reason(): void
    {
        $older = $this->document('Starší', ['code' => 'X', 'total' => 1250, 'kind' => 'a'], 1);
        $current = $this->document('Aktuální', ['code' => 'X', 'kind' => 'a']);

        $this->preview([$older, $current], DocumentBatch::FIELD, $this->field('total', ['value' => 1250, 'currency' => 'CZK']))->assertOk()
            ->assertJsonPath('data.change', 1)->assertJsonPath('data.skipped', ['field_type_differs' => 1]);
        $this->preview([$older, $current], DocumentBatch::FIELD, $this->field('kind', 'c'))->assertOk()
            ->assertJsonPath('data.change', 1)->assertJsonPath('data.skipped', ['invalid_value' => 1])->assertJsonPath('data.samples.skipped.0.id', $older->id);
        $this->preview([$older, $current], DocumentBatch::FIELD, $this->field('kind', 'a'))->assertOk()
            ->assertJsonPath('data.change', 0)->assertJsonPath('data.unchanged', 2)->assertJsonPath('data.skipped', []);
        $this->preview([$older, $current], DocumentBatch::FIELD, $this->field('kind', null))->assertOk()->assertJsonPath('data.change', 2);
        $this->preview([$current], DocumentBatch::FIELD, $this->field('qty', null))->assertOk()->assertJsonPath('data.unchanged', 1);
    }

    public function test_the_value_of_a_field_is_checked_before_any_document_as_the_detail_checks_it(): void
    {
        $document = $this->document('Faktura');
        Sanctum::actingAs($this->author);
        $this->putJson('/api/documents/'.$document->id, ['name' => 'Faktura', 'department_id' => $this->finance->id, 'metadata' => ['code' => 'X', 'qty' => '1250']])->assertUnprocessable()->assertJsonValidationErrors(['metadata.qty']);

        foreach ([
            'a number as text, refused like PUT' => [$this->field('qty', '1250'), 'value.value'],
            'an amount as text' => [$this->field('total', ['value' => '1250', 'currency' => 'CZK']), 'value.value.value'],
            'an inactive currency' => [$this->field('total', ['value' => 1250, 'currency' => 'XXX']), 'value.value.currency'],
            'a required field emptied' => [$this->field('code', null), 'value.value'],
            'a date in another format' => [$this->field('due', '31. 12. 2026'), 'value.value'],
            'a choice the current version does not offer' => [$this->field('kind', 'd'), 'value.value'],
            'an inactive department in a reference' => [$this->field('cost', $this->closed->id), 'value.value'],
        ] as $name => [$value, $key]) {
            $this->preview([$document], DocumentBatch::FIELD, $value)->assertUnprocessable()->assertJsonValidationErrors([$key])->assertJsonMissingPath('data');
        }
        $this->preview([$document], DocumentBatch::FIELD, $this->field('qty', 1250))->assertOk()->assertJsonPath('data.change', 1);
        $this->preview([$document], DocumentBatch::FIELD, $this->field('total', ['currency' => 'CZK', 'value' => 1250.5]))->assertOk()
            ->assertJsonPath('data.fingerprint', DocumentBatches::fingerprint([$document->id], ['action' => 'field', 'value' => ['document_type_id' => $this->invoice->id, 'key' => 'total', 'value' => ['value' => 1250.5, 'currency' => 'CZK']]]));
        $this->preview([$document], DocumentBatch::FIELD, $this->field('cost', $this->sales->id))->assertOk()->assertJsonPath('data.change', 1);

        $this->preview([$document], DocumentBatch::FIELD, $this->field('missing', 'x'))->assertUnprocessable()
            ->assertJsonPath('error.code', 'field_unknown')->assertJsonValidationErrors(['value.key' => 'Aktuální verze typu dokumentu toto pole nemá.']);
        $this->preview([$document], DocumentBatch::FIELD, ['document_type_id' => 999999, 'key' => 'code', 'value' => 'x'])->assertUnprocessable()->assertJsonPath('error.code', 'field_type_needed');
        $limited = $this->userOfTypes($this->contract);
        $this->preview([$document], DocumentBatch::FIELD, $this->field('code', 'x'), $limited)->assertUnprocessable()->assertJsonPath('error.code', 'field_type_needed');
        $this->assertSame(0, DocumentBatch::query()->count() + AuditEvent::query()->count());
    }

    public function test_a_change_of_the_department_checks_the_target_and_skips_by_the_policy_and_the_state(): void
    {
        $draft = $this->document('Koncept');
        $rejected = $this->document('Vrácený', status: 'rejected');
        $there = $this->document('Už v obchodě', department: $this->sales);
        $approved = $this->document('Schválený', status: 'approved');
        $foreign = $this->document('Cizí', owner: $this->other);
        $invalidMetadata = $this->document('Neplatná metadata', []);

        $this->preview([$draft, $rejected, $there, $approved, $foreign, $invalidMetadata], DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id])->assertOk()
            ->assertJsonPath('data.change', 3)->assertJsonPath('data.unchanged', 1)->assertJsonPath('data.skipped', ['forbidden' => 1, 'state' => 1]);
        $this->preview([$draft, $foreign, $approved], DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id], User::factory()->admin()->create())->assertOk()
            ->assertJsonPath('data.change', 2)->assertJsonPath('data.skipped', ['state' => 1]);

        foreach ([$this->closed->id, 999999] as $missing) {
            $this->preview([$draft], DocumentBatch::DEPARTMENT, ['department_id' => $missing])->assertUnprocessable()
                ->assertJsonPath('error.code', 'department_inactive')->assertJsonValidationErrors(['value.department_id' => 'Zvolené oddělení neexistuje nebo není aktivní.']);
        }
    }

    public function test_a_change_of_the_business_partners_runs_in_every_state_and_checks_the_partner_and_naše_firma(): void
    {
        $this->ours();
        $off = $this->partyType('Bez partnerů', false);
        $auto = $this->document('Automatický');
        $approved = $this->document('Schválený', status: 'approved');
        $foreign = $this->document('Cizí', owner: $this->other);
        $chosen = $this->document('Už vybraný');
        $switchedOff = $this->partyDocument($off, $this->author, 'Typ bez partnerů');
        $partner = $this->counterpartyOn($auto, 'company 41862739');
        $another = $this->counterpartyOn($foreign, 'company 52714069');
        $this->counterparties()->choose($this->requestBy($this->author), $this->author, $chosen, [$partner]);
        $before = $this->written();

        $this->preview([$auto, $approved, $foreign, $chosen, $switchedOff], DocumentBatch::COUNTERPARTY_SET, ['counterparty_id' => $partner])->assertOk()
            ->assertJsonPath('data.change', 2)->assertJsonPath('data.unchanged', 1)->assertJsonPath('data.skipped', ['forbidden' => 1, 'counterparties_off' => 1]);
        $this->preview([$auto, $approved, $foreign, $chosen, $switchedOff], DocumentBatch::COUNTERPARTY_RESTORE, [])->assertOk()
            ->assertJsonPath('data.change', 1)->assertJsonPath('data.unchanged', 2)->assertJsonPath('data.samples.change', [['id' => $chosen->id, 'name' => 'Už vybraný']]);
        $this->assertSame($before, $this->written(), 'The comparison of the business partners locks and writes nothing.');

        $this->preview([$auto], DocumentBatch::COUNTERPARTY_SET, ['counterparty_id' => 999999])->assertUnprocessable()->assertJsonPath('error.code', 'partner_not_found')
            ->assertJsonValidationErrors(['value.counterparty_id' => 'Tohoto obchodního partnera nevidíte nebo už neexistuje.']);
        $this->preview([$auto], DocumentBatch::COUNTERPARTY_SET, ['counterparty_id' => $another], $this->userOfTypes($this->invoice))->assertOk();
        $limited = $this->userOfTypes($off);
        $this->preview([$auto], DocumentBatch::COUNTERPARTY_SET, ['counterparty_id' => $another], $limited)->assertUnprocessable()->assertJsonPath('error.code', 'partner_not_found');

        $this->ours('41862739', null);
        $this->preview([$auto], DocumentBatch::COUNTERPARTY_SET, ['counterparty_id' => $partner])->assertUnprocessable()->assertJsonPath('error.code', 'ours')
            ->assertJsonPath('error.message', 'Obchodní partner nese identifikátor Naší firmy.');

        $this->noOurs();
        foreach ([[DocumentBatch::COUNTERPARTY_SET, ['counterparty_id' => $partner]], [DocumentBatch::COUNTERPARTY_RESTORE, []]] as [$action, $value]) {
            $this->preview([$auto], $action, $value)->assertStatus(409)->assertExactJson(['message' => 'Obchodní partnery nelze měnit, dokud správce nevyplní Naši firmu.', 'error' => ['code' => 'our_company_missing', 'message' => 'Obchodní partnery nelze měnit, dokud správce nevyplní Naši firmu.']]);
        }
        $this->preview([$auto], DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id])->assertOk();
    }

    public function test_a_merged_business_partner_stands_for_its_target(): void
    {
        $this->ours();
        $admin = User::factory()->admin()->create();
        $document = $this->document('Faktura');
        $target = $this->counterpartyOn($document, 'company 41862739');
        $source = $this->counterpartyOn($this->document('Druhá'), 'company 52714069');
        $this->counterparties()->merge($this->requestBy($admin), $admin, Counterparty::query()->findOrFail($source), Counterparty::query()->findOrFail($target));

        $this->preview([$document], DocumentBatch::COUNTERPARTY_SET, ['counterparty_id' => $source])->assertOk()
            ->assertJsonPath('data.fingerprint', DocumentBatches::fingerprint([$document->id], DocumentBatchAction::toCounterparties([$target])->subject()));
    }

    public function test_at_most_twenty_names_of_each_ascending_and_the_number_comes_from_the_configuration(): void
    {
        $changes = [];
        $foreign = [];
        for ($i = 1; $i <= 22; $i++) {
            $foreign[] = $this->document(sprintf('Cizí %02d', $i), owner: $this->other)->id;
            $changes[] = $this->document(sprintf('Koncept %02d', $i))->id;
        }
        $all = [...array_reverse($changes), ...$foreign];

        $answer = $this->preview($all, DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id])->assertOk()
            ->assertJsonPath('data.total', 44)->assertJsonPath('data.change', 22)->assertJsonPath('data.skipped', ['forbidden' => 22]);
        $this->assertSame(array_slice($changes, 0, 20), $answer->json('data.samples.change.*.id'));
        $this->assertSame(array_slice($foreign, 0, 20), $answer->json('data.samples.skipped.*.id'));
        $this->assertSame(['forbidden'], array_values(array_unique((array) $answer->json('data.samples.skipped.*.reason'))));

        config(['contexico.document_batches.samples' => 3]);
        $this->preview($all, DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id])->assertOk()
            ->assertJsonCount(3, 'data.samples.change')->assertJsonCount(3, 'data.samples.skipped');
        $this->assertSame(20, (require config_path('contexico.php'))['document_batches']['samples']);
    }

    public function test_the_schema_of_a_type_version_is_read_once_per_run(): void
    {
        $documents = [];
        for ($i = 0; $i < 6; $i++) {
            $documents[] = $this->document("Verze 2 $i");
            $documents[] = $this->document("Verze 1 $i", ['code' => 'X', 'kind' => 'b'], 1);
        }
        $fieldQueries = 0;
        DB::listen(function (QueryExecuted $query) use (&$fieldQueries) {
            if (str_contains($query->sql, 'document_type_fields')) {
                $fieldQueries++;
            }
        });

        $this->preview($documents, DocumentBatch::FIELD, $this->field('kind', 'a'))->assertOk()->assertJsonPath('data.change', 12);

        $this->assertSame(2, $fieldQueries, 'Versions 1 and 2 of the type, each once, the check of the whole action included.');
    }

    public function test_the_errors_come_in_the_order_of_t13(): void
    {
        $this->noOurs();
        $draft = $this->document('Koncept');
        Sanctum::actingAs($this->author);
        $send = fn (array $body) => $this->postJson('/api/document-batches/preview', $body);

        $send(['selection' => ['mode' => 'ids', 'ids' => [$draft->id]], 'action' => DocumentBatch::COUNTERPARTY_SET, 'value' => []])->assertUnprocessable()
            ->assertJsonValidationErrors(['value.counterparty_id'])->assertJsonMissingPath('error');
        $send(['selection' => ['mode' => 'filter', 'filter' => []], 'action' => DocumentBatch::COUNTERPARTY_RESTORE, 'value' => []])->assertStatus(409)->assertJsonPath('error.code', 'our_company_missing');
        $send(['selection' => ['mode' => 'filter', 'filter' => ['q' => 'x', 'typo' => '1']], 'action' => DocumentBatch::COUNTERPARTY_RESTORE, 'value' => []])->assertStatus(409);
        $send(['selection' => ['mode' => 'filter', 'filter' => []], 'action' => DocumentBatch::DEPARTMENT, 'value' => ['department_id' => $this->closed->id]])->assertUnprocessable()->assertJsonPath('error.code', 'criteria_empty');
        $send(['selection' => ['mode' => 'filter', 'filter' => ['department_id' => true]], 'action' => DocumentBatch::DEPARTMENT, 'value' => ['department_id' => $this->closed->id]])->assertUnprocessable()
            ->assertJsonValidationErrors(['selection.filter.department_id'])->assertJsonMissingValidationErrors(['value.department_id']);
        $send(['selection' => ['mode' => 'filter', 'filter' => ['department_id' => (string) $this->finance->id]], 'action' => DocumentBatch::DEPARTMENT, 'value' => ['department_id' => $this->closed->id]])->assertUnprocessable()->assertJsonPath('error.code', 'department_inactive');
        $send(['selection' => ['mode' => 'filter', 'filter' => ['department_id' => (string) $this->finance->id]], 'action' => DocumentBatch::DEPARTMENT, 'value' => ['department_id' => $this->sales->id]])->assertOk()->assertJsonPath('data.change', 1);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: list<string>}>
     */
    public static function shapes(): array
    {
        return [
            'nothing' => [[], ['selection', 'selection.mode', 'action', 'value']],
            'an unknown mode' => [['selection' => ['mode' => 'all'], 'action' => 'department', 'value' => ['department_id' => 1]], ['selection.mode']],
            'no ids' => [['selection' => ['mode' => 'ids', 'ids' => []], 'action' => 'department', 'value' => ['department_id' => 1]], ['selection.ids']],
            'ids as text' => [['selection' => ['mode' => 'ids', 'ids' => ['1']], 'action' => 'department', 'value' => ['department_id' => 1]], ['selection.ids.0']],
            'the same id twice' => [['selection' => ['mode' => 'ids', 'ids' => [1, 1]], 'action' => 'department', 'value' => ['department_id' => 1]], ['selection.ids.0', 'selection.ids.1']],
            'a zero id' => [['selection' => ['mode' => 'ids', 'ids' => [0]], 'action' => 'department', 'value' => ['department_id' => 1]], ['selection.ids.0']],
            'over the highest limit' => [['selection' => ['mode' => 'ids', 'ids' => range(1, 1001)], 'action' => 'department', 'value' => ['department_id' => 1]], ['selection.ids']],
            'over the highest limit, refused by its size alone' => [['selection' => ['mode' => 'ids', 'ids' => ['x', ...range(1, 1000), 1]], 'action' => 'department', 'value' => ['department_id' => 1]], ['selection.ids']],
            'at the highest limit, every id checked' => [['selection' => ['mode' => 'ids', 'ids' => ['x', ...range(2, 999), 2]], 'action' => 'department', 'value' => ['department_id' => 1]], ['selection.ids.0', 'selection.ids.1', 'selection.ids.999']],
            'a filter that is no object' => [['selection' => ['mode' => 'filter', 'filter' => 'x'], 'action' => 'department', 'value' => ['department_id' => 1]], ['selection.filter']],
            'a zone that is no text' => [['selection' => ['mode' => 'filter', 'filter' => ['status' => 'draft'], 'tz' => 5], 'action' => 'department', 'value' => ['department_id' => 1]], ['selection.tz']],
            'an action outside R1' => [['selection' => ['mode' => 'ids', 'ids' => [1]], 'action' => 'submit', 'value' => []], ['action']],
            'a department as text' => [['selection' => ['mode' => 'ids', 'ids' => [1]], 'action' => 'department', 'value' => ['department_id' => '1']], ['value.department_id']],
            'a field without its parts' => [['selection' => ['mode' => 'ids', 'ids' => [1]], 'action' => 'field', 'value' => []], ['value.document_type_id', 'value.key', 'value.value']],
            'a business partner as text' => [['selection' => ['mode' => 'ids', 'ids' => [1]], 'action' => 'counterparty_set', 'value' => ['counterparty_id' => '7']], ['value.counterparty_id']],
            'no value' => [['selection' => ['mode' => 'ids', 'ids' => [1]], 'action' => 'counterparty_restore'], ['value']],
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  list<string>  $errors
     */
    #[DataProvider('shapes')]
    public function test_the_shape_of_the_request_is_refused_under_its_keys_in_czech(array $body, array $errors): void
    {
        Sanctum::actingAs($this->author);

        $answer = $this->postJson('/api/document-batches/preview', $body)->assertUnprocessable()->assertJsonValidationErrors($errors);

        $this->assertSame([], array_values(array_diff(array_keys((array) $answer->json('errors')), $errors)), 'Only the parts given.');
        $this->assertSame(0, DocumentBatch::query()->count());
    }

    public function test_the_messages_name_the_parts_of_the_request_in_both_languages(): void
    {
        Sanctum::actingAs($this->author);
        $body = ['selection' => ['mode' => 'ids', 'ids' => []], 'action' => 'submit', 'value' => []];

        $this->assertSame(['selection.ids' => ['Pole vybrané doklady je povinné.'], 'action' => ['Vybraná hodnota pole akce není platná.']], $this->postJson('/api/document-batches/preview', $body)->assertUnprocessable()->json('errors'));
        $this->author->forceFill(['locale' => 'en'])->save();
        $this->assertSame(['selection.ids' => ['The selected documents field is required.'], 'action' => ['The selected action is invalid.']], $this->postJson('/api/document-batches/preview', $body)->assertUnprocessable()->json('errors'));
        $this->postJson('/api/document-batches/preview', ['selection' => ['mode' => 'ids', 'ids' => [999999]], 'action' => 'department', 'value' => ['department_id' => $this->closed->id]])->assertUnprocessable()
            ->assertJsonPath('error.message', 'The chosen department does not exist or is not active.');
    }
}
