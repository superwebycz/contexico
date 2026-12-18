<?php

namespace App\MailImport;

use App\Audit\AuditLog;
use App\Enums\AuditEventType;
use App\Models\MailAccount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use SensitiveParameter;
use Throwable;

/**
 * Test connection of a mailbox (milestone 30, refinements 1, 4 and 5, T10): synchronously in the request, one address
 * waits at most test_timeout for the connection and everything ends at the absolute deadline test_total_seconds. The
 * test logs in, lists the folders and checks that the watched folder exists; nothing is saved and nothing in the
 * mailbox changes. Every test is audited as mailbox.tested with the id of the mailbox, the result, the code and the
 * class of the address (public, private, loopback), never the address, the user name or the secret. One
 * administrator runs one test at a time. Switching a mailbox on runs the same test.
 */
final class MailboxConnectionCheck
{
    /**
     * The prefix of the lock of one administrator; the id of the user follows.
     */
    public const LOCK = 'contexico:mailbox-test:';

    /**
     * Receives the client of the mail server and the audit log of the tests.
     */
    public function __construct(private readonly MailboxClient $client, private readonly AuditLog $audit, private readonly MicrosoftSignIn $signIn) {}

    /**
     * Runs one test and audits it. A secret that cannot be read (null) ends with secret_unreadable without any
     * connection. A mailbox of Microsoft 365 ignores $secret: the test refreshes the stored token of $account once
     * (MicrosoftSignIn::target()) and never sends a password or the refresh token to the mail server.
     *
     * @param  array{auth: string, host: string, port: int, encryption: string, private_network: bool, username: string, ms_client_id: string|null, ms_tenant: string|null, folder: string}  $settings
     * @return array{ok: bool, error: string|null, address_class: string|null, folders: list<string>|null}
     *
     * @throws MailboxTestRunning when the administrator already runs a test
     */
    public function run(Request $request, ?MailAccount $account, array $settings, #[SensitiveParameter] ?string $secret, ?float $deadline = null): array
    {
        $lock = Cache::lock(self::LOCK.$request->user()?->getAuthIdentifier(), (int) config('contexico.mail.test_total_seconds'));
        if (! $lock->get()) {
            throw new MailboxTestRunning;
        }

        try {
            $result = $secret === null && $settings['auth'] !== MailAccount::AUTH_MICROSOFT
                ? ['ok' => false, 'error' => 'secret_unreadable', 'address_class' => null, 'folders' => null]
                : $this->connect($account, $settings, $secret, $deadline);
            $this->audit->recordMailbox($request, AuditEventType::MailboxTested, $account, ['ok' => $result['ok'], 'error' => $result['error'], 'address_class' => $result['address_class']]);

            return $result;
        } finally {
            $lock->release();
        }
    }

    /**
     * Connects, lists the folders (at most folders_max) and reads the status of the watched folder. A missing watched
     * folder still returns the list, so the administrator can pick the right one. Any other failure than an own code
     * is server_error; only its class is logged.
     *
     * @param  array{auth: string, host: string, port: int, encryption: string, private_network: bool, username: string, ms_client_id: string|null, ms_tenant: string|null, folder: string}  $settings
     * @return array{ok: bool, error: string|null, address_class: string|null, folders: list<string>|null}
     */
    private function connect(?MailAccount $account, array $settings, #[SensitiveParameter] ?string $secret, ?float $deadline): array
    {
        $class = null;
        $folders = null;

        try {
            $deadline = min(microtime(true) + (int) config('contexico.mail.test_total_seconds'), $deadline ?? INF);
            $target = $this->target($account, $settings, $secret, $deadline);
            $class = $this->client->connect($target, (int) config('contexico.mail.test_timeout'), $deadline);
            $folders = array_slice($this->client->folders(), 0, (int) config('contexico.mail.folders_max'));
            $this->client->status($settings['folder']);

            return ['ok' => true, 'error' => null, 'address_class' => $class, 'folders' => $folders];
        } catch (MailboxException $e) {
            return ['ok' => false, 'error' => $e->error, 'address_class' => $e->addressClass ?? $class, 'folders' => $e->error === 'folder_missing' ? $folders : null];
        } catch (MailboxChanged) {
            return ['ok' => false, 'error' => 'server_error', 'address_class' => $class, 'folders' => null];
        } catch (Throwable $e) {
            Log::warning('A test of a mailbox connection failed unexpectedly', ['mailbox_id' => $account?->id, 'exception' => $e::class]);

            return ['ok' => false, 'error' => 'server_error', 'address_class' => $class, 'folders' => null];
        } finally {
            $this->client->close();
        }
    }

    /**
     * @param  array{auth: string, host: string, port: int, encryption: string, private_network: bool, username: string, ms_client_id: string|null, ms_tenant: string|null, folder: string}  $settings
     */
    private function target(?MailAccount $account, array $settings, #[SensitiveParameter] ?string $secret, float $deadline): MailboxTarget
    {
        if ($settings['auth'] !== MailAccount::AUTH_MICROSOFT) {
            return new MailboxTarget($settings['host'], $settings['port'], $settings['encryption'], $settings['private_network'], $settings['username'], (string) $secret);
        }
        if ($account === null || $account->auth !== MailAccount::AUTH_MICROSOFT || MailAccounts::disconnects($settings, $account)) {
            throw new MailboxException('reconnect_required');
        }

        return $this->signIn->target($account, $settings['username'], $deadline);
    }
}
