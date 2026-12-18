<?php

namespace Reports\Tests\Support;

use Reports\Http\HttpResponse;
use Reports\Http\Transport;
use Reports\Http\TransportException;

/**
 * Contexico in the test process: answers each GET from a script and records the path and the query of every request.
 */
final class FakeTransport implements Transport
{
    /**
     * @var list<array{path: string, query: array<string, string>, headers: array<string, string>}>
     */
    public array $requests = [];

    /**
     * @param  \Closure(string, array<string, string>): (array<int, mixed>|TransportException)  $answer  path after /api/ext/v1 and the query => [status, JSON body, headers]
     */
    public function __construct(private readonly \Closure $answer) {}

    /**
     * Answers from a map of paths to JSON bodies (status 200); anything else is 404.
     *
     * @param  array<string, mixed>  $bodies
     */
    public static function paths(array $bodies): self
    {
        return new self(fn (string $path): array => array_key_exists($path, $bodies) ? [200, $bodies[$path]] : [404, ['error' => ['code' => 'not_found', 'message' => 'Not found.']]]);
    }

    public function get(string $url, array $headers): HttpResponse
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $path = str_starts_with($path, '/api/ext/v1') ? substr($path, strlen('/api/ext/v1')) : $path;
        parse_str((string) parse_url($url, PHP_URL_QUERY), $parsed);
        $query = [];
        foreach ($parsed as $name => $value) {
            if (is_string($value)) {
                $query[(string) $name] = $value;
            }
        }
        $this->requests[] = ['path' => $path, 'query' => $query, 'headers' => $headers];
        $answer = ($this->answer)($path, $query);
        if ($answer instanceof TransportException) {
            throw $answer;
        }
        $headers = [];
        foreach (is_array($answer[2] ?? null) ? $answer[2] : [] as $name => $value) {
            $headers[strtolower((string) $name)] = is_scalar($value) ? (string) $value : '';
        }
        $body = $answer[1] ?? null;

        return new HttpResponse(is_int($answer[0] ?? null) ? $answer[0] : 500, $headers, is_string($body) ? $body : (string) json_encode($body));
    }
}
