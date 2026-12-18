<?php

namespace Reports\Webhook;

/**
 * "serve" (bin/reports serve, php -S 127.0.0.1:9302 public/index.php): the questions of Contexico, signed like
 * webhooks and at most 64 KB — POST /reports, /reports/result (Reporty), /options and /check (the module's settings).
 * They are answered only from the module's SQLite file; serve never asks Contexico while it answers (two administrators
 * would otherwise hold both processes of the core's web service). The module subscribes to no events: a signed
 * delivery to /hook is answered 204. 404 other paths, 405 other methods, 413 too large, 401 bad or old signature.
 */
final class Receiver
{
    public const MAX_BODY = 65536;

    public const QUESTIONS = ['/reports', '/reports/result', '/options', '/check'];

    /**
     * @param  \Closure(string, array<mixed>, int): array<string, mixed>  $questions  route, decoded body, now => answer
     */
    public function __construct(private readonly string $secret, private readonly \Closure $questions) {}

    /**
     * @param  array<string, string>  $headers  lower-case names
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    public function handle(string $method, string $path, array $headers, string $body, int $now): array
    {
        $route = (string) parse_url($path, PHP_URL_PATH);
        if ($route !== '/hook' && ! in_array($route, self::QUESTIONS, true)) {
            return self::reply(404, ['error' => 'not_found']);
        }
        if ($method !== 'POST') {
            return self::reply(405, ['error' => 'method_not_allowed'], ['Allow' => 'POST']);
        }
        if (strlen($body) > self::MAX_BODY) {
            return self::reply(413, ['error' => 'too_large']);
        }
        if (! Signature::valid($headers['x-contexico-signature'] ?? null, $body, $this->secret, $now)) {
            return self::reply(401, ['error' => 'invalid_signature']);
        }
        if ($route === '/hook') {
            return ['status' => 204, 'headers' => [], 'body' => ''];
        }
        $payload = json_decode($body, true);

        return self::reply(200, ($this->questions)($route, is_array($payload) ? $payload : [], $now));
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private static function reply(int $status, array $body, array $headers = []): array
    {
        return ['status' => $status, 'headers' => ['Content-Type' => 'application/json', ...$headers], 'body' => (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
    }
}
