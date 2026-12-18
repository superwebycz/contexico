<?php

namespace Tests\Feature;

use App\Enums\InboxItemStatus;
use App\MailImport\MailboxException;
use App\Models\InboxItem;
use App\Models\MailAccount;
use App\Models\MailMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\Concerns\BuildsMailFetch;
use Tests\TestCase;

/**
 * Milestone 30, part B (T6, T8, refinements 2 and 12, P0-T13, P0-T14, P0-R2, P0-R3, H5): a message that gave items is
 * moved with UID MOVE or marked read, never deleted; a refused action is retried without new items; after the server
 * renumbered the folder or the administrator changed it, messages are recognised by their Message-ID, an action never
 * runs on an old UID, and one that never ran runs under the new UID.
 */
class MailFetcherActionsTest extends TestCase
{
    use BuildsMailFetch, RefreshDatabase;

    /**
     * Everything a fetch may call on a server: no method of the client deletes, copies or flags anything but \Seen.
     */
    private const ALLOWED = ['connect', 'status', 'uidsSince', 'capabilities', 'headers', 'size', 'structure', 'savePart', 'referencedContentIds', 'processedFolder', 'folders', 'delimiter', 'createFolder', 'move', 'markSeen', 'close'];

    public function test_the_action_moves_into_the_default_folder_with_the_delimiter_of_the_server_or_into_the_chosen_one(): void
    {
        $this->server->delimiter = '.';
        $default = $this->mailbox();
        $this->deliverPdfs(1, ['a.pdf']);
        $this->deliverPdfs(2, ['b.pdf']);

        $this->fetchMail($default->id);

        $this->assertSame([[1, 'Contexico.Processed'], [2, 'Contexico.Processed']], $this->callsOf('move'));
        $this->assertSame([[null]], $this->callsOf('processedFolder'), 'The folder is asked once per run.');
        $this->assertSame([['Contexico.Processed']], $this->callsOf('createFolder'), 'Created at the first move (refinement 2).');

        $chosen = $this->mailbox(['processed_folder' => 'Archiv.Faktury']);
        $this->server->calls = [];
        $this->deliverPdfs(3, ['c.pdf']);
        $this->fetchMail($chosen->id);
        $this->assertSame([[3, 'Archiv.Faktury']], array_slice($this->callsOf('move'), -1));
        $this->assertSame([['Archiv.Faktury']], $this->callsOf('processedFolder'));

        $seen = $this->mailbox(['after_action' => MailAccount::AFTER_SEEN]);
        $this->server->calls = [];
        $this->fetchMail($seen->id);
        $this->assertSame([[1], [2], [3]], $this->callsOf('markSeen'));
        $this->assertSame([], [...$this->callsOf('move'), ...$this->callsOf('capabilities')], 'Marked read only: no move and no question about MOVE.');
        $this->assertSame(3, MailMessage::query()->where('mail_account_id', $seen->id)->where('action', MailMessage::ACTION_DONE)->count());
        $this->assertSame([], array_diff(array_unique($this->server->methods()), self::ALLOWED));
    }

    public function test_a_server_without_move_only_marks_messages_read_and_the_mailbox_says_so(): void
    {
        $this->server->capabilities = ['IMAP4REV1', 'UIDPLUS'];
        $account = $this->mailbox();
        $this->deliverPdfs(1, ['a.pdf']);
        $this->deliver(2, [$this->body('1')]);

        $this->fetchMail();

        $this->assertSame([[1]], $this->callsOf('markSeen'), 'Only \Seen, only for the message that gave an item.');
        $this->assertSame([], [...$this->callsOf('move'), ...$this->callsOf('processedFolder'), ...$this->callsOf('createFolder')], 'Never the copy with \Deleted of the library (P0-T13).');
        $this->assertSame([], array_diff(array_unique($this->server->methods()), self::ALLOWED));
        $account->refresh();
        $this->assertSame(['move_unsupported', MailAccount::AFTER_MOVE, null], [$account->notice, $account->after_action, $account->last_error], 'The saved choice stays (refinement 2).');
        $this->assertSame(MailMessage::ACTION_DONE, $this->record($account, 1)?->action);

        $this->server->capabilities = ['IMAP4REV1', 'MOVE'];
        $this->fetchMail($account->id);
        $this->assertNull($account->refresh()->notice, 'The warning goes away once the server can move.');
    }

    public function test_a_refused_default_folder_is_tried_once_below_inbox_and_a_refused_second_try_fails_the_action(): void
    {
        $account = $this->mailbox();
        $this->server->refusedFolders = ['Contexico/Processed'];
        $this->deliverPdfs(1, ['a.pdf']);

        $this->fetchMail();

        $this->assertSame([['Contexico/Processed'], ['INBOX/Contexico/Processed']], $this->callsOf('createFolder'), 'P0-R3: one more try with the prefix INBOX.');
        $this->assertSame([[1, 'INBOX/Contexico/Processed']], $this->callsOf('move'));

        $refused = $this->mailbox(['folder' => 'Faktury']);
        $this->server->statuses['Faktury'] = ['uidvalidity' => 3, 'uidnext' => 9];
        $this->server->refusedFolders = ['Contexico/Processed', 'INBOX/Contexico/Processed', 'Archiv'];
        $this->server->folders = ['INBOX', 'Faktury'];
        $this->deliverPdfs(5, ['b.pdf'], folder: 'Faktury');
        $this->deliverPdfs(6, ['c.pdf'], folder: 'Faktury');
        $this->server->calls = [];

        $this->fetchMail($refused->id);

        $this->assertSame([['Contexico/Processed'], ['INBOX/Contexico/Processed']], $this->callsOf('createFolder'), 'A refusal is asked once per run, not for every message.');
        $this->assertSame([], $this->callsOf('move'));
        $this->assertSame([MailMessage::ACTION_FAILED, MailMessage::ACTION_FAILED], [$this->record($refused, 5, 3, 'Faktury')?->action, $this->record($refused, 6, 3, 'Faktury')?->action]);
        $this->assertSame(['action_failed', null], [$refused->refresh()->notice, $refused->last_error], 'A failed action is a warning, not an error of the mailbox.');

        $refused->forceFill(['processed_folder' => 'Archiv'])->save();
        $this->server->calls = [];
        $this->fetchMail($refused->id);
        $this->assertSame([['Archiv']], $this->callsOf('createFolder'), 'A folder the administrator chose is never created under another name.');
        $this->assertSame(2, InboxItem::query()->where('mail_account_id', $refused->id)->count(), 'Retried actions give no new items.');

        $this->server->refusedFolders = [];
        $this->server->calls = [];
        $this->fetchMail($refused->id);
        $this->assertSame([[5, 'Archiv'], [6, 'Archiv']], $this->callsOf('move'));
        $this->assertSame([], $this->callsOf('headers'), 'Only the actions are tried again (T8).');
        $this->assertNull($refused->refresh()->notice);
    }

    public function test_the_action_never_moves_into_the_watched_folder(): void
    {
        $account = $this->mailbox(['processed_folder' => 'inbox']);
        $this->deliverPdfs(1, ['a.pdf']);

        $this->fetchMail();

        $this->assertSame([], [...$this->callsOf('move'), ...$this->callsOf('createFolder')], 'INBOX in any case is the watched folder (P0-T14).');
        $this->assertSame([MailMessage::OUTCOME_IMPORTED, MailMessage::ACTION_FAILED, 'action_failed'], [$this->record($account, 1)?->outcome, $this->record($account, 1)?->action, $account->refresh()->notice]);
    }

    public function test_a_failing_action_doubles_nothing_and_is_retried_until_it_works(): void
    {
        $account = $this->mailbox();
        $this->server->errors['move'] = 'action_failed';
        $this->deliverPdfs(1, ['a.pdf', 'b.pdf']);

        foreach ([1, 2, 3] as $run) {
            $this->fetchMail($account->id);
            $this->assertSame(2, InboxItem::query()->count(), "Run $run doubles nothing (H5).");
            $this->assertSame([MailMessage::OUTCOME_IMPORTED, MailMessage::ACTION_FAILED, 'action_failed'], [$this->record($account, 1)?->outcome, $this->record($account, 1)?->action, $account->refresh()->notice]);
        }
        $this->assertCount(3, $this->callsOf('move'));
        $this->assertCount(1, $this->callsOf('headers'), 'The message is read once.');
        $this->assertSame(1, MailMessage::query()->count());

        unset($this->server->errors['move']);
        $this->fetchMail($account->id);
        $this->assertSame([MailMessage::ACTION_DONE, null, 2], [$this->record($account, 1)?->action, $account->refresh()->notice, InboxItem::query()->count()]);
    }

    public function test_a_crash_between_the_outcome_and_the_action_is_finished_by_the_next_run(): void
    {
        $account = $this->mailbox();
        $this->deliverPdfs(1, ['a.pdf']);
        $seen = null;
        $this->server->before = function (string $method) use ($account, &$seen): void {
            if ($method === 'move') {
                $seen = [$this->record($account, 1)?->outcome, InboxItem::query()->sole()->status];

                throw new RuntimeException('killed between the outcome and the action');
            }
        };

        $this->fetchMail();

        $this->assertSame([MailMessage::OUTCOME_IMPORTED, InboxItemStatus::New], $seen, 'The outcome is written before the action (T8).');
        $this->assertSame([MailMessage::OUTCOME_IMPORTED, MailMessage::ACTION_NONE, 'server_error'], [$this->record($account, 1)?->outcome, $this->record($account, 1)?->action, $account->refresh()->last_error]);

        $this->server->before = null;
        $this->server->calls = [];
        $this->fetchMail($account->id);

        $this->assertSame([[1, 'Contexico/Processed']], $this->callsOf('move'));
        $this->assertSame([], $this->callsOf('headers'), 'Only the action, no new items.');
        $this->assertSame([1, MailMessage::ACTION_DONE, null], [InboxItem::query()->count(), $this->record($account, 1)?->action, $account->refresh()->last_error]);
    }

    public function test_an_action_whose_session_keeps_breaking_stops_holding_up_the_new_messages_after_max_attempts(): void
    {
        $account = $this->mailbox();
        $this->deliverPdfs(1, ['a.pdf']);
        $breaks = [new RuntimeException('the connection broke'), new MailboxException('timeout'), new RuntimeException('the connection broke')];
        $this->server->before = function (string $method, array $arguments) use (&$breaks): void {
            if ($method === 'move' && $arguments[0] === 1) {
                throw array_shift($breaks) ?? new RuntimeException('the connection broke');
            }
        };

        $this->fetchMail();
        $this->assertSame([MailMessage::OUTCOME_IMPORTED, MailMessage::ACTION_NONE, 1, 'server_error'], [$this->record($account, 1)?->outcome, $this->record($account, 1)?->action, $this->record($account, 1)?->attempts, $account->refresh()->last_error]);

        $this->deliverPdfs(2, ['b.pdf']);
        $this->fetchMail($account->id);
        $this->assertSame([MailMessage::ACTION_NONE, 2, 'timeout', null], [$this->record($account, 1)?->action, $this->record($account, 1)?->attempts, $account->refresh()->last_error, $this->record($account, 2)], 'The pending action ends the session again; the new message waits behind it.');

        $this->fetchMail($account->id);
        $this->assertSame([MailMessage::ACTION_FAILED, 3, 'server_error', null], [$this->record($account, 1)?->action, $this->record($account, 1)?->attempts, $account->refresh()->last_error, $this->record($account, 2)], 'At max_attempts runs the action is failed for good.');

        $this->server->calls = [];
        $this->fetchMail($account->id);
        $this->assertSame([[2, 'Contexico/Processed']], $this->callsOf('move'), 'A given-up action is no longer tried and holds up nothing.');
        $this->assertSame([MailMessage::OUTCOME_IMPORTED, MailMessage::ACTION_DONE, 0], [$this->record($account, 2)?->outcome, $this->record($account, 2)?->action, $this->record($account, 2)?->attempts]);
        $this->assertSame([null, 'action_failed', 2], [$account->refresh()->last_error, $account->notice, InboxItem::query()->count()], 'The mailbox warns that the message stayed in the folder.');

        $this->server->uids['INBOX'] = [2];
        $this->fetchMail($account->id);
        $this->assertSame([MailMessage::ACTION_SKIPPED, null], [$this->record($account, 1)?->action, $account->refresh()->notice], 'Once the administrator moved it by hand, the record is closed and the warning goes away.');
    }

    public function test_a_refused_action_counts_no_attempt_and_a_message_read_at_last_starts_its_attempts_again(): void
    {
        config(['contexico.inbox.max_attempts' => 2]);
        $account = $this->mailbox();
        $this->server->errors['move'] = 'action_failed';
        $this->deliverPdfs(1, ['a.pdf']);
        $this->server->unusable['1'] = 'unreadable';
        $this->fetchMail();
        $this->assertSame([MailMessage::OUTCOME_PROCESSING, 1, 0], [$this->record($account, 1)?->outcome, $this->record($account, 1)?->attempts, InboxItem::query()->count()]);

        unset($this->server->unusable['1']);
        foreach ([1, 2, 3] as $run) {
            $this->fetchMail($account->id);
            $this->assertSame([MailMessage::OUTCOME_IMPORTED, MailMessage::ACTION_FAILED, 0], [$this->record($account, 1)?->outcome, $this->record($account, 1)?->action, $this->record($account, 1)?->attempts], "Run $run: a refused action keeps the session and is retried.");
        }
        $this->assertCount(3, $this->callsOf('move'));

        unset($this->server->errors['move']);
        $this->server->crashes['move'] = new RuntimeException('the connection broke');
        $this->fetchMail($account->id);
        $this->assertSame([MailMessage::ACTION_FAILED, 1], [$this->record($account, 1)?->action, $this->record($account, 1)?->attempts], 'The attempts of the reading never count for the action.');
        unset($this->server->crashes['move']);
        $this->fetchMail($account->id);
        $this->assertSame(MailMessage::ACTION_DONE, $this->record($account, 1)?->action);
    }

    public function test_after_a_renumbering_messages_are_recognised_by_their_message_id_and_those_without_one_are_taken_again(): void
    {
        $account = $this->mailbox();
        $this->deliverPdfs(1, ['s-id.pdf'], $this->sender(messageId: '<m1@acme.example>'));
        $this->deliverPdfs(2, ['bez-id.pdf'], $this->sender());
        $this->fetchMail();
        $first = $this->mailItems($account);

        $this->renumber(2, [1 => 101, 2 => 102]);
        $this->server->calls = [];
        $this->fetchMail($account->id);

        $items = $this->mailItems($account);
        $this->assertCount(3, $items, 'Only the message without a Message-ID is taken again (refinement 12).');
        $this->assertSame(['bez-id.pdf', $first[1]->id, InboxItemStatus::New], [$items[2]->original_name, $items[2]->duplicate_of_item_id, $items[2]->status], 'Marked as a probable duplicate.');
        $recognised = $this->record($account, 101, 2);
        $this->assertSame([MailMessage::OUTCOME_IMPORTED, 0, MailMessage::ACTION_SKIPPED, hash('sha256', 'm1@acme.example')], [$recognised?->outcome, $recognised?->items, $recognised?->action, $recognised?->message_id_hash], 'The first take-over moved it: no action again.');
        $this->assertSame([MailMessage::OUTCOME_IMPORTED, MailMessage::ACTION_DONE], [$this->record($account, 102, 2)?->outcome, $this->record($account, 102, 2)?->action]);
        $this->assertSame([[102, 'Contexico/Processed']], $this->callsOf('move'));
        $this->assertSame([[101], [102]], $this->callsOf('headers'));
        $this->assertSame([[102, '2', 20480 * 1024]], $this->callsOf('savePart'), 'A recognised message is never downloaded.');
        $this->assertSame([MailMessage::ACTION_DONE, MailMessage::ACTION_DONE], [$this->record($account, 1)?->action, $this->record($account, 2)?->action]);
        $this->assertSame('renumbered', $account->refresh()->notice);

        $this->travel(2)->hours();
        $this->fetchMail($account->id);
        $this->assertSame('renumbered', $account->refresh()->notice, 'The information stays for a day.');
        $this->travel(23)->hours();
        $this->fetchMail($account->id);
        $this->assertNull($account->refresh()->notice);
    }

    public function test_the_information_about_a_renumbering_never_outlives_the_records_of_the_watched_folder(): void
    {
        $account = $this->mailbox(['notice' => 'renumbered']);
        $this->server->statuses['Faktury'] = ['uidvalidity' => 7, 'uidnext' => 1];
        $account->forceFill(['folder' => 'Faktury'])->save();

        $this->fetchMail($account->id);

        $this->assertNull($account->refresh()->notice, 'A watched folder without a record of its own has no renumbering to tell about.');
    }

    public function test_a_message_whose_action_never_ran_before_the_renumbering_gets_it_under_the_new_uid(): void
    {
        $account = $this->mailbox();
        $this->server->errors['move'] = 'action_failed';
        $this->deliverPdfs(1, ['a.pdf'], $this->sender(messageId: '<m1@acme.example>'));
        $this->deliverPdfs(2, ['b.pdf'], $this->sender());
        $this->fetchMail();
        $this->assertSame([MailMessage::ACTION_FAILED, MailMessage::ACTION_FAILED], [$this->record($account, 1)?->action, $this->record($account, 2)?->action]);

        unset($this->server->errors['move']);
        $this->renumber(2, [1 => 101, 2 => 102]);
        $this->deliverPdfs(103, ['a.pdf'], $this->sender(messageId: '<m1@acme.example>'));
        $this->server->calls = [];
        $this->fetchMail($account->id);

        $this->assertSame([[101, 'Contexico/Processed'], [102, 'Contexico/Processed'], [103, 'Contexico/Processed']], $this->callsOf('move'), 'P0-R2: the action under the new UID, also for a second copy; never on an old UID.');
        $this->assertSame([MailMessage::ACTION_SKIPPED, MailMessage::ACTION_SKIPPED], [$this->record($account, 1)?->action, $this->record($account, 2)?->action], 'The old records are skipped.');
        $this->assertSame([[MailMessage::OUTCOME_IMPORTED, 0, MailMessage::ACTION_DONE], [MailMessage::OUTCOME_IMPORTED, 0, MailMessage::ACTION_DONE]], [[$this->record($account, 101, 2)?->outcome, $this->record($account, 101, 2)?->items, $this->record($account, 101, 2)?->action], [$this->record($account, 103, 2)?->outcome, $this->record($account, 103, 2)?->items, $this->record($account, 103, 2)?->action]]);
        $this->assertSame(3, InboxItem::query()->count(), 'Nothing of the recognised message is taken again; the one without a Message-ID is.');
        $this->assertSame([[102, '2', 20480 * 1024]], $this->callsOf('savePart'));

        $this->renumber(3, [101 => 201, 103 => 203]);
        $this->server->calls = [];
        $this->fetchMail($account->id);
        $this->assertSame([], $this->callsOf('move'), 'Moved under the second numbering already: a third numbering gives no action.');
        $this->assertSame([MailMessage::ACTION_SKIPPED, MailMessage::ACTION_SKIPPED], [$this->record($account, 201, 3)?->action, $this->record($account, 203, 3)?->action]);
    }

    public function test_a_renumbering_before_a_retried_action_never_acts_on_the_old_uid(): void
    {
        $account = $this->mailbox();
        $this->server->errors['move'] = 'action_failed';
        $this->deliverPdfs(1, ['a.pdf']);
        $this->deliver(2, [$this->body('1')], [], $this->sender(messageId: '<text@acme.example>'));
        $this->fetchMail();

        unset($this->server->errors['move']);
        $this->renumber(2, [1 => 11, 2 => 12]);
        $this->server->calls = [];
        $this->fetchMail($account->id);

        $this->assertSame([[11, 'Contexico/Processed']], $this->callsOf('move'), 'UID 1 may now be another message (T8).');
        $this->assertSame(MailMessage::ACTION_SKIPPED, $this->record($account, 1)?->action);
        $this->assertSame([MailMessage::OUTCOME_NO_ATTACHMENT, MailMessage::ACTION_SKIPPED], [$this->record($account, 12, 2)?->outcome, $this->record($account, 12, 2)?->action], 'A message without attachment is recognised and still gets no action.');
        $this->assertSame(2, InboxItem::query()->count());
    }

    public function test_a_retried_action_of_the_old_numbering_never_acts_on_a_uid_the_new_numbering_gives_to_another_message(): void
    {
        $account = $this->mailbox();
        $this->server->errors['move'] = 'action_failed';
        $this->deliverPdfs(1, ['a.pdf']);
        $this->fetchMail();

        unset($this->server->errors['move']);
        $this->renumber(2, [1 => 11]);
        $this->deliver(1, [$this->body('1')], [], $this->sender(messageId: '<jina@acme.example>'));
        $this->server->calls = [];
        $this->fetchMail($account->id);

        $this->assertSame([[11, 'Contexico/Processed']], $this->callsOf('move'), 'UID 1 of the old numbering belongs to another message now.');
        $this->assertSame([], $this->callsOf('markSeen'));
        $this->assertSame(MailMessage::ACTION_SKIPPED, $this->record($account, 1)?->action);
        $this->assertSame([MailMessage::OUTCOME_NO_ATTACHMENT, MailMessage::ACTION_SKIPPED], [$this->record($account, 1, 2)?->outcome, $this->record($account, 1, 2)?->action]);
    }

    public function test_a_change_of_the_watched_folder_compares_by_message_id_without_the_information_about_a_renumbering(): void
    {
        $account = $this->mailbox();
        $this->deliverPdfs(1, ['a.pdf'], $this->sender(messageId: '<m1@acme.example>'));
        $this->fetchMail();

        $account->forceFill(['folder' => 'Faktury'])->save();
        $this->server->statuses['Faktury'] = ['uidvalidity' => 1, 'uidnext' => 9];
        $this->deliverPdfs(5, ['a.pdf'], $this->sender(messageId: '<m1@acme.example>'), 'Faktury');
        $this->deliverPdfs(6, ['nova.pdf'], null, 'Faktury');
        $this->server->calls = [];
        $this->fetchMail($account->id);

        $this->assertSame(['a.pdf', 'nova.pdf'], InboxItem::query()->orderBy('id')->pluck('original_name')->all());
        $this->assertSame([MailMessage::OUTCOME_IMPORTED, MailMessage::ACTION_SKIPPED], [$this->record($account, 5, 1, 'Faktury')?->outcome, $this->record($account, 5, 1, 'Faktury')?->action]);
        $this->assertSame([[6, 'Contexico/Processed']], $this->callsOf('move'));
        $this->assertSame([['Faktury']], $this->callsOf('status'));
        $this->assertNull($account->refresh()->notice, 'The administrator changed the folder; the server renumbered nothing.');
    }

    /**
     * The server renumbers INBOX: a new UIDVALIDITY and the messages under new UIDs ($old => $new).
     *
     * @param  array<int, int>  $uids
     */
    private function renumber(int $uidvalidity, array $uids): void
    {
        $highest = max([0, ...array_values($uids)]);
        $this->server->statuses['INBOX'] = ['uidvalidity' => $uidvalidity, 'uidnext' => $highest + 1];
        $renumbered = [];
        foreach ($uids as $old => $new) {
            $this->server->headers[$new] = $this->server->headers[$old];
            $this->server->structures[$new] = $this->server->structures[$old];
            $this->server->sizes[$new] = $this->server->sizes[$old];
            foreach ($this->server->parts as $key => $content) {
                if (str_starts_with($key, "$old:")) {
                    $this->server->parts[$new.substr($key, strlen((string) $old))] = $content;
                }
            }
            $renumbered[] = $new;
        }
        $kept = array_values(array_diff($this->server->uids['INBOX'] ?? [], array_keys($uids)));
        $this->server->uids['INBOX'] = array_values(array_unique([...array_filter($kept, fn (int $uid) => $uid > $highest), ...$renumbered]));
        sort($this->server->uids['INBOX']);
    }
}
