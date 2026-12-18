<?php

namespace App\MailImport;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Sender, subject, date and Message-ID of one message (milestone 30, T6, T7, refinement 7): of the delivered message
 * (MailboxClient::headers()) or of a forwarded message from the ENVELOPE in its structure (MessagePart). Every text is
 * decoded (RFC 2047), valid UTF-8, on one line (control characters and line breaks become one space, H9) and fits
 * the columns of inbox_items; an empty text is null. The Message-ID is normalised (P0-T16): without the angle brackets
 * and without white space, so the ID of the header and the one of an envelope hash the same.
 */
final class MessageHeaders
{
    /**
     * The longest address of the sender (the column mail_from_address).
     */
    public const ADDRESS_MAX = 320;

    /**
     * The longest name of the sender (the column mail_from_name).
     */
    public const NAME_MAX = 255;

    /**
     * The longest subject (the column mail_subject).
     */
    public const SUBJECT_MAX = 500;

    public readonly ?string $fromAddress;

    public readonly ?string $fromName;

    public readonly ?string $subject;

    /**
     * The header Date, null when it is missing or cannot be read.
     */
    public readonly ?CarbonImmutable $date;

    public readonly ?string $messageId;

    /**
     * When the server received the message (INTERNALDATE); null for a forwarded message.
     */
    public readonly ?CarbonImmutable $receivedAt;

    /**
     * Cleans every value as the class describes; the values may come straight from a server.
     */
    public function __construct(?string $fromAddress, ?string $fromName, ?string $subject, ?DateTimeInterface $date, ?string $messageId, ?DateTimeInterface $receivedAt = null)
    {
        $this->fromAddress = self::line($fromAddress, self::ADDRESS_MAX);
        $this->fromName = self::line($fromName, self::NAME_MAX);
        $this->subject = self::line($subject, self::SUBJECT_MAX);
        $this->date = $date === null ? null : CarbonImmutable::instance($date);
        $this->messageId = self::normalizedMessageId($messageId);
        $this->receivedAt = $receivedAt === null ? null : CarbonImmutable::instance($receivedAt);
    }

    /**
     * sha256 of the normalised Message-ID (the check of T6 after a renumbering), null without one.
     */
    public function messageIdHash(): ?string
    {
        return $this->messageId === null ? null : hash('sha256', $this->messageId);
    }

    /**
     * A text on one line: valid UTF-8, every run of white space and control characters (also the Unicode line
     * separators) one space, trimmed and cut to $max characters; null when nothing is left.
     */
    public static function line(?string $value, int $max): ?string
    {
        $line = trim((string) preg_replace('/[\s\x00-\x1F\x7F\x{0085}\x{2028}\x{2029}]+/u', ' ', mb_scrub((string) $value, 'UTF-8')));

        return $line === '' ? null : mb_substr($line, 0, $max, 'UTF-8');
    }

    /**
     * A Message-ID without the angle brackets, white space and control characters; null when nothing is left.
     */
    private static function normalizedMessageId(?string $value): ?string
    {
        $id = (string) preg_replace('/[\s\x00-\x1F\x7F]+/u', '', mb_scrub((string) $value, 'UTF-8'));
        if (str_starts_with($id, '<') && str_ends_with($id, '>')) {
            $id = substr($id, 1, -1);
        }

        return $id === '' ? null : $id;
    }
}
