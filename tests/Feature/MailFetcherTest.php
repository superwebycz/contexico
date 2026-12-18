<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\Enums\InboxError;
use App\Enums\InboxItemStatus;
use App\Jobs\ExtractInboxItemText;
use App\MailImport\MailboxException;
use App\MailImport\MailboxFetch;
use App\MailImport\MessageHeaders;
use App\MailImport\MessagePart;
use App\MailImport\MessageUnusable;
use App\Models\AuditEvent;
use App\Models\InboxItem;
use App\Models\InboxItemText;
use App\Models\MailMessage;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Concerns\BuildsMailFetch;
use Tests\TestCase;

/**
 * Milestone 30, part B (R4, R5, R6, T6, T7, T8, T9, refinements 3, 7, 15): the fetch takes every message since the
 * fixed lower bound, read or not, once; the attachments become items of the Inbox with the sender and the subject of
 * the message they lie in, through the same checks and storage as files of the watched folder; what cannot be taken
 * gives a failed item without a file; a message without a usable attachment stays as it is.
 */
class MailFetcherTest extends TestCase
{
    use BuildsMailFetch, RefreshDatabase;

    public function test_two_pdfs_and_a_logo_give_two_items_with_the_sender_and_the_subject_and_the_message_is_moved(): void
    {
        Queue::fake();
        Carbon::setTestNow('2026-11-26 10:00:00');
        $account = $this->mailbox();
        $headers = new MessageHeaders('invoices@acme.example', 'Acme s.r.o.', 'Faktura RUN41 listopad', CarbonImmutable::parse('2026-11-25 09:30:00'), '<inv-1@acme.example>', CarbonImmutable::parse('2026-11-25 09:31:00'));
        $this->deliver(7, [
            $this->body('1.1.1'),
            $this->body('1.1.2', 'text/html'),
            $this->attachment('1.2', 'logo.png', 'image/png', 900, 'inline', contentId: 'logo@acme.example'),
            $this->attachment('2', 'faktura-1.pdf'),
            $this->attachment('3', 'faktura-2.pdf'),
        ], ['1.2' => $this->fixture('sample.png'), '2' => $this->fixture('sample.pdf'), '3' => $this->fixture('sample.pdf').'2'], $headers);
        $this->server->contentIds = ['7:1.1.2' => ['logo@acme.example']];

        $summary = $this->fetchMail();

        $this->assertSame(['result' => 'ok', 'mailboxes' => [$account->id], 'messages' => 1, 'no_attachment' => 0, 'items' => 2, 'failed' => 0, 'errors' => 0], $summary);
        $items = $this->mailItems($account);
        $this->assertSame(['faktura-1.pdf', 'faktura-2.pdf'], array_map(fn (InboxItem $item) => $item->original_name, $items), 'The logo the HTML refers to is left out.');
        $record = $this->record($account, 7);
        $this->assertNotNull($record);
        foreach ($items as $index => $item) {
            $part = (string) ($index + 2);
            $this->assertSame([InboxItemStatus::New, 'mail', $account->id, $record->id, 'invoices@acme.example', 'Acme s.r.o.', null, 'Faktura RUN41 listopad', '2026-11-25 09:30:00', null, null, 'application/pdf'],
                [$item->status, $item->source_kind, $item->mail_account_id, $item->mail_message_id, $item->mail_from_address, $item->mail_from_name, $item->mail_forwarded_by, $item->mail_subject, $item->getRawOriginal('mail_date'), $item->archive_kind, $item->archive_path, $item->mime_type]);
            $this->assertSame("mail:$account->id/1/1/7/$part", $item->source_name, 'A synthetic source, never a file of the watched folder (T2).');
            $this->assertSame(hash('sha256', "mail\0".$account->id."\0"."1\0"."INBOX\0"."1\0"."7\0".$part), $item->source_fingerprint);
            $this->assertSame(MailboxFetch::fingerprint($account->id, 1, 'INBOX', 1, 7, $part), $item->source_fingerprint);
            $this->assertTrue(Storage::disk('documents')->exists((string) $item->storage_key));
            $this->assertSame(['item_id' => $item->id, 'size' => $item->size_bytes, 'mime_type' => 'application/pdf', 'mail_account_id' => $account->id], AuditEvent::query()->where('event', AuditEventType::InboxItemImported->value)->where('subject_id', $item->id)->sole()->context, 'Only identifiers in the audit (T9).');
            $this->assertSame('pending', InboxItemText::query()->where('inbox_item_id', $item->id)->sole()->status->value, 'The text goes to the queue as for a file of the folder.');
        }
        Queue::assertPushed(ExtractInboxItemText::class, 2);
        $this->assertSame([MailMessage::OUTCOME_IMPORTED, 2, MailMessage::ACTION_DONE, hash('sha256', 'inv-1@acme.example'), '2026-11-25 09:31:00'], [$record->outcome, $record->items, $record->action, $record->message_id_hash, $record->received_at?->toDateTimeString()]);
        $this->assertSame([[7, 'Contexico/Processed']], $this->callsOf('move'));
        $this->assertSame([[7, '1.1.2', 20480 * 1024]], $this->callsOf('referencedContentIds'), 'One read of the HTML, within the limit of an attachment (P0-T11).');
        $this->assertSame([[7, '2', 20480 * 1024], [7, '3', 20480 * 1024]], $this->callsOf('savePart'), 'The logo is never downloaded.');

        $account->refresh();
        $this->assertSame(['messages' => 1, 'no_attachment' => 0, 'items' => 2, 'failed' => 0], $account->last_summary);
        $this->assertSame(['2026-11-26 10:00:00', '2026-11-26 10:00:00', null, null, null], [$account->last_run_at?->toDateTimeString(), $account->last_success_at?->toDateTimeString(), $account->last_error, $account->last_error_at, $account->notice]);
        $this->assertSame([], glob($this->mailTemp.'/*'), 'The working directory of the message is removed.');
    }

    public function test_messages_since_the_fixed_lower_bound_are_taken_read_or_not_and_the_older_ones_never(): void
    {
        Carbon::setTestNow('2026-11-26 10:00:00');
        $account = $this->mailbox(['fetch_from' => '2026-11-19']);
        $this->deliverPdfs(1, ['stara.pdf']);
        $this->deliverPdfs(2, ['den-meze.pdf']);
        $this->deliverPdfs(3, ['nova.pdf']);
        $this->server->received = [1 => '2026-11-18', 2 => '2026-11-19', 3 => '2026-11-26'];

        $this->fetchMail();
        Carbon::setTestNow('2026-12-31 10:00:00');
        $this->deliverPdfs(4, ['pozdejsi.pdf']);
        $this->server->received[4] = '2026-12-31';
        $this->fetchMail();

        $this->assertSame(['den-meze.pdf', 'nova.pdf', 'pozdejsi.pdf'], array_map(fn (InboxItem $item) => $item->original_name, $this->mailItems($account)));
        $this->assertSame([['INBOX', '2026-11-19'], ['INBOX', '2026-11-19']], $this->callsOf('uidsSince'), 'The bound is the day the mailbox was added minus 7 days and never moves (R4).');
        $this->assertNotContains('UNSEEN', array_merge(...array_map(fn (array $call) => $call['arguments'], $this->server->calls)), 'Read and unread alike, no UNSEEN.');
        $this->assertSame([], $this->callsOf('markSeen'), 'Nothing is marked read when the action is move.');
    }

    public function test_known_messages_are_left_out_before_the_limit_so_fifty_without_attachment_never_block_the_next_ones(): void
    {
        config(['contexico.mail.messages_per_run' => 50]);
        $account = $this->mailbox();
        for ($uid = 1; $uid <= 50; $uid++) {
            $this->deliver($uid, [$this->body('1')]);
        }
        $this->deliverPdfs(51, ['faktura-51.pdf']);
        $this->deliverPdfs(52, ['faktura-52.pdf']);

        $first = $this->fetchMail();
        $this->assertSame([50, 0], [$first['no_attachment'], $first['items']], 'Fifty messages per run, oldest first.');
        $this->server->calls = [];
        $second = $this->fetchMail($account->id);

        $this->assertSame([0, 2], [$second['no_attachment'], $second['items']], 'The known UIDs do not count against the limit (R4).');
        $this->assertSame([[51], [52]], $this->callsOf('headers'), 'No known message is read again.');
        $this->assertSame(52, MailMessage::query()->count());
        $this->assertSame(50, MailMessage::query()->where('outcome', MailMessage::OUTCOME_NO_ATTACHMENT)->where('action', MailMessage::ACTION_SKIPPED)->count());
        $this->assertSame([[51, 'Contexico/Processed'], [52, 'Contexico/Processed']], $this->callsOf('move'), 'A message without a usable attachment gets no action (R5).');
    }

    public function test_after_an_outage_everything_that_came_meanwhile_is_caught_up_run_by_run(): void
    {
        config(['contexico.mail.messages_per_run' => 3]);
        $account = $this->mailbox();
        $this->server->errors['connect'] = 'connect_failed';
        $this->fetchMail();
        $this->assertSame([[], 0, 'connect_failed'], [$this->mailItems($account), MailMessage::query()->count(), $account->refresh()->last_error], 'A failed connection gives no item and no record (refinement 10).');

        unset($this->server->errors['connect']);
        foreach ([9, 3, 5, 1, 7, 2, 8] as $uid) {
            $this->deliverPdfs($uid, ["f$uid.pdf"]);
        }
        $runs = [];
        for ($run = 0; $run < 3; $run++) {
            $runs[] = array_map(fn (InboxItem $item) => $item->original_name, $this->mailItems($account));
            $this->fetchMail($account->id);
        }
        $runs[] = array_map(fn (InboxItem $item) => $item->original_name, $this->mailItems($account));

        $this->assertSame([[], ['f1.pdf', 'f2.pdf', 'f3.pdf'], ['f1.pdf', 'f2.pdf', 'f3.pdf', 'f5.pdf', 'f7.pdf', 'f8.pdf'], ['f1.pdf', 'f2.pdf', 'f3.pdf', 'f5.pdf', 'f7.pdf', 'f8.pdf', 'f9.pdf']], $runs, 'Oldest first, three per run.');
        $this->assertNull($account->refresh()->last_error, 'The error disappears with the first successful run.');
    }

    public function test_messages_without_a_usable_attachment_stay_as_they_are_with_only_a_record(): void
    {
        $account = $this->mailbox();
        $this->deliver(1, [$this->body('1')]);
        $this->deliver(2, [$this->body('1'), new MessagePart('2', 'text/calendar', 'utf-8', '7bit', 300, 'attachment', 'invite.ics')]);
        $this->deliver(3, [$this->body('1'), new MessagePart('2', 'application/pkcs7-signature', encoding: 'base64', size: 300, disposition: 'attachment', filename: 'smime.p7s')]);
        $this->deliver(4, [$this->body('1'), new MessagePart('2', 'text/x-vcard', 'utf-8', '7bit', 300, 'attachment', 'jan.vcf')]);
        $this->deliver(5, [$this->body('1.1'), $this->body('1.2', 'text/html'), $this->attachment('2', 'logo.png', 'image/png', 300, 'inline', contentId: 'logo')], ['2' => $this->fixture('sample.png')]);
        $this->server->contentIds = ['5:1.2' => ['logo']];

        $summary = $this->fetchMail();

        $this->assertSame([5, 0, 0], [$summary['no_attachment'], $summary['messages'], $summary['items']]);
        $this->assertSame([], $this->mailItems($account));
        $this->assertSame(array_fill(0, 5, [MailMessage::OUTCOME_NO_ATTACHMENT, 0, MailMessage::ACTION_SKIPPED]), MailMessage::query()->orderBy('uid')->get()->map(fn (MailMessage $record) => [$record->outcome, $record->items, $record->action])->all());
        $this->assertSame([], [...$this->callsOf('move'), ...$this->callsOf('markSeen'), ...$this->callsOf('savePart')], 'Nothing is downloaded, moved or marked.');
        $this->assertSame(['messages' => 0, 'no_attachment' => 5, 'items' => 0, 'failed' => 0], $account->refresh()->last_summary);
    }

    public function test_a_forwarded_invoice_has_the_sender_of_its_message_and_who_forwarded_it_and_a_zip_is_refused_unopened(): void
    {
        $account = $this->mailbox();
        $outer = new MessageHeaders('kolega@example.test', 'Kolega', 'Fwd: Faktura', CarbonImmutable::parse('2026-11-25 09:00:00'), '<fwd@example.test>');
        $inner = new MessageHeaders('invoices@acme.example', 'Acme', 'Invoice INV-2026-001', CarbonImmutable::parse('2026-11-24 15:00:00'), '<inv@acme.example>');
        $this->deliver(3, [
            $this->body('1'),
            new MessagePart('2', 'message/rfc822', size: 6000, disposition: 'attachment', filename: 'faktura.eml', forwarded: $inner),
            new MessagePart('2.1', 'text/plain', 'utf-8', '7bit', 100, depth: 1, parent: '2', envelope: $inner),
            $this->attachment('2.2', 'INV-2026-001.pdf', depth: 1, parent: '2', envelope: $inner),
            $this->attachment('3', 'faktury.zip', 'application/zip'),
        ], ['2.2' => $this->fixture('sample.pdf'), '3' => $this->fixture('plain.zip')], $outer);

        $this->fetchMail();

        [$invoice, $zip] = $this->mailItems($account);
        $this->assertSame([InboxItemStatus::New, 'INV-2026-001.pdf', 'invoices@acme.example', 'Acme', 'Invoice INV-2026-001', '2026-11-24 15:00:00', 'kolega@example.test'], [$invoice->status, $invoice->original_name, $invoice->mail_from_address, $invoice->mail_from_name, $invoice->mail_subject, $invoice->getRawOriginal('mail_date'), $invoice->mail_forwarded_by], 'Refinement 7.');
        $this->assertSame([InboxItemStatus::Failed, InboxError::UnsupportedType, null, 'kolega@example.test', null], [$zip->status, $zip->error_code, $zip->storage_key, $zip->mail_from_address, $zip->mail_forwarded_by]);
        $this->assertSame(['item_id' => $zip->id, 'error_code' => 'unsupported_type', 'mail_account_id' => $account->id], AuditEvent::query()->where('event', AuditEventType::InboxItemFailed->value)->sole()->context);
        $this->assertSame(2, InboxItem::query()->count(), 'The ZIP is never opened (R6).');
        $this->assertSame(MailMessage::OUTCOME_IMPORTED, $this->record($account, 3)?->outcome);
    }

    public function test_forwarded_messages_are_taken_to_depth_ten_and_a_message_in_depth_eleven_is_one_failed_item(): void
    {
        $account = $this->mailbox();
        $this->deliver(4, $this->nested(10), ['2'.str_repeat('.2', 10) => $this->fixture('sample.pdf')]);
        $this->deliver(5, $this->nested(11), ['2'.str_repeat('.2', 11) => $this->fixture('sample.pdf').'11']);

        $this->fetchMail();

        $this->assertSame([['v-hloubce-10.pdf', InboxItemStatus::New, null], ['v-hloubce-11.eml', InboxItemStatus::Failed, InboxError::MessageTooDeep]], array_map(fn (InboxItem $item) => [$item->original_name, $item->status, $item->error_code], $this->mailItems($account)));
        $this->assertSame([[4, '2'.str_repeat('.2', 10), 20480 * 1024]], $this->callsOf('savePart'), 'Nothing of depth 11 is downloaded.');
        $this->assertSame("mail:$account->id/1/1/5/deep:2".str_repeat('.2', 10), $this->mailItems($account)[1]->source_name, 'The forwarded message in depth 10 carries the one of depth 11.');
        $this->assertSame([MailMessage::OUTCOME_FAILED, MailMessage::ACTION_DONE], [$this->record($account, 5)?->outcome, $this->record($account, 5)?->action], 'A message that gave only failed items still gets the action (R5).');
    }

    public function test_checks_of_the_attachment_refuse_spoofed_empty_and_damaged_files_and_the_limit_decides_before_the_download(): void
    {
        $limit = 20480 * 1024;
        $account = $this->mailbox();
        $this->deliver(6, [
            $this->body('1'),
            $this->attachment('2', 'RUN41-faktura.pdf'),
            $this->attachment('3', 'prazdna.pdf', size: 0),
            $this->attachment('4', 'poskozena.pdf'),
            $this->attachment('5', 'obrovska.pdf', size: MessagePart::encodedLimit('base64', $limit) + 1),
            $this->attachment('6', 'tesne-pod.pdf', size: MessagePart::encodedLimit('base64', $limit)),
        ], ['2' => $this->fixture('program.exe'), '3' => '', '6' => $this->fixture('sample.pdf')], size: 28 * 1024 * 1024);
        $this->server->unusable = ['6:4' => 'damaged_attachment'];

        $this->fetchMail();

        $this->assertSame([
            ['RUN41-faktura.pdf', InboxItemStatus::Failed, InboxError::UnsupportedType],
            ['prazdna.pdf', InboxItemStatus::Failed, InboxError::EmptyFile],
            ['poskozena.pdf', InboxItemStatus::Failed, InboxError::DamagedAttachment],
            ['obrovska.pdf', InboxItemStatus::Failed, InboxError::TooLarge],
            ['tesne-pod.pdf', InboxItemStatus::New, null],
        ], array_map(fn (InboxItem $item) => [$item->original_name, $item->status, $item->error_code], $this->mailItems($account)), 'An attachment just under 20 MB passes (about 27 MB in base64), one over the limit fails without being stored.');
        $this->assertSame(['invoices@acme.example', 'Faktura RUN', false], [$this->mailItems($account)[0]->mail_from_address, $this->mailItems($account)[0]->mail_subject, $this->mailItems($account)[0]->storage_key !== null]);
        $this->assertSame([MailMessage::OUTCOME_IMPORTED, 5, MailMessage::ACTION_DONE], [$this->record($account, 6)?->outcome, $this->record($account, 6)?->items, $this->record($account, 6)?->action]);
        $this->assertCount(1, Storage::disk('documents')->allFiles(), 'Only the file that passed is stored.');
    }

    public function test_a_message_over_the_limit_is_one_failed_item_without_a_download_and_another_run_doubles_nothing(): void
    {
        $account = $this->mailbox();
        $this->deliver(8, [$this->body('1'), $this->attachment('2', 'velka-faktura.pdf', size: 31 * 1024 * 1024)], [], null, 32 * 1024 * 1024);
        $parts = [$this->body('1')];
        for ($index = 2; $index <= 22; $index++) {
            $parts[] = $this->attachment((string) $index, "f$index.pdf", size: 100);
        }
        $this->deliver(9, $parts, array_combine(array_map('strval', range(2, 22)), array_map(fn (int $index) => $this->fixture('sample.pdf').$index, range(2, 22))));
        $this->deliver(10, [$this->body('1'), $this->attachment('2', 'prilohy.pdf', size: 31 * 1024 * 1024)], [], $this->sender(subject: 'Bez přílohy'), 32 * 1024 * 1024);
        $this->server->structures[10] = [$this->body('1')];

        $this->server->errors['move'] = 'action_failed';
        $this->fetchMail();
        $this->server->calls = [];
        $this->fetchMail($account->id);
        $this->fetchMail($account->id);

        $items = collect($this->mailItems($account));
        $large = array_values($items->where('mail_message_id', $this->record($account, 8)?->id)->all());
        $this->assertSame([['velka-faktura.pdf', InboxError::MessageTooLarge, "mail:$account->id/1/1/8/msg"]], array_map(fn (InboxItem $item) => [$item->original_name, $item->error_code, $item->source_name], $large), 'Named by its first attachment (T7).');
        $this->assertSame([['Bez přílohy', InboxError::MessageTooLarge]], $items->where('mail_message_id', $this->record($account, 10)?->id)->map(fn (InboxItem $item) => [$item->original_name, $item->error_code])->values()->all(), 'Without an attachment named by the subject.');
        $many = array_values($items->where('mail_message_id', $this->record($account, 9)?->id)->all());
        $this->assertCount(21, $many);
        $this->assertSame(20, count(array_filter($many, fn (InboxItem $item) => $item->status === InboxItemStatus::New)));
        $this->assertSame(['f22.pdf', InboxError::TooManyAttachments, "mail:$account->id/1/1/9/many"], [$many[20]->original_name, $many[20]->error_code, $many[20]->source_name]);
        $this->assertSame(23, InboxItem::query()->count(), 'Further runs double no failed item (T2).');
        $this->assertSame([], array_filter($this->callsOf('savePart'), fn (array $call) => $call[0] === 8), 'The message over the limit is never downloaded.');
        $this->assertSame([MailMessage::OUTCOME_FAILED, MailMessage::ACTION_FAILED], [$this->record($account, 8)?->outcome, $this->record($account, 8)?->action]);
    }

    /**
     * A message exactly as large as message_max_bytes is taken; only a larger one is refused (T7).
     */
    public function test_a_message_exactly_at_the_limit_is_taken_and_one_byte_more_is_refused(): void
    {
        $account = $this->mailbox();
        $limit = (int) config('contexico.mail.message_max_bytes');
        $this->deliverPdfs(1, ['presne.pdf']);
        $this->server->sizes[1] = $limit;
        $this->deliverPdfs(2, ['moc.pdf']);
        $this->server->sizes[2] = $limit + 1;

        $this->fetchMail();

        $this->assertSame([['presne.pdf', null], ['moc.pdf', InboxError::MessageTooLarge]], array_map(fn (InboxItem $item) => [$item->original_name, $item->error_code], $this->mailItems($account)));
        $this->assertSame([[1, '2', 20480 * 1024]], $this->callsOf('savePart'), 'Only the message within the limit is downloaded.');
    }

    /**
     * Each downloaded attachment is deleted right after it is handed over, so a working directory never holds more than
     * the one being read (T7).
     */
    public function test_the_downloaded_file_of_a_part_is_deleted_before_the_next_part_is_read(): void
    {
        $this->mailbox();
        $this->deliverPdfs(1, ['a.pdf', 'b.pdf', 'c.pdf']);
        $seen = [];
        $this->server->before = function (string $method, array $arguments) use (&$seen): void {
            if ($method === 'savePart') {
                $seen[] = glob($this->mailTemp.'/*/*') ?: [];
            }
        };

        $this->fetchMail();

        $this->assertSame([[], [], []], $seen, 'No file of an earlier part is left when the next one is downloaded.');
    }

    public function test_a_message_the_server_refuses_waits_and_only_after_max_attempts_is_one_failed_item_message_unreadable(): void
    {
        $account = $this->mailbox();
        foreach ([1 => 'a.pdf', 2 => 'b.pdf', 3 => 'c.pdf', 4 => 'd.pdf', 5 => 'e.pdf'] as $uid => $name) {
            $this->deliverPdfs($uid, [$name]);
        }
        $this->server->unusable = ['2' => 'message_too_deep', '3' => 'unreadable', '5' => 'unreadable'];
        $this->server->before = function (string $method, array $arguments): void {
            if ($method === 'headers' && $arguments === [4]) {
                throw new MessageUnusable('unreadable');
            }
        };

        $this->fetchMail();

        $this->assertSame([['a.pdf', null], ['Faktura RUN', InboxError::MessageTooDeep]], array_map(fn (InboxItem $item) => [$item->original_name, $item->error_code], $this->mailItems($account)), 'A refused structure or refused headers (NO) may pass: no item yet; a structure nested too deep fails at once.');
        foreach ([3, 4, 5] as $uid) {
            $record = $this->record($account, $uid);
            $this->assertSame([MailMessage::OUTCOME_PROCESSING, MailMessage::ACTION_NONE, 0, 1], [$record?->outcome, $record?->action, $record?->items, $record?->attempts], "UID $uid waits with one attempt.");
        }
        $this->assertSame([[1, 'Contexico/Processed'], [2, 'Contexico/Processed']], $this->callsOf('move'), 'The run went on with the next messages; a waiting message stays in the folder.');
        $this->assertNull($account->refresh()->last_error, 'A failure of one message is no failure of the mailbox.');

        unset($this->server->unusable['5']);
        $this->server->calls = [];
        $this->fetchMail($account->id);

        $this->assertSame(['e.pdf', InboxItemStatus::New], [$this->mailItems($account)[2]->original_name, $this->mailItems($account)[2]->status], 'A refusal that passed takes the message as usual.');
        $this->assertSame([MailMessage::OUTCOME_IMPORTED, MailMessage::ACTION_DONE, 0], [$this->record($account, 5)?->outcome, $this->record($account, 5)?->action, $this->record($account, 5)?->attempts]);
        $this->assertSame([2, 2], [$this->record($account, 3)?->attempts, $this->record($account, 4)?->attempts]);
        $this->assertSame([[5, 'Contexico/Processed']], $this->callsOf('move'));

        $this->server->calls = [];
        $this->fetchMail($account->id);

        $this->assertSame([['a.pdf', null], ['Faktura RUN', InboxError::MessageTooDeep], ['e.pdf', null], ['Faktura RUN', InboxError::MessageUnreadable], ['zprava-4', InboxError::MessageUnreadable]], array_map(fn (InboxItem $item) => [$item->original_name, $item->error_code], $this->mailItems($account)), 'After max_attempts runs one failed item about the whole message, with the code of email, never the one of the watched folder.');
        $this->assertSame([null, 'invoices@acme.example'], [$this->mailItems($account)[4]->mail_from_address, $this->mailItems($account)[3]->mail_from_address]);
        $this->assertSame([[MailMessage::OUTCOME_FAILED, 1, MailMessage::ACTION_DONE], [MailMessage::OUTCOME_FAILED, 1, MailMessage::ACTION_DONE]], [[$this->record($account, 3)?->outcome, $this->record($account, 3)?->items, $this->record($account, 3)?->action], [$this->record($account, 4)?->outcome, $this->record($account, 4)?->items, $this->record($account, 4)?->action]]);
        $this->assertSame([[3, 'Contexico/Processed'], [4, 'Contexico/Processed']], $this->callsOf('move'), 'Then the message gets the action of the mailbox.');
        $this->assertSame(5, MailMessage::query()->count(), 'One record per message, also after the runs it waited.');
        $this->assertSame('Zprávu se nepodařilo přečíst ze serveru.', trans('dms.inbox.errors.message_unreadable', [], 'cs'));
        $this->assertSame('The message could not be read from the server.', trans('dms.inbox.errors.message_unreadable', [], 'en'));
    }

    public function test_a_message_whose_read_ends_the_session_counts_an_attempt_and_never_blocks_the_mailbox(): void
    {
        $account = $this->mailbox();
        $this->deliverPdfs(1, ['a.pdf']);
        $this->deliverPdfs(2, ['b.pdf']);
        $this->deliverPdfs(3, ['c.pdf'], $this->sender(messageId: '<m3@acme.example>'));
        $this->deliverPdfs(4, ['d.pdf']);
        $this->server->before = function (string $method, array $arguments): void {
            if ($method === 'structure' && $arguments === [1]) {
                throw new RuntimeException('BAD after the BODYSTRUCTURE');
            }
            if ($method === 'headers' && $arguments === [3]) {
                throw new MailboxException('timeout');
            }
        };

        foreach ([1, 2] as $run) {
            $this->fetchMail($account->id);
            $this->assertSame([MailMessage::OUTCOME_PROCESSING, MailMessage::ACTION_NONE, 0, $run], [$this->record($account, 1)?->outcome, $this->record($account, 1)?->action, $this->record($account, 1)?->items, $this->record($account, 1)?->attempts], "Run $run counts one attempt on the record of the message, without items.");
            $this->assertSame([[], null, 'server_error'], [$this->mailItems($account), $this->record($account, 2), $account->refresh()->last_error], 'The session is gone: the next messages wait for the next run.');
        }

        $this->fetchMail($account->id);
        $this->assertSame([['Faktura RUN', InboxItemStatus::Failed, InboxError::MessageUnreadable, 'invoices@acme.example']], array_map(fn (InboxItem $item) => [$item->original_name, $item->status, $item->error_code, $item->mail_from_address], $this->mailItems($account)), 'The run that reaches max_attempts fails the message as one item about the whole message, named by the headers it read.');
        $this->assertSame([MailMessage::OUTCOME_FAILED, 1, MailMessage::ACTION_NONE, 0], [$this->record($account, 1)?->outcome, $this->record($account, 1)?->items, $this->record($account, 1)?->action, $this->record($account, 1)?->attempts]);
        $this->assertSame([], $this->callsOf('move'), 'The action waits for the next session.');

        $this->server->calls = [];
        $this->fetchMail($account->id);
        $this->assertSame([[1, 'Contexico/Processed'], [2, 'Contexico/Processed']], $this->callsOf('move'), 'The next run moves it first and takes the message that waited behind it.');
        $this->assertSame([MailMessage::ACTION_DONE, MailMessage::OUTCOME_IMPORTED, 'timeout'], [$this->record($account, 1)?->action, $this->record($account, 2)?->outcome, $account->refresh()->last_error]);
        $this->assertSame([MailMessage::OUTCOME_PROCESSING, 1, null], [$this->record($account, 3)?->outcome, $this->record($account, 3)?->attempts, $this->record($account, 3)?->message_id_hash], 'Headers that end the session count as well; nothing of the message is known yet.');

        $this->fetchMail($account->id);
        $this->fetchMail($account->id);
        $this->assertSame(['zprava-3', InboxError::MessageUnreadable, null], [$this->mailItems($account)[2]->original_name, $this->mailItems($account)[2]->error_code, $this->mailItems($account)[2]->mail_from_address]);

        $this->server->before = null;
        $this->server->calls = [];
        $this->fetchMail($account->id);
        $this->assertSame([[3, 'Contexico/Processed'], [4, 'Contexico/Processed']], $this->callsOf('move'));
        $this->assertSame([4, null], [MailMessage::query()->count(), $account->refresh()->last_error], 'One record per message, also after the runs it waited.');
    }

    public function test_an_outage_of_the_storage_while_a_part_is_written_counts_no_attempt(): void
    {
        $account = $this->mailbox();
        $this->deliverPdfs(1, ['a.pdf']);
        $this->server->crashes['savePart'] = new MailboxException('storage_unavailable');

        foreach ([1, 2, 3, 4] as $run) {
            $this->fetchMail($account->id);
            $this->assertSame([[InboxItemStatus::Importing, 0], 0, 'storage_unavailable'], [array_map(fn (InboxItem $item) => [$item->status, $item->attempts], $this->mailItems($account))[0], $this->record($account, 1)?->attempts, $account->refresh()->last_error], "Run $run: a failure of the storage of Contexico is no fault of the message.");
        }

        unset($this->server->crashes['savePart']);
        $this->fetchMail($account->id);
        $this->assertSame([InboxItemStatus::New, MailMessage::ACTION_DONE], [$this->mailItems($account)[0]->status, $this->record($account, 1)?->action]);
    }

    public function test_a_refused_download_of_a_part_waits_and_only_after_max_attempts_fails_with_message_unreadable(): void
    {
        $account = $this->mailbox();
        $this->deliverPdfs(1, ['a.pdf', 'b.pdf']);
        $this->deliverPdfs(2, ['c.pdf']);
        $this->deliverPdfs(3, ['d.pdf', 'e.pdf']);
        $this->server->unusable = ['1:3' => MessageUnusable::UNREADABLE, '2:2' => MessageUnusable::UNREADABLE, '3:2' => MessageUnusable::DAMAGED];

        $this->fetchMail($account->id);

        $this->assertSame([
            ['a.pdf', InboxItemStatus::New, null, 0], ['b.pdf', InboxItemStatus::Importing, null, 1], ['c.pdf', InboxItemStatus::Importing, null, 1],
            ['d.pdf', InboxItemStatus::Failed, InboxError::DamagedAttachment, 0], ['e.pdf', InboxItemStatus::New, null, 0],
        ], array_map(fn (InboxItem $item) => [$item->original_name, $item->status, $item->error_code, $item->attempts], $this->mailItems($account)), 'A refused download (NO) may pass: the part waits with one attempt, the other parts and messages go on; a damaged part fails at once.');
        $this->assertSame([MailMessage::OUTCOME_PROCESSING, MailMessage::ACTION_NONE], [$this->record($account, 1)?->outcome, $this->record($account, 1)?->action]);
        $this->assertSame([[3, 'Contexico/Processed']], $this->callsOf('move'), 'A message with a waiting part stays in the folder with it.');
        $this->assertNull($account->refresh()->last_error);

        unset($this->server->unusable['2:2']);
        $this->server->calls = [];
        $this->fetchMail($account->id);
        $this->assertSame([[InboxItemStatus::Importing, 2], [InboxItemStatus::New, 1]], [[$this->mailItems($account)[1]->status, $this->mailItems($account)[1]->attempts], [$this->mailItems($account)[2]->status, $this->mailItems($account)[2]->attempts]], 'A refusal that passed takes the part.');
        $this->assertSame([[2, 'Contexico/Processed']], $this->callsOf('move'));

        $this->server->calls = [];
        $this->fetchMail($account->id);
        $this->assertSame([InboxItemStatus::Failed, InboxError::MessageUnreadable, 3], [$this->mailItems($account)[1]->status, $this->mailItems($account)[1]->error_code, $this->mailItems($account)[1]->attempts], 'After max_attempts runs the part fails with the code of email.');
        $this->assertSame([[MailMessage::OUTCOME_IMPORTED, 2, MailMessage::ACTION_DONE], [[1, 'Contexico/Processed']]], [[$this->record($account, 1)?->outcome, $this->record($account, 1)?->items, $this->record($account, 1)?->action], $this->callsOf('move')]);
        $this->assertSame([[1, '3']], array_map(fn (array $call): array => array_slice($call, 0, 2), $this->callsOf('savePart')), 'Only the waiting part is downloaded again.');
        $this->assertSame(5, InboxItem::query()->count(), 'Nothing is doubled.');
    }

    public function test_a_message_whose_size_cannot_be_read_and_one_gone_between_the_search_and_the_read(): void
    {
        $account = $this->mailbox();
        $this->deliverPdfs(1, ['a.pdf']);
        $this->deliverPdfs(2, ['b.pdf']);
        $this->deliverPdfs(3, ['c.pdf']);
        $this->server->before = function (string $method, array $arguments): void {
            if ($method === 'size' && $arguments === [1]) {
                throw new MessageUnusable('unreadable');
            }
        };
        unset($this->server->headers[2]);
        unset($this->server->sizes[3]);

        foreach ([1, 2, 3] as $run) {
            $this->assertSame([], $this->mailItems($account), "Still waiting before run $run.");
            $this->fetchMail($account->id);
        }

        $this->assertSame([['Faktura RUN', InboxError::MessageUnreadable]], array_map(fn (InboxItem $item) => [$item->original_name, $item->error_code], $this->mailItems($account)));
        $this->assertSame([1], MailMessage::query()->pluck('uid')->all(), 'A message gone before it was read leaves no record.');
    }

    public function test_an_html_too_large_to_read_leaves_the_inline_parts_of_its_message_attachments(): void
    {
        $account = $this->mailbox();
        $this->deliver(1, [
            new MessagePart('1.1', 'text/html', 'utf-8', 'base64', 30 * 1024 * 1024),
            new MessagePart('1.2', 'text/html', 'utf-8', '7bit', 200),
            $this->attachment('2', 'logo.png', 'image/png', 900, 'inline', contentId: 'logo'),
        ], ['2' => $this->fixture('sample.png')], size: 100000);
        $this->server->contentIds = ['1:1.2' => ['logo']];
        unset($this->server->structures[2]);
        $this->deliverPdfs(2, ['bez-struktury.pdf']);
        unset($this->server->structures[2]);

        $this->fetchMail();

        $this->assertSame([[1, '1.1', 20480 * 1024]], $this->callsOf('referencedContentIds'), 'Once an HTML of the message cannot be read, the other one does not decide either.');
        $this->assertSame(['logo.png'], array_map(fn (InboxItem $item) => $item->original_name, $this->mailItems($account)));
        $this->assertNull($this->record($account, 2), 'A message whose structure the server no longer has is skipped.');
    }

    public function test_every_failure_of_an_item_and_every_notice_has_a_text_in_czech_and_english_and_is_never_retryable(): void
    {
        foreach (MessageUnusable::CODES as $code) {
            $this->assertNotNull(InboxError::tryFrom($code), "The fetcher records $code as an error of the item.");
        }
        foreach ([InboxError::MessageTooLarge, InboxError::TooManyAttachments, InboxError::MessageTooDeep, InboxError::DamagedAttachment, InboxError::MessageGone, InboxError::MessageUnreadable] as $error) {
            $this->assertFalse($error->isRetryable(), $error->value);
        }
        foreach (InboxError::cases() as $error) {
            foreach (['cs', 'en'] as $locale) {
                $this->assertTrue(Lang::has('dms.inbox.errors.'.$error->value, $locale, false), "$locale: dms.inbox.errors.$error->value");
            }
        }
        foreach (['move_unsupported', 'action_failed', 'renumbered'] as $notice) {
            $this->assertNotSame(trans("dms.inbox.import.mailboxes.notices.$notice", [], 'cs'), trans("dms.inbox.import.mailboxes.notices.$notice", [], 'en'), $notice);
            $this->assertTrue(Lang::has("dms.inbox.import.mailboxes.notices.$notice", 'cs', false));
        }
        $this->assertSame('Zpráva má víc než 20 příloh. Zbylé přílohy uložte z pošty a nahrajte ručně.', trans('dms.inbox.errors.too_many_attachments', [], 'cs'));
        $this->assertSame((int) config('contexico.mail.attachments_per_message'), 20, 'The text names the fixed limit of attachments.');
    }

    public function test_a_record_being_processed_without_items_becomes_a_message_without_attachment(): void
    {
        $account = $this->mailbox();
        $this->deliver(4, [$this->body('1')]);
        MailMessage::factory()->create(['mail_account_id' => $account->id, 'uid' => 4]);

        $this->fetchMail();

        $this->assertSame([MailMessage::OUTCOME_NO_ATTACHMENT, MailMessage::ACTION_SKIPPED, 1], [$this->record($account, 4)?->outcome, $this->record($account, 4)?->action, MailMessage::query()->count()]);
        $this->assertSame([], $this->callsOf('move'));
    }

    public function test_the_date_of_a_message_and_its_arrival_are_stored_in_utc_whatever_the_offset_of_the_sender(): void
    {
        $account = $this->mailbox();
        $this->deliverPdfs(5, ['faktura.pdf'], new MessageHeaders('invoices@acme.example', 'Acme', 'Faktura', CarbonImmutable::parse('2026-11-24 16:00:00+01:00'), '<utc@acme.example>', CarbonImmutable::parse('2026-11-24 16:01:00+01:00')));

        $this->fetchMail();

        [$item] = $this->mailItems($account);
        $this->assertSame('2026-11-24 15:00:00', $item->getRawOriginal('mail_date'), 'The header "16:00 +0100" is 15:00 UTC, not 16:00 (milestone 30, part C: the date in the detail of the item).');
        $this->assertSame('2026-11-24 15:01:00', $this->record($account, 5)?->getRawOriginal('received_at'));
    }

    public function test_a_message_dated_in_the_spring_hour_that_central_europe_skips_is_imported_with_its_date(): void
    {
        $account = $this->mailbox();
        $this->deliverPdfs(6, ['faktura.pdf'], new MessageHeaders('invoices@acme.example', 'Acme', 'Faktura', CarbonImmutable::parse('2024-03-31 02:30:00', 'UTC'), '<spring@acme.example>', CarbonImmutable::parse('2024-03-31 02:31:00', 'UTC')));

        $this->fetchMail();

        [$item] = $this->mailItems($account);
        $this->assertSame([InboxItemStatus::New, '2024-03-31 02:30:00'], [$item->status, $item->getRawOriginal('mail_date')]);
        $this->assertSame('2024-03-31 02:31:00', $this->record($account, 6)?->getRawOriginal('received_at'));
    }

    /**
     * A message with a PDF inside $depth forwarded messages (each message/rfc822 at the depth of the message it lies
     * in), named after the depth.
     *
     * @return list<MessagePart>
     */
    private function nested(int $depth): array
    {
        $inner = new MessageHeaders('invoices@acme.example', null, 'Invoice', null, null);
        $parts = [$this->body('1')];
        $number = '2';
        for ($level = 0; $level < $depth; $level++) {
            $parent = $level === 0 ? null : substr($number, 0, -2);
            $parts[] = new MessagePart($number, 'message/rfc822', size: 100, disposition: $level === $depth - 1 ? 'attachment' : null, filename: $level === $depth - 1 ? "v-hloubce-$depth.eml" : null, depth: $level, parent: $parent, envelope: $level === 0 ? null : $inner, forwarded: $inner);
            $number .= '.2';
        }
        $parts[] = $this->attachment($number, "v-hloubce-$depth.pdf", depth: $depth, parent: substr($number, 0, -2), envelope: $inner);

        return $parts;
    }
}
