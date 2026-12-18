<?php

namespace Tests\Feature;

use App\Enums\ModuleStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsReportFixtures;
use Tests\Concerns\BuildsReportModules;
use Tests\TestCase;

/**
 * Milestone 20, parts A3 and A4: Administrace → Reporty for administrators only. The core asks a module offering the
 * capability "reports" (here a scripted one), checks its answer against the closed catalogue and fills in names; the
 * module never gets or shows a name or a text.
 */
class ReportsAdminTest extends TestCase
{
    use BuildsReportFixtures, BuildsReportModules, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        $this->fakeReportsModule();
    }

    /**
     * @return array<string, mixed>
     */
    private function expected(string $report): array
    {
        return (array) $this->withIds(self::reportSet('expected.json')['reports'][$report]['data']);
    }

    /**
     * @return array{path: string, question: array<string, mixed>, settings: array<string, mixed>, seconds: int|float|null}|null
     */
    private function firstQuestion(): ?array
    {
        return $this->module->questions[0] ?? null;
    }

    public function test_reports_are_for_administrators_only(): void
    {
        $this->reportsModule();
        $user = User::factory()->create();
        $this->actingAs($user, 'web')->get('/reports')->assertForbidden();
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user);
        foreach (['/api/admin/reports', '/api/admin/reports/reporty-test/overdue_invoices', '/api/admin/reports/reporty-test/overdue_invoices/csv'] as $uri) {
            $this->getJson($uri)->assertForbidden();
        }
        $this->postJson('/api/admin/reports/reporty-test/overdue_invoices/refresh')->assertForbidden();
        $this->getJson('/api/admin/reports/neexistuje/overdue_invoices')->assertForbidden();
        $this->assertArrayNotHasKey('reports_available', (array) $this->getJson('/api/me')->assertOk()->json('meta'), 'Only administrators learn about reports.');
        $this->assertSame([], $this->module->questions);

        $this->app['auth']->forgetGuards();
        $page = $this->actingAs($this->admin, 'web')->get('/reports')->assertOk();
        $page->assertSee('id="reports-page"', false)->assertSee("'/admin/reports'", false)->assertSee('id="nav-reports"', false)->assertSee('x-show="reportsAvailable"', false)->assertDontSee('x-html', false);
        $this->assertSame([], $this->module->questions, 'The page itself asks nothing; the browser does through the API.');
    }

    public function test_me_says_whether_a_module_offers_reports_without_asking_it(): void
    {
        Sanctum::actingAs($this->admin);
        $this->getJson('/api/me')->assertOk()->assertJsonPath('meta.reports_available', false);
        $module = $this->reportsModule();
        $this->getJson('/api/me')->assertJsonPath('meta.reports_available', true);
        $module->forceFill(['settings' => ['reports_enabled' => false]])->save();
        $this->getJson('/api/me')->assertJsonPath('meta.reports_available', false);
        $module->forceFill(['settings' => [], 'status' => ModuleStatus::NeedsReview])->save();
        $this->getJson('/api/me')->assertJsonPath('meta.reports_available', false);
        $module->forceFill(['status' => ModuleStatus::Active])->save();
        config(['contexico.modules.enabled' => false]);
        $this->getJson('/api/me')->assertJsonPath('meta.reports_available', false);
        $this->assertSame([], $this->module->questions);
    }

    public function test_the_list_asks_the_chosen_module_and_is_empty_without_a_module(): void
    {
        Sanctum::actingAs($this->admin);
        $this->getJson('/api/admin/reports')->assertOk()->assertExactJson(['data' => ['modules' => [], 'module' => null, 'reports' => [], 'error' => null]]);
        $this->assertSame([], $this->module->questions);

        $this->reportsModule('reporty-b', 'Reporty B');
        $this->reportsModule('reporty-a', 'Reporty A', ['approvals_report' => false]);
        $this->module->offered = ['ok' => true, 'data' => ['reports' => [['key' => 'overdue_invoices', 'configured' => false], ['key' => 'documents_created', 'configured' => true]]]];
        $this->getJson('/api/admin/reports')->assertOk()->assertExactJson(['data' => [
            'modules' => [['slug' => 'reporty-a', 'name' => 'Reporty A'], ['slug' => 'reporty-b', 'name' => 'Reporty B']], 'module' => 'reporty-a',
            'reports' => [['key' => 'overdue_invoices', 'configured' => false], ['key' => 'documents_created', 'configured' => true]], 'error' => null,
        ]]);
        $this->assertSame(['timezone' => 'Europe/Prague', 'approvals_report' => false, 'reports_enabled' => true], $this->firstQuestion()['settings'] ?? null, 'The stored settings without the secret.');
        $this->getJson('/api/admin/reports?module=reporty-b')->assertOk()->assertJsonPath('data.module', 'reporty-b');

        $this->module->offered = ['ok' => false, 'error' => 'module_unreachable'];
        $response = $this->getJson('/api/admin/reports')->assertOk()->assertJsonPath('data.reports', [])->assertJsonPath('data.error.code', 'module_unreachable')->assertJsonPath('data.error.unreachable', true);
        $this->assertStringContainsString('Služby při startu', (string) $response->json('data.error.message'));
        $this->module->offered = ['ok' => true, 'data' => ['reports' => [['key' => 'overdue_invoices', 'configured' => true, 'title' => '<b>Faktury</b>']]]];
        $this->getJson('/api/admin/reports')->assertOk()->assertJsonPath('data.error.code', 'invalid_result');
    }

    public function test_a_ready_result_is_shown_with_the_names_filled_in_by_the_core(): void
    {
        $this->loadReportFixtures();
        $this->reportsModule();
        $data = $this->expected('overdue_invoices');
        $gone = (int) DB::table('documents')->max('id') + 1000;
        $data['rows'][] = [...$data['rows'][4], 'document_id' => $gone];
        $data['total_rows'] = 6;
        $this->module->result = fn (array $question) => self::ready($data);
        Sanctum::actingAs($this->admin);

        $response = $this->getJson('/api/admin/reports/reporty-test/overdue_invoices?group=all&page=1')->assertOk()
            ->assertJsonPath('data.state', 'ready')->assertJsonPath('data.computed_at', '2026-11-09T10:00:00Z')->assertJsonPath('data.as_of', '2026-11-09')->assertJsonPath('data.page_size', 100);
        $this->assertSame($data, $response->json('data.result'));
        $names = (array) $response->json('data.names');
        $this->assertSame(['id' => $this->ids['F12'], 'name' => 'Doklad sady F12'], $names['documents'][$this->ids['F12']]);
        $this->assertNull($names['documents'][$gone], 'A document that is gone is "not available".');
        $this->assertSame(['Účtárna sady reportů', 'Nákup sady reportů'], [$names['departments'][$this->ids['D1']], $names['departments'][$this->ids['D2']]]);
        $this->assertSame(['name' => 'Bořek Sadový', 'active' => true], $names['users'][$this->ids['U2']]);
        $this->assertSame('Faktura sady reportů', $names['types'][$this->ids['T1']]['name']);
        $this->assertSame(['due_date' => 'Datum splatnosti', 'amount_due' => 'K úhradě'], $names['fields'], 'Field names of the latest version that has the key.');
        $last = end($this->module->questions);
        $this->assertSame(['report' => 'overdue_invoices', 'params' => ['group' => 'all'], 'page' => 1, 'page_size' => 100, 'refresh' => false], $last['question'] ?? null);
        $this->assertArrayNotHasKey('api_token', $last['settings'] ?? []);

        $this->module->result = fn (array $question) => self::ready($this->expected('approvals_by_person'));
        $persons = $this->getJson('/api/admin/reports/reporty-test/approvals_by_person?from=2026-09-01&to=2026-11-09')->assertOk();
        $this->assertSame(['name' => 'Dana Odešlá', 'active' => false], $persons->json('data.names.users.'.$this->ids['U4']), 'A deactivated approver keeps the name with the label.');
        $this->module->result = fn (array $question) => self::ready($this->expected('documents_created'));
        $this->getJson('/api/admin/reports/reporty-test/documents_created?from=2026-10-01&to=2026-11-30&bucket=month&department_id='.$this->ids['D2'])->assertOk()
            ->assertJsonPath('data.names.types.'.$this->ids['T2'].'.name', 'Smlouva sady reportů');
        $this->assertSame(['from' => '2026-10-01', 'to' => '2026-11-30', 'bucket' => 'month', 'department_id' => $this->ids['D2']], end($this->module->questions)['question']['params'] ?? null);

        $this->postJson('/api/admin/reports/reporty-test/documents_created/refresh', ['bucket' => 'week', 'page' => 2])->assertOk();
        $this->assertSame(['report' => 'documents_created', 'params' => ['bucket' => 'week'], 'page' => 2, 'page_size' => 100, 'refresh' => true], end($this->module->questions)['question'] ?? null);
    }

    public function test_an_answer_outside_the_schema_shows_nothing(): void
    {
        $this->reportsModule();
        Sanctum::actingAs($this->admin);
        $data = $this->expected('documents_created');
        foreach ([
            'unknown key' => self::ready([...$data, 'note' => 'Text modulu']),
            'name instead of an id' => self::ready([...$data, 'rows' => [['period' => '2026-10-01', 'document_type_id' => 'Faktura', 'count' => 1]]]),
            'html page' => ['ok' => false, 'error' => 'invalid_answer'],
            'text instead of a state' => ['ok' => true, 'data' => ['state' => 'Hotovo']],
        ] as $case => $answer) {
            $this->module->result = fn (array $question) => $answer;
            $response = $this->getJson('/api/admin/reports/reporty-test/documents_created')->assertStatus(502)->assertJsonPath('error.code', 'invalid_result');
            $this->assertStringNotContainsString('Text modulu', (string) $response->getContent(), $case);
            $this->assertSame('Modul vrátil výsledek, který Contexico nezná; nic z něj se nezobrazí.', $response->json('error.message'), $case);
        }
    }

    public function test_states_and_errors_of_the_module_are_explained_by_the_core(): void
    {
        $this->reportsModule();
        Sanctum::actingAs($this->admin);
        $this->module->result = fn (array $question) => ['ok' => true, 'data' => ['state' => 'computing', 'computed_at' => null, 'as_of' => null, 'data' => null]];
        $this->getJson('/api/admin/reports/reporty-test/overdue_invoices')->assertOk()->assertJsonPath('data.state', 'computing')->assertJsonPath('data.result', null)->assertJsonPath('data.names', null);

        $this->module->result = fn (array $question) => ['ok' => true, 'data' => ['state' => 'error', 'error' => 'not_configured', 'computed_at' => null, 'as_of' => null, 'data' => null]];
        $this->getJson('/api/admin/reports/reporty-test/overdue_invoices')->assertOk()->assertJsonPath('data.state', 'error')->assertJsonPath('data.error.code', 'not_configured')
            ->assertJsonPath('data.error.message', 'Report není nastavený — v nastavení modulu zvolte typ faktury a pole splatnosti.');
        $this->module->result = fn (array $question) => ['ok' => true, 'data' => ['state' => 'error', 'error' => 'too_many_rows', 'computed_at' => null, 'as_of' => null, 'data' => null]];
        $this->getJson('/api/admin/reports/reporty-test/documents_created?from=2026-01-01&to=2026-03-31&bucket=day')->assertOk()->assertJsonPath('data.state', 'error')
            ->assertJsonPath('data.error.code', 'too_many_rows')->assertJsonPath('data.error.unreachable', false)
            ->assertJsonPath('data.error.message', 'Výsledek má příliš mnoho řádků — zvolte hrubší rozpad nebo kratší období.');

        foreach (['module_unreachable', 'timeout', 'module_error'] as $error) {
            $this->module->result = fn (array $question) => ['ok' => false, 'error' => $error];
            $response = $this->getJson('/api/admin/reports/reporty-test/overdue_invoices')->assertStatus(502)->assertJsonPath('error.code', $error)->assertJsonPath('error.unreachable', true);
            $this->assertStringStartsWith('Modul reportů neodpovídá.', (string) $response->json('error.message'), $error);
        }
        $this->module->offered = ['ok' => false, 'error' => 'timeout'];
        $this->getJson('/api/admin/reports/reporty-test/overdue_invoices')->assertStatus(502)->assertJsonPath('error.code', 'timeout');

        app()->setLocale('en');
        $this->module->offered = ['ok' => true, 'data' => ['reports' => [['key' => 'overdue_invoices', 'configured' => true], ['key' => 'documents_created', 'configured' => true]]]];
        $this->module->result = fn (array $question) => ['ok' => false, 'error' => 'module_unreachable'];
        $this->assertStringStartsWith('The reports module is not responding.', (string) $this->getJson('/api/admin/reports/reporty-test/overdue_invoices')->json('error.message'));
        $this->module->result = fn (array $question) => ['ok' => true, 'data' => ['state' => 'error', 'error' => 'too_many_rows', 'computed_at' => null, 'as_of' => null, 'data' => null]];
        $this->getJson('/api/admin/reports/reporty-test/documents_created')->assertOk()->assertJsonPath('data.error.code', 'too_many_rows')
            ->assertJsonPath('data.error.message', 'The result has too many rows — choose a longer grouping period or a shorter range.');
    }

    public function test_a_report_the_module_does_not_offer_is_never_shown_or_exported(): void
    {
        $this->reportsModule();
        Sanctum::actingAs($this->admin);
        $this->module->offered = ['ok' => true, 'data' => ['reports' => [['key' => 'overdue_invoices', 'configured' => true], ['key' => 'documents_created', 'configured' => true]]]];
        $this->module->result = fn (array $question) => self::ready($this->expected('approvals_by_person'));

        $this->getJson('/api/admin/reports/reporty-test/approvals_by_person')->assertNotFound()->assertJsonPath('error.code', 'not_offered');
        $this->postJson('/api/admin/reports/reporty-test/approvals_by_person/refresh')->assertNotFound();
        $this->getJson('/api/admin/reports/reporty-test/approvals_by_person/csv')->assertNotFound()->assertJsonPath('error.code', 'not_offered');
        $this->assertSame([], array_values(array_filter($this->module->questions, fn (array $question) => $question['path'] === '/reports/result')), 'Never asked for its result.');
    }

    public function test_parameters_and_the_module_are_checked_before_the_module_is_asked(): void
    {
        $module = $this->reportsModule();
        Sanctum::actingAs($this->admin);
        $this->getJson('/api/admin/reports/reporty-test/documents_created?from=2026-01-01&to=2026-12-31&bucket=day')->assertStatus(422)->assertJsonValidationErrors('bucket');
        $this->getJson('/api/admin/reports/reporty-test/documents_created?from=2026-01-01&to=2026-03-31&bucket=day')->assertStatus(502);
        $this->getJson('/api/admin/reports/reporty-test/documents_created?from=2016-01-01&to=2026-12-31')->assertStatus(422)->assertJsonValidationErrors('bucket');
        $this->getJson('/api/admin/reports/reporty-test/documents_created?from=2024-01-31&to=2026-12-01')->assertStatus(502);
        $this->getJson('/api/admin/reports/reporty-test/documents_created?from=2024-01-31&to=2027-01-01')->assertStatus(422)->assertJsonValidationErrors('bucket');
        $this->getJson('/api/admin/reports/reporty-test/documents_created?from=2026-12-01&to=2026-01-01')->assertStatus(422);
        $this->getJson('/api/admin/reports/reporty-test/documents_created?from=2026-12-01')->assertStatus(422);
        $this->getJson('/api/admin/reports/reporty-test/approvals_by_person?from=2025-01-01&to=2026-01-02')->assertStatus(422)->assertJsonValidationErrors('to');
        $this->getJson('/api/admin/reports/reporty-test/overdue_invoices?group=paid')->assertStatus(422);
        $this->getJson('/api/admin/reports/reporty-test/overdue_invoices?page=101')->assertStatus(422);
        config(['contexico.reports.csv_max_rows' => 250]);
        $this->getJson('/api/admin/reports/reporty-test/overdue_invoices?page=3')->assertStatus(502);
        $this->getJson('/api/admin/reports/reporty-test/overdue_invoices?page=4')->assertStatus(422)->assertJsonValidationErrors('page');
        $this->getJson('/api/admin/reports/reporty-test/future_report')->assertNotFound();
        $this->getJson('/api/admin/reports/neexistuje/overdue_invoices')->assertNotFound();
        $count = count($this->module->questions);
        $module->forceFill(['settings' => ['reports_enabled' => false]])->save();
        $this->getJson('/api/admin/reports/reporty-test/overdue_invoices')->assertNotFound();
        $module->forceFill(['settings' => [], 'status' => ModuleStatus::Inactive])->save();
        $this->getJson('/api/admin/reports/reporty-test/overdue_invoices')->assertNotFound();
        $this->assertSame($count, count($this->module->questions), 'A module that does not offer reports is never asked.');
    }

    public function test_the_questions_of_one_request_share_the_limit_of_one_question(): void
    {
        $this->reportsModule();
        Sanctum::actingAs($this->admin);
        $this->module->result = fn (array $question) => ['ok' => true, 'data' => ['state' => 'computing', 'computed_at' => null, 'as_of' => null, 'data' => null]];
        $this->module->offeredDelay = 200_000;

        $this->getJson('/api/admin/reports/reporty-test/documents_created')->assertOk();
        $seconds = (float) (end($this->module->questions)['seconds'] ?? 0);
        $this->assertLessThanOrEqual(9.8, $seconds, 'The page waits only for what remains of the 10 s after the list of reports.');
        $this->assertGreaterThan(9, $seconds);

        config(['contexico.modules.reports_timeout_seconds' => 1]);
        $before = count($this->module->questions);
        $this->postJson('/api/admin/reports/reporty-test/documents_created/refresh')->assertStatus(502)->assertJsonPath('error.code', 'timeout')->assertJsonPath('error.unreachable', true);
        $this->assertSame(['/reports'], array_column(array_slice($this->module->questions, $before), 'path'), 'Less than a second left: the page is not asked.');
    }
}
