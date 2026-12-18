<?php

namespace App\Classification;

use App\Models\InboxItem;

/**
 * What the classification rules look at for one item (milestone 30, T12): the file name, the text of the file and, for
 * an item from email, the sender (name and address apart), the subject and the mailbox (its name and its user name).
 * Immutable. The file text stays as it was given; the engine normalizes it only when a text condition needs it. The
 * short values of a message are folded to one line (runs of white space and control characters become one space, H9)
 * and kept as rule texts; a value the item does not have is null (an item from the watched folder or an upload has no
 * sender, subject or mailbox).
 */
final class RuleSubject
{
    public readonly ?RuleText $senderName;

    public readonly ?RuleText $senderAddress;

    /**
     * The sender as one line "Name <address>" for a regular expression; null without a sender.
     */
    public readonly ?RuleText $senderLine;

    public readonly ?RuleText $subject;

    public readonly ?RuleText $mailboxName;

    public readonly ?RuleText $mailboxUsername;

    /**
     * The values of one item; every value of a message may be missing (null or empty).
     */
    public function __construct(
        public readonly string $filename,
        public readonly ?string $text = null,
        ?string $senderName = null,
        ?string $senderAddress = null,
        ?string $subject = null,
        ?string $mailboxName = null,
        ?string $mailboxUsername = null,
    ) {
        $this->senderName = self::line($senderName);
        $this->senderAddress = self::line($senderAddress);
        $this->subject = self::line($subject);
        $this->mailboxName = self::line($mailboxName);
        $this->mailboxUsername = self::line($mailboxUsername);
        $this->senderLine = match (true) {
            $this->senderAddress === null => $this->senderName,
            $this->senderName === null => new RuleText('<'.$this->senderAddress->original.'>'),
            default => new RuleText($this->senderName->original.' <'.$this->senderAddress->original.'>'),
        };
    }

    /**
     * The values of an incoming item. Values of a message only for an item from email: the sender and the subject of
     * the message the attachment lay in (refinement 7) and the mailbox of mailAccount(), which includes a deleted
     * mailbox, so a rule on the mailbox still holds for its items after the mailbox was deleted.
     */
    public static function fromItem(InboxItem $item, ?string $text): self
    {
        if ($item->source_kind !== InboxItem::SOURCE_MAIL) {
            return new self($item->original_name, $text);
        }

        $mailbox = $item->mail_account_id === null ? null : $item->mailAccount;

        return new self($item->original_name, $text, $item->mail_from_name, $item->mail_from_address, $item->mail_subject, $mailbox?->name, $mailbox?->username);
    }

    /**
     * The values typed into the test tool of the rules: the sender as "Name <address>", as a bare address (with "@")
     * or as a bare name; the mailbox as one value, looked for like the name of a mailbox.
     */
    public static function fromSample(string $filename, ?string $text, ?string $sender, ?string $subject, ?string $mailbox): self
    {
        [$name, $address] = self::splitSender($sender);

        return new self($filename, $text, $name, $address, $subject, $mailbox);
    }

    /**
     * The name and the address of a typed sender.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private static function splitSender(?string $sender): array
    {
        $sender = self::line($sender)?->original;

        if ($sender === null) {
            return [null, null];
        }

        if (preg_match('/^(.*)<([^<>]*)>$/u', $sender, $parts) === 1) {
            return [trim($parts[1], " \"'"), trim($parts[2])];
        }

        return str_contains($sender, '@') ? [null, $sender] : [$sender, null];
    }

    /**
     * One value of a message as a rule text on one line (as MessageHeaders::line() stores it: valid UTF-8, every run of
     * white space and control characters one space), or null when it is missing or empty.
     */
    private static function line(?string $value): ?RuleText
    {
        $value = trim((string) preg_replace('/[\s\x00-\x1F\x7F\x{0085}\x{2028}\x{2029}]+/u', ' ', mb_scrub((string) $value, 'UTF-8')));

        return $value === '' ? null : new RuleText($value);
    }
}
