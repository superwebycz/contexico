<?php

namespace App\MailImport;

use App\Models\MailAccount;
use App\Webhooks\BoundedBody;
use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\StreamInterface;
use SensitiveParameter;
use Throwable;

final class MicrosoftSignIn
{
    public const HOST = 'login.microsoftonline.com';

    public const SCOPE = 'https://outlook.office.com/IMAP.AccessAsUser.All offline_access openid profile email';

    public const MAX_RESPONSE_BYTES = 65536;

    public const REDIRECT_PATH = '/inbox/import/microsoft';

    public const TEST_TENANT_SUFFIX = '.test';

    public const LOOPBACK_HOSTS = ['127.0.0.1', 'localhost', '[::1]'];

    public const TEST_SETTINGS = ['authorize_url' => 'MAIL_MS_TEST_AUTHORIZE_URL', 'token_url' => 'MAIL_MS_TEST_TOKEN_URL', 'imap' => 'MAIL_MS_TEST_IMAP'];

    public const AADSTS_CODES = [
        65001 => 'ms_consent_required',
        90094 => 'ms_consent_required',
        50011 => 'ms_redirect_mismatch',
        500113 => 'ms_redirect_mismatch',
        700016 => 'ms_app_not_found',
        90002 => 'ms_app_not_found',
        7000218 => 'ms_wrong_platform',
        9002327 => 'ms_wrong_platform',
    ];

    private const VERIFIER = '/^[A-Za-z0-9._~-]{43,128}$/D';

    private const LOOPBACK_URL = '#^https?://(?:127\.0\.0\.1|localhost|\[::1\])(?::(?<port>\d{1,5}))?(?:/[A-Za-z0-9._~/-]*)?$#D';

    private const LOOPBACK_IMAP = '#^(?<host>127\.0\.0\.1|localhost|\[::1\]):(?<port>\d{1,5})$#D';

    private const ACCOUNT_MAX_LENGTH = 255;

    private const DEFAULT_PORTS = ['http' => 80, 'https' => 443];

    public static function redirectUri(): string
    {
        return rtrim((string) config('app.url'), '/').self::REDIRECT_PATH;
    }

    public static function appOrigin(): ?string
    {
        $url = (string) config('app.url');
        $parts = preg_match('/[\x00-\x20\x7F]/', $url) === 1 ? false : parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host']) || $parts['host'] === '' || ! isset(self::DEFAULT_PORTS[strtolower($parts['scheme'])])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        $port = isset($parts['port']) && $parts['port'] !== self::DEFAULT_PORTS[$scheme] ? ':'.$parts['port'] : '';

        return $scheme.'://'.strtolower($parts['host']).$port;
    }

    /**
     * @return list<string>
     */
    public static function testSettings(): array
    {
        return array_values(array_filter(self::TEST_SETTINGS, fn (string $key): bool => trim((string) config('contexico.mail.ms_test.'.$key)) !== '', ARRAY_FILTER_USE_KEY));
    }

    public static function allowsRedirect(string $uri): bool
    {
        $parts = preg_match('/[\x00-\x20\x7F]/', $uri) === 1 ? false : parse_url($uri);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host']) || $parts['host'] === '' || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return false;
        }
        $scheme = strtolower($parts['scheme']);

        return $scheme === 'https' || ($scheme === 'http' && in_array(strtolower($parts['host']), self::LOOPBACK_HOSTS, true));
    }

    public static function verifier(): string
    {
        return self::base64Url(random_bytes(48));
    }

    public static function challenge(#[SensitiveParameter] string $verifier): string
    {
        return self::base64Url(hash('sha256', $verifier, true));
    }

    /**
     * @return array{authorize: string, token: string, imap_host: string, imap_port: int}|null
     */
    public static function testEndpoints(string $tenant): ?array
    {
        if (app()->environment('production') || ! str_ends_with(strtolower($tenant), self::TEST_TENANT_SUFFIX) || ! MailboxNames::validTenant($tenant)) {
            return null;
        }
        $authorize = (string) config('contexico.mail.ms_test.authorize_url');
        $token = (string) config('contexico.mail.ms_test.token_url');
        $imap = (string) config('contexico.mail.ms_test.imap');
        if (! self::loopbackUrl($authorize) || ! self::loopbackUrl($token) || preg_match(self::LOOPBACK_IMAP, $imap, $address) !== 1 || ! self::validPort($address['port'])) {
            return null;
        }

        return ['authorize' => $authorize, 'token' => $token, 'imap_host' => $address['host'], 'imap_port' => (int) $address['port']];
    }

    public static function testTenant(string $tenant): bool
    {
        return str_ends_with(strtolower(trim($tenant)), self::TEST_TENANT_SUFFIX);
    }

    private static function endpoint(string $tenant, string $name): string
    {
        $test = self::testEndpoints($tenant);
        if ($test !== null) {
            return $name === 'authorize' ? $test['authorize'] : $test['token'];
        }
        if (self::testTenant($tenant)) {
            throw new MailboxException('ms_sign_in_failed');
        }

        return 'https://'.self::HOST.'/'.rawurlencode($tenant).'/oauth2/v2.0/'.($name === 'authorize' ? 'authorize' : 'token');
    }

    /**
     * @param  list<int>  $codes
     */
    public static function errorCode(string $error, array $codes): string
    {
        foreach ($codes as $code) {
            if (isset(self::AADSTS_CODES[$code])) {
                return self::AADSTS_CODES[$code];
            }
        }

        return match ($error) {
            'invalid_grant' => 'reconnect_required',
            'consent_required' => 'ms_consent_required',
            'temporarily_unavailable' => 'server_error',
            default => 'ms_sign_in_failed',
        };
    }

    public function authorizeUrl(string $tenant, string $clientId, string $redirectUri, #[SensitiveParameter] string $state, string $challenge): string
    {
        self::checkIds($tenant, $clientId);
        if (! self::allowsRedirect($redirectUri) || $state === '' || ! MailboxNames::validCredential($state)) {
            throw new MailboxException('ms_sign_in_failed');
        }

        return self::endpoint($tenant, 'authorize').'?'.http_build_query([
            'client_id' => $clientId,
            'response_type' => 'code',
            'redirect_uri' => $redirectUri,
            'response_mode' => 'query',
            'scope' => self::SCOPE,
            'state' => $state,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'prompt' => 'select_account',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @return array{access_token: string, refresh_token: string, account: string}
     */
    public function exchange(string $tenant, string $clientId, #[SensitiveParameter] string $code, #[SensitiveParameter] string $verifier, string $redirectUri, float $deadline): array
    {
        ini_set('zend.exception_ignore_args', '1');
        self::checkIds($tenant, $clientId);
        if (trim($code) === '' || ! MailboxNames::validCredential($code) || preg_match(self::VERIFIER, $verifier) !== 1 || ! self::allowsRedirect($redirectUri)) {
            throw new MailboxException('ms_sign_in_failed');
        }

        try {
            $answer = $this->post($tenant, ['client_id' => $clientId, 'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirectUri, 'code_verifier' => $verifier, 'scope' => self::SCOPE], $deadline);
        } catch (MailboxException $e) {
            throw new MailboxException($e->error === 'reconnect_required' ? 'ms_sign_in_failed' : $e->error);
        }
        $access = self::accessToken($answer);
        $refresh = self::token($answer, 'refresh_token') ?? throw new MailboxException('ms_sign_in_failed');

        return ['access_token' => $access, 'refresh_token' => $refresh, 'account' => self::account($answer['id_token'] ?? null, $clientId, $tenant)];
    }

    /**
     * @return array{access_token: string, refresh_token: string|null}
     */
    public function refresh(string $tenant, string $clientId, #[SensitiveParameter] string $refreshToken, float $deadline): array
    {
        ini_set('zend.exception_ignore_args', '1');
        self::checkIds($tenant, $clientId);
        if (trim($refreshToken) === '' || ! MailboxNames::validCredential($refreshToken)) {
            throw new MailboxException('reconnect_required');
        }

        $answer = $this->post($tenant, ['client_id' => $clientId, 'grant_type' => 'refresh_token', 'refresh_token' => $refreshToken, 'scope' => self::SCOPE], $deadline);

        return ['access_token' => self::accessToken($answer), 'refresh_token' => self::token($answer, 'refresh_token')];
    }

    public function target(MailAccount $account, string $username, float $deadline): MailboxTarget
    {
        $refreshToken = $account->auth === MailAccount::AUTH_MICROSOFT ? $account->plainSecret() : null;
        $user = $username !== '' ? $username : (string) $account->ms_account;
        if ($refreshToken === null || $account->ms_client_id === null || $account->ms_tenant === null || $user === '') {
            throw new MailboxException('reconnect_required');
        }

        try {
            $tokens = $this->refresh($account->ms_tenant, $account->ms_client_id, $refreshToken, $deadline);
        } catch (MailboxException $e) {
            if ($e->error === 'reconnect_required' && ! MailAccounts::dropToken($account)) {
                throw new MailboxChanged(false);
            }

            throw $e;
        }
        if ($tokens['refresh_token'] !== null && $tokens['refresh_token'] !== $refreshToken) {
            MailAccounts::rotateToken($account, $tokens['refresh_token']);
        }

        $test = self::testEndpoints($account->ms_tenant);

        return $test === null
            ? MailboxTarget::microsoft($user, $tokens['access_token'])
            : MailboxTarget::microsoftTest($test['imap_host'], $test['imap_port'], $user, $tokens['access_token']);
    }

    private static function checkIds(string $tenant, string $clientId): void
    {
        if (! MailboxNames::validTenant($tenant) || ! MailboxNames::validClientId($clientId) || (self::testTenant($tenant) && self::testEndpoints($tenant) === null)) {
            throw new MailboxException('ms_sign_in_failed');
        }
    }

    /**
     * @param  array<string, string>  $form
     * @return array<mixed>
     */
    private function post(string $tenant, #[SensitiveParameter] array $form, float $deadline): array
    {
        $url = self::endpoint($tenant, 'token');
        $left = min((float) config('contexico.mail.token_timeout'), $deadline - microtime(true));
        if ($left <= 0) {
            throw new MailboxException('timeout');
        }

        $limit = new BoundedBody(self::MAX_RESPONSE_BYTES);
        $sink = new class(Utils::streamFor(''), $limit) implements StreamInterface
        {
            use StreamDecoratorTrait;

            public function __construct(private StreamInterface $stream, private readonly BoundedBody $limit) {}

            public function write(string $string): int
            {
                return $this->limit->accept(strlen($string)) ? $this->stream->write($string) : 0;
            }
        };

        try {
            $response = Http::asForm()->withOptions(['allow_redirects' => false, 'sink' => $sink])->timeout($left)->connectTimeout($left)
                ->withHeaders(['Accept' => 'application/json', 'User-Agent' => 'Contexico-Mail/'.config('contexico.version')])
                ->post($url, $form);
        } catch (ConnectionException $e) {
            throw new MailboxException($limit->exceeded ? 'server_error' : (str_contains(strtolower($e->getMessage()), 'timed out') ? 'timeout' : 'connect_failed'));
        } catch (Throwable) {
            throw new MailboxException('server_error');
        }

        $status = $response->status();
        $answer = $limit->exceeded ? null : self::json($response);
        if ($status >= 200 && $status < 300 && $answer !== null) {
            return $answer;
        }
        if ($status === 408) {
            throw new MailboxException('timeout');
        }
        if ($status >= 400 && $status < 500 && $status !== 429 && is_string($answer['error'] ?? null)) {
            throw new MailboxException(self::errorCode($answer['error'], self::codes($answer['error_codes'] ?? null)));
        }

        throw new MailboxException('server_error');
    }

    /**
     * @return array<mixed>|null
     */
    private static function json(Response $response): ?array
    {
        $stream = $response->toPsrResponse()->getBody();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        $content = '';
        while (strlen($content) <= self::MAX_RESPONSE_BYTES && ! $stream->eof()) {
            $chunk = $stream->read(self::MAX_RESPONSE_BYTES + 1 - strlen($content));
            if ($chunk === '') {
                break;
            }
            $content .= $chunk;
        }
        if (strlen($content) > self::MAX_RESPONSE_BYTES) {
            return null;
        }
        $answer = json_decode($content, true);

        return is_array($answer) && ! array_is_list($answer) ? $answer : null;
    }

    /**
     * @return list<int>
     */
    private static function codes(mixed $codes): array
    {
        $numbers = [];
        foreach (is_array($codes) ? $codes : [] as $code) {
            if (is_int($code) || (is_string($code) && $code !== '' && ctype_digit($code))) {
                $numbers[] = (int) $code;
            }
        }

        return $numbers;
    }

    /**
     * @param  array<mixed>  $answer
     */
    private static function accessToken(array $answer): string
    {
        $type = $answer['token_type'] ?? 'Bearer';
        $token = self::token($answer, 'access_token');

        return $token !== null && is_string($type) && strcasecmp($type, 'Bearer') === 0 ? $token : throw new MailboxException('server_error');
    }

    /**
     * @param  array<mixed>  $answer
     */
    private static function token(array $answer, string $key): ?string
    {
        $token = $answer[$key] ?? null;

        return is_string($token) && trim($token) !== '' && MailboxNames::validCredential($token) ? $token : null;
    }

    private static function account(mixed $idToken, string $clientId, string $tenant): string
    {
        $parts = is_string($idToken) ? explode('.', $idToken) : [];
        $payload = count($parts) === 3 ? base64_decode(strtr($parts[1], '-_', '+/'), true) : false;
        $claims = is_string($payload) ? json_decode($payload, true) : null;
        if (! is_array($claims)) {
            throw new MailboxException('ms_sign_in_failed');
        }

        $audience = $claims['aud'] ?? null;
        $audiences = is_array($audience) ? $audience : [$audience];
        $forClient = in_array(true, array_map(fn (mixed $aud): bool => is_string($aud) && strcasecmp($aud, $clientId) === 0, $audiences), true);
        $expires = $claims['exp'] ?? null;
        $tid = $claims['tid'] ?? null;
        $inTenant = ! MailboxNames::validClientId($tenant) || (is_string($tid) && strcasecmp($tid, $tenant) === 0);
        if (! $forClient || ! (is_int($expires) || is_float($expires)) || $expires <= time() || ! $inTenant) {
            throw new MailboxException('ms_sign_in_failed');
        }

        foreach (['preferred_username', 'email'] as $claim) {
            $name = $claims[$claim] ?? null;
            if (is_string($name) && trim($name) !== '' && mb_strlen($name) <= self::ACCOUNT_MAX_LENGTH && MailboxNames::validCredential($name)) {
                return trim($name);
            }
        }

        throw new MailboxException('ms_sign_in_failed');
    }

    private static function loopbackUrl(string $url): bool
    {
        return preg_match(self::LOOPBACK_URL, $url, $match) === 1 && (($match['port'] ?? '') === '' || self::validPort($match['port']));
    }

    private static function validPort(string $port): bool
    {
        return (int) $port >= 1 && (int) $port <= 65535;
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
