<?php

namespace Tests\Feature;

use App\Documents\FilterTimeoutException;
use App\Documents\ListStatementCap;
use App\Models\DocumentType;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsListFilters;
use Tests\TestCase;

/**
 * Milestone 23, parts A5 and A6 (U9): the list with a filter of a field runs under the cap of the statement time — the
 * COUNT, the page, with() and the summaries; a statement out of time answers 503 filter_timeout and the session variable
 * is put back, so the next query of the same connection has no cap. Such requests also count against their own limit
 * per user (throttle:filter-fields); the list without a filter of a field, Přehled (created_after) and the other
 * filters do not.
 */
class DocumentListStatementCapTest extends TestCase
{
    use BuildsListFilters, RefreshDatabase;

    private User $admin;

    private DocumentType $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        $this->invoice = $this->filterInvoiceType();
        $this->filterDocument($this->invoice, $this->admin, ['vs' => '1']);
        $this->filterDocument($this->invoice, $this->admin, ['vs' => '2']);
        config(['contexico.documents.filter_statement_seconds' => 0.2]);
        Sanctum::actingAs($this->admin);
    }

    private static function sessionCap(): float
    {
        return (float) DB::selectOne('SELECT @@SESSION.max_statement_time AS seconds')->seconds;
    }

    public function test_a_statement_out_of_time_in_the_count_or_the_page_is_interrupted_and_the_cap_put_back(): void
    {
        $before = self::sessionCap();
        foreach ([
            'COUNT' => fn () => DB::table('documents')->whereRaw('SLEEP(0.3) = 0')->paginate(25),
            'page' => fn () => DB::table('documents')->selectRaw('documents.*, SLEEP(0.3) AS slept')->paginate(25),
        ] as $where => $work) {
            $start = microtime(true);
            try {
                app(ListStatementCap::class)->run($work);
                $this->fail("The cap must interrupt the $where.");
            } catch (FilterTimeoutException) {
                $this->assertLessThan(0.55, microtime(true) - $start, "The $where stops at the cap.");
            }
            $this->assertSame($before, self::sessionCap(), "After the interrupted $where the session has its cap back.");
        }

        $this->assertSame(2, app(ListStatementCap::class)->run(fn () => DB::table('documents')->paginate(25)->total()));
        $this->assertSame($before, self::sessionCap(), 'After a success too.');
        $this->assertSame(0, (int) DB::selectOne('SELECT SLEEP(0.3) AS slept')->slept, 'The next query of the connection has no cap.');
    }

    public function test_the_list_with_a_filter_of_a_field_answers_503_filter_timeout_and_without_it_runs_as_before(): void
    {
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

        $this->getJson("/api/documents?document_type_id={$this->invoice->id}&fields[vs][equals]=1&with=related,counterparty")->assertStatus(503)
            ->assertExactJson(['error' => ['code' => 'filter_timeout', 'message' => 'Filtr trval příliš dlouho. Zužte ho (typ, období) nebo to zkuste později.']]);
        $this->getJson("/api/documents?document_type_id={$this->invoice->id}&status=draft")->assertOk()->assertJsonCount(2, 'data');
        $this->admin->forceFill(['locale' => 'en'])->save();
        $this->getJson("/api/documents?document_type_id={$this->invoice->id}&fields[vs][equals]=1")->assertStatus(503)
            ->assertJsonPath('error.message', 'The filter took too long. Narrow it (type, period) or try again later.');
    }

    public function test_requests_with_a_filter_of_a_field_have_their_own_limit_per_user(): void
    {
        config(['contexico.documents.filter_fields_per_minute' => 2]);
        $other = User::factory()->admin()->create();
        $fields = "/api/documents?document_type_id={$this->invoice->id}&fields[vs][equals]=1";

        $this->getJson($fields)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson($fields)->assertOk();
        $this->getJson($fields)->assertStatus(429);
        $this->getJson("/api/documents?document_type_id={$this->invoice->id}")->assertOk();
        $this->getJson('/api/documents?created_after='.urlencode(now()->subWeek()->toIso8601String()))->assertOk();
        $this->getJson('/api/documents?created_period=this_month&tz=Europe/Prague')->assertOk();

        Sanctum::actingAs($other);
        $this->getJson($fields)->assertOk();
    }
}
