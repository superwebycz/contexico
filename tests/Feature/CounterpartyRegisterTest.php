<?php

namespace Tests\Feature;

use App\Documents\CompanyIdentifiers;
use App\Models\Counterparty;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\BuildsCounterparties;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * Milestone 22, part A6: the register of counterparties through GET /api/counterparties and GET
 * /api/counterparties/{counterparty}. A user sees a counterparty only with a document the user finds in lists of a type
 * with the switch on, and counts only those documents (6b); the administrator sees every counterparty that is not
 * merged, also without documents, and alone may ask for those without documents. A hidden counterparty answers exactly
 * like a missing one, a merged id gives its visible target. Names are searched in the full text (committed data),
 * identifiers exactly. The register is empty without Naše firma, and /api/me tells whether counterparties are in use.
 */
class CounterpartyRegisterTest extends TestCase
{
    use BuildsCounterparties, CommitsFulltextData;

    private User $admin;

    private DocumentType $invoice;

    private DocumentType $order;

    private DocumentType $contract;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        $this->invoice = $this->partyType('Faktura');
        $this->order = $this->partyType('Objednávka');
        $this->contract = $this->partyType('Smlouva');
        $this->ours();
    }

    private function document(DocumentType $type, ?User $owner = null): Document
    {
        return $this->partyDocument($type, $owner ?? $this->admin);
    }

    private function named(int $id, string $name): void
    {
        $this->counterparties()->name($this->requestBy($this->admin), $this->admin, Counterparty::query()->findOrFail($id), $name);
    }

    /**
     * @return TestResponse<Response>
     */
    private function getAs(User $user, string $url): TestResponse
    {
        Sanctum::actingAs($user);

        return $this->getJson($url);
    }

    /**
     * The register as id => documents_count, in its order.
     *
     * @return array<int, int>
     */
    private function register(User $user, string $query = ''): array
    {
        return array_column($this->getAs($user, '/api/counterparties'.($query === '' ? '' : '?'.$query))->assertOk()->json('data'), 'documents_count', 'id');
    }

    /**
     * The answer 404, without the trace of the test that asked (a debug answer names the place it was thrown).
     *
     * @return array<string, mixed>
     */
    private function notFound(User $user, string $url): array
    {
        return Arr::except((array) $this->getAs($user, $url)->assertNotFound()->json(), ['trace']);
    }

    /**
     * X has two invoices and an order, Y only an order, Z only a contract, whose type is switched off after it got its
     * counterparty, W comes from a remembered name without documents.
     *
     * @return array{x: int, y: int, z: int, w: int}
     */
    private function world(): array
    {
        $x = $this->counterpartyOn($this->document($this->invoice), 'company 41862739', 'vat CZ41862739');
        $this->counterparties()->sync([$this->document($this->invoice)->id => self::party('company 41862739'), $this->document($this->order)->id => self::party('vat CZ41862739')]);
        $y = $this->counterpartyOn($this->document($this->order), 'vat GB318407265');
        $z = $this->counterpartyOn($this->document($this->contract), 'company 52714069');
        $this->contract->forceFill(['counterparties' => false])->save();
        $w = $this->counterparties()->forName(self::party('company 47290615'));

        return ['x' => $x, 'y' => $y, 'z' => $z, 'w' => $w];
    }

    public function test_a_user_sees_only_counterparties_of_documents_listed_for_them_counted_from_those_and_the_administrator_sees_all(): void
    {
        ['x' => $x, 'y' => $y, 'z' => $z, 'w' => $w] = $this->world();
        $this->named($y, 'Alfa Joinery Ltd');
        $this->named($x, 'Beta s.r.o.');
        $invoices = $this->userOfTypes($this->invoice);

        $page = $this->getAs($invoices, '/api/counterparties')->assertOk();
        $this->assertSame([
            'data' => [['id' => $x, 'name' => 'Beta s.r.o.', 'name_proposed' => false, 'identifiers' => [['kind' => 'company', 'value' => '41862739'], ['kind' => 'vat', 'value' => 'CZ41862739']], 'documents_count' => 2]],
            'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 25, 'total' => 1, 'our_company_missing' => false],
        ], $page->json(), 'A role of invoices sees X with its two invoices only (6b).');
        $this->assertSame([$y => 1, $x => 3, $z => 0, $w => 0], $this->register($this->admin), 'By name, unnamed last, then id; a switched-off type and a counterparty without documents count 0.');
        $this->assertSame([$z => 0, $w => 0], $this->register($this->admin, 'without_documents=1'));
        $this->assertSame($this->register($this->admin), $this->register($this->admin, 'without_documents=0'));

        $this->getAs($invoices, '/api/counterparties?without_documents=1')->assertForbidden()
            ->assertExactJson(['error' => ['code' => 'not_allowed', 'message' => __('dms.counterparties.errors.not_allowed')]]);
        $this->assertSame([$x => 2], $this->register($invoices, 'without_documents=0'));
        $this->getAs($invoices, '/api/counterparties?without_documents=yes')->assertUnprocessable()->assertJsonValidationErrors('without_documents');

        $detail = $this->getAs($invoices, "/api/counterparties/$x")->assertOk()->json();
        $ids = array_column($detail['data']['identifiers'], 'id');
        $this->assertSame([
            'data' => [
                'id' => $x, 'name' => 'Beta s.r.o.', 'name_proposed' => false,
                'identifiers' => [['id' => $ids[0], 'kind' => 'company', 'value' => '41862739', 'by_person' => false], ['id' => $ids[1], 'kind' => 'vat', 'value' => 'CZ41862739', 'by_person' => false]],
                'other_names' => [],
                'documents_count' => 2,
                'by_type' => [['document_type' => ['id' => $this->invoice->id, 'name' => 'Faktura', 'color' => $this->invoice->color, 'icon' => $this->invoice->icon], 'count' => 2]],
                'can_name' => false, 'can_rename' => false, 'can_manage' => false,
            ],
            'meta' => ['requested_id' => $x],
        ], $detail, 'The page counts the invoices only and the user may neither rename nor manage.');
        $admin = $this->getAs($this->admin, "/api/counterparties/$x")->assertOk();
        $this->assertSame([3, [$this->invoice->id => 2, $this->order->id => 1], true, true, false],
            [$admin->json('data.documents_count'), array_column(array_map(fn (array $row) => ['id' => $row['document_type']['id'], 'count' => $row['count']], $admin->json('data.by_type')), 'count', 'id'), $admin->json('data.can_rename'), $admin->json('data.can_manage'), $admin->json('data.can_name')]);
        $this->assertSame([0, [], true], [$this->getAs($this->admin, "/api/counterparties/$w")->assertOk()->json('data.documents_count'), $this->getAs($this->admin, "/api/counterparties/$z")->json('data.by_type'), $this->getAs($this->admin, "/api/counterparties/$w")->json('data.can_name')]);

        $missing = $this->notFound($invoices, '/api/counterparties/999999');
        foreach (['Y only on an order' => $y, 'Z only on a type with the switch off' => $z, 'W without documents' => $w] as $why => $hidden) {
            $this->assertSame($missing, $this->notFound($invoices, "/api/counterparties/$hidden"), "$why answers like a missing one.");
        }
        $this->assertSame($missing, $this->notFound($this->admin, '/api/counterparties/999999'));
        $this->getAs($invoices, '/api/counterparties/abc')->assertNotFound();
        $this->getAs($invoices, '/api/counterparties/99999999999999999999')->assertNotFound();

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/counterparties')->assertUnauthorized();
        $this->getJson("/api/counterparties/$x")->assertUnauthorized();
    }

    public function test_the_register_finds_names_by_their_beginnings_and_identifiers_exactly(): void
    {
        $javor = $this->counterpartyOn($this->document($this->invoice), 'company 12345678', 'vat CZ12345678');
        $alej = $this->counterpartyOn($this->document($this->invoice), 'vat GB123456789');
        $rybnik = $this->counterpartyOn($this->document($this->invoice), 'company 123456789');
        $hidden = $this->counterpartyOn($this->document($this->order), 'vat DE274961538');
        $this->named($javor, 'Truhlářství Javor s.r.o.');
        $this->named($alej, 'Javorová alej a.s.');
        $this->named($rybnik, 'Elektro Rybník');
        $this->named($hidden, 'Javorový háj GmbH');
        $invoices = $this->userOfTypes($this->invoice);

        $this->assertSame([$alej, $javor], array_keys($this->register($invoices, 'q=javor')), 'Every word a prefix; a counterparty the user does not see is not found.');
        $this->assertSame([$alej, $hidden, $javor], array_keys($this->register($this->admin, 'q=Jav')));
        $this->assertSame([$javor], array_keys($this->register($invoices, 'q='.urlencode('truhlářství javor'))), 'Every word must match.');
        foreach ([['123 45 678', $javor], ['cz 123 456 78', $javor], ['CZ12345678', $javor], ['gb 123 4567 89', $alej], ['12-3456789', $rybnik], ['123456789', $rybnik]] as [$q, $id]) {
            $this->assertSame([$id], array_keys($this->register($invoices, 'q='.urlencode($q))), "$q is an identifier, found exactly (also through the twin of an IČO or a Czech DIČ).");
        }
        $this->assertSame($this->getAs($invoices, '/api/counterparties?q=99999999')->assertOk()->json(), $this->getAs($invoices, '/api/counterparties?q=de274961538')->assertOk()->json(),
            'The identifier of a counterparty the user does not see finds exactly what an identifier nobody holds finds.');
        $this->assertSame([$hidden], array_keys($this->register($this->admin, 'q=de274961538')));

        foreach (['a', 'ab', 'the', ' – '] as $q) {
            $this->getAs($invoices, '/api/counterparties?q='.urlencode($q))->assertUnprocessable()
                ->assertExactJson(['error' => ['code' => 'query_too_short', 'message' => __('dms.counterparties.errors.query_too_short', ['min' => 3])]]);
        }
        $this->getAs($invoices, '/api/counterparties?q='.str_repeat('a', 101))->assertUnprocessable()->assertJsonValidationErrors('q');
        $this->assertSame([$alej, $javor], array_keys($this->register($invoices, 'q='.urlencode(str_repeat('javor ', 16).'javo'))), 'A query of 100 characters is searched.');
        $this->getAs($invoices, '/api/counterparties?q[]=javor')->assertUnprocessable()->assertJsonValidationErrors('q');
        $this->assertSame([$rybnik, $alej, $javor], array_keys($this->register($invoices, 'q=')), 'An empty query is the whole register.');
    }

    public function test_a_name_with_a_number_is_found_although_the_query_also_reads_as_an_identifier(): void
    {
        $studio = $this->counterpartyOn($this->document($this->invoice), 'company 23456789');
        $hotel = $this->counterpartyOn($this->document($this->invoice), 'vat GB234567891');
        $this->named($studio, 'Studio 2024 s.r.o.');
        $this->named($hotel, 'Hotel 1234 Praha');
        $invoices = $this->userOfTypes($this->invoice);
        $this->assertSame('STUDIO2024', CompanyIdentifiers::normalize(CompanyIdentifiers::VAT, 'Studio 2024'), 'The query reads as a VAT number.');

        $this->assertSame([$studio], array_keys($this->register($invoices, 'q='.urlencode('Studio 2024'))), 'The name is searched too (decision of the user 2026-11-17).');
        $this->assertSame([$hotel], array_keys($this->register($invoices, 'q='.urlencode('hotel 1234'))));
        $this->assertSame([$hotel], array_keys($this->register($invoices, 'q='.urlencode('gb 234 5678 91'))), 'An identifier with letters is still found by its number.');
        $this->assertSame([$studio], array_keys($this->register($invoices, 'q=23456789')), 'A query of digits only searches the identifiers.');
    }

    public function test_a_merged_id_gives_its_visible_target_and_the_register_leaves_merged_ones_out(): void
    {
        ['x' => $x, 'y' => $y, 'z' => $z, 'w' => $w] = $this->world();
        $invoices = $this->userOfTypes($this->invoice);
        $merge = fn (int $source, int $target) => $this->counterparties()->merge($this->requestBy($this->admin), $this->admin, Counterparty::query()->findOrFail($source), Counterparty::query()->findOrFail($target));

        $merge($y, $x);
        $merged = $this->getAs($invoices, "/api/counterparties/$y")->assertOk();
        $this->assertSame([$x, $y, 2], [$merged->json('data.id'), $merged->json('meta.requested_id'), $merged->json('data.documents_count')], 'The page of the target with the id asked for.');
        $this->assertSame($this->getAs($invoices, "/api/counterparties/$x")->json('data'), $merged->json('data'));
        $this->assertSame([$x => 4, $z => 0, $w => 0], $this->register($this->admin), 'The merged one is gone from the register; its order counts for the target.');

        $merge($w, $z);
        $this->assertSame($this->notFound($invoices, '/api/counterparties/999999'), $this->notFound($invoices, "/api/counterparties/$w"), 'Merged into a target the user does not see: like a missing one.');
        $this->assertSame([$z, $w], [$this->getAs($this->admin, "/api/counterparties/$w")->assertOk()->json('data.id'), $this->getAs($this->admin, "/api/counterparties/$w")->json('meta.requested_id')]);
        $merge($z, $x);
        $this->assertSame($x, $this->getAs($invoices, "/api/counterparties/$w")->assertOk()->json('data.id'), 'A counterparty merged earlier into the source leads to the final target.');
    }

    public function test_the_register_pages_by_name_at_most_fifty_and_is_empty_without_our_company(): void
    {
        $ids = [];
        foreach (['Delta', 'Alfa', 'Echo', 'Beta', 'Gama'] as $n => $name) {
            $ids[$name] = $this->counterpartyOn($this->document($this->invoice), 'company '.(41862700 + $n));
            $this->named($ids[$name], $name.' s.r.o.');
        }
        $invoices = $this->userOfTypes($this->invoice);

        $page = $this->getAs($invoices, '/api/counterparties?per_page=2&page=2')->assertOk();
        $this->assertSame([[$ids['Delta'], $ids['Echo']], ['current_page' => 2, 'last_page' => 3, 'per_page' => 2, 'total' => 5, 'our_company_missing' => false]], [array_column($page->json('data'), 'id'), $page->json('meta')]);
        $this->assertSame([$ids['Gama']], array_column($this->getAs($invoices, '/api/counterparties?per_page=2&page=3')->json('data'), 'id'));
        $this->assertSame([], $this->getAs($invoices, '/api/counterparties?per_page=2&page=4')->assertOk()->json('data'));
        $this->assertSame([50, 25], [$this->getAs($invoices, '/api/counterparties?per_page=50')->assertOk()->json('meta.per_page'), $this->getAs($invoices, '/api/counterparties')->json('meta.per_page')]);
        foreach (['per_page=51', 'per_page=0', 'per_page=abc', 'page=0', 'page=-1'] as $query) {
            $this->getAs($invoices, '/api/counterparties?'.$query)->assertUnprocessable()->assertJsonValidationErrors(explode('=', $query)[0]);
        }

        $this->assertSame([true, true], [$this->getAs($invoices, '/api/me')->assertOk()->json('meta.counterparties_available'), $this->getAs($this->admin, '/api/me')->json('meta.counterparties_available')]);
        $this->noOurs();
        foreach ([$invoices, $this->admin] as $user) {
            $this->getAs($user, '/api/counterparties?q=alfa')->assertOk()
                ->assertExactJson(['data' => [], 'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 25, 'total' => 0, 'our_company_missing' => true]]);
            $this->assertFalse($this->getAs($user, '/api/me')->json('meta.counterparties_available'), 'Without Naše firma counterparties are not in use.');
        }
        $this->ours();
        DocumentType::query()->update(['counterparties' => false]);
        $this->assertFalse($this->getAs($this->admin, '/api/me')->json('meta.counterparties_available'), 'Nor without a type with the switch on.');
        $this->assertFalse($this->getAs($this->admin, '/api/counterparties')->assertOk()->json('meta.our_company_missing'));
    }
}
