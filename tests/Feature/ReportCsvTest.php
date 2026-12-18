<?php

namespace Tests\Feature;

use App\Audit\AuditFeed;
use App\Enums\AuditEventType;
use App\Models\AuditEvent;
use App\Models\Role;
use App\Models\User;
use App\Settings\AppSettings;
use App\Users\UserAccounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsReportFixtures;
use Tests\Concerns\BuildsReportModules;
use Tests\TestCase;

/**
 * Milestone 20, part A5: the CSV of a report — byte order mark, Czech and English separators, cells that look like
 * formulas neutralised (OWASP), at most 100 questions and 10 000 rows, only from one ready result, at most 30 s, audited
 * without values.
 */
class ReportCsvTest extends TestCase
{
    use BuildsReportFixtures, BuildsReportModules, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create(['name' => 'Správce reportů']);
        $this->fakeReportsModule();
        $this->reportsModule();
        $this->loadReportFixtures();
        Sanctum::actingAs($this->admin);
    }

    /**
     * @return array<string, mixed>
     */
    private function expected(string $report): array
    {
        return (array) $this->withIds(self::reportSet('expected.json')['reports'][$report]['data']);
    }

    /**
     * @return list<string>
     */
    private static function lines(string $csv): array
    {
        return explode("\r\n", rtrim(substr($csv, 3), "\r\n"));
    }

    /**
     * Pages of documents created: $total rows, 100 per page.
     *
     * @return array<string, mixed>
     */
    private function createdPage(int $page, int $total): array
    {
        $rows = [];
        for ($i = ($page - 1) * 100; $i < min($total, $page * 100); $i++) {
            $rows[] = ['period' => '2026-10-01', 'document_type_id' => $this->ids['T1'], 'count' => $i + 1];
        }

        return ['params' => ['from' => '2026-10-01', 'to' => '2026-10-31', 'bucket' => 'month', 'department_id' => null], 'timezone' => 'Europe/Prague', 'tiles' => ['total' => $total], 'rows' => $rows, 'total_rows' => $total];
    }

    public function test_czech_csv_has_a_byte_order_mark_semicolons_decimal_commas_and_no_formulas(): void
    {
        DB::table('documents')->where('id', $this->ids['F13'])->update(['name' => '=HYPERLINK("http://example.test","Faktura")']);
        DB::table('departments')->where('id', $this->ids['D2'])->update(['name' => '@Nákup; "hlavní"']);
        $this->module->result = fn (array $question) => self::ready($this->expected('overdue_invoices'));

        $response = $this->get('/api/admin/reports/reporty-test/overdue_invoices/csv?computed_at=2026-11-09T10:00:00Z')->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->assertHeader('Content-Disposition', 'attachment; filename="overdue_invoices-'.now()->format('Y-m-d').'.csv"');
        $csv = (string) $response->getContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $lines = self::lines($csv);
        $this->assertSame('"ID dokladu";"Doklad";"Oddělení";"Stav";"Čeká u / zamítl";"Splatnost";"Dní po splatnosti";"Částka";"Měna"', $lines[0]);
        $this->assertCount(6, $lines);
        $this->assertSame('"'.$this->ids['F12'].'";"Doklad sady F12";"Účtárna sady reportů";"Koncept";"";"2026-08-01";"100";"99,99";""', $lines[1]);
        $this->assertSame('"'.$this->ids['F10'].'";"Doklad sady F10";"\'@Nákup; ""hlavní""";"Zamítnuto";"zamítl: Bořek Sadový, 2026-09-25";"2026-09-09";"61";"750,00";""', $lines[2]);
        $this->assertSame('"'.$this->ids['F13'].'";"\'=HYPERLINK(""http://example.test"",""Faktura"")";"\'@Nákup; ""hlavní""";"Koncept";"";"2026-10-09";"31";"10,00";"CZK"', $lines[3]);
        $this->assertSame('"'.$this->ids['F09'].'";"Doklad sady F09";"Účtárna sady reportů";"Ve schvalování";"úroveň 2 z 2, čeká u: Alena Sadová, Bořek Sadový, od 2026-10-20";"2026-10-10";"30";"2000,00";"EUR"', $lines[4]);
        $this->assertStringEndsWith('"1210,50";"CZK"', $lines[5]);

        $audit = AuditEvent::query()->where('event', AuditEventType::ReportExported->value)->sole();
        $this->assertSame(['module' => 'reporty-test', 'report' => 'overdue_invoices', 'params' => [], 'count' => 5, 'truncated' => false], $audit->context, 'Who, which report, the parameters and the number of rows — never values.');
        $this->assertSame($this->admin->id, $audit->actor_id);
    }

    public function test_english_csv_uses_commas_and_decimal_points(): void
    {
        app()->setLocale('en');
        $this->module->result = fn (array $question) => self::ready($this->expected('approvals_by_person'));

        $lines = self::lines((string) $this->get('/api/admin/reports/reporty-test/approvals_by_person/csv?from=2026-09-01&to=2026-11-09')->assertOk()->getContent());
        $this->assertSame('"Approver","Approved","Rejected","Total","Average time (h)","Longest (h)"', $lines[0]);
        $this->assertSame('"Alena Sadová","4","1","5","60.38","120.00"', $lines[1]);
        $this->assertSame('"Dana Odešlá (deactivated)","1","0","1","3.00","3.00"', $lines[3]);
        $this->assertSame(['from' => '2026-09-01', 'to' => '2026-11-09'], AuditEvent::query()->where('event', 'report.exported')->sole()->context['params']);

        $this->module->result = fn (array $question) => self::ready($this->expected('documents_created'));
        $lines = self::lines((string) $this->get('/api/admin/reports/reporty-test/documents_created/csv')->assertOk()->getContent());
        $this->assertSame(['"Period","Type","Count"', '"2026-10-01","Faktura sady reportů","11"'], array_slice($lines, 0, 2));
    }

    public function test_separators_follow_the_default_language_of_the_instance_and_texts_the_language_of_the_user(): void
    {
        $this->module->result = fn (array $question) => self::ready($this->expected('overdue_invoices'));
        $csv = '/api/admin/reports/reporty-test/overdue_invoices/csv';

        app(UserAccounts::class)->setLocale($this->admin, 'en');
        $lines = self::lines((string) $this->get($csv)->assertOk()->getContent());
        $this->assertSame('"Document ID";"Document";"Department";"Status";"Waiting for / rejected by";"Due date";"Days overdue";"Amount";"Currency"', $lines[0], 'An English user in a Czech instance: English texts, Czech separators.');
        $this->assertSame('"'.$this->ids['F12'].'";"Doklad sady F12";"Účtárna sady reportů";"Draft";"";"2026-08-01";"100";"99,99";""', $lines[1]);
        $this->assertStringContainsString(';"Rejected";"rejected by: Bořek Sadový, 2026-09-25";', $lines[2]);
        $this->assertStringEndsWith('"1210,50";"CZK"', $lines[5]);

        app(AppSettings::class)->set(Request::create('/'), null, AppSettings::DEFAULT_LOCALE, 'en');
        app(UserAccounts::class)->setLocale($this->admin, 'cs');
        $lines = self::lines((string) $this->get($csv)->assertOk()->getContent());
        $this->assertSame('"ID dokladu","Doklad","Oddělení","Stav","Čeká u / zamítl","Splatnost","Dní po splatnosti","Částka","Měna"', $lines[0], 'A Czech user in an English instance: Czech texts, English separators.');
        $this->assertSame('"'.$this->ids['F12'].'","Doklad sady F12","Účtárna sady reportů","Koncept","","2026-08-01","100","99.99",""', $lines[1]);
        $this->assertStringEndsWith('"1210.50","CZK"', $lines[5]);

        $this->module->result = fn (array $question) => self::ready($this->expected('approvals_by_person'));
        $lines = self::lines((string) $this->get('/api/admin/reports/reporty-test/approvals_by_person/csv?from=2026-09-01&to=2026-11-09')->assertOk()->getContent());
        $this->assertSame('"Schvalovatel","Schválil","Zamítl","Celkem","Průměrná doba (h)","Nejdelší (h)"', $lines[0]);
        $this->assertSame('"Alena Sadová","4","1","5","60.38","120.00"', $lines[1], 'The hours use the decimal point of the instance too.');
    }

    public function test_at_most_10000_rows_from_100_questions_and_the_page_warns_beforehand(): void
    {
        $this->module->result = fn (array $question) => self::ready($this->createdPage((int) $question['page'], 10050));
        $this->getJson('/api/admin/reports/reporty-test/documents_created')->assertOk()->assertJsonPath('data.result.total_rows', 10050)->assertJsonPath('data.csv_max_rows', 10000);
        $before = count($this->module->questions);

        $lines = self::lines((string) $this->get('/api/admin/reports/reporty-test/documents_created/csv')->assertOk()->getContent());
        $this->assertCount(10001, $lines);
        $this->assertSame('"2026-10-01";"Faktura sady reportů";"10000"', end($lines));
        $questions = array_slice($this->module->questions, $before);
        $this->assertSame(101, count($questions), 'One question about the offered reports and 100 pages.');
        $this->assertSame(range(1, 100), array_column(array_column(array_slice($questions, 1), 'question'), 'page'));
        $this->assertSame(['count' => 10000, 'truncated' => true], array_intersect_key(AuditEvent::query()->where('event', 'report.exported')->sole()->context, ['count' => 0, 'truncated' => 0]));
    }

    public function test_only_one_ready_result_is_exported(): void
    {
        $this->module->result = fn (array $question) => ['ok' => true, 'data' => ['state' => 'computing', 'computed_at' => '2026-11-09T09:00:00Z', 'as_of' => '2026-11-09', 'data' => $this->createdPage(1, 3)]];
        $this->getJson('/api/admin/reports/reporty-test/documents_created/csv')->assertStatus(409)->assertJsonPath('error.code', 'not_ready');

        $this->module->result = fn (array $question) => self::ready($this->createdPage(1, 3));
        $this->getJson('/api/admin/reports/reporty-test/documents_created/csv?computed_at=2026-11-09T09:00:00Z')->assertStatus(409)->assertJsonPath('error.code', 'changed');

        $this->module->result = fn (array $question) => self::ready($this->createdPage((int) $question['page'], 150), $question['page'] === 1 ? '2026-11-09T10:00:00Z' : '2026-11-09T10:05:00Z');
        $this->getJson('/api/admin/reports/reporty-test/documents_created/csv')->assertStatus(409)->assertJsonPath('error.code', 'changed')
            ->assertJsonPath('error.message', 'Výsledek se mezitím přepočítal; obnovte stránku a stáhněte CSV znovu.');

        $this->module->result = fn (array $question) => ['ok' => false, 'error' => 'module_unreachable'];
        $this->getJson('/api/admin/reports/reporty-test/documents_created/csv')->assertStatus(502)->assertJsonPath('error.unreachable', true);
        $this->assertSame(0, AuditEvent::query()->where('event', 'report.exported')->count(), 'Nothing exported, nothing audited.');
    }

    public function test_an_error_of_the_module_is_explained_and_not_taken_for_a_computation(): void
    {
        $this->module->result = fn (array $question) => ['ok' => true, 'data' => ['state' => 'error', 'error' => 'not_configured', 'computed_at' => null, 'as_of' => null, 'data' => null]];
        $this->getJson('/api/admin/reports/reporty-test/overdue_invoices/csv')->assertStatus(409)->assertJsonPath('error.code', 'not_configured')
            ->assertJsonPath('error.message', 'Report není nastavený — v nastavení modulu zvolte typ faktury a pole splatnosti.');
        $this->module->result = fn (array $question) => ['ok' => true, 'data' => ['state' => 'error', 'error' => 'failed', 'computed_at' => null, 'as_of' => null, 'data' => null]];
        $this->getJson('/api/admin/reports/reporty-test/documents_created/csv')->assertStatus(409)->assertJsonPath('error.code', 'failed')->assertJsonPath('error.message', 'Výpočet reportu selhal; zkuste Obnovit.');
        $this->module->result = fn (array $question) => ['ok' => true, 'data' => ['state' => 'error', 'error' => 'too_many_rows', 'computed_at' => null, 'as_of' => null, 'data' => null]];
        $this->getJson('/api/admin/reports/reporty-test/documents_created/csv')->assertStatus(409)->assertJsonPath('error.code', 'too_many_rows');
        $this->module->result = fn (array $question) => ['ok' => false, 'error' => 'timeout'];
        $this->getJson('/api/admin/reports/reporty-test/documents_created/csv')->assertStatus(502)->assertJsonPath('error.code', 'timeout')->assertJsonPath('error.unreachable', true);
        $this->assertSame(0, AuditEvent::query()->where('event', 'report.exported')->count());
    }

    public function test_the_whole_export_takes_at_most_30_seconds(): void
    {
        $this->assertSame(30, config('contexico.reports.csv_seconds'));
        config(['contexico.reports.csv_seconds' => 1.2]);
        $this->module->result = function (array $question) {
            usleep(250_000);

            return self::ready($this->createdPage((int) $question['page'], 1000));
        };
        $csv = '/api/admin/reports/reporty-test/documents_created/csv';

        $response = $this->getJson($csv)->assertStatus(503)->assertJsonPath('error.code', 'export_timeout');
        $this->assertStringStartsWith('Export trval déle než ', (string) $response->json('error.message'));
        $pages = array_values(array_filter($this->module->questions, fn (array $question) => $question['path'] === '/reports/result'));
        $this->assertNotEmpty($pages);
        $this->assertLessThan(10, count($pages));
        foreach ($pages as $page) {
            $this->assertGreaterThanOrEqual(1.0, (float) $page['seconds'], 'With less than a second left the module is not asked.');
            $this->assertLessThanOrEqual(1.2, (float) $page['seconds'], 'A question waits at most for what remains of the export.');
        }

        $this->module->questions = [];
        $this->module->offeredDelay = 300_000;
        $this->module->result = fn (array $question) => self::ready($this->createdPage(1, 50));
        $this->getJson($csv)->assertStatus(503)->assertJsonPath('error.code', 'export_timeout');
        $this->assertSame(['/reports'], array_column($this->module->questions, 'path'), 'The question about the offered reports counts against the limit too.');

        $this->module->offeredDelay = 0;
        $this->module->result = function (array $question) {
            usleep(1_300_000);

            return self::ready($this->createdPage(1, 50));
        };
        $this->getJson($csv)->assertStatus(503)->assertJsonPath('error.code', 'export_timeout');
        $this->assertSame(0, AuditEvent::query()->where('event', 'report.exported')->count(), 'A page that came after the limit is not used.');
    }

    public function test_the_export_is_audited_only_for_administrators_and_has_its_own_limit(): void
    {
        $this->assertContains('report.', AuditFeed::ADMIN_ONLY_PREFIXES);
        $this->module->result = fn (array $question) => self::ready($this->createdPage(1, 2));
        for ($i = 0; $i < 6; $i++) {
            $this->get('/api/admin/reports/reporty-test/documents_created/csv')->assertOk();
        }
        $this->get('/api/admin/reports/reporty-test/documents_created/csv')->assertStatus(429);

        $this->getJson('/api/audit?event=report.')->assertOk()->assertJsonPath('data.0.sentence', 'Správce reportů – export CSV reportu „Založené doklady“ modulu reporty-test (řádků: 2)');
        $this->assertTrue(AuditFeed::isAdminOnly(AuditEventType::ReportExported->value));
        $this->assertContains('report.exported', array_column((array) $this->getJson('/api/activity')->assertOk()->json('data'), 'event'));

        $this->admin->forceFill(['role_id' => Role::defaultRole()?->id])->save();
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($this->admin->fresh() ?? $this->admin);
        $this->assertNotContains('report.exported', array_column((array) $this->getJson('/api/activity')->assertOk()->json('data'), 'event'), 'A former administrator no longer sees the exports, not even the own ones.');
        $this->getJson('/api/audit?event=report.')->assertForbidden();
    }
}
