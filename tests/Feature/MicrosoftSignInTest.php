<?php

namespace Tests\Feature;

use App\MailImport\MailboxException;
use App\MailImport\MicrosoftSignIn;
use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\StreamInterface;
use Tests\Concerns\BuildsMailImport;
use Tests\TestCase;

class MicrosoftSignInTest extends TestCase
{
    use BuildsMailImport;

    private const TENANT = '3f2a1b4c-5d6e-4f70-8a91-b2c3d4e5f607';

    private const CLIENT = '9e8d7c6b-5a49-4382-9170-6f5e4d3c2b1a';

    private const REDIRECT = 'https://dms.contoso.test/inbox/import/microsoft';

    private const CODE = 'Code-M33-A2-0001.authorization';

    private const ACCESS = 'eyJ0eXAiOiJKV1QifakeAccessTokenM33.A2-0001';

    private const REFRESH = 'Refresh-token-M33-A2-0001';

    private const NEW_REFRESH = 'Refresh-token-M33-A2-0002';

    private const TEST_AUTHORIZE = 'http://127.0.0.1:47101/authorize';

    private const TEST_TOKEN = 'http://127.0.0.1:47101/token';

    private mixed $answer = null;

    /**
     * @var list<array<string, mixed>>
     */
    private array $options = [];

    private string $verifier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->verifier = MicrosoftSignIn::verifier();
        Http::fake(function (Request $request, array $options) {
            $this->options[] = $options;

            return $this->answer ?? Http::response(self::granted());
        });
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private static function granted(array $changes = []): array
    {
        return [...['token_type' => 'Bearer', 'scope' => 'https://outlook.office.com/IMAP.AccessAsUser.All', 'expires_in' => 3600, 'access_token' => self::ACCESS, 'refresh_token' => self::NEW_REFRESH, 'id_token' => self::idToken()], ...$changes];
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private static function idToken(array $changes = [], ?string $payload = null): string
    {
        $claims = array_filter([...['aud' => self::CLIENT, 'iss' => 'https://login.microsoftonline.com/'.self::TENANT.'/v2.0', 'exp' => time() + 3600, 'tid' => self::TENANT, 'sub' => 'AAAAsubjectM33',
            'preferred_username' => 'jan@contoso.test', 'email' => 'jan.novak@contoso.test', 'name' => 'Jan Novák'], ...$changes], fn (mixed $value): bool => $value !== null);

        return 'eyJhbGciOiJSUzI1NiIsInR5cCI6IkpXVCJ9.'.rtrim(strtr(base64_encode($payload ?? (string) json_encode($claims)), '+/', '-_'), '=').'.c2lnbmF0dXJl';
    }

    /**
     * @param  list<int|string>  $codes
     * @return array<string, mixed>
     */
    private static function refusal(string $error, array $codes, string $description = 'AADSTS00000: refused for jan@contoso.test.'): array
    {
        return ['error' => $error, 'error_description' => $description."\r\nTrace ID: 0000aaaa-11bb-cccc-dd22-eeeeee333333\r\nTimestamp: 2026-12-05 10:00:00Z", 'error_codes' => $codes,
            'timestamp' => '2026-12-05 10:00:00Z', 'trace_id' => '0000aaaa-11bb-cccc-dd22-eeeeee333333', 'correlation_id' => 'aaaa0000-bb11-2222-33cc-444444dddddd'];
    }

    /**
     * @return array{access_token: string, refresh_token: string, account: string}
     */
    private function exchange(string $tenant = self::TENANT, string $client = self::CLIENT, string $code = self::CODE, ?string $verifier = null, string $redirect = self::REDIRECT, ?float $deadline = null): array
    {
        return app(MicrosoftSignIn::class)->exchange($tenant, $client, $code, $verifier ?? $this->verifier, $redirect, $deadline ?? microtime(true) + 30);
    }

    /**
     * @return array{access_token: string, refresh_token: string|null}
     */
    private function refresh(string $tenant = self::TENANT, string $token = self::REFRESH, ?float $deadline = null): array
    {
        return app(MicrosoftSignIn::class)->refresh($tenant, self::CLIENT, $token, $deadline ?? microtime(true) + 30);
    }

    private function failure(Closure $call): string
    {
        try {
            $call();
        } catch (MailboxException $e) {
            $this->assertNull($e->getPrevious());
            $this->assertSame($e->error, $e->getMessage(), 'The message is the code only, never the answer of Microsoft.');

            return $e->error;
        }
        $this->fail('A MailboxException was expected.');
    }

    private function useTestAddresses(string $imap = '127.0.0.1:47102'): void
    {
        config(['contexico.mail.ms_test' => ['authorize_url' => self::TEST_AUTHORIZE, 'token_url' => self::TEST_TOKEN, 'imap' => $imap]]);
    }

    public function test_the_sign_in_address_asks_for_a_code_with_pkce_s256_at_the_endpoint_of_the_tenant(): void
    {
        $challenge = MicrosoftSignIn::challenge($this->verifier);
        $url = app(MicrosoftSignIn::class)->authorizeUrl(self::TENANT, self::CLIENT, self::REDIRECT, 'State-M33-A2', $challenge);

        $this->assertStringStartsWith('https://login.microsoftonline.com/'.self::TENANT.'/oauth2/v2.0/authorize?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame(['client_id' => self::CLIENT, 'response_type' => 'code', 'redirect_uri' => self::REDIRECT, 'response_mode' => 'query',
            'scope' => 'https://outlook.office.com/IMAP.AccessAsUser.All offline_access openid profile email', 'state' => 'State-M33-A2',
            'code_challenge' => $challenge, 'code_challenge_method' => 'S256', 'prompt' => 'select_account'], $query);
        $this->assertStringContainsString('scope=https%3A%2F%2Foutlook.office.com%2FIMAP.AccessAsUser.All%20offline_access', $url, 'Spaces of the scope are %20 (RFC 3986).');

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{64}$/', $this->verifier);
        $this->assertNotSame($this->verifier, MicrosoftSignIn::verifier());
        $this->assertSame('E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', MicrosoftSignIn::challenge('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk'), 'The example of RFC 7636, appendix B.');
        Http::assertNothingSent();
    }

    public function test_the_code_is_exchanged_by_a_form_without_a_secret_at_the_token_endpoint_of_the_tenant(): void
    {
        $this->assertSame(['access_token' => self::ACCESS, 'refresh_token' => self::NEW_REFRESH, 'account' => 'jan@contoso.test'], $this->exchange());

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request): bool {
            $this->assertSame('POST', $request->method());
            $this->assertSame('https://login.microsoftonline.com/'.self::TENANT.'/oauth2/v2.0/token', $request->url());
            $this->assertTrue($request->isForm());
            $this->assertSame(['application/x-www-form-urlencoded'], $request->header('Content-Type'));
            $this->assertSame(['client_id' => self::CLIENT, 'grant_type' => 'authorization_code', 'code' => self::CODE, 'redirect_uri' => self::REDIRECT, 'code_verifier' => $this->verifier,
                'scope' => MicrosoftSignIn::SCOPE], $request->data());

            return true;
        });
        $this->assertFalse($this->options[0]['allow_redirects'] ?? null, 'A redirect is never followed.');
        $this->assertSame(15.0, (float) $this->options[0]['timeout'], 'token_timeout bounds the request.');
        $this->assertSame(15, config('contexico.mail.token_timeout'));
        $this->assertInstanceOf(StreamInterface::class, $this->options[0]['sink'] ?? null, 'The answer is written into a bounded sink.');
        $this->assertSame('1', ini_get('zend.exception_ignore_args'), 'Arguments never reach a call stack.');
    }

    public function test_a_refresh_sends_the_stored_token_and_needs_neither_a_new_refresh_token_nor_an_id_token(): void
    {
        $this->answer = Http::response(['token_type' => 'Bearer', 'expires_in' => 3600, 'access_token' => self::ACCESS]);
        $this->assertSame(['access_token' => self::ACCESS, 'refresh_token' => null], $this->refresh());

        $this->answer = Http::response(self::granted(['id_token' => null]));
        $this->assertSame(['access_token' => self::ACCESS, 'refresh_token' => self::NEW_REFRESH], $this->refresh(), 'A rotated refresh token is returned to be stored.');

        $this->answer = Http::response(self::granted(['refresh_token' => "bad\r\ntoken", 'id_token' => 'not-a-token']));
        $this->assertSame(['access_token' => self::ACCESS, 'refresh_token' => null], $this->refresh(), 'A broken new refresh token is never stored.');

        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request): bool => $request->data() === ['client_id' => self::CLIENT, 'grant_type' => 'refresh_token', 'refresh_token' => self::REFRESH, 'scope' => MicrosoftSignIn::SCOPE]
            && $request->url() === 'https://login.microsoftonline.com/'.self::TENANT.'/oauth2/v2.0/token');
    }

    public function test_a_sign_in_without_a_refresh_token_fails(): void
    {
        foreach ([null, '', '   '] as $refresh) {
            $this->answer = Http::response(self::granted(['refresh_token' => $refresh]));
            $this->assertSame('ms_sign_in_failed', $this->failure(fn () => $this->exchange()), var_export($refresh, true));
        }
    }

    /**
     * @return array<string, array{0: string|null, 1: string, 2?: string}>
     */
    public static function idTokens(): array
    {
        $tenant = self::TENANT;

        return [
            'preferred_username' => [self::idToken(), 'jan@contoso.test'],
            'email without preferred_username' => [self::idToken(['preferred_username' => null]), 'jan.novak@contoso.test'],
            'email when preferred_username is empty' => [self::idToken(['preferred_username' => '  ']), 'jan.novak@contoso.test'],
            'email when preferred_username has a line end' => [self::idToken(['preferred_username' => "jan@contoso.test\r\nX"]), 'jan.novak@contoso.test'],
            'neither name, never sub' => [self::idToken(['preferred_username' => null, 'email' => null]), 'ms_sign_in_failed'],
            'a name of 256 characters' => [self::idToken(['preferred_username' => str_repeat('a', 244).'@contoso.test', 'email' => null]), 'ms_sign_in_failed'],
            'the application in capitals' => [self::idToken(['aud' => strtoupper(self::CLIENT)]), 'jan@contoso.test'],
            'the application among more audiences' => [self::idToken(['aud' => ['api://other', self::CLIENT]]), 'jan@contoso.test'],
            'another application' => [self::idToken(['aud' => '11111111-2222-4333-8444-555555555555']), 'ms_sign_in_failed'],
            'no audience' => [self::idToken(['aud' => null]), 'ms_sign_in_failed'],
            'expired' => [self::idToken(['exp' => time() - 5]), 'ms_sign_in_failed'],
            'no expiry' => [self::idToken(['exp' => null]), 'ms_sign_in_failed'],
            'an expiry as text' => [self::idToken(['exp' => (string) (time() + 3600)]), 'ms_sign_in_failed'],
            'another directory' => [self::idToken(['tid' => '11111111-2222-4333-8444-555555555555']), 'ms_sign_in_failed'],
            'no directory' => [self::idToken(['tid' => null]), 'ms_sign_in_failed'],
            'the directory in capitals' => [self::idToken(['tid' => strtoupper($tenant)]), 'jan@contoso.test'],
            'another issuer is not checked' => [self::idToken(['iss' => 'http://127.0.0.1:47101']), 'jan@contoso.test'],
            'a domain tenant does not compare tid' => [self::idToken(['tid' => '11111111-2222-4333-8444-555555555555']), 'jan@contoso.test', 'contoso.onmicrosoft.com'],
            'not a token' => ['eyJhbGciOiJub25lIn0.e30', 'ms_sign_in_failed'],
            'a payload that is not JSON' => [self::idToken([], '{"aud":'), 'ms_sign_in_failed'],
            'a payload that is not base64' => ['eyJhbGciOiJub25lIn0.***.c2ln', 'ms_sign_in_failed'],
            'no id token' => [null, 'ms_sign_in_failed'],
        ];
    }

    #[DataProvider('idTokens')]
    public function test_the_account_comes_from_the_id_token_of_the_application_and_the_directory(?string $idToken, string $expected, string $tenant = self::TENANT): void
    {
        $this->answer = Http::response(self::granted(['id_token' => $idToken]));

        if (str_starts_with($expected, 'ms_')) {
            $this->assertSame($expected, $this->failure(fn () => $this->exchange($tenant)));
        } else {
            $this->assertSame($expected, $this->exchange($tenant)['account']);
        }
    }

    /**
     * @return array<string, array{0: int, 1: array<string, mixed>|string, 2: string}>
     */
    public static function refusals(): array
    {
        return [
            'an expired or revoked grant' => [400, self::refusal('invalid_grant', [70000]), 'reconnect_required'],
            'a changed password' => [400, self::refusal('invalid_grant', [50173]), 'reconnect_required'],
            'an expired code' => [400, self::refusal('invalid_grant', [70008]), 'reconnect_required'],
            'consent required without a code' => [400, self::refusal('consent_required', []), 'ms_consent_required'],
            'missing consent' => [400, self::refusal('invalid_grant', [65001]), 'ms_consent_required'],
            'missing consent of an administrator' => [400, self::refusal('invalid_request', [90094]), 'ms_consent_required'],
            'the code as text' => [400, self::refusal('invalid_grant', ['65001']), 'ms_consent_required'],
            'another redirect address' => [400, self::refusal('invalid_request', [50011]), 'ms_redirect_mismatch'],
            'an unknown application' => [400, self::refusal('unauthorized_client', [700016]), 'ms_app_not_found'],
            'an unknown directory' => [400, self::refusal('invalid_request', [90002]), 'ms_app_not_found'],
            'a registration for the web' => [401, self::refusal('invalid_client', [7000218]), 'ms_wrong_platform'],
            'a registration of a single-page application' => [400, self::refusal('invalid_request', [9002327]), 'ms_wrong_platform'],
            'the code only in the description' => [400, self::refusal('invalid_request', [50126], 'AADSTS65001: consent'), 'ms_sign_in_failed'],
            'another refusal' => [401, self::refusal('invalid_client', [7000215]), 'ms_sign_in_failed'],
            'interaction required' => [400, self::refusal('interaction_required', [50076]), 'ms_sign_in_failed'],
            'a temporary failure' => [400, self::refusal('temporarily_unavailable', []), 'server_error'],
            'a refusal that is not JSON' => [403, '<html><body>Forbidden</body></html>', 'server_error'],
            'a refusal without an error' => [400, ['error_codes' => [65001]], 'server_error'],
            'a refusal over 64 KB' => [400, [...self::refusal('invalid_grant', [65001]), 'padding' => str_repeat('x', 65536)], 'server_error'],
        ];
    }

    /**
     * @param  array<string, mixed>|string  $answer
     */
    #[DataProvider('refusals')]
    public function test_a_refusal_of_microsoft_is_only_an_own_code(int $status, array|string $answer, string $code): void
    {
        $this->answer = Http::response($answer, $status);

        $this->assertSame($code, $this->failure(fn () => $this->refresh()));
        $this->assertSame($code === 'reconnect_required' ? 'ms_sign_in_failed' : $code, $this->failure(fn () => $this->exchange()));
        $this->assertContains($code, ['reconnect_required', 'ms_consent_required', 'ms_redirect_mismatch', 'ms_app_not_found', 'ms_wrong_platform', 'ms_sign_in_failed', 'server_error']);
    }

    public function test_a_timeout_throttling_a_failed_connection_and_an_unexpected_answer_are_not_a_refusal(): void
    {
        $cases = [
            'throttled' => [Http::response(self::refusal('temporarily_unavailable', []), 429, ['Retry-After' => '60']), 'server_error'],
            'throttled without a body' => [Http::response('', 429), 'server_error'],
            'a request timeout' => [Http::response('', 408), 'timeout'],
            'a server error' => [Http::response(self::refusal('temporarily_unavailable', []), 503), 'server_error'],
            'an HTML error page' => [Http::response('<html>Service unavailable</html>', 500), 'server_error'],
            'a timed out connection' => [Http::failedConnection('cURL error 28: Operation timed out after 15001 milliseconds'), 'timeout'],
            'a failed connection' => [Http::failedConnection(), 'connect_failed'],
            'success that is not JSON' => [Http::response('<html>ok</html>'), 'server_error'],
            'success that is a list' => [Http::response([self::granted()]), 'server_error'],
            'success without an access token' => [Http::response(self::granted(['access_token' => null])), 'server_error'],
            'another type of token' => [Http::response(self::granted(['token_type' => 'mac'])), 'server_error'],
            'a token with a control character' => [Http::response(self::granted(['access_token' => "abc\x01auth=Bearer x"])), 'server_error'],
        ];
        foreach ($cases as $case => [$answer, $code]) {
            $this->answer = $answer;
            $this->assertSame($code, $this->failure(fn () => $this->refresh()), $case);
        }
    }

    public function test_a_redirect_is_refused_and_never_followed(): void
    {
        $this->answer = Http::response('', 302, ['Location' => 'https://evil.example.test/steal']);

        $this->assertSame('server_error', $this->failure(fn () => $this->exchange()));

        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'evil.example.test'));
    }

    public function test_an_answer_over_64_kb_is_refused_also_while_it_arrives(): void
    {
        $this->answer = Http::response(self::granted(['padding' => str_repeat('x', MicrosoftSignIn::MAX_RESPONSE_BYTES)]));
        $this->assertSame('server_error', $this->failure(fn () => $this->refresh()), 'The answer read afterwards.');

        $refused = null;
        $this->answer = function (Request $request, array $options) use (&$refused) {
            $sink = $options['sink'];
            $this->assertInstanceOf(StreamInterface::class, $sink);
            $this->assertSame(65536, $sink->write(str_repeat('a', 65536)));
            $refused = $sink->write('b');

            return Http::response(self::granted());
        };
        $this->assertSame('server_error', $this->failure(fn () => $this->refresh()), 'The transfer itself stops at the limit.');
        $this->assertSame(0, $refused);

        $answer = (string) json_encode(self::granted(['padding' => str_repeat('x', 63000)]));
        $this->assertLessThanOrEqual(MicrosoftSignIn::MAX_RESPONSE_BYTES, strlen($answer));
        $this->answer = Http::response($answer);
        $this->assertSame(self::ACCESS, $this->refresh()['access_token'], 'An answer just under the limit is read whole.');
    }

    public function test_the_request_never_waits_past_the_deadline_and_a_passed_deadline_sends_nothing(): void
    {
        $this->refresh(deadline: microtime(true) + 4);
        $timeout = (float) $this->options[0]['timeout'];
        $this->assertLessThanOrEqual(4.0, $timeout);
        $this->assertGreaterThan(3.0, $timeout);
        $this->assertSame($timeout, (float) $this->options[0]['connect_timeout']);

        $this->assertSame('timeout', $this->failure(fn () => $this->refresh(deadline: microtime(true) - 1)));
        $this->assertSame('timeout', $this->failure(fn () => $this->exchange(deadline: microtime(true))));
        Http::assertSentCount(1);
    }

    public function test_invalid_input_sends_nothing(): void
    {
        foreach (['common', 'organizations', 'Consumers', '../x', 'contoso.com/oauth2', 'contoso.com?x=1', ''] as $tenant) {
            $this->assertSame('ms_sign_in_failed', $this->failure(fn () => $this->exchange($tenant)), $tenant);
            $this->assertSame('ms_sign_in_failed', $this->failure(fn () => app(MicrosoftSignIn::class)->authorizeUrl($tenant, self::CLIENT, self::REDIRECT, 'state', 'challenge')), $tenant);
        }
        $this->assertSame('ms_sign_in_failed', $this->failure(fn () => $this->exchange(client: 'contexico')));
        foreach (['', '   ', "code\r\nX"] as $code) {
            $this->assertSame('ms_sign_in_failed', $this->failure(fn () => $this->exchange(code: $code)));
        }
        foreach (['short', str_repeat('a', 129), str_repeat('a', 42).'+'] as $verifier) {
            $this->assertSame('ms_sign_in_failed', $this->failure(fn () => $this->exchange(verifier: $verifier)));
        }
        foreach (['http://dms.contoso.test/inbox/import/microsoft', 'javascript:alert(1)'] as $redirect) {
            $this->assertSame('ms_sign_in_failed', $this->failure(fn () => $this->exchange(redirect: $redirect)));
            $this->assertSame('ms_sign_in_failed', $this->failure(fn () => app(MicrosoftSignIn::class)->authorizeUrl(self::TENANT, self::CLIENT, $redirect, 'state', 'challenge')));
        }
        foreach (['', '  ', "token\nX"] as $token) {
            $this->assertSame('reconnect_required', $this->failure(fn () => $this->refresh(token: $token)));
        }

        Http::assertNothingSent();
    }

    public function test_no_token_code_or_answer_of_microsoft_reaches_a_log_or_an_exception(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message.json_encode($event->context);
        });
        $messages = [];
        foreach ([Http::response(self::refusal('invalid_grant', [65001], 'AADSTS65001: '.self::REFRESH)), Http::response('<p>'.self::ACCESS.'</p>', 500), Http::failedConnection('timed out '.self::CODE), null] as $answer) {
            $this->answer = $answer;
            try {
                $this->exchange();
                $this->refresh();
            } catch (MailboxException $e) {
                $messages[] = $e->getMessage().$e->getTraceAsString();
            }
        }

        foreach ([...$logged, ...$messages] as $text) {
            foreach ([self::REFRESH, self::NEW_REFRESH, self::ACCESS, self::CODE, $this->verifier, 'AADSTS'] as $secret) {
                $this->assertStringNotContainsString($secret, $text);
            }
        }
        $this->assertCount(3, $messages);
    }

    public function test_the_redirect_address_comes_only_from_app_url(): void
    {
        config(['app.url' => 'https://dms.contoso.test/']);
        URL::forceRootUrl('https://evil.example.test');
        $this->assertSame('https://dms.contoso.test/inbox/import/microsoft', MicrosoftSignIn::redirectUri(), 'Never from the Host of the request.');

        config(['app.url' => 'https://contoso.test/dms']);
        $this->assertSame('https://contoso.test/dms/inbox/import/microsoft', MicrosoftSignIn::redirectUri());

        config(['app.url' => 'http://localhost:8000']);
        $this->assertSame('http://localhost:8000/inbox/import/microsoft', MicrosoftSignIn::redirectUri());
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function redirects(): array
    {
        return [
            'https' => ['https://dms.contoso.test/inbox/import/microsoft', true],
            'https with a port' => ['https://dms.contoso.test:8443/inbox/import/microsoft', true],
            'http on localhost' => ['http://localhost:8000/inbox/import/microsoft', true],
            'http on localhost in capitals' => ['HTTP://LOCALHOST/inbox/import/microsoft', true],
            'http on 127.0.0.1' => ['http://127.0.0.1:8765/inbox/import/microsoft', true],
            'http on [::1]' => ['http://[::1]:8000/inbox/import/microsoft', true],
            'http elsewhere' => ['http://dms.contoso.test/inbox/import/microsoft', false],
            'http on a name that starts with localhost' => ['http://localhost.example.com/inbox/import/microsoft', false],
            'http on another loopback address' => ['http://127.0.0.2/inbox/import/microsoft', false],
            'http with a user before localhost' => ['http://evil.example.test@localhost/inbox/import/microsoft', false],
            'http with localhost as the user' => ['http://localhost@evil.example.test/inbox/import/microsoft', false],
            'a fragment' => ['https://dms.contoso.test/inbox/import/microsoft#x', false],
            'a space' => ['https://dms.contoso.test/inbox import', false],
            'another scheme' => ['ftp://dms.contoso.test/inbox/import/microsoft', false],
            'no host' => ['https:///inbox/import/microsoft', false],
            'empty' => ['', false],
        ];
    }

    #[DataProvider('redirects')]
    public function test_the_redirect_address_needs_https_or_http_on_this_computer(string $uri, bool $allowed): void
    {
        $this->assertSame($allowed, MicrosoftSignIn::allowsRedirect($uri));
    }

    /**
     * @return array<string, array{0: array<string, string>, 1: string, 2: bool}>
     */
    public static function loopbackAddresses(): array
    {
        $valid = ['authorize_url' => self::TEST_AUTHORIZE, 'token_url' => self::TEST_TOKEN, 'imap' => '127.0.0.1:47102'];

        return [
            'all on 127.0.0.1 and a tenant .test' => [$valid, 'scenario.test', true],
            'a tenant .test in capitals' => [$valid, 'SCENARIO.TEST', true],
            'localhost' => [['authorize_url' => 'http://localhost:47101/authorize', 'token_url' => 'http://localhost:47101/token', 'imap' => 'localhost:47102'], 'scenario.test', true],
            '[::1]' => [['authorize_url' => 'http://[::1]:47101/authorize', 'token_url' => 'https://[::1]/token', 'imap' => '[::1]:47102'], 'scenario.test', true],
            'a tenant GUID' => [$valid, self::TENANT, false],
            'a real domain' => [$valid, 'contoso.onmicrosoft.com', false],
            '.test in the middle' => [$valid, 'scenario.test.contoso.com', false],
            '.testing' => [$valid, 'scenario.testing', false],
            'only .test' => [$valid, '.test', false],
            'a name that starts with localhost' => [[...$valid, 'authorize_url' => 'http://localhost.example.com:47101/authorize'], 'scenario.test', false],
            'a name that starts with 127.0.0.1' => [[...$valid, 'token_url' => 'http://127.0.0.1.example.com/token'], 'scenario.test', false],
            'a user before the loopback host' => [[...$valid, 'token_url' => 'http://evil.example.test@127.0.0.1:47101/token'], 'scenario.test', false],
            'the loopback host as the user' => [[...$valid, 'authorize_url' => 'http://127.0.0.1@evil.example.test/authorize'], 'scenario.test', false],
            'another loopback address' => [[...$valid, 'token_url' => 'http://127.0.0.2:47101/token'], 'scenario.test', false],
            'a public address' => [[...$valid, 'authorize_url' => 'https://login.example.test/authorize'], 'scenario.test', false],
            'a query' => [[...$valid, 'authorize_url' => self::TEST_AUTHORIZE.'?next=https://evil.example.test'], 'scenario.test', false],
            'a fragment' => [[...$valid, 'token_url' => self::TEST_TOKEN.'#x'], 'scenario.test', false],
            'a port out of range' => [[...$valid, 'token_url' => 'http://127.0.0.1:99999/token'], 'scenario.test', false],
            'imap on another server' => [[...$valid, 'imap' => 'mail.example.test:143'], 'scenario.test', false],
            'imap on a name that starts with localhost' => [[...$valid, 'imap' => 'localhost.example.com:143'], 'scenario.test', false],
            'imap without a port' => [[...$valid, 'imap' => '127.0.0.1'], 'scenario.test', false],
            'imap on port 0' => [[...$valid, 'imap' => '127.0.0.1:0'], 'scenario.test', false],
            'imap with a user' => [[...$valid, 'imap' => 'evil@127.0.0.1:143'], 'scenario.test', false],
            'no authorize address' => [[...$valid, 'authorize_url' => ''], 'scenario.test', false],
            'no token address' => [[...$valid, 'token_url' => ''], 'scenario.test', false],
            'no imap address' => [[...$valid, 'imap' => ''], 'scenario.test', false],
        ];
    }

    /**
     * @param  array<string, string>  $addresses
     */
    #[DataProvider('loopbackAddresses')]
    public function test_the_test_addresses_apply_only_on_loopback_and_only_to_a_tenant_of_the_reserved_domain_test(array $addresses, string $tenant, bool $applies): void
    {
        config(['contexico.mail.ms_test' => $addresses]);

        $endpoints = MicrosoftSignIn::testEndpoints($tenant);

        $this->assertSame($applies, $endpoints !== null);
        if ($endpoints !== null) {
            $this->assertSame([$addresses['authorize_url'], $addresses['token_url'], 47102], [$endpoints['authorize'], $endpoints['token'], $endpoints['imap_port']]);
            $this->assertSame(explode(':4', $addresses['imap'])[0], $endpoints['imap_host']);
        }
    }

    public function test_the_test_addresses_never_apply_in_production_and_a_tenant_of_the_domain_test_then_signs_in_nowhere(): void
    {
        $this->useTestAddresses();
        $this->assertNotNull(MicrosoftSignIn::testEndpoints('scenario.test'));

        $this->app['env'] = 'production';
        try {
            $this->assertNull(MicrosoftSignIn::testEndpoints('scenario.test'));
            $this->assertSame('ms_sign_in_failed', $this->failure(fn () => $this->exchange('scenario.test')));
            $this->assertSame('ms_sign_in_failed', $this->failure(fn () => app(MicrosoftSignIn::class)->authorizeUrl('scenario.test', self::CLIENT, self::REDIRECT, 'state', 'challenge')));
            $this->exchange(self::TENANT);
        } finally {
            $this->app['env'] = 'testing';
        }

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://login.microsoftonline.com/'.self::TENANT.'/oauth2/v2.0/token');
    }

    /**
     * @return array<string, array{0: array<string, string>, 1: string}>
     */
    public static function unusableTestAddresses(): array
    {
        $valid = ['authorize_url' => self::TEST_AUTHORIZE, 'token_url' => self::TEST_TOKEN, 'imap' => '127.0.0.1:47102'];

        return [
            'none' => [['authorize_url' => '', 'token_url' => '', 'imap' => ''], 'testing'],
            'only the sign-in address' => [[...$valid, 'token_url' => '', 'imap' => ''], 'testing'],
            'a token address of Microsoft' => [[...$valid, 'token_url' => 'https://login.microsoftonline.com/scenario.test/oauth2/v2.0/token'], 'testing'],
            'a public sign-in address' => [[...$valid, 'authorize_url' => 'https://login.example.test/authorize'], 'testing'],
            'imap of Microsoft' => [[...$valid, 'imap' => 'outlook.office365.com:993'], 'testing'],
            'loopback addresses in production' => [$valid, 'production'],
        ];
    }

    /**
     * @param  array<string, string>  $addresses
     */
    #[DataProvider('unusableTestAddresses')]
    public function test_a_tenant_of_the_domain_test_without_test_addresses_that_apply_never_reaches_microsoft(array $addresses, string $environment): void
    {
        config(['contexico.mail.ms_test' => $addresses]);
        Http::preventStrayRequests();

        $this->app['env'] = $environment;
        try {
            foreach (['scenario.test', 'SCENARIO.TEST', 'firma.example.test'] as $tenant) {
                $this->assertNull(MicrosoftSignIn::testEndpoints($tenant));
                $this->assertTrue(MicrosoftSignIn::testTenant($tenant));
                $this->assertSame('ms_sign_in_failed', $this->failure(fn () => app(MicrosoftSignIn::class)->authorizeUrl($tenant, self::CLIENT, self::REDIRECT, 'state', 'challenge')), "The start of $tenant.");
                $this->assertSame('ms_sign_in_failed', $this->failure(fn () => $this->exchange($tenant)), "The exchange of $tenant.");
                $this->assertSame('ms_sign_in_failed', $this->failure(fn () => $this->refresh($tenant)), "The refresh of $tenant.");
            }
        } finally {
            $this->app['env'] = 'testing';
        }

        Http::assertNothingSent();
        $this->assertFalse(MicrosoftSignIn::testTenant('scenario.test.contoso.com'));
        $this->assertFalse(MicrosoftSignIn::testTenant('scenario.testing'));
        $this->assertFalse(MicrosoftSignIn::testTenant(self::TENANT));
    }

    public function test_a_tenant_of_the_domain_test_signs_in_at_the_test_addresses_and_any_other_at_microsoft(): void
    {
        $this->useTestAddresses();
        $this->answer = Http::response(self::granted(['id_token' => self::idToken(['tid' => null, 'preferred_username' => null, 'iss' => 'http://127.0.0.1:47101'])]));

        $url = app(MicrosoftSignIn::class)->authorizeUrl('scenario.test', self::CLIENT, 'http://127.0.0.1:8765/inbox/import/microsoft', 'state', 'challenge');
        $this->assertStringStartsWith(self::TEST_AUTHORIZE.'?client_id='.self::CLIENT.'&', $url);
        $this->assertSame('jan.novak@contoso.test', $this->exchange('scenario.test', redirect: 'http://127.0.0.1:8765/inbox/import/microsoft')['account']);
        $this->refresh('scenario.test');
        $this->answer = null;
        $this->refresh(self::TENANT);
        $this->refresh('contoso.onmicrosoft.com');

        $this->assertSame([self::TEST_TOKEN, self::TEST_TOKEN, 'https://login.microsoftonline.com/'.self::TENANT.'/oauth2/v2.0/token', 'https://login.microsoftonline.com/contoso.onmicrosoft.com/oauth2/v2.0/token'],
            Http::recorded()->map(fn (array $pair): string => $pair[0]->url())->all());
    }
}
