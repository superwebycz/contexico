<?php

namespace Tests\Feature;

use App\Documents\DocumentListCriteria;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsCounterparties;
use Tests\Concerns\BuildsListFilters;
use Tests\TestCase;

/**
 * Milestone 23, part A3: counterparty_id=none lists the documents without a business partner — of types with the switch
 * on, with no row of a counterparty and with the counterparties already computed — and counts only documents the user
 * may see. With an explicit type that does not track business partners and without Naše firma it answers 422.
 */
class DocumentListWithoutCounterpartyTest extends TestCase
{
    use BuildsCounterparties, BuildsListFilters, RefreshDatabase;

    private User $admin;

    private DocumentType $invoice;

    private DocumentType $order;

    private DocumentType $untracked;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        $this->invoice = $this->filterInvoiceType();
        $this->order = $this->partyType('Objednávka');
        $this->untracked = $this->partyType('Smlouva', false);
        $this->ours();
    }

    private function computed(Document ...$documents): void
    {
        DB::table('documents')->whereIn('id', array_map(fn (Document $document) => $document->id, $documents))->update(['counterparties_refreshed_at' => now()]);
    }

    /**
     * @return list<int>
     */
    private function ids(User $user, string $query): array
    {
        Sanctum::actingAs($user);
        $ids = array_values(array_map('intval', $this->getJson("/api/documents?$query&per_page=100")->assertOk()->json('data.*.id')));
        sort($ids);

        return $ids;
    }

    public function test_the_documents_without_a_business_partner_are_those_computed_without_a_row_of_tracked_types(): void
    {
        $other = $this->userOfTypes($this->invoice);
        $with = $this->filterDocument($this->invoice, $this->admin, ['supplier' => 'Netkraj']);
        $without = $this->filterDocument($this->invoice, $this->admin, ['supplier' => 'Bez IČO']);
        $order = $this->partyDocument($this->order, $this->admin);
        $waiting = $this->filterDocument($this->invoice, $this->admin, []);
        $untracked = $this->partyDocument($this->untracked, $this->admin);
        $theirs = $this->filterDocument($this->invoice, $other, []);
        $this->counterparties()->sync([$with->id => self::party('company 41862739')]);
        $this->computed($with, $without, $order, $untracked, $theirs);

        $this->assertSame(self::filterIds([$without, $order, $theirs]), $this->ids($this->admin, 'counterparty_id=none'), 'Not the one with a partner, not the one waiting for its computation, not a type without the switch.');
        $this->assertSame(self::filterIds([$without, $theirs]), $this->ids($this->admin, "counterparty_id=none&document_type_id={$this->invoice->id}"));
        $this->assertSame(self::filterIds([$without, $theirs]), $this->ids($other, 'counterparty_id=none'), 'The role counts only the invoices it sees.');
        Sanctum::actingAs($other);
        $this->getJson('/api/documents?counterparty_id=none&per_page=1')->assertOk()->assertJsonPath('meta.total', 2);
        $this->assertNotContains($waiting->id, $this->ids($this->admin, 'counterparty_id=none'));

        $this->assertSame(['counterparty_id' => 'none'], DocumentListCriteria::fromParams(['counterparty_id' => 'none'], $this->admin)->toParams());
    }

    public function test_none_answers_422_with_a_type_that_does_not_track_partners_and_without_naše_firma(): void
    {
        Sanctum::actingAs($this->admin);
        $this->getJson("/api/documents?counterparty_id=none&document_type_id={$this->untracked->id}")->assertUnprocessable()
            ->assertJsonPath('errors.counterparty_id.0', 'Typ „Smlouva“ nesleduje obchodní partnery.');
        foreach (['0', '-1', 'abc', 'None', '1.5'] as $wrong) {
            $this->getJson("/api/documents?counterparty_id=$wrong")->assertUnprocessable()->assertJsonValidationErrors('counterparty_id');
        }

        $this->noOurs();
        $this->getJson('/api/documents?counterparty_id=none')->assertUnprocessable()->assertJsonPath('errors.counterparty_id.0', 'Obchodní partneři nejsou zapnutí.');
        $this->admin->forceFill(['locale' => 'en'])->save();
        $this->getJson('/api/documents?counterparty_id=none')->assertUnprocessable()->assertJsonPath('errors.counterparty_id.0', 'Business partners are not switched on.');
    }
}
