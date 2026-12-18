<?php

namespace Tests\Feature;

use App\MailImport\MailAccounts;
use App\MailImport\MailboxChanged;
use App\MailImport\MailboxException;
use App\MailImport\MicrosoftSignIn;
use App\Models\MailAccount;
use App\Models\User;
use Closure;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsMailFetch;
use Tests\TestCase;
use Throwable;

/**
 * Milestone 33, part A (T3, P-21, P-35): the whole way of a token — the exchange of the code, its storage, the
 * switching on, a run and a test that rotate it, the refusal invalid_grant and answers of Microsoft that repeat it —
 * leaves neither the refresh token nor an access token in the log, the cache, the session, a queue, the database
 * (the audit included), an answer of the API, a page, the output of a command, the message of an exception or
 * last_error. Microsoft is only Http::fake and the mail server only the scripted fake.
 */
class MicrosoftSignInLeakTest extends TestCase
{
    use BuildsMailFetch, RefreshDatabase;

    private const CLIENT = '5b7c9d1e-2f3a-4b5c-8d6e-7f8091a2b3c4';

    private const TENANT = 'c4d5e6f7-0819-4a2b-9c3d-4e5f60718293';

    private const CODE = 'Leak-code-M33-0001';

    private const ACCESS = ['Leak-access-M33-exchange', 'Leak-access-M33-switch-on', 'Leak-access-M33-run', 'Leak-access-M33-test', 'Leak-access-M33-refused'];

    private const REFRESH = ['Leak-refresh-M33-exchange', 'Leak-refresh-M33-switch-on', 'Leak-refresh-M33-run', 'Leak-refresh-M33-test'];

    private User $admin;

    /**
     * @var list<Closure(): mixed>
     */
    private array $answers = [];

    /**
     * @var list<string>
     */
    private array $seen = [];

    /**
     * @var list<string>
     */
    private array $answered = [];

    private string $verifier;

    private QueueFake $queue;

    protected function setUp(): void
    {
        parent::setUp();
        config(['contexico.users.secrets_per_minute' => 1000, 'app.url' => 'https://dms.contoso.test']);
        $this->queue = Queue::fake();
        $this->verifier = MicrosoftSignIn::verifier();
        $this->admin = User::factory()->admin()->create();
        Sanctum::actingAs($this->admin);
        Http::fake(function (Request $request): mixed {
            $answer = array_shift($this->answers);
            $this->assertNotNull($answer, 'Every request to Microsoft is expected: '.$request->url());

            return $answer();
        });
        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            $this->seen[] = 'log: '.$event->message.json_encode($event->context);
            foreach ($event->context as $value) {
                if ($value instanceof Throwable) {
                    $this->seen[] = 'logged exception: '.$value::class.$value->getMessage().$value->getTraceAsString();
                }
            }
        });
        Event::listen(KeyWritten::class, function (KeyWritten $event): void {
            $this->seen[] = 'cache: '.$event->key.serialize($event->value);
        });
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function grant(string $access, ?string $refresh, array $changes = []): void
    {
        $this->answers[] = fn () => Http::response(array_filter([...['token_type' => 'Bearer', 'expires_in' => 3600, 'access_token' => $access, 'refresh_token' => $refresh], ...$changes], fn (mixed $value): bool => $value !== null));
    }

    private static function idToken(): string
    {
        $claims = ['aud' => self::CLIENT, 'exp' => time() + 3600, 'tid' => self::TENANT, 'preferred_username' => 'jan@contoso.test', 'email' => 'jan@contoso.test'];

        return 'eyJhbGciOiJSUzI1NiJ9.'.rtrim(strtr(base64_encode((string) json_encode($claims)), '+/', '-_'), '=').'.c2lnbmF0dXJl';
    }

    /**
     * An answer of Microsoft that repeats every secret it knows in its description.
     */
    private function echoing(string $error, int $status): string
    {
        $text = 'AADSTS70000: echo '.implode(' ', [...self::ACCESS, ...self::REFRESH, self::CODE, $this->verifier]);
        $this->answered[] = $text;

        return (string) json_encode(['error' => $error, 'error_description' => $text, 'error_codes' => [70000], 'access_token' => self::ACCESS[4]]);
    }

    private function request(): HttpRequest
    {
        $request = HttpRequest::create('/inbox/import/microsoft', 'POST');
        $request->setUserResolver(fn () => $this->admin);

        return $request;
    }

    /**
     * Runs $call, which must fail with a MailboxException or MailboxChanged, and keeps everything the exception tells.
     */
    private function failing(Closure $call): string
    {
        try {
            $call();
        } catch (MailboxException|MailboxChanged $e) {
            $this->assertNull($e->getPrevious());
            $this->seen[] = 'exception: '.$e::class.$e->getMessage().$e->getTraceAsString().$e;

            return $e instanceof MailboxException ? $e->error : $e->code();
        }
        $this->fail('The call was expected to fail.');
    }

    public function test_no_refresh_or_access_token_leaves_its_place_on_the_whole_way(): void
    {
        $answers = [];
        $answers[] = $this->postJson('/api/admin/mail-accounts', ['name' => 'Faktury M365', 'auth' => 'microsoft', 'ms_client_id' => self::CLIENT, 'ms_tenant' => self::TENANT])->assertCreated()->getContent();
        $account = MailAccount::query()->sole();

        $this->grant(self::ACCESS[0], self::REFRESH[0], ['id_token' => self::idToken()]);
        $tokens = app(MicrosoftSignIn::class)->exchange(self::TENANT, self::CLIENT, self::CODE, $this->verifier, MicrosoftSignIn::redirectUri(), microtime(true) + 30);
        $this->assertSame([self::ACCESS[0], self::REFRESH[0], 'jan@contoso.test'], [$tokens['access_token'], $tokens['refresh_token'], $tokens['account']]);
        app(MailAccounts::class)->storeToken($this->request(), $account->id, MailAccounts::signInState($account), $tokens['refresh_token'], $tokens['account']);

        $this->grant(self::ACCESS[1], self::REFRESH[1]);
        $answers[] = $this->putJson("/api/admin/mail-accounts/{$account->id}", ['enabled' => true])->assertOk()->assertJsonPath('data.connection', 'connected')->getContent();
        $this->assertSame([true, self::ACCESS[1]], [$this->server->target?->oauth(), $this->server->target?->secret()], 'The test before switching on signed in with the access token of its refresh.');
        $this->seen[] = 'target: '.print_r($this->server->target, true);

        $this->grant(self::ACCESS[2], self::REFRESH[2]);
        $this->assertSame(0, Artisan::call('contexico:mail-fetch', ['--mailbox' => (string) $account->id]));
        $this->seen[] = 'command: '.Artisan::output();
        $this->assertSame([self::ACCESS[2], self::REFRESH[2], null], [$this->server->target?->secret(), $account->refresh()->plainSecret(), $account->last_error], 'The run rotated the token.');

        $this->grant(self::ACCESS[3], self::REFRESH[3]);
        $answers[] = $this->postJson('/api/admin/mail-accounts/test', ['id' => $account->id])->assertOk()->assertJsonPath('data.ok', true)->getContent();
        $this->assertSame(self::REFRESH[3], $account->refresh()->plainSecret(), 'The test rotated the token.');

        $this->answers[] = fn () => Http::response($this->echoing('invalid_grant', 400), 400, ['Content-Type' => 'application/json']);
        $summary = $this->fetchMail($account->id);
        $this->seen[] = 'run: '.json_encode($summary);
        $this->assertSame([1, 'reconnect_required', null, 'reconnect_required'], [$summary['errors'], $account->refresh()->last_error, $account->getRawOriginal('secret'), $account->connectionState()], 'invalid_grant dropped the token (T4).');
        $this->fetchMail($account->id);
        $answers[] = $this->postJson('/api/admin/mail-accounts/test', ['id' => $account->id])->assertStatus(422)->assertJsonPath('error.code', 'reconnect_required')->getContent();

        $answers[] = $this->getJson('/api/admin/mail-accounts')->assertOk()->getContent();
        $answers[] = $this->getJson("/api/admin/mail-accounts/{$account->id}")->assertOk()->getContent();
        $answers[] = $this->putJson("/api/admin/mail-accounts/{$account->id}", ['name' => 'Faktury M365 bez přihlášení'])->assertOk()->getContent();
        $answers[] = $this->getJson('/api/me')->assertOk()->assertJsonPath('meta.mailboxes_failing', ['count' => 1, 'first' => 'Faktury M365 bez přihlášení'])->getContent();
        $answers[] = $this->getJson('/api/admin/system-status')->assertOk()->getContent();
        $answers[] = $this->getJson('/api/audit?event=mailbox.')->assertOk()->getContent();
        $answers[] = $this->actingAs($this->admin, 'web')->get('/inbox/import')->assertOk()->getContent();

        $this->answers[] = fn () => Http::response($this->echoing('invalid_grant', 400), 400);
        $this->assertSame('ms_sign_in_failed', $this->failing(fn () => app(MicrosoftSignIn::class)->exchange(self::TENANT, self::CLIENT, self::CODE, $this->verifier, MicrosoftSignIn::redirectUri(), microtime(true) + 30)));
        $this->answers[] = fn () => Http::response($this->echoing('invalid_client', 401), 401);
        $this->assertSame('ms_sign_in_failed', $this->failing(fn () => app(MicrosoftSignIn::class)->refresh(self::TENANT, self::CLIENT, self::REFRESH[3], microtime(true) + 30)));
        $this->answers[] = fn () => Http::response('<html>'.$this->echoing('server_error', 500).'</html>', 500, ['Content-Type' => 'text/html']);
        $this->assertSame('server_error', $this->failing(fn () => app(MicrosoftSignIn::class)->refresh(self::TENANT, self::CLIENT, self::REFRESH[3], microtime(true) + 30)));
        $this->answers[] = fn () => Http::response(['token_type' => 'pop', 'access_token' => self::ACCESS[4], 'refresh_token' => self::REFRESH[3]]);
        $this->assertSame('server_error', $this->failing(fn () => app(MicrosoftSignIn::class)->refresh(self::TENANT, self::CLIENT, self::REFRESH[3], microtime(true) + 30)));
        $this->answers[] = fn () => Http::failedConnection('cURL error 7: refused while sending refresh_token='.self::REFRESH[3]);
        $this->assertSame('connect_failed', $this->failing(fn () => app(MicrosoftSignIn::class)->refresh(self::TENANT, self::CLIENT, self::REFRESH[3], microtime(true) + 30)));
        $dropped = MailAccount::factory()->microsoft()->enabled()->create(['name' => 'Jiná', 'secret' => self::REFRESH[3]]);
        $this->answers[] = fn () => Http::response($this->echoing('invalid_grant', 400), 400);
        $this->assertSame('reconnect_required', $this->failing(fn () => app(MicrosoftSignIn::class)->target(MailAccount::query()->findOrFail($dropped->id), '', microtime(true) + 30)));
        $this->assertNull(DB::table('mail_accounts')->where('id', $dropped->id)->value('secret'));
        $replaced = MailAccount::factory()->microsoft()->enabled()->create(['name' => 'Vyměněná', 'secret' => self::REFRESH[3]]);
        $this->answers[] = fn () => Http::response($this->echoing('invalid_grant', 400), 400);
        $stale = MailAccount::query()->findOrFail($replaced->id);
        DB::table('mail_accounts')->where('id', $replaced->id)->update(['secret' => MailAccount::currentEncrypter()->encrypt(self::REFRESH[2], false)]);
        $this->assertSame('mailbox_changed', $this->failing(fn () => app(MicrosoftSignIn::class)->target($stale, '', microtime(true) + 30)), 'A token replaced meanwhile is kept and only MailboxChanged tells it.');
        $this->assertSame(self::REFRESH[2], MailAccount::query()->findOrFail($replaced->id)->plainSecret());
        $this->assertSame([], $this->answers, 'Every expected request was sent.');
        Http::assertSentCount(12);

        $tables = [];
        foreach (Schema::getTables() as $table) {
            $tables[$table['name']] = DB::table($table['name'])->get()->toJson();
        }
        $this->assertArrayHasKey('audit_events', $tables);
        $store = Cache::getStore();
        $this->assertInstanceOf(ArrayStore::class, $store);
        $places = [
            ...array_map(fn (string $answer): string => 'answer: '.$answer, array_filter($answers, 'is_string')),
            ...$this->seen,
            ...array_map(fn (string $name, string $rows): string => "table $name: $rows", array_keys($tables), $tables),
            'cache now: '.serialize($store->all(false)),
            'session: '.serialize(app('session')->driver()->all()),
            'queue: '.serialize($this->queue->pushedJobs()),
            'last_error: '.json_encode(DB::table('mail_accounts')->pluck('last_error')->all()),
        ];
        $this->assertGreaterThan(20, count($places));
        foreach ($places as $place) {
            foreach ([...self::ACCESS, ...self::REFRESH] as $token) {
                $this->assertStringNotContainsString($token, $place, 'A token leaked into '.substr($place, 0, 60));
            }
            foreach ($this->answered as $answer) {
                $this->assertStringNotContainsString($answer, $place, 'The text of Microsoft never goes on (P-31).');
            }
            $this->assertStringNotContainsString(self::CODE, $place, 'Nor does the code of the sign-in.');
            $this->assertStringNotContainsString($this->verifier, $place, 'Nor does the verifier of PKCE.');
        }
        $this->assertSame(['reconnect_required', 'reconnect_required'], [$account->refresh()->last_error, MailAccount::query()->findOrFail($account->id)->connectionState()]);
    }
}
