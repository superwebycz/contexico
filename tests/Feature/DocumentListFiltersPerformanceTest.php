<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\BuildsCounterparties;
use Tests\Concerns\BuildsListFilters;
use Tests\TestCase;

/**
 * Milestone 23, part M: the Dokumenty list with filters of fields, of the date of creation and without a business
 * partner over 2,000 invoices in the three versions of the type, as the administrator and as a user who sees only own
 * invoices. The number of queries does not grow with the page (25 or 100 documents) and each answer stays under MAX_MS
 * as the median of five runs, so that one slow moment of the machine does not fail it. The limit catches a lost index
 * or a query per row, not small changes; the times of the real dataset (20,000 documents) are measured by
 * scripts/filter-benchmark.sh and written to the checkpoint (pattern CounterpartyPerformanceTest).
 */
class DocumentListFiltersPerformanceTest extends TestCase
{
    use BuildsCounterparties, BuildsListFilters, RefreshDatabase;

    private const DOCUMENTS = 2000;

    private const MAX_MS = 1000;

    /**
     * What was measured, label => median in ms.
     *
     * @var array<string, float>
     */
    protected array $measured = [];

    public function test_the_filtered_list_stays_under_the_limit_with_a_constant_number_of_queries(): void
    {
        $this->ours();
        $admin = User::factory()->admin()->create();
        $invoice = $this->filterInvoiceType();
        $own = User::factory()->create(['role_id' => $this->ownInvoicesRole($invoice->id)]);
        $department = Department::factory()->create();
        $now = now();
        foreach (array_chunk(range(1, self::DOCUMENTS), 500) as $chunk) {
            DB::table('documents')->insert(array_map(function (int $i) use ($invoice, $admin, $own, $department, $now) {
                $version = 1 + $i % 3;
                $metadata = [
                    'due_date' => sprintf('2026-%02d-%02d', 1 + $i % 12, 1 + $i % 28),
                    'amount_due' => $version === 1 ? 100 * ($i % 90) : ['value' => 100 * ($i % 90), 'currency' => $i % 5 === 0 ? 'EUR' : 'CZK'],
                    'supplier' => 'Dodavatel '.($i % 40 === 0 ? 'Netkraj' : 'Datavir').' '.$i,
                    'vs' => (string) (2026000 + $i),
                ] + ($version === 3 ? ['payment' => $i % 2 === 0 ? 'zaplaceno' : 'nezaplaceno'] : []);

                return [
                    'document_type_id' => $invoice->id, 'type_version' => $version, 'department_id' => $department->id, 'status' => 'draft',
                    'metadata' => (string) json_encode($metadata), 'name' => sprintf('Faktura %04d', $i), 'search_text' => $metadata['supplier'].' '.$metadata['vs'],
                    'created_by' => $i % 10 === 0 ? $own->id : $admin->id, 'created_at' => $now, 'updated_at' => $now, 'counterparties_refreshed_at' => $now,
                ];
            }, $chunk));
        }
        $type = $invoice->id;
        $filters = [
            'date' => "document_type_id=$type&fields[due_date][from]=2026-03-01&fields[due_date][to]=2026-05-31",
            'amount' => "document_type_id=$type&fields[amount_due][currency]=CZK&fields[amount_due][min]=1000&fields[amount_due][max]=5000",
            'equals' => "document_type_id=$type&fields[vs][equals]=2026100",
            'choice' => "document_type_id=$type&fields[payment][value]=zaplaceno&created_period=this_year&tz=Europe%2FPrague",
            'no partner' => 'counterparty_id=none&created_period=this_month',
        ];

        foreach (['admin' => $admin, 'own' => $own] as $who => $user) {
            foreach ($filters as $label => $query) {
                $this->assertSame(
                    $this->queries($user, "/api/documents?$query&with=related,counterparty&per_page=25"),
                    $this->queries($user, "/api/documents?$query&with=related,counterparty&per_page=100"),
                    "$who, $label: a page of 100 documents takes as many queries as a page of 25.",
                );
                $this->measure("$who $label", $user, "/api/documents?$query&with=related,counterparty");
            }
        }
        $this->assertSame(200, $this->getAs($own, "/api/documents?document_type_id=$type&per_page=1")->json('meta.total'), 'The user sees only the own invoices.');
    }

    private function ownInvoicesRole(int $type): int
    {
        $role = Role::query()->create(['name' => 'Jen vlastní faktury', 'name_key' => 'jen vlastni faktury', 'all_types' => false, 'sees_all_documents' => false]);
        $role->documentTypes()->sync([$type]);

        return (int) $role->id;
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
     */
    private function measure(string $label, User $user, string $url): void
    {
        $times = [];
        for ($run = 0; $run < 5; $run++) {
            $start = microtime(true);
            $this->getAs($user, $url)->assertOk();
            $times[] = (microtime(true) - $start) * 1000;
        }
        sort($times);
        $this->measured[$label] = round($times[2], 1);
        $this->assertLessThan(self::MAX_MS, $times[2], "$label: median {$times[2]} ms");
    }
}
