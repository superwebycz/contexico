<?php

namespace AiSuggest\Webhook;

use AiSuggest\Queue\JobStore;

/**
 * POST /webhook (bin/ai-suggest serve): verifies the signature, accepts only inbox.item_text_ready and writes a
 * job to the queue — no model call, no Contexico call, so the answer comes well within a second.
 * Everything else is answered without touching the queue: 404 other paths, 405 other methods, 413 too large,
 * 401 bad or old signature, 204 other event types. A correctly signed body that is not JSON or lacks the ids
 * is also answered 204 (ignored): it comes from Contexico, and Contexico repeats every non-2xx answer
 * (backoff of MODULES_WEBHOOK_BACKOFF_SECONDS), which could not make such an event usable.
 * The administrator's questions (POST /options, /check and, Contexico 0.19, /linking-words) are signed the same way
 * and limited to the same size; /linking-words calls the model, so serve takes no webhook while it waits (Contexico
 * repeats such a delivery).
 */
final class Receiver
{
    public const EVENT = 'inbox.item_text_ready';

    public const MAX_BODY = 65536;

    /**
     * The largest body of POST /document-assistant (Contexico 0.25, the data and texts of one document); every other
     * route keeps MAX_BODY. public/index.php reads at most LARGEST_BODY + 1 bytes before the route is known.
     */
    public const DOCUMENT_BODY = 262144;

    public const LARGEST_BODY = self::DOCUMENT_BODY;

    /**
     * @param  (\Closure(string, array<string, mixed>): array<string, mixed>)|null  $settings  answers POST /options and /check (Settings\SettingsEndpoint)
     * @param  (\Closure(array<string, mixed>, int): array<string, mixed>)|null  $linkingWords  answers POST /linking-words (Settings\LinkingWords)
     * @param  (\Closure(array<string, mixed>, int): array<string, mixed>)|null  $filterAssistant  answers POST /filter-assistant (Settings\FilterAssistant)
     * @param  (\Closure(array<string, mixed>, int): array<string, mixed>)|null  $documentAssistant  answers POST /document-assistant (Settings\DocumentAssistant)
     */
    public function __construct(private readonly JobStore $store, private readonly string $secret, private readonly ?\Closure $settings = null, private readonly ?\Closure $linkingWords = null, private readonly ?\Closure $filterAssistant = null, private readonly ?\Closure $documentAssistant = null) {}

    /**
     * @param  array<string, string>  $headers  lower-case names
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    public function handle(string $method, string $path, array $headers, string $body, int $now): array
    {
        $route = parse_url($path, PHP_URL_PATH);
        $settingsRoute = in_array($route, ['/options', '/check'], true) && $this->settings !== null;
        $wordsRoute = $route === '/linking-words' && $this->linkingWords !== null;
        $assistantRoute = $route === '/filter-assistant' && $this->filterAssistant !== null;
        $documentRoute = $route === '/document-assistant' && $this->documentAssistant !== null;
        if ($route !== '/webhook' && ! $settingsRoute && ! $wordsRoute && ! $assistantRoute && ! $documentRoute) {
            return self::reply(404, ['error' => 'not_found']);
        }
        if ($method !== 'POST') {
            return self::reply(405, ['error' => 'method_not_allowed'], ['Allow' => 'POST']);
        }
        if (strlen($body) > ($documentRoute ? self::DOCUMENT_BODY : self::MAX_BODY)) {
            return self::reply(413, ['error' => 'too_large']);
        }
        if (! Signature::valid($headers['x-contexico-signature'] ?? null, $body, $this->secret, $now)) {
            return self::reply(401, ['error' => 'invalid_signature']);
        }

        if ($settingsRoute) {
            $payload = json_decode($body, true);

            return self::reply(200, ($this->settings)((string) $route, is_array($payload) ? $payload : []));
        }
        if ($wordsRoute) {
            $payload = json_decode($body, true);

            return self::reply(200, ($this->linkingWords)(is_array($payload) ? $payload : [], $now));
        }
        if ($assistantRoute) {
            $payload = json_decode($body, true);

            return self::reply(200, ($this->filterAssistant)(is_array($payload) ? $payload : [], $now));
        }
        if ($documentRoute) {
            $payload = json_decode($body, true);

            return self::reply(200, ($this->documentAssistant)(is_array($payload) ? $payload : [], $now));
        }

        $event = json_decode($body, true);
        if (! is_array($event) || ($event['type'] ?? null) !== self::EVENT) {
            return self::ignored();
        }

        $eventId = $event['id'] ?? null;
        $itemId = is_array($event['data'] ?? null) ? ($event['data']['inbox_item_id'] ?? null) : null;
        if (! is_string($eventId) || $eventId === '' || strlen($eventId) > 100 || ! is_int($itemId) || $itemId < 1) {
            return self::ignored();
        }

        $new = $this->store->enqueue($eventId, $itemId, $now);

        return self::reply(202, ['status' => $new ? 'queued' : 'duplicate']);
    }

    /**
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private static function ignored(): array
    {
        return ['status' => 204, 'headers' => [], 'body' => ''];
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private static function reply(int $status, array $body, array $headers = []): array
    {
        return ['status' => $status, 'headers' => ['Content-Type' => 'application/json', ...$headers], 'body' => (string) json_encode($body)];
    }
}
