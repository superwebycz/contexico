<?php

namespace Tests\Feature;

use App\Enums\ModuleStatus;
use App\Models\ApiClient;
use App\Models\Module;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\PendingCommand;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Milestone 13, part C: a module reports its own token usage (counts only), the administrator sees it per
 * module; nothing is measured or verified by the core.
 */
class ModuleUsageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['contexico.modules.enabled' => true]);
        Carbon::setTestNow('2026-10-18 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  list<string>  $scopes
     */
    private function module(string $slug, array $scopes = ['usage:write']): Module
    {
        $module = (new Module)->forceFill(['slug' => $slug, 'name' => 'Modul '.$slug, 'status' => ModuleStatus::Active, 'manifest' => [], 'granted_scopes' => $scopes, 'granted_events' => []]);
        $module->save();
        (new ApiClient)->forceFill(['module_id' => $module->id, 'name' => $slug, 'token_prefix' => 'ctx_'.substr($slug, 0, 8), 'token_hash' => hash('sha256', $this->token($slug)), 'scopes' => $scopes])->save();

        return $module;
    }

    private function token(string $slug): string
    {
        return 'ctx_'.$slug.'-token-0123456789abcdefghijklmnopqrstuvwxyz';
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private static function record(array $overrides = []): array
    {
        return ['date' => '2026-10-18', 'provider' => 'anthropic', 'model' => 'claude-opus-5-5', 'requests' => 10, 'succeeded' => 9, 'failed' => 1, 'input_tokens' => 12000, 'output_tokens' => 800, ...$overrides];
    }

    /**
     * @return TestResponse<JsonResponse>
     */
    private function report(string $slug, mixed $records): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$this->token($slug))->putJson('/api/ext/v1/usage', ['records' => $records]);
    }

    public function test_a_report_replaces_the_previous_one_of_the_same_day_provider_and_model(): void
    {
        $module = $this->module('hlasic');

        $this->report('hlasic', [self::record(), self::record(['model' => 'qwen2.5:7b', 'provider' => 'ollama'])])->assertOk()->assertExactJson(['data' => ['stored' => 2]]);
        $this->report('hlasic', [self::record(), self::record(['model' => 'qwen2.5:7b', 'provider' => 'ollama'])])->assertOk();
        $this->assertSame(2, DB::table('module_usage')->count(), 'Repeating a report changes nothing.');

        Carbon::setTestNow('2026-10-18 10:05:00');
        $this->report('hlasic', [self::record(['requests' => 12, 'succeeded' => 11, 'input_tokens' => 15000])])->assertOk();
        $row = DB::table('module_usage')->where('module_id', $module->id)->where('model', 'claude-opus-5-5')->sole();
        $this->assertSame([12, 11, 1, 15000, 800, '2026-10-18 10:05:00'], [(int) $row->requests, (int) $row->succeeded, (int) $row->failed, (int) $row->input_tokens, (int) $row->output_tokens, $row->updated_at]);
        $this->report('hlasic', [self::record(['date' => '2026-10-16']), self::record(['date' => '2026-10-17', 'model' => 'llama3.1:8b-instruct_q4/K-M'])])->assertOk();
    }

    /**
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function invalid(): array
    {
        return [
            'three days back' => [[self::record(['date' => '2026-10-15'])], 'records.0.date'],
            'tomorrow' => [[self::record(['date' => '2026-10-19'])], 'records.0.date'],
            'not a date' => [[self::record(['date' => '18. 10. 2026'])], 'records.0.date'],
            'negative' => [[self::record(['failed' => -1])], 'records.0.failed'],
            'fraction' => [[self::record(['input_tokens' => 1.5])], 'records.0.input_tokens'],
            'too large' => [[self::record(['output_tokens' => 1000000000001])], 'records.0.output_tokens'],
            'html in provider' => [[self::record(['provider' => '<script>alert(1)</script>'])], 'records.0.provider'],
            'space in model' => [[self::record(['model' => 'claude opus'])], 'records.0.model'],
            'long model' => [[self::record(['model' => str_repeat('m', 81)])], 'records.0.model'],
            'missing counter' => [[array_diff_key(self::record(), ['requests' => 1])], 'records.0.requests'],
            'extra field' => [[self::record(['text' => 'obsah dokladu'])], 'records.0'],
            'too many' => [array_map(fn (int $i) => self::record(['model' => 'm'.$i]), range(1, 101)), 'records'],
            'empty' => [[], 'records'],
            'not a list' => [['a' => self::record()], 'records'],
            'twice the same' => [[self::record(), self::record(['requests' => 1])], 'records'],
        ];
    }

    #[DataProvider('invalid')]
    public function test_invalid_reports_are_refused_and_nothing_is_stored(mixed $records, string $error): void
    {
        $this->module('hlasic');

        $fields = $this->report('hlasic', $records)->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed')->json('error.fields');
        $this->assertArrayHasKey($error, (array) $fields);
        $this->assertSame(0, DB::table('module_usage')->count());
    }

    public function test_only_a_module_with_usage_write_reports_and_only_for_itself(): void
    {
        $writer = $this->module('hlasic');
        $other = $this->module('jiny');
        $this->module('bez-prava', ['inbox:read']);

        $this->report('bez-prava', [self::record()])->assertForbidden()->assertJsonPath('error.code', 'scope_missing');
        $this->report('hlasic', [self::record()])->assertOk();
        $this->report('jiny', [self::record(['requests' => 3])])->assertOk();
        $this->assertSame([10, 3], [(int) DB::table('module_usage')->where('module_id', $writer->id)->value('requests'), (int) DB::table('module_usage')->where('module_id', $other->id)->value('requests')]);
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', '')->putJson('/api/ext/v1/usage', ['records' => [self::record()]])->assertUnauthorized();
    }

    public function test_the_administrator_sees_totals_for_today_7_and_30_days_and_rows_by_day_and_model(): void
    {
        $module = $this->module('hlasic');
        $other = $this->module('jiny');
        $insert = fn (Module $m, string $date, string $model, int $requests, int $in) => DB::table('module_usage')->insert(['module_id' => $m->id, 'date' => $date, 'provider' => 'anthropic', 'model' => $model,
            'requests' => $requests, 'succeeded' => $requests - 1, 'failed' => 1, 'input_tokens' => $in, 'output_tokens' => 10, 'updated_at' => '2026-10-18 09:00:00']);
        $insert($module, '2026-10-18', 'a', 5, 100);
        $insert($module, '2026-10-12', 'a', 7, 200);
        $insert($module, '2026-10-11', 'b', 11, 300);
        $insert($module, '2026-09-19', 'a', 13, 400);
        $insert($module, '2026-09-18', 'a', 17, 500);
        $insert($other, '2026-10-18', 'a', 1000, 1000);

        $this->actingAs(User::factory()->create(), 'sanctum')->getJson('/api/admin/modules/hlasic/usage')->assertForbidden();
        $this->actingAs(User::factory()->admin()->create(), 'sanctum');
        $data = $this->getJson('/api/admin/modules/hlasic/usage')->assertOk()->json('data');
        $this->assertSame(['requests' => 5, 'succeeded' => 4, 'failed' => 1, 'input_tokens' => 100, 'output_tokens' => 10], $data['totals']['today']);
        $this->assertSame([12, 300], [$data['totals']['last_7_days']['requests'], $data['totals']['last_7_days']['input_tokens']]);
        $this->assertSame([36, 1000, 4], [$data['totals']['last_30_days']['requests'], $data['totals']['last_30_days']['input_tokens'], $data['totals']['last_30_days']['failed']]);
        $this->assertSame([['2026-10-18', 'a'], ['2026-10-12', 'a'], ['2026-10-11', 'b'], ['2026-09-19', 'a']], array_map(fn (array $row) => [$row['date'], $row['model']], $data['rows']));
        $this->assertSame(['2026-09-19', '2026-10-18', true], [$data['from'], $data['to'], $data['granted']]);
        $this->assertSame('2026-10-18T09:00:00.000000Z', $data['reported_at']);

        $this->assertSame(['2026-10-11'], array_column($this->getJson('/api/admin/modules/hlasic/usage?from=2026-10-10&to=2026-10-11')->assertOk()->json('data.rows'), 'date'));
        $this->getJson('/api/admin/modules/hlasic/usage?from=2026-10-12&to=2026-10-11')->assertUnprocessable();
        $this->getJson('/api/admin/modules/jiny/usage')->assertOk()->assertJsonPath('data.totals.today.requests', 1000);
    }

    public function test_old_rows_are_pruned_after_the_retention_period(): void
    {
        $module = $this->module('hlasic');
        foreach (['2025-09-12', '2025-09-13', '2026-10-18'] as $date) {
            DB::table('module_usage')->insert(['module_id' => $module->id, 'date' => $date, 'provider' => 'p', 'model' => 'm', 'updated_at' => now()]);
        }

        $command = $this->artisan('contexico:usage-prune');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->expectsOutput('Pruned usage rows: 1.')->assertSuccessful()->run();
        $this->assertSame(['2025-09-13', '2026-10-18'], DB::table('module_usage')->orderBy('date')->pluck('date')->all(), 'Kept for 400 days.');
        $this->assertStringContainsString("Schedule::command('contexico:usage-prune')->daily()", (string) file_get_contents(base_path('routes/console.php')));

        ApiClient::query()->where('module_id', $module->id)->delete();
        $module->delete();
        $this->assertSame(0, DB::table('module_usage')->count(), 'Removing a module removes its usage.');
    }
}
