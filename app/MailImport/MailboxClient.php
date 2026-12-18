<?php

namespace App\MailImport;

use DateTimeInterface;
use LogicException;

/**
 * One connection to the mail server of a mailbox (milestone 30, T4, P-31). The only implementation is
 * ImapEngineClient, bound in AppServiceProvider; tests bind Tests\Fakes\FakeMailboxClient. Every failure is a
 * MailboxException with an own code, never the text of the server, except a failure of one message or part
 * (headers(), size(), structure(), savePart()), which is a MessageUnusable while the connection goes on. Nothing is
 * ever deleted in the mailbox and every read leaves the message unread.
 */
interface MailboxClient
{
    /**
     * Opens a new connection and logs in: the address is checked by AddressGuard::checkHost and pinned, TLS is always
     * verified, unencrypted only to this machine. Every read after it ends at the absolute $deadline
     * (microtime(true)); one address waits at most min($connectTimeout, time left) for the connection.
     *
     * @return string the class of the connected address: public, private or loopback
     *
     * @throws MailboxException
     */
    public function connect(MailboxTarget $target, int $connectTimeout, float $deadline): string;

    /**
     * The selectable folders of the server in UTF-8; names with control characters or longer than 255 characters are
     * left out.
     *
     * @return list<string>
     *
     * @throws MailboxException
     * @throws LogicException without a connection (before connect(), after close() or after a broken one)
     */
    public function folders(): array;

    /**
     * The hierarchy delimiter of the server ("/" or "."), or an empty string for a server without hierarchy.
     *
     * @throws MailboxException
     * @throws LogicException without a connection (before connect(), after close() or after a broken one)
     */
    public function delimiter(): string;

    /**
     * The capabilities the server announces after the login, in upper case.
     *
     * @return list<string>
     *
     * @throws MailboxException
     * @throws LogicException without a connection (before connect(), after close() or after a broken one)
     */
    public function capabilities(): array;

    /**
     * UIDVALIDITY and UIDNEXT of a folder, read before the folder is selected.
     *
     * @return array{uidvalidity: int, uidnext: int}
     *
     * @throws MailboxException folder_missing when the server does not know the folder
     * @throws LogicException without a connection (before connect(), after close() or after a broken one)
     */
    public function status(string $folder): array;

    /**
     * Selects the folder and returns the UIDs of all messages the server received on or after the day of $since
     * (UID SEARCH SINCE, read or unread), ascending. Later calls about one UID work in this folder.
     *
     * @return list<int>
     *
     * @throws MailboxException
     * @throws LogicException without a connection (before connect(), after close() or after a broken one)
     */
    public function uidsSince(string $folder, DateTimeInterface $since): array;

    /**
     * Sender, subject, date and Message-ID of a message of the selected folder (part B).
     *
     * @return MessageHeaders|null null when the server no longer has the UID in the folder
     *
     * @throws MessageUnusable unreadable when the server refuses the data of the message or the answer lacks the header
     * @throws MailboxException
     * @throws LogicException without a connection or without a folder selected by uidsSince()
     */
    public function headers(int $uid): ?MessageHeaders;

    /**
     * The parts of a message of the selected folder from its BODYSTRUCTURE, including forwarded messages (part B).
     *
     * @return list<MessagePart>|null null when the server no longer has the UID in the folder
     *
     * @throws MessageUnusable message_too_deep or unreadable
     * @throws MailboxException
     * @throws LogicException without a connection or without a folder selected by uidsSince()
     */
    public function structure(int $uid): ?array;

    /**
     * The size of a message of the selected folder on the server (RFC822.SIZE, encoded); null when the server no
     * longer has the UID in the folder.
     *
     * @throws MessageUnusable unreadable when the server refuses the data of the message
     * @throws MailboxException
     * @throws LogicException without a connection or without a folder selected by uidsSince()
     */
    public function size(int $uid): ?int;

    /**
     * Downloads one part of a message of the selected folder, decoded, into the file $path (part B).
     *
     * @return int the number of bytes written
     *
     * @throws MessageUnusable too_large, damaged_attachment, unreadable or message_gone
     * @throws MailboxException of the connection, or storage_unavailable when $path cannot be written
     * @throws LogicException without a connection or without a folder selected by uidsSince()
     */
    public function savePart(int $uid, MessagePart $part, string $path, int $maxBytes): int;

    /**
     * The Content-IDs a text/html part of a message of the selected folder refers to with cid: (P0-T11), without the
     * angle brackets and percent-decoded, to tell a logo in the signature from an attachment. The part is read with
     * one BODY.PEEK by its number, also inside a forwarded message, and only when its encoded size fits $maxBytes.
     *
     * @return list<string>|null null when the part is larger than $maxBytes, the server refuses it, no longer has the
     *                           message or the content cannot be read: every inline part of that message then counts
     *                           as an attachment
     *
     * @throws MailboxException
     * @throws LogicException without a connection or a selected folder, or for a part that is not text/html
     */
    public function referencedContentIds(int $uid, MessagePart $html, int $maxBytes): ?array;

    /**
     * The folder the action "move" puts the messages of the selected folder into (refinement 2, T8, P0-T14, P0-R3):
     * $chosen as the administrator saved it, created once when the server does not list it and never under another
     * name; without a choice Contexico + the delimiter of the server + Processed, and when the server refuses to
     * create it, once more under INBOX + the delimiter (a server with personal folders only below INBOX). The
     * default is found again in the list of folders by the next run, nothing is saved.
     *
     * @throws MailboxException action_failed when the server refuses to create the folder, invalid_folder for an
     *                          invalid name or the watched folder itself
     * @throws LogicException without a connection or without a folder selected by uidsSince()
     */
    public function processedFolder(?string $chosen): string;

    /**
     * Moves a message of the selected folder with UID MOVE; a server without the capability MOVE refuses with
     * action_failed and nothing is sent (the library would copy the message and mark the original \Deleted).
     *
     * @throws MailboxException
     * @throws LogicException without a connection or without a folder selected by uidsSince()
     */
    public function move(int $uid, string $folder): void;

    /**
     * Marks a message of the selected folder as seen (+FLAGS \Seen), the only flag Contexico ever sets.
     *
     * @throws MailboxException
     * @throws LogicException without a connection or without a folder selected by uidsSince()
     */
    public function markSeen(int $uid): void;

    /**
     * Creates a folder (CREATE).
     *
     * @throws MailboxException
     * @throws LogicException without a connection (before connect(), after close() or after a broken one)
     */
    public function createFolder(string $folder): void;

    /**
     * Logs out and closes the connection; the client never connects again on its own. Never throws.
     */
    public function close(): void;
}
