<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Arr;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsDocumentFilterCases;
use Tests\Concerns\CommitsFulltextData;
use Tests\Concerns\DocumentFilterCases;
use Tests\TestCase;

/**
 * Milestone 26, part 0, assumption 2: the answer of GET /api/documents for every condition a saved filter may meet,
 * as the administrator and as a user of a role with only Faktura who sees only own documents. An answer is the status,
 * then the documents by case name (200) or every key of the errors with the code of its text (422). The searched texts
 * need committed FULLTEXT data. The last test checks the fix of the leak of assumption 2 (version 0.32.1): for a user
 * of the role, a type outside the role answers like a missing type and names no type, field or choice; the
 * administrator and a user whose role allows the type keep the messages.
 */
class DocumentFilterCasesTest extends TestCase
{
    use BuildsDocumentFilterCases, CommitsFulltextData;

    private DocumentFilterCases $cases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cases = $this->buildDocumentFilterCases();
    }

    public function test_deleted_and_forbidden_groups_and_hidden_or_deleted_business_partners_answer_404(): void
    {
        $c = $this->cases;
        $own = '200 [own-current own-old-choice own-closed-department]';

        $this->assertSame([
            'deleted group' => ['admin' => '404', 'role' => '404'],
            'group with two types, none of the role' => ['admin' => '200 [contract order]', 'role' => '404'],
            'group with one type' => ['admin' => '200 [own-current own-old-choice own-closed-department colleague admin-invoice admin-closed-department]', 'role' => $own],
            'missing group' => ['admin' => '404', 'role' => '404'],
            'visible business partner' => ['admin' => '200 [own-current admin-invoice]', 'role' => '200 [own-current]'],
            'hidden business partner' => ['admin' => '200 [colleague]', 'role' => '404'],
            'deleted business partner' => ['admin' => '404', 'role' => '404'],
            'missing business partner' => ['admin' => '404', 'role' => '404'],
            'merged business partner' => ['admin' => '200 [own-current admin-invoice]', 'role' => '200 [own-current]'],
            'business partner merged into a hidden one' => ['admin' => '200 [colleague]', 'role' => '404'],
            'hidden business partner with a type outside the role and without the switch' => ['admin' => '422 counterparty_id=counterparty_untracked', 'role' => '404'],
        ], $this->answers([
            'deleted group' => ['group_id' => $c->deletedGroupId],
            'group with two types, none of the role' => ['group_id' => $c->twoTypeGroup->id],
            'group with one type' => ['group_id' => $c->oneTypeGroup->id],
            'missing group' => ['group_id' => DocumentFilterCases::MISSING_ID],
            'visible business partner' => ['counterparty_id' => $c->visibleCounterparty],
            'hidden business partner' => ['counterparty_id' => $c->hiddenCounterparty],
            'deleted business partner' => ['counterparty_id' => $c->deletedCounterparty],
            'missing business partner' => ['counterparty_id' => DocumentFilterCases::MISSING_ID],
            'merged business partner' => ['counterparty_id' => $c->mergedCounterparty],
            'business partner merged into a hidden one' => ['counterparty_id' => $c->mergedIntoHiddenCounterparty],
            'hidden business partner with a type outside the role and without the switch' => ['counterparty_id' => $c->hiddenCounterparty, 'document_type_id' => $c->contract->id],
        ]), 'A 404 hides every later 422; the merged partner lists its target.');
    }

    public function test_conditions_of_fields_the_current_version_of_the_type_does_not_accept_answer_422(): void
    {
        $type = ['document_type_id' => $this->cases->invoice->id];
        $both = fn (string $answer) => ['admin' => $answer, 'role' => $answer];

        $this->assertSame([
            'field outside the current version' => $both('422 fields.note=unknown_field'),
            'changed data type (date → text)' => $both('422 fields.reference.period=unknown_operator'),
            'number changed to an amount' => $both('422 fields.amount_due.currency=currency_required'),
            'choice of an older version' => $both('200 [own-old-choice]'),
            'choice of no version' => $both('422 fields.payment.value=invalid_choice'),
            'choice of the current version' => ['admin' => '200 [admin-invoice]', 'role' => '200 []'],
            'inactive currency' => $both('422 fields.amount_due.currency=invalid_currency'),
            'active currency' => $both('200 [own-current]'),
            'contains with words shorter than the search takes' => $both('422 fields.supplier.contains=no_words'),
            'fields without a type' => $both('422 fields=fields_need_type'),
            'several problems at once' => $both('422 fields.note=unknown_field fields.payment.value=invalid_choice fields.reference.period=unknown_operator'),
        ], $this->answers([
            'field outside the current version' => [...$type, 'fields' => ['note' => ['contains' => 'urgentní']]],
            'changed data type (date → text)' => [...$type, 'fields' => ['reference' => ['period' => 'this_month']]],
            'number changed to an amount' => [...$type, 'fields' => ['amount_due' => ['min' => '1000']]],
            'choice of an older version' => [...$type, 'fields' => ['payment' => ['value' => 'card']]],
            'choice of no version' => [...$type, 'fields' => ['payment' => ['value' => 'barter']]],
            'choice of the current version' => [...$type, 'fields' => ['payment' => ['value' => 'cheque']]],
            'inactive currency' => [...$type, 'fields' => ['amount_due' => ['currency' => DocumentFilterCases::INACTIVE_CURRENCY]]],
            'active currency' => [...$type, 'fields' => ['amount_due' => ['currency' => 'CZK', 'min' => '1000']]],
            'contains with words shorter than the search takes' => [...$type, 'fields' => ['supplier' => ['contains' => 'ab']]],
            'fields without a type' => ['fields' => ['supplier' => ['contains' => 'Netkraj']]],
            'several problems at once' => [...$type, 'fields' => ['note' => ['contains' => 'urgentní'], 'reference' => ['period' => 'this_month'], 'payment' => ['value' => 'barter']]],
        ]));
    }

    public function test_types_departments_the_author_and_the_switch_of_business_partners(): void
    {
        $c = $this->cases;

        $this->assertSame([
            'deactivated type' => ['admin' => '200 [archive]', 'role' => '200 []'],
            'type outside the role' => ['admin' => '200 [contract]', 'role' => '200 []'],
            'nonexistent type' => ['admin' => '200 []', 'role' => '200 []'],
            'deactivated department' => ['admin' => '200 [own-closed-department admin-closed-department]', 'role' => '200 [own-closed-department]'],
            'nonexistent department' => ['admin' => '200 []', 'role' => '200 []'],
            'author' => ['admin' => '200 [admin-invoice admin-closed-department contract order archive]', 'role' => '422 created_by=prohibited'],
            'business partner with a type without the switch' => ['admin' => '422 counterparty_id=counterparty_untracked', 'role' => '200 []'],
            'without a business partner with a type without the switch' => ['admin' => '422 counterparty_id=counterparty_untracked', 'role' => '200 []'],
            'without a business partner' => ['admin' => '200 [own-old-choice own-closed-department admin-closed-department order]', 'role' => '200 [own-old-choice own-closed-department]'],
        ], $this->answers([
            'deactivated type' => ['document_type_id' => $c->archive->id],
            'type outside the role' => ['document_type_id' => $c->contract->id],
            'nonexistent type' => ['document_type_id' => DocumentFilterCases::MISSING_ID],
            'deactivated department' => ['department_id' => $c->closedDepartment->id],
            'nonexistent department' => ['department_id' => DocumentFilterCases::MISSING_ID],
            'author' => ['created_by' => $c->admin->id],
            'business partner with a type without the switch' => ['counterparty_id' => $c->visibleCounterparty, 'document_type_id' => $c->contract->id],
            'without a business partner with a type without the switch' => ['counterparty_id' => 'none', 'document_type_id' => $c->contract->id],
            'without a business partner' => ['counterparty_id' => 'none'],
        ]));

        $c->invoice->forceFill(['active' => false])->save();
        $this->assertSame(['admin' => '200 [own-current own-old-choice own-closed-department colleague admin-invoice admin-closed-department]', 'role' => '200 [own-current own-old-choice own-closed-department]'],
            $this->answers(['deactivated type of the role' => ['document_type_id' => $c->invoice->id]])['deactivated type of the role'], 'A deactivated type of the role still lists its documents.');

        $this->noOurs();
        $this->assertSame([
            'without a business partner, business partners off' => ['admin' => '422 counterparty_id=counterparties_off', 'role' => '422 counterparty_id=counterparties_off'],
            'visible business partner, business partners off' => ['admin' => '200 [own-current admin-invoice]', 'role' => '200 [own-current]'],
        ], $this->answers([
            'without a business partner, business partners off' => ['counterparty_id' => 'none'],
            'visible business partner, business partners off' => ['counterparty_id' => $c->visibleCounterparty],
        ]), 'Without Naše firma.');
    }

    public function test_only_type_and_the_type_chips_of_a_searched_text(): void
    {
        $c = $this->cases;
        $both = fn (string $answer) => ['admin' => $answer, 'role' => $answer];

        $this->assertSame([
            'only_type not offered for the text' => [
                'admin' => '200 [own-current own-old-choice colleague admin-invoice contract order archive] chips=[] offers=[]',
                'role' => '200 [own-current own-old-choice] chips=[] offers=[]',
            ],
            'only_type offered and chosen' => [
                'admin' => '200 [own-current own-old-choice colleague admin-invoice] chips=[fakturách:Faktura] offers=[]',
                'role' => '200 [own-current own-old-choice] chips=[fakturách:Faktura] offers=[]',
            ],
            'only_type of a type not offered for the word' => [
                'admin' => '200 [own-current own-old-choice own-closed-department colleague admin-invoice admin-closed-department contract order archive] chips=[] offers=[Faktura]',
                'role' => '200 [own-current own-old-choice own-closed-department] chips=[] offers=[Faktura]',
            ],
            'type word' => [
                'admin' => '200 [own-current own-old-choice colleague admin-invoice] chips=[faktury:Faktura] offers=[]',
                'role' => '200 [own-current own-old-choice] chips=[faktury:Faktura] offers=[]',
            ],
            'literal' => [
                'admin' => '200 [own-current own-old-choice own-closed-department colleague admin-invoice admin-closed-department contract order archive] chips=[] offers=[]',
                'role' => '200 [own-current own-old-choice own-closed-department] chips=[] offers=[]',
            ],
            'given type' => [
                'admin' => '200 [own-current own-old-choice own-closed-department colleague admin-invoice admin-closed-department] chips=[] offers=[]',
                'role' => '200 [own-current own-old-choice own-closed-department] chips=[] offers=[]',
            ],
            'document number in the text' => $both('200 [own-current] chips=[] offers=[]'),
            'text in quotes' => $both('200 [] chips=[] offers=[]'),
        ], $this->answers([
            'only_type not offered for the text' => ['q' => 'Netkraj', 'only_type' => $c->invoice->id],
            'only_type offered and chosen' => ['q' => 'fakturách Netkraj', 'only_type' => $c->invoice->id],
            'only_type of a type not offered for the word' => ['q' => 'fakturách Netkraj', 'only_type' => $c->contract->id],
            'type word' => ['q' => 'faktury Netkraj'],
            'literal' => ['q' => 'faktury Netkraj', 'literal' => '1'],
            'given type' => ['q' => 'faktury Netkraj', 'document_type_id' => $c->invoice->id],
            'document number in the text' => ['q' => 'faktury '.DocumentFilterCases::OWN_NUMBER],
            'text in quotes' => ['q' => '"faktury" Netkraj'],
        ]));
    }

    public function test_a_type_outside_the_role_or_a_missing_type_names_nothing_and_answers_like_one_without_conditions(): void
    {
        $c = $this->cases;
        $contract = ['document_type_id' => $c->contract->id];
        $missing = ['document_type_id' => DocumentFilterCases::MISSING_ID];
        $conditions = [
            'unknown key' => ['fields' => ['penalty' => ['equals' => 'x']]],
            'operator of another data type' => ['fields' => ['contract_number' => ['min' => '1']]],
            'choice of no version' => ['fields' => ['contract_kind' => ['value' => 'barter']]],
            'valid field' => ['fields' => ['contract_number' => ['equals' => 'SML-2026-0107']]],
            'without a business partner' => ['counterparty_id' => 'none'],
            'visible business partner' => ['counterparty_id' => $c->visibleCounterparty],
            'no condition' => [],
        ];

        $without = $this->listing($c->accountant, http_build_query($contract));
        $this->assertStringStartsWith('200 {"data":[],', $without);
        $this->assertStringContainsString('"total":0', $without);
        foreach ([$contract, $missing] as $type) {
            foreach ($conditions as $name => $condition) {
                $this->assertSame($without, $this->listing($c->accountant, http_build_query([...$type, ...$condition])), "$name, type {$type['document_type_id']}: the same answer as the type outside the role without conditions.");
            }
        }
        Sanctum::actingAs($c->accountant);
        foreach ($conditions as $name => $condition) {
            parse_str(http_build_query([...$contract, ...$condition]), $outside);
            parse_str(http_build_query([...$missing, ...$condition]), $absent);
            $this->assertSame(
                $this->postJson('/api/document-filters', ['name' => 'Smlouvy', 'criteria' => $absent])->assertUnprocessable()->json(),
                $this->postJson('/api/document-filters', ['name' => 'Smlouvy', 'criteria' => $outside])->assertUnprocessable()->json(),
                "$name: a saved filter of a type outside the role answers like one of a missing type.",
            );
        }

        $this->assertSame([
            'unknown key' => ['fields.penalty' => __('dms.documents.filters.errors.unknown_field', ['type' => 'Smlouva', 'key' => 'penalty'])],
            'operator of another data type' => ['fields.contract_number.min' => __('dms.documents.filters.errors.unknown_operator', ['field' => 'Číslo smlouvy'])],
            'choice of no version' => ['fields.contract_kind.value' => __('dms.documents.filters.errors.invalid_choice', ['field' => 'Druh smlouvy'])],
            'valid field' => [],
            'without a business partner' => ['counterparty_id' => __('dms.documents.filters.errors.counterparty_untracked', ['type' => 'Smlouva'])],
            'visible business partner' => ['counterparty_id' => __('dms.documents.filters.errors.counterparty_untracked', ['type' => 'Smlouva'])],
            'no condition' => [],
        ], array_map(fn (array $condition) => $this->messages($c->admin, [...$contract, ...$condition]), $conditions), 'The administrator lists every type and keeps the messages.');
        $this->assertSame(['document_type_id' => __('validation.exists', ['attribute' => __('validation.attributes.document_type_id')])], $this->messages($c->admin, [...$missing, ...$conditions['unknown key']]));

        $everyType = User::factory()->create(['name' => 'Referent všech typů']);
        $this->assertSame(['fields.penalty' => __('dms.documents.filters.errors.unknown_field', ['type' => 'Smlouva', 'key' => 'penalty'])], $this->messages($everyType, [...$contract, ...$conditions['unknown key']]), 'A type of the role keeps the messages.');
        $this->assertSame([], $this->messages($everyType, [...$missing, ...$conditions['unknown key']]));
    }

    /**
     * Today's answers of the cases for the administrator and the user of the role.
     *
     * @param  array<string, array<string, mixed>>  $cases
     * @return array<string, array{admin: string, role: string}>
     */
    private function answers(array $cases): array
    {
        return array_map(fn (array $params) => ['admin' => $this->answer($this->cases->admin, $params), 'role' => $this->answer($this->cases->accountant, $params)], $cases);
    }

    /**
     * The status of the answer, then the documents by case name (with the type chips and offers of a searched text) or
     * every key of the errors with the code of its first text.
     *
     * @param  array<string, mixed>  $params
     */
    private function answer(User $user, array $params): string
    {
        Sanctum::actingAs($user);
        $response = $this->getJson('/api/documents?'.http_build_query([...$params, 'per_page' => 100, 'sort' => 'id']));
        if ($response->status() === 422) {
            $errors = (array) $response->json('errors');

            return '422 '.implode(' ', array_map(fn (string $key) => $key.'='.self::codeOf((string) ((array) $errors[$key])[0]), array_keys($errors)));
        }
        if ($response->status() !== 200) {
            return (string) $response->status();
        }
        $answer = '200 ['.$this->cases->caseNames((array) $response->json('data.*.id')).']';
        if (! isset($params['q'])) {
            return $answer;
        }
        $types = fn (array $described) => implode('+', array_column($described, 'name'));
        $chips = array_map(fn (array $chip) => implode('+', (array) $chip['words']).':'.$types((array) $chip['document_types']), (array) $response->json('type_chips'));

        return $answer.' chips=['.implode(' ', $chips).'] offers=['.$types((array) $response->json('type_offers')).']';
    }

    private function listing(User $user, string $query): string
    {
        Sanctum::actingAs($user);
        $response = $this->getJson('/api/documents?'.$query);

        return $response->status().' '.json_encode(Arr::except((array) $response->json(), ['links', 'meta.links', 'meta.path']));
    }

    /**
     * The texts of the errors of a 422 by key (the first text of each), empty for a 200.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, string>
     */
    private function messages(User $user, array $params): array
    {
        Sanctum::actingAs($user);
        $response = $this->getJson('/api/documents?'.http_build_query($params));
        if ($response->status() === 200) {
            return [];
        }
        $response->assertUnprocessable();

        return array_map(fn (mixed $texts) => (string) ((array) $texts)[0], (array) $response->json('errors'));
    }

    /**
     * The key of dms.documents.filters.errors or of validation whose text the message is, or the message itself.
     */
    private static function codeOf(string $message): string
    {
        $catalog = [...(array) __('dms.documents.filters.errors'), ...array_map(fn (string $key) => __('validation.'.$key), ['prohibited' => 'prohibited', 'exists' => 'exists', 'integer' => 'integer'])];
        foreach ($catalog as $code => $text) {
            $pattern = '/^'.preg_replace('/\\\\:[a-z_]+/', '.*', preg_quote((string) $text, '/')).'$/u';
            if (preg_match($pattern, $message) === 1) {
                return (string) $code;
            }
        }

        return $message;
    }
}
