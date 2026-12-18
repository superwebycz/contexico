<?php

namespace App\Enums;

enum InboxError: string
{
    case UnsupportedType = 'unsupported_type';
    case ProtectedOrLegacy = 'protected_or_legacy';
    case TooLarge = 'too_large';
    case EmptyFile = 'empty_file';
    case Unreadable = 'unreadable';
    case MoveFailed = 'move_failed';
    case StorageFailed = 'storage_failed';
    case Unexpected = 'unexpected';
    case MessageGone = 'message_gone';
    case MessageTooLarge = 'message_too_large';
    case TooManyAttachments = 'too_many_attachments';
    case MessageTooDeep = 'message_too_deep';
    case DamagedAttachment = 'damaged_attachment';
    case MessageUnreadable = 'message_unreadable';

    /**
     * Retryable errors leave the file where it can be taken again; permanent ones moved it to the rejected archive.
     */
    public function isRetryable(): bool
    {
        return in_array($this, [self::MoveFailed, self::StorageFailed, self::Unexpected], true);
    }
}
