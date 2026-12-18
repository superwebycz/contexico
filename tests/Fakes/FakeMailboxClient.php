<?php

namespace Tests\Fakes;

use App\MailImport\MailboxClient;
use App\MailImport\MailboxException;
use App\MailImport\MailboxTarget;
use App\MailImport\MessageHeaders;
use App\MailImport\MessagePart;
use App\MailImport\MessageUnusable;
use Closure;
use DateTimeInterface;
use LogicException;
use Throwable;

/**
 * The mail server of the PHPUnit tests (milestone 30, T4): answers from what the test sets and records every call, so
 * no test ever connects to a real mailbox. Tests\TestCase binds unexpected() for every test: any call fails the test
 * (see Tests\Concerns\GuardsMailboxClient); a test of the import binds scripted() through
 * Tests\Concerns\BuildsMailImport::fakeMailbox().
 */
class FakeMailboxClient implements MailboxClient
{
    /**
     * @var list<array{method: string, arguments: list<mixed>}>
     */
    public array $calls = [];

    /**
     * Methods called on the guard of Tests\TestCase, which nobody expected.
     *
     * @var list<string>
     */
    public array $unexpected = [];

    /**
     * method => code of the MailboxException the method throws (connect included).
     *
     * @var array<string, string>
     */
    public array $errors = [];

    /**
     * method => any other exception the method throws, as a library or a broken server would (its text may carry what
     * must never leave: the answer of a server, an address, the secret).
     *
     * @var array<string, Throwable>
     */
    public array $crashes = [];

    /**
     * The class of the address connect() reports, and the one an error of connect() carries.
     */
    public string $addressClass = 'public';

    /**
     * The target of the last connect(), for assertions about the server, the user name and the secret.
     */
    public ?MailboxTarget $target = null;

    public bool $connected = false;

    /**
     * Runs inside connect(), after the call is recorded: what another administrator does while a test of the
     * connection waits for the server.
     *
     * @var (Closure(): void)|null
     */
    public ?Closure $duringConnect = null;

    /**
     * Runs before every call of a connected session, after the call is recorded, with the method and its arguments:
     * a test makes the process crash, another administrator delete the mailbox or the server renumber the folder
     * right then.
     *
     * @var (Closure(string, list<mixed>): void)|null
     */
    public ?Closure $before = null;

    /**
     * UID => the day the server received the message (Y-m-d); uidsSince() leaves out the UIDs received before the day
     * of $since, as UID SEARCH SINCE does. A UID without a day is always returned.
     *
     * @var array<int, string>
     */
    public array $received = [];

    /**
     * @var list<string>
     */
    public array $folders = ['INBOX'];

    public string $delimiter = '/';

    /**
     * @var list<string>
     */
    public array $capabilities = ['IMAP4REV1', 'MOVE', 'UIDPLUS'];

    /**
     * @var array<string, array{uidvalidity: int, uidnext: int}>
     */
    public array $statuses = ['INBOX' => ['uidvalidity' => 1, 'uidnext' => 1]];

    /**
     * folder => UIDs uidsSince() returns.
     *
     * @var array<string, list<int>>
     */
    public array $uids = [];

    /**
     * @var array<int, MessageHeaders>
     */
    public array $headers = [];

    /**
     * @var array<int, list<MessagePart>>
     */
    public array $structures = [];

    /**
     * @var array<int, int>
     */
    public array $sizes = [];

    /**
     * "uid:part" => decoded content savePart() writes.
     *
     * @var array<string, string>
     */
    public array $parts = [];

    /**
     * The failures of one message or part as the adapter reports them (MessageUnusable): "uid" => code for
     * structure(), "uid:part" => code for savePart().
     *
     * @var array<int|string, string>
     */
    public array $unusable = [];

    /**
     * "uid:part" of a text/html part => the Content-IDs referencedContentIds() returns (null: the part was not read).
     *
     * @var array<string, list<string>|null>
     */
    public array $contentIds = [];

    /**
     * Folders the server refuses to create (NO): createFolder() fails with action_failed.
     *
     * @var list<string>
     */
    public array $refusedFolders = [];

    /**
     * The folder the last uidsSince() selected.
     */
    public ?string $selected = null;

    /**
     * A fake answering from its properties.
     */
    public static function scripted(): self
    {
        return new self(false);
    }

    /**
     * The guard of Tests\TestCase: every call is recorded in $unexpected and throws.
     */
    public static function unexpected(): self
    {
        return new self(true);
    }

    /**
     * Use scripted() or unexpected().
     */
    private function __construct(private readonly bool $strict) {}

    /**
     * {@inheritDoc}
     */
    public function connect(MailboxTarget $target, int $connectTimeout, float $deadline): string
    {
        $this->record('connect', [$target->host, $target->port, $target->encryption, $target->allowPrivate, $connectTimeout, $deadline], false);
        if ($this->duringConnect !== null) {
            ($this->duringConnect)();
        }
        $this->target = $target;
        $this->connected = true;

        return $this->addressClass;
    }

    /**
     * {@inheritDoc}
     */
    public function folders(): array
    {
        $this->record('folders', []);

        return $this->folders;
    }

    /**
     * {@inheritDoc}
     */
    public function delimiter(): string
    {
        $this->record('delimiter', []);

        return $this->delimiter;
    }

    /**
     * {@inheritDoc}
     */
    public function capabilities(): array
    {
        $this->record('capabilities', []);

        return $this->capabilities;
    }

    /**
     * {@inheritDoc}
     */
    public function status(string $folder): array
    {
        $this->record('status', [$folder]);

        return $this->statuses[$folder] ?? throw new MailboxException('folder_missing');
    }

    /**
     * {@inheritDoc}
     */
    public function uidsSince(string $folder, DateTimeInterface $since): array
    {
        $this->record('uidsSince', [$folder, $since->format('Y-m-d')]);
        $this->selected = null;
        if (! isset($this->statuses[$folder])) {
            throw new MailboxException('folder_missing');
        }
        $this->selected = $folder;

        return array_values(array_filter($this->uids[$folder] ?? [], fn (int $uid): bool => ($this->received[$uid] ?? $since->format('Y-m-d')) >= $since->format('Y-m-d')));
    }

    /**
     * {@inheritDoc}
     */
    public function headers(int $uid): ?MessageHeaders
    {
        $this->record('headers', [$uid]);

        return $this->headers[$uid] ?? null;
    }

    /**
     * {@inheritDoc}
     */
    public function structure(int $uid): ?array
    {
        $this->record('structure', [$uid]);
        if (isset($this->unusable[(string) $uid])) {
            throw new MessageUnusable($this->unusable[(string) $uid]);
        }

        return $this->structures[$uid] ?? null;
    }

    /**
     * {@inheritDoc}
     */
    public function size(int $uid): ?int
    {
        $this->record('size', [$uid]);

        return $this->sizes[$uid] ?? null;
    }

    /**
     * {@inheritDoc}
     */
    public function savePart(int $uid, MessagePart $part, string $path, int $maxBytes): int
    {
        $this->record('savePart', [$uid, $part->number, $maxBytes]);
        if (! $part->mayFit($maxBytes)) {
            throw new MessageUnusable(MessageUnusable::TOO_LARGE);
        }
        if (isset($this->unusable["$uid:$part->number"])) {
            throw new MessageUnusable($this->unusable["$uid:$part->number"]);
        }
        $content = $this->parts["$uid:$part->number"] ?? '';
        if (strlen($content) > $maxBytes) {
            throw new MessageUnusable(MessageUnusable::TOO_LARGE);
        }
        file_put_contents($path, $content);

        return strlen($content);
    }

    /**
     * {@inheritDoc}
     */
    public function referencedContentIds(int $uid, MessagePart $html, int $maxBytes): ?array
    {
        $this->record('referencedContentIds', [$uid, $html->number, $maxBytes]);
        if ($html->type !== 'text/html') {
            throw new LogicException('Only a part text/html refers to Content-IDs.');
        }

        return $html->mayFit($maxBytes) ? ($this->contentIds["$uid:$html->number"] ?? []) : null;
    }

    /**
     * {@inheritDoc}
     */
    public function processedFolder(?string $chosen): string
    {
        $this->record('processedFolder', [$chosen]);
        $selected = $this->selected ?? throw new LogicException('No folder is selected: call uidsSince() first.');
        $default = 'Contexico'.($this->delimiter ?: '.').'Processed';
        $candidates = $chosen !== null ? [$chosen] : [$default, 'INBOX'.($this->delimiter ?: '.').$default];
        if ($chosen !== null && self::same($chosen, $selected)) {
            throw new MailboxException('invalid_folder');
        }
        $folder = array_values(array_intersect($candidates, $this->folders))[0] ?? null;
        while ($folder === null) {
            $candidate = (string) array_shift($candidates);
            try {
                $this->createFolder($candidate);
                $folder = $candidate;
            } catch (MailboxException $e) {
                if ($e->error !== 'action_failed' || $candidates === []) {
                    throw $e;
                }
            }
        }
        if (self::same($folder, $selected)) {
            throw new MailboxException('invalid_folder');
        }

        return $folder;
    }

    /**
     * {@inheritDoc}
     */
    public function move(int $uid, string $folder): void
    {
        $this->record('move', [$uid, $folder]);
        if ($this->selected === null || self::same($folder, $this->selected)) {
            throw new MailboxException('invalid_folder');
        }
        if (! in_array('MOVE', $this->capabilities, true)) {
            throw new MailboxException('action_failed');
        }
    }

    /**
     * {@inheritDoc}
     */
    public function markSeen(int $uid): void
    {
        $this->record('markSeen', [$uid]);
    }

    /**
     * {@inheritDoc}
     */
    public function createFolder(string $folder): void
    {
        $this->record('createFolder', [$folder]);
        if (in_array($folder, $this->refusedFolders, true)) {
            throw new MailboxException('action_failed');
        }
        $this->folders[] = $folder;
    }

    /**
     * {@inheritDoc}
     */
    public function close(): void
    {
        if ($this->strict) {
            $this->unexpected[] = 'close';

            return;
        }
        $this->calls[] = ['method' => 'close', 'arguments' => []];
        $this->connected = false;
    }

    /**
     * The methods called, in order.
     *
     * @return list<string>
     */
    public function methods(): array
    {
        return array_column($this->calls, 'method');
    }

    /**
     * Records a call; the guard fails it, an error set for the method throws it, and a session method needs connect().
     *
     * @param  list<mixed>  $arguments
     */
    private function record(string $method, array $arguments, bool $session = true): void
    {
        if ($this->strict) {
            $this->unexpected[] = $method;

            throw new LogicException("Unexpected MailboxClient::$method(): bind a FakeMailboxClient in the test (milestone 30, T4).");
        }

        $this->calls[] = ['method' => $method, 'arguments' => $arguments];
        if ($session && ! $this->connected) {
            throw new LogicException("MailboxClient::$method() before connect().");
        }
        if (isset($this->errors[$method])) {
            if ($method === 'connect') {
                $this->connected = false;
            }

            throw new MailboxException($this->errors[$method], $method === 'connect' ? $this->addressClass : null);
        }
        if (isset($this->crashes[$method])) {
            throw $this->crashes[$method];
        }
        if ($session && $this->before !== null) {
            ($this->before)($method, $arguments);
        }
    }

    /**
     * Whether two folder names name the same folder: INBOX in any case, every other name exactly (as the adapter).
     */
    private static function same(string $first, string $second): bool
    {
        return $first === $second || (strcasecmp($first, 'INBOX') === 0 && strcasecmp($second, 'INBOX') === 0);
    }
}
