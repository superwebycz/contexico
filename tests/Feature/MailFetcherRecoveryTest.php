<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\Enums\InboxError;
use App\Enums\InboxItemStatus;
use App\MailImport\MailAccounts;
use App\MailImport\MailboxFetch;
use App\MailImport\MailFetcher;
use App\MailImport\MessageUnusable;
use App\Models\AuditEvent;
use App\Models\InboxItem;
use App\Models\MailAccount;
use App\Models\MailMessage;
use App\Models\User;
use App\Storage\DocumentStorage;
use App\Storage\StorageUnavailableException;
use Database\Factories\MailAccountFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Concerns\BuildsMailFetch;
use Tests\Fakes\FailingDocumentStorage;
use Tests\Fakes\ScriptedDocumentStorage;
use Tests\TestCase;

/**
 * Milestone 30, part B (T6, T7, T8, T9, T10, refinements 10, 11 and 12, H10): a fetch that broke off in the middle of
 * a message is finished by the next run and doubles nothing; what can no longer be finished is closed as message_gone;
 * a deleted or switched-off mailbox stops the fetch; one run at a time within its time budget, the due mailboxes first
 * fetched longest ago; one failing mailbox never stops the others; no unencrypted attachment stays on the disk.
 */
class MailFetcherRecoveryTest extends TestCase
{
    use BuildsMailFetch, RefreshDatabase;

    /**
     * Whether the database refuses the second item of a message (the test of one transaction).
     */
    private bool $commitFails = true;

    public function test_a_crash_after_the_first_attachment_is_finished_by_the_next_run_without_doubles_also_after_a_rename(): void
    {
        $account = $this->mailbox(['name' => 'Faktury RUN']);
        $this->deliverPdfs(1, ['a.pdf', 'b.pdf']);
        $this->crashAt('savePart', [1, '3']);

        $this->fetchMail();

        [$first, $second] = $this->mailItems($account);
        $this->assertSame([InboxItemStatus::New, InboxItemStatus::Importing, MailMessage::OUTCOME_PROCESSING, MailMessage::ACTION_NONE, 'server_error'], [$first->status, $second->status, $this->record($account, 1)?->outcome, $this->record($account, 1)?->action, $account->refresh()->last_error]);
        $this->assertSame([], glob($this->mailTemp.'/*'), 'The working directory goes also after the crash.');
        $this->assertSame([], $this->callsOf('move'));

        $account->forceFill(['name' => 'Přejmenovaná RUN'])->save();
        $this->server->before = null;
        $this->server->calls = [];
        $this->fetchMail($account->id);

        $this->assertSame([[$first->id, InboxItemStatus::New], [$second->id, InboxItemStatus::New]], array_map(fn (InboxItem $item) => [$item->id, $item->status], $this->mailItems($account)), 'The fingerprint has the id of the mailbox, not its name (T2).');
        $this->assertSame([[1, '3', 20480 * 1024]], $this->callsOf('savePart'), 'Only the missing attachment is downloaded.');
        $this->assertSame([MailMessage::OUTCOME_IMPORTED, 2, MailMessage::ACTION_DONE, null], [$this->record($account, 1)?->outcome, $this->record($account, 1)?->items, $this->record($account, 1)?->action, $account->refresh()->last_error]);
        $this->assertSame(1, MailMessage::query()->count());
        $this->assertSame(['messages' => 1, 'no_attachment' => 0, 'items' => 1, 'failed' => 0], $account->last_summary);
    }

    public function test_a_storage_outage_in_the_middle_of_a_message_gives_no_failed_item_and_the_next_run_finishes_it(): void
    {
        $account = $this->mailbox();
        $this->deliverPdfs(1, ['a.pdf', 'b.pdf']);
        $this->app->instance(DocumentStorage::class, new FailingDocumentStorage);

        $this->fetchMail();

        $this->assertSame([InboxItemStatus::Importing, InboxItemStatus::Importing], array_map(fn (InboxItem $item) => $item->status, $this->mailItems($account)), 'Refinement 10, T9: an outage is no permanent error.');
        $this->assertSame([MailMessage::OUTCOME_PROCESSING, 'storage_unavailable', 0], [$this->record($account, 1)?->outcome, $account->refresh()->last_error, AuditEvent::query()->where('event', AuditEventType::InboxItemFailed->value)->count()]);
        $this->assertSame([], $this->callsOf('move'));

        $this->app->forgetInstance(DocumentStorage::class);
        Storage::fake('documents');
        $inner = $this->app->make(DocumentStorage::class);
        $storage = new ScriptedDocumentStorage($inner);
        $storage->before = function (string $method) use ($storage): void {
            if ($method === 'put' && count(array_filter($storage->log, fn (string $call) => str_starts_with($call, 'put:'))) === 4) {
                throw new StorageUnavailableException;
            }
        };
        $this->app->instance(DocumentStorage::class, $storage);
        $this->deliverPdfs(2, ['c.pdf', 'd.pdf']);
        $this->fetchMail($account->id);

        $this->assertSame([InboxItemStatus::New, InboxItemStatus::Importing], [InboxItem::query()->where('original_name', 'c.pdf')->sole()->status, InboxItem::query()->where('original_name', 'd.pdf')->sole()->status], 'The fourth put failed: the first message is finished, the second breaks off after its first attachment.');
        $this->assertSame([MailMessage::OUTCOME_IMPORTED, MailMessage::OUTCOME_PROCESSING], [$this->record($account, 1)?->outcome, $this->record($account, 2)?->outcome]);

        $storage->before = null;
        $this->fetchMail($account->id);

        $this->assertSame(array_fill(0, 4, InboxItemStatus::New), array_map(fn (InboxItem $item) => $item->status, $this->mailItems($account)));
        $this->assertSame([null, 0], [$account->refresh()->last_error, AuditEvent::query()->where('event', AuditEventType::InboxItemFailed->value)->count()]);
        $this->assertSame([[1, 'Contexico/Processed'], [2, 'Contexico/Processed']], $this->callsOf('move'));
    }

    public function test_what_can_no_longer_be_finished_is_closed_as_message_gone_and_never_acted_on(): void
    {
        $account = $this->mailbox();
        $this->deliverPdfs(1, ['a.pdf', 'b.pdf']);
        $this->deliverPdfs(2, ['c.pdf', 'd.pdf']);
        $this->deliverPdfs(3, ['e.pdf', 'f.pdf']);
        $this->crashAt('savePart', [1, '3']);
        $this->fetchMail();

        $this->server->uids['INBOX'] = [2, 3];
        $this->server->before = function (string $method, array $arguments): void {
            if ($method === 'savePart' && $arguments[0] === 2 && $arguments[1] === '3') {
                $this->server->unusable['2:3'] = MessageUnusable::GONE;
            }
        };
        unset($this->server->headers[3]);
        $this->server->calls = [];
        $this->fetchMail($account->id);

        $this->assertSame([
            ['a.pdf', InboxItemStatus::New, null], ['b.pdf', InboxItemStatus::Failed, InboxError::MessageGone],
            ['c.pdf', InboxItemStatus::New, null], ['d.pdf', InboxItemStatus::Failed, InboxError::MessageGone],
        ], array_map(fn (InboxItem $item) => [$item->original_name, $item->status, $item->error_code], $this->mailItems($account)), 'A message gone from the folder, and one gone while it was read (T6).');
        $this->assertSame([[MailMessage::OUTCOME_GONE, MailMessage::ACTION_SKIPPED], [MailMessage::OUTCOME_GONE, MailMessage::ACTION_SKIPPED]], [[$this->record($account, 1)?->outcome, $this->record($account, 1)?->action], [$this->record($account, 2)?->outcome, $this->record($account, 2)?->action]]);
        $this->assertNull($this->record($account, 3), 'A message gone before it was read leaves nothing.');
        $this->assertSame([], $this->callsOf('move'));
        $this->assertSame(['item_id' => InboxItem::query()->where('original_name', 'b.pdf')->value('id'), 'error_code' => 'message_gone', 'mail_account_id' => $account->id], AuditEvent::query()->where('event', AuditEventType::InboxItemFailed->value)->orderBy('id')->firstOrFail()->context);
        $this->assertSame(0, InboxItem::query()->where('status', InboxItemStatus::Importing->value)->count(), 'No item stays "Being taken over" forever.');
    }

    public function test_a_renumbering_in_the_middle_of_a_message_takes_it_again_in_the_new_numbering(): void
    {
        $account = $this->mailbox();
        $this->deliverPdfs(1, ['a.pdf', 'b.pdf'], $this->sender(messageId: '<m1@acme.example>'));
        $this->crashAt('savePart', [1, '3']);
        $this->fetchMail();

        $this->server->before = null;
        $this->server->statuses['INBOX'] = ['uidvalidity' => 5, 'uidnext' => 102];
        $this->server->uids['INBOX'] = [101];
        $this->server->headers[101] = $this->server->headers[1];
        $this->server->structures[101] = $this->server->structures[1];
        $this->server->sizes[101] = $this->server->sizes[1];
        $this->server->parts['101:2'] = $this->server->parts['1:2'];
        $this->server->parts['101:3'] = $this->server->parts['1:3'];
        $this->fetchMail($account->id);

        $this->assertSame([[InboxItemStatus::New, null], [InboxItemStatus::Failed, InboxError::MessageGone], [InboxItemStatus::New, null], [InboxItemStatus::New, null]], array_map(fn (InboxItem $item) => [$item->status, $item->error_code], $this->mailItems($account)), 'A gone record is no take-over for the check by Message-ID (T6).');
        $this->assertSame([MailMessage::OUTCOME_GONE, MailMessage::OUTCOME_IMPORTED, MailMessage::ACTION_DONE], [$this->record($account, 1)?->outcome, $this->record($account, 101, 5)?->outcome, $this->record($account, 101, 5)?->action]);
        $this->assertSame($this->mailItems($account)[0]->id, $this->mailItems($account)[2]->duplicate_of_item_id);
        $this->assertSame([[101, 'Contexico/Processed']], $this->callsOf('move'));
    }

    public function test_a_change_of_the_folder_closes_the_message_that_was_being_processed_in_the_old_one(): void
    {
        $account = $this->mailbox();
        $this->deliverPdfs(1, ['a.pdf', 'b.pdf']);
        $this->crashAt('savePart', [1, '3']);
        $this->fetchMail();

        $this->server->before = null;
        $account->forceFill(['folder' => 'Faktury'])->save();
        $this->server->statuses['Faktury'] = ['uidvalidity' => 1, 'uidnext' => 1];
        $this->fetchMail($account->id);

        $this->assertSame([InboxItemStatus::New, InboxItemStatus::Failed], array_map(fn (InboxItem $item) => $item->status, $this->mailItems($account)));
        $this->assertSame([MailMessage::OUTCOME_GONE, null], [$this->record($account, 1)?->outcome, $account->refresh()->last_error]);
    }

    public function test_deleting_the_mailbox_during_a_fetch_stops_it_and_nothing_is_written_over_the_closed_items(): void
    {
        $account = $this->mailbox();
        $this->deliverPdfs(1, ['a.pdf', 'b.pdf']);
        $this->deliverPdfs(2, ['c.pdf']);
        $admin = User::factory()->admin()->create();
        $this->server->before = function (string $method, array $arguments) use ($account, $admin): void {
            if ($method === 'savePart' && $arguments === [1, '3', 20480 * 1024]) {
                $request = Request::create('/api/admin/mail-accounts/'.$account->id, 'DELETE');
                $request->setUserResolver(fn () => $admin);
                app(MailAccounts::class)->delete($request, $account);
            }
        };

        $summary = $this->fetchMail();

        $this->assertSame([['a.pdf', InboxItemStatus::New, null], ['b.pdf', InboxItemStatus::Failed, InboxError::MessageGone]], array_map(fn (InboxItem $item) => [$item->original_name, $item->status, $item->error_code], $this->mailItems($account)), 'The take-over of the second attachment saw the deleted mailbox and wrote nothing (T3).');
        $this->assertSame([MailMessage::OUTCOME_GONE, null], [$this->record($account, 1)?->outcome, $this->record($account, 2)]);
        $this->assertSame([[], 0], [$this->callsOf('move'), $summary['errors']]);
        $deleted = MailAccount::withTrashed()->findOrFail($account->id);
        $this->assertSame([null, null, null], [$deleted->last_run_at, $deleted->last_summary, $deleted->getRawOriginal('secret')], 'A deleted mailbox gets no state and no secret back.');
        $this->assertSame(1, AuditEvent::query()->where('event', AuditEventType::InboxItemFailed->value)->count());
    }

    public function test_switching_the_mailbox_off_during_a_fetch_finishes_the_message_and_stops(): void
    {
        $account = $this->mailbox();
        $this->deliverPdfs(1, ['a.pdf']);
        $this->deliverPdfs(2, ['b.pdf']);
        $this->server->before = function (string $method) use ($account): void {
            if ($method === 'move') {
                MailAccount::query()->whereKey($account->id)->update(['enabled' => false]);
            }
        };

        $this->fetchMail();

        $this->assertSame(['a.pdf'], array_map(fn (InboxItem $item) => $item->original_name, $this->mailItems($account)));
        $this->assertSame(MailMessage::ACTION_DONE, $this->record($account, 1)?->action);
        $this->assertNotNull($account->refresh()->last_run_at);
        $this->assertSame(['result' => 'disabled', 'mailboxes' => [], 'messages' => 0, 'no_attachment' => 0, 'items' => 0, 'failed' => 0, 'errors' => 0], $this->fetchMail($account->id), 'A switched-off mailbox is never fetched, not even on request.');
        $this->assertSame('disabled', $this->fetchMail(999999)['result']);
    }

    public function test_one_run_at_a_time(): void
    {
        $account = $this->mailbox();
        $this->deliverPdfs(1, ['a.pdf']);
        $other = Cache::lock(MailFetcher::LOCK, MailFetcher::LOCK_SECONDS);
        $this->assertTrue($other->get());

        $this->assertSame('locked', $this->fetchMail()['result']);
        $this->assertSame([], $this->server->calls, 'The second run ends at once.');

        $other->release();
        $this->assertSame(['ok', 1], [$this->fetchMail()['result'], InboxItem::query()->count()]);
        $this->assertTrue(Cache::lock(MailFetcher::LOCK, 1)->get(), 'The run releases the lock.');
        $this->assertNotNull($account->refresh()->last_success_at);
    }

    public function test_the_time_budget_ends_the_run_and_the_next_runs_catch_up(): void
    {
        Carbon::setTestNow('2026-11-26 10:00:00');
        config(['contexico.mail.run_seconds' => 240]);
        $first = $this->mailbox(['last_run_at' => '2026-11-26 09:00:00']);
        $second = $this->mailbox(['last_run_at' => '2026-11-26 09:30:00']);
        foreach ([1, 2, 3, 4] as $uid) {
            $this->deliverPdfs($uid, ["f$uid.pdf"]);
        }
        $this->server->before = function (string $method): void {
            if ($method === 'headers') {
                $this->clock += 100;
            }
        };

        $summary = $this->fetchMail();

        $this->assertSame([[$first->id], 3], [$summary['mailboxes'], $summary['items']], 'A message started before the deadline is finished; no new message and no other mailbox after it.');
        $this->assertSame(1270.0, $this->callsOf('connect')[0][5], 'Every read of the connection ends at the start of the run plus run_seconds plus connect_timeout (T10): a message started just before the end of the budget is finished, not cut off by timeout.');
        $this->assertSame(['f1.pdf', 'f2.pdf', 'f3.pdf'], array_map(fn (InboxItem $item) => $item->original_name, $this->mailItems($first)));
        $this->assertSame('2026-11-26 09:30:00', $second->refresh()->last_run_at?->toDateTimeString(), 'The other mailbox was not touched.');

        $this->clock = 5000.0;
        $this->assertSame([$second->id], $this->fetchMail()['mailboxes'], 'The mailbox left out is due; the first ran a minute ago.');
        $this->assertCount(3, $this->mailItems($second));
        $this->travel(6)->minutes();
        $this->clock = 9000.0;
        $this->fetchMail();
        $this->assertSame(['f1.pdf', 'f2.pdf', 'f3.pdf', 'f4.pdf'], array_map(fn (InboxItem $item) => $item->original_name, $this->mailItems($first)));
    }

    public function test_the_due_mailboxes_are_the_switched_on_ones_not_fetched_for_five_minutes_or_asked_to_fetch_the_longest_waiting_first(): void
    {
        Carbon::setTestNow('2026-11-26 10:00:00');
        $never = $this->mailbox();
        $recent = $this->mailbox(['last_run_at' => '2026-11-26 09:57:00']);
        $old = $this->mailbox(['last_run_at' => '2026-11-26 09:40:00']);
        $fiveMinutes = $this->mailbox(['last_run_at' => '2026-11-26 09:55:00']);
        $asked = $this->mailbox(['last_run_at' => '2026-11-26 09:58:00', 'fetch_requested_at' => '2026-11-26 09:59:00']);
        $this->mailbox(['last_run_at' => '2026-11-26 09:59:00', 'fetch_requested_at' => '2026-11-26 09:58:00']);
        MailAccount::factory()->create(['last_run_at' => '2026-11-26 08:00:00']);
        $this->mailbox(['last_run_at' => '2026-11-26 08:00:00'])->delete();

        $this->assertSame([$never->id, $old->id, $fiveMinutes->id, $asked->id], MailFetcher::due()->pluck('id')->all());
        $this->assertNotContains($recent->id, MailFetcher::due()->pluck('id')->all());

        $this->server->uids['INBOX'] = [];
        $this->assertSame([$never->id, $old->id, $fiveMinutes->id, $asked->id], $this->fetchMail()['mailboxes']);
        $this->assertSame('2026-11-26 10:00:00', $asked->refresh()->last_run_at?->toDateTimeString());
        $this->assertSame([], MailFetcher::due()->pluck('id')->all(), 'A run answers a request made before it started.');
    }

    public function test_one_failing_mailbox_never_stops_the_others_and_a_lost_app_key_gives_secret_unreadable(): void
    {
        $lost = $this->mailbox(['name' => 'Ztracený klíč RUN']);
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => []]);
        app()->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
        $crashing = $this->mailbox(['host' => 'imap.crash.example.test']);
        $healthy = $this->mailbox();
        $this->deliverPdfs(1, ['a.pdf']);
        $this->server->duringConnect = function (): void {
            $last = $this->server->calls[count($this->server->calls) - 1] ?? null;
            if ($last !== null && $last['arguments'][0] === 'imap.crash.example.test') {
                throw new RuntimeException('LOGIN '.MailAccountFactory::SECRET.' refused by 93.184.216.34');
            }
        };
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message.json_encode($event->context);
        });

        $summary = $this->fetchMail();

        $this->assertSame(['ok', [$lost->id, $crashing->id, $healthy->id], 2, 1], [$summary['result'], $summary['mailboxes'], $summary['errors'], $summary['items']]);
        $this->assertSame(['secret_unreadable', 'server_error', null], [$lost->refresh()->last_error, $crashing->refresh()->last_error, $healthy->refresh()->last_error]);
        $this->assertNotNull($lost->last_error_at);
        $this->assertCount(2, $this->callsOf('connect'), 'An unreadable secret never connects (H10).');
        $this->assertSame(['A fetch of a mailbox failed unexpectedly{"mailbox_id":'.$crashing->id.',"exception":"RuntimeException"}'], $logged, 'Only the id and the class reach the log (T3).');
        $this->assertSame([], InboxItem::query()->whereIn('mail_account_id', [$lost->id, $crashing->id])->pluck('id')->all());
    }

    public function test_working_directories_older_than_an_hour_are_removed_at_the_start_of_every_run(): void
    {
        Carbon::setTestNow('2026-11-26 10:00:00');
        File::ensureDirectoryExists($this->mailTemp.'/stara');
        file_put_contents($this->mailTemp.'/stara/0123456789abcdef', 'priloha cizich lidi');
        touch($this->mailTemp.'/stara', Carbon::now()->subMinutes(61)->getTimestamp());
        File::ensureDirectoryExists($this->mailTemp.'/bezici');
        touch($this->mailTemp.'/bezici', Carbon::now()->subMinutes(59)->getTimestamp());

        $this->assertSame('ok', $this->fetchMail()['result']);

        $this->assertSame([$this->mailTemp.'/bezici'], glob($this->mailTemp.'/*'), 'Without any mailbox due, too.');
        File::deleteDirectory($this->mailTemp);
        $this->assertSame('ok', $this->fetchMail()['result'], 'Without the directory nothing breaks.');
    }

    public function test_the_record_and_the_items_of_a_message_are_written_in_one_transaction(): void
    {
        $account = $this->mailbox();
        $this->deliverPdfs(1, ['a.pdf', 'b.pdf']);
        InboxItem::creating(function (InboxItem $item): void {
            if ($this->commitFails && $item->original_name === 'b.pdf') {
                throw new RuntimeException('the database went away');
            }
        });

        $this->fetchMail();

        $this->assertSame([0, 0, 'server_error'], [MailMessage::query()->count(), InboxItem::query()->count(), $account->refresh()->last_error]);
        $this->commitFails = false;
        $this->fetchMail($account->id);
        $this->assertSame([2, MailMessage::OUTCOME_IMPORTED], [InboxItem::query()->where('status', InboxItemStatus::New->value)->count(), $this->record($account, 1)?->outcome]);
    }

    public function test_a_message_that_can_no_longer_be_read_or_has_lost_a_part_is_closed_and_a_broken_connection_during_the_action_leaves_it_pending(): void
    {
        $account = $this->mailbox();
        $this->deliverPdfs(1, ['a.pdf', 'b.pdf']);
        $this->crashAt('savePart', [1, '3']);
        $this->fetchMail();
        $this->server->before = null;
        unset($this->server->headers[1]);
        $this->fetchMail($account->id);

        $this->deliverPdfs(2, ['c.pdf', 'd.pdf']);
        $this->crashAt('savePart', [2, '3']);
        $this->fetchMail($account->id);
        $this->server->before = null;
        $this->server->structures[2] = [$this->body('1'), $this->attachment('2', 'c.pdf')];
        $this->server->errors['move'] = 'timeout';
        $this->fetchMail($account->id);

        $this->assertSame([
            ['a.pdf', InboxItemStatus::New, null], ['b.pdf', InboxItemStatus::Failed, InboxError::MessageGone],
            ['c.pdf', InboxItemStatus::New, null], ['d.pdf', InboxItemStatus::Failed, InboxError::MessageUnreadable],
        ], array_map(fn (InboxItem $item) => [$item->original_name, $item->status, $item->error_code], $this->mailItems($account)), 'The UID is searched but its data is gone; a part the structure no longer has cannot be read.');
        $this->assertSame([MailMessage::OUTCOME_GONE, MailMessage::OUTCOME_IMPORTED, MailMessage::ACTION_NONE, 'timeout'], [$this->record($account, 1)?->outcome, $this->record($account, 2)?->outcome, $this->record($account, 2)?->action, $account->refresh()->last_error], 'A broken connection is no refused action: the next run tries again.');

        unset($this->server->errors['move']);
        $this->fetchMail($account->id);
        $this->assertSame([MailMessage::ACTION_DONE, null], [$this->record($account, 2)?->action, $account->refresh()->last_error]);
    }

    public function test_a_message_being_finished_waits_while_the_server_refuses_its_headers_or_structure_and_fails_only_after_max_attempts(): void
    {
        config(['contexico.inbox.max_attempts' => 4]);
        $account = $this->mailbox();
        $this->deliverPdfs(1, ['a.pdf', 'b.pdf']);
        $this->deliverPdfs(2, ['c.pdf']);
        $this->crashAt('savePart', [1, '3']);
        $this->fetchMail();
        $this->server->before = null;
        $this->assertSame([InboxItemStatus::Importing, 1], [$this->mailItems($account)[1]->status, $this->mailItems($account)[1]->attempts], 'The download that ended the session counts one attempt on its attachment.');

        $this->server->unusable['1'] = MessageUnusable::UNREADABLE;
        $this->fetchMail($account->id);
        $this->assertSame([['a.pdf', InboxItemStatus::New, 0], ['b.pdf', InboxItemStatus::Importing, 2], ['c.pdf', InboxItemStatus::New, 0]], array_map(fn (InboxItem $item) => [$item->original_name, $item->status, $item->attempts], $this->mailItems($account)), 'A refused structure (a NO that may pass) never fails the attachment still waiting, and the next message is taken.');
        $this->assertSame([MailMessage::OUTCOME_PROCESSING, MailMessage::ACTION_NONE, null], [$this->record($account, 1)?->outcome, $this->record($account, 1)?->action, $account->refresh()->last_error]);
        $this->assertSame([[2, 'Contexico/Processed']], $this->callsOf('move'), 'The message being finished stays in the folder with its attachment.');

        unset($this->server->unusable['1']);
        $this->server->crashes['headers'] = new MessageUnusable(MessageUnusable::UNREADABLE);
        $this->fetchMail($account->id);
        $this->assertSame([InboxItemStatus::Importing, 3], [$this->mailItems($account)[1]->status, $this->mailItems($account)[1]->attempts], 'Refused headers wait as well.');

        unset($this->server->crashes['headers']);
        $this->server->calls = [];
        $this->fetchMail($account->id);
        $this->assertSame([['a.pdf', InboxItemStatus::New], ['b.pdf', InboxItemStatus::New], ['c.pdf', InboxItemStatus::New]], array_map(fn (InboxItem $item) => [$item->original_name, $item->status], $this->mailItems($account)), 'No item about the whole message was planned from the refusal.');
        $this->assertSame([[MailMessage::OUTCOME_IMPORTED, 2, MailMessage::ACTION_DONE], [[1, 'Contexico/Processed']]], [[$this->record($account, 1)?->outcome, $this->record($account, 1)?->items, $this->record($account, 1)?->action], $this->callsOf('move')]);

        $this->deliverPdfs(3, ['d.pdf', 'e.pdf']);
        $this->crashAt('savePart', [3, '3']);
        $this->fetchMail($account->id);
        $this->server->before = null;
        $this->server->unusable['3'] = MessageUnusable::UNREADABLE;
        $this->server->calls = [];
        foreach ([1, 2, 3] as $run) {
            $this->assertSame([], $this->callsOf('move'), "Still waiting before run $run.");
            $this->fetchMail($account->id);
        }

        $this->assertSame([['d.pdf', InboxItemStatus::New, null, 0], ['e.pdf', InboxItemStatus::Failed, InboxError::MessageUnreadable, 4]], array_map(fn (InboxItem $item) => [$item->original_name, $item->status, $item->error_code, $item->attempts], array_slice($this->mailItems($account), 3)), 'After max_attempts runs the attachment fails with the code of the message, without an item about the whole message.');
        $this->assertSame([[MailMessage::OUTCOME_IMPORTED, 2, MailMessage::ACTION_DONE], [[3, 'Contexico/Processed']]], [[$this->record($account, 3)?->outcome, $this->record($account, 3)?->items, $this->record($account, 3)?->action], $this->callsOf('move')]);
        $this->assertSame(1, AuditEvent::query()->where('event', AuditEventType::InboxItemFailed->value)->count());
    }

    public function test_a_mailbox_pointed_at_another_user_never_finishes_or_acts_on_a_message_under_an_old_number(): void
    {
        $account = $this->mailbox(['username' => 'alice@example.test']);
        $this->deliverPdfs(1, ['alice-1.pdf']);
        $this->deliverPdfs(2, ['alice-2a.pdf', 'alice-2b.pdf']);
        $this->server->errors['move'] = 'action_failed';
        $this->crashAt('savePart', [2, '3']);
        $this->fetchMail();
        $this->assertSame([MailMessage::ACTION_FAILED, MailMessage::OUTCOME_PROCESSING], [$this->record($account, 1)?->action, $this->record($account, 2)?->outcome]);

        unset($this->server->errors['move']);
        $this->server->before = null;
        $this->repoint($account, ['username' => 'bob@example.test']);

        $this->assertSame([['alice-1.pdf', InboxItemStatus::New, null], ['alice-2a.pdf', InboxItemStatus::New, null], ['alice-2b.pdf', InboxItemStatus::Failed, InboxError::MessageGone]], array_map(fn (InboxItem $item) => [$item->original_name, $item->status, $item->error_code], $this->mailItems($account)), 'What the old target left open is closed when the mailbox points elsewhere (T6).');
        $this->assertSame([[MailMessage::OUTCOME_IMPORTED, MailMessage::ACTION_SKIPPED], [MailMessage::OUTCOME_GONE, MailMessage::ACTION_SKIPPED]], [[$this->record($account, 1)?->outcome, $this->record($account, 1)?->action], [$this->record($account, 2)?->outcome, $this->record($account, 2)?->action]]);
        $this->assertSame(2, $account->refresh()->epoch, 'Another user name starts a new epoch in the same transaction.');

        $this->server->uids['INBOX'] = [];
        $this->server->parts = [];
        $this->deliverPdfs(1, ['bob-1.pdf']);
        $this->deliverPdfs(2, ['bob-2.pdf']);
        $this->deliverPdfs(3, ['bob-3.pdf']);
        $this->server->calls = [];
        $this->fetchMail($account->id);

        $this->assertSame([[1, 'Contexico/Processed'], [2, 'Contexico/Processed'], [3, 'Contexico/Processed']], $this->callsOf('move'), 'The same UIDVALIDITY and UIDs name other messages on the new target: final or gone under the old one, they still are new messages of the new epoch.');
        $this->assertSame([], $this->callsOf('markSeen'));
        $this->assertSame(['alice-1.pdf', 'alice-2a.pdf', 'alice-2b.pdf', 'bob-1.pdf', 'bob-2.pdf', 'bob-3.pdf'], array_map(fn (InboxItem $item) => $item->original_name, $this->mailItems($account)));
        $this->assertSame([[MailMessage::OUTCOME_IMPORTED, MailMessage::ACTION_SKIPPED], [MailMessage::OUTCOME_GONE, MailMessage::ACTION_SKIPPED]], [[$this->record($account, 1)?->outcome, $this->record($account, 1)?->action], [$this->record($account, 2)?->outcome, $this->record($account, 2)?->action]], 'Nothing of an old record is finished or acted on.');
        foreach ([1, 2, 3] as $uid) {
            $this->assertSame([MailMessage::OUTCOME_IMPORTED, MailMessage::ACTION_DONE], [$this->record($account, $uid, epoch: 2)?->outcome, $this->record($account, $uid, epoch: 2)?->action], "UID $uid of the new epoch.");
        }
        $alice = $this->mailItems($account)[0];
        $bob = $this->mailItems($account)[3];
        $this->assertSame(["mail:$account->id/1/1/1/2", "mail:$account->id/2/1/1/2"], [$alice->source_name, $bob->source_name], 'The synthetic source names the epoch (T2).');
        $this->assertSame([MailboxFetch::fingerprint($account->id, 1, 'INBOX', 1, 1, '2'), MailboxFetch::fingerprint($account->id, 2, 'INBOX', 1, 1, '2')], [$alice->source_fingerprint, $bob->source_fingerprint]);
        $this->assertNotSame($alice->source_fingerprint, $bob->source_fingerprint, 'The same folder, UIDVALIDITY, UID and part give another fingerprint in another epoch.');
        $this->assertSame(1, AuditEvent::query()->where('event', AuditEventType::InboxItemFailed->value)->count());

        $this->server->uids['INBOX'] = [];
        $this->deliverPdfs(4, ['bob-4a.pdf', 'bob-4b.pdf']);
        $this->crashAt('savePart', [4, '3']);
        $this->fetchMail($account->id);
        $this->server->before = null;
        $this->repoint($account, ['name' => 'Jen nový název RUN', 'after_action' => MailAccount::AFTER_SEEN]);
        $this->assertSame([MailMessage::OUTCOME_PROCESSING, InboxItemStatus::Importing, 2], [$this->record($account, 4, epoch: 2)?->outcome, $this->mailItems($account)[7]->status, $account->refresh()->epoch], 'Another name, action or secret is the same mailbox: nothing is closed.');
        $this->server->calls = [];
        $this->fetchMail($account->id);
        $this->assertSame([MailMessage::OUTCOME_IMPORTED, InboxItemStatus::New, [[4]]], [$this->record($account, 4, epoch: 2)?->outcome, $this->mailItems($account)[7]->status, $this->callsOf('markSeen')]);

        $this->server->uids['INBOX'] = [];
        $this->deliverPdfs(5, ['bob-5a.pdf', 'bob-5b.pdf']);
        $this->crashAt('savePart', [5, '3']);
        $this->fetchMail($account->id);
        $this->server->before = null;
        $this->repoint($account, ['port' => 1993, 'encryption' => 'starttls']);
        $this->assertSame([3, MailMessage::OUTCOME_GONE, InboxItemStatus::Failed], [$account->refresh()->epoch, $this->record($account, 5, epoch: 2)?->outcome, $this->mailItems($account)[9]->status], 'Another port or encryption may reach another server: a new epoch closes what the old one left open.');
        $this->server->calls = [];
        $this->fetchMail($account->id);
        $this->assertSame([MailMessage::OUTCOME_IMPORTED, ['bob-5a.pdf', 'bob-5b.pdf'], [[5]]], [$this->record($account, 5, epoch: 3)?->outcome, array_map(fn (InboxItem $item) => $item->original_name, array_slice($this->mailItems($account), 10)), $this->callsOf('markSeen')], 'The message still in the folder is taken again in the new epoch.');
    }

    public function test_a_message_of_an_earlier_epoch_is_recognised_by_its_message_id_and_gets_the_action_in_the_new_one(): void
    {
        $account = $this->mailbox(['username' => 'alice@example.test']);
        $this->deliverPdfs(1, ['faktura.pdf'], $this->sender(messageId: '<m1@acme.example>'));
        $this->deliver(2, [$this->body('1')], [], $this->sender(messageId: '<text@acme.example>'));
        $this->fetchMail();
        $this->assertSame([[MailMessage::OUTCOME_IMPORTED, MailMessage::ACTION_DONE], [MailMessage::OUTCOME_NO_ATTACHMENT, MailMessage::ACTION_SKIPPED]], [[$this->record($account, 1)?->outcome, $this->record($account, 1)?->action], [$this->record($account, 2)?->outcome, $this->record($account, 2)?->action]]);

        $this->repoint($account, ['username' => 'bob@example.test']);
        $this->deliverPdfs(3, ['nova.pdf'], $this->sender(messageId: '<m3@acme.example>'));
        $this->server->calls = [];
        $this->fetchMail($account->id);

        $this->assertSame(['faktura.pdf', 'nova.pdf'], array_map(fn (InboxItem $item) => $item->original_name, $this->mailItems($account)), 'The message delivered to both accounts, here under the same UID, is not imported twice.');
        $recognised = $this->record($account, 1, epoch: 2);
        $this->assertSame([MailMessage::OUTCOME_IMPORTED, 0, MailMessage::ACTION_DONE], [$recognised?->outcome, $recognised?->items, $recognised?->action], 'P0-R2: the earlier epoch moved its own copy; this one gets the action in the new account.');
        $this->assertSame([MailMessage::OUTCOME_NO_ATTACHMENT, MailMessage::ACTION_SKIPPED], [$this->record($account, 2, epoch: 2)?->outcome, $this->record($account, 2, epoch: 2)?->action]);
        $this->assertSame([[1, 'Contexico/Processed'], [3, 'Contexico/Processed']], $this->callsOf('move'));
        $this->assertSame([[3, '2', 20480 * 1024]], $this->callsOf('savePart'), 'A recognised message is never downloaded.');
        $this->assertNull($account->refresh()->notice, 'A new account is no renumbering of the folder.');

        $this->server->statuses['INBOX'] = ['uidvalidity' => 2, 'uidnext' => 12];
        $this->server->uids['INBOX'] = [11];
        $this->server->headers[11] = $this->server->headers[1];
        $this->server->structures[11] = $this->server->structures[1];
        $this->server->sizes[11] = $this->server->sizes[1];
        $this->server->calls = [];
        $this->fetchMail($account->id);

        $this->assertSame([MailMessage::OUTCOME_IMPORTED, MailMessage::ACTION_SKIPPED], [$this->record($account, 11, 2, epoch: 2)?->outcome, $this->record($account, 11, 2, epoch: 2)?->action], 'Within one epoch an action done before a renumbering is not repeated (P0-R2).');
        $this->assertSame([], $this->callsOf('move'));
        $this->assertSame(2, InboxItem::query()->count());
    }

    public function test_only_a_change_of_the_account_starts_a_new_epoch(): void
    {
        $account = $this->mailbox();
        $this->server->statuses['Faktury'] = ['uidvalidity' => 1, 'uidnext' => 1];
        foreach ([['name' => 'Nový název RUN'], ['folder' => 'Faktury'], ['after_action' => MailAccount::AFTER_SEEN], ['processed_folder' => 'Archiv'], []] as $changes) {
            $this->repoint($account, $changes);
        }
        $this->assertSame(1, $account->refresh()->epoch, 'Name, watched folder, action, folder of the move and a new secret keep the epoch.');

        foreach ([['host' => 'imap2.example.test'], ['port' => 1993], ['encryption' => 'starttls'], ['username' => 'jiny@example.test']] as $index => $changes) {
            $this->repoint($account, $changes);
            $this->assertSame($index + 2, $account->refresh()->epoch, (string) json_encode($changes));
        }
        $this->assertSame(['mailbox_id' => $account->id, 'fields' => ['username'], 'secret' => 'changed'], AuditEvent::query()->where('event', AuditEventType::MailboxUpdated->value)->orderByDesc('id')->firstOrFail()->context, 'The epoch is no setting of the administrator: the audit names only the changed fields.');
        $this->assertSame(['auth', 'host', 'port', 'encryption', 'username', 'ms_client_id', 'ms_tenant'], MailAccounts::EPOCH_FIELDS);
    }

    public function test_pointing_the_mailbox_at_another_user_during_a_fetch_stops_it_and_nothing_is_written_over_the_closed_items(): void
    {
        $account = $this->mailbox(['username' => 'alice@example.test']);
        $this->deliverPdfs(1, ['a.pdf', 'b.pdf']);
        $this->deliverPdfs(2, ['c.pdf']);
        $this->server->before = function (string $method, array $arguments) use ($account): void {
            if ($method === 'savePart' && $arguments === [1, '3', 20480 * 1024]) {
                $this->server->before = null;
                $this->repoint($account, ['username' => 'bob@example.test']);
            }
        };

        $summary = $this->fetchMail();

        $this->assertSame([['a.pdf', InboxItemStatus::New, null], ['b.pdf', InboxItemStatus::Failed, InboxError::MessageGone]], array_map(fn (InboxItem $item) => [$item->original_name, $item->status, $item->error_code], $this->mailItems($account)), 'The take-over of the second attachment saw the new target and wrote nothing.');
        $this->assertSame([MailMessage::OUTCOME_GONE, null], [$this->record($account, 1)?->outcome, $this->record($account, 2)]);
        $this->assertSame([[], 0], [$this->callsOf('move'), $summary['errors']]);
    }

    public function test_a_download_that_ends_the_session_counts_an_attempt_on_its_part_only_and_never_blocks_the_mailbox(): void
    {
        $account = $this->mailbox();
        $this->deliverPdfs(1, ['a.pdf', 'b.pdf', 'c.pdf']);
        $this->deliverPdfs(2, ['d.pdf']);
        $this->crashAt('savePart', [1, '3']);

        foreach ([1, 2] as $run) {
            $this->fetchMail($account->id);
            $this->assertSame([['a.pdf', InboxItemStatus::New, 0], ['b.pdf', InboxItemStatus::Importing, $run], ['c.pdf', InboxItemStatus::Importing, 0]], array_map(fn (InboxItem $item) => [$item->original_name, $item->status, $item->attempts], $this->mailItems($account)), "Run $run: only the part whose download ended the session counts; the part after it was never tried.");
            $this->assertSame([MailMessage::OUTCOME_PROCESSING, 0, null, 'server_error'], [$this->record($account, 1)?->outcome, $this->record($account, 1)?->attempts, $this->record($account, 2), $account->refresh()->last_error]);
        }

        $this->fetchMail($account->id);
        $this->assertSame([['a.pdf', InboxItemStatus::New, null], ['b.pdf', InboxItemStatus::Failed, InboxError::MessageUnreadable], ['c.pdf', InboxItemStatus::Importing, null]], array_map(fn (InboxItem $item) => [$item->original_name, $item->status, $item->error_code], $this->mailItems($account)), 'At max_attempts runs the part fails with message_unreadable; the rest of the message is still taken.');
        $this->assertSame([MailMessage::OUTCOME_PROCESSING, []], [$this->record($account, 1)?->outcome, $this->callsOf('move')]);

        $this->server->calls = [];
        $this->fetchMail($account->id);
        $this->assertSame([InboxItemStatus::New, MailMessage::OUTCOME_IMPORTED, 3, MailMessage::ACTION_DONE], [$this->mailItems($account)[2]->status, $this->record($account, 1)?->outcome, $this->record($account, 1)?->items, $this->record($account, 1)?->action]);
        $this->assertSame([[[1, '4']], [[1, 'Contexico/Processed'], [2, 'Contexico/Processed']], null], [array_map(fn (array $call): array => array_slice($call, 0, 2), array_values(array_filter($this->callsOf('savePart'), fn (array $call): bool => $call[0] === 1))), $this->callsOf('move'), $account->refresh()->last_error], 'The failed part is never downloaded again; the message that waited behind it is taken.');
    }

    public function test_an_action_given_up_gets_one_more_try_when_the_mailbox_is_saved_or_fetch_now_is_asked(): void
    {
        $account = $this->mailbox();
        $this->deliverPdfs(1, ['a.pdf']);
        $this->server->before = function (string $method, array $arguments): void {
            if ($method === 'move' && $arguments[0] === 1) {
                throw new RuntimeException('the connection broke');
            }
        };
        foreach ([1, 2, 3, 4] as $run) {
            $this->fetchMail($account->id);
        }
        $this->assertSame([MailMessage::ACTION_FAILED, 3, null, 'action_failed', 3], [$this->record($account, 1)?->action, $this->record($account, 1)?->attempts, $account->refresh()->last_error, $account->notice, count($this->callsOf('move'))], 'Given up after max_attempts runs.');

        $this->deliverPdfs(2, ['b.pdf']);
        $this->repoint($account, ['processed_folder' => 'Archiv']);
        $this->assertSame([MailMessage::ACTION_FAILED, 2, 1], [$this->record($account, 1)?->action, $this->record($account, 1)?->attempts, $account->refresh()->epoch], 'Saving a changed mailbox gives the action one more try.');
        $this->server->calls = [];
        $this->fetchMail($account->id);
        $this->assertSame([[[1, 'Archiv']], MailMessage::ACTION_FAILED, 3, null], [$this->callsOf('move'), $this->record($account, 1)?->action, $this->record($account, 1)?->attempts, $this->record($account, 2)], 'The cause is not fixed: the try ends the session again and gives the action up at once.');
        $this->server->calls = [];
        $this->fetchMail($account->id);
        $this->assertSame([[[2, 'Archiv']], MailMessage::ACTION_DONE], [$this->callsOf('move'), $this->record($account, 2)?->action], 'The new message waited for one run only.');

        $this->server->before = null;
        $this->fetchNow($account);
        $this->assertSame([2], MailMessage::query()->where('uid', 1)->pluck('attempts')->all(), 'Fetch now gives it one more try as well.');
        $this->server->calls = [];
        $this->fetchMail($account->id);
        $this->assertSame([[[1, 'Archiv']], MailMessage::ACTION_DONE, null], [$this->callsOf('move'), $this->record($account, 1)?->action, $account->refresh()->notice], 'The server was repaired: the action runs and the warning goes away.');
    }

    public function test_a_new_epoch_forgets_the_notice_and_the_error_of_the_old_target_and_a_run_it_stopped_is_no_success(): void
    {
        $account = $this->mailbox(['username' => 'alice@example.test', 'notice' => 'renumbered', 'last_error' => 'login_failed', 'last_error_at' => now()]);
        $this->repoint($account, ['name' => 'Faktury RUN']);
        $this->assertSame([1, 'renumbered', 'login_failed'], [$account->refresh()->epoch, $account->notice, $account->last_error], 'Another name is the same account: what its runs said stays.');

        $this->repoint($account, ['username' => 'bob@example.test']);
        $this->assertSame([2, null, null, null], [$account->refresh()->epoch, $account->notice, $account->last_error, $account->last_error_at], 'The notice and the error belonged to the old account.');
        $this->server->uids['INBOX'] = [];
        $this->fetchMail($account->id);
        $this->assertSame([null, null], [$account->refresh()->notice, $account->last_error], 'An empty folder of the new account never brings back the renumbering of the old one.');
        $success = $account->last_success_at?->toIso8601String();
        $started = $account->last_run_at?->toIso8601String();
        $this->assertNotNull($success);

        $this->travel(10)->minutes();
        $this->server->capabilities = ['IMAP4REV1'];
        $this->deliverPdfs(1, ['a.pdf', 'b.pdf']);
        $this->server->before = function (string $method, array $arguments) use ($account): void {
            if ($method === 'savePart' && $arguments === [1, '3', 20480 * 1024]) {
                $this->server->before = null;
                $this->repoint($account, ['username' => 'carol@example.test']);
            }
        };
        $this->fetchMail($account->id);

        $account->refresh();
        $this->assertSame([3, null, null, $success], [$account->epoch, $account->notice, $account->last_error, $account->last_success_at?->toIso8601String()], 'The run the change of the account stopped writes neither the notice of the old server (move_unsupported) nor a success.');
        $this->assertNotSame($started, $account->last_run_at?->toIso8601String(), 'Its start is written.');
        $this->assertSame(1, $account->last_summary['items'] ?? null, 'And its counts.');
    }

    public function test_a_working_directory_that_cannot_be_created_is_an_outage_of_the_storage(): void
    {
        $account = $this->mailbox();
        $this->deliverPdfs(1, ['a.pdf']);
        File::ensureDirectoryExists(dirname($this->mailTemp));
        file_put_contents($this->mailTemp, 'a file where the directory should be');

        $this->fetchMail();

        $this->assertSame([[InboxItemStatus::Importing], 'storage_unavailable'], [array_map(fn (InboxItem $item) => $item->status, $this->mailItems($account)), $account->refresh()->last_error]);
        File::delete($this->mailTemp);
        $this->fetchMail($account->id);
        $this->assertSame([InboxItemStatus::New], array_map(fn (InboxItem $item) => $item->status, $this->mailItems($account)));
    }

    public function test_the_outcome_waits_for_every_item_and_is_never_written_over_a_closed_record(): void
    {
        $account = $this->mailbox();
        $this->deliverPdfs(1, ['a.pdf']);
        $this->deliverPdfs(2, ['b.pdf']);
        $this->server->before = function (string $method, array $arguments) use ($account): void {
            if ($method === 'savePart' && $arguments[0] === 1) {
                $late = new InboxItem;
                $late->forceFill(['status' => InboxItemStatus::Importing, 'original_name' => 'pozdni.pdf', 'source_name' => 'mail:x', 'source_fingerprint' => hash('sha256', 'late'), 'source_kind' => InboxItem::SOURCE_MAIL, 'mail_account_id' => $account->id, 'mail_message_id' => $this->record($account, 1)?->id, 'attempts' => 0])->save();
            }
            if ($method === 'savePart' && $arguments[0] === 2) {
                MailMessage::query()->whereKey($this->record($account, 2)?->id)->update(['outcome' => MailMessage::OUTCOME_GONE]);
            }
        };

        $this->fetchMail();

        $this->assertSame([MailMessage::OUTCOME_PROCESSING, MailMessage::OUTCOME_GONE], [$this->record($account, 1)?->outcome, $this->record($account, 2)?->outcome]);
        $this->assertSame([], $this->callsOf('move'), 'No action for a message whose outcome is not written.');
    }

    public function test_a_mailbox_switched_off_before_its_turn_is_left_out_and_a_failing_record_of_the_state_never_stops_the_others(): void
    {
        Carbon::setTestNow('2026-11-26 10:00:00');
        $first = $this->mailbox(['last_run_at' => '2026-11-26 09:00:00']);
        $second = $this->mailbox(['last_run_at' => '2026-11-26 09:30:00']);
        $third = $this->mailbox(['last_run_at' => '2026-11-26 09:40:00']);
        $this->deliverPdfs(1, ['a.pdf']);
        $this->server->before = function (string $method) use ($second): void {
            if ($method === 'headers') {
                MailAccount::query()->whereKey($second->id)->update(['enabled' => false]);
            }
        };
        MailAccount::saving(function (MailAccount $account) use ($first): void {
            if ($account->id === $first->id && $account->isDirty('last_summary')) {
                throw new RuntimeException('the database went away');
            }
        });

        $summary = $this->fetchMail();

        $this->assertSame([[$first->id, $third->id], 1, 2], [$summary['mailboxes'], $summary['errors'], $summary['items']], 'The failure of the first is counted, the switched-off one is left out, the third goes on.');
        $this->assertSame(2, $summary['messages'], 'What the first took over stays counted in the summary of the run, although its own state could not be recorded.');
        $this->assertCount(1, $this->mailItems($first), 'What the first took over stays.');
        $this->assertSame(['2026-11-26 09:30:00', null, '2026-11-26 10:00:00'], [$second->refresh()->last_run_at?->toDateTimeString(), $third->refresh()->last_error, $third->last_run_at?->toDateTimeString()]);
    }

    public function test_the_budget_also_ends_the_actions_still_pending(): void
    {
        config(['contexico.mail.run_seconds' => 240]);
        $account = $this->mailbox();
        $this->server->errors['move'] = 'action_failed';
        $this->deliverPdfs(1, ['a.pdf']);
        $this->deliverPdfs(2, ['b.pdf']);
        $this->fetchMail();
        unset($this->server->errors['move']);
        $this->deliverPdfs(3, ['c.pdf']);
        $this->server->before = function (string $method): void {
            if ($method === 'move') {
                $this->clock += 300;
            }
        };
        $this->server->calls = [];

        $this->fetchMail($account->id);

        $this->assertSame([[1, 'Contexico/Processed']], $this->callsOf('move'), 'After the deadline no further action and no new message.');
        $this->assertSame([MailMessage::ACTION_DONE, MailMessage::ACTION_FAILED, null], [$this->record($account, 1)?->action, $this->record($account, 2)?->action, $this->record($account, 3)]);
    }

    /**
     * An administrator changes the settings of $account through MailAccounts::update(), with a new secret (a change of
     * the target needs one and a successful test against the fake server).
     *
     * @param  array{name?: string, auth?: string, host?: string, port?: int, encryption?: string, username?: string, folder?: string, after_action?: string, processed_folder?: string}  $changes
     */
    private function repoint(MailAccount $account, array $changes): void
    {
        $admin = User::factory()->admin()->create();
        $request = Request::create('/api/admin/mail-accounts/'.$account->id, 'PUT');
        $request->setUserResolver(fn () => $admin);
        $current = MailAccount::query()->findOrFail($account->id);
        app(MailAccounts::class)->update($request, $current, [...MailAccounts::settingsOf($current), ...$changes], 'Nove-heslo-RUN-1');
    }

    /**
     * An administrator asks to fetch $account now through MailAccounts::requestFetch() (Stáhnout nyní).
     */
    private function fetchNow(MailAccount $account): void
    {
        $admin = User::factory()->admin()->create();
        $request = Request::create('/api/admin/mail-accounts/'.$account->id.'/fetch', 'POST');
        $request->setUserResolver(fn () => $admin);
        app(MailAccounts::class)->requestFetch($request, MailAccount::query()->findOrFail($account->id));
    }

    /**
     * Makes the process crash right before the call of $method with exactly $arguments (the first of them).
     *
     * @param  list<mixed>  $arguments
     */
    private function crashAt(string $method, array $arguments): void
    {
        $this->server->before = function (string $called, array $given) use ($method, $arguments): void {
            if ($called === $method && array_slice($given, 0, count($arguments)) === $arguments) {
                throw new RuntimeException('killed');
            }
        };
    }
}
