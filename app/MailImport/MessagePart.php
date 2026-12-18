<?php

namespace App\MailImport;

use InvalidArgumentException;

/**
 * One part of a message from its BODYSTRUCTURE (milestone 30, T4, T7, P0-T10, refinement 7): every part that is no
 * multipart container, in the order of the message, also the parts inside forwarded messages (message/rfc822) and the
 * forwarded messages themselves. Nothing of it is downloaded; MailboxClient::savePart() and
 * MailboxClient::referencedContentIds() read a part by its number.
 *
 * - $number is the part number of RFC 3501 (2, 1.2, 2.3.2; the simple body of a forwarded message is <n>.1); only
 *   these digits and dots ever go into a command.
 * - $size is the size on the server, encoded (base64 takes about 4/3, P0 result 5).
 * - $depth counts the forwarded messages around the part (R6, P0-T10): 0 in the delivered message, 1 inside a
 *   forwarded one; a forwarded message itself has the depth of the message it lies in.
 * - $parent is the number of the forwarded message the part lies in and $envelope its sender, subject, date and
 *   Message-ID (refinement 7); both null directly in the delivered message, whose sender is the one who forwarded.
 * - $forwarded is, for a forwarded message, the ENVELOPE of the message it carries.
 */
final class MessagePart
{
    /**
     * The types of a forwarded message whose parts the structure lists (message/global is message/rfc822 with UTF-8
     * headers, RFC 6532).
     */
    public const MESSAGE_TYPES = ['message/rfc822', 'message/global'];

    /**
     * The type of a part whose type cannot be read.
     */
    public const UNKNOWN_TYPE = 'application/octet-stream';

    /**
     * The shortest base64 line the check of the size before a download expects (RFC 2045 lines have 76 characters):
     * a file within the limit encoded with shorter lines is still downloaded and then checked decoded.
     */
    private const BASE64_LINE = 64;

    /**
     * The media type in lower case, for example application/pdf.
     */
    public readonly string $type;

    public readonly ?string $charset;

    /**
     * The transfer encoding in lower case (base64, quoted-printable, 7bit ...), null when unknown.
     */
    public readonly ?string $encoding;

    public readonly int $size;

    /**
     * attachment, inline or null.
     */
    public readonly ?string $disposition;

    /**
     * The name of the file, decoded (RFC 2047 and RFC 2231 with its charset), on one line; not yet sanitised.
     */
    public readonly ?string $filename;

    /**
     * The Content-ID without the angle brackets.
     */
    public readonly ?string $contentId;

    /**
     * Cleans the values from the server: an unreadable type becomes application/octet-stream, an unknown disposition,
     * charset or encoding null; a part number that is no RFC 3501 number is refused.
     *
     * @throws InvalidArgumentException
     */
    public function __construct(
        public readonly string $number,
        string $type,
        ?string $charset = null,
        ?string $encoding = null,
        int $size = 0,
        ?string $disposition = null,
        ?string $filename = null,
        ?string $contentId = null,
        public readonly int $depth = 0,
        public readonly ?string $parent = null,
        public readonly ?MessageHeaders $envelope = null,
        public readonly ?MessageHeaders $forwarded = null,
    ) {
        if (preg_match('/^[1-9][0-9]{0,8}(?:\.[1-9][0-9]{0,8}){0,255}$/D', $number) !== 1) {
            throw new InvalidArgumentException('A part number of RFC 3501 has only digits and dots.');
        }

        $type = strtolower($type);
        $this->type = preg_match('/^[a-z0-9][a-z0-9!#$&^_.+-]{0,126}\/[a-z0-9][a-z0-9!#$&^_.+-]{0,126}$/D', $type) === 1 ? $type : self::UNKNOWN_TYPE;
        $this->charset = $charset !== null && preg_match('/^[A-Za-z0-9._:+-]{1,64}$/D', $charset) === 1 ? $charset : null;
        $encoding = strtolower((string) $encoding);
        $this->encoding = preg_match('/^[a-z0-9-]{1,32}$/D', $encoding) === 1 ? $encoding : null;
        $this->size = max(0, $size);
        $disposition = strtolower((string) $disposition);
        $this->disposition = in_array($disposition, ['attachment', 'inline'], true) ? $disposition : null;
        $filename = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', mb_scrub((string) $filename, 'UTF-8')));
        $this->filename = $filename === '' ? null : $filename;
        $contentId = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', '', (string) $contentId));
        $contentId = trim(str_starts_with($contentId, '<') && str_ends_with($contentId, '>') ? substr($contentId, 1, -1) : $contentId);
        $this->contentId = $contentId === '' ? null : mb_scrub($contentId, 'UTF-8');
    }

    /**
     * Whether the part is a forwarded message (message/rfc822 or message/global).
     */
    public function isMessage(): bool
    {
        return in_array($this->type, self::MESSAGE_TYPES, true);
    }

    /**
     * Whether the part may have at most $maxBytes once decoded, judged by its encoded size before anything is
     * downloaded (T7): base64 by the encoded size of $maxBytes bytes, every other encoding as it is. The decoded
     * content is checked again after the download.
     */
    public function mayFit(int $maxBytes): bool
    {
        return $this->size <= self::encodedLimit($this->encoding, $maxBytes);
    }

    /**
     * The largest encoded size of a part with $maxBytes decoded bytes: base64 with a line break (CRLF) after every
     * 64 characters, every other encoding unchanged.
     */
    public static function encodedLimit(?string $encoding, int $maxBytes): int
    {
        if ($encoding !== 'base64') {
            return max(0, $maxBytes);
        }
        $characters = intdiv(max(0, $maxBytes) + 2, 3) * 4;

        return $characters + 2 * intdiv($characters + self::BASE64_LINE - 1, self::BASE64_LINE);
    }
}
