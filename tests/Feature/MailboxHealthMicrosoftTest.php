<?php

namespace Tests\Feature;

use App\MailImport\MailboxHealth;
use App\Models\MailAccount;
use App\Models\Role;
use App\Models\User;
use App\System\Doctor;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MailboxHealthMicrosoftTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->travelTo(Carbon::parse('2026-12-05 12:00:00'));
        $this->admin = User::factory()->admin()->create();
        Sanctum::actingAs($this->admin);
    }

    protected function tearDown(): void
    {
        Http::assertNothingSent();

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function microsoft(array $attributes = []): MailAccount
    {
        return MailAccount::factory()->microsoft()->enabled()->create($attributes);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function password(array $attributes = []): MailAccount
    {
        return MailAccount::factory()->enabled()->create($attributes);
    }

    private function loseAppKey(): void
    {
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => []]);
        app()->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
    }

    /**
     * @return array{count: int, first: string|null}
     */
    private function failing(): array
    {
        return app(MailboxHealth::class)->failing();
    }

    public function test_a_switched_on_mailbox_of_microsoft_365_without_a_readable_token_is_an_error_of_the_doctor_and_the_status(): void
    {
        $this->microsoft(['name' => 'Připojená']);
        $this->microsoft(['name' => 'Bez tokenu', 'secret' => null]);
        $this->microsoft(['name' => 'Nepřipojená vypnutá', 'enabled' => false, 'secret' => null, 'ms_account' => null, 'ms_connected_at' => null]);
        $this->microsoft(['name' => 'Vypnutá s tokenem', 'enabled' => false]);
        $this->password(['name' => 'Heslo']);

        $this->assertSame(['mailboxes' => 5, 'enabled' => 3, 'errors' => 1, 'warnings' => 0, 'last_run_at' => null], app(MailboxHealth::class)->summary(), 'A dropped token is an error at once, before the next run records reconnect_required (T14).');

        MailAccount::query()->where('name', 'Bez tokenu')->update(['last_error' => 'reconnect_required', 'last_error_at' => Carbon::now()]);
        $this->assertSame(1, app(MailboxHealth::class)->summary()['errors'], 'Each mailbox counts once.');

        $this->loseAppKey();
        $this->assertSame(['mailboxes' => 5, 'enabled' => 3, 'errors' => 2, 'warnings' => 2, 'last_run_at' => null], app(MailboxHealth::class)->summary(), 'An unreadable token of a switched-on mailbox is an error, of a switched-off one a warning like an unreadable password.');

        $row = collect(app(Doctor::class)->run())->firstWhere('key', 'mailboxes');
        $this->assertIsArray($row);
        $this->assertSame(['warning', 'E-mailové schránky s chybou: 2, s varováním: 2 (zapnuté: 3).'], [$row['status'], __('dms.system.checks.mailboxes.problem', $row['params'])], 'Never an error of the doctor (T14).');
        $this->assertSame(['enabled' => 3, 'errors' => 2, 'warnings' => 2], array_intersect_key((array) $this->getJson('/api/admin/system-status')->assertOk()->json('data.mail'), ['enabled' => true, 'errors' => true, 'warnings' => true]));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function administratorErrors(): array
    {
        return array_combine(MailboxHealth::ADMIN_ERRORS, array_map(fn (string $code): array => [$code], MailboxHealth::ADMIN_ERRORS));
    }

    #[DataProvider('administratorErrors')]
    public function test_an_error_the_administrator_must_solve_shows_the_card_at_once(string $code): void
    {
        $this->password(['name' => 'Faktury', 'last_error' => $code, 'last_error_at' => Carbon::now(), 'last_success_at' => Carbon::now()->subMinute()]);

        $this->assertSame(['count' => 1, 'first' => 'Faktury'], $this->failing());
    }

    public function test_other_errors_show_the_card_only_after_an_hour_without_a_fetch_and_at_once_before_the_first_one(): void
    {
        $account = $this->password(['name' => 'Faktury', 'last_error' => 'connect_failed', 'last_error_at' => Carbon::now(), 'last_success_at' => Carbon::now()->subSeconds(MailboxHealth::FAILING_AFTER_SECONDS)]);
        $this->assertSame(3600, MailboxHealth::FAILING_AFTER_SECONDS);
        $this->assertSame(['count' => 0, 'first' => null], $this->failing(), 'One failure an hour after the last fetch is no card yet.');

        $this->travel(1)->seconds();
        $this->assertSame(['count' => 1, 'first' => 'Faktury'], $this->failing(), 'More than an hour without a fetch.');

        $account->forceFill(['last_error' => null, 'last_success_at' => Carbon::now()->subDay()])->save();
        $this->assertSame(['count' => 0, 'first' => null], $this->failing(), 'Without an error the card waits for the run: the scheduler is the check of the doctor.');

        $account->forceFill(['last_error' => 'timeout', 'last_success_at' => null])->save();
        $this->assertSame(['count' => 1, 'first' => 'Faktury'], $this->failing(), 'A mailbox that never fetched shows the card at its first error.');
    }

    public function test_the_card_counts_only_switched_on_mailboxes_that_are_not_deleted_and_names_the_first_by_name(): void
    {
        $this->password(['name' => 'Smlouvy', 'last_error' => 'login_failed']);
        $this->microsoft(['name' => 'Objednávky', 'secret' => null]);
        $this->microsoft(['name' => 'Bez přístupu', 'last_error' => 'ms_access_denied', 'last_success_at' => Carbon::now()]);
        $this->password(['name' => 'Chvilková chyba', 'last_error' => 'server_error', 'last_success_at' => Carbon::now()->subMinutes(10)]);
        $this->password(['name' => 'Agenda vypnutá', 'enabled' => false, 'last_error' => 'login_failed']);
        $this->microsoft(['name' => 'Archiv nepřipojený vypnutý', 'enabled' => false, 'secret' => null, 'ms_connected_at' => null]);
        $this->password(['name' => 'Aaa smazaná', 'last_error' => 'folder_missing'])->delete();
        $this->password(['name' => 'Bez chyby']);

        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $this->assertSame(['count' => 3, 'first' => 'Bez přístupu'], $this->failing());
        $this->assertCount(1, $queries, 'One aggregated question (T14).');
        $this->assertStringContainsString('count(*)', strtolower($queries[0]));
    }

    public function test_only_administrators_learn_from_me_how_many_mailboxes_do_not_fetch(): void
    {
        $this->getJson('/api/me')->assertOk()->assertJsonPath('meta.mailboxes_failing', ['count' => 0, 'first' => null]);
        $this->microsoft(['name' => 'Faktury', 'last_error' => 'reconnect_required', 'secret' => null]);
        $this->getJson('/api/me')->assertOk()->assertJsonPath('meta.mailboxes_failing', ['count' => 1, 'first' => 'Faktury']);
        $this->password(['name' => 'Dodací listy', 'last_error' => 'login_failed']);
        $this->getJson('/api/me')->assertOk()->assertJsonPath('meta.mailboxes_failing', ['count' => 2, 'first' => 'Dodací listy']);

        $user = User::factory()->create();
        $clerkRole = Role::query()->create(['name' => 'Podatelna', 'name_key' => 'podatelna', 'can_process_inbox' => true]);
        $clerk = User::factory()->create(['role_id' => $clerkRole->id]);
        foreach (['user' => $user, 'role that processes the inbox' => $clerk] as $who => $someone) {
            Sanctum::actingAs($someone);
            $meta = (array) $this->getJson('/api/me')->assertOk()->json('meta');
            $this->assertArrayNotHasKey('mailboxes_failing', $meta, "A $who never learns about mailboxes (T14).");
            $this->assertArrayHasKey('inbox_new', $meta);
            $this->assertStringNotContainsString('Faktury', (string) json_encode($meta));
        }
        $this->assertTrue($clerk->refresh()->role->can_process_inbox);
    }

    public function test_the_system_status_shows_the_rows_of_microsoft_365_from_the_doctor(): void
    {
        config(['app.url' => 'http://dms.firma.test', 'contexico.mail.ms_test.token_url' => 'http://127.0.0.1:1980/token']);
        $this->microsoft(['name' => 'Faktury', 'enabled' => false]);

        $checks = collect((array) $this->getJson('/api/admin/system-status')->assertOk()->json('data.checks'))->keyBy('key');

        $this->assertSame(['ms_redirect', 'ms_test_addresses', 'mailboxes', 'archive_check'], array_slice($checks->keys()->all(), -4), 'The page lists every row of the doctor (System status, checks).');
        $this->assertSame(['mail', 'warning', __('dms.system.checks.ms_redirect.problem', ['url' => 'http://dms.firma.test/inbox/import/microsoft']), __('dms.system.checks.ms_redirect.advice')],
            [$checks['ms_redirect']['area'], $checks['ms_redirect']['status'], $checks['ms_redirect']['message'], $checks['ms_redirect']['advice']]);
        $this->assertSame(['mail', 'warning', __('dms.system.checks.ms_test_addresses.problem', ['settings' => 'MAIL_MS_TEST_TOKEN_URL']), __('dms.system.checks.ms_test_addresses.advice')],
            [$checks['ms_test_addresses']['area'], $checks['ms_test_addresses']['status'], $checks['ms_test_addresses']['message'], $checks['ms_test_addresses']['advice']]);
        $this->assertStringContainsString('nezačíná https', (string) $checks['ms_redirect']['message']);
        $this->assertSame('ok', $checks['mailboxes']['status'], 'A switched-off mailbox that is not connected is no error.');
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: bool, 3: string|null}>
     */
    public static function appUrls(): array
    {
        return [
            'https' => ['https://dms.firma.test', 'https://dms.firma.test/inbox/import/microsoft', true, 'https://dms.firma.test'],
            'https with a slash, capitals and the default port' => ['https://DMS.Firma.test:443/', 'https://DMS.Firma.test:443/inbox/import/microsoft', true, 'https://dms.firma.test'],
            'https on another port' => ['https://dms.firma.test:8443', 'https://dms.firma.test:8443/inbox/import/microsoft', true, 'https://dms.firma.test:8443'],
            'http on a server' => ['http://dms.firma.test', 'http://dms.firma.test/inbox/import/microsoft', false, 'http://dms.firma.test'],
            'http on localhost of the dev instance' => ['http://localhost:8000', 'http://localhost:8000/inbox/import/microsoft', true, 'http://localhost:8000'],
            'http on 127.0.0.1 of the e2e tests' => ['http://127.0.0.1:8765', 'http://127.0.0.1:8765/inbox/import/microsoft', true, 'http://127.0.0.1:8765'],
            'http on [::1]' => ['http://[::1]:8000', 'http://[::1]:8000/inbox/import/microsoft', true, 'http://[::1]:8000'],
            'http with the default port' => ['http://localhost:80', 'http://localhost:80/inbox/import/microsoft', true, 'http://localhost'],
            'empty' => ['', '/inbox/import/microsoft', false, null],
            'no scheme' => ['dms.firma.test', 'dms.firma.test/inbox/import/microsoft', false, null],
        ];
    }

    #[DataProvider('appUrls')]
    public function test_the_list_of_mailboxes_tells_the_form_the_redirect_uri_its_rule_and_the_origin_from_app_url_only(string $url, string $redirect, bool $allowed, ?string $origin): void
    {
        config(['app.url' => $url]);

        $meta = (array) $this->withHeader('Host', 'evil.example')->getJson('http://evil.example/api/admin/mail-accounts')->assertOk()->json('meta');

        $this->assertSame(['redirect_uri' => $redirect, 'redirect_allowed' => $allowed, 'app_origin' => $origin], array_intersect_key($meta, ['redirect_uri' => true, 'redirect_allowed' => true, 'app_origin' => true]));
        $this->assertStringNotContainsString('evil.example', (string) json_encode($meta), 'Never from the header Host (T11).');
    }
}
