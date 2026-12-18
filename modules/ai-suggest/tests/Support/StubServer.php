<?php

namespace AiSuggest\Tests\Support;

use RuntimeException;

/**
 * A real local HTTP server (php -S) that records every request and answers from a queue of prepared responses
 * (status, JSON body, optional delay). Stands in for a model server or the Contexico API in tests.
 */
final class StubServer
{
    public readonly string $url;

    private string $directory;

    /**
     * @var resource
     */
    private $process;

    public function __construct()
    {
        $this->directory = sys_get_temp_dir().'/ai-suggest-stub-'.bin2hex(random_bytes(4));
        mkdir($this->directory);
        file_put_contents($this->directory.'/router.php', <<<'PHP'
        <?php
        $dir = __DIR__;
        $headers = function_exists('getallheaders') ? getallheaders() : [];
        file_put_contents("$dir/requests.jsonl", json_encode(['method' => $_SERVER['REQUEST_METHOD'], 'path' => $_SERVER['REQUEST_URI'], 'headers' => array_change_key_case($headers, CASE_LOWER), 'body' => file_get_contents('php://input')])."\n", FILE_APPEND);
        $queue = is_file("$dir/queue.json") ? json_decode(file_get_contents("$dir/queue.json"), true) : [];
        $next = count($queue) > 1 ? array_shift($queue) : ($queue[0] ?? ['status' => 404, 'body' => []]);
        file_put_contents("$dir/queue.json", json_encode($queue));
        if (($next['delay'] ?? 0) > 0) { sleep($next['delay']); }
        http_response_code($next['status']);
        foreach ($next['headers'] ?? [] as $name => $value) { header("$name: $value"); }
        header('Content-Type: application/json');
        echo is_string($next['body']) ? $next['body'] : json_encode($next['body']);
        PHP);

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        if ($socket === false) {
            throw new RuntimeException('No free port.');
        }
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        $process = proc_open([PHP_BINARY, '-S', '127.0.0.1:'.$port, $this->directory.'/router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '2']);
        if (! is_resource($process)) {
            throw new RuntimeException('The stub server did not start.');
        }
        $this->process = $process;
        $this->url = 'http://127.0.0.1:'.$port;
        for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) {
            usleep(100_000);
        }
    }

    /**
     * @param  list<array{status: int, body: mixed, delay?: int, headers?: array<string, string>}>  $responses
     */
    public function respond(array $responses): void
    {
        file_put_contents($this->directory.'/queue.json', (string) json_encode($responses));
    }

    /**
     * @return list<array{method: string, path: string, headers: array<string, string>, body: string}>
     */
    public function requests(): array
    {
        $file = $this->directory.'/requests.jsonl';

        return is_file($file) ? array_values(array_map(fn (string $line) => json_decode($line, true), array_filter(explode("\n", (string) file_get_contents($file))))) : [];
    }

    public function stop(): void
    {
        proc_terminate($this->process);
        proc_close($this->process);
        array_map('unlink', glob($this->directory.'/*') ?: []);
        rmdir($this->directory);
    }
}
