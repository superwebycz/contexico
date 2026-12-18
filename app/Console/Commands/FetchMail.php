<?php

namespace App\Console\Commands;

use App\MailImport\MailFetcher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * contexico:mail-fetch (milestone 30, T10): one run of the import from email with MailFetcher, the mailboxes that are
 * due one after another (--mailbox: only that switched-on mailbox, whether due or not). The schedule starts it every
 * minute with --background; before the migration of milestone 30 it does nothing. It ends with 0 when the run took
 * place, also when a mailbox reports an error (that is the state of the mailbox), and with 2 when another run holds
 * the lock, the chosen mailbox cannot be fetched or an option is invalid. Output and log carry only counts and the ids
 * of mailboxes.
 */
class FetchMail extends Command
{
    public const REFUSED = 2;

    protected $signature = 'contexico:mail-fetch
        {--mailbox= : Fetch only this switched-on mailbox (its id), whether it is due or not}
        {--background : For the schedule only: quiet when no mailbox was due, nothing before the migration}';

    protected $description = 'Take the attachments of new messages of the mailboxes that are due over into incoming items (scheduled every minute)';

    /**
     * Runs the fetch and prints its counts.
     */
    public function handle(MailFetcher $fetcher): int
    {
        $mailbox = $this->option('mailbox');
        $background = (bool) $this->option('background');
        if ($mailbox !== null && ($background || ! is_string($mailbox) || preg_match('/^[1-9][0-9]{0,9}$/', $mailbox) !== 1)) {
            $this->error(__('dms.inbox.import.mailboxes.cli.option_mailbox'));

            return self::REFUSED;
        }

        if (! Schema::hasTable('mail_accounts')) {
            if (! $background) {
                $this->warn(__('dms.inbox.import.mailboxes.cli.not_migrated'));
            }

            return self::SUCCESS;
        }

        $summary = $fetcher->run($mailbox === null ? null : (int) $mailbox);

        if ($summary['result'] === 'locked') {
            $this->warn(__('dms.inbox.import.mailboxes.cli.locked'));

            return self::REFUSED;
        }
        if ($summary['result'] === 'disabled') {
            $this->error(__('dms.inbox.import.mailboxes.cli.disabled', ['id' => (string) $mailbox]));

            return self::REFUSED;
        }

        $counts = array_intersect_key($summary, array_flip(['messages', 'no_attachment', 'items', 'failed', 'errors']));
        if ($summary['items'] + $summary['failed'] + $summary['errors'] > 0) {
            Log::info('Mail fetch finished', ['mailbox_ids' => $summary['mailboxes'], ...$counts]);
        }

        if ($summary['mailboxes'] === []) {
            if (! $background) {
                $this->line(__('dms.inbox.import.mailboxes.cli.nothing_due'));
            }

            return self::SUCCESS;
        }

        $this->line(__('dms.inbox.import.mailboxes.cli.done', ['count' => count($summary['mailboxes']), 'ids' => implode(', ', $summary['mailboxes']), ...$counts]));

        return self::SUCCESS;
    }
}
