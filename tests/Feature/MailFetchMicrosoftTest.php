<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\MailImport\MailAccounts;
use App\MailImport\MailboxConnectionCheck;
use App\MailImport\MailboxErrors;
use App\MailImport\MicrosoftSignIn;
use App\Models\AuditEvent;
use App\Models\MailAccount;
use App\Models\User;
use Database\Factories\MailAccountFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsMailFetch;
use Tests\TestCase;

class MailFetchMicrosoftTest extends TestCase
{
    use BuildsMailFetch, RefreshDatabase;

    private const ACCESS = 'eyJ0eXAiOiJKV1QifakeAccessTokenM33.A2-run';

    private const ROTATED = 'Refresh-token-M33-A2-rotated';

    private const OTHER = 'Refresh-token-M33-A2-other-process';

    private User $admin;

    private mixed $answer = null;

    /**
     * @var list<string>
     */
    private array $logged = [];

    /**
     * @var list<float>
     */
    private array $timeouts = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['contexico.users.secrets_per_minute' => 1000]);
        $this->admin = User::factory()->admin()->create();
        Sanctum::actingAs($this->admin);
        Http::fake(function (Request $request, array $options): mixed {
            $this->timeouts[] = (float) $options['timeout'];

            return is_callable($this->answer) ? ($this->answer)() : ($this->answer ?? Http::response(['token_type' => 'Bearer', 'expires_in' => 3600, 'access_token' => self::ACCESS, 'refresh_token' => self::ROTATED]));
        });
        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            $this->logged[] = $event->message.json_encode($event->context);
        });
    }

    protected function tearDown(): void
    {
        foreach ($this->logged as $line) {
            foreach ([MailAccountFactory::REFRESH_TOKEN, self::ROTATED, self::OTHER, self::ACCESS, MailAccountFactory::SECRET] as $secret) {
                $this->assertStringNotContainsString($secret, $line);
            }
        }
        foreach (AuditEvent::query()->pluck('context') as $context) {
            $this->assertStringNotContainsString('token', (string) json_encode($context));
        }

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function microsoft(array $attributes = []): MailAccount
    {
        return MailAccount::factory()->microsoft()->enabled()->create($attributes);
    }

    private static function stored(MailAccount $account): ?string
    {
        $raw = DB::table('mail_accounts')->where('id', $account->id)->value('secret');

        return is_string($raw) ? (string) MailAccount::currentEncrypter()->decrypt($raw, false) : null;
    }

    private static function raw(MailAccount $account): ?string
    {
        $raw = DB::table('mail_accounts')->where('id', $account->id)->value('secret');

        return is_string($raw) ? $raw : null;
    }

    private function loseAppKey(): void
    {
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => []]);
        app()->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
    }

    public function test_a_run_refreshes_once_stores_the_new_token_before_the_first_imap_command_and_signs_in_with_the_access_token(): void
    {
        $account = $this->microsoft();
        $this->deliverPdfs(1, ['a.pdf']);
        $this->deliverPdfs(2, ['b.pdf']);
        $storedAtConnect = null;
        $this->server->duringConnect = function () use ($account, &$storedAtConnect): void {
            $storedAtConnect = self::stored($account);
        };

        $summary = $this->fetchMail();

        $this->assertSame([0, 2], [$summary['errors'], $summary['items']]);
        $this->assertSame(self::ROTATED, $storedAtConnect, 'The rotated token is stored before the first IMAP command.');
        $this->assertSame(self::ROTATED, self::stored($account));
        $this->assertNotSame(self::ROTATED, self::raw($account), 'Stored encrypted.');
        $target = $this->server->target;
        $this->assertNotNull($target);
        $this->assertSame(['outlook.office365.com', 993, 'ssl', false, 'faktury@contoso.test', true, self::ACCESS], [$target->host, $target->port, $target->encryption, $target->allowPrivate, $target->username, $target->oauth(), $target->secret()]);
        $this->assertCount(1, $this->callsOf('connect'));

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://login.microsoftonline.com/'.MailAccountFactory::TENANT.'/oauth2/v2.0/token'
            && $request->data() === ['client_id' => MailAccountFactory::CLIENT_ID, 'grant_type' => 'refresh_token', 'refresh_token' => MailAccountFactory::REFRESH_TOKEN, 'scope' => MicrosoftSignIn::SCOPE]);
        $fresh = $account->refresh();
        $this->assertSame([null, MailAccount::CONNECTION_CONNECTED], [$fresh->last_error, $fresh->connectionState()]);
        $this->assertNotNull($fresh->last_success_at);
        $this->assertSame(0, AuditEvent::query()->where('event', 'like', 'mailbox.%')->count(), 'A rotation is not audited.');
    }

    public function test_a_refresh_without_a_new_refresh_token_keeps_the_stored_one_and_the_mailbox_address_is_the_user(): void
    {
        $account = $this->microsoft(['username' => 'sdilena@contoso.test']);
        $raw = self::raw($account);
        $this->answer = Http::response(['token_type' => 'Bearer', 'access_token' => self::ACCESS]);

        $this->fetchMail();

        $this->assertSame($raw, self::raw($account));
        $this->assertSame(['sdilena@contoso.test', self::ACCESS], [$this->server->target?->username, $this->server->target?->secret()]);
        $this->assertNull($account->refresh()->last_error);
    }

    public function test_an_empty_mailbox_address_signs_in_as_the_connected_account(): void
    {
        $this->microsoft(['username' => '']);

        $this->fetchMail();

        $this->assertSame('jan@contoso.test', $this->server->target?->username);
    }

    public function test_a_refused_grant_drops_the_token_and_later_runs_ask_microsoft_nothing(): void
    {
        $account = $this->microsoft();
        $this->answer = Http::response(['error' => 'invalid_grant', 'error_description' => 'AADSTS50173: The provided grant has expired due to it being revoked.', 'error_codes' => [50173]], 400);

        $summary = $this->fetchMail();

        $this->assertSame(1, $summary['errors']);
        $fresh = $account->refresh();
        $this->assertSame(['reconnect_required', null, MailAccount::CONNECTION_RECONNECT, MailAccount::RECONNECT_EXPIRED, true], [$fresh->last_error, self::raw($fresh), $fresh->connectionState(), $fresh->reconnectReason(), $fresh->enabled]);
        $this->assertNotNull($fresh->last_error_at);
        $this->assertNull($fresh->last_success_at);
        $this->assertSame([], $this->callsOf('connect'), 'No IMAP command without an access token.');

        $this->clock += 600;
        Carbon::setTestNow(now()->addMinutes(10));
        $this->fetchMail();
        $this->fetchMail($account->id);

        Http::assertSentCount(1);
        $this->assertSame([], $this->callsOf('connect'));
        $this->assertSame('reconnect_required', $account->refresh()->last_error);
    }

    public function test_a_token_replaced_while_its_refresh_was_refused_is_never_dropped_and_the_run_records_no_error(): void
    {
        $account = $this->microsoft(['last_success_at' => '2026-12-04 10:00:00']);
        $this->answer = function () use ($account): mixed {
            MailAccounts::rotateToken(MailAccount::query()->findOrFail($account->id), self::OTHER);

            return Http::response(['error' => 'invalid_grant', 'error_codes' => [70000]], 400);
        };

        $summary = $this->fetchMail();

        $fresh = $account->refresh();
        $this->assertSame([0, self::OTHER, null, '2026-12-04 10:00:00'], [$summary['errors'], self::stored($fresh), $fresh->last_error, $fresh->last_success_at?->toDateTimeString()]);
        $this->assertNotNull($fresh->last_run_at);
        $this->assertSame([], $this->callsOf('connect'));
    }

    public function test_a_mailbox_without_a_readable_token_needs_a_new_connection_without_asking_microsoft(): void
    {
        $missing = $this->microsoft(['name' => 'Bez tokenu']);
        $missing->forceFill(['secret' => null])->save();
        $unreadable = $this->microsoft(['name' => 'Nečitelný']);
        $this->loseAppKey();
        $password = MailAccount::factory()->enabled()->create(['name' => 'Heslo']);

        $summary = $this->fetchMail();

        $this->assertSame(2, $summary['errors']);
        $this->assertSame(['reconnect_required', 'reconnect_required', null], [$missing->refresh()->last_error, $unreadable->refresh()->last_error, $password->refresh()->last_error]);
        $this->assertSame([MailAccount::RECONNECT_EXPIRED, MailAccount::RECONNECT_UNREADABLE], [$missing->reconnectReason(), $unreadable->reconnectReason()]);
        $this->assertCount(1, $this->callsOf('connect'), 'Only the mailbox with a password connects.');
        $this->assertCount(1, array_keys($this->server->methods(), 'close', true), 'A blocked mailbox never starts a fetch.');
        Http::assertNothingSent();

        $this->getJson('/api/admin/mail-accounts')->assertOk();
        $this->putJson("/api/admin/mail-accounts/{$unreadable->id}", ['name' => 'Nečitelný 2'])->assertOk();
        $this->postJson('/api/admin/mail-accounts/test', ['id' => $unreadable->id])->assertUnprocessable()->assertJsonPath('error.code', 'reconnect_required');
        $result = app(MailboxConnectionCheck::class)->run($this->request(), $unreadable->refresh(), MailAccounts::settingsOf($unreadable), null);
        $this->assertSame([false, 'reconnect_required'], [$result['ok'], $result['error']]);
        Http::assertNothingSent();
    }

    public function test_a_test_refreshes_once_stores_the_new_token_and_lists_the_folders(): void
    {
        $account = $this->microsoft(['enabled' => false]);
        $this->server->folders = ['INBOX', 'Archiv'];

        $this->postJson('/api/admin/mail-accounts/test', ['id' => $account->id])->assertOk()->assertExactJson(['data' => ['ok' => true, 'folders' => ['INBOX', 'Archiv']]]);

        $this->assertSame([true, self::ACCESS, 'faktury@contoso.test'], [$this->server->target?->oauth(), $this->server->target?->secret(), $this->server->target?->username]);
        $this->assertSame(self::ROTATED, self::stored($account));
        Http::assertSentCount(1);
        $audit = AuditEvent::query()->where('event', AuditEventType::MailboxTested->value)->sole();
        $this->assertSame(['mailbox_id' => $account->id, 'ok' => true, 'error' => null, 'address_class' => 'public'], $audit->context);
    }

    public function test_switching_on_a_connected_mailbox_refreshes_once_and_keeps_the_rotated_token(): void
    {
        $account = $this->microsoft(['enabled' => false]);

        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['enabled' => true])->assertOk()->assertJsonPath('data.enabled', true)->assertJsonPath('data.connection', 'connected');

        Http::assertSentCount(1);
        $this->assertSame([true, self::ROTATED], [$account->refresh()->enabled, self::stored($account)]);
        $this->assertSame(['connect', 'folders', 'status', 'close'], $this->server->methods());
    }

    public function test_a_test_whose_refresh_is_refused_drops_the_token_and_a_replaced_token_is_kept(): void
    {
        $account = $this->microsoft(['enabled' => false]);
        $this->answer = Http::response(['error' => 'invalid_grant', 'error_codes' => [700082]], 400);

        $this->postJson('/api/admin/mail-accounts/test', ['id' => $account->id])->assertOk()->assertJsonPath('data.ok', false)->assertJsonPath('data.error', 'reconnect_required')
            ->assertJsonPath('data.message', MailboxErrors::message('reconnect_required', null, MailAccount::AUTH_MICROSOFT));
        $this->assertNull(self::raw($account));

        $other = $this->microsoft(['enabled' => false]);
        $this->answer = function () use ($other): mixed {
            MailAccounts::rotateToken(MailAccount::query()->findOrFail($other->id), self::OTHER);

            return Http::response(['error' => 'invalid_grant', 'error_codes' => [70000]], 400);
        };
        $this->postJson('/api/admin/mail-accounts/test', ['id' => $other->id])->assertOk()->assertJsonPath('data.ok', false)->assertJsonPath('data.error', 'server_error');
        $this->assertSame(self::OTHER, self::stored($other), 'The token another process wrote meanwhile stays.');

        $this->assertSame([], $this->callsOf('connect'));
    }

    public function test_the_test_addresses_send_a_tenant_of_the_domain_test_to_loopback_and_in_production_nowhere(): void
    {
        config(['contexico.mail.ms_test' => ['authorize_url' => 'http://127.0.0.1:47101/authorize', 'token_url' => 'http://127.0.0.1:47101/token', 'imap' => '127.0.0.1:47102']]);
        $scenario = $this->microsoft(['ms_tenant' => 'scenario.test']);
        $real = $this->microsoft(['name' => 'Skutečná']);

        $this->fetchMail();

        $targets = array_map(fn (array $arguments): array => array_slice($arguments, 0, 4), $this->callsOf('connect'));
        $this->assertEqualsCanonicalizing([['127.0.0.1', 47102, 'none', true], ['outlook.office365.com', 993, 'ssl', false]], $targets);
        $this->assertEqualsCanonicalizing(['http://127.0.0.1:47101/token', 'https://login.microsoftonline.com/'.MailAccountFactory::TENANT.'/oauth2/v2.0/token'], Http::recorded()->map(fn (array $pair): string => $pair[0]->url())->all());

        $this->app['env'] = 'production';
        try {
            $this->server->calls = [];
            $this->fetchMail($scenario->id);
        } finally {
            $this->app['env'] = 'testing';
        }
        $this->assertSame([], $this->callsOf('connect'), 'In production a tenant of the domain test reaches no IMAP server, outlook.office365.com neither.');
        $this->assertCount(2, Http::recorded(), 'In production a tenant of the domain test signs in nowhere, login.microsoftonline.com neither.');
        $this->assertSame(['ms_sign_in_failed', self::ROTATED], [$scenario->refresh()->last_error, self::stored($scenario)], 'The stored sign-in stays.');
        $this->assertNotNull($real->refresh()->last_success_at);
    }

    public function test_a_tenant_of_the_domain_test_without_test_addresses_never_reaches_microsoft_in_a_run_a_test_or_when_switched_on(): void
    {
        Http::preventStrayRequests();
        config(['contexico.mail.ms_test' => ['authorize_url' => '', 'token_url' => 'https://login.microsoftonline.com/scenario.test/oauth2/v2.0/token', 'imap' => 'outlook.office365.com:993']]);
        $scenario = $this->microsoft(['ms_tenant' => 'scenario.test']);

        $this->fetchMail($scenario->id);
        $this->assertSame('ms_sign_in_failed', $scenario->refresh()->last_error);
        $this->postJson('/api/admin/mail-accounts/test', ['id' => $scenario->id])->assertOk()->assertJsonPath('data.ok', false)->assertJsonPath('data.error', 'ms_sign_in_failed');
        $scenario->forceFill(['enabled' => false])->save();
        $this->putJson("/api/admin/mail-accounts/{$scenario->id}", ['enabled' => true])->assertUnprocessable();

        Http::assertNothingSent();
        $this->assertSame([], $this->callsOf('connect'), 'No IMAP server, outlook.office365.com neither.');
        $this->assertSame([MailAccountFactory::REFRESH_TOKEN, false], [self::stored($scenario), $scenario->refresh()->enabled], 'The stored sign-in stays and the mailbox stays off.');
    }

    public function test_the_refresh_never_waits_past_the_deadline_of_the_connection_of_the_run(): void
    {
        config(['contexico.mail.run_seconds' => 1, 'contexico.mail.connect_timeout' => 4]);
        $this->microsoft();

        $this->fetchMail();

        $this->assertCount(1, $this->timeouts);
        $this->assertLessThanOrEqual(5.0, $this->timeouts[0], 'The time left of the run plus connect_timeout, below token_timeout.');
        $this->assertGreaterThan(4.0, $this->timeouts[0]);
    }

    public function test_the_refresh_never_waits_past_the_deadline_of_the_test(): void
    {
        config(['contexico.mail.test_total_seconds' => 1]);
        $account = $this->microsoft(['enabled' => false]);

        $this->postJson('/api/admin/mail-accounts/test', ['id' => $account->id])->assertOk()->assertJsonPath('data.ok', true);
        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['enabled' => true])->assertOk()->assertJsonPath('data.enabled', true);

        $this->assertCount(2, $this->timeouts, 'The test and switching on refresh once each.');
        foreach ($this->timeouts as $timeout) {
            $this->assertLessThanOrEqual(1.0, $timeout, 'The time left of the test, below token_timeout.');
            $this->assertGreaterThan(0.0, $timeout);
        }
    }

    public function test_a_password_mailbox_switched_to_microsoft_never_sends_its_password_anywhere(): void
    {
        $account = MailAccount::factory()->enabled()->create();

        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['auth' => 'microsoft', 'ms_client_id' => MailAccountFactory::CLIENT_ID, 'ms_tenant' => MailAccountFactory::TENANT])->assertOk()
            ->assertJsonPath('data.enabled', false)->assertJsonPath('data.connection', 'not_connected');
        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['enabled' => true])->assertUnprocessable()->assertJsonPath('error.code', 'reconnect_required');
        $this->postJson('/api/admin/mail-accounts/test', ['id' => $account->id])->assertUnprocessable()->assertJsonPath('error.code', 'reconnect_required');
        $account->refresh()->forceFill(['enabled' => true])->save();
        $this->fetchMail();
        $this->assertSame('reconnect_required', $account->refresh()->last_error);
        Http::assertNothingSent();
        $this->assertSame([], $this->callsOf('connect'));

        app(MailAccounts::class)->storeToken($this->request(), $account->id, MailAccounts::signInState($account), MailAccountFactory::REFRESH_TOKEN, 'jan@contoso.test');
        $this->fetchMail($account->id);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->data()['refresh_token'] === MailAccountFactory::REFRESH_TOKEN);
        foreach (Http::recorded() as [$request]) {
            $this->assertStringNotContainsString(MailAccountFactory::SECRET, $request->body());
        }
        $this->assertSame([true, self::ACCESS], [$this->server->target?->oauth(), $this->server->target?->secret()]);
    }

    public function test_a_microsoft_mailbox_switched_to_a_password_never_gives_its_token_to_imap(): void
    {
        $account = $this->microsoft(['enabled' => false]);
        $password = ['auth' => 'password', 'host' => 'imap.example.test', 'encryption' => 'ssl', 'username' => 'faktury@example.test'];
        $this->mailDns = ['imap.example.test' => ['93.184.216.34']];

        $this->postJson('/api/admin/mail-accounts/test', ['id' => $account->id, ...$password])->assertUnprocessable()->assertJsonPath('error.code', 'secret_required');
        $this->putJson("/api/admin/mail-accounts/{$account->id}", [...$password, 'enabled' => true])->assertUnprocessable()->assertJsonPath('error.code', 'secret_required');
        $this->assertSame([], $this->callsOf('connect'));

        $this->putJson("/api/admin/mail-accounts/{$account->id}", [...$password, 'secret' => 'Nove-heslo-1', 'enabled' => true])->assertOk()->assertJsonPath('data.enabled', false);
        $this->assertNull($account->refresh()->ms_account);
        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['enabled' => true])->assertOk()->assertJsonPath('data.enabled', true);
        $this->assertSame([false, 'Nove-heslo-1', 'imap.example.test'], [$this->server->target?->oauth(), $this->server->target?->secret(), $this->server->target?->host]);

        $this->server->calls = [];
        $this->fetchMail($account->id);
        $this->assertSame([false, 'Nove-heslo-1'], [$this->server->target?->oauth(), $this->server->target?->secret()]);
        $this->assertSame('Nove-heslo-1', $account->refresh()->plainSecret());
        Http::assertNothingSent();
    }

    private function request(): HttpRequest
    {
        $request = HttpRequest::create('/api/admin/mail-accounts/test', 'POST');
        $request->setUserResolver(fn () => $this->admin);

        return $request;
    }
}
