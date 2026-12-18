<?php

namespace App\MailImport;

use App\Models\MailAccount;
use App\Webhooks\AddressGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Lang;

/**
 * The own error codes of mailboxes and their texts (milestone 30, T5): an answer of the API, the screen and the audit
 * carry only these codes and the texts of the language files, never the text of a server, of the library or of an
 * exception, and never an address.
 */
final class MailboxErrors
{
    /**
     * Every code of a failure of a mailbox (a refused setting, a failed test or run) an answer can carry; the codes
     * about the request itself (mailbox_gone, mailbox_changed, mailbox_disabled, test_running) are not among them.
     */
    public const CODES = ['connect_failed', 'tls_failed', 'login_failed', 'folder_missing', 'invalid_folder', 'blocked_address', 'insecure_remote', 'secret_required', 'secret_unreadable', 'storage_unavailable', 'action_failed', 'timeout', 'server_error',
        'reconnect_required', 'ms_access_denied', 'ms_sign_in_failed', 'ms_consent_required', 'ms_redirect_mismatch', 'ms_app_not_found', 'ms_wrong_platform', 'ms_cancelled', 'ms_state_invalid', 'session_expired', 'ms_https_required', 'ms_wrong_origin'];

    /**
     * The hint to a refused login with a secret that has characters outside ASCII (P0-R4); the code stays login_failed.
     */
    public const HINT_NON_ASCII_SECRET = 'non_ascii_secret';

    /**
     * The hint that goes with an error, or null (P0-R4): non_ascii_secret only for login_failed and only when the
     * secret used has a character outside ASCII. $nonAscii asks MailAccount::hasNonAscii() or secretHasNonAscii() and
     * is called only for login_failed, so no other error decrypts the secret.
     *
     * @param  callable(): bool  $nonAscii
     */
    public static function hint(?string $code, callable $nonAscii): ?string
    {
        return $code === 'login_failed' && $nonAscii() ? self::HINT_NON_ASCII_SECRET : null;
    }

    /**
     * The text of a hint in the current language.
     */
    public static function hintMessage(string $hint): string
    {
        return (string) __('dms.inbox.import.mailboxes.hints.'.$hint);
    }

    /**
     * The text of a code in the current language. A blocked address of the local network or of this computer tells
     * the administrator about the option of the mailbox; one of the ranges that are never allowed does not. A mailbox
     * of Microsoft 365 takes the text of errors_microsoft when the code has one there; it has no such option, so its
     * blocked address of the local network or of this computer points to the DNS and the proxy instead.
     */
    public static function message(string $code, ?string $addressClass = null, ?string $auth = null): string
    {
        $key = $code === 'blocked_address' && in_array($addressClass, [AddressGuard::CLASS_PRIVATE, AddressGuard::CLASS_LOOPBACK], true) ? 'blocked_private' : $code;
        if ($auth === MailAccount::AUTH_MICROSOFT && Lang::has('dms.inbox.import.mailboxes.errors_microsoft.'.$key)) {
            return (string) __('dms.inbox.import.mailboxes.errors_microsoft.'.$key);
        }

        return Lang::has('dms.inbox.import.mailboxes.errors.'.$key) ? (string) __('dms.inbox.import.mailboxes.errors.'.$key) : $code;
    }

    /**
     * The answer 422 with the code: the text as the message and as a validation error of $field, and an error object
     * with the code, the text and, when there is one, the hint, so the form marks the field and a client can tell the
     * cases apart.
     */
    public static function unprocessable(string $code, string $field, ?string $addressClass = null, ?string $hint = null, ?string $auth = null): JsonResponse
    {
        $message = self::message($code, $addressClass, $auth);
        $error = ['code' => $code, 'message' => $message];
        if ($hint !== null) {
            $error += ['hint' => $hint, 'hint_message' => self::hintMessage($hint)];
        }

        return response()->json(['message' => $message, 'errors' => [$field => [$message]], 'error' => $error], 422);
    }
}
