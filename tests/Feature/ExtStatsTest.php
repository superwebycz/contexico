<?php

namespace Tests\Feature;

use App\Enums\ModuleStatus;
use App\ExtApi\Cursor;
use App\ExtApi\ExtApiException;
use App\ExtApi\Stats\StatementCap;
use App\Models\ApiClient;
use App\Models\Module;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\BuildsReportFixtures;
use Tests\TestCase;

/**
 * Milestone 20, part A2: the summary statistics of the external API (scope stats:read) over the report set
 * (tests/Fixtures/reports): periods in an IANA zone compared as UTC strings (end of a month, both changes of the clock),
 * TIMESTAMPDIFF durations, values only from the versions where the field has the type, states as a list, the approval,
 * meta.without_date, the limits and only ids, counts, dates and amounts.
 */
class ExtStatsTest extends TestCase
{
    use BuildsReportFixtures, RefreshDatabase;

    private const TOKEN = 'ctx_reporty-0123456789abcdefghijklmnopqrstuvwxyzAB';

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadReportFixtures();
        $this->client(['catalog:read', 'stats:read'], self::TOKEN);
        $this->withHeader('Authorization', 'Bearer '.self::TOKEN);
    }

    /**
     * @param  list<string>  $scopes
     */
    private function client(array $scopes, string $token): void
    {
        $module = (new Module)->forceFill(['slug' => 'reporty-'.substr(md5($token), 0, 6), 'name' => 'Reporty', 'status' => ModuleStatus::Active, 'manifest' => [], 'granted_scopes' => $scopes, 'granted_events' => [], 'activated_at' => '2026-11-01 10:00:00']);
        $module->save();
        (new ApiClient)->forceFill(['module_id' => $module->id, 'name' => 'reporty', 'token_prefix' => substr($token, 0, 12), 'token_hash' => hash('sha256', $token), 'scopes' => $scopes])->save();
    }

    /**
     * @param  array<string, mixed>  $query
     * @return TestResponse<Response>
     */
    private function ask(string $path, array $query): TestResponse
    {
        return $this->getJson('/api/ext/v1/stats/'.$path.'?'.http_build_query($this->withIds($query)));
    }

    public function test_documents_created_per_period_and_type_follow_the_time_zone_across_month_ends_and_both_changes_of_the_clock(): void
    {
        foreach (self::reportSet('expected.json')['stats']['documents'] as $case) {
            $this->assertSame($this->withIds($case['data']), $this->ask('documents', $case['query'])->assertOk()->json('data'), $case['case']);
        }
        DB::table('documents')->where('id', $this->ids['S04'])->update(['updated_at' => '2027-03-28 02:30:00']);
        $this->assertSame('2027-03-28 02:30:00', DB::table('documents')->where('id', $this->ids['S04'])->value('updated_at'), 'The hour 02:00–02:59 UTC of 28 March 2027 is stored like any other (version 0.32.3).');
    }

    /**
     * The comparison with UNIX_TIMESTAMP differs from the stored UTC string only where the database session changes the
     * clock like Europe/Prague on both dates of the set (the development server); a server in UTC does not differ.
     */
    private static function sessionChangesTheClockLikePrague(): bool
    {
        foreach (['2026-10-25 00:30:00' => 7200, '2026-10-25 03:30:00' => 3600, '2027-03-28 01:30:00' => 3600, '2027-03-28 03:30:00' => 7200] as $time => $offset) {
            $unix = (int) DB::selectOne('SELECT UNIX_TIMESTAMP(?) AS unix', [$time])->unix;
            if (CarbonImmutable::parse($time, 'UTC')->getTimestamp() - $unix !== $offset) {
                return false;
            }
        }

        return true;
    }

    public function test_decisions_per_person_and_outcome_count_only_decided_steps_and_time_them_with_timestampdiff(): void
    {
        foreach (self::reportSet('expected.json')['stats']['decisions'] as $case) {
            $data = (array) $this->ask('decisions', $case['query'])->assertOk()->json('data');
            $this->assertSame($this->withIds($case['data']), $data, $case['case']);
            foreach ($data as $row) {
                $this->assertTrue(is_int($row['count']) && is_int($row['timed']) && ($row['max_seconds'] === null || is_int($row['max_seconds'])), $case['case']);
            }
        }
        if (self::sessionChangesTheClockLikePrague()) {
            $step = DB::table('approval_steps')->where('decided_by', $this->ids['U4'])->sole();
            $unix = (int) DB::selectOne('SELECT UNIX_TIMESTAMP(decided_at) - UNIX_TIMESTAMP(activated_at) AS seconds FROM approval_steps WHERE id = ?', [$step->id])->seconds;
            $this->assertSame(14400, $unix, 'The difference of UNIX_TIMESTAMP across the autumn change is one hour longer than the stored UTC strings say (3 h).');
        }
    }

    public function test_dated_documents_take_values_only_from_the_versions_where_the_field_has_the_type(): void
    {
        foreach (self::reportSet('expected.json')['stats']['dated_documents'] as $case) {
            $response = $this->ask('dated-documents', $case['query'])->assertOk();
            $this->assertSame($this->withIds($case['data']), $response->json('data'), $case['case']);
            $this->assertSame($case['without_date'], $response->json('meta.without_date'), $case['case']);
            $this->assertNull($response->json('next_cursor'));
        }

        $query = ['type_id' => 'T1', 'date_field' => 'due_date', 'date_before' => '2026-11-17', 'status' => 'draft,in_approval,rejected', 'value_field' => 'amount_due', 'limit' => 4];
        $first = $this->ask('dated-documents', $query)->assertOk();
        $this->assertSame(array_map(fn (string $key) => $this->ids[$key], ['F01', 'F02', 'F03', 'F04']), array_column((array) $first->json('data'), 'document_id'));
        $this->assertSame(Cursor::encode($this->ids['F04']), $first->json('next_cursor'));
        $second = $this->ask('dated-documents', [...$query, 'cursor' => $first->json('next_cursor')])->assertOk();
        $this->assertSame(array_map(fn (string $key) => $this->ids[$key], ['F09', 'F10', 'F12', 'F13']), array_column((array) $second->json('data'), 'document_id'));
        $this->assertNull($second->json('meta'), 'meta.without_date only on the first page.');
        $this->ask('dated-documents', [...$query, 'status' => 'approved', 'limit' => 10])->assertOk()->assertJsonPath('data.0.document_id', $this->ids['F11'])->assertJsonPath('data.0.approval', null)->assertJsonPath('meta.without_date', ['approved' => 0]);
    }

    public function test_answers_carry_no_names_texts_or_e_mails(): void
    {
        $bodies = $this->ask('dated-documents', ['type_id' => 'T1', 'date_field' => 'due_date', 'date_before' => '2030-01-01', 'value_field' => 'amount_due'])->assertOk()->getContent()
            .$this->ask('decisions', ['from' => '2026-09-01', 'to' => '2026-11-09', 'tz' => 'Europe/Prague'])->getContent()
            .$this->ask('documents', ['from' => '2026-07-01', 'to' => '2026-11-30', 'tz' => 'Europe/Prague', 'bucket' => 'month'])->getContent();

        foreach (User::query()->get() as $user) {
            $this->assertStringNotContainsString($user->name, (string) $bodies);
            $this->assertStringNotContainsString($user->email, (string) $bodies);
        }
        foreach (['Doklad sady', 'SR-F', 'Faktura sady', 'sady reportů', 'Vedoucí', 'name'] as $text) {
            $this->assertStringNotContainsString($text, (string) $bodies);
        }
    }

    public function test_invalid_parameters_and_limits_answer_422(): void
    {
        $this->ask('documents', ['from' => '2026-01-01', 'to' => '2026-04-03', 'tz' => 'Europe/Prague', 'bucket' => 'day'])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        $this->ask('documents', ['from' => '2026-01-01', 'to' => '2026-04-02', 'tz' => 'Europe/Prague', 'bucket' => 'day'])->assertOk();
        $this->ask('documents', ['from' => '2026-01-07', 'to' => '2028-01-16', 'tz' => 'Europe/Prague', 'bucket' => 'week'])->assertOk();
        $this->ask('documents', ['from' => '2026-01-07', 'to' => '2028-01-17', 'tz' => 'Europe/Prague', 'bucket' => 'week'])->assertStatus(422);
        $this->ask('documents', ['from' => '2024-01-31', 'to' => '2026-12-01', 'tz' => 'Europe/Prague', 'bucket' => 'month'])->assertOk();
        $this->ask('documents', ['from' => '2024-01-31', 'to' => '2027-01-01', 'tz' => 'Europe/Prague', 'bucket' => 'month'])->assertStatus(422);
        $this->ask('documents', ['from' => '2026-10-01', 'to' => '2026-09-01', 'tz' => 'Europe/Prague', 'bucket' => 'month'])->assertStatus(422);
        $this->ask('documents', ['from' => '2026-10-01', 'to' => '2026-10-31', 'tz' => 'Europe/Praha', 'bucket' => 'month'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_timezone');
        $this->ask('documents', ['from' => '2026-10-01', 'to' => '2026-10-31', 'tz' => 'Etc/UTC', 'bucket' => 'month'])->assertOk();
        $this->ask('documents', ['from' => '2026-10-01', 'to' => '2026-10-31', 'tz' => 'UTC', 'bucket' => 'year'])->assertStatus(422);
        $this->ask('decisions', ['from' => '2025-11-09', 'to' => '2026-11-09', 'tz' => 'Europe/Prague'])->assertOk();
        $this->ask('decisions', ['from' => '2025-11-08', 'to' => '2026-11-09', 'tz' => 'Europe/Prague'])->assertStatus(422);

        $dated = ['type_id' => 'T1', 'date_field' => 'due_date', 'date_before' => '2026-11-17'];
        $this->ask('dated-documents', [...$dated, 'date_field' => 'invoice_number'])->assertStatus(422)->assertJsonValidationErrors('date_field', 'error.fields');
        $this->ask('dated-documents', [...$dated, 'value_field' => 'due_date'])->assertStatus(422)->assertJsonValidationErrors('value_field', 'error.fields');
        $this->ask('dated-documents', [...$dated, 'type_id' => 999999])->assertStatus(422);
        $this->ask('dated-documents', [...$dated, 'date_from' => '2026-11-01', 'date_to' => '2026-11-30'])->assertStatus(422);
        $this->ask('dated-documents', ['type_id' => 'T1', 'date_field' => 'due_date', 'date_from' => '2026-11-30', 'date_to' => '2026-11-01'])->assertStatus(422);
        $this->ask('dated-documents', ['type_id' => 'T1', 'date_field' => 'due_date'])->assertStatus(422);
        $this->ask('dated-documents', [...$dated, 'date_before' => '2026-02-30'])->assertStatus(422);
        $this->ask('dated-documents', [...$dated, 'status' => 'draft,paid'])->assertStatus(422);
        $this->ask('dated-documents', [...$dated, 'limit' => 1001])->assertStatus(422);
        $this->ask('dated-documents', [...$dated, 'date_field' => 'due_date") OR 1=1 -- '])->assertStatus(422);
        $this->ask('dated-documents', [...$dated, 'cursor' => 'nonsense'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_cursor');
    }

    public function test_more_rows_than_the_limit_answer_too_many_rows_and_nothing_is_cut(): void
    {
        config(['contexico.stats.max_rows' => 3]);
        $this->ask('documents', ['from' => '2026-10-01', 'to' => '2026-11-30', 'tz' => 'Europe/Prague', 'bucket' => 'month'])->assertStatus(422)->assertJsonPath('error.code', 'too_many_rows');
        $this->ask('decisions', ['from' => '2026-09-01', 'to' => '2026-11-09', 'tz' => 'Europe/Prague'])->assertStatus(422)->assertJsonPath('error.code', 'too_many_rows');
        $this->ask('documents', ['from' => '2027-03-27', 'to' => '2027-03-29', 'tz' => 'Europe/Prague', 'bucket' => 'day'])->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_a_summary_running_out_of_time_answers_stats_timeout(): void
    {
        config(['contexico.stats.statement_seconds' => 0.2]);
        try {
            app(StatementCap::class)->select(DB::query()->selectRaw('SLEEP(2) AS slept'));
            $this->fail('The cap of the statement time must interrupt the query.');
        } catch (ExtApiException $e) {
            $this->assertSame([503, 'stats_timeout'], [$e->status, $e->errorCode]);
        }

        $this->app->instance(StatementCap::class, new class extends StatementCap
        {
            public function select(Builder|EloquentBuilder $query): array
            {
                return parent::select(DB::query()->selectRaw('SLEEP(2) AS slept'));
            }
        });
        $this->ask('documents', ['from' => '2026-10-01', 'to' => '2026-10-31', 'tz' => 'Europe/Prague', 'bucket' => 'month'])->assertStatus(503)
            ->assertExactJson(['error' => ['code' => 'stats_timeout', 'message' => 'The summary took too long; ask for a shorter range.']]);
    }

    public function test_the_scope_the_client_token_and_the_own_limit_are_required(): void
    {
        $other = 'ctx_katalog-0123456789abcdefghijklmnopqrstuvwxyzAB';
        $this->client(['catalog:read'], $other);
        foreach (['documents?from=2026-10-01&to=2026-10-31&tz=UTC&bucket=month', 'decisions?from=2026-10-01&to=2026-10-31&tz=UTC', 'dated-documents?type_id=1&date_field=due_date&date_before=2026-11-01'] as $path) {
            $this->withHeader('Authorization', 'Bearer '.$other)->getJson('/api/ext/v1/stats/'.$path)->assertForbidden()->assertJsonPath('error.code', 'scope_missing');
        }
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', '');
        Sanctum::actingAs(User::factory()->admin()->create());
        $this->getJson('/api/ext/v1/stats/decisions?from=2026-10-01&to=2026-10-31&tz=UTC')->assertUnauthorized();
        $this->app['auth']->forgetGuards();

        config(['contexico.stats.per_minute' => 2]);
        $this->withHeader('Authorization', 'Bearer '.self::TOKEN);
        $this->ask('decisions', ['from' => '2026-10-01', 'to' => '2026-10-31', 'tz' => 'UTC'])->assertOk();
        $this->ask('decisions', ['from' => '2026-10-01', 'to' => '2026-10-31', 'tz' => 'UTC'])->assertOk();
        $this->ask('decisions', ['from' => '2026-10-01', 'to' => '2026-10-31', 'tz' => 'UTC'])->assertStatus(429)->assertJsonPath('error.code', 'too_many_requests')->assertHeader('Retry-After');
    }
}
