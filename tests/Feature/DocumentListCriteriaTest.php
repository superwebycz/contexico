<?php

namespace Tests\Feature;

use App\Documents\DocumentListCriteria;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentGroup;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\BuildsCounterparties;
use Tests\Concerns\BuildsListFilters;
use Tests\TestCase;

/**
 * Milestone 23, part A1: DocumentListCriteria is the one place of the criteria of the Dokumenty list. Its canonical
 * form has the keys of KEYS in their order and reads back to itself, unknown parameters are ignored and never given
 * back, the API and the criteria choose the same documents, and the checks run in their order: the shape (422), then
 * every 404, then 422 by the type — a business partner with an explicit type that does not track them is the one
 * intended change (200 with an empty list → 422); with only a group or without a type, such types are left out as before.
 */
class DocumentListCriteriaTest extends TestCase
{
    use BuildsCounterparties, BuildsListFilters, RefreshDatabase;

    private User $admin;

    private DocumentType $invoice;

    private DocumentType $untracked;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        $this->invoice = $this->filterInvoiceType();
        $this->untracked = $this->partyType('Smlouva', false);
        $this->ours();
    }

    /**
     * An invoice with the business partner 41862739 and another invoice without one; the id of the partner.
     */
    private function partner(): int
    {
        $document = $this->filterDocument($this->invoice, $this->admin, ['supplier' => 'Netkraj Studio s.r.o.']);
        $this->filterDocument($this->invoice, $this->admin, ['supplier' => 'Datavir s.r.o.']);
        $this->counterparties()->sync([$document->id => self::party('company 41862739')]);

        return (int) $this->holder('company 41862739');
    }

    private function group(string $name, DocumentType ...$types): int
    {
        $group = DocumentGroup::query()->create(['name' => $name, 'name_key' => mb_strtolower($name), 'sort_order' => 1]);
        foreach ($types as $type) {
            $type->forceFill(['group_id' => $group->id])->save();
        }

        return (int) $group->id;
    }

    /**
     * @param  array<string, string>  $params
     * @return list<int>
     */
    private function apiIds(User $user, array $params): array
    {
        Sanctum::actingAs($user);

        return array_values(array_map('intval', $this->getJson('/api/documents?'.http_build_query([...$params, 'per_page' => 100, 'sort' => 'id']))->assertOk()->json('data.*.id')));
    }

    /**
     * @param  array<string, string>  $params
     * @return list<int>
     */
    private function criteriaIds(User $user, array $params): array
    {
        return array_values(array_map('intval', DocumentListCriteria::fromParams($params, $user)->query()->orderBy('documents.id')->pluck('documents.id')->all()));
    }

    public function test_the_canonical_form_has_the_keys_in_their_order_and_reads_back_to_itself(): void
    {
        $partner = $this->partner();
        $anchor = $this->filterDocument($this->invoice, $this->admin, []);
        $group = $this->group('Faktury', $this->invoice);
        $department = Department::factory()->create();
        $given = [
            'created_after' => '2026-11-11T10:00:00.000Z', 'counterparty_id' => (string) $partner, 'related_to' => (string) $anchor->id, 'linked' => 'with',
            'created_by' => (string) $this->admin->id, 'status' => 'draft', 'department_id' => (string) $department->id, 'group_id' => (string) $group,
            'document_type_id' => (string) $this->invoice->id, 'created_to' => '2026-12-31', 'created_from' => '2026-12-01', 'fields' => ['vs' => ['equals' => '2026001']],
            'context_document' => (string) $anchor->id, 'only_type' => (string) $this->invoice->id, 'literal' => '1', 'q' => 'Netkraj',
        ];

        $params = DocumentListCriteria::fromParams($given, $this->admin)->toParams();

        $this->assertSame(array_values(array_diff(DocumentListCriteria::KEYS, ['created_period'])), array_keys($params), 'Every key of the canonical form, in the order of KEYS (a period is never with a range).');
        $this->assertSame(['created_period' => 'last_month'], DocumentListCriteria::fromParams(['created_period' => 'last_month'], $this->admin, 'Europe/Prague')->toParams(), 'tz is no filter.');
        $this->assertSame($given['created_after'], $params['created_after']);
        $this->assertSame($params, DocumentListCriteria::fromParams($params, $this->admin)->toParams(), 'The canonical form reads back to itself.');
        $this->assertSame([], DocumentListCriteria::fromParams([], $this->admin)->toParams(), 'No filter, no key.');
        $this->assertSame(['status' => 'draft'], DocumentListCriteria::fromParams(['status' => 'draft', 'document_type_id' => '', 'group_id' => null], $this->admin)->toParams(), 'Empty values are left out.');
    }

    public function test_unknown_parameters_are_ignored_and_never_given_back(): void
    {
        $this->filterDocument($this->invoice, $this->admin, []);
        $this->filterDocument($this->untracked, $this->admin, []);

        $this->assertSame($this->apiIds($this->admin, []), $this->apiIds($this->admin, ['foo' => '1', 'type_words' => '1', 'utm_source' => 'mail']));
        $this->assertCount(2, $this->apiIds($this->admin, ['foo' => '1', 'type_words' => '1']));
        $this->assertSame(['status' => 'draft'], DocumentListCriteria::fromParams(['foo' => '1', 'type_words' => '1', 'status' => 'draft', 'sort' => 'id'], $this->admin)->toParams());
    }

    public function test_the_api_and_the_criteria_choose_the_same_documents(): void
    {
        $partner = $this->partner();
        $own = $this->userOfTypes($this->invoice);
        $this->filterDocument($this->invoice, $own, ['supplier' => 'Vlastní']);
        $this->filterDocument($this->untracked, $this->admin, []);
        $group = $this->group('Faktury', $this->invoice, $this->untracked);

        foreach ([[], ['document_type_id' => (string) $this->invoice->id], ['group_id' => (string) $group], ['counterparty_id' => (string) $partner], ['status' => 'draft', 'group_id' => (string) $group]] as $params) {
            foreach (['admin' => $this->admin, 'role' => $own] as $who => $user) {
                $this->assertSame($this->apiIds($user, $params), $this->criteriaIds($user, $params), "$who: ".json_encode($params));
            }
        }
        $this->assertCount(4, $this->criteriaIds($this->admin, []), 'The administrator sees every document.');
        $this->assertCount(3, $this->criteriaIds($own, []), 'The role sees only the invoices.');
    }

    public function test_a_business_partner_with_an_explicit_type_that_does_not_track_them_answers_422(): void
    {
        $partner = $this->partner();
        $this->filterDocument($this->untracked, $this->admin, []);
        Sanctum::actingAs($this->admin);

        $this->getJson("/api/documents?counterparty_id=$partner&document_type_id={$this->untracked->id}")->assertUnprocessable()
            ->assertJsonPath('errors.counterparty_id.0', 'Typ „Smlouva“ nesleduje obchodní partnery.');
        $this->admin->forceFill(['locale' => 'en'])->save();
        $this->getJson("/api/documents?counterparty_id=$partner&document_type_id={$this->untracked->id}")->assertUnprocessable()
            ->assertJsonPath('errors.counterparty_id.0', 'The type “Smlouva” does not track business partners.');

        $group = $this->group('Vše', $this->invoice, $this->untracked);
        $this->getJson("/api/documents?counterparty_id=$partner&group_id=$group")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/documents?counterparty_id=$partner")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/documents?counterparty_id=$partner&document_type_id={$this->invoice->id}")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/documents?counterparty_id=$partner&document_type_id=999999")->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_the_shape_comes_first_then_every_404_then_the_422_by_the_type(): void
    {
        $partner = $this->partner();
        $restricted = $this->userOfTypes($this->untracked);
        Sanctum::actingAs($restricted);

        $missing = $this->getJson("/api/documents?counterparty_id=999999&document_type_id={$this->untracked->id}")->assertNotFound();
        $hidden = $this->getJson("/api/documents?counterparty_id=$partner&document_type_id={$this->untracked->id}")->assertNotFound();
        $this->assertSame($missing->json('message'), $hidden->json('message'), 'A hidden partner with a type without the switch answers like a missing one, before the 422.');

        $this->getJson('/api/documents?counterparty_id=999999&document_type_id=abc')->assertUnprocessable()->assertJsonValidationErrors('document_type_id');
        $empty = $this->group('Prázdná');
        $this->getJson("/api/documents?group_id=$empty&counterparty_id=$partner&document_type_id={$this->untracked->id}")->assertNotFound();
        $this->getJson('/api/documents?created_by=1')->assertUnprocessable()->assertJsonValidationErrors('created_by');

        try {
            DocumentListCriteria::fromParams(['related_to' => '999999'], $restricted);
            $this->fail('A missing anchor answers 404.');
        } catch (HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }
        $this->expectException(ValidationException::class);
        DocumentListCriteria::fromParams(['status' => 'unknown'], $restricted);
    }

    public function test_the_criteria_narrow_only_a_query_of_the_list(): void
    {
        $own = $this->userOfTypes($this->invoice);
        $mine = $this->filterDocument($this->invoice, $own, []);
        $this->filterDocument($this->untracked, $this->admin, []);
        $criteria = DocumentListCriteria::fromParams(['status' => 'draft'], $own);

        $this->assertSame([$mine->id], $criteria->query()->pluck('documents.id')->all());
        $this->assertCount(2, $criteria->narrow(Document::query())->get(), 'narrow() adds only the filters; the visibility comes from listedFor() before it.');
    }

    public function test_a_proposal_keeps_its_valid_parts_and_counts_the_invalid_ones(): void
    {
        $partner = $this->partner();
        $department = Department::factory()->create();
        $closed = Department::factory()->create(['active' => false]);
        $own = $this->userOfTypes($this->invoice, $this->untracked);
        $proposal = DocumentListCriteria::fromProposal([
            'document_type_id' => $this->invoice->id,
            'department_id' => (string) $department->id,
            'status' => 'approved',
            'without_partner' => true,
            'created' => ['period' => null, 'from' => '2026-01-01', 'to' => '2025-12-31'],
            'fields' => [
                ['key' => 'amount_due', 'min' => 1000.25, 'max' => 2e3, 'currency' => 'EUR'],
                ['key' => 'amount_due', 'max' => 999],
                ['key' => 'due_date', 'period' => 'last_month', 'to' => '2026-11-17'],
                ['key' => 'vs', 'contains' => 'ab', 'equals' => ['2026001']],
                ['key' => 'supplier', 'contains' => 'Netkraj'],
                ['due_date' => ['to' => '2026-11-17']],
            ],
            'group_id' => 5, 'created_by' => $this->admin->id, 'related_to' => 1, 'linked' => 'with', 'created_after' => '2026-01-01',
        ], $own, 'Europe/Prague', $partner);

        $this->assertSame([
            'document_type_id' => (string) $this->invoice->id, 'department_id' => (string) $department->id, 'status' => 'approved', 'counterparty_id' => (string) $partner,
            'created_from' => '2026-01-01', 'fields' => ['due_date' => ['period' => 'last_month'], 'amount_due' => ['currency' => 'EUR', 'min' => '1000.25', 'max' => '2000'], 'supplier' => ['contains' => 'Netkraj']],
        ], $proposal['criteria']->toParams(), 'Only the parts of the list; the author, the group, Propojení and the anchor are never proposed.');
        $this->assertSame(7, $proposal['dropped'], 'without_partner beside a found partner, the end before the start, a maximum below the minimum, the range beside the period, equals not a text, contains without a word, an entry without a key.');

        foreach ([
            'a type outside the catalog' => [['document_type_id' => $this->invoice->id], [$this->untracked->id], null, [], 1],
            'a type outside the role' => [['document_type_id' => $this->filterContractType()->id], null, null, [], 1],
            'fields without a type' => [['fields' => [['key' => 'vs', 'equals' => '1'], ['key' => 'supplier', 'equals' => '2']]], null, null, [], 2],
            'an inactive department, an id that is no number' => [['department_id' => $closed->id, 'status' => 5, 'document_type_id' => 'faktura'], null, null, [], 3],
            'a partner of a type without the switch' => [['document_type_id' => $this->untracked->id], null, $partner, ['document_type_id' => (string) $this->untracked->id], 1],
            'eleven fields' => [['document_type_id' => $this->invoice->id, 'fields' => array_fill(0, 11, ['key' => 'vs', 'equals' => '1'])], null, null, ['document_type_id' => (string) $this->invoice->id, 'fields' => ['vs' => ['equals' => '1']]], 1],
            'parts of another shape' => [['created' => 'this_year', 'fields' => 'vs', 'without_partner' => 'no'], null, null, [], 3],
            'nothing' => [[], null, null, [], 0],
        ] as $case => [$filters, $types, $found, $params, $dropped]) {
            $proposal = DocumentListCriteria::fromProposal($filters, $own, null, $found, $types);
            $this->assertSame([$params, $dropped], [$proposal['criteria']->toParams(), $proposal['dropped']], $case);
        }
        $this->noOurs();
        $this->assertSame([[], 1], array_values(array_map(fn ($part) => $part instanceof DocumentListCriteria ? $part->toParams() : $part, DocumentListCriteria::fromProposal(['without_partner' => true], $own, null, null))), 'No business partners in use.');
    }
}
