<?php

namespace App\MailImport;

use App\Enums\InboxError;
use Carbon\CarbonImmutable;

/**
 * One incoming item a message gives (milestone 30, T7, T8): an attachment to download, or a failed item about the
 * whole message or a part of it. $key is the part in the synthetic source of the item (T2): the RFC 3501 number of an
 * attachment, msg for the whole message (over the limit, unreadable), many for the attachments over the limit of a
 * message and deep:<number> for a forwarded message nested deeper than allowed. The sender, the subject and the date
 * are those of the message the part lies in, $forwardedBy the sender of the delivered message when that is another
 * one (refinement 7).
 */
final class PlannedItem
{
    /**
     * @param  MessagePart|null  $part  the part to download; null for a failed item
     * @param  InboxError|null  $error  the permanent error of a failed item; null for an attachment
     */
    public function __construct(
        public readonly string $key,
        public readonly ?MessagePart $part,
        public readonly string $name,
        public readonly ?InboxError $error,
        public readonly ?string $fromAddress,
        public readonly ?string $fromName,
        public readonly ?string $subject,
        public readonly ?CarbonImmutable $date,
        public readonly ?string $forwardedBy,
    ) {}

    /**
     * Whether the item is a part to download (an attachment), not a failed item.
     */
    public function isAttachment(): bool
    {
        return $this->part !== null;
    }
}
