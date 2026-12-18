<?php

namespace Tests\Feature;

use App\Models\Counterparty;
use App\Models\Document;
use App\Models\DocumentLink;
use App\Models\DocumentType;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\BuildsCounterparties;
use Tests\TestCase;

/**
 * Milestone 22, part A7: the list of documents narrowed to a counterparty (counterparty_id) and carrying the
 * counterparties of its documents (with=counterparty, alone or in a comma-separated list with related). The filter is
 * Counterparties::filter() within DocumentAccess::listedFor, so the total of the list is the count on the page of the
 * counterparty, and only types with the switch Protistrany on count; a hidden counterparty answers exactly like a
 * missing one (404, as related_to), a merged id leads to its target only when the user sees the target. A page reads its
 * counterparties in two queries whatever its size; with=related alone stays as it was.
 */
class DocumentListCounterpartyTest extends TestCase
{
    use BuildsCounterparties, RefreshDatabase;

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

    /**
     * X on two invoices, an order and a contract and chosen by hand for another order; Y only on an order; Z only on a
     * contract; W from a remembered name, without documents. The type Smlouva is switched off afterwards, so its rows
     * stay stored but count nowhere. A plain invoice has no counterparty.
     *
     * @return array{x: int, y: int, z: int, w: int, docs: array<string, Document>}
     */
    private function world(): array
    {
        $docs = [
            'first' => $this->document($this->invoice),
            'second' => $this->document($this->invoice),
            'order' => $this->document($this->order),
            'contract' => $this->document($this->contract),
            'chosen' => $this->document($this->order),
            'yOrder' => $this->document($this->order),
            'zContract' => $this->document($this->contract),
            'plain' => $this->document($this->invoice),
        ];
        $this->counterparties()->sync([
            $docs['first']->id => self::party('company 41862739', 'vat CZ41862739'),
            $docs['second']->id => self::party('vat CZ41862739'),
            $docs['order']->id => self::party('company 41862739'),
            $docs['contract']->id => self::party('company 41862739'),
            $docs['yOrder']->id => self::party('vat GB318407265'),
            $docs['zContract']->id => self::party('company 52714069'),
        ]);
        $x = (int) $this->holder('company 41862739');
        $this->counterparties()->choose($this->requestBy($this->admin), $this->admin, $docs['chosen'], [$x]);
        $this->contract->forceFill(['counterparties' => false])->save();

        return [
            'x' => $x,
            'y' => (int) $this->holder('vat GB318407265'),
            'z' => (int) $this->holder('company 52714069'),
            'w' => $this->counterparties()->forName(self::party('company 47290615')),
            'docs' => $docs,
        ];
    }

    /**
     * A role of the given kind: of all types, seeing all their documents or only the user's own ones.
     */
    private function userOfAllTypes(bool $seesAll = true): User
    {
        $role = Role::query()->create(['name' => $seesAll ? 'Vše' : 'Jen vlastní', 'name_key' => $seesAll ? 'vse' : 'jen vlastni', 'all_types' => true, 'sees_all_documents' => $seesAll]);

        return User::factory()->create(['role_id' => $role->id]);
    }

    /**
     * @return TestResponse<Response>
     */
    private function listAs(User $user, string $query): TestResponse
    {
        Sanctum::actingAs($user);

        return $this->getJson('/api/documents?'.$query);
    }

    /**
     * The answer 404 of the list, without the trace of the test that asked (a debug answer names the place it was thrown).
     *
     * @return array<string, mixed>
     */
    private function notFound(User $user, string $query): array
    {
        return Arr::except((array) $this->listAs($user, $query)->assertNotFound()->json(), ['trace']);
    }

    /**
     * The ids of a page of the list, in its order.
     *
     * @return list<int>
     */
    private function ids(User $user, string $query): array
    {
        return array_column($this->listAs($user, $query)->assertOk()->json('data'), 'id');
    }

    /**
     * @param  list<Document>  $documents
     * @return list<int>
     */
    private static function idsOf(array $documents): array
    {
        return array_values(array_map(fn (Document $document) => $document->id, $documents));
    }

    private function merge(int $source, int $target): void
    {
        $this->counterparties()->merge($this->requestBy($this->admin), $this->admin, Counterparty::query()->findOrFail($source), Counterparty::query()->findOrFail($target));
    }

    public function test_the_filter_lists_the_documents_of_the_counterparty_the_user_finds_in_lists(): void
    {
        ['x' => $x, 'y' => $y, 'z' => $z, 'w' => $w, 'docs' => $docs] = $this->world();
        $invoices = $this->userOfTypes($this->invoice);
        $authored = $this->document($this->order, $invoices);
        $this->counterparties()->sync([$authored->id => self::party('company 41862739')]);

        $this->assertSame(self::idsOf([$docs['first'], $docs['second'], $docs['order'], $docs['chosen'], $authored]), $this->ids($this->admin, "counterparty_id=$x&sort=id"),
            'Automatic and manual rows of X; its contract of a type with the switch off, the order of Y and the plain invoice are left out.');
        $this->assertSame(self::idsOf([$docs['first'], $docs['second']]), $this->ids($invoices, "counterparty_id=$x&sort=id"),
            'A role of invoices finds only the invoices, not the order the user only authored (DocumentAccess::listedFor).');
        $this->assertSame(self::idsOf([$docs['order'], $docs['chosen'], $authored]), $this->ids($this->admin, "counterparty_id=$x&document_type_id={$this->order->id}&sort=id"), 'Together with the other filters.');
        $this->assertCount(5, $this->ids($this->admin, "counterparty_id=$x&sort=-name"), 'Sorted by name as well.');
        $this->assertSame(self::idsOf([$docs['yOrder']]), $this->ids($this->admin, "counterparty_id=$y"));
        $this->assertSame([], $this->ids($this->admin, "counterparty_id=$z"), 'The administrator sees Z, whose only type is switched off: no document.');
        $this->assertSame([], $this->ids($this->admin, "counterparty_id=$w"), 'W has no documents.');
        $this->assertCount(9, $this->ids($this->admin, 'sort=id'), 'Without the filter the list is whole.');

        $page = $this->listAs($this->admin, "counterparty_id=$x&with=related,counterparty&per_page=2&sort=id")->assertOk();
        $this->assertSame([5, 2], [$page->json('meta.total'), count($page->json('data'))]);
        parse_str((string) parse_url((string) $page->json('links.next'), PHP_URL_QUERY), $next);
        $this->assertSame([(string) $x, 'related,counterparty', '2'], [$next['counterparty_id'] ?? null, $next['with'] ?? null, $next['page'] ?? null], 'The next page keeps the filter and the list of with.');
    }

    public function test_the_total_of_the_filtered_list_is_the_count_on_the_page_of_the_counterparty(): void
    {
        ['x' => $x, 'y' => $y, 'w' => $w] = $this->world();
        $invoices = $this->userOfTypes($this->invoice);
        $orders = $this->userOfTypes($this->order);
        $own = $this->userOfAllTypes(seesAll: false);
        $this->counterparties()->sync([
            $this->document($this->order, $invoices)->id => self::party('company 41862739'),
            $this->document($this->invoice, $own)->id => self::party('vat CZ41862739'),
        ]);
        $users = ['admin' => $this->admin, 'invoices' => $invoices, 'orders' => $orders, 'own' => $own];
        $counterparties = ['x' => $x, 'y' => $y, 'w' => $w, 'missing' => 999999];

        $totals = [];
        $counts = [];
        foreach ($users as $label => $user) {
            foreach ($counterparties as $name => $id) {
                $response = $this->listAs($user, "counterparty_id=$id&per_page=1");
                $visible = $this->counterparties()->visibleFor($user, $id);
                $totals[$label][$name] = $response->status() === 404 ? null : $response->assertOk()->json('meta.total');
                $counts[$label][$name] = $visible === null ? null : $this->counterparties()->detailFor($user, $visible)['documents_count'];
            }
        }
        $expected = [
            'admin' => ['x' => 6, 'y' => 1, 'w' => 0, 'missing' => null],
            'invoices' => ['x' => 3, 'y' => null, 'w' => null, 'missing' => null],
            'orders' => ['x' => 3, 'y' => 1, 'w' => null, 'missing' => null],
            'own' => ['x' => 1, 'y' => null, 'w' => null, 'missing' => null],
        ];
        $this->assertSame($expected, $counts, 'The counts on the pages of the counterparties (null: hidden or missing).');
        $this->assertSame($expected, $totals, 'meta.total of the filtered list is the count on the page; 404 where the page is hidden.');

        $this->merge($y, $x);
        $this->assertSame([7, 7], [$this->listAs($this->admin, "counterparty_id=$y")->assertOk()->json('meta.total'), $this->counterparties()->detailFor($this->admin, Counterparty::query()->findOrFail($x))['documents_count']],
            'A merged id lists its target with the count of its page.');
    }

    public function test_a_hidden_counterparty_answers_exactly_like_a_missing_one(): void
    {
        ['x' => $x, 'y' => $y, 'z' => $z, 'w' => $w, 'docs' => $docs] = $this->world();
        $invoices = $this->userOfTypes($this->invoice);
        $orders = $this->userOfTypes($this->order);
        $everything = $this->userOfAllTypes();

        $missing = $this->notFound($invoices, 'counterparty_id=999999');
        foreach (['Y only on an order, a type the role does not see' => $y, 'Z only on a contract, a type with the switch off' => $z, 'W without documents' => $w] as $why => $id) {
            foreach (['', '&with=counterparty', '&with=related,counterparty&document_type_id='.$this->invoice->id] as $more) {
                $this->assertSame($missing, $this->notFound($invoices, "counterparty_id=$id$more"), "$why answers like a missing one ($more).");
            }
        }
        $this->assertSame($missing, $this->notFound($everything, "counterparty_id=$z"), 'A role of all types does not see a counterparty only on a type with the switch off.');
        $this->assertSame(self::idsOf([$docs['yOrder']]), $this->ids($everything, "counterparty_id=$y"));
        $this->assertSame($missing, $this->notFound($this->admin, 'counterparty_id=999999'));

        $this->merge($w, $y);
        $this->assertSame($missing, $this->notFound($invoices, "counterparty_id=$w"), 'A merged id whose target is hidden answers like a missing one.');
        $this->assertSame(self::idsOf([$docs['yOrder']]), $this->ids($orders, "counterparty_id=$w"), 'A merged id lists its visible target.');
        $this->merge($y, $x);
        foreach ([$y, $w] as $merged) {
            $this->assertSame(self::idsOf([$docs['first'], $docs['second']]), $this->ids($invoices, "counterparty_id=$merged&sort=id"), 'Merged (also earlier into the source) into a target the user sees.');
        }

        foreach (['0', '-1', 'abc', '1.5'] as $invalid) {
            $this->listAs($invoices, "counterparty_id=$invalid")->assertUnprocessable()->assertJsonValidationErrors('counterparty_id');
        }
    }

    public function test_with_counterparty_gives_every_document_its_counterparties_alone_or_in_a_list_with_related(): void
    {
        $both = $this->document($this->invoice);
        $chosen = $this->document($this->order);
        $plain = $this->document($this->invoice);
        $contract = $this->document($this->contract);
        $this->counterparties()->sync([
            $both->id => self::party('vat DE274961538', 'vat GB318407265', 'company 41862739', 'vat CZ41862739'),
            $contract->id => self::party('company 52714069'),
        ], [], [$both->id => [['kind' => 'vat', 'value' => 'GB318407265', 'name' => 'Harrowgate Joinery Ltd']]]);
        $czech = (int) $this->holder('company 41862739');
        $british = (int) $this->holder('vat GB318407265');
        $german = (int) $this->holder('vat DE274961538');
        $this->counterparties()->name($this->requestBy($this->admin), $this->admin, Counterparty::query()->findOrFail($czech), 'Beta s.r.o.');
        $bare = Counterparty::query()->create();
        $this->counterparties()->choose($this->requestBy($this->admin), $this->admin, $chosen, [$bare->id, $czech]);
        $this->contract->forceFill(['counterparties' => false])->save();
        [$a, $b] = DocumentLink::pair($both->id, $chosen->id);
        DocumentLink::query()->create(['document_a_id' => $a, 'document_b_id' => $b, 'origin' => DocumentLink::ORIGIN_MANUAL, 'created_by' => $this->admin->id]);

        $page = fn (string $with) => $this->listAs($this->admin, "sort=id&with=$with")->assertOk()->collect('data')->keyBy('id')->all();
        $listed = $page('counterparty');
        $this->assertSame([
            $both->id => [
                ['id' => $czech, 'name' => 'Beta s.r.o.', 'name_proposed' => false, 'identifier' => ['kind' => 'company', 'value' => '41862739'], 'source' => 'auto'],
                ['id' => $british, 'name' => 'Harrowgate Joinery Ltd', 'name_proposed' => true, 'identifier' => ['kind' => 'vat', 'value' => 'GB318407265'], 'source' => 'auto'],
                ['id' => $german, 'name' => null, 'name_proposed' => false, 'identifier' => ['kind' => 'vat', 'value' => 'DE274961538'], 'source' => 'auto'],
            ],
            $chosen->id => [
                ['id' => $czech, 'name' => 'Beta s.r.o.', 'name_proposed' => false, 'identifier' => ['kind' => 'company', 'value' => '41862739'], 'source' => 'manual'],
                ['id' => $bare->id, 'name' => null, 'name_proposed' => false, 'identifier' => null, 'source' => 'manual'],
            ],
            $plain->id => [],
            $contract->id => [],
        ], array_map(fn (array $row) => $row['counterparties'], $listed), 'By name, unnamed last; company identifiers first, null without an identifier; a proposed name marked; nothing of a type with the switch off.');
        $this->assertSame([], array_filter($listed, fn (array $row) => array_key_exists('related', $row)), 'with=counterparty alone adds no related.');

        $related = $page('related');
        $this->assertSame([], array_filter($related, fn (array $row) => array_key_exists('counterparties', $row)), 'with=related alone adds no counterparties.');
        $this->assertSame(['document_type' => ['id' => $this->order->id, 'name' => 'Objednávka', 'color' => $this->order->color, 'icon' => $this->order->icon], 'count' => 1], $related[$both->id]['related'][0] ?? null);
        foreach (['related,counterparty', 'counterparty,related', 'related,related,counterparty'] as $with) {
            $combined = $page($with);
            $this->assertSame($related, array_map(fn (array $row) => array_diff_key($row, ['counterparties' => true]), $combined), "$with: related as with=related alone.");
            $this->assertSame(array_map(fn (array $row) => $row['counterparties'], $listed), array_map(fn (array $row) => $row['counterparties'], $combined), "$with: counterparties as with=counterparty alone.");
        }
        $this->assertSame([], array_filter($this->listAs($this->admin, 'sort=id')->assertOk()->json('data'), fn (array $row) => array_key_exists('related', $row) || array_key_exists('counterparties', $row)), 'Without with neither.');

        $invoices = $this->userOfTypes($this->invoice);
        $this->assertSame([$both->id => $listed[$both->id]['counterparties'], $plain->id => []],
            array_map(fn (array $row) => $row['counterparties'], $this->listAs($invoices, 'sort=id&with=counterparty')->assertOk()->collect('data')->keyBy('id')->all()), 'A user gets the counterparties of the documents listed for them.');

        foreach (['files', 'related,files', 'related,', ',related', 'related, counterparty', 'related;counterparty', 'Counterparty', 'related,counterparty,'] as $invalid) {
            $this->listAs($this->admin, 'with='.urlencode($invalid))->assertUnprocessable()->assertJsonValidationErrors('with');
        }
        $this->listAs($this->admin, 'with[]=related')->assertUnprocessable()->assertJsonValidationErrors('with');
        $this->listAs($this->admin, 'with=')->assertOk();
    }

    public function test_with_counterparty_reads_a_whole_page_in_two_queries(): void
    {
        $invoices = $this->userOfTypes($this->invoice);
        $made = 0;
        $add = function (int $documents) use (&$made): void {
            $parties = [];
            for ($i = 0; $i < $documents; $i++) {
                $made++;
                $parties[$this->document($this->invoice)->id] = self::party('company '.(30000000 + $made), 'vat GB318407265');
            }
            $this->counterparties()->sync($parties);
        };
        $queries = function (string $query) use ($invoices): int {
            $this->listAs($invoices, 'per_page=100&'.$query)->assertOk();
            $count = 0;
            DB::listen(function () use (&$count) {
                $count++;
            });
            $this->listAs($invoices, 'per_page=100&'.$query)->assertOk();

            return $count;
        };

        $add(3);
        $small = [$queries(''), $queries('with=counterparty')];
        $add(27);
        $this->assertCount(30, $this->listAs($invoices, 'per_page=100&with=counterparty')->assertOk()->json('data'));
        $large = [$queries(''), $queries('with=counterparty')];

        $this->assertSame(2, $small[1] - $small[0], 'The rows with the names, then the identifiers.');
        $this->assertSame($small, $large, 'No query per document.');
    }
}
