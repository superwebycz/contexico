<?php

namespace Tests\Feature;

use App\MailImport\ImapEngineClient;
use App\MailImport\MailboxException;
use App\MailImport\MailboxTarget;
use App\MailImport\MessagePart;
use App\Webhooks\AddressGuard;
use Carbon\CarbonImmutable;
use DirectoryTree\ImapEngine\Connection\Streams\ImapStream;
use DirectoryTree\ImapEngine\Mailbox;
use LogicException;
use ReflectionClassConstant;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Concerns\BuildsMailImport;
use Tests\Support\ScriptedImapServer;
use Tests\Support\TestCertificates;
use Tests\TestCase;

/**
 * The adapter over real sockets against the scripted IMAP server on loopback (milestone 30, T4, P0-T1 to P0-T8,
 * P0-T13, P0-T18): pinning and the order of addresses, verified TLS 1.2+ for SSL and STARTTLS, the absolute deadline
 * of every read, the folder commands and the codes of failures. No other server is reached.
 */
class ImapEngineClientTest extends TestCase
{
    use BuildsMailImport;

    private const PASSWORD = 'Tajne-heslo-123';

    private const GREETING = "* OK [CAPABILITY IMAP4rev1] ready\r\n";

    /**
     * @var array{ca: string, mail: string, other: string}
     */
    private static array $pki;

    private static string $pkiDir;

    /**
     * @var list<ScriptedImapServer>
     */
    private array $servers = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$pkiDir = sys_get_temp_dir().'/contexico-imap-pki-'.bin2hex(random_bytes(6));
        self::$pki = TestCertificates::create(self::$pkiDir);
    }

    public static function tearDownAfterClass(): void
    {
        foreach (glob(self::$pkiDir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir(self::$pkiDir);
        parent::tearDownAfterClass();
    }

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            $server->stop();
        }
        parent::tearDown();
    }

    public function test_ssl_connects_to_the_pinned_address_and_reads_folders_delimiter_capabilities_and_status(): void
    {
        $server = $this->server([[['tls' => true], ['send' => self::GREETING], self::imapSession()]]);
        $client = $this->client(['mail.example.test' => ['127.0.0.1']]);

        $this->assertSame('loopback', $client->connect($this->target($server->port()), 5, microtime(true) + 10));
        $this->assertSame('1', ini_get('zend.exception_ignore_args'), 'Arguments never reach a call stack (T3).');
        $this->assertSame(['INBOX', 'Faktury/Přijaté', 'A&B'], $client->folders(), 'Folders are decoded; \\Noselect and names with control characters are left out.');
        $this->assertSame('/', $client->delimiter());
        $this->assertEqualsCanonicalizing(['IMAP4REV1', 'MOVE', 'UIDPLUS'], $client->capabilities());
        $this->assertSame(['uidvalidity' => 1700000000, 'uidnext' => 42], $client->status('INBOX'));
        $this->assertSame(['uidvalidity' => 7, 'uidnext' => 3], $client->status('Faktury/Přijaté'));
        $client->close();
        $client->close();

        $received = $server->received();
        $this->assertSame('TAG1 LOGIN "probe@example.test" "'.self::PASSWORD.'"', $received[0]);
        $this->assertSame('TAG6 STATUS "Faktury/P&AVk-ijat&AOk-" (UIDNEXT UIDVALIDITY)', $received[5], 'Folder names go out in modified UTF-7.');
        $this->assertSame('TAG7 LOGOUT', end($received));
        $this->assertSame(1, $server->connections());
    }

    public function test_a_part_over_tls_is_read_at_once_when_the_end_of_the_answer_comes_with_its_last_bytes(): void
    {
        $rules = [
            '/^SELECT "INBOX"$/' => "* 1 EXISTS\r\n* OK [UIDVALIDITY 1700000000] ok\r\n{tag} OK [READ-WRITE] done\r\n",
            '/^UID SEARCH/' => "* SEARCH 7\r\n{tag} OK done\r\n",
        ];
        $files = [];
        foreach ([1 => 40, 2 => 5000, 3 => 6150, 4 => 36994, 5 => 100000] as $number => $bytes) {
            $files[$number] = random_bytes($bytes);
            $encoded = chunk_split(base64_encode($files[$number]), 76, "\r\n");
            $rules['/^UID FETCH 7 \(BODY\.PEEK\['.$number.'\]\)$/'] = '* 1 FETCH (UID 7 BODY['.$number.'] {'.strlen($encoded)."}\r\n$encoded)\r\n{tag} OK FETCH completed.\r\n";
        }
        $server = $this->server([[['tls' => true], ['send' => self::GREETING], self::imapSession($rules)]]);
        $client = $this->client(['mail.example.test' => ['127.0.0.1']]);
        $path = sys_get_temp_dir().'/contexico-tls-part-'.bin2hex(random_bytes(6));

        try {
            $client->connect($this->target($server->port()), 5, microtime(true) + 12);
            $this->assertSame([7], $client->uidsSince('INBOX', CarbonImmutable::parse('2026-12-01')));
            $started = microtime(true);
            foreach ($files as $number => $content) {
                $this->assertSame(strlen($content), $client->savePart(7, new MessagePart((string) $number, 'application/pdf', encoding: 'base64', size: strlen($content) * 2), $path, 200000));
                $this->assertSame($content, file_get_contents($path));
            }
            $this->assertLessThan(5.0, microtime(true) - $started, 'A read never waits for more data while the rest of the answer is already here.');
            $client->close();
        } finally {
            @unlink($path);
        }
    }

    public function test_an_ipv6_literal_host_is_checked_against_the_address_of_the_certificate(): void
    {
        try {
            $server = $this->server([[['tls' => true], ['send' => self::GREETING], self::imapSession()]], self::tls(), '::1');
        } catch (\RuntimeException) {
            $this->markTestSkipped('This machine has no IPv6 loopback.');
        }
        $client = $this->client([]);

        $this->assertSame('loopback', $client->connect($this->target($server->port(), host: '[::1]'), 5, microtime(true) + 10));
        $this->assertSame(['INBOX', 'Faktury/Přijaté', 'A&B'], $client->folders());
        $client->close();
    }

    public function test_a_certificate_for_another_name_or_from_an_unknown_authority_is_refused_before_the_login(): void
    {
        $server = $this->server([[['tls' => true], ['send' => self::GREETING], self::imapSession()], [['tls' => true], ['send' => self::GREETING], self::imapSession()]]);

        $this->assertFailure('tls_failed', fn () => $this->client(['other.example.test' => ['127.0.0.1']])->connect($this->target($server->port(), host: 'other.example.test'), 5, microtime(true) + 10));
        $this->assertFailure('tls_failed', fn () => $this->client(['mail.example.test' => ['127.0.0.1']], trusted: false)->connect($this->target($server->port()), 5, microtime(true) + 10));

        $this->assertSame([], $server->received(), 'Nothing is sent over a connection that failed its check.');
        $this->assertSame(2, $server->connections());
    }

    public function test_starttls_verifies_the_name_and_logs_in_only_inside_tls(): void
    {
        $starttls = [['send' => self::GREETING], ['read' => true, 'reply' => "{tag} OK begin TLS\r\n"], ['tls' => true], self::imapSession()];
        $server = $this->server([$starttls, $starttls]);

        $client = $this->client(['mail.example.test' => ['127.0.0.1']]);
        $client->connect($this->target($server->port(), encryption: 'starttls'), 5, microtime(true) + 10);
        $this->assertSame(['INBOX', 'Faktury/Přijaté', 'A&B'], $client->folders());
        $client->close();

        $this->assertFailure('tls_failed', fn () => $this->client(['other.example.test' => ['127.0.0.1']])->connect($this->target($server->port(), host: 'other.example.test', encryption: 'starttls'), 5, microtime(true) + 10));

        $this->assertSame(['TAG1 STARTTLS', 'TAG2 LOGIN "probe@example.test" "'.self::PASSWORD.'"', 'TAG3 LIST "" "*"', 'TAG4 LOGOUT', 'TAG1 STARTTLS'], $server->received(), 'With a wrong name nothing follows STARTTLS.');
    }

    public function test_a_refused_starttls_or_plain_bytes_before_the_handshake_never_lead_to_a_login(): void
    {
        $server = $this->server([
            [['send' => self::GREETING], ['read' => true, 'reply' => "{tag} NO not now\r\n"], self::imapSession()],
            [['send' => self::GREETING], ['read' => true, 'reply' => "{tag} OK begin TLS\r\n* OK injected before TLS\r\n"], ['tls' => true], self::imapSession()],
        ]);
        $client = $this->client(['mail.example.test' => ['127.0.0.1']]);

        $this->assertFailure('tls_failed', fn () => $client->connect($this->target($server->port(), encryption: 'starttls'), 5, microtime(true) + 10));
        $this->assertFailure('tls_failed', fn () => $client->connect($this->target($server->port(), encryption: 'starttls'), 5, microtime(true) + 10));

        $this->assertSame(['TAG1 STARTTLS', 'TAG1 STARTTLS'], $server->received(), 'No LOGIN in plain text and none after data read ahead of the handshake (P0-T5).');
    }

    public function test_a_server_that_offers_only_tls_1_1_is_refused_for_starttls_and_ssl(): void
    {
        $low = ['security_level' => 0, 'ciphers' => 'DEFAULT@SECLEVEL=0'];
        $server = $this->server([
            [['send' => self::GREETING], ['read' => true, 'reply' => "{tag} OK begin TLS\r\n"], ['tls' => true], self::imapSession()],
            [['tls' => true], ['send' => self::GREETING], self::imapSession()],
            [['tls' => true], ['send' => self::GREETING]],
        ], self::tls() + $low + ['method' => STREAM_CRYPTO_METHOD_TLSv1_1_SERVER]);
        $client = new ImapEngineClient(new AddressGuard(fn () => ['127.0.0.1']), ['cafile' => self::$pki['ca']] + $low);

        $this->assertFailure('tls_failed', fn () => $client->connect($this->target($server->port(), encryption: 'starttls'), 5, microtime(true) + 10));
        $this->assertFailure('tls_failed', fn () => $client->connect($this->target($server->port()), 5, microtime(true) + 10));

        $context = stream_context_create(['ssl' => ['cafile' => self::$pki['ca'], 'peer_name' => 'mail.example.test', 'crypto_method' => STREAM_CRYPTO_METHOD_TLS_CLIENT] + $low]);
        $control = stream_socket_client('ssl://127.0.0.1:'.$server->port(), $errno, $errstr, 5, STREAM_CLIENT_CONNECT, $context);
        $this->assertIsResource($control, 'Control: with these options and without the rule of the adapter the server is reachable.');
        $this->assertSame('TLSv1.1', stream_get_meta_data($control)['crypto']['protocol'] ?? null);
        fclose($control);

        $this->assertSame(['TAG1 STARTTLS'], $server->received(), 'No LOGIN over TLS 1.1 (P0-T3).');
    }

    public function test_a_server_sending_one_byte_at_a_time_or_staying_silent_ends_at_the_absolute_deadline(): void
    {
        $server = $this->server([
            [['dribble' => '* OK this greeting never ends with a line break', 'every' => 0.2]],
            [['send' => self::GREETING], ['read' => true, 'reply' => "{tag} OK logged in\r\n"], ['read' => true, 'reply' => "* LIST () \"/\" {40}\r\n"], ['dribble' => str_repeat('x', 40), 'every' => 0.2]],
            [['send' => self::GREETING], ['sleep' => 10]],
        ]);
        $client = $this->client(['mail.example.test' => ['127.0.0.1']]);

        $started = microtime(true);
        $this->assertFailure('timeout', fn () => $client->connect($this->target($server->port(), encryption: 'none'), 5, $started + 1.5));
        $this->assertLessThan(3.0, microtime(true) - $started, 'A line without CRLF sent byte by byte ends at the deadline (P0-T5).');

        $started = microtime(true);
        $client->connect($this->target($server->port(), encryption: 'none'), 5, $started + 3.0);
        $this->assertFailure('timeout', fn () => $client->folders());
        $this->assertLessThan(4.5, microtime(true) - $started, 'A literal sent byte by byte ends at the deadline (P0-T5).');
        $this->assertNoConnection($client);

        $started = microtime(true);
        $this->assertFailure('timeout', fn () => $client->connect($this->target($server->port(), encryption: 'none'), 5, $started + 1.5));
        $this->assertLessThan(3.0, microtime(true) - $started, 'A silent server ends at the deadline, not after default_socket_timeout.');
    }

    public function test_the_next_address_is_tried_only_when_the_socket_cannot_connect(): void
    {
        $server = $this->server([[['tls' => true], ['send' => self::GREETING], self::imapSession()]]);
        $client = $this->client(['mail.example.test' => ['127.0.0.2', '127.0.0.1']]);
        $this->assertSame('loopback', $client->connect($this->target($server->port()), 5, microtime(true) + 10), 'A refused first address is skipped (P0-T6).');
        $client->close();
        $this->assertSame(1, $server->connections());

        $wrong = $this->server([[['tls' => true], ['send' => self::GREETING], self::imapSession()]], ['local_cert' => self::$pki['other']]);
        try {
            $second = $this->server([[['tls' => true], ['send' => self::GREETING], self::imapSession()]], self::tls(), '127.0.0.3', $wrong->port());
        } catch (\RuntimeException) {
            $this->markTestSkipped('The port of the first server is taken on 127.0.0.3.');
        }
        $this->assertFailure('tls_failed', fn () => $this->client(['mail.example.test' => ['127.0.0.1', '127.0.0.3']])->connect($this->target($wrong->port()), 5, microtime(true) + 10));
        $this->assertSame(0, $second->connections(), 'A failed TLS check never moves on to the next address (P0-T6).');

        $this->assertFailure('connect_failed', fn () => $this->client(['mail.example.test' => ['127.0.0.2', '127.0.0.4']])->connect($this->target($server->port()), 5, microtime(true) + 10));
    }

    public function test_a_silent_address_costs_at_most_the_connect_timeout_and_the_deadline_ends_every_attempt(): void
    {
        $silent = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['socket' => ['backlog' => 0]]));
        $this->assertIsResource($silent);
        $name = (string) stream_socket_get_name($silent, false);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        $queued = stream_socket_client('tcp://'.$name, $errno, $errstr, 1);
        $client = $this->client(['mail.example.test' => ['127.0.0.1', '127.0.0.5']]);

        try {
            $started = microtime(true);
            $this->assertFailure('connect_failed', fn () => $client->connect($this->target($port, encryption: 'none'), 1, $started + 10), class: 'loopback');
            $this->assertGreaterThan(0.9, microtime(true) - $started, 'The full queue of the first address drops the connection (P0-T6).');
            $this->assertLessThan(2.5, microtime(true) - $started, 'One address waits at most the connect timeout, then the next one is tried.');

            $started = microtime(true);
            $this->assertFailure('timeout', fn () => $client->connect($this->target($port, encryption: 'none'), 30, $started + 1.0));
            $this->assertLessThan(2.0, microtime(true) - $started, 'The connect timeout of one address is capped by the deadline.');

            $this->assertFailure('timeout', fn () => $client->connect($this->target($port, encryption: 'none'), 5, microtime(true) - 1), class: 'loopback');
        } finally {
            if (is_resource($queued)) {
                fclose($queued);
            }
            fclose($silent);
        }
    }

    public function test_a_refused_login_is_login_failed_and_a_bad_greeting_or_a_closed_connection_is_connect_failed(): void
    {
        $server = $this->server([
            [['send' => self::GREETING], ['read' => true, 'reply' => "{tag} NO [AUTHENTICATIONFAILED] invalid\r\n"]],
            [['send' => self::GREETING], ['read' => true, 'reply' => "{tag} BAD invalid characters\r\n"]],
            [['send' => "* BYE too many connections\r\n"]],
            [],
        ]);
        $client = $this->client(['mail.example.test' => ['127.0.0.1']]);

        foreach (['login_failed', 'login_failed', 'connect_failed', 'connect_failed'] as $code) {
            $this->assertFailure($code, fn () => $client->connect($this->target($server->port(), encryption: 'none'), 5, microtime(true) + 5));
            $this->assertNoConnection($client);
        }
    }

    public function test_the_client_never_connects_again_after_close(): void
    {
        $server = $this->server([[['send' => self::GREETING], self::imapSession()]]);
        $client = $this->client(['mail.example.test' => ['127.0.0.1']]);
        $client->connect($this->target($server->port(), encryption: 'none'), 5, microtime(true) + 10);
        $client->close();

        $this->assertNoConnection($client);
        $this->assertSame(1, $server->connections(), 'Nothing reconnects after the logout (P0-T2).');
    }

    public function test_unencrypted_only_to_this_machine_and_private_addresses_only_with_the_option(): void
    {
        $server = $this->server([[['send' => self::GREETING], self::imapSession()]]);
        $dns = ['mail.example.test' => ['127.0.0.1']];
        $client = new ImapEngineClient(new AddressGuard(function (string $host) use (&$dns): array {
            return $dns[$host] ?? [];
        }));

        $this->assertTrue((new AddressGuard(fn (string $host) => $dns[$host] ?? []))->checkHost('mail.example.test', $server->port(), true)['ok'], 'When the mailbox was saved, the name pointed to this machine.');
        $dns = ['mail.example.test' => ['93.184.216.34']];
        $this->assertFailure('insecure_remote', fn () => $client->connect($this->target($server->port(), encryption: 'none'), 5, microtime(true) + 5), class: 'public');
        $dns = ['mail.example.test' => ['127.0.0.1', '93.184.216.34']];
        $this->assertFailure('insecure_remote', fn () => $client->connect($this->target($server->port(), encryption: 'none'), 5, microtime(true) + 5), class: 'public');
        $dns = ['mail.example.test' => ['127.0.0.1']];
        $this->assertFailure('blocked_address', fn () => $client->connect($this->target($server->port(), private: false), 5, microtime(true) + 5), class: 'loopback');
        $dns = ['mail.example.test' => ['169.254.169.254']];
        $this->assertFailure('blocked_address', fn () => $client->connect($this->target($server->port()), 5, microtime(true) + 5), class: null);
        $dns = [];
        $this->assertFailure('connect_failed', fn () => $client->connect($this->target($server->port()), 5, microtime(true) + 5), class: null);
        $this->assertFailure('login_failed', fn () => $client->connect(new MailboxTarget('127.0.0.1', $server->port(), 'none', true, "probe\r\n@example.test", self::PASSWORD), 5, microtime(true) + 5), class: null);
        $this->assertFailure('login_failed', fn () => $client->connect(new MailboxTarget('127.0.0.1', $server->port(), 'none', true, 'probe@example.test', "heslo\x01"), 5, microtime(true) + 5), class: null);
        $this->assertSame(0, $server->connections(), 'Nothing was sent to the server.');

        $this->assertSame('loopback', $client->connect(new MailboxTarget('127.0.0.1', $server->port(), 'none', true, 'probe@example.test', self::PASSWORD), 5, microtime(true) + 5));
        $client->close();
    }

    public function test_folder_commands_select_search_size_move_mark_seen_and_create_without_ever_deleting(): void
    {
        $server = $this->server([[['send' => self::GREETING], self::imapSession([
            '/^STATUS "Missing"/' => "{tag} NO [NONEXISTENT] no such mailbox\r\n",
            '/^SELECT "INBOX"/' => "* 3 EXISTS\r\n* OK [UIDVALIDITY 1700000000] ok\r\n{tag} OK [READ-WRITE] selected\r\n",
            '/^UID SEARCH SINCE 19-Nov-2026$/' => "* SEARCH 9 3 7 3\r\n{tag} OK searched\r\n",
            '/^UID FETCH 7 \(RFC822\.SIZE\)$/' => "* 2 FETCH (UID 7 RFC822.SIZE 2048)\r\n{tag} OK fetched\r\n",
            '/^UID FETCH 8 \(RFC822\.SIZE\)$/' => "{tag} OK nothing\r\n",
            '/^UID MOVE 9 /' => "{tag} NO [CANNOT] no permission\r\n",
            '/^UID MOVE 7 "Contexico\/Processed"$/' => "* OK [COPYUID 1 7 1] moved\r\n* 2 EXPUNGE\r\n{tag} OK moved\r\n",
            '/^UID STORE 3 \+FLAGS\.SILENT \(\\\\Seen\)$/' => "{tag} OK stored\r\n",
            '/^CREATE "Contexico\/Zpracov&AOE-no"$/' => "{tag} OK created\r\n",
        ])]]);
        $client = $this->client(['mail.example.test' => ['127.0.0.1']]);
        $client->connect($this->target($server->port(), encryption: 'none'), 5, microtime(true) + 10);

        $this->assertFailure('folder_missing', fn () => $client->status('Missing'));
        $this->assertSame(['IMAP4REV1', 'MOVE', 'UIDPLUS'], $client->capabilities(), 'A refused command keeps the session open.');
        $this->assertNoSelection(fn () => $client->size(7));
        $this->assertSame([3, 7, 9], $client->uidsSince('INBOX', CarbonImmutable::parse('2026-11-19 23:59:00')));
        $this->assertSame(2048, $client->size(7));
        $this->assertNull($client->size(8), 'A UID the server no longer has.');
        $this->assertFailure('action_failed', fn () => $client->move(9, 'Contexico/Processed'));
        $client->move(7, 'Contexico/Processed');
        $client->markSeen(3);
        $client->createFolder('Contexico/Zpracováno');
        foreach (['INBOX', 'inbox'] as $watched) {
            $this->assertFailure('invalid_folder', fn () => $client->move(7, $watched), 'Moving into the watched folder would take the message again.');
        }
        foreach (["a\r\nb", "x\0y", str_repeat('ř', 256), "\xC3\x28"] as $invalid) {
            $this->assertFailure('invalid_folder', fn () => $client->status($invalid));
            $this->assertFailure('invalid_folder', fn () => $client->uidsSince($invalid, CarbonImmutable::now()));
            $this->assertFailure('invalid_folder', fn () => $client->createFolder($invalid));
        }
        $client->close();

        $received = $server->received();
        $this->assertSame([
            'TAG1 LOGIN "probe@example.test" "'.self::PASSWORD.'"', 'TAG2 STATUS "Missing" (UIDNEXT UIDVALIDITY)', 'TAG3 CAPABILITY', 'TAG4 SELECT "INBOX"',
            'TAG5 UID SEARCH SINCE 19-Nov-2026', 'TAG6 UID FETCH 7 (RFC822.SIZE)', 'TAG7 UID FETCH 8 (RFC822.SIZE)', 'TAG8 UID MOVE 9 "Contexico/Processed"',
            'TAG9 UID MOVE 7 "Contexico/Processed"', 'TAG10 UID STORE 3 +FLAGS.SILENT (\\Seen)', 'TAG11 CREATE "Contexico/Zpracov&AOE-no"', 'TAG12 LOGOUT',
        ], $received);
        $this->assertDoesNotMatchRegularExpression('/EXPUNGE|COPY|Deleted|\bBODY\[/i', implode("\n", $received), 'Nothing is ever deleted, copied or read without PEEK.');
    }

    public function test_a_server_without_move_gets_no_command_at_all_for_a_move(): void
    {
        $server = $this->server([[['send' => self::GREETING], self::imapSession([
            '/^CAPABILITY/i' => "* CAPABILITY IMAP4rev1 UIDPLUS move\r\n{tag} OK done\r\n",
            '/^SELECT "INBOX"/' => "{tag} OK [READ-WRITE] selected\r\n",
            '/^UID SEARCH SINCE/' => "* SEARCH 5\r\n{tag} OK searched\r\n",
            '/^UID STORE 5 /' => "{tag} OK stored\r\n",
        ])]]);
        $client = $this->client(['mail.example.test' => ['127.0.0.1']]);
        $client->connect($this->target($server->port(), encryption: 'none'), 5, microtime(true) + 10);
        $client->uidsSince('INBOX', CarbonImmutable::parse('2026-11-19'));

        $this->assertFailure('action_failed', fn () => $client->move(5, 'Contexico/Processed'), 'Only an exact MOVE counts, as in the library; with UIDPLUS alone the library would copy and flag the original for removal (P0-T13).');
        $client->markSeen(5);
        $client->close();

        $this->assertSame(['TAG1 LOGIN "probe@example.test" "'.self::PASSWORD.'"', 'TAG2 SELECT "INBOX"', 'TAG3 UID SEARCH SINCE 19-Nov-2026', 'TAG4 CAPABILITY', 'TAG5 UID STORE 5 +FLAGS.SILENT (\\Seen)', 'TAG6 LOGOUT'], $server->received());
    }

    public function test_a_line_longer_than_eight_mebibytes_ends_the_connection(): void
    {
        $server = $this->server([[['send' => self::GREETING], ['read' => true, 'reply' => "{tag} OK logged in\r\n"], ['read' => true, 'reply' => '* LIST () "/" '], ['flood' => 9 * 1024 * 1024]]]);
        $client = $this->client(['mail.example.test' => ['127.0.0.1']]);
        $client->connect($this->target($server->port(), encryption: 'none'), 5, microtime(true) + 20);

        $this->assertFailure('server_error', fn () => $client->folders());
        $this->assertNoConnection($client);
    }

    public function test_a_literal_longer_than_the_largest_message_ends_the_connection_before_it_is_read(): void
    {
        $login = [['send' => self::GREETING], ['read' => true, 'reply' => "{tag} OK logged in\r\n"]];
        $announced = fn (int $size): array => [...$login, ['read' => true, 'reply' => "* LIST () \"/\" {{$size}}\r\n"], ['read' => true]];
        $sent = fn (int $size): array => [...$login, ['read' => true, 'reply' => "* LIST () \"/\" {{$size}}\r\n"], ['flood' => $size], ['send' => "\r\nTAG2 OK done\r\n"], self::imapSession()];
        $server = $this->server([$announced(8 * 1024 * 1024 + 1), $sent(8 * 1024 * 1024), $sent(9 * 1024 * 1024), $announced(9 * 1024 * 1024 + 1)]);
        $client = $this->client(['mail.example.test' => ['127.0.0.1']]);

        config(['contexico.mail.message_max_bytes' => 1024]);
        $client->connect($this->target($server->port(), encryption: 'none'), 5, microtime(true) + 8);
        $started = microtime(true);
        $this->assertFailure('server_error', fn () => $client->folders(), 'A literal past 8 MiB, the least limit, is refused when it is announced.');
        $this->assertLessThan(3, microtime(true) - $started, 'Nothing of the literal is waited for.');
        $this->assertNoConnection($client);

        $client->connect($this->target($server->port(), encryption: 'none'), 5, microtime(true) + 20);
        $this->assertSame([], $client->folders(), 'A literal of 8 MiB is read even with a smaller message limit (the name is no folder).');
        $client->close();

        config(['contexico.mail.message_max_bytes' => 9 * 1024 * 1024]);
        $client->connect($this->target($server->port(), encryption: 'none'), 5, microtime(true) + 20);
        $this->assertSame([], $client->folders(), 'The limit follows message_max_bytes.');
        $client->close();

        $client->connect($this->target($server->port(), encryption: 'none'), 5, microtime(true) + 8);
        $this->assertFailure('server_error', fn () => $client->folders(), 'A literal past message_max_bytes is refused.');
        $this->assertNoConnection($client);
        $this->assertSame(4, $server->connections());
    }

    public function test_the_answer_to_one_command_never_takes_more_than_the_longest_literal_and_line_together(): void
    {
        $size = 6 * 1024 * 1024;
        $literals = fn (int $count): array => array_merge(...array_fill(0, $count, [['send' => "* LIST () \"/\" {{$size}}\r\n"], ['flood' => $size], ['send' => "\r\n"]]));
        $server = $this->server([
            [['send' => self::GREETING], ['read' => true, 'reply' => "{tag} OK logged in\r\n"], ['read' => true], ...$literals(3), ['read' => true]],
            [['send' => self::GREETING], ['read' => true, 'reply' => "{tag} OK logged in\r\n"], ['read' => true], ...$literals(2), ['send' => "TAG2 OK done\r\n"], ['read' => true], ...$literals(2), ['send' => "TAG3 OK done\r\n"], self::imapSession()],
        ]);
        $client = $this->client(['mail.example.test' => ['127.0.0.1']]);
        config(['contexico.mail.message_max_bytes' => 1024]);

        $client->connect($this->target($server->port(), encryption: 'none'), 5, microtime(true) + 10);
        $this->assertFailure('server_error', fn () => $client->folders(), 'Three literals of 6 MiB pass 8 MiB + 8 MiB for one command.');
        $this->assertNoConnection($client);

        $client->connect($this->target($server->port(), encryption: 'none'), 5, microtime(true) + 30);
        $this->assertSame([], $client->folders());
        $this->assertSame([], $client->folders(), 'Every command has its own limit.');
        $client->close();
    }

    public function test_a_flood_of_short_lines_or_one_long_line_ends_with_server_error_before_the_memory_runs_out(): void
    {
        $flood = str_repeat("* LIST () \"/\" x\r\n", 200000);
        $long = '* SEARCH '.str_repeat('1 ', 2 * 1024 * 1024)."1\r\n";
        $this->assertLessThan(4 * 1024 * 1024, strlen($flood), 'Within the limit of one answer (8 MiB + 8 MiB): only the memory can stop it.');
        $this->assertLessThan(8 * 1024 * 1024, strlen($long), 'Within the limit of one line (8 MiB).');
        $login = [['send' => self::GREETING], ['read' => true, 'reply' => "{tag} OK logged in\r\n"]];
        $server = $this->server([
            [...$login, ['read' => true, 'reply' => $flood."{tag} OK done\r\n"], ['read' => true]],
            [...$login, ['read' => true, 'reply' => "{tag} OK [READ-WRITE] selected\r\n"], ['read' => true, 'reply' => $long."{tag} OK searched\r\n"], ['read' => true]],
            [['send' => self::GREETING], self::imapSession()],
        ]);
        $client = $this->client(['mail.example.test' => ['127.0.0.1']]);
        $memoryLimit = (string) ini_get('memory_limit');
        ini_set('memory_limit', '-1');

        try {
            config(['contexico.mail.memory_ceiling_bytes' => memory_get_usage(true) + 8 * 1024 * 1024]);
            $client->connect($this->target($server->port(), encryption: 'none'), 5, microtime(true) + 20);
            $this->assertFailure('server_error', fn () => $client->folders(), '200 000 short lines are parsed into about forty times their bytes.');
            $this->assertNoConnection($client);

            gc_collect_cycles();
            config(['contexico.mail.memory_ceiling_bytes' => memory_get_usage(true) + 8 * 1024 * 1024]);
            $client->connect($this->target($server->port(), encryption: 'none'), 5, microtime(true) + 20);
            $this->assertFailure('server_error', fn () => $client->uidsSince('INBOX', CarbonImmutable::parse('2026-11-19')), 'One long line is read piece by piece, so the memory is checked while it is parsed.');
            $this->assertNoConnection($client);

            gc_collect_cycles();
            config(['contexico.mail.memory_ceiling_bytes' => memory_get_usage(true) + 8 * 1024 * 1024]);
            $client->connect($this->target($server->port(), encryption: 'none'), 5, microtime(true) + 10);
            $this->assertSame(['INBOX', 'Faktury/Přijaté', 'A&B'], $client->folders(), 'Usual answers stay far below the ceiling.');
            $client->close();
        } finally {
            ini_set('memory_limit', $memoryLimit);
        }
        $this->assertSame(3, $server->connections());
    }

    public function test_an_answer_nested_too_deep_ends_with_server_error_instead_of_ending_the_process(): void
    {
        $max = ImapEngineClient::MAX_NESTING;
        $nested = fn (int $depth, string $open = '(', string $close = ')'): string => str_repeat($open, $depth).str_repeat($close, $depth);
        $name = 'Faktury '.str_repeat('(', 200).' [ \\"';
        $folders = "* LIST (\\HasNoChildren) \"/\" \"INBOX\"\r\n* LIST () \"/\" \"".addcslashes($name, '"\\')."\"\r\n";
        $login = [['send' => self::GREETING], ['read' => true, 'reply' => "{tag} OK logged in\r\n"]];
        $listed = fn (string $answer): array => [...$login, ['read' => true, 'reply' => $answer."{tag} OK done\r\n"], ['read' => true]];
        $server = $this->server([
            [['send' => self::GREETING], self::imapSession(['/^LIST "" "\*"$/' => '* 1 FETCH '.$nested($max)."\r\n* 2 FETCH ".$nested($max, '[', ']')."\r\n".$folders."{tag} OK done\r\n"])],
            $listed('* 1 FETCH '.$nested($max + 1)."\r\n".$folders),
            $listed('* 1 FETCH '.str_repeat("(\r\n", $max + 1).str_repeat(')', $max + 1)."\r\n".$folders),
            [['send' => '* OK '.$nested(20000)."\r\n"], ['read' => true]],
            [['send' => '* OK '.$nested(20000, '[', ']')."\r\n"], ['read' => true]],
            $listed('* LIST () "/" '.$nested(20000)."\r\n"),
            $listed('* LIST () "/" '.$nested(20000, '[', ']')."\r\n"),
        ]);
        $client = $this->client(['mail.example.test' => ['127.0.0.1']]);

        $client->connect($this->target($server->port(), encryption: 'none'), 5, microtime(true) + 10);
        $this->assertSame(['INBOX', $name], $client->folders(), 'Nesting up to the limit parses; brackets and quotes inside a quoted name are no nesting.');
        $client->close();

        foreach (['One level past the limit.', 'One level past the limit, one level per line.'] as $case) {
            $client->connect($this->target($server->port(), encryption: 'none'), 5, microtime(true) + 10);
            $this->assertFailure('server_error', fn () => $client->folders(), $case);
            $this->assertNoConnection($client);
        }
        foreach (['parentheses', 'brackets'] as $case) {
            $this->assertFailure('server_error', fn () => $client->connect($this->target($server->port(), encryption: 'none'), 5, microtime(true) + 10), "A greeting of 20,000 nested $case.", 'loopback');
            $this->assertNoConnection($client);
        }
        foreach (['parentheses', 'brackets'] as $case) {
            $client->connect($this->target($server->port(), encryption: 'none'), 5, microtime(true) + 10);
            $this->assertFailure('server_error', fn () => $client->folders(), "A list of 20,000 nested $case.");
            $this->assertNoConnection($client);
        }
        $this->assertSame(7, $server->connections());
    }

    public function test_a_long_search_line_split_into_pieces_still_gives_the_right_uids(): void
    {
        $uids = range(100000000, 100030000);
        $line = '* SEARCH '.implode(' ', array_reverse($uids))."\r\n";
        $stream = (new ReflectionMethod(ImapEngineClient::class, 'stream'))->invoke($this->client([]), '127.0.0.1', 'mail.example.test', false, 5, microtime(true) + 10);
        $piece = (int) (new ReflectionClassConstant($stream, 'PIECE_BYTES'))->getValue();
        $this->assertGreaterThan(3 * $piece, strlen($line), 'The line comes in at least four pieces.');
        $this->assertTrue(ctype_digit($line[$piece - 1].$line[$piece]) && ctype_digit($line[2 * $piece - 1].$line[2 * $piece]), 'The pieces split UIDs in the middle.');

        $server = $this->server([[['send' => self::GREETING], self::imapSession([
            '/^SELECT "INBOX"/' => "{tag} OK [READ-WRITE] selected\r\n",
            '/^UID SEARCH SINCE 19-Nov-2026$/' => $line."{tag} OK searched\r\n",
        ])]]);
        $client = $this->client(['mail.example.test' => ['127.0.0.1']]);
        $client->connect($this->target($server->port(), encryption: 'none'), 5, microtime(true) + 10);

        $this->assertSame($uids, $client->uidsSince('INBOX', CarbonImmutable::parse('2026-11-19')));
        $this->assertSame(['INBOX', 'Faktury/Přijaté', 'A&B'], $client->folders(), 'The session goes on after the long line.');
        $client->close();
    }

    public function test_the_memory_ceiling_is_three_quarters_of_memory_limit_or_the_configured_value_without_one(): void
    {
        $ceiling = new ReflectionMethod(ImapEngineClient::class, 'memoryCeiling');
        $this->assertSame(512 * 1024 * 1024, config('contexico.mail.memory_ceiling_bytes'), 'The default without memory_limit.');
        config(['contexico.mail.memory_ceiling_bytes' => 123456789]);

        $this->assertSame(100663296, $ceiling->invoke(null, '128M'));
        $this->assertSame(805306368, $ceiling->invoke(null, '1G'));
        $this->assertSame(100663296, $ceiling->invoke(null, '134217728'));
        $this->assertSame(123456789, $ceiling->invoke(null, '-1'), 'Without memory_limit the configured value counts.');
    }

    public function test_a_broken_answer_closes_the_connection(): void
    {
        $server = $this->server([
            [['send' => self::GREETING], self::imapSession(['/^STATUS "INBOX"/' => "* STATUS \"INBOX\" (UIDNEXT 5)\r\n{tag} OK status\r\n"])],
            [['send' => self::GREETING], ['read' => true, 'reply' => "{tag} OK logged in\r\n"], ['read' => true, 'reply' => "* LIST () \"/\" {40}\r\nshort"], ['close' => true]],
            [['send' => self::GREETING], self::imapSession(['/^SELECT "INBOX"/' => "{tag} OK [READ-WRITE] selected\r\n", '/^UID SEARCH/' => "* SEARCH 1\r\n{tag} OK searched\r\n"])],
        ]);
        $client = $this->client(['mail.example.test' => ['127.0.0.1']]);

        $client->connect($this->target($server->port(), encryption: 'none'), 5, microtime(true) + 10);
        $this->assertFailure('server_error', fn () => $client->status('INBOX'), 'A STATUS without UIDVALIDITY.');
        $this->assertNoConnection($client);

        $client->connect($this->target($server->port(), encryption: 'none'), 5, microtime(true) + 10);
        $this->assertFailure('server_error', fn () => $client->folders(), 'A literal cut off by the end of the connection.');
        $this->assertNoConnection($client);

        $client->connect($this->target($server->port(), encryption: 'none'), 5, microtime(true) + 10);
        $client->uidsSince('INBOX', CarbonImmutable::parse('2026-11-19'));
        foreach ([0, 0x100000000] as $uid) {
            try {
                $client->size($uid);
                $this->fail('Only positive 32-bit UIDs go into a command.');
            } catch (LogicException $e) {
                $this->assertSame('A UID is a positive 32-bit number.', $e->getMessage());
            }
        }
        $client->close();
        $this->assertSame(['TAG1 LOGIN "probe@example.test" "'.self::PASSWORD.'"', 'TAG2 SELECT "INBOX"', 'TAG3 UID SEARCH SINCE 19-Nov-2026', 'TAG4 LOGOUT'], array_slice($server->received(), -4));
    }

    public function test_a_closed_stream_reads_and_writes_nothing_and_close_never_throws(): void
    {
        $client = $this->client([]);
        $stream = (new ReflectionMethod(ImapEngineClient::class, 'stream'))->invoke($client, '127.0.0.1', 'mail.example.test', false, 5, microtime(true) + 10);
        $this->assertInstanceOf(ImapStream::class, $stream);
        $this->assertFalse($stream->fgets());
        $this->assertSame('', $stream->read(10));
        $this->assertFalse($stream->fwrite("TAG1 NOOP\r\n"));

        $broken = new class extends Mailbox
        {
            public function disconnect(): void
            {
                throw new \Error('The library failed while logging out.');
            }
        };
        (new ReflectionProperty(ImapEngineClient::class, 'mailbox'))->setValue($client, $broken);
        $client->close();
        $this->assertNoConnection($client);
    }

    public function test_every_command_about_a_message_needs_a_connection_and_a_selected_folder(): void
    {
        $client = $this->client([]);
        $part = new MessagePart('2', 'text/html');

        foreach (['headers' => [1], 'structure' => [1], 'size' => [1], 'savePart' => [1, $part, sys_get_temp_dir().'/never', 10], 'referencedContentIds' => [1, $part, 10], 'processedFolder' => [null], 'move' => [1, 'Archiv'], 'markSeen' => [1]] as $method => $arguments) {
            try {
                $client->{$method}(...$arguments);
                $this->fail("$method() ran without a connection.");
            } catch (LogicException $e) {
                $this->assertContains($e->getMessage(), ['The mailbox is not connected.', 'No folder is selected: call uidsSince() first.'], $method);
            }
        }
        $this->assertFileDoesNotExist(sys_get_temp_dir().'/never');
    }

    /**
     * The usual answers of a logged-in session; $rules come first.
     *
     * @param  array<string, string>  $rules
     * @return array{serve: array<string, string>}
     */
    private static function imapSession(array $rules = []): array
    {
        return ['serve' => $rules + [
            '/^LOGIN /i' => "{tag} OK logged in\r\n",
            '/^CAPABILITY/i' => "* CAPABILITY IMAP4rev1 MOVE UIDPLUS\r\n{tag} OK done\r\n",
            '/^LIST "" ""$/' => "* LIST (\\Noselect) \"/\" \"\"\r\n{tag} OK done\r\n",
            '/^LIST "" "\*"$/' => "* LIST (\\HasNoChildren) \"/\" \"INBOX\"\r\n* LIST (\\HasNoChildren) \"/\" \"Faktury/P&AVk-ijat&AOk-\"\r\n"
                ."* LIST (\\Noselect \\HasChildren) \"/\" \"Archiv\"\r\n* LIST () \"/\" {7}\r\nBad\x01one\r\n* LIST () \"/\" \"A&-B\"\r\n* LIST () \"/\" \"INBOX\"\r\n{tag} OK done\r\n",
            '/^STATUS "INBOX" \(UIDNEXT UIDVALIDITY\)$/' => "* STATUS \"INBOX\" (UIDNEXT 42 UIDVALIDITY 1700000000)\r\n{tag} OK status\r\n",
            '/^STATUS "Faktury\/P&AVk-ijat&AOk-"/' => "* STATUS \"Faktury/P&AVk-ijat&AOk-\" (uidvalidity 7 uidnext 3)\r\n{tag} OK status\r\n",
        ]];
    }

    /**
     * Server options with the certificate for mail.example.test.
     *
     * @return array<string, mixed>
     */
    private static function tls(): array
    {
        return ['local_cert' => self::$pki['mail']];
    }

    /**
     * Starts a scripted server that tearDown() stops.
     *
     * @param  list<list<array<string, mixed>>>  $connections
     * @param  array<string, mixed>|null  $tls
     */
    private function server(array $connections, ?array $tls = null, string $address = '127.0.0.1', int $port = 0): ScriptedImapServer
    {
        $server = ScriptedImapServer::start($connections, $tls ?? self::tls(), $address, $port);
        $this->servers[] = $server;

        return $server;
    }

    /**
     * The real adapter with a fixed resolver and the test CA.
     *
     * @param  array<string, list<string>>  $dns
     */
    private function client(array $dns, bool $trusted = true): ImapEngineClient
    {
        return new ImapEngineClient(new AddressGuard(fn (string $host): array => $dns[$host] ?? []), $trusted ? ['cafile' => self::$pki['ca']] : []);
    }

    /**
     * A target on the scripted server.
     */
    private function target(int $port, string $host = 'mail.example.test', string $encryption = 'ssl', bool $private = true): MailboxTarget
    {
        return new MailboxTarget($host, $port, $encryption, $private, 'probe@example.test', self::PASSWORD);
    }

    /**
     * Asserts that $call fails with the MailboxException $code (and the address class, when given).
     */
    private function assertFailure(string $code, callable $call, string $message = '', string|false|null $class = false): void
    {
        try {
            $call();
            $this->fail("Expected the failure $code. $message");
        } catch (MailboxException $e) {
            $this->assertSame($code, $e->error, $message);
            $this->assertSame($code, $e->getMessage(), 'The message is only the code.');
            $this->assertNull($e->getPrevious(), 'The exception of the library is never kept.');
            if ($class !== false) {
                $this->assertSame($class, $e->addressClass);
            }
        }
    }

    /**
     * Asserts that the client has no open connection (a session call is a LogicException).
     */
    private function assertNoConnection(ImapEngineClient $client): void
    {
        try {
            $client->folders();
            $this->fail('The client still has a connection.');
        } catch (LogicException $e) {
            $this->assertSame('The mailbox is not connected.', $e->getMessage());
        }
    }

    /**
     * Asserts that a command about one message needs a selected folder.
     */
    private function assertNoSelection(callable $call): void
    {
        try {
            $call();
            $this->fail('A message command ran without a selected folder.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('No folder is selected', $e->getMessage());
        }
    }
}
