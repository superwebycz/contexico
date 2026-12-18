<?php

namespace Tests\Concerns;

use App\MailImport\MailFetcher;
use App\MailImport\MessageHeaders;
use App\MailImport\MessagePart;
use App\Models\InboxItem;
use App\Models\MailAccount;
use App\Models\MailMessage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Tests\Fakes\FakeMailboxClient;

/**
 * The fetch of mailboxes against the scripted fake mail server (milestone 30, part B): a working directory of the test
 * instead of storage/app/tmp/mail, a switched-on mailbox, messages put on the server with their headers, structure and
 * the decoded content of their parts, and one run of MailFetcher with a clock the test moves.
 */
trait BuildsMailFetch
{
    use BuildsMailImport;

    protected FakeMailboxClient $server;

    protected string $mailTemp;

    /**
     * The clock of the time budget of a run (seconds); a test moves it on.
     */
    protected float $clock = 1000.0;

    /**
     * Runs before every test of a class with this trait.
     */
    protected function setUpBuildsMailFetch(): void
    {
        $this->mailTemp = storage_path('framework/testing/mail-'.getmypid().'-'.bin2hex(random_bytes(4)));
        config(['contexico.mail.temp_dir' => $this->mailTemp]);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($this->mailTemp));
        $this->server = $this->fakeMailbox();
    }

    /**
     * A switched-on mailbox with a password that moves messages after processing.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function mailbox(array $attributes = []): MailAccount
    {
        return MailAccount::factory()->enabled()->create($attributes);
    }

    /**
     * Puts a message on the fake server: its UID in $folder, its headers, structure and size, and the decoded content
     * of its parts by number.
     *
     * @param  list<MessagePart>  $parts
     * @param  array<array-key, string>  $contents
     */
    protected function deliver(int $uid, array $parts, array $contents = [], ?MessageHeaders $headers = null, ?int $size = null, string $folder = 'INBOX'): void
    {
        $uids = $this->server->uids[$folder] ?? [];
        $uids[] = $uid;
        sort($uids);
        $this->server->uids[$folder] = array_values(array_unique($uids));
        $this->server->headers[$uid] = $headers ?? $this->sender();
        $this->server->structures[$uid] = $parts;
        $this->server->sizes[$uid] = $size ?? array_sum(array_map(fn (MessagePart $part): int => $part->size, $parts)) + 2048;
        foreach ($contents as $number => $content) {
            $this->server->parts["$uid:$number"] = $content;
        }
    }

    /**
     * A message with a text body and the given PDF attachments, each with the sample PDF as content.
     *
     * @param  list<string>  $names
     */
    protected function deliverPdfs(int $uid, array $names, ?MessageHeaders $headers = null, string $folder = 'INBOX'): void
    {
        $parts = [$this->body('1')];
        $contents = [];
        foreach ($names as $index => $name) {
            $number = (string) ($index + 2);
            $parts[] = $this->attachment($number, $name);
            $contents[$number] = $this->fixture('sample.pdf').$uid.$name;
        }
        $this->deliver($uid, $parts, $contents, $headers, null, $folder);
    }

    /**
     * The headers of a delivered message.
     */
    protected function sender(string $address = 'invoices@acme.example', string $subject = 'Faktura RUN', ?string $messageId = null, ?string $name = 'Acme'): MessageHeaders
    {
        return new MessageHeaders($address, $name, $subject, CarbonImmutable::parse('2026-11-25 09:30:00'), $messageId, CarbonImmutable::parse('2026-11-25 09:31:00'));
    }

    /**
     * A text body.
     */
    protected function body(string $number, string $type = 'text/plain'): MessagePart
    {
        return new MessagePart($number, $type, 'utf-8', '7bit', 120);
    }

    /**
     * An attachment of the given type and encoded size.
     */
    protected function attachment(string $number, ?string $name, string $type = 'application/pdf', int $size = 4000, string $disposition = 'attachment', int $depth = 0, ?string $parent = null, ?MessageHeaders $envelope = null, ?string $contentId = null): MessagePart
    {
        return new MessagePart($number, $type, encoding: 'base64', size: $size, disposition: $disposition, filename: $name, contentId: $contentId, depth: $depth, parent: $parent, envelope: $envelope);
    }

    /**
     * The content of a file of tests/Fixtures/files.
     */
    protected function fixture(string $name): string
    {
        return (string) file_get_contents(base_path('tests/Fixtures/files/'.$name));
    }

    /**
     * One run of the import from email, with the clock of the test.
     *
     * @return array{result: string, mailboxes: list<int>, messages: int, no_attachment: int, items: int, failed: int, errors: int}
     */
    protected function fetchMail(?int $mailboxId = null): array
    {
        return $this->app->make(MailFetcher::class, ['clock' => fn (): float => $this->clock])->run($mailboxId);
    }

    /**
     * The items of a mailbox in the order they were created.
     *
     * @return list<InboxItem>
     */
    protected function mailItems(MailAccount $account): array
    {
        return array_values(InboxItem::query()->where('mail_account_id', $account->id)->orderBy('id')->get()->all());
    }

    /**
     * The record of a message.
     */
    protected function record(MailAccount $account, int $uid, int $uidvalidity = 1, string $folder = 'INBOX', int $epoch = 1): ?MailMessage
    {
        return MailMessage::query()->where(['mail_account_id' => $account->id, 'epoch' => $epoch, 'folder' => $folder, 'uidvalidity' => $uidvalidity, 'uid' => $uid])->first();
    }

    /**
     * The arguments of every call of $method on the fake server.
     *
     * @return list<list<mixed>>
     */
    protected function callsOf(string $method): array
    {
        return array_values(array_map(fn (array $call): array => $call['arguments'], array_filter($this->server->calls, fn (array $call): bool => $call['method'] === $method)));
    }
}
