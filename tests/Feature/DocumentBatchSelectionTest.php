<?php

namespace Tests\Feature;

use App\Documents\DocumentBatchAction;
use App\Documents\DocumentBatches;
use App\Documents\DocumentBatchException;
use App\Documents\DocumentBatchSettings;
use App\Documents\DocumentLinks;
use App\Documents\DocumentListCriteria;
use App\Documents\ListStatementCap;
use App\Models\AuditEvent;
use App\Models\Document;
use App\Models\DocumentBatch;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\BuildsDocumentFilterCases;
use Tests\Concerns\DocumentFilterCases;
use Tests\TestCase;

/**
 * Milestone 31, part B (T4, refinements 2 and 3, P0-T1, H13, H14): the selection of a bulk change against the
 * verification set of milestone 26, for the administrator and for the user of the role with only Faktura who sees only
 * own documents. Ticked ids count the documents the user does not find in the list without naming them; every
 * document by a filter is exactly the list GET /api/documents gives with the same criteria and zone (the fingerprint of
 * the dry run covers the same ids), the anchor and the date of the dashboard included; an empty filter, a searched
 * text, an unknown key, a value of another JSON type and a selection over the limit are refused, a hidden group, anchor
 * or business partner answers 404, and a slow filter of a field 503. The clock stands on 30 November 2026, 20:00 UTC:
 * already December in Pacific/Kiritimati.
 */
class DocumentBatchSelectionTest extends TestCase
{
    use BuildsDocumentFilterCases, RefreshDatabase;

    private DocumentFilterCases $cases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-30 20:00:00', 'UTC'));
        $this->cases = $this->buildDocumentFilterCases();
        DB::table('documents')->where('id', $this->cases->id('own-old-choice'))->update(['created_at' => '2026-11-30 09:00:00']);
    }

    /**
     * The dry run of the change of the department to Účtárna for the selection.
     *
     * @param  array<string, mixed>  $selection
     * @return TestResponse<Response>
     */
    private function preview(User $user, array $selection): TestResponse
    {
        Sanctum::actingAs($user);

        return $this->postJson('/api/document-batches/preview', ['selection' => $selection, 'action' => DocumentBatch::DEPARTMENT, 'value' => ['department_id' => $this->cases->department->id]]);
    }

    /**
     * The ids of GET /api/documents for the user with the criteria and the zone, ascending.
     *
     * @param  array<string, mixed>  $criteria
     * @return list<int>
     */
    private function listed(User $user, array $criteria, ?string $tz): array
    {
        Sanctum::actingAs($user);
        $ids = array_map('intval', (array) $this->getJson('/api/documents?'.http_build_query([...$criteria, ...($tz === null ? [] : ['tz' => $tz]), 'sort' => 'id', 'per_page' => 100]))->assertOk()->json('data.*.id'));

        return array_values($ids);
    }

    /**
     * The ids the selection by the filter chooses, read through the service, and checked against the dry run: the same
     * total and the fingerprint of exactly these ids.
     *
     * @param  array<string, mixed>  $criteria
     * @return list<int>
     */
    private function chosen(User $user, array $criteria, ?string $tz): array
    {
        $ids = app(DocumentBatches::class)->selectFilter(DocumentListCriteria::forBatch($criteria, $user, $tz), DocumentBatchSettings::MAX_LIMIT)->ids;
        $this->preview($user, ['mode' => 'filter', 'filter' => $criteria, 'tz' => $tz])->assertOk()
            ->assertJsonPath('data.total', count($ids))->assertJsonPath('data.expected_count', count($ids))->assertJsonPath('data.not_found', 0)
            ->assertJsonPath('data.fingerprint', DocumentBatches::fingerprint($ids, DocumentBatchAction::toDepartment($this->cases->department->id)->subject()));

        return $ids;
    }

    public function test_every_document_by_a_filter_is_exactly_the_list_with_the_same_criteria_and_zone(): void
    {
        $c = $this->cases;
        $fields = ['supplier' => ['equals' => 'Netkraj Studio s.r.o.'], 'payment' => ['value' => 'transfer']];
        $sets = [
            'type' => ['document_type_id' => (string) $c->invoice->id],
            'group with one type and fields' => ['group_id' => (string) $c->oneTypeGroup->id, 'document_type_id' => (string) $c->invoice->id, 'fields' => $fields],
            'department and status' => ['department_id' => (string) $c->department->id, 'status' => 'draft'],
            'business partner and a period' => ['counterparty_id' => (string) $c->visibleCounterparty, 'created_period' => 'this_month'],
            'without a business partner and links' => ['linked' => 'without', 'counterparty_id' => 'none'],
            'a period of the zone' => ['created_period' => 'this_month'],
            'a range of days' => ['created_from' => '2026-11-30', 'created_to' => '2026-11-30'],
            'whole numbers as JSON numbers' => ['document_type_id' => $c->invoice->id],
            'an empty value next to a condition' => ['department_id' => (string) $c->department->id, 'status' => null, 'linked' => ''],
            'the options of a text without the text' => ['department_id' => (string) $c->department->id, 'literal' => '1', 'only_type' => (string) $c->invoice->id],
        ];

        $chosen = [];
        foreach ($c->users() as $who => $user) {
            foreach ($sets as $name => $criteria) {
                foreach ([null, 'Europe/Prague', 'Pacific/Kiritimati'] as $tz) {
                    $ids = $this->chosen($user, $criteria, $tz);
                    $this->assertSame($this->listed($user, $criteria, $tz), $ids, "$name, $who, ".($tz ?? 'UTC').': the same documents as the list.');
                    $chosen["$name|$who|".($tz ?? 'UTC')] = $c->caseNames($ids);
                }
            }
        }

        $at = fn (string $name, string $who, string $tz): ?string => $chosen["$name|$who|$tz"] ?? null;
        $this->assertSame(['own-current own-old-choice own-closed-department', 'own-current own-old-choice own-closed-department', 'own-current own-closed-department'],
            [$at('a period of the zone', 'role', 'UTC'), $at('a period of the zone', 'role', 'Europe/Prague'), $at('a period of the zone', 'role', 'Pacific/Kiritimati')], 'On 30 November 20:00 UTC: November in UTC and Prague, December in Kiritimati.');
        $this->assertSame('own-current own-old-choice own-closed-department', $at('a range of days', 'role', 'UTC'));
        $this->assertSame('own-old-choice', $at('a range of days', 'role', 'Pacific/Kiritimati'), 'The documents of 20:00 UTC fall on 1 December in Kiritimati.');
        $this->assertSame('own-current', $at('group with one type and fields', 'role', 'UTC'));
        $this->assertSame('own-current colleague', $at('group with one type and fields', 'admin', 'UTC'));
        $this->assertSame($at('type', 'role', 'UTC'), $at('whole numbers as JSON numbers', 'role', 'UTC'), 'A JSON number of an id is read as the same id (H13).');
        $this->assertNotNull($at('type', 'role', 'UTC'));
    }

    public function test_the_anchor_and_the_date_of_the_dashboard_narrow_the_selection_like_the_list(): void
    {
        $c = $this->cases;
        app(DocumentLinks::class)->link($this->requestBy($c->accountant), $c->accountant, $c->documents['own-current'], $c->documents['own-closed-department']);
        app(DocumentLinks::class)->link($this->requestBy($c->admin), $c->admin, $c->documents['own-current'], $c->documents['admin-invoice']);
        DB::table('documents')->where('id', $c->id('own-closed-department'))->update(['created_at' => '2026-11-20 09:00:00']);

        foreach ($c->users() as $who => $user) {
            foreach ([['related_to' => (string) $c->id('own-current')], ['created_after' => '2026-11-25T00:00:00Z'], ['related_to' => (string) $c->id('own-current'), 'created_after' => '2026-11-25T00:00:00Z']] as $criteria) {
                $this->assertSame($this->listed($user, $criteria, 'Europe/Prague'), $this->chosen($user, $criteria, 'Europe/Prague'), "$who: ".json_encode($criteria));
            }
        }
        $this->assertSame('own-closed-department', $c->caseNames($this->chosen($c->accountant, ['related_to' => (string) $c->id('own-current')], null)), 'The role sees only its own linked document.');
        $this->assertSame('own-closed-department admin-invoice', $c->caseNames($this->chosen($c->admin, ['related_to' => (string) $c->id('own-current')], null)));
        $this->assertSame('own-current own-old-choice', $c->caseNames($this->chosen($c->accountant, ['created_after' => '2026-11-25T00:00:00Z'], null)));
    }

    public function test_ticked_ids_count_what_the_user_does_not_find_and_never_name_it(): void
    {
        $c = $this->cases;
        $ids = [$c->id('own-closed-department'), $c->id('colleague'), $c->id('own-current'), $c->id('order'), 999999];

        $answer = $this->preview($c->accountant, ['mode' => 'ids', 'ids' => $ids])->assertOk()
            ->assertJsonPath('data.total', 2)->assertJsonPath('data.not_found', 3)->assertJsonPath('data.expected_count', 2)->assertJsonPath('data.change', 1)->assertJsonPath('data.unchanged', 1)
            ->assertJsonPath('data.fingerprint', DocumentBatches::fingerprint([$c->id('own-current'), $c->id('own-closed-department')], DocumentBatchAction::toDepartment($c->department->id)->subject()));
        $this->assertSame([['id' => $c->id('own-closed-department'), 'name' => 'Faktura Datavir servis']], $answer->json('data.samples.change'));
        foreach (['Faktura Netkraj monitory', 'Objednávka Netkraj židle'] as $hidden) {
            $this->assertStringNotContainsString($hidden, (string) $answer->getContent(), 'A document outside the list of the user is only counted.');
        }
        $this->assertSame([], array_values(array_intersect([$c->id('colleague'), $c->id('order'), 999999], array_map('intval', (array) $answer->json('data.samples.*.*.id')))));

        $this->preview($c->admin, ['mode' => 'ids', 'ids' => $ids])->assertOk()->assertJsonPath('data.total', 4)->assertJsonPath('data.not_found', 1);
    }

    public function test_an_author_whose_role_no_longer_lists_the_type_finds_the_own_document_only_as_not_found(): void
    {
        $c = $this->cases;
        $own = $c->documents['own-current'];
        $c->invoiceRole->documentTypes()->sync([$c->contract->id]);

        Sanctum::actingAs($c->accountant);
        $this->getJson('/api/documents/'.$own->id)->assertOk();
        $this->assertTrue($c->accountant->can('update', $own), 'The detail still lets the author change it (H14).');
        $this->preview($c->accountant, ['mode' => 'ids', 'ids' => [$own->id]])->assertOk()
            ->assertJsonPath('data.total', 0)->assertJsonPath('data.not_found', 1)->assertJsonPath('data.samples', ['change' => [], 'skipped' => []]);
        $this->assertStringNotContainsString($own->name, (string) $this->preview($c->accountant, ['mode' => 'ids', 'ids' => [$own->id]])->getContent());
        $selection = app(DocumentBatches::class)->selectIds($c->accountant->fresh() ?? $c->accountant, [$own->id], 100);
        $this->assertSame([[], 1], [$selection->ids, $selection->notFound], 'The selection takes the list, not what the user may open: the document is no item of a change.');
    }

    public function test_a_selection_exactly_at_the_limit_is_accepted(): void
    {
        $c = $this->cases;
        app(DocumentBatchSettings::class)->setLimit(Request::create('/'), $c->admin, 6);
        $ids = array_map(fn (Document $document) => $document->id, array_values(array_filter($c->documents, fn (Document $document) => $document->document_type_id === $c->invoice->id)));

        $this->preview($c->admin, ['mode' => 'filter', 'filter' => ['document_type_id' => (string) $c->invoice->id]])->assertOk()->assertJsonPath('data.expected_count', 6);
        $this->preview($c->admin, ['mode' => 'ids', 'ids' => array_slice($ids, 0, 6)])->assertOk();

        app(DocumentBatchSettings::class)->setLimit(Request::create('/'), $c->admin, 5);
        $this->preview($c->admin, ['mode' => 'filter', 'filter' => ['document_type_id' => (string) $c->invoice->id]])->assertUnprocessable();
    }

    public function test_a_selection_over_the_limit_is_refused_with_its_count_and_the_limit(): void
    {
        $c = $this->cases;
        app(DocumentBatchSettings::class)->setLimit(Request::create('/'), $c->admin, 2);

        $this->preview($c->admin, ['mode' => 'filter', 'filter' => ['document_type_id' => (string) $c->invoice->id]])->assertUnprocessable()
            ->assertJsonPath('error', ['code' => 'too_many', 'message' => 'Najednou jde změnit nejvýš 2 doklady (vybráno: 6).', 'count' => 6, 'limit' => 2])
            ->assertJsonPath('errors.selection.0', 'Najednou jde změnit nejvýš 2 doklady (vybráno: 6).');
        $this->preview($c->admin, ['mode' => 'ids', 'ids' => [$c->id('own-current'), $c->id('colleague'), 999999]])->assertUnprocessable()
            ->assertJsonPath('error.code', 'too_many')->assertJsonPath('error.count', 3)->assertJsonPath('error.limit', 2);
        $this->preview($c->admin, ['mode' => 'filter', 'filter' => ['document_type_id' => (string) $c->contract->id]])->assertOk()->assertJsonPath('data.total', 1);
        $this->preview($c->admin, ['mode' => 'ids', 'ids' => [$c->id('own-current'), $c->id('colleague')]])->assertOk()->assertJsonPath('data.total', 2);
        $this->assertSame(0, DocumentBatch::query()->count());
    }

    public function test_the_refusals_over_a_limit_name_the_limit_in_its_plural_form_in_both_languages(): void
    {
        $message = fn (string $code, array $details): string => (string) (new DocumentBatchException($code, details: $details, field: 'selection'))->render()->getData(true)['message'];
        $tooMany = fn (int $limit): string => $message('too_many', ['count' => $limit + 1, 'limit' => $limit]);

        $this->assertSame([
            'Najednou jde změnit nejvýš 1 doklad (vybráno: 2).',
            'Najednou jde změnit nejvýš 2 doklady (vybráno: 3).',
            'Najednou jde změnit nejvýš 4 doklady (vybráno: 5).',
            'Najednou jde změnit nejvýš 5 dokladů (vybráno: 6).',
            'Najednou jde změnit nejvýš 1000 dokladů (vybráno: 1001).',
        ], [$tooMany(1), $tooMany(2), $tooMany(4), $tooMany(5), $tooMany(DocumentBatchSettings::MAX_LIMIT)]);

        App::setLocale('en');
        $this->assertSame([
            'At most 1 document can be changed at once (2 selected).',
            'At most 2 documents can be changed at once (3 selected).',
            'At most 500 documents can be changed at once (501 selected).',
        ], [$tooMany(1), $tooMany(2), $tooMany(DocumentBatchSettings::DEFAULT_LIMIT)]);
        $this->assertSame('The selection has changed meanwhile, check the preview again.', $message('selection_changed', []), 'A text without a plural form stays as it is.');
    }

    public function test_a_filter_without_a_condition_with_a_text_or_with_an_unknown_key_is_refused(): void
    {
        $c = $this->cases;
        $type = (string) $c->invoice->id;
        foreach ([
            'empty' => [[], 'criteria_empty'],
            'only empty values' => [['status' => null, 'department_id' => ''], 'criteria_empty'],
            'only the options of a text' => [['literal' => '1', 'only_type' => $type, 'context_document' => (string) $c->id('own-current')], 'criteria_empty'],
            'a text' => [['q' => 'Netkraj'], 'text_not_allowed'],
            'a text next to a condition' => [['q' => 'Netkraj', 'document_type_id' => $type], 'text_not_allowed'],
            'an unknown key next to a valid one' => [['document_type_id' => $type, 'typ' => $type], 'criteria_unknown'],
            'a parameter of the list that is no criterion' => [['document_type_id' => $type, 'sort' => 'name'], 'criteria_unknown'],
            'a list instead of an object' => [[$type], 'criteria_unknown'],
        ] as $name => [$filter, $code]) {
            $this->preview($c->admin, ['mode' => 'filter', 'filter' => $filter])->assertUnprocessable()->assertJsonPath('error.code', $code)
                ->assertJsonPath('error.message', __('dms.document_batches.errors.'.$code))->assertJsonPath('errors.selection.0', __('dms.document_batches.errors.'.$code));
        }
        $this->preview($c->admin, ['mode' => 'filter', 'filter' => ['q' => '   ', 'document_type_id' => $type]])->assertOk()->assertJsonPath('data.total', 6);
        $this->assertSame(0, DocumentBatch::query()->count() + AuditEvent::query()->where('event', 'like', 'document%')->count());
    }

    public function test_only_strings_and_whole_numbers_are_values_of_a_filter(): void
    {
        $c = $this->cases;
        $type = $c->invoice->id;
        foreach ([
            'true for a department' => [['department_id' => true], 'selection.filter.department_id'],
            'false for a type' => [['document_type_id' => false, 'status' => 'draft'], 'selection.filter.document_type_id'],
            'a fraction for a type' => [['document_type_id' => 12.5], 'selection.filter.document_type_id'],
            'true for Hledat doslovně' => [['literal' => true, 'document_type_id' => $type], 'selection.filter.literal'],
            'a list for a status' => [['status' => ['draft']], 'selection.filter.status'],
            'a number in an operator of a field' => [['document_type_id' => $type, 'fields' => ['quantity' => ['min' => 2]]], 'selection.filter.fields.quantity.min'],
            'a number as the text' => [['q' => 1250, 'document_type_id' => $type], 'selection.filter.q'],
            'a word for a whole number' => [['department_id' => 'x'], 'selection.filter.department_id'],
            'an impossible zone' => [['created_period' => 'this_month'], 'selection.tz'],
        ] as $name => [$filter, $key]) {
            $this->preview($c->admin, ['mode' => 'filter', 'filter' => $filter, 'tz' => $key === 'selection.tz' ? 'Mars/Olympus' : null])->assertUnprocessable()->assertJsonValidationErrors([$key])
                ->assertJsonMissingPath('error');
        }
        $this->preview($c->admin, ['mode' => 'filter', 'filter' => ['department_id' => true]])->assertJsonPath('errors', ['selection.filter.department_id' => [__('dms.document_batches.errors.filter_value')]]);
        $body = '{"selection": {"mode": "filter", "filter": {"document_type_id": '.$type.'.0}}, "action": "department", "value": {"department_id": '.$c->department->id.'}}';
        $this->call('POST', '/api/document-batches/preview', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body)
            ->assertUnprocessable()->assertJsonValidationErrors(['selection.filter.document_type_id']);
        $this->preview($c->admin, ['mode' => 'filter', 'filter' => ['document_type_id' => $type, 'fields' => ['quantity' => ['min' => '2']]]])->assertOk();
    }

    public function test_a_group_an_anchor_or_a_business_partner_the_user_does_not_reach_answers_404_before_anything_else(): void
    {
        $c = $this->cases;
        foreach ([
            'deleted group' => [$c->admin, ['group_id' => (string) $c->deletedGroupId]],
            'group without a type of the role' => [$c->accountant, ['group_id' => (string) $c->twoTypeGroup->id]],
            'hidden anchor' => [$c->accountant, ['related_to' => (string) $c->id('colleague')]],
            'missing anchor' => [$c->admin, ['related_to' => '999999']],
            'hidden business partner' => [$c->accountant, ['counterparty_id' => (string) $c->hiddenCounterparty]],
            'deleted business partner' => [$c->admin, ['counterparty_id' => (string) $c->deletedCounterparty]],
        ] as $name => [$user, $filter]) {
            $this->preview($user, ['mode' => 'filter', 'filter' => $filter])->assertNotFound();
            Sanctum::actingAs($user);
            $this->postJson('/api/document-batches/preview', ['selection' => ['mode' => 'filter', 'filter' => [...$filter, 'unknown' => '1']], 'action' => 'rename'])->assertNotFound();
        }
        $this->preview($c->admin, ['mode' => 'filter', 'filter' => ['group_id' => (string) $c->twoTypeGroup->id]])->assertOk()->assertJsonPath('data.total', 2);
    }

    public function test_a_filter_of_a_type_the_user_does_not_list_names_nothing_and_chooses_nothing(): void
    {
        $c = $this->cases;
        $contract = ['document_type_id' => (string) $c->contract->id];
        $missing = ['document_type_id' => (string) DocumentFilterCases::MISSING_ID];
        $conditions = [
            'unknown key' => ['fields' => ['penalty' => ['equals' => 'x']]],
            'choice of no version' => ['fields' => ['contract_kind' => ['value' => 'barter']]],
            'without a business partner' => ['counterparty_id' => 'none'],
            'no condition' => [],
        ];

        $without = $this->preview($c->accountant, ['mode' => 'filter', 'filter' => $contract])->assertOk()->assertJsonPath('data.total', 0)->json();
        foreach ([$contract, $missing] as $type) {
            foreach ($conditions as $name => $condition) {
                $this->assertSame($without, $this->preview($c->accountant, ['mode' => 'filter', 'filter' => [...$type, ...$condition]])->assertOk()->json(), "$name, type {$type['document_type_id']}");
            }
        }

        $this->preview($c->admin, ['mode' => 'filter', 'filter' => [...$contract, ...$conditions['unknown key']]])->assertUnprocessable()
            ->assertJsonPath('errors', ['selection.filter.fields.penalty' => [__('dms.documents.filters.errors.unknown_field', ['type' => 'Smlouva', 'key' => 'penalty'])]]);
        $this->preview($c->admin, ['mode' => 'filter', 'filter' => [...$contract, ...$conditions['without a business partner']]])->assertUnprocessable()
            ->assertJsonPath('errors', ['selection.filter.counterparty_id' => [__('dms.documents.filters.errors.counterparty_untracked', ['type' => 'Smlouva'])]]);
        $this->preview($c->admin, ['mode' => 'filter', 'filter' => [...$missing, ...$conditions['unknown key']]])->assertUnprocessable()
            ->assertJsonValidationErrors(['selection.filter.document_type_id']);
        $this->assertSame(0, DocumentBatch::query()->count());
    }

    public function test_only_a_filter_of_a_field_runs_under_the_cap_of_the_list(): void
    {
        $c = $this->cases;
        $filter = ['document_type_id' => (string) $c->invoice->id, 'fields' => ['payment' => ['value' => 'transfer']]];
        $runs = 0;
        $this->app->instance(ListStatementCap::class, new class($runs) extends ListStatementCap
        {
            public function __construct(private int &$runs) {}

            public function run(Closure $work): mixed
            {
                $this->runs++;

                return parent::run($work);
            }
        });
        $this->preview($c->admin, ['mode' => 'filter', 'filter' => $filter])->assertOk()->assertJsonPath('data.total', 2);
        $this->preview($c->admin, ['mode' => 'filter', 'filter' => ['document_type_id' => (string) $c->invoice->id]])->assertOk();
        $this->preview($c->admin, ['mode' => 'ids', 'ids' => [$c->id('own-current')]])->assertOk();
        $this->assertSame(1, $runs, 'Only the filter of a field runs under the cap.');
    }

    public function test_a_slow_filter_of_a_field_answers_503_filter_timeout_and_writes_nothing(): void
    {
        $c = $this->cases;
        $filter = ['document_type_id' => (string) $c->invoice->id, 'fields' => ['payment' => ['value' => 'transfer']]];
        config(['contexico.documents.filter_statement_seconds' => 0.2]);
        $this->app->instance(ListStatementCap::class, new class extends ListStatementCap
        {
            public function run(Closure $work): mixed
            {
                return parent::run(function () use ($work) {
                    DB::select('SELECT SLEEP(1)');

                    return $work();
                });
            }
        });
        $this->preview($c->admin, ['mode' => 'filter', 'filter' => $filter])->assertStatus(503)
            ->assertExactJson(['error' => ['code' => 'filter_timeout', 'message' => 'Filtr trval příliš dlouho. Zužte ho (typ, období) nebo to zkuste později.']]);
        $this->assertSame(0, (int) DB::selectOne('SELECT SLEEP(0.3) AS slept')->slept, 'The cap is put back.');
        $this->assertSame(0, DocumentBatch::query()->count());
    }

    public function test_the_fingerprint_covers_the_ids_ascending_and_the_canonical_action(): void
    {
        $department = DocumentBatchAction::toDepartment(5)->subject();

        $this->assertSame(DocumentBatches::fingerprint([3, 1, 2], $department), DocumentBatches::fingerprint([1, 2, 3, 3], $department), 'Ids in any order, each once.');
        $this->assertNotSame(DocumentBatches::fingerprint([1, 2, 3], $department), DocumentBatches::fingerprint([1, 2, 4], $department), 'The same count of other documents.');
        $this->assertNotSame(DocumentBatches::fingerprint([1, 2, 3], $department), DocumentBatches::fingerprint([1, 2, 3], DocumentBatchAction::toDepartment(6)->subject()));
        $this->assertSame(
            DocumentBatches::fingerprint([1], ['action' => 'field', 'value' => ['document_type_id' => 3, 'key' => 'total', 'value' => ['value' => 1250, 'currency' => 'CZK']]]),
            DocumentBatches::fingerprint([1], ['value' => ['value' => ['currency' => 'CZK', 'value' => 1250], 'key' => 'total', 'document_type_id' => 3], 'action' => 'field']),
            'The keys of every map are sorted.',
        );
        $this->assertNotSame(DocumentBatches::fingerprint([1], ['action' => 'x', 'value' => ['a', 'b']]), DocumentBatches::fingerprint([1], ['action' => 'x', 'value' => ['b', 'a']]), 'A list keeps its order.');
        $this->assertSame(hash('sha256', '{"ids":[1,2],"subject":{"action":"department","value":{"department_id":5}}}'), DocumentBatches::fingerprint([2, 1], $department));
    }

    public function test_the_locked_row_of_a_document_is_given_only_while_the_actor_finds_it_in_the_list(): void
    {
        $c = $this->cases;
        $batches = app(DocumentBatches::class);

        DB::transaction(function () use ($batches, $c) {
            $this->assertSame($c->id('own-current'), $batches->lockForChange($c->accountant, $c->id('own-current'))?->id);
            $this->assertNull($batches->lockForChange($c->accountant, $c->id('colleague')), 'Outside the list of the actor: not found.');
            $this->assertNull($batches->lockForChange($c->accountant, 999999));
            $this->assertInstanceOf(Document::class, $batches->lockForChange($c->admin, $c->id('colleague')));
        });
        $c->invoiceRole->documentTypes()->sync([$c->contract->id]);
        $this->assertNull($batches->lockForChange($c->accountant->fresh() ?? $c->accountant, $c->id('own-current')), 'The type left the role meanwhile (H14).');
    }
}
