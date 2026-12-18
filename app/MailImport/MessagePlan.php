<?php

namespace App\MailImport;

use App\Documents\FileName;
use App\Documents\FileTypes;
use App\Enums\InboxError;

/**
 * Which incoming items one message gives (milestone 30, R5, R6, T7, P0-T10, P0-T11, refinements 7 and 15), decided
 * from its structure and the Content-IDs its HTML bodies refer to (htmlToRead()), before any attachment is downloaded.
 *
 * - A usable attachment is a part with the name of a file, or with the disposition attachment; an encrypted message
 *   (S/MIME) always is one, so that it fails as an unsupported type instead of disappearing.
 * - Left out without an item: the bodies (text without the name of a file), invitations, electronic signatures,
 *   business cards, forwarded messages themselves (their parts are looked at instead) and an inline part whose
 *   Content-ID the HTML of the same message refers to with cid: (a logo in the signature).
 * - A forwarded message nested deeper than the limit (mime depth) gives one failed item message_too_deep and none of
 *   its parts; at most the limit of attachments is taken and the rest gives one failed item too_many_attachments.
 * - Names are those of the structure (decoded, MessagePart), sanitised as every file name; without one
 *   priloha-<n> with the extension of the type.
 *
 * Archives are never opened: a ZIP is an attachment that the checks of the attachment refuse.
 */
final class MessagePlan
{
    /**
     * Invitations, electronic signatures and business cards: never an attachment (R5, refinement 15).
     */
    public const SILENT_TYPES = ['text/calendar', 'application/ics', 'application/pkcs7-signature', 'application/x-pkcs7-signature', 'application/pgp-signature', 'text/vcard', 'text/x-vcard'];

    /**
     * File names of an electronic signature, compared in lower case.
     */
    public const SIGNATURE_NAMES = ['smime.p7s'];

    /**
     * An encrypted message (S/MIME): an attachment even without a name, so that it fails as unsupported_type (T7).
     */
    public const ENCRYPTED_TYPES = ['application/pkcs7-mime', 'application/x-pkcs7-mime'];

    /**
     * The item about the whole message (T2).
     */
    public const MESSAGE_KEY = 'msg';

    /**
     * The item about the attachments over the limit of a message (T2).
     */
    public const MANY_KEY = 'many';

    /**
     * The prefix of the item about a forwarded message nested too deep; its part number follows (T2).
     */
    public const DEEP_PREFIX = 'deep:';

    /**
     * @param  list<PlannedItem>  $items
     */
    private function __construct(public readonly array $items) {}

    /**
     * The bodies text/html whose references decide about the inline parts with a Content-ID (P0-T11): only those of a
     * message (the delivered one or a forwarded one) that has such a part which would otherwise be an attachment.
     *
     * @param  list<MessagePart>  $parts
     * @return list<MessagePart>
     */
    public static function htmlToRead(array $parts, int $maxDepth): array
    {
        $groups = [];
        foreach ($parts as $part) {
            if ($part->depth <= $maxDepth && self::usable($part) && self::logoCandidate($part)) {
                $groups[$part->parent ?? ''] = true;
            }
        }

        return array_values(array_filter($parts, fn (MessagePart $part): bool => $part->depth <= $maxDepth && isset($groups[$part->parent ?? '']) && self::isHtmlBody($part)));
    }

    /**
     * The items of a message read to the end.
     *
     * @param  list<MessagePart>  $parts
     * @param  array<array-key, list<string>|null>  $references  the Content-IDs the HTML of each message refers to, by the
     *                                                           number of the forwarded message ('' for the delivered
     *                                                           one); null when an HTML of it could not be read, so its
     *                                                           inline parts count as attachments
     */
    public static function forParts(MessageHeaders $headers, array $parts, array $references, int $maxAttachments, int $maxDepth): self
    {
        $items = [];
        $taken = 0;
        $over = null;
        foreach (self::entries($parts, $references, $maxDepth) as $ordinal => $part) {
            if ($part->isMessage()) {
                $items[] = self::item(self::DEEP_PREFIX.$part->number, null, self::messageName($part), InboxError::MessageTooDeep, $headers, $part->forwarded);

                continue;
            }
            if ($taken >= $maxAttachments) {
                $over ??= self::item(self::MANY_KEY, null, self::fileName($part, $ordinal), InboxError::TooManyAttachments, $headers, $part->envelope);

                continue;
            }
            $items[] = self::item($part->number, $part, self::fileName($part, $ordinal), null, $headers, $part->envelope);
            $taken++;
        }

        return new self($over === null ? $items : [...$items, $over]);
    }

    /**
     * The single failed item of a message that cannot be taken as a whole (T7, T8): larger than the limit of a message,
     * unreadable, or with a structure nested too deep to read. Its name is the one of the first attachment by the
     * structure, otherwise the subject, otherwise zprava-<UID>.
     *
     * @param  list<MessagePart>|null  $parts  null when the structure is not known
     */
    public static function failedMessage(MessageHeaders $headers, ?array $parts, InboxError $error, int $uid, int $maxDepth): self
    {
        $name = null;
        foreach (self::entries($parts ?? [], [], $maxDepth) as $ordinal => $part) {
            if (! $part->isMessage() && ! self::logoCandidate($part)) {
                $name = self::fileName($part, $ordinal);

                break;
            }
        }
        if ($name === null && $headers->subject !== null) {
            $name = FileName::sanitize(strtr($headers->subject, ['/' => '-', '\\' => '-']));
        }

        return new self([self::item(self::MESSAGE_KEY, null, $name ?? 'zprava-'.$uid, $error, $headers, null)]);
    }

    /**
     * The error of a plan about the whole message (failedMessage()); null for a plan of its attachments.
     */
    public function messageError(): ?InboxError
    {
        return count($this->items) === 1 && $this->items[0]->key === self::MESSAGE_KEY ? $this->items[0]->error : null;
    }

    /**
     * Whether the message gives no item at all (no_attachment, R5).
     */
    public function isEmpty(): bool
    {
        return $this->items === [];
    }

    /**
     * The usable attachments and the forwarded messages nested too deep, in the order of the message; the key of an
     * attachment is its ordinal among the attachments (from 1), for the name it gets without one.
     *
     * @param  list<MessagePart>  $parts
     * @param  array<array-key, list<string>|null>  $references
     * @return iterable<int, MessagePart>
     */
    private static function entries(array $parts, array $references, int $maxDepth): iterable
    {
        $deep = [];
        $ordinal = 0;
        foreach ($parts as $part) {
            foreach ($deep as $prefix) {
                if (str_starts_with($part->number, $prefix)) {
                    continue 2;
                }
            }
            if ($part->isMessage()) {
                if ($part->depth >= $maxDepth) {
                    $deep[] = $part->number.'.';

                    yield 0 => $part;
                }

                continue;
            }
            if ($part->depth > $maxDepth || ! self::usable($part) || self::isLogo($part, $references)) {
                continue;
            }

            yield ++$ordinal => $part;
        }
    }

    /**
     * Whether a part that is no forwarded message is an attachment by its type, name and disposition.
     */
    private static function usable(MessagePart $part): bool
    {
        if ($part->isMessage()) {
            return false;
        }
        if (in_array($part->type, self::ENCRYPTED_TYPES, true)) {
            return true;
        }
        if (in_array($part->type, self::SILENT_TYPES, true) || in_array(mb_strtolower((string) $part->filename, 'UTF-8'), self::SIGNATURE_NAMES, true)) {
            return false;
        }

        return $part->filename !== null || $part->disposition === 'attachment';
    }

    /**
     * A part the HTML of its message may show through cid: a Content-ID and no explicit disposition attachment.
     */
    private static function logoCandidate(MessagePart $part): bool
    {
        return $part->contentId !== null && $part->disposition !== 'attachment';
    }

    /**
     * Whether the HTML of the message of the part refers to its Content-ID (P0-T11).
     *
     * @param  array<array-key, list<string>|null>  $references
     */
    private static function isLogo(MessagePart $part, array $references): bool
    {
        $key = $part->parent ?? '';
        if (! self::logoCandidate($part) || ! array_key_exists($key, $references) || $references[$key] === null) {
            return false;
        }

        return in_array($part->contentId, $references[$key], true);
    }

    /**
     * A body text/html of a message, not an attached HTML file.
     */
    private static function isHtmlBody(MessagePart $part): bool
    {
        return $part->type === 'text/html' && $part->filename === null && $part->disposition !== 'attachment';
    }

    /**
     * The name of an attachment: its own, sanitised, or priloha-<ordinal> with the extension of its type.
     */
    private static function fileName(MessagePart $part, int $ordinal): string
    {
        if ($part->filename !== null) {
            return FileName::sanitize($part->filename);
        }
        foreach (FileTypes::MIME_TYPES as $extension => $types) {
            if (in_array($part->type, $types, true)) {
                return 'priloha-'.$ordinal.'.'.$extension;
            }
        }

        return 'priloha-'.$ordinal;
    }

    /**
     * The name of a forwarded message nested too deep: its own file name, otherwise its subject.
     */
    private static function messageName(MessagePart $part): string
    {
        $name = $part->filename ?? $part->forwarded?->subject;

        return $name === null ? 'zprava-'.$part->number : FileName::sanitize(strtr($name, ['/' => '-', '\\' => '-']));
    }

    /**
     * An item with the sender, the subject and the date of the message it lies in (refinement 7): $envelope of a
     * forwarded message, whose items name the sender of the delivered message as the one who forwarded it, or the
     * delivered message itself. Without the header Date, the date the server received the message.
     */
    private static function item(string $key, ?MessagePart $part, string $name, ?InboxError $error, MessageHeaders $delivered, ?MessageHeaders $envelope): PlannedItem
    {
        $source = $envelope ?? $delivered;

        return new PlannedItem($key, $part, $name, $error, $source->fromAddress, $source->fromName, $source->subject, $source->date ?? $delivered->receivedAt, $envelope === null ? null : $delivered->fromAddress);
    }
}
