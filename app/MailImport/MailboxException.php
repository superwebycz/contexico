<?php

namespace App\MailImport;

use RuntimeException;

/**
 * A failure of a mailbox connection (milestone 30, T3, T5). It carries only an own error code and, when known, the
 * class of the address (public, private, loopback) for the audit of a test. The message is the code itself and
 * there is never a previous exception: the text of a server or of the library (addresses, the answer of the server)
 * and its call stack never reach a log, an answer or the audit.
 */
final class MailboxException extends RuntimeException
{
    /**
     * The codes the adapter, MailboxFetch (storage_unavailable), the sign-in with Microsoft 365 and the writers of its
     * token throw, all of them in MailboxErrors::CODES, the codes an answer of the API or the screen shows.
     */
    public const CODES = ['connect_failed', 'tls_failed', 'login_failed', 'folder_missing', 'invalid_folder', 'blocked_address', 'insecure_remote', 'storage_unavailable', 'action_failed', 'timeout', 'server_error',
        'reconnect_required', 'ms_access_denied', 'ms_sign_in_failed', 'ms_consent_required', 'ms_redirect_mismatch', 'ms_app_not_found', 'ms_wrong_platform'];

    /**
     * @param  string  $error  one of CODES, or secret_unreadable of a failed test (MailAccounts::update())
     * @param  string|null  $addressClass  the class of the address the failure happened at, null before any address
     */
    public function __construct(public readonly string $error, public readonly ?string $addressClass = null)
    {
        parent::__construct($error);
    }
}
