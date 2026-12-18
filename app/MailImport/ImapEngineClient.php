<?php

namespace App\MailImport;

use App\Webhooks\AddressGuard;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use DirectoryTree\ImapEngine\BodyStructurePart;
use DirectoryTree\ImapEngine\Collections\ResponseCollection;
use DirectoryTree\ImapEngine\Connection\ImapConnection;
use DirectoryTree\ImapEngine\Connection\ImapParser;
use DirectoryTree\ImapEngine\Connection\ImapTokenizer;
use DirectoryTree\ImapEngine\Connection\Responses\ContinuationResponse;
use DirectoryTree\ImapEngine\Connection\Responses\Data\Data;
use DirectoryTree\ImapEngine\Connection\Responses\Data\ListData;
use DirectoryTree\ImapEngine\Connection\Responses\Data\ResponseCodeData;
use DirectoryTree\ImapEngine\Connection\Responses\Response;
use DirectoryTree\ImapEngine\Connection\Responses\TaggedResponse;
use DirectoryTree\ImapEngine\Connection\Responses\UntaggedResponse;
use DirectoryTree\ImapEngine\Connection\Streams\ImapStream;
use DirectoryTree\ImapEngine\Connection\Streams\StreamInterface;
use DirectoryTree\ImapEngine\Connection\Tokens\Atom;
use DirectoryTree\ImapEngine\Connection\Tokens\Crlf;
use DirectoryTree\ImapEngine\Connection\Tokens\ListClose;
use DirectoryTree\ImapEngine\Connection\Tokens\ListOpen;
use DirectoryTree\ImapEngine\Connection\Tokens\Nil;
use DirectoryTree\ImapEngine\Connection\Tokens\ResponseCodeClose;
use DirectoryTree\ImapEngine\Connection\Tokens\ResponseCodeOpen;
use DirectoryTree\ImapEngine\Connection\Tokens\Token;
use DirectoryTree\ImapEngine\Exceptions\ImapCommandException;
use DirectoryTree\ImapEngine\Exceptions\ImapConnectionFailedException;
use DirectoryTree\ImapEngine\Folder;
use DirectoryTree\ImapEngine\Mailbox;
use DirectoryTree\ImapEngine\Message;
use DirectoryTree\ImapEngine\Support\Str;
use GuzzleHttp\Psr7\Stream;
use LogicException;
use Psr\Http\Message\StreamInterface as PsrStreamInterface;
use Throwable;
use ZBateson\MailMimeParser\Stream\StreamFactory;
use ZBateson\MbWrapper\MbWrapper;

/**
 * The only adapter of directorytree/imapengine and the only file that names the library (milestone 30, T4, P-31,
 * P0-T1 to P0-T8, P0-T12, P0-T13, P0-T17). Every connection is a new Mailbox over an own anonymous subclass of the
 * library's stream: the socket goes to the address AddressGuard::checkHost verified (tried one after another, the next
 * one only when the socket cannot connect), TLS 1.2 or newer is always verified against the name the administrator
 * typed (the keys of the check are written last), every read is a single fread() under an absolute deadline, and the
 * plain buffer must be empty before STARTTLS. The library never connects on its own: no reconnect, no waiting for new
 * messages, nothing after the logout. Failures become a MailboxException with an own code and without the original
 * exception, those of one message or part a MessageUnusable that keeps the session; arguments are left out of every
 * call stack (zend.exception_ignore_args).
 */
final class ImapEngineClient implements MailboxClient
{
    /**
     * The deepest nesting of lists ( ) and response codes [ ] in one answer that is parsed. The parser of the library
     * and the objects it builds recurse on the C stack, so an answer nested some 18,000 levels deep (36 KB) would end
     * the PHP process with SIGSEGV, past every limit of bytes and memory. Real answers need a few levels, the
     * structure of a deeply nested message (part B) one or two more per level of MIME.
     */
    public const MAX_NESTING = 128;

    /**
     * The default folder of the action "move", joined by the delimiter of the server (refinement 2, P0-T14).
     */
    private const PROCESSED_FOLDER = ['Contexico', 'Processed'];

    /**
     * How many decoded bytes of a part are read at once (decodeInto()).
     */
    private const DECODED_PIECE_BYTES = 65536;

    /**
     * The other names of x-uuencode the mail parser of the library knows.
     */
    private const UUENCODE_NAMES = ['x-uue' => 'x-uuencode', 'uue' => 'x-uuencode', 'uuencode' => 'x-uuencode'];

    private ?Mailbox $mailbox = null;

    private ?ImapStream $stream = null;

    /**
     * The selected folder as the server names it (modified UTF-7), set by uidsSince().
     */
    private ?string $selected = null;

    /**
     * While true (structure()), an answer nested deeper than MAX_NESTING is read to its end and left out instead of
     * closing the connection: the structure of one message fails, the session goes on.
     */
    private bool $tolerant = false;

    /**
     * How many answers the parser left out because they nested too deep (see $tolerant).
     */
    private int $skipped = 0;

    /**
     * UIDVALIDITY of the folders whose status() this session read, by the folder name of the server.
     *
     * @var array<string, int>
     */
    private array $validities = [];

    /**
     * @param  array<string, mixed>  $extraTls  only tests pass more ssl options here (their own CA, a lower security
     *                                          level for the TLS 1.1 case); the keys of the check are written after them
     */
    public function __construct(private readonly AddressGuard $guard, private readonly array $extraTls = []) {}

    /**
     * {@inheritDoc}
     */
    public function connect(MailboxTarget $target, int $connectTimeout, float $deadline): string
    {
        ini_set('zend.exception_ignore_args', '1');
        $this->close();

        if (! MailboxNames::validCredential($target->username) || ! MailboxNames::validCredential($target->secret())) {
            throw new MailboxException('login_failed');
        }

        $checked = $this->guard->checkHost($target->host, $target->port, $target->allowPrivate);
        if (! $checked['ok']) {
            throw new MailboxException($checked['error'], $checked['class']);
        }

        foreach ($checked['addresses'] as $address) {
            if ($target->encryption === 'none' && $address['class'] !== AddressGuard::CLASS_LOOPBACK) {
                throw new MailboxException('insecure_remote', $address['class']);
            }
        }

        $class = null;
        foreach ($checked['addresses'] as $address) {
            $class = $address['class'];
            if (microtime(true) >= $deadline) {
                throw new MailboxException('timeout', $class);
            }
            if ($this->attempt($target, $checked['host'], $checked['literal'], $address['ip'], $class, $connectTimeout, $deadline)) {
                return $class;
            }
        }

        throw new MailboxException('connect_failed', $class);
    }

    /**
     * {@inheritDoc}
     */
    public function folders(): array
    {
        return $this->session(function (Mailbox $mailbox): array {
            $folders = [];
            foreach ($mailbox->folders()->get('*') as $folder) {
                $flags = array_map(fn (mixed $flag): string => strtolower(is_scalar($flag) ? (string) $flag : ''), $folder->flags());
                $name = Str::fromImapUtf7($folder->path());
                if (! in_array('\\noselect', $flags, true) && ! in_array('\\nonexistent', $flags, true) && MailboxNames::validFolder($name)) {
                    $folders[$name] = $name;
                }
            }

            return array_values($folders);
        });
    }

    /**
     * {@inheritDoc}
     */
    public function delimiter(): string
    {
        return $this->session(function (Mailbox $mailbox): string {
            $root = $mailbox->connection()->list('', '')->first();
            $token = $root instanceof UntaggedResponse ? $root->tokenAt(3) : null;
            $delimiter = $token instanceof Token && ! $token instanceof Nil ? $token->value : '';

            return strlen($delimiter) === 1 && preg_match('/^[\x21-\x7E]$/', $delimiter) === 1 ? $delimiter : '';
        });
    }

    /**
     * {@inheritDoc}
     */
    public function capabilities(): array
    {
        return $this->session(fn (Mailbox $mailbox): array => array_values(array_unique(array_map('strtoupper', $mailbox->capabilities()))));
    }

    /**
     * {@inheritDoc}
     */
    public function status(string $folder): array
    {
        $path = $this->path($folder);

        return $this->session(function (Mailbox $mailbox) use ($path): array {
            $data = $mailbox->connection()->status($path, ['UIDNEXT', 'UIDVALIDITY'])->tokenAt(3);
            $values = [];
            foreach ($data instanceof ListData ? array_chunk($data->tokens(), 2) : [] as $pair) {
                if (count($pair) === 2 && $pair[0] instanceof Token && $pair[1] instanceof Token && ctype_digit($pair[1]->value)) {
                    $values[strtoupper($pair[0]->value)] = (int) $pair[1]->value;
                }
            }
            if (! isset($values['UIDVALIDITY'], $values['UIDNEXT']) || $values['UIDVALIDITY'] < 1 || $values['UIDVALIDITY'] > 0xFFFFFFFF) {
                throw new MailboxException('server_error');
            }
            $this->validities[$path] = $values['UIDVALIDITY'];

            return ['uidvalidity' => $values['UIDVALIDITY'], 'uidnext' => $values['UIDNEXT']];
        }, 'folder_missing');
    }

    /**
     * {@inheritDoc}
     */
    public function uidsSince(string $folder, DateTimeInterface $since): array
    {
        $path = $this->path($folder);
        $this->selected = null;

        $validity = self::selectedValidity($this->session(fn (Mailbox $mailbox) => $mailbox->connection()->select($path), 'folder_missing'));
        if ($validity !== null && isset($this->validities[$path]) && $validity !== $this->validities[$path]) {
            throw new MailboxException('server_error');
        }
        $this->selected = $path;

        return $this->session(function (Mailbox $mailbox) use ($since): array {
            $uids = [];
            foreach ($mailbox->connection()->search(['SINCE', $since->format('d-M-Y')])->tokensAfter(2) as $token) {
                if ($token instanceof Token && ctype_digit($token->value) && (int) $token->value > 0) {
                    $uids[(int) $token->value] = (int) $token->value;
                }
            }
            ksort($uids);

            return array_values($uids);
        });
    }

    /**
     * {@inheritDoc}
     */
    public function headers(int $uid): ?MessageHeaders
    {
        $folder = $this->message($uid)->folder();
        $data = $this->fetched($uid, ['INTERNALDATE', 'BODY.PEEK[HEADER]']);
        if ($data === null) {
            return null;
        }
        $message = new Message($folder, $uid, [], self::text(self::item($data, '[HEADER]')) ?? throw new MessageUnusable(MessageUnusable::UNREADABLE), '');
        $from = $message->from();

        return new MessageHeaders($from?->email(), $from?->name(), $message->subject(), $message->date(), $message->messageId(), self::internalDate(self::text(self::item($data, 'INTERNALDATE'))));
    }

    /**
     * {@inheritDoc}
     */
    public function structure(int $uid): ?array
    {
        $this->message($uid);
        $skipped = $this->skipped;
        $this->tolerant = true;

        try {
            $data = $this->fetched($uid, ['BODYSTRUCTURE']);
        } finally {
            $this->tolerant = false;
        }
        if ($this->skipped !== $skipped) {
            throw new MessageUnusable(MessageUnusable::TOO_DEEP);
        }
        if ($data === null) {
            return null;
        }
        $root = self::item($data, 'BODYSTRUCTURE');
        if (! $root instanceof ListData) {
            throw new MessageUnusable(MessageUnusable::UNREADABLE);
        }

        try {
            $parts = [];
            self::walk($root, '', 0, null, null, $parts);

            return $parts;
        } catch (Throwable) {
            throw new MessageUnusable(MessageUnusable::UNREADABLE);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function size(int $uid): ?int
    {
        $this->message($uid);
        $size = self::text(self::item($this->fetched($uid, ['RFC822.SIZE']) ?? [], 'RFC822.SIZE'));

        return $size !== null && ctype_digit($size) ? (int) $size : null;
    }

    /**
     * {@inheritDoc}
     */
    public function savePart(int $uid, MessagePart $part, string $path, int $maxBytes): int
    {
        $this->message($uid);
        if (! $part->mayFit($maxBytes)) {
            throw new MessageUnusable(MessageUnusable::TOO_LARGE);
        }

        return self::decodeInto($part->encoding, $this->partContent($uid, $part, $maxBytes), $path, $maxBytes);
    }

    /**
     * Decodes the raw $content of a part by its transfer $encoding into the file $path and returns the number of bytes
     * written (T7, P0-T12). The stream decoders of the mail parser the library uses (base64, quoted-printable,
     * x-uuencode, any other encoding as it is; without the line end that closes the part, as the library reads it)
     * read the content from memory in pieces, and $path is written once the decoded part is complete. The parser itself
     * would keep a decoded part larger than 2 MB in a temporary file of the system, outside contexico.mail.temp_dir,
     * where a killed run would leave an attachment of somebody else behind (T7). A part longer than $maxBytes when
     * decoded, or one that cannot be decoded, writes no file.
     *
     * @throws MessageUnusable too_large or damaged_attachment
     * @throws MailboxException storage_unavailable when $path cannot be written
     */
    public static function decodeInto(?string $encoding, string $content, string $path, int $maxBytes): int
    {
        $decoded = '';
        $tooLarge = false;

        try {
            $stream = self::decodingStream($encoding, $content);
            while (! $tooLarge && ! $stream->eof()) {
                $decoded .= $stream->read(self::DECODED_PIECE_BYTES);
                $tooLarge = strlen($decoded) > $maxBytes;
            }
        } catch (Throwable) {
            throw new MessageUnusable(MessageUnusable::DAMAGED);
        }
        if ($tooLarge) {
            throw new MessageUnusable(MessageUnusable::TOO_LARGE);
        }
        if (@file_put_contents($path, $decoded) !== strlen($decoded)) {
            throw new MailboxException('storage_unavailable');
        }

        return strlen($decoded);
    }

    /**
     * {@inheritDoc}
     */
    public function referencedContentIds(int $uid, MessagePart $html, int $maxBytes): ?array
    {
        $this->message($uid);
        if ($html->type !== 'text/html') {
            throw new LogicException('Only a part text/html refers to Content-IDs.');
        }
        if (! $html->mayFit($maxBytes)) {
            return null;
        }

        try {
            $content = $this->partContent($uid, $html, $maxBytes);
        } catch (MessageUnusable) {
            return null;
        }

        return self::contentIdsIn($html, $content);
    }

    /**
     * The Content-IDs the raw $content of the text/html part $html refers to with cid: (P0-T11): decoded by its transfer
     * encoding and charset from memory, never through a temporary file of PHP, as in decodeInto(); then
     * entity-decoded, percent-decoded, without the angle brackets and each once. Null when the content cannot be
     * decoded.
     *
     * @return list<string>|null
     */
    public static function contentIdsIn(MessagePart $html, string $content): ?array
    {
        try {
            $text = self::decodedText($html, $content);
        } catch (Throwable) {
            return null;
        }

        preg_match_all('/\bcid:([^\s"\'<>()]+)/i', $text, $matches);
        $ids = [];
        foreach ($matches[1] as $reference) {
            $id = trim(rawurldecode(html_entity_decode($reference, ENT_QUOTES | ENT_HTML5, 'UTF-8')), '<>');
            if ($id !== '') {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    /**
     * {@inheritDoc}
     */
    public function processedFolder(?string $chosen): string
    {
        if ($this->selected === null) {
            throw new LogicException('No folder is selected: call uidsSince() first.');
        }
        if ($chosen !== null) {
            $this->notWatched($chosen);
            $folders = $this->folders();
            if (! in_array($chosen, $folders, true)) {
                $this->createChosen($chosen, $folders);
            }

            return $chosen;
        }

        $delimiter = $this->delimiter() ?: '.';
        $default = implode($delimiter, self::PROCESSED_FOLDER);
        $prefixed = 'INBOX'.$delimiter.$default;
        $folders = $this->folders();
        if (in_array($default, $folders, true)) {
            return $this->notWatched($default);
        }
        foreach ($folders as $folder) {
            if (strcasecmp($folder, $prefixed) === 0 && substr($folder, 5) === substr($prefixed, 5)) {
                return $this->notWatched($folder);
            }
        }

        try {
            $this->createFolder($this->notWatched($default));

            return $default;
        } catch (MailboxException $e) {
            if ($e->error !== 'action_failed') {
                throw $e;
            }
        }
        $this->createFolder($this->notWatched($prefixed));

        return $prefixed;
    }

    /**
     * {@inheritDoc}
     */
    public function move(int $uid, string $folder): void
    {
        $message = $this->message($uid);
        $target = $this->path($this->notWatched($folder));

        if (! in_array('MOVE', $this->session(fn (Mailbox $mailbox): array => $mailbox->capabilities()), true)) {
            throw new MailboxException('action_failed');
        }

        $this->action(fn () => $message->move($target), 'action_failed', 'action_failed');
    }

    /**
     * {@inheritDoc}
     */
    public function markSeen(int $uid): void
    {
        $message = $this->message($uid);

        $this->action(fn () => $message->markSeen(), 'action_failed', 'action_failed');
    }

    /**
     * {@inheritDoc}
     */
    public function createFolder(string $folder): void
    {
        $path = $this->path($folder);

        $this->action(fn (Mailbox $mailbox) => $mailbox->connection()->create($path), 'action_failed', 'invalid_folder');
    }

    /**
     * {@inheritDoc}
     */
    public function close(): void
    {
        $mailbox = $this->mailbox;
        $stream = $this->stream;
        $this->mailbox = null;
        $this->stream = null;
        $this->selected = null;
        $this->tolerant = false;
        $this->validities = [];

        try {
            $mailbox?->disconnect();
        } catch (Throwable) {
        }
        $stream?->close();
    }

    /**
     * The adapter holds the library's Mailbox and with it the secret: it never goes to the cache, a queue, the session
     * or a log (T3).
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException('A mailbox connection is never serialized.');
    }

    /**
     * One address: a new Mailbox over a new pinned stream. True = connected and logged in; false = the socket could
     * not connect (refused, unreachable, timed out before the deadline), so the next address may be tried; any other
     * failure (TLS, the greeting, the login, the deadline) ends the connection with its code.
     */
    private function attempt(MailboxTarget $target, string $host, bool $literal, string $ip, string $class, int $connectTimeout, float $deadline): bool
    {
        $stream = $this->stream($ip, $host, $literal, $connectTimeout, $deadline);
        $mailbox = new Mailbox([
            'host' => $ip,
            'port' => $target->port,
            'encryption' => match ($target->encryption) {
                'ssl' => 'ssl',
                'starttls' => 'starttls',
                default => 'tcp',
            },
            'timeout' => $connectTimeout,
            'username' => $target->username,
            'password' => $target->secret(),
            'authentication' => $target->oauth() ? 'oauth' : 'plain',
        ]);

        try {
            $mailbox->connect($this->connection($stream));
        } catch (ImapConnectionFailedException $e) {
            $stream->close();
            if ($e->getCode() !== 0) {
                return false;
            }

            throw new MailboxException('connect_failed', $class);
        } catch (Throwable $e) {
            $stream->close();

            throw new MailboxException($this->loginCode($e), $class);
        }

        $this->mailbox = $mailbox;
        $this->stream = $stream;

        return true;
    }

    /**
     * The connection of the library over the pinned stream, with a parser that follows at most MAX_NESTING levels of
     * lists and response codes: one level deeper closes the stream and ends with server_error before the recursion can
     * exhaust the C stack. Only while structure() runs is such an answer read to its end without being built and left
     * out instead, so the structure of that message fails (message_too_deep) and the session goes on. The depth is
     * counted by the parser itself, so it holds across lines, quoted strings and literals exactly as the library reads
     * them.
     */
    private function connection(ImapStream $stream): ImapConnection
    {
        $tolerant = fn (): bool => $this->tolerant;
        $skipped = function (): void {
            $this->skipped++;
        };

        return new class($stream, $tolerant, $skipped) extends ImapConnection
        {
            /**
             * The connection over the pinned stream; $tolerant tells the parser whether an answer nested too deep
             * may be left out, $skipped counts every answer it leaves out.
             *
             * @param  Closure(): bool  $tolerant
             * @param  Closure(): void  $skipped
             */
            public function __construct(StreamInterface $stream, private readonly Closure $tolerant, private readonly Closure $skipped)
            {
                parent::__construct($stream);
            }

            protected function nextReply(): Data|Token|Response|null
            {
                $reply = parent::nextReply();
                if ($reply instanceof ContinuationResponse && strtoupper($this->result?->command()->command() ?? '') === 'AUTHENTICATE') {
                    $this->write('');
                }

                return $reply;
            }

            /**
             * The parser of the library with the limit of nesting; see ImapEngineClient::connection().
             */
            protected function newParser(StreamInterface $stream): ImapParser
            {
                return new class($this->newTokenizer($stream), $stream, $this->tolerant, $this->skipped) extends ImapParser
                {
                    private int $depth = 0;

                    /**
                     * The levels that were open when an answer nested too deep while the parser was tolerant; null
                     * otherwise.
                     */
                    private ?int $overflow = null;

                    /**
                     * Keeps the stream, to close it when an answer nests too deep.
                     */
                    public function __construct(ImapTokenizer $tokenizer, private readonly StreamInterface $stream, private readonly Closure $tolerant, private readonly Closure $skipped)
                    {
                        parent::__construct($tokenizer);
                    }

                    /**
                     * The next answer of the server. An answer that nested too deep while the parser was tolerant is
                     * read to its end without being built (skip()), counted and left out: the caller goes on with the
                     * next answer, so the tagged end of the command still arrives.
                     */
                    public function next(): Data|Token|Response|null
                    {
                        try {
                            return parent::next();
                        } catch (MailboxException $e) {
                            $open = $this->overflow ?? throw $e;
                            $this->overflow = null;
                            $this->skip($open);
                            ($this->skipped)();

                            return new Atom('*');
                        }
                    }

                    /**
                     * A list ( ) one level deeper.
                     */
                    protected function parseList(): ListData
                    {
                        $this->deeper();

                        try {
                            return parent::parseList();
                        } finally {
                            $this->depth--;
                        }
                    }

                    /**
                     * A response code [ ] one level deeper.
                     */
                    protected function parseBracketGroup(): ResponseCodeData
                    {
                        $this->deeper();

                        try {
                            return parent::parseBracketGroup();
                        } finally {
                            $this->depth--;
                        }
                    }

                    /**
                     * One level deeper; past ImapEngineClient::MAX_NESTING the stream closes with server_error.
                     */
                    private function enter(): void
                    {
                        if (++$this->depth > ImapEngineClient::MAX_NESTING) {
                            $this->depth--;
                            $this->stream->close();

                            throw new MailboxException('server_error');
                        }
                    }

                    /**
                     * One level deeper. Past ImapEngineClient::MAX_NESTING while the parser is tolerant the stream
                     * stays open: the levels open so far are noted and next() leaves the answer out; otherwise
                     * enter().
                     */
                    private function deeper(): void
                    {
                        if ($this->depth >= ImapEngineClient::MAX_NESTING && ($this->tolerant)()) {
                            $this->overflow = $this->depth;

                            throw new MailboxException('server_error');
                        }
                        $this->enter();
                    }

                    /**
                     * Reads the rest of an answer that nests too deep, token by token and without recursion: $open
                     * levels are open and the current token opens one more; the answer ends with the line end outside
                     * every level. Literals are read by the tokenizer under the limits of the stream. The end of the
                     * stream closes it with server_error.
                     */
                    private function skip(int $open): void
                    {
                        $token = $this->currentToken;
                        while (! $token instanceof Crlf || $open > 0) {
                            if ($token === null) {
                                $this->stream->close();

                                throw new MailboxException('server_error');
                            }
                            if ($token instanceof ListOpen || $token instanceof ResponseCodeOpen) {
                                $open++;
                            } elseif ($token instanceof ListClose || $token instanceof ResponseCodeClose) {
                                $open = max(0, $open - 1);
                            }
                            $token = $this->tokenizer->nextToken();
                        }
                        $this->currentToken = null;
                    }
                };
            }
        };
    }

    /**
     * The code of a failure while connecting and logging in.
     */
    private function loginCode(Throwable $e): string
    {
        if ($e instanceof MailboxException) {
            return $e->error;
        }
        if (! $e instanceof ImapCommandException) {
            return 'connect_failed';
        }

        return match (strtoupper($e->command()->command())) {
            'STARTTLS' => 'tls_failed',
            'LOGIN' => 'login_failed',
            'AUTHENTICATE' => 'ms_access_denied',
            default => 'connect_failed',
        };
    }

    /**
     * Runs one command of a connected session. A refused command (NO) becomes $refused and keeps the session open;
     * every other failure (BAD, the deadline, a broken connection or answer) closes the connection.
     *
     * @template T
     *
     * @param  Closure(Mailbox): T  $call
     * @return T
     */
    private function session(Closure $call, string|MessageUnusable $refused = 'server_error'): mixed
    {
        $mailbox = $this->mailbox ?? throw new LogicException('The mailbox is not connected.');

        try {
            return $call($mailbox);
        } catch (Throwable $e) {
            if ($e instanceof ImapCommandException && self::answered($e, 'NO')) {
                throw is_string($refused) ? new MailboxException($refused) : $refused;
            }
            $this->close();

            throw new MailboxException($e instanceof MailboxException ? $e->error : 'server_error');
        }
    }

    /**
     * Runs one action on a message or a folder (UID MOVE, STORE \Seen, CREATE) in the session. The server answered the
     * command either way, so the session goes on: refused (NO) it becomes $refused, rejected (BAD) $rejected. An action
     * the server never accepts fails only that action (T8) and never ends every later run before its new messages.
     * Every other failure closes the connection as in session().
     *
     * @param  Closure(Mailbox): mixed  $call
     *
     * @throws MailboxException
     */
    private function action(Closure $call, string $refused, string $rejected): void
    {
        $answer = $this->session(function (Mailbox $mailbox) use ($call): ?string {
            try {
                $call($mailbox);
            } catch (ImapCommandException $e) {
                if (self::answered($e, 'BAD')) {
                    return 'BAD';
                }

                throw $e;
            }

            return null;
        }, $refused);

        if ($answer !== null) {
            throw new MailboxException($rejected);
        }
    }

    /**
     * Creates the folder the administrator chose for the action move (P0-R3). A server that refuses it while it lists
     * a folder of the same name in another case compares names without case: the choice stays as typed, the server
     * moves into its folder, and nothing is renamed or created under another name. Such a folder is never the watched
     * one (invalid_folder).
     *
     * @param  list<string>  $folders  the folders the server listed
     *
     * @throws MailboxException
     */
    private function createChosen(string $chosen, array $folders): void
    {
        try {
            $this->createFolder($chosen);
        } catch (MailboxException $e) {
            $name = mb_strtolower($chosen, 'UTF-8');
            $listed = array_filter($folders, fn (string $folder): bool => mb_strtolower($folder, 'UTF-8') === $name);
            if ($e->error !== 'action_failed' || $listed === []) {
                throw $e;
            }
            if ($name === mb_strtolower(Str::fromImapUtf7((string) $this->selected), 'UTF-8')) {
                throw new MailboxException('invalid_folder');
            }
        }
    }

    /**
     * A message of the selected folder for the library calls that need one (only its UID is known).
     */
    private function message(int $uid): Message
    {
        $mailbox = $this->mailbox ?? throw new LogicException('The mailbox is not connected.');
        if ($this->selected === null) {
            throw new LogicException('No folder is selected: call uidsSince() first.');
        }
        if ($uid < 1 || $uid > 0xFFFFFFFF) {
            throw new LogicException('A UID is a positive 32-bit number.');
        }

        return new Message(new Folder($mailbox, $this->selected), $uid, [], '', '');
    }

    /**
     * A folder name checked (T4) and encoded as the server expects it (modified UTF-7).
     */
    private function path(string $folder): string
    {
        if (! MailboxNames::validFolder($folder)) {
            throw new MailboxException('invalid_folder');
        }

        return Str::toImapUtf7($folder);
    }

    /**
     * The folder name unchanged, when it is valid and not the watched folder (INBOX compared without case, P0-T14):
     * moving a message into the folder it is in gives it a new UID, and it would be taken again at every run.
     */
    private function notWatched(string $folder): string
    {
        $path = $this->path($folder);
        if ($path === $this->selected || (strcasecmp($path, 'INBOX') === 0 && strcasecmp((string) $this->selected, 'INBOX') === 0)) {
            throw new MailboxException('invalid_folder');
        }

        return $folder;
    }

    /**
     * One UID FETCH about a message of the selected folder: the data of the answers about $uid (a server may split
     * them and add answers about other messages), null when there is none, so the server no longer has the UID. A
     * refused FETCH (NO) concerns this message only: MessageUnusable unreadable, and the session goes on.
     *
     * @param  list<string>  $items
     * @return list<ListData>|null
     */
    private function fetched(int $uid, array $items): ?array
    {
        $responses = $this->session(fn (Mailbox $mailbox) => $mailbox->connection()->fetch($items, $uid), new MessageUnusable(MessageUnusable::UNREADABLE));
        $data = [];
        foreach ($responses as $response) {
            $list = $response instanceof UntaggedResponse ? $response->tokenAt(3) : null;
            if ($list instanceof ListData && self::text($list->lookup('UID')) === (string) $uid) {
                $data[] = $list;
            }
        }

        return $data === [] ? null : $data;
    }

    /**
     * The first value of $key in the data of a FETCH.
     *
     * @param  list<ListData>  $data
     */
    private static function item(array $data, string $key): Data|Token|null
    {
        foreach ($data as $list) {
            if (($value = $list->lookup($key)) !== null) {
                return $value;
            }
        }

        return null;
    }

    /**
     * The text of a token (atom, number, quoted string or literal); null for NIL, a list or nothing.
     */
    private static function text(Data|Token|null $token): ?string
    {
        return $token instanceof Token && ! $token instanceof Nil ? $token->value : null;
    }

    /**
     * The raw content of one part, read with one BODY.PEEK by its number (P0-T12): message_gone when the server no
     * longer has the message, unreadable when it refuses the read (NO) or the answer lacks the part, too_large when the
     * server sends more than the encoded size of $maxBytes (the structure may understate it). Room in memory is made
     * for the size the server stated before the read and for the size it sent after it (makeRoom()).
     */
    private function partContent(int $uid, MessagePart $part, int $maxBytes): string
    {
        self::makeRoom($part->size);
        $data = $this->fetched($uid, ['BODY.PEEK['.$part->number.']']) ?? throw new MessageUnusable(MessageUnusable::GONE);
        $content = self::text(self::item($data, '['.$part->number.']')) ?? throw new MessageUnusable(MessageUnusable::UNREADABLE);
        if (strlen($content) > MessagePart::encodedLimit($part->encoding, $maxBytes)) {
            throw new MessageUnusable(MessageUnusable::TOO_LARGE);
        }
        self::makeRoom(strlen($content));

        return $content;
    }

    /**
     * Raises memory_limit (never lowers it) so the read and the decoder have room for a part of $bytes bytes: the read
     * holds the part twice for a moment, the decoder (decodeInto()) holds besides the part a copy in memory without the
     * last line end (decodingStream()), then the decoded content. Measured with memory_limit 128M (milestone 30, part
     * B) with the decoder of the library, before decodeInto() replaced it: a part of 27.4 MiB in base64 (20 MiB
     * decoded) took 82 MiB on top of a process of 40.5 MiB, and a process holding 10 MiB more ended at the limit. The
     * guard of the reads follows the raised limit and closes at three quarters of it (memoryCeiling()), so the limit
     * also leaves the read of the part below that ceiling. Without memory_limit nothing changes.
     */
    private static function makeRoom(int $bytes): void
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        $usage = memory_get_usage(true);
        $need = max($usage + 3 * $bytes + 16 * 1024 * 1024, intdiv(($usage + 2 * $bytes + 8 * 1024 * 1024) * 4, 3));
        if ($limit > 0 && $limit < $need) {
            ini_set('memory_limit', (string) $need);
        }
    }

    /**
     * The decoded content of a part as a stream, by its transfer encoding as the mail parser of the library reads it
     * (in lower case, x-uue, uue and uuencode as x-uuencode, an unknown one as it is), over a copy of $content in
     * memory without the line end that closes the part. Nothing of it goes to a temporary file (decodeInto()).
     */
    private static function decodingStream(?string $encoding, string $content): PsrStreamInterface
    {
        $length = strlen($content);
        while ($length > 0 && ($content[$length - 1] === "\n" || $content[$length - 1] === "\r")) {
            $length--;
        }
        $memory = fopen('php://memory', 'w+b') ?: throw new LogicException('No stream in memory.');
        fwrite($memory, $content, $length);
        rewind($memory);
        $type = strtolower((string) $encoding);

        return (new StreamFactory(false))->getTransferEncodingDecoratedStream(new Stream($memory), self::UUENCODE_NAMES[$type] ?? $type);
    }

    /**
     * The text of a text part (the HTML of a message) decoded as in decodingStream() and converted from its charset to
     * UTF-8, from ISO-8859-1 without one as the mail parser of the library assumes. A charset the converter does not
     * know leaves the bytes as they are, so references in ASCII are still found.
     */
    private static function decodedText(MessagePart $part, string $content): string
    {
        $text = self::decodingStream($part->encoding, $content)->getContents();
        $charset = $part->charset === null || strcasecmp($part->charset, 'binary') === 0 ? 'ISO-8859-1' : strtoupper($part->charset);
        if ($text === '' || $charset === 'UTF-8') {
            return $text;
        }

        try {
            return (new MbWrapper)->convert($text, $charset, 'UTF-8');
        } catch (Throwable) {
            return $text;
        }
    }

    /**
     * Walks one body of a BODYSTRUCTURE (P0-T10) and appends its parts to $parts: a multipart by its children
     * (<n>.1, <n>.2 ...), any other part through BodyStructurePart::fromListData() of the library (names decoded by
     * RFC 2047 and RFC 2231 with their charset), and a forwarded message also by the body it carries, one message
     * deeper and with its ENVELOPE as the nearest message (refinement 7). A body without type and fields is no
     * structure.
     *
     * @param  list<MessagePart>  $parts
     */
    private static function walk(ListData $body, string $number, int $depth, ?string $parent, ?MessageHeaders $envelope, array &$parts): void
    {
        $tokens = $body->tokens();
        if (($tokens[0] ?? null) instanceof ListData) {
            foreach ($tokens as $index => $child) {
                if (! $child instanceof ListData) {
                    break;
                }
                self::walk($child, ltrim($number.'.'.($index + 1), '.'), $depth, $parent, $envelope, $parts);
            }

            return;
        }
        if (count($tokens) < 7 || self::text($tokens[0]) === null || self::text($tokens[1]) === null) {
            throw new MessageUnusable(MessageUnusable::UNREADABLE);
        }

        $leaf = BodyStructurePart::fromListData($body, $number === '' ? '1' : $number);
        $fields = $tokens[7] ?? null;
        $carried = $tokens[8] ?? null;
        $forwarded = in_array($leaf->contentType(), MessagePart::MESSAGE_TYPES, true) && $fields instanceof ListData && $carried instanceof ListData ? self::envelope($fields) : null;
        $parts[] = new MessagePart($leaf->partNumber(), $leaf->contentType(), $leaf->charset(), $leaf->encoding(), $leaf->size() ?? 0, $leaf->disposition()?->type()->value, $leaf->filename(), $leaf->id(), $depth, $parent, $envelope, $forwarded);
        if ($forwarded !== null && $carried instanceof ListData) {
            $inner = $carried->tokens()[0] ?? null;
            self::walk($carried, $inner instanceof ListData ? $leaf->partNumber() : $leaf->partNumber().'.1', $depth + 1, $leaf->partNumber(), $forwarded, $parts);
        }
    }

    /**
     * Sender, subject, date and Message-ID of a forwarded message from its ENVELOPE (date, subject, from, sender,
     * reply-to, to, cc, bcc, in-reply-to, message-id): the sender from From, otherwise from Sender; the subject and
     * the name decoded by RFC 2047.
     */
    private static function envelope(ListData $envelope): MessageHeaders
    {
        $fields = $envelope->tokens();
        [$address, $name] = self::sender($fields[2] ?? null) ?? self::sender($fields[3] ?? null) ?? [null, null];

        return new MessageHeaders($address, self::decoded($name), self::decoded(self::text($fields[1] ?? null)), self::envelopeDate(self::text($fields[0] ?? null)), self::text($fields[9] ?? null));
    }

    /**
     * The first address of an address list of an ENVELOPE (name, route, mailbox, host) and its name; the markers of
     * a group have no host.
     *
     * @return array{string, string|null}|null
     */
    private static function sender(Data|Token|null $addresses): ?array
    {
        foreach ($addresses instanceof ListData ? $addresses->tokens() : [] as $address) {
            $fields = $address instanceof ListData ? $address->tokens() : [];
            $mailbox = self::text($fields[2] ?? null);
            $host = self::text($fields[3] ?? null);
            if ($mailbox !== null && $host !== null) {
                return [$mailbox.'@'.$host, self::text($fields[0] ?? null)];
            }
        }

        return null;
    }

    /**
     * A header text decoded by RFC 2047 with the helper of the library; text it cannot decode stays as it is.
     */
    private static function decoded(?string $value): ?string
    {
        return $value === null ? null : @Str::decodeMimeHeader($value);
    }

    /**
     * The date of an ENVELOPE (RFC 5322, comments left out); null for anything else.
     */
    private static function envelopeDate(?string $value): ?DateTimeImmutable
    {
        $value = trim((string) preg_replace('/\([^()]*\)/', ' ', (string) $value));
        if (preg_match('/^(?:[A-Za-z]{3},\s*)?\d{1,2}\s+[A-Za-z]{3}\s+\d{2,4}\s+\d{1,2}:\d{2}(?::\d{2})?(?:\s+(?:[+-]\d{4}|[A-Za-z]{1,5}))?$/D', $value) !== 1) {
            return null;
        }

        try {
            return new DateTimeImmutable($value);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The INTERNALDATE of a message ("17-Jul-1996 02:44:25 -0700"); null when it is missing or of another form.
     */
    private static function internalDate(?string $value): ?DateTimeImmutable
    {
        return DateTimeImmutable::createFromFormat('!d-M-Y H:i:s O', trim((string) $value)) ?: null;
    }

    /**
     * The UIDVALIDITY in the answer to SELECT ([UIDVALIDITY n]); null when the server leaves it out.
     *
     * @param  ResponseCollection<array-key, mixed>  $responses
     */
    private static function selectedValidity(ResponseCollection $responses): ?int
    {
        foreach ($responses as $response) {
            $code = $response instanceof UntaggedResponse ? $response->tokenAt(2) : null;
            $tokens = $code instanceof ResponseCodeData ? $code->tokens() : [];
            $value = self::text($tokens[1] ?? null);
            if (strcasecmp((string) self::text($tokens[0] ?? null), 'UIDVALIDITY') === 0 && $value !== null && ctype_digit($value)) {
                return (int) $value;
            }
        }

        return null;
    }

    /**
     * Whether the server answered the failed command with the given status (NO or BAD).
     */
    private static function answered(ImapCommandException $e, string $status): bool
    {
        $response = $e->response();

        return $response instanceof TaggedResponse && strtoupper($response->status()->value) === $status;
    }

    /**
     * The memory the process may hold before a read of the pinned stream: 75 % of memory_limit when PHP has one,
     * otherwise contexico.mail.memory_ceiling_bytes. The parser of the library keeps about forty times the bytes it
     * reads, so a flood of short lines or one long line could pass the memory_limit within the limits of bytes.
     */
    public static function memoryCeiling(string $memoryLimit): int
    {
        $limit = ini_parse_quantity($memoryLimit);

        return $limit > 0 ? intdiv($limit * 3, 4) : (int) config('contexico.mail.memory_ceiling_bytes');
    }

    /**
     * The pinned stream of one address (P0-T1 to P0-T8): an anonymous subclass of the library's stream.
     *
     * - open() connects to the verified IP (IPv6 in brackets) whatever host the library passes, waits at most
     *   min($connectTimeout, time left), and writes the TLS keys of the check after every other ssl option: peer name =
     *   the name the administrator typed (an IP host is checked against the IP, without SNI), verified peer and name,
     *   no self-signed certificates, TLS 1.2 and newer only.
     * - fgets() and read() never wait past the deadline: every single fread() gets the time left, after the deadline
     *   the stream closes with timeout. fgets() returns a long line in pieces of 64 KiB (PIECE_BYTES). A line whose
     *   pieces before its end pass 8 MiB, a literal longer than contexico.mail.message_max_bytes (at least 8 MiB), an
     *   answer to one command longer than the longest literal and the longest line together, and a read while the
     *   process holds more memory than memoryCeiling() close the stream with server_error.
     * - STARTTLS starts only with an empty buffer (plain data read ahead is never taken as protected) and only with
     *   TLS 1.2 or newer, whatever the library asks for; a failed handshake is tls_failed from the silenced warning.
     */
    private function stream(string $ip, string $host, bool $literal, int $connectTimeout, float $deadline): ImapStream
    {
        $tls = array_merge($this->extraTls, [
            'peer_name' => $host,
            'SNI_enabled' => ! $literal,
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            'min_proto_version' => STREAM_CRYPTO_PROTO_TLSv1_2,
        ]);

        return new class($ip, $tls, $connectTimeout, $deadline, (int) config('contexico.mail.message_max_bytes')) extends ImapStream
        {
            private const MAX_LINE_BYTES = 8 * 1024 * 1024;

            /**
             * The longest piece fgets() returns of a line without its end: the parser of the library reads a long line
             * piece by piece, so the memory is checked before every read of it.
             */
            private const PIECE_BYTES = 65536;

            private string $buffer = '';

            /**
             * The bytes of the current line returned in pieces so far; 0 at the start of a line.
             */
            private int $lineBytes = 0;

            private readonly int $maxLiteral;

            private int $received = 0;

            /**
             * @param  array<string, mixed>  $tls
             */
            public function __construct(private readonly string $ip, private readonly array $tls, private readonly int $connectTimeout, private readonly float $deadline, int $messageMaxBytes)
            {
                $this->maxLiteral = max($messageMaxBytes, self::MAX_LINE_BYTES);
            }

            /**
             * Connects to the pinned address; see ImapEngineClient::stream().
             *
             * @param  array<string, mixed>  $options
             */
            public function open(string $transport, string $host, int $port, int $timeout, array $options = []): bool
            {
                $ssl = is_array($options['ssl'] ?? null) ? $options['ssl'] : [];
                $options['ssl'] = array_merge($ssl, $this->tls);
                $address = ($transport === 'ssl' ? 'ssl' : 'tcp').'://'.(str_contains($this->ip, ':') ? '['.$this->ip.']' : $this->ip).':'.$port;
                $seconds = min((float) $this->connectTimeout, $this->left());

                error_clear_last();
                $stream = @stream_socket_client($address, $errno, $errstr, $seconds, STREAM_CLIENT_CONNECT, stream_context_create($options));
                if ($stream === false) {
                    if (microtime(true) >= $this->deadline) {
                        throw new MailboxException('timeout');
                    }
                    if (is_int($errno) && $errno !== 0) {
                        throw new ImapConnectionFailedException('connect_failed', $errno);
                    }

                    throw new MailboxException($this->tlsWarning() ? 'tls_failed' : 'connect_failed');
                }

                $this->stream = $stream;
                $this->arm();

                return true;
            }

            /**
             * One line from the own buffer, filled by single reads under the deadline. A long line comes in pieces,
             * each one without the line end at most PIECE_BYTES; a line whose pieces before its end pass
             * MAX_LINE_BYTES closes the stream with server_error.
             */
            public function fgets(): string|false
            {
                while (($end = strpos($this->buffer, "\n")) === false && strlen($this->buffer) < self::PIECE_BYTES) {
                    $chunk = $this->chunk(8192);
                    if ($chunk === null) {
                        break;
                    }
                    $this->buffer .= $chunk;
                }

                $length = $end === false ? min(strlen($this->buffer), self::PIECE_BYTES) : $end + 1;
                if ($length === 0) {
                    return false;
                }
                $line = substr($this->buffer, 0, $length);
                $this->buffer = substr($this->buffer, $length);
                $this->lineBytes = $end === false ? $this->lineBytes + $length : 0;
                if ($this->lineBytes > self::MAX_LINE_BYTES) {
                    $this->close();

                    throw new MailboxException('server_error');
                }

                return $line;
            }

            /**
             * Up to $length bytes (a literal) from the own buffer, filled by single reads under the deadline.
             */
            public function read(int $length): string
            {
                $this->acceptLiteral($length);
                $data = substr($this->buffer, 0, $length);
                $this->buffer = substr($this->buffer, strlen($data));
                while (strlen($data) < $length) {
                    $chunk = $this->chunk(max(1, min(65536, $length - strlen($data))));
                    if ($chunk === null) {
                        break;
                    }
                    $data .= $chunk;
                }

                return $data;
            }

            /**
             * Writes a command under the deadline.
             */
            public function fwrite(string $data): int|false
            {
                if (! $this->opened()) {
                    return false;
                }
                $this->received = 0;

                return $this->send($data);
            }

            /**
             * STARTTLS: only with an empty buffer and only TLS 1.2 or newer, whatever method the library asks for.
             */
            public function setSocketSetCrypto(bool $enabled, ?int $method): bool|int
            {
                if ($this->buffer !== '') {
                    $this->close();

                    throw new MailboxException('tls_failed');
                }
                $this->arm();

                error_clear_last();
                if (! is_resource($this->stream) || @stream_socket_enable_crypto($this->stream, $enabled, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT) !== true) {
                    $code = microtime(true) >= $this->deadline ? 'timeout' : 'tls_failed';
                    $this->close();

                    throw new MailboxException($code);
                }

                return true;
            }

            /**
             * Closes the socket and forgets the buffer.
             */
            public function close(): void
            {
                $this->buffer = '';
                $this->lineBytes = 0;
                parent::close();
            }

            /**
             * One fread() = one recv(), after the time left was set; null at the end of the stream. A read that timed
             * out or found nothing is repeated until the deadline.
             *
             * @param  int<1, max>  $max
             */
            private function chunk(int $max): ?string
            {
                while (true) {
                    $this->arm();
                    $this->guardMemory();
                    if (! is_resource($this->stream)) {
                        return null;
                    }
                    $unread = stream_get_meta_data($this->stream)['unread_bytes'];
                    $chunk = @fread($this->stream, $unread > 0 ? min($max, $unread) : $max);
                    if (is_string($chunk) && $chunk !== '') {
                        $this->countReceived(strlen($chunk));

                        return $chunk;
                    }
                    if (stream_get_meta_data($this->stream)['eof']) {
                        return null;
                    }
                }
            }

            /**
             * Before every read: a process that already holds more memory than the ceiling
             * (ImapEngineClient::memoryCeiling()) closes the stream with server_error instead of ending at the
             * memory_limit of PHP, whatever the server sends.
             */
            private function guardMemory(): void
            {
                if (memory_get_usage(true) > ImapEngineClient::memoryCeiling((string) ini_get('memory_limit'))) {
                    $this->close();

                    throw new MailboxException('server_error');
                }
            }

            /**
             * A literal longer than the largest message Contexico downloads (contexico.mail.message_max_bytes, at
             * least 8 MiB) closes the stream with server_error before any of it is read, so the size a server
             * announces never decides how much memory the process takes.
             */
            private function acceptLiteral(int $length): void
            {
                if ($length > $this->maxLiteral) {
                    $this->close();

                    throw new MailboxException('server_error');
                }
            }

            /**
             * Counts the bytes of the answer to the last command; more than the longest literal and the longest line
             * together close the stream with server_error, however the server splits them into lines and literals.
             */
            private function countReceived(int $bytes): void
            {
                $this->received += $bytes;
                if ($this->received > $this->maxLiteral + self::MAX_LINE_BYTES) {
                    $this->close();

                    throw new MailboxException('server_error');
                }
            }

            /**
             * Writes raw bytes under the deadline.
             */
            private function send(string $data): int|false
            {
                $this->arm();

                return is_resource($this->stream) ? @fwrite($this->stream, $data) : false;
            }

            /**
             * Sets the time left as the timeout of the next read or write.
             */
            private function arm(): void
            {
                $left = $this->left();
                if (is_resource($this->stream)) {
                    stream_set_timeout($this->stream, (int) floor($left), (int) (($left - floor($left)) * 1_000_000));
                }
            }

            /**
             * Seconds until the deadline; at the deadline the stream closes with timeout.
             */
            private function left(): float
            {
                $left = $this->deadline - microtime(true);
                if ($left <= 0) {
                    $this->close();

                    throw new MailboxException('timeout');
                }

                return $left;
            }

            /**
             * Whether the silenced warning of the failed connection was about TLS (P0-T7).
             */
            private function tlsWarning(): bool
            {
                $last = error_get_last();

                return $last !== null && preg_match('/SSL|TLS|crypto|certificate/i', $last['message']) === 1;
            }
        };
    }
}
