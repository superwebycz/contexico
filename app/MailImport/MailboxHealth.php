<?php

namespace App\MailImport;

use App\Models\MailAccount;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * The state of the mailboxes for the doctor and the System status page (milestone 30, T15, refinement 10): only counts
 * and the time of the last run, never a name, a server, a user name or a secret. A switched-on mailbox whose last run
 * failed has an error, and so has a switched-on mailbox of Microsoft 365 without a readable token (milestone 33, T14);
 * a switched-on mailbox whose action failed or whose server cannot move, and any mailbox whose secret cannot be read
 * (APP_KEY lost), has a warning. Each mailbox counts once. Before the migration of milestone 30 nothing is read.
 */
final class MailboxHealth
{
    /**
     * The notices of a successful run that warn (refinement 2); renumbered is only information.
     */
    public const WARNING_NOTICES = ['action_failed', 'move_unsupported'];

    public const FAILING_AFTER_SECONDS = 3600;

    public const ADMIN_ERRORS = ['reconnect_required', 'login_failed', 'secret_unreadable', 'folder_missing', 'ms_access_denied'];

    /**
     * The counts of the mailboxes that are not deleted and the latest last_run_at of any of them.
     *
     * @return array{mailboxes: int, enabled: int, errors: int, warnings: int, last_run_at: string|null}
     */
    public function summary(): array
    {
        $summary = ['mailboxes' => 0, 'enabled' => 0, 'errors' => 0, 'warnings' => 0, 'last_run_at' => null];
        if (! Schema::hasTable('mail_accounts')) {
            return $summary;
        }

        $latest = null;
        foreach (MailAccount::query()->get(['id', 'enabled', 'auth', 'secret', 'last_error', 'notice', 'last_run_at']) as $account) {
            $summary['mailboxes']++;
            $summary['enabled'] += $account->enabled ? 1 : 0;
            $state = $account->secretState();
            if ($account->enabled && ($account->last_error !== null || ($account->auth === MailAccount::AUTH_MICROSOFT && $state !== MailAccount::SECRET_SET))) {
                $summary['errors']++;
            } elseif (($account->enabled && in_array($account->notice, self::WARNING_NOTICES, true)) || $state === MailAccount::SECRET_UNREADABLE) {
                $summary['warnings']++;
            }
            if ($account->last_run_at !== null && ($latest === null || $account->last_run_at->gt($latest))) {
                $latest = $account->last_run_at;
            }
        }
        $summary['last_run_at'] = $latest?->toIso8601String();

        return $summary;
    }

    /**
     * @return array{count: int, first: string|null}
     */
    public function failing(): array
    {
        $row = MailAccount::query()->enabled()
            ->where(fn ($query) => $query
                ->where(fn ($query) => $query->where('auth', MailAccount::AUTH_MICROSOFT)->whereNull('secret'))
                ->orWhereIn('last_error', self::ADMIN_ERRORS)
                ->orWhere(fn ($query) => $query->whereNotNull('last_error')
                    ->where(fn ($query) => $query->whereNull('last_success_at')->orWhere('last_success_at', '<', Carbon::now()->subSeconds(self::FAILING_AFTER_SECONDS)))))
            ->toBase()->selectRaw('COUNT(*) AS failing, MIN(name) AS first')->first();

        return ['count' => (int) ($row->failing ?? 0), 'first' => isset($row->first) ? (string) $row->first : null];
    }

    public function hasMicrosoft(): bool
    {
        return Schema::hasTable('mail_accounts') && MailAccount::query()->where('auth', MailAccount::AUTH_MICROSOFT)->exists();
    }
}
