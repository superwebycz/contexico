<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\MailImport\MailboxConnectionCheck;
use App\MailImport\MailboxErrors;
use App\MailImport\MicrosoftConnection;
use App\MailImport\MicrosoftSignIn;
use App\Models\AuditEvent;
use App\Models\MailAccount;
use App\Models\User;
use Closure;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\BuildsMailImport;
use Tests\Fakes\FakeMailboxClient;
use Tests\TestCase;

class MicrosoftConnectFlowTest extends TestCase
{
    use BuildsMailImport, RefreshDatabase;

    private const CLIENT = '3c9e1f7a-2b4d-4e6f-8a1c-5d7e9f0b2c4e';

    private const TENANT = 'e8d6c4b2-a0f1-4e3d-9c5b-7a6f8e0d1c2b';

    private const APP = 'http://localhost';

    private const CODE = 'Flow-code-M33-B1-0001';

    private const ACCESS = 'Flow-access-M33-B1-exchange';

    private const REFRESH = 'Flow-refresh-M33-B1-exchange';

    private const TEST_ACCESS = 'Flow-access-M33-B1-test';

    private const ROTATED = 'Flow-refresh-M33-B1-rotated';

    private User $admin;

    private FakeMailboxClient $server;

    /**
     * @var list<Closure(): mixed>
     */
    private array $answers = [];

    /**
     * @var list<array{url: string, data: array<string, mixed>, timeout: float}>
     */
    private array $sent = [];

    /**
     * @var list<string>
     */
    private array $seen = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['contexico.users.secrets_per_minute' => 1000, 'app.url' => self::APP, 'sanctum.stateful' => ['localhost']]);
        $this->server = $this->fakeMailbox();
        $this->admin = User::factory()->admin()->create();
        $this->actingAs($this->admin, 'web');
        Http::fake(function (Request $request, array $options): mixed {
            $this->sent[] = ['url' => $request->url(), 'data' => $request->data(), 'timeout' => (float) $options['timeout']];
            $answer = array_shift($this->answers);
            $this->assertNotNull($answer, 'Every request to Microsoft is expected: '.$request->url());

            return $answer();
        });
        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            $this->seen[] = 'log: '.$event->message.json_encode($event->context);
        });
        Event::listen(KeyWritten::class, function (KeyWritten $event): void {
            $this->seen[] = 'cache: '.$event->key.serialize($event->value);
        });
    }

    protected function tearDown(): void
    {
        $this->assertSame([], $this->answers, 'Every prepared answer of Microsoft was asked for.');
        $secrets = [self::CODE, self::ACCESS, self::REFRESH, self::TEST_ACCESS, self::ROTATED];
        foreach ([...$this->seen, ...AuditEvent::query()->pluck('context')->map(fn (mixed $context): string => (string) json_encode($context))->all()] as $line) {
            foreach ($secrets as $secret) {
                $this->assertStringNotContainsString($secret, $line);
            }
        }

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function mailbox(array $attributes = []): MailAccount
    {
        return MailAccount::factory()->microsoft()->withoutSecret()->create([...['name' => 'Faktury M365', 'ms_client_id' => self::CLIENT, 'ms_tenant' => self::TENANT, 'ms_account' => null, 'ms_connected_at' => null, 'username' => ''], ...$attributes]);
    }

    /**
     * @return TestResponse<Response>
     */
    private function start(MailAccount $account): TestResponse
    {
        return $this->withHeaders(['Referer' => self::APP.'/inbox/import'])->postJson(self::APP."/api/admin/mail-accounts/{$account->id}/microsoft/start");
    }

    /**
     * @param  array<string, mixed>  $body
     * @return TestResponse<Response>
     */
    private function complete(array $body): TestResponse
    {
        return $this->withHeaders(['Referer' => self::APP.'/inbox/import/microsoft'])->postJson(self::APP.'/api/admin/mail-accounts/microsoft/complete', $body);
    }

    /**
     * @return array<int|string, string>
     */
    private static function queryOf(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return array_map(fn (mixed $value): string => is_string($value) ? $value : '', $query);
    }

    private function startedState(MailAccount $account): string
    {
        return self::queryOf((string) $this->start($account)->assertOk()->json('data.url'))['state'] ?? '';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function pending(): ?array
    {
        $pending = $this->app['session']->get(MicrosoftConnection::PENDING);

        return is_array($pending) ? $pending : null;
    }

    private static function idToken(string $account = 'jan@contoso.test'): string
    {
        $claims = ['aud' => self::CLIENT, 'exp' => time() + 3600, 'tid' => self::TENANT, 'preferred_username' => $account];

        return 'eyJhbGciOiJSUzI1NiJ9.'.rtrim(strtr(base64_encode((string) json_encode($claims)), '+/', '-_'), '=').'.c2lnbmF0dXJl';
    }

    private function grantsSignIn(?Closure $during = null): void
    {
        $this->answers[] = function () use ($during): mixed {
            if ($during !== null) {
                $during();
            }

            return Http::response(['token_type' => 'Bearer', 'expires_in' => 3600, 'access_token' => self::ACCESS, 'refresh_token' => self::REFRESH, 'id_token' => self::idToken()]);
        };
    }

    private function grantsRefresh(): void
    {
        $this->answers[] = fn (): mixed => Http::response(['token_type' => 'Bearer', 'expires_in' => 3600, 'access_token' => self::TEST_ACCESS, 'refresh_token' => self::ROTATED]);
    }

    private static function stored(MailAccount $account): ?string
    {
        $raw = DB::table('mail_accounts')->where('id', $account->id)->value('secret');

        return is_string($raw) ? (string) MailAccount::currentEncrypter()->decrypt($raw, false) : null;
    }

    /**
     * @return array<int, array{event: string, context: array<string, mixed>}>
     */
    private static function audit(): array
    {
        return AuditEvent::query()->orderBy('id')->get(['event', 'context'])->map(fn (AuditEvent $event): array => ['event' => (string) $event->event, 'context' => $event->context])->values()->all();
    }

    public function test_start_answers_only_the_sign_in_address_of_the_tenant_with_pkce_s256_and_keeps_the_rest_in_the_session(): void
    {
        $account = $this->mailbox();

        $response = $this->start($account)->assertOk();

        $this->assertSame(['data'], array_keys((array) $response->json()));
        $this->assertSame(['url'], array_keys((array) $response->json('data')));
        $url = (string) $response->json('data.url');
        $this->assertStringStartsWith('https://login.microsoftonline.com/'.self::TENANT.'/oauth2/v2.0/authorize?', $url);
        $query = self::queryOf($url);
        $pending = $this->pending();
        $this->assertNotNull($pending);
        $this->assertSame(['client_id' => self::CLIENT, 'response_type' => 'code', 'redirect_uri' => self::APP.'/inbox/import/microsoft', 'response_mode' => 'query', 'scope' => MicrosoftSignIn::SCOPE,
            'state' => $pending['state'], 'code_challenge' => MicrosoftSignIn::challenge((string) $pending['verifier']), 'code_challenge_method' => 'S256', 'prompt' => 'select_account'], $query);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', (string) $pending['state'], '32 random bytes in base64url.');
        $this->assertSame(['mailbox_id', 'user_id', 'ms_client_id', 'ms_tenant', 'username', 'state', 'verifier', 'redirect_uri', 'started_at'], array_keys($pending));
        $this->assertSame([$account->id, $this->admin->id, self::CLIENT, self::TENANT, '', self::APP.'/inbox/import/microsoft'], [$pending['mailbox_id'], $pending['user_id'], $pending['ms_client_id'], $pending['ms_tenant'], $pending['username'], $pending['redirect_uri']]);
        $this->assertEqualsWithDelta(now()->getTimestamp(), $pending['started_at'], 2);
        $this->assertStringNotContainsString((string) $pending['verifier'], (string) $response->getContent(), 'The verifier stays in the session.');
        $this->assertSame([], $this->sent, 'The start asks Microsoft nothing.');
        $this->assertSame([], self::audit(), 'Only the completion is audited.');
    }

    public function test_start_of_a_directory_of_the_domain_test_goes_to_the_test_sign_in_address(): void
    {
        config(['contexico.mail.ms_test.authorize_url' => 'http://127.0.0.1:9911/authorize', 'contexico.mail.ms_test.token_url' => 'http://127.0.0.1:9911/token', 'contexico.mail.ms_test.imap' => '127.0.0.1:9912']);

        $test = (string) $this->start($this->mailbox(['ms_tenant' => 'scenario.test']))->assertOk()->json('data.url');
        $real = (string) $this->start($this->mailbox(['ms_tenant' => 'contoso.onmicrosoft.com']))->assertOk()->json('data.url');

        $this->assertStringStartsWith('http://127.0.0.1:9911/authorize?client_id='.self::CLIENT.'&', $test);
        $this->assertStringStartsWith('https://login.microsoftonline.com/contoso.onmicrosoft.com/oauth2/v2.0/authorize?', $real);
        $this->assertSame(self::APP.'/inbox/import/microsoft', self::queryOf($test)['redirect_uri'] ?? null);
    }

    public function test_a_directory_of_the_domain_test_without_test_addresses_is_never_sent_to_microsoft_at_the_start_or_the_return(): void
    {
        Http::preventStrayRequests();
        $account = $this->mailbox(['ms_tenant' => 'scenario.test']);

        $this->start($account)->assertUnprocessable()->assertJsonPath('error.code', 'ms_sign_in_failed')->assertJsonMissingPath('data');
        $this->assertNull($this->pending(), 'A refused start keeps no sign-in.');

        config(['contexico.mail.ms_test.authorize_url' => 'http://127.0.0.1:9911/authorize', 'contexico.mail.ms_test.token_url' => 'http://127.0.0.1:9911/token', 'contexico.mail.ms_test.imap' => '127.0.0.1:9912']);
        $state = $this->startedState($account);
        config(['contexico.mail.ms_test.token_url' => 'https://login.microsoftonline.com/scenario.test/oauth2/v2.0/token']);
        $this->complete(['code' => self::CODE, 'state' => $state])->assertOk()->assertJsonPath('data.ok', false)->assertJsonPath('data.error', 'ms_sign_in_failed');

        $this->assertSame([], $this->sent, 'Nothing goes to Microsoft, nor anywhere else.');
        $this->assertSame([null, false], [$account->refresh()->plainSecret(), $account->enabled]);
        $this->assertSame([], $this->server->calls);
    }

    public function test_start_refuses_another_sign_in_a_deleted_mailbox_an_address_without_https_and_another_address_of_contexico(): void
    {
        $this->start(MailAccount::factory()->create())->assertStatus(409)->assertJsonPath('error.code', 'mailbox_changed');
        $deleted = $this->mailbox();
        $deleted->delete();
        $this->start($deleted)->assertNotFound();
        $account = $this->mailbox();

        config(['app.url' => 'http://dms.contoso.test']);
        $this->start($account)->assertStatus(422)->assertJsonPath('error.code', 'ms_https_required')
            ->assertJsonPath('message', MailboxErrors::message('ms_https_required', null, MailAccount::AUTH_MICROSOFT));

        config(['app.url' => 'https://dms.contoso.test']);
        $this->start($account)->assertStatus(422)->assertJsonPath('error.code', 'ms_wrong_origin')->assertJsonPath('error.app_origin', 'https://dms.contoso.test');
        config(['app.url' => 'http://127.0.0.1']);
        $this->start($account)->assertStatus(422)->assertJsonPath('error.code', 'ms_wrong_origin')->assertJsonPath('error.app_origin', 'http://127.0.0.1');
        config(['app.url' => 'http://localhost:8000']);
        $this->start($account)->assertStatus(422)->assertJsonPath('error.code', 'ms_wrong_origin');

        config(['app.url' => self::APP.'/']);
        Sanctum::actingAs($this->admin);
        $this->withHeaders(['Referer' => ''])->postJson(self::APP."/api/admin/mail-accounts/{$account->id}/microsoft/start")->assertStatus(422)->assertJsonPath('error.code', 'ms_wrong_origin');

        $this->assertNull($this->pending(), 'A refused start keeps nothing.');
        $this->assertSame([], $this->sent);
    }

    public function test_a_return_stores_the_token_tests_the_connection_and_switches_a_new_mailbox_on(): void
    {
        $account = $this->mailbox();
        $state = $this->startedState($account);
        $verifier = (string) ($this->pending()['verifier'] ?? '');
        $this->grantsSignIn();
        $this->grantsRefresh();

        $response = $this->complete(['state' => $state, 'code' => self::CODE])->assertOk()
            ->assertJsonPath('data.ok', true)->assertJsonPath('data.error', null)->assertJsonPath('data.message', null)->assertJsonPath('data.aadsts', null)
            ->assertJsonPath('data.mailbox.id', $account->id)->assertJsonPath('data.mailbox.enabled', true)->assertJsonPath('data.mailbox.ms_account', 'jan@contoso.test')
            ->assertJsonPath('data.mailbox.username', 'jan@contoso.test')->assertJsonPath('data.mailbox.connection', 'connected')
            ->assertJsonPath('data.test', ['ok' => true, 'error' => null, 'message' => null]);

        $this->assertSame(['ok', 'error', 'message', 'aadsts', 'mailbox', 'test'], array_keys((array) $response->json('data')));
        foreach ([self::CODE, self::ACCESS, self::REFRESH, self::TEST_ACCESS, self::ROTATED, $verifier, $state] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $response->getContent());
        }
        $this->assertNull($this->pending(), 'The pending sign-in is taken once.');
        $token = 'https://login.microsoftonline.com/'.self::TENANT.'/oauth2/v2.0/token';
        $this->assertSame([$token, $token], array_column($this->sent, 'url'));
        $this->assertSame(['client_id' => self::CLIENT, 'grant_type' => 'authorization_code', 'code' => self::CODE, 'redirect_uri' => self::APP.'/inbox/import/microsoft', 'code_verifier' => $verifier, 'scope' => MicrosoftSignIn::SCOPE], $this->sent[0]['data']);
        $this->assertSame(['client_id' => self::CLIENT, 'grant_type' => 'refresh_token', 'refresh_token' => self::REFRESH, 'scope' => MicrosoftSignIn::SCOPE], $this->sent[1]['data'], 'The test refreshes the stored token once (H8).');

        $fresh = $account->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame([true, 'jan@contoso.test', 'jan@contoso.test', null], [$fresh->enabled, $fresh->ms_account, $fresh->username, $fresh->last_error]);
        $this->assertSame(self::ROTATED, self::stored($fresh), 'The token of the test rotation is stored.');
        $this->assertStringNotContainsString(self::ROTATED, (string) $fresh->getRawOriginal('secret'), 'Stored encrypted.');
        $target = $this->server->target;
        $this->assertNotNull($target);
        $this->assertSame(['outlook.office365.com', 'jan@contoso.test', true, self::TEST_ACCESS], [$target->host, $target->username, $target->oauth(), $target->secret()]);
        $this->assertSame([
            ['event' => AuditEventType::MailboxConnected->value, 'context' => ['mailbox_id' => $account->id, 'ok' => true, 'error' => null]],
            ['event' => AuditEventType::MailboxTested->value, 'context' => ['mailbox_id' => $account->id, 'ok' => true, 'error' => null, 'address_class' => 'public']],
            ['event' => AuditEventType::MailboxUpdated->value, 'context' => ['mailbox_id' => $account->id, 'fields' => ['enabled'], 'secret' => null]],
        ], self::audit());
    }

    public function test_a_switched_on_mailbox_stays_on_and_a_failed_test_leaves_a_new_one_connected_but_switched_off(): void
    {
        $lost = $this->mailbox(['enabled' => true, 'ms_account' => 'jan@contoso.test', 'username' => 'jan@contoso.test', 'ms_connected_at' => now()->subDays(3), 'last_error' => 'reconnect_required', 'last_error_at' => now()]);
        $state = $this->startedState($lost);
        $this->grantsSignIn();
        $this->grantsRefresh();
        $this->complete(['state' => $state, 'code' => self::CODE])->assertOk()->assertJsonPath('data.ok', true)->assertJsonPath('data.mailbox.enabled', true)->assertJsonPath('data.test.ok', true);
        $this->assertSame([true, null], [$lost->fresh()?->enabled, $lost->fresh()?->last_error]);
        $this->assertSame(0, AuditEvent::query()->where('event', AuditEventType::MailboxUpdated->value)->count(), 'Nothing to switch on.');

        $this->server->errors['connect'] = 'ms_access_denied';
        $shared = $this->mailbox(['name' => 'Sdílená', 'username' => 'faktury@contoso.test']);
        $state = $this->startedState($shared);
        $this->grantsSignIn();
        $this->grantsRefresh();
        $this->complete(['state' => $state, 'code' => self::CODE])->assertOk()->assertJsonPath('data.ok', true)->assertJsonPath('data.mailbox.enabled', false)
            ->assertJsonPath('data.mailbox.connection', 'connected')->assertJsonPath('data.mailbox.username', 'faktury@contoso.test')->assertJsonPath('data.mailbox.ms_account', 'jan@contoso.test')
            ->assertJsonPath('data.test', ['ok' => false, 'error' => 'ms_access_denied', 'message' => MailboxErrors::message('ms_access_denied', null, MailAccount::AUTH_MICROSOFT)]);
        $fresh = $shared->fresh();
        $this->assertSame([false, MailAccount::CONNECTION_CONNECTED, self::ROTATED], [$fresh?->enabled, $fresh?->connectionState(), $fresh === null ? null : self::stored($fresh)]);
        $this->assertSame(0, AuditEvent::query()->where('event', AuditEventType::MailboxUpdated->value)->count());
        $this->assertSame(['ok' => false, 'error' => 'ms_access_denied'], array_intersect_key((array) AuditEvent::query()->where('event', AuditEventType::MailboxTested->value)->latest('id')->firstOrFail()->context, ['ok' => true, 'error' => true]));
    }

    public function test_a_completion_out_of_time_or_beside_a_running_test_leaves_the_mailbox_connected_and_switched_off(): void
    {
        config(['contexico.mail.test_total_seconds' => 0]);
        $account = $this->mailbox();
        $state = $this->startedState($account);
        $this->grantsSignIn();
        $this->complete(['state' => $state, 'code' => self::CODE])->assertOk()->assertJsonPath('data.ok', true)->assertJsonPath('data.mailbox.enabled', false)
            ->assertJsonPath('data.test.ok', false)->assertJsonPath('data.test.error', 'timeout');
        $this->assertSame([false, MailAccount::CONNECTION_CONNECTED, self::REFRESH], [$account->fresh()?->enabled, $account->fresh()?->connectionState(), self::stored($account)]);
        $this->assertSame([], array_values(array_filter(array_column($this->server->calls, 'method'), fn (string $method): bool => $method !== 'close')), 'No time is left for the mail server.');

        config(['contexico.mail.test_total_seconds' => 20]);
        $other = $this->mailbox(['name' => 'Druhá']);
        $state = $this->startedState($other);
        $this->grantsSignIn();
        $lock = Cache::lock(MailboxConnectionCheck::LOCK.$this->admin->id, 20);
        $this->assertTrue($lock->get());
        $this->complete(['state' => $state, 'code' => self::CODE])->assertOk()->assertJsonPath('data.ok', true)->assertJsonPath('data.mailbox.enabled', false)
            ->assertJsonPath('data.test', ['ok' => false, 'error' => 'test_running', 'message' => __('dms.inbox.import.mailboxes.test_running')]);
        $lock->release();
        $this->assertSame([false, self::REFRESH], [$other->fresh()?->enabled, self::stored($other)]);
    }

    public function test_the_completion_shares_one_deadline_of_thirty_seconds_with_the_exchange_and_the_test(): void
    {
        config(['contexico.mail.token_timeout' => 100, 'contexico.mail.test_total_seconds' => 100]);
        $account = $this->mailbox();
        $state = $this->startedState($account);
        $this->grantsSignIn();
        $this->grantsRefresh();

        $this->complete(['state' => $state, 'code' => self::CODE])->assertOk()->assertJsonPath('data.test.ok', true);

        $this->assertCount(2, $this->sent);
        foreach ($this->sent as $request) {
            $this->assertLessThanOrEqual(MicrosoftConnection::COMPLETE_SECONDS, $request['timeout']);
            $this->assertGreaterThan(MicrosoftConnection::COMPLETE_SECONDS - 5, $request['timeout']);
        }
        $connect = $this->server->calls[0]['arguments'] ?? [];
        $this->assertLessThanOrEqual(microtime(true) + MicrosoftConnection::COMPLETE_SECONDS, (float) ($connect[5] ?? INF), 'The mail server gets the same deadline.');
    }

    public function test_the_same_return_twice_and_a_foreign_state_are_refused_without_a_request_or_a_write(): void
    {
        $account = $this->mailbox();
        $state = $this->startedState($account);

        $this->complete(['state' => $state.'x', 'code' => self::CODE])->assertOk()->assertExactJson(['data' => ['ok' => false, 'error' => 'ms_state_invalid',
            'message' => MailboxErrors::message('ms_state_invalid', null, MailAccount::AUTH_MICROSOFT), 'aadsts' => null, 'mailbox' => null, 'test' => null]]);
        $this->assertNull($this->pending(), 'A foreign state takes the pending sign-in too.');
        $this->complete(['state' => $state, 'code' => self::CODE])->assertOk()->assertJsonPath('data.error', 'ms_state_invalid');

        $second = $this->startedState($account);
        $this->grantsSignIn();
        $this->grantsRefresh();
        $this->complete(['state' => $second, 'code' => self::CODE])->assertOk()->assertJsonPath('data.ok', true);
        $this->complete(['state' => $second, 'code' => self::CODE])->assertOk()->assertJsonPath('data.ok', false)->assertJsonPath('data.error', 'ms_state_invalid');
        $this->complete(['code' => self::CODE])->assertOk()->assertJsonPath('data.error', 'ms_state_invalid');

        $this->assertCount(2, $this->sent, 'Only the one valid return asked Microsoft.');
        $this->assertSame(self::ROTATED, self::stored($account));
        $this->assertSame([
            ['mailbox_id' => $account->id, 'ok' => false, 'error' => 'ms_state_invalid'],
            ['mailbox_id' => null, 'ok' => false, 'error' => 'ms_state_invalid'],
            ['mailbox_id' => $account->id, 'ok' => true, 'error' => null],
            ['mailbox_id' => null, 'ok' => false, 'error' => 'ms_state_invalid'],
            ['mailbox_id' => null, 'ok' => false, 'error' => 'ms_state_invalid'],
        ], AuditEvent::query()->where('event', AuditEventType::MailboxConnected->value)->orderBy('id')->pluck('context')->all());
    }

    public function test_a_new_start_replaces_the_pending_sign_in(): void
    {
        $first = $this->mailbox();
        $second = $this->mailbox(['name' => 'Druhá']);
        $old = $this->startedState($first);
        $new = $this->startedState($second);

        $this->assertSame([$second->id, $new], [$this->pending()['mailbox_id'] ?? null, $this->pending()['state'] ?? null]);
        $this->complete(['state' => $old, 'code' => self::CODE])->assertOk()->assertJsonPath('data.error', 'ms_state_invalid');
        $this->assertSame([], $this->sent);
        $this->assertSame([null, null], [$first->fresh()?->getRawOriginal('secret'), $second->fresh()?->getRawOriginal('secret')]);
    }

    public function test_the_return_belongs_to_the_administrator_who_started_it(): void
    {
        $account = $this->mailbox();
        $state = $this->startedState($account);
        $this->app['auth']->forgetGuards();
        $this->actingAs(User::factory()->admin()->create(), 'web');

        $this->complete(['state' => $state, 'code' => self::CODE])->assertOk()->assertJsonPath('data.error', 'ms_state_invalid')->assertJsonPath('data.mailbox', null);

        $this->assertSame([], $this->sent);
        $this->assertNull($account->fresh()?->getRawOriginal('secret'));
        $this->assertSame(['mailbox_id' => null, 'ok' => false, 'error' => 'ms_state_invalid'], AuditEvent::query()->where('event', AuditEventType::MailboxConnected->value)->sole()->context, 'The mailbox of another administrator is not named.');
    }

    public function test_a_pending_sign_in_lasts_ten_minutes(): void
    {
        $account = $this->mailbox();
        $state = $this->startedState($account);
        $this->travel(MicrosoftConnection::PENDING_SECONDS + 1)->seconds();

        $this->complete(['state' => $state, 'code' => self::CODE])->assertOk()->assertJsonPath('data.error', 'ms_state_invalid');
        $this->assertSame([], $this->sent);

        $this->travelBack();
        $state = $this->startedState($account);
        $this->travel(MicrosoftConnection::PENDING_SECONDS - 5)->seconds();
        $this->grantsSignIn();
        $this->grantsRefresh();
        $this->complete(['state' => $state, 'code' => self::CODE])->assertOk()->assertJsonPath('data.ok', true);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function changes(): array
    {
        return [
            'another application' => [['ms_client_id' => '6f5e4d3c-2b1a-4c9d-8e7f-0a1b2c3d4e5f'], 'mailbox_changed'],
            'another directory' => [['ms_tenant' => 'contoso.onmicrosoft.com'], 'mailbox_changed'],
            'another address of the mailbox' => [['username' => 'faktury@contoso.test'], 'mailbox_changed'],
            'a password instead' => [['auth' => MailAccount::AUTH_PASSWORD, 'ms_client_id' => null, 'ms_tenant' => null], 'mailbox_changed'],
            'deleted' => [['deleted_at' => '2026-12-05 10:00:00'], 'mailbox_gone'],
        ];
    }

    /**
     * @param  array<string, mixed>  $change
     */
    #[DataProvider('changes')]
    public function test_a_mailbox_changed_between_the_start_and_the_return_gets_no_token(array $change, string $error): void
    {
        $account = $this->mailbox();
        $state = $this->startedState($account);
        DB::table('mail_accounts')->where('id', $account->id)->update($change);

        $this->complete(['state' => $state, 'code' => self::CODE])->assertOk()->assertJsonPath('data.ok', false)->assertJsonPath('data.error', $error)
            ->assertJsonPath('data.message', __('dms.inbox.import.mailboxes.'.$error));

        $this->assertSame([], $this->sent, 'Nothing is exchanged for a changed mailbox.');
        $this->assertNull(DB::table('mail_accounts')->where('id', $account->id)->value('secret'));
        $this->assertSame(['mailbox_id' => $account->id, 'ok' => false, 'error' => 'ms_state_invalid'], AuditEvent::query()->where('event', AuditEventType::MailboxConnected->value)->sole()->context);
    }

    public function test_a_mailbox_changed_while_the_code_is_exchanged_gets_no_token(): void
    {
        $account = $this->mailbox();
        $state = $this->startedState($account);
        $this->grantsSignIn(fn () => DB::table('mail_accounts')->where('id', $account->id)->update(['ms_tenant' => 'contoso.onmicrosoft.com']));

        $this->complete(['state' => $state, 'code' => self::CODE])->assertOk()->assertJsonPath('data.ok', false)->assertJsonPath('data.error', 'mailbox_changed')
            ->assertJsonPath('data.mailbox.id', $account->id)->assertJsonPath('data.mailbox.ms_tenant', 'contoso.onmicrosoft.com');

        $this->assertNull(DB::table('mail_accounts')->where('id', $account->id)->value('secret'));
        $this->assertSame([false, null], [$account->fresh()?->enabled, $account->fresh()?->ms_account]);
    }

    public function test_a_mailbox_deleted_while_the_code_is_exchanged_is_gone_without_its_row_and_gets_no_token(): void
    {
        $account = $this->mailbox();
        $state = $this->startedState($account);
        $this->grantsSignIn(fn () => DB::table('mail_accounts')->where('id', $account->id)->update(['deleted_at' => '2026-12-05 10:00:00']));

        $this->complete(['state' => $state, 'code' => self::CODE])->assertOk()->assertExactJson(['data' => ['ok' => false, 'error' => 'mailbox_gone',
            'message' => __('dms.inbox.import.mailboxes.mailbox_gone'), 'aadsts' => null, 'mailbox' => null, 'test' => null]]);

        $this->assertCount(1, $this->sent, 'Only the exchange of the code.');
        $this->assertNull(DB::table('mail_accounts')->where('id', $account->id)->value('secret'));
        $this->assertSame(['mailbox_id' => $account->id, 'ok' => false, 'error' => 'ms_state_invalid'], AuditEvent::query()->where('event', AuditEventType::MailboxConnected->value)->sole()->context);
    }

    /**
     * @return array<string, array{0: string, 1: int|string|null, 2: string, 3: int|null}>
     */
    public static function returnedErrors(): array
    {
        return [
            'cancel on the consent screen (H10)' => ['consent_required', 65004, 'ms_cancelled', 65004],
            'access denied' => ['access_denied', null, 'ms_cancelled', null],
            'consent of the administrator missing' => ['consent_required', 65001, 'ms_consent_required', 65001],
            'consent missing as access denied' => ['access_denied', 65001, 'ms_consent_required', 65001],
            'consent of the organisation missing' => ['invalid_request', 90094, 'ms_consent_required', 90094],
            'consent without a code' => ['consent_required', null, 'ms_consent_required', null],
            'redirect address' => ['invalid_request', 50011, 'ms_redirect_mismatch', 50011],
            'application not found' => ['unauthorized_client', 700016, 'ms_app_not_found', 700016],
            'wrong platform' => ['invalid_request', '7000218', 'ms_wrong_platform', 7000218],
            'unknown code' => ['server_error', 12345, 'ms_sign_in_failed', 12345],
            'temporarily unavailable' => ['temporarily_unavailable', null, 'server_error', null],
            'invalid grant' => ['invalid_grant', null, 'ms_sign_in_failed', null],
            'not an error code' => ['Not an error!', 65004, 'ms_sign_in_failed', 65004],
            'not a number' => ['access_denied', 'AADSTS65004', 'ms_cancelled', null],
            'a negative number' => ['invalid_request', -50011, 'ms_sign_in_failed', null],
        ];
    }

    #[DataProvider('returnedErrors')]
    public function test_a_return_with_an_error_gets_its_own_code_and_the_number_of_microsoft_only(string $error, int|string|null $aadsts, string $code, ?int $number): void
    {
        $account = $this->mailbox();
        $state = $this->startedState($account);

        $response = $this->complete(['state' => $state, 'error' => $error, 'aadsts' => $aadsts, 'error_description' => 'AADSTS'.$aadsts.': The text of Microsoft '.self::CODE])->assertOk();

        $response->assertExactJson(['data' => ['ok' => false, 'error' => $code, 'message' => MailboxErrors::message($code, null, MailAccount::AUTH_MICROSOFT), 'aadsts' => $number,
            'mailbox' => $response->json('data.mailbox'), 'test' => null]]);
        $response->assertJsonPath('data.mailbox.id', $account->id)->assertJsonPath('data.mailbox.connection', 'not_connected');
        $this->assertStringNotContainsString('The text of Microsoft', (string) $response->getContent());
        $this->assertSame([], $this->sent);
        $this->assertNull($this->pending());
        $this->assertSame(['mailbox_id' => $account->id, 'ok' => false, 'error' => $code], AuditEvent::query()->where('event', AuditEventType::MailboxConnected->value)->sole()->context);
    }

    public function test_a_return_with_an_error_but_a_foreign_state_is_refused_as_stale(): void
    {
        $account = $this->mailbox();
        $this->startedState($account);

        $this->complete(['state' => 'forged-state', 'error' => 'access_denied'])->assertOk()->assertJsonPath('data.error', 'ms_state_invalid');
        $this->complete(['error' => 'consent_required', 'aadsts' => 65004])->assertOk()->assertJsonPath('data.error', 'ms_state_invalid');
    }

    public function test_a_failed_exchange_or_a_return_without_a_code_is_refused_with_its_code_and_stores_nothing(): void
    {
        $account = $this->mailbox();
        $state = $this->startedState($account);
        $this->answers[] = fn (): mixed => Http::response(['error' => 'invalid_grant', 'error_description' => 'AADSTS70008: expired '.self::CODE, 'error_codes' => [70008]], 400);
        $this->complete(['state' => $state, 'code' => self::CODE])->assertOk()->assertJsonPath('data.ok', false)->assertJsonPath('data.error', 'ms_sign_in_failed')
            ->assertJsonPath('data.mailbox.id', $account->id);

        $state = $this->startedState($account);
        $this->complete(['state' => $state])->assertOk()->assertJsonPath('data.error', 'ms_sign_in_failed');
        $state = $this->startedState($account);
        $this->complete(['state' => $state, 'code' => str_repeat('a', MicrosoftConnection::CODE_MAX_LENGTH + 1)])->assertOk()->assertJsonPath('data.error', 'ms_sign_in_failed');

        $this->assertCount(1, $this->sent);
        $this->assertNull(DB::table('mail_accounts')->where('id', $account->id)->value('secret'));
        $this->assertSame(3, AuditEvent::query()->where('event', AuditEventType::MailboxConnected->value)->whereJsonContains('context->error', 'ms_sign_in_failed')->count());
    }

    public function test_only_a_signed_in_administrator_starts_and_completes(): void
    {
        $account = $this->mailbox();
        $this->actingAs(User::factory()->create(), 'web');
        $this->start($account)->assertForbidden();
        $this->complete(['state' => 'x', 'code' => self::CODE])->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Referer' => self::APP.'/inbox/import'])->postJson(self::APP."/api/admin/mail-accounts/{$account->id}/microsoft/start")->assertUnauthorized();
        $this->withHeaders(['Referer' => self::APP.'/inbox/import/microsoft'])->postJson(self::APP.'/api/admin/mail-accounts/microsoft/complete', ['state' => 'x', 'code' => self::CODE])->assertUnauthorized();
        $this->assertNull($this->pending());
        $this->assertSame([], $this->sent);
    }

    public function test_start_and_complete_share_the_strict_limit_of_secrets(): void
    {
        config(['contexico.users.secrets_per_minute' => 3]);
        $account = $this->mailbox();

        $this->start($account)->assertOk();
        $this->start($account)->assertOk();
        $this->complete(['state' => 'x', 'code' => self::CODE])->assertOk();
        $this->start($account)->assertTooManyRequests();
        $this->complete(['state' => 'x', 'code' => self::CODE])->assertTooManyRequests();
    }
}
