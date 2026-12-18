<?php

namespace Tests\Support;

use RuntimeException;
use Throwable;

/**
 * A small IMAP server for the socket tests of the adapter (milestone 30, P0-T18): stream_socket_server on a loopback
 * address in a PHP subprocess (proc_open, no shell, no Node), started and stopped by the test itself. Every accepted
 * connection runs its own list of steps; the server records what it received in a log the test reads.
 *
 * Steps (one key each, run in order):
 * - `send` => bytes; `dribble` => bytes sent one at a time with `every` seconds between them; `flood` => that many
 *   bytes of `x` without a line end; `sleep` => seconds of silence;
 * - `read` => true reads one command line, `reply` is sent after it (`{tag}` = the tag of the command, `{previous}` =
 *   the tag of the line the step before read, for the answer to an empty line that ends a challenge);
 * - `tls` => true starts TLS on the connection with the ssl options of start() (`method` = the server crypto method);
 * - `serve` => [regex => reply] answers command after command (regex against the command without its tag, first match
 *   wins, otherwise BAD) until LOGOUT or the end of the connection;
 * - `close` => true closes the connection.
 * Connections beyond the list are closed right away.
 */
final class ScriptedImapServer
{
    /**
     * The longest a server lives; no socket test needs more.
     */
    public const MAX_LIFETIME_SECONDS = 600;

    /**
     * @param  resource  $process
     * @param  array<int, resource>  $pipes
     */
    private function __construct(private readonly string $dir, private $process, private array $pipes, private readonly int $port) {}

    /**
     * Starts the server and waits until it listens.
     *
     * @param  list<list<array<string, mixed>>>  $connections  the steps of the first, second, ... accepted connection
     * @param  array<string, mixed>  $tls  ssl context options for the step `tls` (local_cert, security_level, method ...)
     * @param  int  $port  0 = any free port
     */
    public static function start(array $connections, array $tls = [], string $address = '127.0.0.1', int $port = 0): self
    {
        $dir = sys_get_temp_dir().'/contexico-imap-'.bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        file_put_contents($dir.'/config.json', json_encode(['connections' => $connections, 'tls' => $tls, 'address' => $address, 'port' => $port, 'log' => $dir.'/events.jsonl'], JSON_THROW_ON_ERROR));

        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-r', 'require $argv[1]; Tests\Support\ScriptedImapServer::serve($argv[2]);', dirname(__DIR__, 2).'/vendor/autoload.php', $dir.'/config.json'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $dir.'/stderr.log', 'a']],
            $pipes,
        );
        if (! is_resource($process)) {
            throw new RuntimeException('The scripted IMAP server could not be started.');
        }

        $read = [$pipes[1]];
        $write = $except = null;
        $line = stream_select($read, $write, $except, 10) > 0 ? fgets($pipes[1]) : false;
        $server = new self($dir, $process, $pipes, is_string($line) && preg_match('/^READY (\d+)/', $line, $m) === 1 ? (int) $m[1] : 0);
        if ($server->port === 0) {
            $error = (string) @file_get_contents($dir.'/stderr.log');
            $server->stop();

            throw new RuntimeException('The scripted IMAP server did not start: '.$error);
        }

        return $server;
    }

    /**
     * The port the server listens on.
     */
    public function port(): int
    {
        return $this->port;
    }

    /**
     * The command lines the server received (without CRLF), after every accepted connection has ended or after
     * $wait seconds.
     *
     * @return list<string>
     */
    public function received(float $wait = 3.0): array
    {
        return array_values(array_map(fn (array $event): string => (string) $event['v'], array_filter($this->events($wait), fn (array $event): bool => $event['e'] === 'line')));
    }

    /**
     * How many connections the server accepted.
     */
    public function connections(float $wait = 3.0): int
    {
        return count(array_filter($this->events($wait), fn (array $event): bool => $event['e'] === 'accept'));
    }

    /**
     * The log of the server: accept, line, tls, error and closed events per connection.
     *
     * @return list<array{c: int, e: string, v: string}>
     */
    public function events(float $wait = 3.0): array
    {
        $until = microtime(true) + $wait;
        do {
            $events = [];
            foreach (@file($this->dir.'/events.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $event = json_decode($line, true);
                if (is_array($event)) {
                    $events[] = ['c' => (int) $event['c'], 'e' => (string) $event['e'], 'v' => (string) $event['v']];
                }
            }
            $open = count(array_filter($events, fn (array $event): bool => $event['e'] === 'accept')) - count(array_filter($events, fn (array $event): bool => $event['e'] === 'closed'));
            if ($open === 0) {
                return $events;
            }
            usleep(20000);
        } while (microtime(true) < $until);

        return $events;
    }

    /**
     * Stops the server and removes its files.
     */
    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process, 9);
            foreach ($this->pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_close($this->process);
        }
        foreach (glob($this->dir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }

    /**
     * The server loop in the subprocess.
     */
    public static function serve(string $configFile): void
    {
        $config = json_decode((string) file_get_contents($configFile), true, 512, JSON_THROW_ON_ERROR);
        $address = (string) $config['address'];
        $server = @stream_socket_server('tcp://'.(str_contains($address, ':') ? '['.$address.']' : $address).':'.(int) $config['port'], $errno, $errstr);
        if ($server === false) {
            fwrite(STDERR, "bind failed: $errstr\n");

            return;
        }
        $name = (string) stream_socket_get_name($server, false);
        fwrite(STDOUT, 'READY '.substr($name, (int) strrpos($name, ':') + 1)."\n");
        fflush(STDOUT);

        $log = fopen((string) $config['log'], 'ab');
        if ($log === false) {
            fwrite(STDERR, "log failed\n");

            return;
        }
        $parent = self::parentId();
        $until = microtime(true) + self::MAX_LIFETIME_SECONDS;
        for ($number = 1; true; $number++) {
            if (self::parentId() !== $parent || microtime(true) > $until) {
                fclose($server);
                fclose($log);
                self::removeDirectory(dirname($configFile));

                return;
            }
            $connection = @stream_socket_accept($server, 1);
            if ($connection === false) {
                $number--;

                continue;
            }
            self::event($log, $number, 'accept');
            try {
                self::run($connection, $config['connections'][$number - 1] ?? [], (array) $config['tls'], $log, $number);
            } catch (Throwable $e) {
                self::event($log, $number, 'error', $e->getMessage());
            }
            @fclose($connection);
            self::event($log, $number, 'closed');
        }
    }

    /**
     * The id of the process that started the server, or 0 without the posix extension. When the test process dies
     * (a fatal error or a kill), the server sees a new parent within a second and ends, so an orphaned server never
     * keeps the port, its temporary directory or a lock descriptor it inherited.
     */
    private static function parentId(): int
    {
        return function_exists('posix_getppid') ? posix_getppid() : 0;
    }

    /**
     * Removes the files of a server that ends on its own.
     */
    private static function removeDirectory(string $dir): void
    {
        foreach (glob($dir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }

    /**
     * Runs the steps of one connection.
     *
     * @param  resource  $connection
     * @param  list<array<string, mixed>>  $steps
     * @param  array<string, mixed>  $tls
     * @param  resource  $log
     */
    private static function run($connection, array $steps, array $tls, $log, int $number): void
    {
        stream_set_timeout($connection, 30);
        $previous = '*';

        foreach ($steps as $step) {
            if (isset($step['send'])) {
                fwrite($connection, (string) $step['send']);
            } elseif (isset($step['dribble'])) {
                foreach (str_split((string) $step['dribble']) as $byte) {
                    if (@fwrite($connection, $byte) === false) {
                        return;
                    }
                    usleep((int) ((float) ($step['every'] ?? 0.2) * 1_000_000));
                }
            } elseif (isset($step['flood'])) {
                for ($left = (int) $step['flood']; $left > 0; $left -= 65536) {
                    if (@fwrite($connection, str_repeat('x', min(65536, $left))) === false) {
                        return;
                    }
                }
            } elseif (isset($step['sleep'])) {
                usleep((int) ((float) $step['sleep'] * 1_000_000));
            } elseif (isset($step['read'])) {
                $line = self::line($connection, $log, $number);
                if ($line === null) {
                    return;
                }
                $tag = strtok($line, ' ') ?: '*';
                if (isset($step['reply'])) {
                    fwrite($connection, str_replace(['{tag}', '{previous}'], [$tag, $previous], (string) $step['reply']));
                }
                $previous = $tag;
            } elseif (isset($step['tls'])) {
                $options = $tls;
                unset($options['method']);
                stream_context_set_option($connection, ['ssl' => $options]);
                $ok = @stream_socket_enable_crypto($connection, true, (int) ($tls['method'] ?? STREAM_CRYPTO_METHOD_TLS_SERVER));
                self::event($log, $number, 'tls', $ok === true ? 'ok' : 'failed');
                if ($ok !== true) {
                    return;
                }
            } elseif (isset($step['serve'])) {
                while (($line = self::line($connection, $log, $number)) !== null) {
                    $tag = strtok($line, ' ') ?: '*';
                    $command = trim(substr($line, strlen($tag)));
                    if (preg_match('/^LOGOUT\b/i', $command) === 1) {
                        fwrite($connection, "* BYE logging out\r\n{$tag} OK LOGOUT completed\r\n");

                        return;
                    }
                    $reply = '{tag} BAD unknown command'."\r\n";
                    foreach ((array) $step['serve'] as $pattern => $answer) {
                        if (preg_match((string) $pattern, $command) === 1) {
                            $reply = (string) $answer;
                            break;
                        }
                    }
                    fwrite($connection, str_replace('{tag}', $tag, $reply));
                }

                return;
            } else {
                return;
            }
        }
    }

    /**
     * One line from the client without CRLF, recorded; null at the end of the connection.
     *
     * @param  resource  $connection
     * @param  resource  $log
     */
    private static function line($connection, $log, int $number): ?string
    {
        $line = fgets($connection);
        if ($line === false) {
            return null;
        }
        $line = rtrim($line, "\r\n");
        self::event($log, $number, 'line', $line);

        return $line;
    }

    /**
     * Appends one event to the log.
     *
     * @param  resource  $log
     */
    private static function event($log, int $number, string $event, string $value = ''): void
    {
        fwrite($log, json_encode(['c' => $number, 'e' => $event, 'v' => $value], JSON_INVALID_UTF8_SUBSTITUTE)."\n");
        fflush($log);
    }
}
