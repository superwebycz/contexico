<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\BuildsCounterparties;
use Tests\TestCase;

/**
 * Milestone 22, part M: the register of counterparties, the page of a counterparty and the document list filtered by a
 * counterparty over 2,000 documents and 400 counterparties, as the administrator and as a user with a role on one type.
 * The number of queries does not grow with the page (25 or 50 counterparties, 25 or 100 documents) nor with the number
 * of documents of a counterparty (4 or 500); each answer stays under MAX_MS as the median of five runs, so that one slow
 * moment of the machine does not fail it. The limit catches a lost index or a query per row, not small changes; the
 * times measured on the development machine are in the checkpoint of part M (pattern SearchPerformanceTest).
 */
class CounterpartyPerformanceTest extends TestCase
{
    use BuildsCounterparties, RefreshDatabase;

    private const DOCUMENTS = 2000;

    private const COUNTERPARTIES = 400;

    private const MAX_MS = 1000;

    /**
     * What was measured, label => median in ms.
     *
     * @var array<string, float>
     */
    protected array $measured = [];

    public function test_the_register_the_page_and_the_filter_stay_under_the_limit_with_a_constant_number_of_queries(): void
    {
        $this->ours();
        $admin = User::factory()->admin()->create();
        $invoice = $this->partyType('Faktura');
        $order = $this->partyType('Objednávka');
        $invoices = $this->userOfTypes($invoice);
        $department = Department::factory()->create();
        $now = now();

        foreach (array_chunk(range(1, self::DOCUMENTS), 500) as $chunk) {
            DB::table('documents')->insert(array_map(fn (int $i) => [
                'document_type_id' => intdiv($i - 1, 4) % 2 === 0 ? $invoice->id : $order->id, 'type_version' => 1, 'department_id' => $department->id, 'status' => 'draft', 'metadata' => '{}',
                'name' => sprintf('Doklad %04d', $i), 'created_by' => $admin->id, 'created_at' => $now, 'updated_at' => $now,
            ], $chunk));
        }
        $ids = array_values(array_map('intval', DB::table('documents')->orderBy('id')->pluck('id')->all()));
        $parties = [];
        foreach ($ids as $index => $id) {
            $parties[$id] = self::party('company '.(10000000 + ($index % 4 === 0 ? 0 : 1 + $index % (self::COUNTERPARTIES - 1))));
        }
        foreach (array_chunk($parties, 500, true) as $batch) {
            $this->counterparties()->sync($batch);
        }
        $this->assertSame(self::COUNTERPARTIES, DB::table('counterparties')->count());
        $big = (int) $this->holder('company 10000000');
        $small = (int) DB::table('document_counterparties as dc')->join('documents as d', 'd.id', '=', 'dc.document_id')
            ->where('d.document_type_id', $invoice->id)->where('dc.counterparty_id', '!=', $big)->orderBy('dc.counterparty_id')->value('dc.counterparty_id');
        $this->assertSame(500, DB::table('document_counterparties')->where('counterparty_id', $big)->count());
        $this->assertLessThan(10, DB::table('document_counterparties')->where('counterparty_id', $small)->count());

        foreach (['admin' => $admin, 'user' => $invoices] as $who => $user) {
            $this->assertSame(
                $this->queries($user, '/api/counterparties?per_page=25'),
                $this->queries($user, '/api/counterparties?per_page=50'),
                "$who: the register reads a page of 50 in as many queries as a page of 25.",
            );
            $this->assertSame(
                $this->queries($user, "/api/counterparties/$small"),
                $this->queries($user, "/api/counterparties/$big"),
                "$who: the page of a counterparty with 500 documents takes as many queries as one with a few.",
            );
            $this->assertSame(
                $this->queries($user, "/api/documents?counterparty_id=$big&with=counterparty&per_page=25"),
                $this->queries($user, "/api/documents?counterparty_id=$big&with=counterparty&per_page=100"),
                "$who: the filtered list of 100 documents takes as many queries as 25.",
            );

            $this->assertCount(25, $this->measure("$who register", $user, '/api/counterparties')->json('data'));
            $this->measure("$who page", $user, "/api/counterparties/$big")->assertJsonPath('data.id', $big);
            $this->assertCount(25, $this->measure("$who filter", $user, "/api/documents?counterparty_id=$big&with=counterparty")->json('data'));
        }
        $this->assertSame(500, $this->getAs($admin, "/api/counterparties/$big")->assertOk()->json('data.documents_count'));
        $this->assertSame(250, $this->getAs($invoices, "/api/counterparties/$big")->assertOk()->json('data.documents_count'), 'The user counts the invoices only.');
    }

    /**
     * @return TestResponse<Response>
     */
    private function getAs(User $user, string $url): TestResponse
    {
        Sanctum::actingAs($user);

        return $this->getJson($url);
    }

    private function queries(User $user, string $url): int
    {
        $this->getAs($user, $url)->assertOk();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->getAs($user, $url)->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    /**
     * The median of five runs, kept in $measured and held under MAX_MS.
     *
     * @return TestResponse<Response>
     */
    private function measure(string $label, User $user, string $url): TestResponse
    {
        $times = [];
        $response = null;
        for ($run = 0; $run < 5; $run++) {
            $start = microtime(true);
            $response = $this->getAs($user, $url)->assertOk();
            $times[] = (microtime(true) - $start) * 1000;
        }
        sort($times);
        $this->measured[$label] = round($times[2], 1);
        $this->assertLessThan(self::MAX_MS, $times[2], "$label: median {$times[2]} ms");

        return $response;
    }
}
