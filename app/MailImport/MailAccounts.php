<?php

namespace App\MailImport;

use App\Audit\AuditLog;
use App\Enums\AuditEventType;
use App\Enums\InboxError;
use App\Enums\InboxItemStatus;
use App\Inbox\InboxImporter;
use App\Models\InboxItem;
use App\Models\MailAccount;
use App\Models\MailMessage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * The mailboxes of the import from email in the administration (milestone 30, T3, T13, refinements 1 and 11): adding,
 * changing, switching on and off, and deleting, each with its audit. A new mailbox is saved switched off; it is
 * switched on only after a successful test of the connection with the target it will use. The secret is written
 * encrypted and never returned; a deleted mailbox keeps its row without the secret for the labels of its items.
 */
final class MailAccounts
{
    /**
     * The settings of a mailbox an administrator chooses, the secret apart.
     */
    public const FIELDS = ['name', 'auth', 'host', 'port', 'encryption', 'private_network', 'username', 'ms_client_id', 'ms_tenant', 'folder', 'after_action', 'processed_folder', 'enabled'];

    /**
     * The settings that decide where the secret goes (T3): changing any of them needs the secret typed again, so a
     * stored password never leaves for another server; a change of the sign-in type, the application or the directory
     * of Microsoft 365 removes the stored secret or token (SIGN_IN_FIELDS).
     */
    public const TARGET_FIELDS = ['auth', 'host', 'port', 'encryption', 'username', 'ms_client_id', 'ms_tenant'];

    public const SIGN_IN_FIELDS = ['auth', 'ms_client_id', 'ms_tenant'];

    /**
     * The columns that name the account the mailbox reads (CP-196): a change of any of them may point the same
     * folder, UIDVALIDITY and UID at the messages of somebody else, so it starts a new epoch of the records in the same
     * transaction (repoint()). Name, folder, action after processing, the option of the local network and the secret
     * keep the epoch.
     */
    public const EPOCH_FIELDS = ['auth', 'host', 'port', 'encryption', 'username', 'ms_client_id', 'ms_tenant'];

    /**
     * The default port of each encryption (T14).
     */
    public const DEFAULT_PORTS = [MailAccount::ENCRYPTION_SSL => 993, MailAccount::ENCRYPTION_STARTTLS => 143, MailAccount::ENCRYPTION_NONE => 143];

    /**
     * Receives the audit log and the connection check that every change of a mailbox uses.
     */
    public function __construct(private readonly AuditLog $audit, private readonly MailboxConnectionCheck $check) {}

    /**
     * The fixed limits the section of mailboxes names in one sentence (refinement 3); sizes in whole MB.
     *
     * @return array{fetch_minutes: int, messages_per_run: int, attachments_per_message: int, mime_depth: int, attachment_mb: int, message_mb: int}
     */
    public static function limits(): array
    {
        return [
            'fetch_minutes' => (int) config('contexico.mail.fetch_minutes'),
            'messages_per_run' => (int) config('contexico.mail.messages_per_run'),
            'attachments_per_message' => (int) config('contexico.mail.attachments_per_message'),
            'mime_depth' => (int) config('contexico.mail.mime_depth'),
            'attachment_mb' => (int) round((int) config('contexico.documents.max_file_size_kb') / 1024),
            'message_mb' => (int) round((int) config('contexico.mail.message_max_bytes') / 1048576),
        ];
    }

    /**
     * The count of the items of a mailbox that are still being taken over, as "importing" (refinement 11), for
     * withCount() and loadCount().
     *
     * @return array<string, callable(Builder<InboxItem>): mixed>
     */
    public static function importingCount(): array
    {
        return ['inboxItems as importing' => fn (Builder $query) => $query->where('status', InboxItemStatus::Importing->value)];
    }

    /**
     * The settings of a new mailbox before the administrator's choices: password, SSL/TLS, the folder INBOX and a move
     * to the default folder after processing.
     *
     * @return array{name: string, auth: string, host: string, port: int|null, encryption: string, private_network: bool, username: string, ms_client_id: string|null, ms_tenant: string|null, folder: string, after_action: string, processed_folder: string|null, enabled: bool}
     */
    public static function defaults(): array
    {
        return ['name' => '', 'auth' => MailAccount::AUTH_PASSWORD, 'host' => '', 'port' => null, 'encryption' => MailAccount::ENCRYPTION_SSL, 'private_network' => false, 'username' => '',
            'ms_client_id' => null, 'ms_tenant' => null, 'folder' => MailAccount::DEFAULT_FOLDER, 'after_action' => MailAccount::AFTER_MOVE, 'processed_folder' => null, 'enabled' => false];
    }

    /**
     * The stored settings of a mailbox in the shape of defaults().
     *
     * @return array{name: string, auth: string, host: string, port: int, encryption: string, private_network: bool, username: string, ms_client_id: string|null, ms_tenant: string|null, folder: string, after_action: string, processed_folder: string|null, enabled: bool}
     */
    public static function settingsOf(MailAccount $account): array
    {
        return ['name' => $account->name, 'auth' => $account->auth, 'host' => $account->host, 'port' => $account->port, 'encryption' => $account->encryption, 'private_network' => $account->private_network,
            'username' => $account->username, 'ms_client_id' => $account->ms_client_id, 'ms_tenant' => $account->ms_tenant, 'folder' => $account->folder, 'after_action' => $account->after_action,
            'processed_folder' => $account->processed_folder, 'enabled' => $account->enabled];
    }

    /**
     * @return array{ms_client_id: string|null, ms_tenant: string|null, username: string}
     */
    public static function signInState(MailAccount $account): array
    {
        return ['ms_client_id' => $account->ms_client_id, 'ms_tenant' => $account->ms_tenant, 'username' => $account->username];
    }

    /**
     * Whether the settings send the secret somewhere else than the stored mailbox does (T3).
     *
     * @param  array<string, mixed>  $settings
     */
    public static function targetChanged(array $settings, MailAccount $account): bool
    {
        return self::changedFields($settings, self::settingsOf($account), self::TARGET_FIELDS) !== [];
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    public static function disconnects(array $settings, MailAccount $account): bool
    {
        return self::changedFields($settings, self::settingsOf($account), self::SIGN_IN_FIELDS) !== [];
    }

    /**
     * The fields of $names whose value in $settings differs from the stored one, in the order of $names; a field one
     * side lacks counts as null.
     *
     * @param  array<string, mixed>  $settings
     * @param  array<string, mixed>  $stored
     * @param  list<string>  $names
     * @return list<string>
     */
    private static function changedFields(array $settings, array $stored, array $names): array
    {
        return array_values(array_filter($names, fn (string $field): bool => ($settings[$field] ?? null) !== ($stored[$field] ?? null)));
    }

    /**
     * Whether saving the settings needs a successful test first (refinement 1): the mailbox ends switched on and it was
     * off, or what the scheduler would use changes (target, secret, watched folder, the option of the local network).
     *
     * @param  array<string, mixed>  $settings
     */
    public static function needsTest(array $settings, MailAccount $account, bool $newSecret): bool
    {
        return $settings['enabled'] === true
            && (! $account->enabled || $newSecret || $settings['folder'] !== $account->folder || $settings['private_network'] !== $account->private_network || self::targetChanged($settings, $account));
    }

    /**
     * Adds a switched-off mailbox. Its fixed lower bound is the day of adding minus lookback_days (R4); a mailbox added
     * again under the same name is a new one with a new bound.
     *
     * @param  array{name: string, auth: string, host: string, port: int, encryption: string, private_network: bool, username: string, ms_client_id: string|null, ms_tenant: string|null, folder: string, after_action: string, processed_folder: string|null, enabled: bool}  $settings
     */
    public function create(Request $request, array $settings, #[SensitiveParameter] ?string $secret): MailAccount
    {
        return DB::transaction(function () use ($request, $settings, $secret): MailAccount {
            $account = new MailAccount;
            $account->forceFill([...$settings, 'enabled' => false, 'fetch_from' => now()->subDays((int) config('contexico.mail.lookback_days'))->toDateString(), 'created_by' => $request->user()?->getAuthIdentifier()]);
            $account->secret = $settings['auth'] === MailAccount::AUTH_MICROSOFT ? null : $secret;
            $account->save();
            $this->audit->recordMailbox($request, AuditEventType::MailboxCreated, $account);

            return $account;
        });
    }

    /**
     * Changes a mailbox. When the result needs a test (needsTest()), the test runs first with the new settings and the
     * new or the stored secret; when it fails nothing is saved. The audit names the changed fields and whether the
     * secret was set, changed or removed, never a value. The fixed lower bound never changes.
     *
     * @param  array{name: string, auth: string, host: string, port: int, encryption: string, private_network: bool, username: string, ms_client_id: string|null, ms_tenant: string|null, folder: string, after_action: string, processed_folder: string|null, enabled: bool}  $settings
     *
     * @throws MailboxException the code of the failed test
     * @throws MailboxTestRunning when the administrator already runs a test
     * @throws MailboxChanged when another administrator deleted or changed the mailbox meanwhile
     */
    public function update(Request $request, MailAccount $account, array $settings, #[SensitiveParameter] ?string $secret): MailAccount
    {
        $secret = $settings['auth'] === MailAccount::AUTH_MICROSOFT ? null : $secret;
        if (self::disconnects($settings, $account)) {
            $settings['enabled'] = false;
        }
        if (self::needsTest($settings, $account, $secret !== null)) {
            $result = $this->check->run($request, $account, $settings, $secret ?? ($account->auth === MailAccount::AUTH_PASSWORD ? $account->plainSecret() : null));
            if (! $result['ok']) {
                throw new MailboxException($result['error'] ?? 'server_error', $result['address_class']);
            }
        }

        return DB::transaction(function () use ($request, $account, $settings, $secret): MailAccount {
            $current = self::lockUnchanged($account);
            if ($settings['auth'] === MailAccount::AUTH_MICROSOFT && $settings['enabled'] && ! $current->enabled && $current->secretState() !== MailAccount::SECRET_SET) {
                throw new MailboxException('reconnect_required');
            }
            $fields = self::changedFields($settings, self::settingsOf($current), self::FIELDS);
            $disconnect = self::disconnects($settings, $current);
            $stored = $current->getRawOriginal('secret');
            $secretChange = match (true) {
                $secret !== null => $stored === null ? 'set' : 'changed',
                $disconnect && $stored !== null => 'removed',
                default => null,
            };

            $current->forceFill($settings);
            if ($disconnect) {
                $current->forceFill(['secret' => null, 'enabled' => false, 'ms_account' => null, 'ms_connected_at' => null]);
            }
            if ($secret !== null) {
                $current->secret = $secret;
            }
            self::repoint($current);
            if ($fields !== [] || $secretChange !== null) {
                self::retryActions($current);
                $this->audit->recordMailbox($request, AuditEventType::MailboxUpdated, $current, ['fields' => $fields, 'secret' => $secretChange]);
            }

            return $current;
        });
    }

    /**
     * The row of the mailbox read again and locked for the rest of the transaction. The request decided on $account as
     * it was read at its start, and a test of the connection ran on it for up to test_total_seconds without a lock; a
     * row deleted since, or with other settings or another stored secret, saves nothing (MailboxChanged), so a deleted
     * mailbox never gets a secret back and a mailbox is never switched on for a target that was not tested (T3,
     * refinements 1 and 11). A mailbox of Microsoft 365 compares its last connection instead of the stored token,
     * which a run or a test may rotate meanwhile (milestone 33, T4).
     *
     * @throws MailboxChanged
     */
    private static function lockUnchanged(MailAccount $account): MailAccount
    {
        $current = MailAccount::query()->lockForUpdate()->find($account->id) ?? throw new MailboxChanged(true);
        $kept = $account->auth === MailAccount::AUTH_MICROSOFT ? ['ms_account', 'ms_connected_at'] : ['secret'];
        $raw = fn (MailAccount $row): array => array_map(fn (string $column): mixed => $row->getRawOriginal($column), $kept);
        if (self::settingsOf($current) !== self::settingsOf($account) || $raw($current) !== $raw($account)) {
            throw new MailboxChanged(false);
        }

        return $current;
    }

    /**
     * @param  array{ms_client_id: string|null, ms_tenant: string|null, username: string}  $expected
     */
    public function storeToken(Request $request, int $accountId, array $expected, #[SensitiveParameter] string $token, string $signedIn): MailAccount
    {
        if (trim($token) === '' || trim($signedIn) === '' || mb_strlen($signedIn) > 255 || ! MailboxNames::validCredential($signedIn)) {
            throw new MailboxException('ms_sign_in_failed');
        }

        return DB::transaction(function () use ($request, $accountId, $expected, $token, $signedIn): MailAccount {
            $current = MailAccount::query()->lockForUpdate()->find($accountId) ?? throw new MailboxChanged(true);
            $state = self::signInState($current);
            ksort($state);
            ksort($expected);
            if ($current->auth !== MailAccount::AUTH_MICROSOFT || $state !== $expected) {
                throw new MailboxChanged(false);
            }

            $current->secret = $token;
            $current->forceFill(['ms_account' => $signedIn, 'ms_connected_at' => now(), 'last_error' => null, 'last_error_at' => null, 'fetch_requested_at' => now()]);
            if ($current->username === '') {
                $current->username = $signedIn;
            }
            self::repoint($current);
            $this->audit->recordMailbox($request, AuditEventType::MailboxConnected, $current, ['ok' => true, 'error' => null]);

            return $current;
        });
    }

    public function recordConnectFailure(Request $request, ?MailAccount $account, string $error): void
    {
        $this->audit->recordMailbox($request, AuditEventType::MailboxConnected, $account, ['ok' => false, 'error' => in_array($error, MailboxErrors::CODES, true) ? $error : 'ms_sign_in_failed']);
    }

    /**
     * @throws MailboxChanged
     */
    public function switchOnConnected(Request $request, MailAccount $account): MailAccount
    {
        return DB::transaction(function () use ($request, $account): MailAccount {
            $current = self::lockUnchanged($account);
            if ($current->auth !== MailAccount::AUTH_MICROSOFT || $current->secretState() !== MailAccount::SECRET_SET) {
                throw new MailboxChanged(false);
            }
            if ($current->enabled) {
                return $current;
            }

            $current->forceFill(['enabled' => true])->save();
            self::retryActions($current);
            $this->audit->recordMailbox($request, AuditEventType::MailboxUpdated, $current, ['fields' => ['enabled'], 'secret' => null]);

            return $current;
        });
    }

    public static function rotateToken(MailAccount $account, #[SensitiveParameter] string $token): bool
    {
        $stored = $account->getRawOriginal('secret');
        if (trim($token) === '' || ! is_string($stored)) {
            return false;
        }
        $encrypted = MailAccount::currentEncrypter()->encrypt($token, false);

        return self::swapToken($account, $stored, $encrypted);
    }

    public static function dropToken(MailAccount $account): bool
    {
        $stored = $account->getRawOriginal('secret');

        return is_string($stored) && self::swapToken($account, $stored, null);
    }

    private static function swapToken(MailAccount $account, string $stored, ?string $encrypted): bool
    {
        $changed = DB::table('mail_accounts')->where('id', $account->id)->whereNull('deleted_at')->where('auth', MailAccount::AUTH_MICROSOFT)->where('secret', $stored)->update(['secret' => $encrypted]) === 1;
        if ($changed) {
            $account->setRawAttributes([...$account->getAttributes(), 'secret' => $encrypted]);
            $account->syncOriginalAttribute('secret');
        }

        return $changed;
    }

    /**
     * Saves the changed mailbox (CP-196). When a column of EPOCH_FIELDS changed, the epoch goes up by one in the same
     * transaction and what the records of the earlier epochs left open is closed (closeOpenWork()): the fetch reads the
     * records of the current epoch only, so a UID final under the old account never hides a message of the new one,
     * and the synthetic fingerprints of the new epoch never meet the old ones.
     */
    private static function repoint(MailAccount $account): void
    {
        $repointed = $account->isDirty(self::EPOCH_FIELDS);
        if ($repointed) {
            $account->epoch = $account->epoch + 1;
            self::forgetTarget($account);
        }
        $account->save();
        if ($repointed) {
            self::closeOpenWork($account);
        }
    }

    /**
     * What the records of a mailbox left open when it points at another account (a column of EPOCH_FIELDS changed,
     * T6, T8): under the same UIDVALIDITY and UID the new target may hold the message of somebody else. Its items still
     * being taken over fail with message_gone, its records still processing become gone and its actions still to run
     * are skipped, so no old number is ever finished or acted on in the new mailbox.
     */
    private static function closeOpenWork(MailAccount $account): void
    {
        $importer = app(InboxImporter::class);
        foreach (InboxItem::query()->where('mail_account_id', $account->id)->where('status', InboxItemStatus::Importing->value)->lockForUpdate()->get() as $item) {
            $importer->markFailed($item, InboxError::MessageGone, ['mail_account_id' => $account->id]);
        }
        MailMessage::query()->where('mail_account_id', $account->id)->where('outcome', MailMessage::OUTCOME_PROCESSING)
            ->update(['outcome' => MailMessage::OUTCOME_GONE, 'action' => MailMessage::ACTION_SKIPPED]);
        MailMessage::query()->where('mail_account_id', $account->id)->whereIn('outcome', [MailMessage::OUTCOME_IMPORTED, MailMessage::OUTCOME_FAILED])
            ->whereIn('action', [MailMessage::ACTION_NONE, MailMessage::ACTION_FAILED])->update(['action' => MailMessage::ACTION_SKIPPED]);
    }

    /**
     * Forgets what the runs of the old target said about a mailbox that starts a new epoch (CP-196 round 2): its notice
     * (action_failed, move_unsupported, renumbered) and its last error belong to another account, so neither is shown
     * until the first run of the new epoch writes its own. last_run_at, last_success_at and last_summary stay. Saved by
     * repoint().
     */
    private static function forgetTarget(MailAccount $account): void
    {
        $account->forceFill(['notice' => null, 'last_error' => null, 'last_error_at' => null]);
    }

    /**
     * Gives each action of the current epoch that failed for good (CP-196 round 2, MailboxFetch::lost(): its try ended
     * the session contexico.inbox.max_attempts times) one more try, when the administrator saves a changed mailbox or
     * asks to fetch now: the cause may be fixed meanwhile (another folder for the move, the action mark read, a repaired
     * server). The record goes back to one attempt below the limit, so the next run tries the action once and a try
     * that ends the session again gives it up at once: records whose cause is not fixed hold up the new messages of the
     * mailbox for one run each, never for max_attempts runs again. A refused action counts no attempt and needs nothing.
     */
    private static function retryActions(MailAccount $account): void
    {
        $limit = (int) config('contexico.inbox.max_attempts');
        MailMessage::query()->where('mail_account_id', $account->id)->where('epoch', $account->epoch)
            ->whereIn('outcome', [MailMessage::OUTCOME_IMPORTED, MailMessage::OUTCOME_FAILED])->where('action', MailMessage::ACTION_FAILED)
            ->where('attempts', '>=', $limit)->update(['attempts' => max(0, $limit - 1)]);
    }

    /**
     * Fetch now (refinement 5, T10): only a stamp on the switched-on mailbox, never a job of the queue; the next run of
     * the scheduler, within a minute, takes the mailbox because it was asked after its last run (MailFetcher::due()).
     * The audit has only the id of the mailbox. A switched-off mailbox is not stamped and gives null.
     *
     * @throws MailboxChanged when another administrator deleted the mailbox meanwhile
     */
    public function requestFetch(Request $request, MailAccount $account): ?MailAccount
    {
        return DB::transaction(function () use ($request, $account): ?MailAccount {
            $current = MailAccount::query()->lockForUpdate()->find($account->id) ?? throw new MailboxChanged(true);
            if (! $current->enabled) {
                return null;
            }
            $current->forceFill(['fetch_requested_at' => now()])->save();
            self::retryActions($current);
            $this->audit->recordMailbox($request, AuditEventType::MailboxFetchRequested, $current);

            return $current;
        });
    }

    /**
     * Deletes a mailbox (refinement 11, T3), in one transaction: the secret and the account signed in with Microsoft 365
     * are removed and the row is soft-deleted; its items still being taken over fail with message_gone, so none stays
     * "Being taken over" forever, and its records still processing are closed as gone. Items, their sender, subject and
     * the name of the mailbox stay, and so do the records; no foreign key is broken.
     *
     * @throws MailboxChanged when another administrator deleted the mailbox meanwhile
     */
    public function delete(Request $request, MailAccount $account): void
    {
        DB::transaction(function () use ($request, $account): void {
            $current = MailAccount::query()->lockForUpdate()->find($account->id) ?? throw new MailboxChanged(true);
            $current->forceFill(['secret' => null, 'enabled' => false, 'ms_account' => null, 'ms_connected_at' => null])->save();
            $current->delete();

            $orphans = InboxItem::query()->where('mail_account_id', $current->id)->where('status', InboxItemStatus::Importing->value)->lockForUpdate()->get();
            $importer = app(InboxImporter::class);
            foreach ($orphans as $item) {
                $importer->markFailed($item, InboxError::MessageGone);
            }
            MailMessage::query()->where('mail_account_id', $current->id)->where('outcome', MailMessage::OUTCOME_PROCESSING)
                ->update(['outcome' => MailMessage::OUTCOME_GONE, 'action' => MailMessage::ACTION_SKIPPED]);

            $this->audit->recordMailbox($request, AuditEventType::MailboxDeleted, $current);
        });
    }
}
