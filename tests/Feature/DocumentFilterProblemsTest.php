<?php

namespace Tests\Feature;

use App\Models\DocumentFilter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsDocumentFilterCases;
use Tests\Concerns\DocumentFilterCases;
use Tests\TestCase;

/**
 * Milestone 26, refinement 1 and T2: the problems of a stored filter against the verification set of part 0, for the
 * administrator and for the user of the role with only Faktura who sees only own documents. A problem is the key of the
 * condition with its code; its text is the text of the code and names no type, field, group or business partner. A
 * filter with a problem is not stored (422 under the key of the condition, never 404). The filters are written into
 * the table directly, as if stored before the change that broke them.
 */
class DocumentFilterProblemsTest extends TestCase
{
    use BuildsDocumentFilterCases, RefreshDatabase;

    /**
     * Names the answers must never carry: the types, groups and fields of the set.
     */
    private const NAMES = ['Faktura', 'Faktury', 'Smlouva', 'Smlouvy', 'Objednávka', 'Archiv', 'Zrušená skupina', 'Poznámka', 'Reference', 'Způsob úhrady', 'Celkem k úhradě', 'Dodavatel', 'Druh smlouvy', 'Číslo smlouvy'];

    /**
     * More the answers must never carry: the names and identifiers of the business partners and the departments of the set.
     */
    private const PARTNERS = [DocumentFilterCases::HIDDEN_COUNTERPARTY_NAME, DocumentFilterCases::MERGED_INTO_HIDDEN_NAME, ...DocumentFilterCases::COUNTERPARTY_IDENTIFIERS, 'Účtárna', 'Stará pobočka'];

    private DocumentFilterCases $cases;

    private int $stored = 0;

    /**
     * @var list<string>
     */
    private array $answers = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->cases = $this->buildDocumentFilterCases();
    }

    public function test_every_problem_of_a_stored_filter_has_its_code_and_names_nothing(): void
    {
        $c = $this->cases;
        $invoice = ['document_type_id' => (string) $c->invoice->id];
        $contract = ['document_type_id' => (string) $c->contract->id];
        $missing = ['document_type_id' => (string) DocumentFilterCases::MISSING_ID];
        $both = fn (string $answer) => ['admin' => $answer, 'role' => $answer];

        $this->assertSame([
            'deleted group' => $both('group_id=group'),
            'group with two types, none of the role' => ['admin' => '', 'role' => 'group_id=group'],
            'missing group' => $both('group_id=group'),
            'group with one type' => $both(''),
            'visible business partner' => $both(''),
            'hidden business partner' => ['admin' => '', 'role' => 'counterparty_id=counterparty'],
            'deleted business partner' => $both('counterparty_id=counterparty'),
            'missing business partner' => $both('counterparty_id=counterparty'),
            'merged business partner' => $both(''),
            'business partner merged into a hidden one' => ['admin' => '', 'role' => 'counterparty_id=counterparty'],
            'without a business partner' => $both(''),
            'field outside the current version' => $both('fields.note=field'),
            'changed data type (date → text)' => $both('fields.reference=field'),
            'number changed to an amount' => $both('fields.amount_due=field'),
            'choice of an older version' => $both(''),
            'choice of no version' => $both('fields.payment=field'),
            'inactive currency' => $both('fields.amount_due=field'),
            'contains with words shorter than the search takes' => $both('fields.supplier=field'),
            'several fields at once, one of them valid' => $both('fields.note=field fields.reference=field fields.payment=field'),
            'author' => ['admin' => '', 'role' => 'created_by=author'],
            'type outside the role' => ['admin' => '', 'role' => 'document_type_id=type'],
            'nonexistent type' => $both('document_type_id=type'),
            'type outside the role with a field' => ['admin' => 'fields.penalty=field', 'role' => 'document_type_id=type'],
            'nonexistent type with a field' => $both('document_type_id=type'),
            'deactivated type outside the role' => ['admin' => '', 'role' => 'document_type_id=type'],
            'deactivated department' => $both(''),
            'nonexistent department' => $both(''),
            'Hledat jen outside the role' => ['admin' => '', 'role' => 'only_type=only_type'],
            'nonexistent Hledat jen' => $both('only_type=only_type'),
            'Hledat jen not offered for the text' => $both(''),
            'business partner with a type without the switch' => ['admin' => 'counterparty_id=counterparty_untracked', 'role' => 'document_type_id=type'],
            'without a business partner with a type without the switch' => ['admin' => 'counterparty_id=counterparty_untracked', 'role' => 'document_type_id=type'],
            'hidden business partner with a type without the switch' => ['admin' => 'counterparty_id=counterparty_untracked', 'role' => 'document_type_id=type counterparty_id=counterparty'],
            'everything at once' => ['admin' => 'group_id=group counterparty_id=counterparty_untracked fields.contract_kind=field', 'role' => 'created_by=author document_type_id=type only_type=only_type group_id=group counterparty_id=counterparty'],
        ], $this->problemsOfCases([
            'deleted group' => ['group_id' => (string) $c->deletedGroupId],
            'group with two types, none of the role' => ['group_id' => (string) $c->twoTypeGroup->id],
            'missing group' => ['group_id' => (string) DocumentFilterCases::MISSING_ID],
            'group with one type' => ['group_id' => (string) $c->oneTypeGroup->id],
            'visible business partner' => ['counterparty_id' => (string) $c->visibleCounterparty],
            'hidden business partner' => ['counterparty_id' => (string) $c->hiddenCounterparty],
            'deleted business partner' => ['counterparty_id' => (string) $c->deletedCounterparty],
            'missing business partner' => ['counterparty_id' => (string) DocumentFilterCases::MISSING_ID],
            'merged business partner' => ['counterparty_id' => (string) $c->mergedCounterparty],
            'business partner merged into a hidden one' => ['counterparty_id' => (string) $c->mergedIntoHiddenCounterparty],
            'without a business partner' => ['counterparty_id' => 'none'],
            'field outside the current version' => [...$invoice, 'fields' => ['note' => ['contains' => 'urgentní']]],
            'changed data type (date → text)' => [...$invoice, 'fields' => ['reference' => ['period' => 'this_month']]],
            'number changed to an amount' => [...$invoice, 'fields' => ['amount_due' => ['min' => '1000']]],
            'choice of an older version' => [...$invoice, 'fields' => ['payment' => ['value' => 'card']]],
            'choice of no version' => [...$invoice, 'fields' => ['payment' => ['value' => 'barter']]],
            'inactive currency' => [...$invoice, 'fields' => ['amount_due' => ['currency' => DocumentFilterCases::INACTIVE_CURRENCY]]],
            'contains with words shorter than the search takes' => [...$invoice, 'fields' => ['supplier' => ['contains' => 'ab']]],
            'several fields at once, one of them valid' => [...$invoice, 'fields' => ['note' => ['contains' => 'urgentní'], 'reference' => ['period' => 'this_month'], 'supplier' => ['contains' => 'Netkraj'], 'payment' => ['value' => 'barter']]],
            'author' => ['created_by' => (string) $c->admin->id],
            'type outside the role' => $contract,
            'nonexistent type' => $missing,
            'type outside the role with a field' => [...$contract, 'fields' => ['penalty' => ['equals' => 'x']]],
            'nonexistent type with a field' => [...$missing, 'fields' => ['penalty' => ['equals' => 'x']]],
            'deactivated type outside the role' => ['document_type_id' => (string) $c->archive->id],
            'deactivated department' => ['department_id' => (string) $c->closedDepartment->id],
            'nonexistent department' => ['department_id' => (string) DocumentFilterCases::MISSING_ID],
            'Hledat jen outside the role' => ['q' => 'Netkraj', 'only_type' => (string) $c->contract->id],
            'nonexistent Hledat jen' => ['q' => 'Netkraj', 'only_type' => (string) DocumentFilterCases::MISSING_ID],
            'Hledat jen not offered for the text' => ['q' => 'Netkraj', 'only_type' => (string) $c->invoice->id],
            'business partner with a type without the switch' => [...$contract, 'counterparty_id' => (string) $c->visibleCounterparty],
            'without a business partner with a type without the switch' => [...$contract, 'counterparty_id' => 'none'],
            'hidden business partner with a type without the switch' => [...$contract, 'counterparty_id' => (string) $c->hiddenCounterparty],
            'everything at once' => ['created_by' => (string) $c->admin->id, ...$contract, 'group_id' => (string) $c->deletedGroupId, 'counterparty_id' => (string) $c->hiddenCounterparty,
                'q' => 'Netkraj', 'only_type' => (string) $c->contract->id, 'fields' => ['contract_kind' => ['value' => 'barter']]],
        ]));

        $this->assertSame($this->answerOf($c->accountant, ['counterparty_id' => (string) $c->hiddenCounterparty]), $this->answerOf($c->accountant, ['counterparty_id' => (string) $c->deletedCounterparty]),
            'A hidden and a deleted business partner answer alike.');
        $this->assertSame($this->answerOf($c->accountant, ['counterparty_id' => (string) $c->hiddenCounterparty]), $this->answerOf($c->accountant, ['counterparty_id' => (string) $c->mergedIntoHiddenCounterparty]),
            'A business partner merged into a hidden one answers like the hidden one.');
        $this->assertSame($this->answerOf($c->accountant, [...$contract, 'fields' => ['contract_kind' => ['value' => 'barter']]]), $this->answerOf($c->accountant, [...$missing, 'fields' => ['contract_kind' => ['value' => 'barter']]]),
            'A type outside the role and a missing type answer alike, also with a field.');

        $this->noOurs();
        $this->assertSame([
            'without a business partner, business partners off' => $both('counterparty_id=counterparties_off'),
            'visible business partner, business partners off' => $both(''),
        ], $this->problemsOfCases([
            'without a business partner, business partners off' => ['counterparty_id' => 'none'],
            'visible business partner, business partners off' => ['counterparty_id' => (string) $c->visibleCounterparty],
        ]));

        $c->invoice->forceFill(['active' => false])->save();
        $this->assertSame(['deactivated type of the role' => $both(''), 'deactivated type of the role with a field' => $both('')], $this->problemsOfCases([
            'deactivated type of the role' => $invoice,
            'deactivated type of the role with a field' => [...$invoice, 'fields' => ['supplier' => ['contains' => 'Netkraj']]],
        ]), 'A deactivated type is no problem: its documents exist.');

        config(['contexico.search.max_query_length' => 5]);
        $this->assertSame(['text longer than the search takes now' => $both('q=other'), 'fields without a type' => $both('fields=other')], $this->problemsOfCases([
            'text longer than the search takes now' => ['q' => 'Netkraj'],
            'fields without a type' => ['fields' => ['supplier' => ['contains' => 'Netkraj']]],
        ]), 'What the list refuses for another reason is one problem other under the key of the error.');
        $this->assertSame([
            'text longer than the search takes now, with a deleted group' => $both('group_id=group q=other'),
            'fields without a type, with a hidden business partner' => ['admin' => 'fields=other', 'role' => 'counterparty_id=counterparty fields=other'],
            'a period with a range, with a type outside the role' => ['admin' => 'created_period=other', 'role' => 'document_type_id=type created_period=other'],
            'a value longer than the list takes, with a field outside the current version' => $both('fields.note=field fields.supplier=other'),
        ], $this->problemsOfCases([
            'text longer than the search takes now, with a deleted group' => ['group_id' => (string) $c->deletedGroupId, 'q' => 'Netkraj'],
            'fields without a type, with a hidden business partner' => ['counterparty_id' => (string) $c->hiddenCounterparty, 'fields' => ['supplier' => ['contains' => 'Netkraj']]],
            'a period with a range, with a type outside the role' => [...$contract, 'created_period' => 'this_month', 'created_from' => '2026-01-01'],
            'a value longer than the list takes, with a field outside the current version' => [...$invoice, 'fields' => ['supplier' => ['contains' => str_repeat('a', 1001)], 'note' => ['contains' => 'urgentní']]],
        ]), 'A part the shape check refuses does not hide the problems of the other parts.');

        foreach ([...self::NAMES, ...self::PARTNERS] as $name) {
            $this->assertSame([], array_values(array_filter($this->answers, fn (string $answer) => str_contains($answer, $name))), "No answer names $name.");
        }
    }

    public function test_the_problems_speak_the_language_of_the_user(): void
    {
        $c = $this->cases;
        $c->accountant->forceFill(['locale' => 'en'])->save();
        Sanctum::actingAs($c->accountant);
        $id = $this->store($c->accountant, ['document_type_id' => (string) $c->contract->id, 'group_id' => (string) $c->deletedGroupId, 'counterparty_id' => (string) $c->hiddenCounterparty]);

        $this->getJson("/api/document-filters/$id")->assertOk()->assertJsonPath('data.problems', [
            ['key' => 'document_type_id', 'code' => 'type', 'message' => 'This document type is not available to you.'],
            ['key' => 'group_id', 'code' => 'group', 'message' => 'This group does not exist or you have no access to it.'],
            ['key' => 'counterparty_id', 'code' => 'counterparty', 'message' => 'You cannot see this business partner, or it no longer exists.'],
        ]);
        $this->putJson("/api/document-filters/$id", ['name' => 'Renamed'])->assertOk()->assertJsonPath('data.name', 'Renamed')->assertJsonCount(3, 'data.problems');
        $this->assertSame(['type', 'group', 'counterparty'], array_column((array) $this->putJson("/api/document-filters/$id", ['name' => 'Přejmenováno'])->json('data.problems'), 'code'),
            'A filter with a problem can be renamed and keeps its problems.');
    }

    public function test_a_filter_with_a_problem_is_not_stored_and_answers_422_never_404(): void
    {
        $c = $this->cases;
        $invoice = ['document_type_id' => (string) $c->invoice->id];
        $problem = fn (string $code) => [__('dms.document_filters.problems.'.$code)];

        foreach ([
            'deleted group' => [$c->accountant, ['group_id' => $c->deletedGroupId], ['group_id' => $problem('group')]],
            'group of other types' => [$c->accountant, ['group_id' => $c->twoTypeGroup->id, 'status' => 'draft'], ['group_id' => $problem('group')]],
            'hidden business partner' => [$c->accountant, ['counterparty_id' => $c->hiddenCounterparty], ['counterparty_id' => $problem('counterparty')]],
            'business partner merged into a hidden one' => [$c->accountant, ['counterparty_id' => $c->mergedIntoHiddenCounterparty], ['counterparty_id' => $problem('counterparty')]],
            'type outside the role' => [$c->accountant, ['document_type_id' => $c->contract->id], ['document_type_id' => $problem('type')]],
            'nonexistent type with a field' => [$c->accountant, ['document_type_id' => DocumentFilterCases::MISSING_ID, 'fields' => ['penalty' => ['equals' => 'x']]], ['document_type_id' => $problem('type')]],
            'type outside the role without a business partner' => [$c->accountant, ['document_type_id' => $c->contract->id, 'counterparty_id' => 'none'], ['document_type_id' => $problem('type')]],
            'Hledat jen outside the role' => [$c->accountant, ['q' => 'Netkraj', 'only_type' => $c->order->id], ['only_type' => $problem('only_type')]],
            'fields of another version' => [$c->accountant, [...$invoice, 'fields' => ['note' => ['contains' => 'urgentní'], 'payment' => ['value' => 'barter'], 'supplier' => ['contains' => 'Netkraj']]],
                ['fields.note' => $problem('field'), 'fields.payment' => $problem('field')]],
            'business partner with a type without the switch' => [$c->admin, ['document_type_id' => $c->contract->id, 'counterparty_id' => $c->visibleCounterparty], ['counterparty_id' => $problem('counterparty_untracked')]],
        ] as $case => [$user, $criteria, $errors]) {
            Sanctum::actingAs($user);
            $response = $this->postJson('/api/document-filters', ['name' => 'Filtr '.$case, 'criteria' => $criteria])->assertUnprocessable()->assertJsonPath('errors', $errors);
            foreach ([...self::NAMES, ...self::PARTNERS] as $name) {
                $this->assertStringNotContainsString($name, self::readable((string) $response->getContent()), "$case names $name.");
            }
        }
        $this->assertSame(0, DocumentFilter::query()->count());

        Sanctum::actingAs($c->accountant);
        $this->postJson('/api/document-filters', ['name' => 'Související', 'criteria' => ['related_to' => $c->id('colleague'), 'context_document' => $c->id('admin-invoice'), 'created_after' => 'včera', 'status' => 'draft']])
            ->assertCreated()->assertJsonPath('data.criteria', ['status' => 'draft']);
        $this->getJson('/api/documents?related_to='.$c->id('colleague'))->assertNotFound();
    }

    /**
     * The problems of each stored criteria for the administrator and the user of the role.
     *
     * @param  array<string, array<string, mixed>>  $cases
     * @return array<string, array{admin: string, role: string}>
     */
    private function problemsOfCases(array $cases): array
    {
        return array_map(fn (array $criteria) => ['admin' => $this->problemsOf($this->cases->admin, $criteria), 'role' => $this->problemsOf($this->cases->accountant, $criteria)], $cases);
    }

    /**
     * The problems of the detail of a filter of the user with the criteria as key=code, each with the text of its code.
     *
     * @param  array<string, mixed>  $criteria
     */
    private function problemsOf(User $user, array $criteria): string
    {
        $problems = (array) json_decode($this->answerOf($user, $criteria), true)['data']['problems'];
        foreach ($problems as $problem) {
            $this->assertSame(__('dms.document_filters.problems.'.$problem['code']), $problem['message']);
        }

        return implode(' ', array_map(fn (array $problem) => $problem['key'].'='.$problem['code'], $problems));
    }

    /**
     * The answer of GET /api/document-filters/{id} for a filter of the user with the criteria, without its id and name.
     *
     * @param  array<string, mixed>  $criteria
     */
    private function answerOf(User $user, array $criteria): string
    {
        $id = $this->store($user, $criteria);
        Sanctum::actingAs($user);
        $answer = (string) $this->getJson("/api/document-filters/$id")->assertOk()->assertJsonPath('data.criteria', $criteria)->getContent();
        $this->answers[] = self::readable($answer);

        return (string) json_encode(['data' => ['problems' => json_decode($answer, true)['data']['problems']]]);
    }

    /**
     * The JSON of an answer with its characters as written: the answers escape every character outside ASCII.
     */
    private static function readable(string $json): string
    {
        return (string) json_encode(json_decode($json, true), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * A filter of the user with the criteria written into the table, as stored before something changed.
     *
     * @param  array<string, mixed>  $criteria
     */
    private function store(User $user, array $criteria): int
    {
        $this->stored++;
        $filter = new DocumentFilter;
        $filter->forceFill(['user_id' => $user->id, 'name' => 'F'.$this->stored, 'name_key' => 'f'.$this->stored, 'criteria' => $criteria, 'sort' => null, 'sort_order' => $this->stored])->save();

        return $filter->id;
    }
}
