<?php

namespace App\MailImport;

use App\Models\MailAccount;
use Illuminate\Http\Request;

final class MicrosoftConnection
{
    public const PENDING = 'mail_oauth.pending';

    public const PENDING_SECONDS = 600;

    public const COMPLETE_SECONDS = 30;

    public const CANCELLED_AADSTS = 65004;

    public const CODE_MAX_LENGTH = 16384;

    private const STATE_BYTES = 32;

    private const ERROR = '/^[a-z_]{1,64}$/D';

    private const AADSTS_MAX = 999999999;

    public function __construct(private readonly MicrosoftSignIn $signIn, private readonly MailAccounts $accounts, private readonly MailboxConnectionCheck $check) {}

    /**
     * @throws MailboxException
     * @throws MailboxChanged
     */
    public function start(Request $request, MailAccount $account): string
    {
        if ($account->auth !== MailAccount::AUTH_MICROSOFT || $account->ms_client_id === null || $account->ms_tenant === null) {
            throw new MailboxChanged(false);
        }
        $redirect = MicrosoftSignIn::redirectUri();
        if (! MicrosoftSignIn::allowsRedirect($redirect)) {
            throw new MailboxException('ms_https_required');
        }
        if (! $request->hasSession() || MicrosoftSignIn::appOrigin() !== strtolower($request->getSchemeAndHttpHost())) {
            throw new MailboxException('ms_wrong_origin');
        }

        $state = rtrim(strtr(base64_encode(random_bytes(self::STATE_BYTES)), '+/', '-_'), '=');
        $verifier = MicrosoftSignIn::verifier();
        $url = $this->signIn->authorizeUrl($account->ms_tenant, $account->ms_client_id, $redirect, $state, MicrosoftSignIn::challenge($verifier));
        $request->session()->put(self::PENDING, ['mailbox_id' => $account->id, 'user_id' => $request->user()?->getAuthIdentifier(), ...MailAccounts::signInState($account),
            'state' => $state, 'verifier' => $verifier, 'redirect_uri' => $redirect, 'started_at' => now()->getTimestamp()]);

        return $url;
    }

    /**
     * @return array{ok: bool, error: string|null, aadsts: int|null, mailbox: MailAccount|null, test: array{ok: bool, error: string|null, address_class: string|null}|null}
     */
    public function complete(Request $request): array
    {
        $deadline = microtime(true) + self::COMPLETE_SECONDS;
        $pending = self::pending($request->hasSession() ? $request->session()->pull(self::PENDING) : null);
        $own = $pending !== null && $pending['user_id'] === $request->user()?->getAuthIdentifier();
        $state = $request->input('state');
        if ($pending === null || ! $own || ! self::fresh($pending['started_at']) || ! is_string($state) || ! hash_equals($pending['state'], $state)) {
            return $this->refuse($request, $own && $pending !== null ? MailAccount::withTrashed()->find($pending['mailbox_id']) : null, 'ms_state_invalid');
        }

        $account = MailAccount::query()->find($pending['mailbox_id']);
        if ($account === null) {
            return $this->refuse($request, MailAccount::withTrashed()->find($pending['mailbox_id']), 'mailbox_gone');
        }
        $expected = ['ms_client_id' => $pending['ms_client_id'], 'ms_tenant' => $pending['ms_tenant'], 'username' => $pending['username']];
        if ($account->auth !== MailAccount::AUTH_MICROSOFT || MailAccounts::signInState($account) !== $expected) {
            return $this->refuse($request, $account, 'mailbox_changed');
        }

        $aadsts = self::aadsts($request->input('aadsts'));
        $error = $request->input('error');
        if ($error !== null) {
            return $this->refuse($request, $account, self::returnedError($error, $aadsts), $aadsts);
        }
        $code = $request->input('code');
        if (! is_string($code) || $code === '' || strlen($code) > self::CODE_MAX_LENGTH) {
            return $this->refuse($request, $account, 'ms_sign_in_failed');
        }

        try {
            $tokens = $this->signIn->exchange($pending['ms_tenant'], $pending['ms_client_id'], $code, $pending['verifier'], $pending['redirect_uri'], $deadline);
            $stored = $this->accounts->storeToken($request, $account->id, $expected, $tokens['refresh_token'], $tokens['account']);
        } catch (MailboxException $e) {
            return $this->refuse($request, $account, $e->error);
        } catch (MailboxChanged $e) {
            return $this->refuse($request, MailAccount::withTrashed()->find($account->id), $e->code());
        }

        [$mailbox, $test] = $this->test($request, $stored, $deadline);

        return ['ok' => true, 'error' => null, 'aadsts' => null, 'mailbox' => $mailbox, 'test' => $test];
    }

    /**
     * @return array{0: MailAccount, 1: array{ok: bool, error: string|null, address_class: string|null}}
     */
    private function test(Request $request, MailAccount $account, float $deadline): array
    {
        try {
            $result = $this->check->run($request, $account, MailAccounts::settingsOf($account), null, $deadline);
        } catch (MailboxTestRunning) {
            return [$account, ['ok' => false, 'error' => 'test_running', 'address_class' => null]];
        }
        if (! $result['ok']) {
            return [$account, ['ok' => false, 'error' => $result['error'] ?? 'server_error', 'address_class' => $result['address_class']]];
        }

        try {
            return [$this->accounts->switchOnConnected($request, $account), ['ok' => true, 'error' => null, 'address_class' => $result['address_class']]];
        } catch (MailboxChanged $e) {
            return [$account, ['ok' => false, 'error' => $e->code(), 'address_class' => null]];
        }
    }

    /**
     * @return array{ok: false, error: string, aadsts: int|null, mailbox: MailAccount|null, test: null}
     */
    private function refuse(Request $request, ?MailAccount $account, string $error, ?int $aadsts = null): array
    {
        $this->accounts->recordConnectFailure($request, $account, in_array($error, ['mailbox_gone', 'mailbox_changed'], true) ? 'ms_state_invalid' : $error);

        return ['ok' => false, 'error' => $error, 'aadsts' => $aadsts, 'mailbox' => $account !== null && ! $account->trashed() && ! in_array($error, ['ms_state_invalid', 'mailbox_gone'], true) ? $account : null, 'test' => null];
    }

    private static function fresh(int $startedAt): bool
    {
        $age = now()->getTimestamp() - $startedAt;

        return $age >= 0 && $age <= self::PENDING_SECONDS;
    }

    private static function aadsts(mixed $value): ?int
    {
        if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
            return null;
        }
        $number = (int) $value;

        return $number >= 1 && $number <= self::AADSTS_MAX ? $number : null;
    }

    private static function returnedError(mixed $error, ?int $aadsts): string
    {
        if (! is_string($error) || preg_match(self::ERROR, $error) !== 1) {
            return 'ms_sign_in_failed';
        }
        if ($aadsts !== null && isset(MicrosoftSignIn::AADSTS_CODES[$aadsts])) {
            return MicrosoftSignIn::AADSTS_CODES[$aadsts];
        }
        if ($aadsts === self::CANCELLED_AADSTS || $error === 'access_denied') {
            return 'ms_cancelled';
        }
        $code = MicrosoftSignIn::errorCode($error, []);

        return $code === 'reconnect_required' ? 'ms_sign_in_failed' : $code;
    }

    /**
     * @return array{mailbox_id: int, user_id: int|string, ms_client_id: string, ms_tenant: string, username: string, state: string, verifier: string, redirect_uri: string, started_at: int}|null
     */
    private static function pending(mixed $pending): ?array
    {
        if (! is_array($pending) || ! is_int($pending['mailbox_id'] ?? null) || ! is_int($pending['started_at'] ?? null)) {
            return null;
        }
        $user = $pending['user_id'] ?? null;
        $texts = [];
        foreach (['ms_client_id', 'ms_tenant', 'username', 'state', 'verifier', 'redirect_uri'] as $key) {
            $value = $pending[$key] ?? null;
            if (! is_string($value)) {
                return null;
            }
            $texts[$key] = $value;
        }
        if ((! is_int($user) && ! is_string($user)) || $texts['state'] === '' || $texts['verifier'] === '') {
            return null;
        }

        return ['mailbox_id' => $pending['mailbox_id'], 'user_id' => $user, 'ms_client_id' => $texts['ms_client_id'], 'ms_tenant' => $texts['ms_tenant'], 'username' => $texts['username'],
            'state' => $texts['state'], 'verifier' => $texts['verifier'], 'redirect_uri' => $texts['redirect_uri'], 'started_at' => $pending['started_at']];
    }
}
