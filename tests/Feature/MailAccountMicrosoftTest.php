<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\MailImport\MailboxErrors;
use App\MailImport\MailboxTarget;
use App\Models\AuditEvent;
use App\Models\MailAccount;
use App\Models\User;
use Database\Factories\MailAccountFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsMailImport;
use Tests\Fakes\FakeMailboxClient;
use Tests\TestCase;

class MailAccountMicrosoftTest extends TestCase
{
    use BuildsMailImport, RefreshDatabase;

    private const CLIENT = '1f2e3d4c-5b6a-4978-8a9b-0c1d2e3f4a5b';

    private const TENANT = '9a8b7c6d-5e4f-4a3b-9c2d-1e0f9a8b7c6d';

    private User $admin;

    private FakeMailboxClient $server;

    protected function setUp(): void
    {
        parent::setUp();
        config(['contexico.users.secrets_per_minute' => 1000]);
        Http::fake([]);
        Http::preventStrayRequests();
        $this->mailDns = ['imap.example.test' => ['93.184.216.34'], 'jinde.example.test' => ['93.184.216.35']];
        $this->server = $this->fakeMailbox();
        $this->admin = User::factory()->admin()->create();
        Sanctum::actingAs($this->admin);
    }

    protected function tearDown(): void
    {
        Http::assertNothingSent();
        $this->assertSame([], $this->server->calls, 'No test of Microsoft 365 connects in part A.');

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private static function form(array $changes = []): array
    {
        return [...['name' => 'Faktury M365', 'auth' => 'microsoft', 'ms_client_id' => self::CLIENT, 'ms_tenant' => self::TENANT], ...$changes];
    }

    private function loseAppKey(): void
    {
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => []]);
        app()->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
    }

    public function test_an_administrator_adds_a_microsoft_365_mailbox_with_the_fixed_server_and_no_secret(): void
    {
        $response = $this->postJson('/api/admin/mail-accounts', self::form(['ms_client_id' => strtoupper(self::CLIENT), 'ms_tenant' => ' Firma.onMicrosoft.com ', 'host' => 'jinde.example.test', 'port' => 143,
            'encryption' => 'none', 'private_network' => true, 'enabled' => true]))->assertCreated()
            ->assertJsonPath('data.auth', 'microsoft')->assertJsonPath('data.host', MailboxTarget::MICROSOFT_HOST)->assertJsonPath('data.port', 993)
            ->assertJsonPath('data.encryption', 'ssl')->assertJsonPath('data.private_network', false)->assertJsonPath('data.username', '')
            ->assertJsonPath('data.ms_client_id', self::CLIENT)->assertJsonPath('data.ms_tenant', 'firma.onmicrosoft.com')->assertJsonPath('data.ms_account', null)
            ->assertJsonPath('data.ms_connected_at', null)->assertJsonPath('data.connection', 'not_connected')->assertJsonPath('data.reconnect_reason', null)
            ->assertJsonPath('data.secret_set', false)->assertJsonPath('data.secret_state', 'none')->assertJsonPath('data.enabled', false);

        $account = MailAccount::query()->findOrFail((int) $response->json('data.id'));
        $this->assertNull($account->getRawOriginal('secret'));
        $this->assertSame(['mailbox_id' => $account->id], AuditEvent::query()->where('event', AuditEventType::MailboxCreated->value)->sole()->context);
    }

    public function test_the_api_names_the_connection_of_each_mailbox_and_never_its_token(): void
    {
        MailAccount::factory()->create(['name' => 'A heslo']);
        MailAccount::factory()->microsoft()->withoutSecret()->create(['name' => 'B nepřipojená', 'ms_account' => null, 'ms_connected_at' => null, 'username' => '']);
        $connected = MailAccount::factory()->microsoft()->enabled()->create(['name' => 'C připojená', 'ms_connected_at' => '2026-12-04 08:30:00']);
        MailAccount::factory()->microsoft()->enabled()->withoutSecret()->create(['name' => 'D ztracená', 'last_error' => 'reconnect_required', 'last_error_at' => now()]);

        $list = $this->getJson('/api/admin/mail-accounts')->assertOk()
            ->assertJsonPath('data.*.connection', [null, 'not_connected', 'connected', 'reconnect_required'])
            ->assertJsonPath('data.*.reconnect_reason', [null, null, null, 'expired'])
            ->assertJsonPath('data.*.ms_client_id', [null, MailAccountFactory::CLIENT_ID, MailAccountFactory::CLIENT_ID, MailAccountFactory::CLIENT_ID])
            ->assertJsonPath('data.*.ms_tenant', [null, MailAccountFactory::TENANT, MailAccountFactory::TENANT, MailAccountFactory::TENANT])
            ->assertJsonPath('data.*.ms_account', [null, null, 'jan@contoso.test', 'jan@contoso.test'])
            ->assertJsonPath('data.2.ms_connected_at', '2026-12-04T08:30:00.000000Z');
        $detail = $this->getJson("/api/admin/mail-accounts/{$connected->id}")->assertOk()->assertJsonPath('data.connection', 'connected');
        $page = $this->actingAs($this->admin, 'web')->get('/inbox/import')->assertOk();

        foreach ([$list->getContent(), $detail->getContent(), $page->getContent()] as $content) {
            $this->assertStringNotContainsString(MailAccountFactory::REFRESH_TOKEN, (string) $content);
            $this->assertStringNotContainsString((string) $connected->getRawOriginal('secret'), (string) $content);
        }
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidForms(): array
    {
        return [
            'no application' => [['ms_client_id' => null], 'ms_client_id'],
            'no directory' => [['ms_tenant' => null], 'ms_tenant'],
            'an application that is not a GUID' => [['ms_client_id' => 'contexico'], 'ms_client_id'],
            'an application with braces' => [['ms_client_id' => '{'.self::CLIENT.'}'], 'ms_client_id'],
            'the directory common' => [['ms_tenant' => 'common'], 'ms_tenant'],
            'the directory organizations' => [['ms_tenant' => 'organizations'], 'ms_tenant'],
            'the directory consumers in capitals' => [['ms_tenant' => 'Consumers'], 'ms_tenant'],
            'a directory with a scheme' => [['ms_tenant' => 'https://login.example.test/x'], 'ms_tenant'],
            'a directory without a dot' => [['ms_tenant' => 'firma'], 'ms_tenant'],
            'a directory with a path' => [['ms_tenant' => 'firma.example.test/v2.0'], 'ms_tenant'],
            'a directory of 256 characters' => [['ms_tenant' => str_repeat('a', 250).'.test'.'x'], 'ms_tenant'],
            'a secret' => [['secret' => 'Fake-secret-1'], 'secret'],
            'a line break in the address of the mailbox' => [['username' => "faktury@contoso.test\r\nA1 LOGOUT"], 'username'],
        ];
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    #[DataProvider('invalidForms')]
    public function test_invalid_settings_of_microsoft_365_are_refused_with_the_field(array $changes, string $field): void
    {
        $this->postJson('/api/admin/mail-accounts', self::form($changes))->assertUnprocessable()->assertJsonValidationErrors([$field]);
        $this->assertSame(0, MailAccount::query()->count());
    }

    public function test_the_directory_is_a_guid_or_a_domain_including_the_reserved_test_domain(): void
    {
        foreach ([self::TENANT, 'firma.onmicrosoft.com', 'scenario.test', 'xn--frma-hra.example.test'] as $i => $tenant) {
            $this->postJson('/api/admin/mail-accounts', self::form(['name' => "Schránka $i", 'ms_tenant' => $tenant, 'username' => "faktury$i@contoso.test"]))->assertCreated()
                ->assertJsonPath('data.ms_tenant', $tenant)->assertJsonPath('data.username', "faktury$i@contoso.test");
        }
    }

    public function test_a_password_mailbox_switched_to_microsoft_365_loses_its_password_and_switches_off(): void
    {
        $account = MailAccount::factory()->enabled()->create();
        AuditEvent::query()->delete();

        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['auth' => 'microsoft', 'ms_client_id' => self::CLIENT, 'ms_tenant' => self::TENANT, 'secret' => 'Nove-heslo-1'])
            ->assertUnprocessable()->assertJsonValidationErrors(['secret']);
        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['auth' => 'microsoft'])->assertUnprocessable()->assertJsonValidationErrors(['ms_client_id', 'ms_tenant']);
        $this->assertSame(MailAccountFactory::SECRET, $account->refresh()->plainSecret());

        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['auth' => 'microsoft', 'ms_client_id' => self::CLIENT, 'ms_tenant' => self::TENANT])->assertOk()
            ->assertJsonPath('meta.disconnected', true)->assertJsonPath('data.auth', 'microsoft')->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.host', MailboxTarget::MICROSOFT_HOST)->assertJsonPath('data.username', 'faktury@example.test')->assertJsonPath('data.connection', 'not_connected');

        $account->refresh();
        $this->assertSame([null, false, 2], [$account->getRawOriginal('secret'), $account->enabled, $account->epoch], 'The password is gone, the mailbox is off and points at another account.');
        $this->assertSame(['mailbox_id' => $account->id, 'fields' => ['auth', 'host', 'ms_client_id', 'ms_tenant', 'enabled'], 'secret' => 'removed'], AuditEvent::query()->sole()->context);
    }

    public function test_a_microsoft_365_mailbox_switched_to_a_password_needs_the_new_password_and_loses_its_token(): void
    {
        $account = MailAccount::factory()->microsoft()->enabled()->create();
        $raw = $account->getRawOriginal('secret');
        $password = ['auth' => 'password', 'host' => 'imap.example.test', 'encryption' => 'ssl', 'username' => 'faktury@example.test'];

        $this->putJson("/api/admin/mail-accounts/{$account->id}", $password)->assertUnprocessable()->assertJsonPath('error.code', 'secret_required');
        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['auth' => 'password', 'secret' => 'Nove-heslo-1'])->assertUnprocessable()->assertJsonValidationErrors(['host', 'encryption', 'username']);
        $this->assertSame($raw, $account->refresh()->getRawOriginal('secret'));

        $this->putJson("/api/admin/mail-accounts/{$account->id}", [...$password, 'secret' => 'Nove-heslo-1', 'enabled' => true])->assertOk()
            ->assertJsonPath('meta.disconnected', true)->assertJsonPath('data.auth', 'password')->assertJsonPath('data.enabled', false)->assertJsonPath('data.host', 'imap.example.test')
            ->assertJsonPath('data.ms_client_id', null)->assertJsonPath('data.ms_tenant', null)->assertJsonPath('data.ms_account', null)->assertJsonPath('data.ms_connected_at', null)
            ->assertJsonPath('data.connection', null)->assertJsonPath('data.secret_state', 'set');
        $this->assertSame('Nove-heslo-1', $account->refresh()->plainSecret(), 'The token is overwritten by the new password.');
        $this->assertSame(2, $account->epoch);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function signInChanges(): array
    {
        return [
            'another application' => ['ms_client_id', self::CLIENT],
            'another directory' => ['ms_tenant', 'firma.onmicrosoft.com'],
        ];
    }

    #[DataProvider('signInChanges')]
    public function test_a_new_application_or_directory_disconnects_the_mailbox_and_switches_it_off(string $field, string $value): void
    {
        $account = MailAccount::factory()->microsoft()->enabled()->create();
        AuditEvent::query()->delete();

        $this->putJson("/api/admin/mail-accounts/{$account->id}", [$field => $value, 'enabled' => true])->assertOk()
            ->assertJsonPath('meta.disconnected', true)->assertJsonPath('data.enabled', false)->assertJsonPath("data.$field", $value)
            ->assertJsonPath('data.connection', 'not_connected')->assertJsonPath('data.ms_account', null)->assertJsonPath('data.ms_connected_at', null);

        $account->refresh();
        $this->assertSame([null, null, null, 2], [$account->getRawOriginal('secret'), $account->ms_account, $account->ms_connected_at, $account->epoch]);
        $this->assertSame(['mailbox_id' => $account->id, 'fields' => [$field, 'enabled'], 'secret' => 'removed'], AuditEvent::query()->sole()->context);
        $this->assertSame([], AuditEvent::query()->where('event', AuditEventType::MailboxTested->value)->pluck('id')->all(), 'The old token never goes to the new application or directory.');
    }

    public function test_the_same_ids_in_other_letters_keep_the_connection(): void
    {
        $account = MailAccount::factory()->microsoft()->create();
        $raw = $account->getRawOriginal('secret');

        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['ms_client_id' => strtoupper(MailAccountFactory::CLIENT_ID), 'ms_tenant' => strtoupper(MailAccountFactory::TENANT)])->assertOk()
            ->assertJsonPath('meta.disconnected', false)->assertJsonPath('data.connection', 'connected');
        $this->assertSame([$raw, 1], [$account->refresh()->getRawOriginal('secret'), $account->epoch]);
    }

    public function test_a_new_address_of_the_mailbox_keeps_the_token(): void
    {
        $account = MailAccount::factory()->microsoft()->create();
        $raw = $account->getRawOriginal('secret');

        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['username' => 'sdilena@contoso.test'])->assertOk()
            ->assertJsonPath('meta.disconnected', false)->assertJsonPath('data.username', 'sdilena@contoso.test')->assertJsonPath('data.connection', 'connected');
        $this->assertSame([$raw, 2], [$account->refresh()->getRawOriginal('secret'), $account->epoch], 'A new address starts a new epoch but keeps the sign-in.');

        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['username' => ''])->assertOk()->assertJsonPath('data.username', '');
        $this->assertSame($raw, $account->refresh()->getRawOriginal('secret'));
    }

    public function test_switching_on_needs_a_connected_mailbox(): void
    {
        $new = MailAccount::factory()->microsoft()->withoutSecret()->create(['name' => 'Nepřipojená', 'ms_account' => null, 'ms_connected_at' => null]);
        $lost = MailAccount::factory()->microsoft()->withoutSecret()->create(['name' => 'Ztracená']);
        $unreadable = MailAccount::factory()->microsoft()->create(['name' => 'Nečitelná']);
        $this->loseAppKey();

        foreach ([$new, $lost, $unreadable] as $account) {
            $response = $this->putJson("/api/admin/mail-accounts/{$account->id}", ['enabled' => true])->assertUnprocessable()
                ->assertJsonPath('error.code', 'reconnect_required')->assertJsonValidationErrors(['enabled']);
            $this->assertSame(MailboxErrors::message('reconnect_required', null, MailAccount::AUTH_MICROSOFT), $response->json('error.message'));
            $this->assertFalse($account->refresh()->enabled, $account->name);
        }

        $this->getJson('/api/admin/mail-accounts')->assertOk()
            ->assertJsonPath('data.*.name', ['Nečitelná', 'Nepřipojená', 'Ztracená'])
            ->assertJsonPath('data.*.connection', ['reconnect_required', 'not_connected', 'reconnect_required'])
            ->assertJsonPath('data.*.reconnect_reason', ['unreadable', null, 'expired']);
        $this->putJson("/api/admin/mail-accounts/{$unreadable->id}", ['name' => 'Nečitelná 2'])->assertOk()->assertJsonPath('data.connection', 'reconnect_required');
        $this->assertSame(0, AuditEvent::query()->where('event', AuditEventType::MailboxTested->value)->count());
    }

    public function test_a_switched_on_mailbox_whose_token_was_dropped_stays_on_until_the_administrator_acts(): void
    {
        $account = MailAccount::factory()->microsoft()->enabled()->withoutSecret()->create(['last_error' => 'reconnect_required', 'last_error_at' => now()]);

        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['name' => 'Faktury 2026'])->assertOk()
            ->assertJsonPath('data.enabled', true)->assertJsonPath('data.connection', 'reconnect_required')->assertJsonPath('meta.disconnected', false);
        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['username' => 'jina@contoso.test'])->assertUnprocessable()->assertJsonPath('error.code', 'reconnect_required');
        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['enabled' => false])->assertOk()->assertJsonPath('data.enabled', false);
    }

    public function test_a_test_of_microsoft_365_runs_only_for_a_stored_connected_mailbox(): void
    {
        $new = MailAccount::factory()->microsoft()->withoutSecret()->create(['ms_account' => null, 'ms_connected_at' => null]);
        $connected = MailAccount::factory()->microsoft()->create();

        foreach ([
            self::form(),
            ['id' => $new->id],
            ['id' => $connected->id, 'ms_tenant' => 'firma.onmicrosoft.com'],
            ['id' => $connected->id, 'ms_client_id' => self::CLIENT],
        ] as $form) {
            $this->postJson('/api/admin/mail-accounts/test', $form)->assertUnprocessable()->assertJsonPath('error.code', 'reconnect_required')->assertJsonValidationErrors(['id']);
        }
        $this->postJson('/api/admin/mail-accounts/test', ['id' => $connected->id, 'secret' => 'Fake-secret-1'])->assertUnprocessable()->assertJsonValidationErrors(['secret']);
        $this->postJson('/api/admin/mail-accounts/test', ['id' => $connected->id, 'auth' => 'password'])->assertUnprocessable()->assertJsonPath('error.code', 'secret_required');
        $this->assertSame(0, AuditEvent::query()->where('event', AuditEventType::MailboxTested->value)->count(), 'Nothing connected, nothing to audit.');
    }

    public function test_deleting_a_mailbox_of_microsoft_365_removes_its_token_and_its_signed_in_account(): void
    {
        $account = MailAccount::factory()->microsoft()->enabled()->create(['name' => 'Faktury M365']);

        $this->deleteJson("/api/admin/mail-accounts/{$account->id}")->assertNoContent();

        $row = MailAccount::withTrashed()->findOrFail($account->id);
        $this->assertNotNull($row->deleted_at);
        $this->assertSame([null, false, null, null], [$row->getRawOriginal('secret'), $row->enabled, $row->ms_account, $row->ms_connected_at]);
        $this->assertSame([MailAccountFactory::CLIENT_ID, MailAccountFactory::TENANT, 'Faktury M365'], [$row->ms_client_id, $row->ms_tenant, $row->name], 'The name and the ids of the application stay for the labels of its items.');
    }
}
