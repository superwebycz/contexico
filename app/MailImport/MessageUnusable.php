<?php

namespace App\MailImport;

use RuntimeException;

/**
 * One message or one of its parts cannot be taken, while the connection goes on (milestone 30, R5, R6, T7, T8): the
 * fetcher records the failure for this message or part only and continues with the next one. The code is a value of
 * App\Enums\InboxError, the message is the code itself and there is never a previous exception (T3).
 *
 * MailboxClient throws it from structure() (message_too_deep, unreadable), savePart() (too_large before or after the
 * download, damaged_attachment, unreadable, message_gone), and from headers() and size() (unreadable) when the server
 * refuses the data of the message (NO) or, for headers(), the answer lacks the header. Every other failure is a
 * MailboxException: of the connection, or storage_unavailable when savePart() cannot write its file.
 */
final class MessageUnusable extends RuntimeException
{
    /**
     * The structure nests deeper than the adapter parses (ImapEngineClient::MAX_NESTING); no part is known.
     */
    public const TOO_DEEP = 'message_too_deep';

    /**
     * The server refused the data of the message (NO), the answer lacks the header, the structure or the part, or the
     * structure cannot be read.
     */
    public const UNREADABLE = 'unreadable';

    /**
     * The part is larger than the limit: by its encoded size before the download or once decoded.
     */
    public const TOO_LARGE = 'too_large';

    /**
     * The content of the part cannot be decoded.
     */
    public const DAMAGED = 'damaged_attachment';

    /**
     * The server no longer has the message.
     */
    public const GONE = 'message_gone';

    /**
     * Every code of the exception.
     */
    public const CODES = [self::TOO_DEEP, self::UNREADABLE, self::TOO_LARGE, self::DAMAGED, self::GONE];

    /**
     * @param  string  $error  one of CODES
     */
    public function __construct(public readonly string $error)
    {
        parent::__construct($error);
    }
}
