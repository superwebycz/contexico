<?php

namespace App\MailImport;

use App\Documents\FileInspector;
use App\Enums\InboxError;
use App\Enums\InboxItemStatus;
use App\Inbox\InboxImporter;
use App\Models\InboxItem;
use App\Models\MailAccount;
use App\Models\MailMessage;
use App\Storage\StorageUnavailableException;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The fetch of one mailbox in one run (milestone 30, T6, T7, T8, refinements 2, 10, 11, 12, P0-R2, P0-R3).
 *
 * - The candidates are the messages the server received on or after the fixed lower bound (UID SEARCH SINCE
 *   fetch_from, read or unread), without the UIDs the record of this epoch, folder and UIDVALIDITY already knows; at
 *   most messages_per_run of them, oldest first, counted after the known ones are left out (R4).
 * - Records of another epoch, folder or UIDVALIDITY (the mailbox was pointed at another account, the folder changed or
 *   the server renumbered it) and records whose message left the folder are never acted on again: a message being
 *   processed there is closed as gone and its items fail with message_gone. A new message whose Message-ID a record of
 *   another epoch, folder or UIDVALIDITY took is not taken again: it gets a record with the outcome of the first
 *   take-over and the action, when that never ran in the current epoch (P0-R2).
 * - A message is taken in the order of T8: (1) its record and its items in one transaction, (2) every attachment
 *   downloaded into a working directory of its own and passed to the shared end of InboxImporter, (3) the outcome,
 *   (4) the action of the mailbox (move or mark read), only for a message that gave items and only under the current
 *   epoch, UIDVALIDITY and folder. A failure of the connection or of the storage leaves the items "importing" and the
 *   record processing: the next run finishes them by their synthetic fingerprint and nothing is doubled.
 * - Nothing is ever deleted in the mailbox: a server without MOVE only marks messages read (move_unsupported).
 */
final class MailboxFetch
{
    /**
     * A message read to the end gave items (imported or failed); its action may run.
     */
    private const ACTED_OUTCOMES = [MailMessage::OUTCOME_IMPORTED, MailMessage::OUTCOME_FAILED];

    /**
     * Actions still to run: never tried, or failed (T8).
     */
    private const PENDING_ACTIONS = [MailMessage::ACTION_NONE, MailMessage::ACTION_FAILED];

    /**
     * The failures of an action that concern only that action: the next run tries it again.
     */
    private const ACTION_ERRORS = ['action_failed', 'invalid_folder'];

    /**
     * How long the information about a renumbered folder stays after the first record of the new numbering.
     */
    private const RENUMBERED_HOURS = 24;

    private string $folder;

    private int $uidvalidity = 0;

    /**
     * The UIDs the folder holds within the lower bound, as keys.
     *
     * @var array<int, true>
     */
    private array $present = [];

    private bool $moveUnsupported = false;

    private bool $renumbered = false;

    /**
     * The folder of the action move for this run, or the failure of finding or creating it, asked once.
     */
    private string|MailboxException|null $processed = null;

    /**
     * The read of the message being taken that ended the session (CP-196 round 2, read()): null while none did, 0 for
     * its headers, size, structure or the HTML of its logos, the id of the item whose part was being downloaded.
     */
    private ?int $broken = null;

    /**
     * @var array{messages: int, no_attachment: int, items: int, failed: int}
     */
    private array $summary = ['messages' => 0, 'no_attachment' => 0, 'items' => 0, 'failed' => 0];

    /**
     * One fetch of $account with $client, ending at the absolute $deadline of the run measured by $now.
     *
     * @param  Closure(): float  $now
     */
    public function __construct(
        private readonly MailAccount $account,
        private readonly MailboxClient $client,
        private readonly InboxImporter $importer,
        private readonly float $deadline,
        private readonly Closure $now,
        private readonly MicrosoftSignIn $signIn,
    ) {
        $this->folder = $account->folder;
    }

    /**
     * Fetches the mailbox and records the state of the run on it: last_run_at (the start of this fetch), the counts of
     * last_summary, and either the error with its time or the success with the notice (refinement 10). A connection,
     * a login, a missing folder or an unreadable secret give no item. The connection is always closed.
     *
     * @return array{error: string|null, messages: int, no_attachment: int, items: int, failed: int}
     */
    public function run(): array
    {
        $started = Carbon::now();
        $error = $this->blocked();
        $stopped = false;

        if ($error === null) {
            try {
                $this->fetch();
            } catch (MailboxChanged) {
                $stopped = true;
            } catch (MailboxException $e) {
                $error = $e->error;
            } catch (StorageUnavailableException) {
                $error = 'storage_unavailable';
            } catch (Throwable $e) {
                Log::warning('A fetch of a mailbox failed unexpectedly', ['mailbox_id' => $this->account->id, 'exception' => $e::class]);
                $error = 'server_error';
            } finally {
                $this->client->close();
            }
        }
        $this->remember($started, $error, $stopped);

        return ['error' => $error, ...$this->summary];
    }

    /**
     * The counts of this fetch so far (CP-196), also when recording the state of the run on the mailbox failed: the
     * items it took over stay, so the summary of the whole run counts them.
     *
     * @return array{messages: int, no_attachment: int, items: int, failed: int}
     */
    public function summary(): array
    {
        return $this->summary;
    }

    /**
     * The synthetic fingerprint of an item from email (T2): the id of the mailbox, never its name, so a renamed
     * mailbox finds its items again; the domain mail never meets the fingerprint of a file of the watched folder.
     */
    public static function fingerprint(int $accountId, int $epoch, string $folder, int $uidvalidity, int $uid, string $part): string
    {
        return hash('sha256', "mail\0".$accountId."\0".$epoch."\0".$folder."\0".$uidvalidity."\0".$uid."\0".$part);
    }

    /**
     * Why the mailbox cannot connect at all: a secret that cannot be read (APP_KEY lost, H10) or none. Null when it can.
     * A mailbox of Microsoft 365 without a readable token needs a new connection (reconnect_required) and asks
     * Microsoft nothing.
     */
    private function blocked(): ?string
    {
        $state = $this->account->secretState();
        if ($this->account->auth === MailAccount::AUTH_MICROSOFT) {
            return $state === MailAccount::SECRET_SET ? null : 'reconnect_required';
        }

        return match (true) {
            $state === MailAccount::SECRET_UNREADABLE => 'secret_unreadable',
            $state === MailAccount::SECRET_NONE => 'secret_required',
            default => null,
        };
    }

    /**
     * The fetch itself: connection, the state of the folder, the closing of what can no longer be finished, the
     * actions still pending, then the new messages within the budget of the run.
     *
     * @throws MailboxException
     * @throws MailboxChanged when the mailbox was deleted or pointed at another account meanwhile
     * @throws StorageUnavailableException
     */
    private function fetch(): void
    {
        $timeout = (int) config('contexico.mail.connect_timeout');
        $this->client->connect($this->target($timeout), $timeout, $this->deadline + $timeout);
        $this->uidvalidity = $this->client->status($this->folder)['uidvalidity'];
        $uids = $this->client->uidsSince($this->folder, $this->account->fetch_from);
        $this->present = array_fill_keys($uids, true);

        $latest = MailMessage::query()->where('mail_account_id', $this->account->id)->where('epoch', $this->account->epoch)->where('folder', $this->folder)->latest('id')->value('uidvalidity');
        $this->renumbered = $latest !== null && (int) $latest !== $this->uidvalidity;
        if ($this->account->after_action === MailAccount::AFTER_MOVE) {
            $this->moveUnsupported = ! in_array('MOVE', $this->client->capabilities(), true);
        }

        $this->closeLost();
        foreach ($this->current()->whereIn('outcome', self::ACTED_OUTCOMES)->whereIn('action', self::PENDING_ACTIONS)->where('attempts', '<', self::maxAttempts())->orderBy('uid')->get() as $record) {
            if (($this->now)() >= $this->deadline) {
                return;
            }
            $this->act($record);
        }

        $known = array_flip($this->current()->whereIn('outcome', [...MailMessage::FINAL_OUTCOMES, MailMessage::OUTCOME_GONE])->pluck('uid')->map(fn (mixed $uid): int => (int) $uid)->all());
        $candidates = array_slice(array_values(array_filter($uids, fn (int $uid): bool => ! isset($known[$uid]))), 0, (int) config('contexico.mail.messages_per_run'));
        foreach ($candidates as $uid) {
            if (($this->now)() >= $this->deadline || ! MailAccount::query()->enabled()->whereKey($this->account->id)->exists()) {
                return;
            }
            $this->take($uid);
        }
    }

    /**
     * Where the run connects: the stored server of the mailbox with its user name and password, or for Microsoft 365
     * the fixed server with an access token of one refresh of the stored token, which waits at most until the deadline
     * of the connection.
     */
    private function target(int $timeout): MailboxTarget
    {
        if ($this->account->auth === MailAccount::AUTH_MICROSOFT) {
            return $this->signIn->target($this->account, $this->account->username, microtime(true) + max(0.0, $this->deadline + $timeout - ($this->now)()));
        }

        return new MailboxTarget($this->account->host, $this->account->port, $this->account->encryption, $this->account->private_network, $this->account->username, (string) $this->account->plainSecret());
    }

    /**
     * What can no longer be finished (T6, T8, refinement 12): a record being processed in another epoch, folder or
     * UIDVALIDITY, or whose message left the folder, is closed as gone with its items "importing" failed as
     * message_gone; a pending action there is skipped, because the old UID may now belong to another message.
     */
    private function closeLost(): void
    {
        $records = MailMessage::query()->where('mail_account_id', $this->account->id)
            ->where(fn ($query) => $query->where('outcome', MailMessage::OUTCOME_PROCESSING)
                ->orWhere(fn ($pending) => $pending->whereIn('outcome', self::ACTED_OUTCOMES)->whereIn('action', self::PENDING_ACTIONS)))
            ->orderBy('id')->get();

        foreach ($records as $record) {
            if ($this->isCurrent($record) && isset($this->present[$record->uid])) {
                continue;
            }
            if ($record->outcome === MailMessage::OUTCOME_PROCESSING) {
                $this->closeGone($record);
            } else {
                MailMessage::query()->whereKey($record->id)->update(['action' => MailMessage::ACTION_SKIPPED]);
            }
        }
    }

    /**
     * Takes one message (T7, T8). A message the server no longer has is skipped (or closed as gone, when it was being
     * processed), one taken already under another epoch, folder or UIDVALIDITY is recognised by its Message-ID.
     */
    private function take(int $uid): void
    {
        $this->broken = null;
        $headers = null;

        try {
            $record = $this->current()->where('uid', $uid)->first();
            $resumed = $record !== null && $record->inboxItems()->exists();
            $parts = [];
            $plan = null;

            $headers = $this->read(fn (): ?MessageHeaders => $this->client->headers($uid));
            if ($headers instanceof MessageUnusable) {
                $plan = MessagePlan::failedMessage(new MessageHeaders(null, null, null, null, null), null, self::failureOf($headers), $uid, self::depth());
                $headers = new MessageHeaders(null, null, null, null, null);
            }
            if ($headers === null) {
                $this->gone($record);

                return;
            }
            if ($plan === null) {
                if ($record !== null && ! $resumed) {
                    $this->identify($record, $headers);
                }
                if (! $resumed && $this->recognised($uid, $headers, $record)) {
                    return;
                }
                $plan = $this->plan($uid, $headers, $parts);
                if ($plan === null) {
                    $this->gone($record);

                    return;
                }
            }
            if ($resumed && $plan->messageError() !== null) {
                $this->interrupted($record, $plan->messageError());

                return;
            }
            if (! $resumed && $plan->messageError() === InboxError::MessageUnreadable && $this->waits($uid, $headers, $record)) {
                return;
            }

            if ($plan->isEmpty() && ($record === null || ! $record->inboxItems()->exists())) {
                $this->noAttachment($uid, $headers, $record);

                return;
            }

            $directory = rtrim((string) config('contexico.mail.temp_dir'), '/').'/'.Str::uuid();

            try {
                $record = $this->open($uid, $headers, $record, $plan);
                if (! $this->download($uid, $record, $plan, $parts, $directory)) {
                    return;
                }
            } finally {
                File::deleteDirectory($directory);
            }

            $this->finish($record);
        } catch (Throwable $e) {
            if ($this->broken !== null) {
                $this->broke($uid, $headers instanceof MessageHeaders ? $headers : null);
            }

            throw $e;
        }
    }

    /**
     * A read of the message $uid that ended the session (CP-196 round 2, read()): BAD, a broken connection or answer,
     * the deadline of the read, anything but a refusal (NO) of this message, which waits(), interrupted() and download()
     * count. One attempt is counted before the fetch ends, so a message whose read always ends the session never blocks
     * the mailbox: on the item whose part was being downloaded; else on the items of the message still "importing"
     * (as interrupted()); else on the record of the message, which a first take creates "processing" without items
     * (waits()). The run that reaches contexico.inbox.max_attempts fails what was counted with message_unreadable (a
     * message without items gets one failed item about the whole message, named by $headers when they were read this
     * time) and writes the outcome; its action runs at the start of the next run, because the session is gone. A
     * message closed meanwhile and a mailbox deleted or pointed elsewhere meanwhile (MailboxChanged) get nothing.
     */
    private function broke(int $uid, ?MessageHeaders $headers): void
    {
        $item = $this->broken;
        $this->broken = null;
        $headers ??= new MessageHeaders(null, null, null, null, null);

        try {
            $record = $this->current()->where('uid', $uid)->first();
            if ($record !== null && $record->outcome !== MailMessage::OUTCOME_PROCESSING) {
                return;
            }
            if ($record !== null && $record->inboxItems()->exists()) {
                $this->locked(fn (): bool => $this->strike(InboxItem::query()->where('mail_message_id', $record->id)->where('status', InboxItemStatus::Importing->value)
                    ->when($item > 0, fn (Builder $query) => $query->whereKey($item))->lockForUpdate()->get(), InboxError::MessageUnreadable));
                $this->close($record);

                return;
            }
            if (! $this->waits($uid, $headers, $record)) {
                $this->close($this->open($uid, $headers, $record, MessagePlan::failedMessage($headers, null, InboxError::MessageUnreadable, $uid, self::depth())));
            }
        } catch (MailboxChanged) {
            return;
        }
    }

    /**
     * One attempt on $items, the items of one message still "importing" whose taking failed this run without failing
     * for good (CP-196 round 2): a refusal (NO) or a read that ended the session. Below contexico.inbox.max_attempts
     * they keep waiting with the attempts of the most tried one plus one; at it they fail with $failure and the
     * attempts. Runs inside locked(). True while they wait; false when they failed or there was none.
     *
     * @param  Collection<int, InboxItem>  $items
     */
    private function strike(Collection $items, InboxError $failure): bool
    {
        $attempts = (int) $items->max('attempts') + 1;
        if ($items->isNotEmpty() && $attempts < self::maxAttempts()) {
            InboxItem::query()->whereKey($items->modelKeys())->update(['attempts' => $attempts]);

            return true;
        }
        foreach ($items as $item) {
            $item->forceFill(['attempts' => $attempts]);
            $this->fail($item, $failure);
        }

        return false;
    }

    /**
     * Steps 3 and 4 (T8): the outcome of a message whose items are all taken or failed, then its action.
     */
    private function finish(MailMessage $record): void
    {
        $done = $this->close($record);
        if ($done !== null && in_array($done->outcome, self::ACTED_OUTCOMES, true)) {
            $this->act($done);
        }
    }

    /**
     * A message being finished (its record has items) whose headers, size or structure the server did not give this
     * time: a refused FETCH may pass, so the items it still takes over wait "importing" for the next run instead of
     * failing with a plan made from the failure, which would also move the message away with its attachments. Each
     * such run counts one attempt on those items; after max_attempts (as a file of the watched folder) they fail with
     * the code of the message, and the message gets its outcome and action. Nothing new is planned.
     */
    private function interrupted(MailMessage $record, InboxError $failure): void
    {
        $waiting = $this->locked(fn (): bool => $this->strike(InboxItem::query()->where('mail_message_id', $record->id)->where('status', InboxItemStatus::Importing->value)->lockForUpdate()->get(), $failure));

        if (! $waiting) {
            $this->finish($record);
        }
    }

    /**
     * A message taken for the first time whose headers, size or structure the server refused this time (CP-196): a
     * refused FETCH (NO) may pass, so the message waits as a record "processing" without items and without an action,
     * each such run counts one attempt on the record and the run goes on with the next message. True while it waits;
     * false at the run that reaches contexico.inbox.max_attempts, which takes it as one failed item
     * message_unreadable about the whole message, followed by the action of the mailbox.
     */
    private function waits(int $uid, MessageHeaders $headers, ?MailMessage $record): bool
    {
        $attempts = ($record === null ? 0 : $record->attempts) + 1;
        if ($attempts >= self::maxAttempts()) {
            return false;
        }

        $this->locked(function () use ($uid, $headers, $record, $attempts): void {
            if ($record === null) {
                $this->record($uid, $headers, MailMessage::OUTCOME_PROCESSING, MailMessage::ACTION_NONE, $attempts);
            } else {
                MailMessage::query()->whereKey($record->id)->where('outcome', MailMessage::OUTCOME_PROCESSING)->update(['attempts' => $attempts]);
            }
        });

        return true;
    }

    /**
     * The plan of a message from its size and its structure (T7): one failed item when it is larger than
     * message_max_bytes (named by the structure when it can be read) or when its structure cannot be read, otherwise
     * its attachments. Null when the server no longer has the message. $parts receives the structure.
     *
     * @param  list<MessagePart>  $parts
     *
     * @param-out list<MessagePart>  $parts
     */
    private function plan(int $uid, MessageHeaders $headers, array &$parts): ?MessagePlan
    {
        $size = $this->read(fn (): ?int => $this->client->size($uid));
        if ($size instanceof MessageUnusable) {
            return MessagePlan::failedMessage($headers, null, self::failureOf($size), $uid, self::depth());
        }
        if ($size === null) {
            return null;
        }

        $failure = null;
        $structure = $this->read(fn (): ?array => $this->client->structure($uid));
        if ($structure === null) {
            return null;
        }
        if ($structure instanceof MessageUnusable) {
            $failure = self::failureOf($structure);
        } else {
            $parts = $structure;
        }

        if ($size > (int) config('contexico.mail.message_max_bytes')) {
            return MessagePlan::failedMessage($headers, $failure === null ? $parts : null, InboxError::MessageTooLarge, $uid, self::depth());
        }
        if ($failure !== null) {
            return MessagePlan::failedMessage($headers, null, $failure, $uid, self::depth());
        }

        return MessagePlan::forParts($headers, $parts, $this->references($uid, $parts), (int) config('contexico.mail.attachments_per_message'), self::depth());
    }

    /**
     * The Content-IDs the HTML of each message of the structure refers to (P0-T11), read only where an inline part
     * with a Content-ID would otherwise be an attachment and only when the HTML fits the limit of an attachment.
     *
     * @param  list<MessagePart>  $parts
     * @return array<array-key, list<string>|null>
     */
    private function references(int $uid, array $parts): array
    {
        $references = [];
        foreach (MessagePlan::htmlToRead($parts, self::depth()) as $html) {
            $key = $html->parent ?? '';
            if (array_key_exists($key, $references) && $references[$key] === null) {
                continue;
            }
            $ids = $this->read(fn (): ?array => $this->client->referencedContentIds($uid, $html, FileInspector::maxBytes()));
            $references[$key] = $ids === null || $ids instanceof MessageUnusable ? null : [...($references[$key] ?? []), ...$ids];
        }

        return $references;
    }

    /**
     * The check by Message-ID after a change of UIDVALIDITY, of the folder or of the account (T6, refinement 12,
     * P0-R2): when a record of another epoch, folder or UIDVALIDITY of this mailbox took the message with a final
     * outcome, the message gets a record with that outcome and without items. Its action runs under the new UID when
     * no earlier record of it in the current epoch has the action done; a message without a usable attachment or done
     * already keeps it skipped.
     */
    private function recognised(int $uid, MessageHeaders $headers, ?MailMessage $waiting = null): bool
    {
        $hash = $headers->messageIdHash();
        if ($hash === null) {
            return false;
        }
        $earlier = MailMessage::query()->where('mail_account_id', $this->account->id)->where('message_id_hash', $hash)
            ->whereIn('outcome', MailMessage::FINAL_OUTCOMES)->get()
            ->reject(fn (MailMessage $record): bool => $this->isCurrent($record));
        if ($earlier->isEmpty()) {
            return false;
        }

        $outcomes = $earlier->pluck('outcome')->all();
        $outcome = in_array(MailMessage::OUTCOME_IMPORTED, $outcomes, true) ? MailMessage::OUTCOME_IMPORTED
            : (in_array(MailMessage::OUTCOME_FAILED, $outcomes, true) ? MailMessage::OUTCOME_FAILED : MailMessage::OUTCOME_NO_ATTACHMENT);
        $done = $earlier->contains(fn (MailMessage $record): bool => $record->epoch === $this->account->epoch && $record->action === MailMessage::ACTION_DONE);
        $action = $outcome === MailMessage::OUTCOME_NO_ATTACHMENT || $done ? MailMessage::ACTION_SKIPPED : MailMessage::ACTION_NONE;

        $record = $this->locked(fn (): MailMessage => $waiting === null ? $this->record($uid, $headers, $outcome, $action) : $this->settled($waiting, $outcome, $action));
        if ($action === MailMessage::ACTION_NONE) {
            $this->act($record);
        }

        return true;
    }

    /**
     * The record of a message that waited without items (waits()) whose headers the server gives now (CP-196): the
     * Message-ID and the time of delivery it may have missed are written, so the check by Message-ID knows it later.
     */
    private function identify(MailMessage $record, MessageHeaders $headers): void
    {
        $hash = $headers->messageIdHash();
        if ($record->message_id_hash !== null || $hash === null) {
            return;
        }

        $this->locked(fn () => $record->forceFill(['message_id_hash' => $hash, 'received_at' => $headers->receivedAt?->utc() ?? $record->received_at])->save());
    }

    /**
     * The outcome and the action a record that waited without items (waits()) gets when its message is recognised by
     * its Message-ID (CP-196), instead of a second record of the same UID; its attempts start again for the action.
     */
    private function settled(MailMessage $record, string $outcome, string $action): MailMessage
    {
        $record->forceFill(['outcome' => $outcome, 'action' => $action, 'attempts' => 0])->save();

        return $record;
    }

    /**
     * A message without a usable attachment (R5): only its record, no item and no action; the message stays as it is.
     */
    private function noAttachment(int $uid, MessageHeaders $headers, ?MailMessage $record): void
    {
        $this->locked(function () use ($uid, $headers, $record): void {
            if ($record === null) {
                $this->record($uid, $headers, MailMessage::OUTCOME_NO_ATTACHMENT, MailMessage::ACTION_SKIPPED);
            } else {
                MailMessage::query()->whereKey($record->id)->where('outcome', MailMessage::OUTCOME_PROCESSING)
                    ->update(['outcome' => MailMessage::OUTCOME_NO_ATTACHMENT, 'action' => MailMessage::ACTION_SKIPPED]);
            }
        });
        $this->summary['no_attachment']++;
    }

    /**
     * Step 1 (T8): in one transaction the record "processing" and every planned item that does not exist yet, found
     * again by its synthetic fingerprint; a failed item (the whole message, too many attachments, nested too deep)
     * fails right there with its audit.
     */
    private function open(int $uid, MessageHeaders $headers, ?MailMessage $record, MessagePlan $plan): MailMessage
    {
        return $this->locked(function () use ($uid, $headers, $record, $plan): MailMessage {
            $record ??= $this->record($uid, $headers, MailMessage::OUTCOME_PROCESSING, MailMessage::ACTION_NONE);
            $existing = InboxItem::query()->where('mail_message_id', $record->id)->pluck('source_fingerprint')->all();

            foreach ($plan->items as $planned) {
                $fingerprint = self::fingerprint($this->account->id, $this->account->epoch, $this->folder, $this->uidvalidity, $uid, $planned->key);
                if (in_array($fingerprint, $existing, true)) {
                    continue;
                }
                $item = new InboxItem;
                $item->forceFill([
                    'status' => InboxItemStatus::Importing,
                    'original_name' => $planned->name,
                    'source_name' => substr($this->source($uid).$planned->key, 0, 1024),
                    'source_fingerprint' => $fingerprint,
                    'source_kind' => InboxItem::SOURCE_MAIL,
                    'mail_account_id' => $this->account->id,
                    'mail_message_id' => $record->id,
                    'mail_from_address' => $planned->fromAddress,
                    'mail_from_name' => $planned->fromName,
                    'mail_forwarded_by' => $planned->forwardedBy,
                    'mail_subject' => $planned->subject,
                    'mail_date' => $planned->date?->utc(),
                    'attempts' => 0,
                ])->save();
                if ($planned->error !== null) {
                    $this->fail($item, $planned->error);
                }
            }

            return $record;
        });
    }

    /**
     * Step 2 (T8, T9): every item of the message still "importing" is downloaded into $directory under a random name
     * and handed to InboxImporter::intake(), or fails with its permanent error; a part the server refuses this time
     * keeps its item "importing" with one attempt more (refused()). A message the server no longer has is closed as
     * gone (false). A failure of the connection or of the storage is thrown and leaves the rest "importing".
     *
     * @param  list<MessagePart>  $parts
     */
    private function download(int $uid, MailMessage $record, MessagePlan $plan, array $parts, string $directory): bool
    {
        $byNumber = [];
        foreach ($parts as $part) {
            $byNumber[$part->number] = $part;
        }
        foreach ($plan->items as $planned) {
            if ($planned->part !== null) {
                $byNumber[$planned->part->number] = $planned->part;
            }
        }
        $prefix = $this->source($uid);
        $items = InboxItem::query()->where('mail_message_id', $record->id)->where('status', InboxItemStatus::Importing->value)->orderBy('id')->get();

        foreach ($items as $item) {
            $part = $byNumber[substr($item->source_name, strlen($prefix))] ?? null;
            if ($part === null) {
                $this->locked(fn () => $this->fail($item, InboxError::MessageUnreadable));

                continue;
            }
            if (! File::isDirectory($directory) && ! @mkdir($directory, 0700, true)) {
                throw new MailboxException('storage_unavailable');
            }
            $path = $directory.'/'.bin2hex(random_bytes(8));

            try {
                $bytes = $this->read(fn (): int => $this->client->savePart($uid, $part, $path, FileInspector::maxBytes()), $item);
                if ($bytes instanceof MessageUnusable && $bytes->error === MessageUnusable::GONE) {
                    $this->closeGone($record);

                    return false;
                }
                if ($bytes instanceof MessageUnusable && $bytes->error === MessageUnusable::UNREADABLE) {
                    $this->refused($item);

                    continue;
                }
                $error = $bytes instanceof MessageUnusable
                    ? self::failureOf($bytes)
                    : $this->locked(fn (): ?InboxError => $this->importer->intake($item, $path, $bytes, ['mail_account_id' => $this->account->id]));
            } finally {
                File::delete($path);
            }

            if ($error === null) {
                $this->summary['items']++;
            } else {
                $this->locked(fn () => $this->fail($item, $error));
            }
        }

        return true;
    }

    /**
     * A download of the part of $item that the server refused this time (CP-196 round 2, adapter code unreadable,
     * typically NO to UID FETCH BODY.PEEK): a refused FETCH may pass, as a refused structure (waits(), interrupted()),
     * so the item keeps "importing" with one attempt more and the other parts of the message go on. The message gets no
     * outcome and no action while it waits; the next run downloads the part again. The run that reaches
     * contexico.inbox.max_attempts fails it with message_unreadable. damaged_attachment, too_large and message_gone stay
     * permanent at once.
     */
    private function refused(InboxItem $item): void
    {
        $this->locked(fn (): bool => $this->strike(new Collection([$item]), InboxError::MessageUnreadable));
    }

    /**
     * Step 3 (T8): the outcome of the message from its items, imported when at least one was taken, failed when all
     * failed; null when the record was closed meanwhile or an item is still "importing".
     */
    private function close(MailMessage $record): ?MailMessage
    {
        return $this->locked(function () use ($record): ?MailMessage {
            $locked = MailMessage::query()->lockForUpdate()->find($record->id);
            if ($locked === null || $locked->outcome !== MailMessage::OUTCOME_PROCESSING) {
                return null;
            }
            $statuses = InboxItem::query()->where('mail_message_id', $locked->id)->pluck('status')->map(fn (mixed $status): string => $status instanceof InboxItemStatus ? $status->value : (string) $status);
            if ($statuses->contains(InboxItemStatus::Importing->value)) {
                return null;
            }
            $taken = $statuses->reject(fn (string $status): bool => $status === InboxItemStatus::Failed->value)->count();
            $locked->forceFill(['outcome' => $taken > 0 ? MailMessage::OUTCOME_IMPORTED : MailMessage::OUTCOME_FAILED, 'items' => $statuses->count(), 'attempts' => 0])->save();
            $this->summary['messages']++;

            return $locked;
        });
    }

    /**
     * Step 4 (T8, refinement 2, P0-T13, P0-R3): the action of the mailbox on a message of the current epoch, folder
     * and UIDVALIDITY. Move with UID MOVE into the chosen or the default folder; a server without MOVE only marks it
     * read and the mailbox shows move_unsupported. A refused action is recorded as failed and tried again by the next
     * run; a broken connection is thrown and leaves the action to the next run.
     */
    private function act(MailMessage $record): void
    {
        try {
            if ($this->account->after_action === MailAccount::AFTER_SEEN || $this->moveUnsupported) {
                $this->client->markSeen($record->uid);
            } else {
                $this->client->move($record->uid, $this->processedFolder());
            }
            $action = MailMessage::ACTION_DONE;
        } catch (MailboxException $e) {
            if (! in_array($e->error, self::ACTION_ERRORS, true)) {
                $this->lost($record);

                throw $e;
            }
            $action = MailMessage::ACTION_FAILED;
        } catch (Throwable $e) {
            $this->lost($record);

            throw $e;
        }

        MailMessage::query()->whereKey($record->id)->update(['action' => $action]);
    }

    /**
     * An action whose try ended the session (a broken connection, server_error; CP-196): one attempt on the record.
     * At contexico.inbox.max_attempts such runs the action is failed for good: the mailbox shows action_failed and the
     * actions still pending leave the record out, so it never holds up the new messages of the mailbox for longer.
     * The record is still closed (skipped) once its message leaves the folder.
     */
    private function lost(MailMessage $record): void
    {
        $attempts = (int) MailMessage::query()->whereKey($record->id)->value('attempts') + 1;
        $given = $attempts >= self::maxAttempts() ? ['action' => MailMessage::ACTION_FAILED] : [];
        MailMessage::query()->whereKey($record->id)->update(['attempts' => $attempts, ...$given]);
    }

    /**
     * The folder of the action move (P0-R3), asked from the server once per run; a refusal is remembered for the run,
     * so the server is not asked to create the folder for every message.
     *
     * @throws MailboxException
     */
    private function processedFolder(): string
    {
        if ($this->processed === null) {
            try {
                $this->processed = $this->client->processedFolder($this->account->processed_folder === '' ? null : $this->account->processed_folder);
            } catch (MailboxException $e) {
                if (in_array($e->error, self::ACTION_ERRORS, true)) {
                    $this->processed = $e;
                }

                throw $e;
            }
        }
        if ($this->processed instanceof MailboxException) {
            throw $this->processed;
        }

        return $this->processed;
    }

    /**
     * One read of the adapter about a message: the failure of that message alone (MessageUnusable, thrown by
     * headers(), size(), structure() and savePart() as its class describes) is returned instead of thrown; every other
     * failure is thrown and ends the fetch.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T|MessageUnusable
     */
    private function attempt(Closure $read): mixed
    {
        try {
            return $read();
        } catch (MessageUnusable $e) {
            return $e;
        }
    }

    /**
     * One read of the adapter about the message being taken, as attempt() (CP-196 round 2); $item is the item whose part
     * is downloaded, null for the headers, size, structure and the HTML of the logos. A failure that ends the session is
     * remembered in $broken before it is thrown, so take() counts one attempt on the message (broke()).
     * storage_unavailable is a failure of the storage of Contexico, never of the message, and counts nothing.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T|MessageUnusable
     */
    private function read(Closure $read, ?InboxItem $item = null): mixed
    {
        try {
            return $this->attempt($read);
        } catch (Throwable $e) {
            if (! $e instanceof MailboxException || $e->error !== 'storage_unavailable') {
                $this->broken = $item === null ? 0 : $item->id;
            }

            throw $e;
        }
    }

    /**
     * A message the server no longer has: a record being processed is closed as gone (T6); a new message is skipped.
     */
    private function gone(?MailMessage $record): void
    {
        if ($record !== null) {
            $this->closeGone($record);
        }
    }

    /**
     * Closes a record that can no longer be finished (T6): its items still "importing" fail as message_gone with the
     * audit InboxItemFailed, the record becomes gone and its action skipped.
     */
    private function closeGone(MailMessage $record): void
    {
        $this->locked(function () use ($record): void {
            foreach (InboxItem::query()->where('mail_message_id', $record->id)->where('status', InboxItemStatus::Importing->value)->lockForUpdate()->get() as $item) {
                $this->fail($item, InboxError::MessageGone);
            }
            MailMessage::query()->whereKey($record->id)->update(['outcome' => MailMessage::OUTCOME_GONE, 'action' => MailMessage::ACTION_SKIPPED]);
        });
    }

    /**
     * A permanent error of an item from email, with the id of its mailbox in the audit.
     */
    private function fail(InboxItem $item, InboxError $error): void
    {
        $this->importer->markFailed($item, $error, ['mail_account_id' => $this->account->id]);
        $this->summary['failed']++;
    }

    /**
     * A new record of a message of the current epoch, folder and UIDVALIDITY.
     */
    private function record(int $uid, MessageHeaders $headers, string $outcome, string $action, int $attempts = 0): MailMessage
    {
        $record = new MailMessage;
        $record->forceFill([
            'mail_account_id' => $this->account->id,
            'epoch' => $this->account->epoch,
            'folder' => $this->folder,
            'uidvalidity' => $this->uidvalidity,
            'uid' => $uid,
            'message_id_hash' => $headers->messageIdHash(),
            'outcome' => $outcome,
            'items' => 0,
            'action' => $action,
            'attempts' => $attempts,
            'received_at' => $headers->receivedAt?->utc(),
        ])->save();

        return $record;
    }

    /**
     * The start of the synthetic source of the items of a message (T2, CP-196): mail:<id>/<epoch>/<uidvalidity>/<uid>/,
     * followed by the part.
     */
    private function source(int $uid): string
    {
        return 'mail:'.$this->account->id.'/'.$this->account->epoch.'/'.$this->uidvalidity.'/'.$uid.'/';
    }

    /**
     * Runs $work in a transaction that holds the row of the mailbox shared: deleting the mailbox (which locks it for
     * update and closes its items) waits, and a mailbox deleted or pointed at another account (a new epoch) meanwhile
     * ends the fetch before anything is written.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     *
     * @throws MailboxChanged
     */
    private function locked(Closure $work): mixed
    {
        return DB::transaction(function () use ($work) {
            $current = MailAccount::query()->whereKey($this->account->id)->sharedLock()->first(['id', 'epoch']);
            if ($current === null) {
                throw new MailboxChanged(true);
            }
            if ($current->epoch !== $this->account->epoch) {
                throw new MailboxChanged(false);
            }

            return $work();
        });
    }

    /**
     * The records of the current epoch, folder and UIDVALIDITY of this mailbox.
     *
     * @return Builder<MailMessage>
     */
    private function current(): Builder
    {
        return MailMessage::query()->where('mail_account_id', $this->account->id)->where('epoch', $this->account->epoch)->where('folder', $this->folder)->where('uidvalidity', $this->uidvalidity);
    }

    /**
     * Whether a record belongs to the current epoch, folder and UIDVALIDITY.
     */
    private function isCurrent(MailMessage $record): bool
    {
        return $record->epoch === $this->account->epoch && $record->folder === $this->folder && $record->uidvalidity === $this->uidvalidity;
    }

    /**
     * Records the state of the run on the mailbox, unless it was deleted meanwhile; a run MailboxChanged stopped
     * ($stopped) writes only last_run_at and last_summary, like a repointed one. The notice of a successful run:
     * action_failed while an action of the current folder failed, else move_unsupported, else renumbered for a day
     * after the server renumbered the folder.
     */
    private function remember(Carbon $started, ?string $error, bool $stopped): void
    {
        $account = MailAccount::query()->find($this->account->id);
        if ($account === null) {
            return;
        }

        $account->forceFill(['last_run_at' => $started, 'last_summary' => $this->summary]);
        if ($stopped || $this->repointed($account)) {
            $account->save();

            return;
        }
        if ($error !== null) {
            $account->forceFill(['last_error' => $error, 'last_error_at' => Carbon::now()]);
        } else {
            $account->forceFill(['last_error' => null, 'last_success_at' => Carbon::now(), 'notice' => $this->notice($account->notice)]);
        }
        $account->save();
    }

    /**
     * Whether the mailbox read again ($account) points at another account than this run fetched (CP-196 round 2): the
     * epoch rose meanwhile (MailAccounts::repoint(), which clears the notice and the last error of the old target), so
     * the error, the success and the notice of this run belong to the old target and only last_run_at and
     * last_summary are written; a run that MailboxChanged stopped is never recorded as a success.
     */
    private function repointed(MailAccount $account): bool
    {
        return $account->epoch !== $this->account->epoch;
    }

    /**
     * The notice of a successful run (refinements 2 and 12).
     */
    private function notice(?string $previous): ?string
    {
        if ($this->current()->whereIn('outcome', self::ACTED_OUTCOMES)->where('action', MailMessage::ACTION_FAILED)->exists()) {
            return 'action_failed';
        }
        if ($this->moveUnsupported) {
            return 'move_unsupported';
        }
        $first = $this->current()->oldest('id')->value('created_at');
        $recent = $first !== null && Carbon::parse((string) $first)->gt(Carbon::now()->subHours(self::RENUMBERED_HOURS));

        return $this->renumbered || ($previous === 'renumbered' && $recent) ? 'renumbered' : null;
    }

    /**
     * The deepest forwarded message whose attachments are taken (R6).
     */
    private static function depth(): int
    {
        return (int) config('contexico.mail.mime_depth');
    }

    /**
     * The error of an item from email for a failure of the adapter (CP-196): unreadable is the mail-specific
     * message_unreadable (the text of unreadable speaks of the watched folder), every other code the error of the same
     * name.
     */
    private static function failureOf(MessageUnusable $failure): InboxError
    {
        return $failure->error === MessageUnusable::UNREADABLE ? InboxError::MessageUnreadable : InboxError::from($failure->error);
    }

    /**
     * The runs a message that cannot be read and an action that ends the session get (contexico.inbox.max_attempts).
     */
    private static function maxAttempts(): int
    {
        return (int) config('contexico.inbox.max_attempts');
    }
}
