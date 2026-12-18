<?php

namespace App\MailImport;

use App\Inbox\InboxImporter;
use App\Models\MailAccount;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One run of the import from email (milestone 30, T6, T7, T10): at most one run at a time (cache lock), the working
 * directories older than an hour removed first (nothing of a killed run stays, T7), then the mailboxes one after
 * another, the one fetched longest ago first, each by MailboxFetch. A failure of one mailbox, of whatever kind, is the
 * state of that mailbox and the next one goes on. The whole run ends at run_seconds; what is left is caught up by the
 * next run. Mail items are taken over only through InboxImporter::intake() and InboxImporter::markFailed(): the
 * watched folder, its archive and its mover are never touched.
 */
final class MailFetcher
{
    /**
     * The lock of a run: one run at a time.
     */
    public const LOCK = 'contexico:mail-fetch';

    /**
     * Longer than a run can take (run_seconds plus one connection, T10), so the lock never expires during a run.
     */
    public const LOCK_SECONDS = 900;

    /**
     * Working directories older than this are what a killed run left behind (T7).
     */
    public const STALE_SECONDS = 3600;

    /**
     * Receives the client of the mail servers and the shared end of the take-over; $clock (seconds as a float, like
     * microtime(true)) measures the time budget of the run and is replaced only by tests.
     *
     * @param  (Closure(): float)|null  $clock
     */
    public function __construct(private readonly MailboxClient $client, private readonly InboxImporter $importer, private readonly MicrosoftSignIn $signIn, private readonly ?Closure $clock = null) {}

    /**
     * Fetches the mailboxes that are due, or only the switched-on mailbox $mailboxId whether due or not. The result
     * holds only counts and the ids of the mailboxes: locked when another run holds the lock, disabled when the chosen
     * mailbox does not exist, is deleted or is switched off.
     *
     * @return array{result: string, mailboxes: list<int>, messages: int, no_attachment: int, items: int, failed: int, errors: int}
     */
    public function run(?int $mailboxId = null): array
    {
        $summary = ['result' => 'ok', 'mailboxes' => [], 'messages' => 0, 'no_attachment' => 0, 'items' => 0, 'failed' => 0, 'errors' => 0];
        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);
        if (! $lock->get()) {
            return ['result' => 'locked'] + $summary;
        }

        try {
            $deadline = $this->now() + (int) config('contexico.mail.run_seconds');
            self::removeStaleWork();
            $accounts = $mailboxId === null ? self::due() : MailAccount::query()->enabled()->whereKey($mailboxId)->get();
            if ($mailboxId !== null && $accounts->isEmpty()) {
                return ['result' => 'disabled'] + $summary;
            }

            foreach ($accounts as $listed) {
                if ($this->now() >= $deadline) {
                    break;
                }
                $account = MailAccount::query()->enabled()->find($listed->id);
                if ($account === null) {
                    continue;
                }
                $summary['mailboxes'][] = $account->id;

                $fetch = new MailboxFetch($account, $this->client, $this->importer, $deadline, $this->now(...), $this->signIn);
                try {
                    $result = $fetch->run();
                } catch (Throwable $e) {
                    Log::warning('A fetch of a mailbox failed unexpectedly', ['mailbox_id' => $account->id, 'exception' => $e::class]);
                    $result = ['error' => 'server_error', ...$fetch->summary()];
                }
                foreach (MailAccount::SUMMARY_KEYS as $key) {
                    $summary[$key] += $result[$key];
                }
                $summary['errors'] += $result['error'] === null ? 0 : 1;
            }
        } finally {
            $lock->release();
        }

        return $summary;
    }

    /**
     * The switched-on mailboxes that are due (T10): never fetched, not fetched for fetch_minutes, or asked to fetch now
     * after their last run; the one fetched longest ago first.
     *
     * @return Collection<int, MailAccount>
     */
    public static function due(): Collection
    {
        return MailAccount::query()->enabled()
            ->where(fn ($query) => $query->whereNull('last_run_at')
                ->orWhere('last_run_at', '<=', Carbon::now()->subMinutes((int) config('contexico.mail.fetch_minutes')))
                ->orWhereColumn('fetch_requested_at', '>', 'last_run_at'))
            ->orderByRaw('last_run_at IS NOT NULL')->orderBy('last_run_at')->orderBy('id')
            ->get();
    }

    /**
     * Removes the working directories a killed run left behind (T7): every directory in temp_dir changed more than
     * STALE_SECONDS ago, with the unencrypted attachments of other people in it.
     */
    private static function removeStaleWork(): void
    {
        $root = (string) config('contexico.mail.temp_dir');
        if (! File::isDirectory($root)) {
            return;
        }

        foreach (File::directories($root) as $directory) {
            $changed = @filemtime($directory);
            if ($changed !== false && $changed < Carbon::now()->getTimestamp() - self::STALE_SECONDS) {
                File::deleteDirectory($directory);
            }
        }
    }

    /**
     * The time of the budget, in seconds.
     */
    private function now(): float
    {
        return $this->clock === null ? microtime(true) : ($this->clock)();
    }
}
