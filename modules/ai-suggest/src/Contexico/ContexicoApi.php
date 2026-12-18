<?php

namespace AiSuggest\Contexico;

use AiSuggest\Catalog\Catalog;
use AiSuggest\Http\TransportException;
use Nyholm\Psr7\Request;
use Psr\Http\Client\ClientInterface;

/**
 * The module's only use of Contexico: read the catalogue, an incoming item and its text, and put (or remove)
 * the suggestion. The module token has just catalog:read, inbox:read, inbox:text and inbox:suggest.
 */
final class ContexicoApi
{
    public function __construct(private readonly ClientInterface $transport, private readonly string $baseUrl, private readonly string $token) {}

    public function catalog(): Catalog
    {
        return Catalog::fromApi($this->call('GET', '/catalog/document-types'), $this->call('GET', '/catalog/departments'));
    }

    /**
     * @return array<string, mixed>
     */
    public function item(int $id): array
    {
        $data = $this->call('GET', '/inbox/'.$id)['data'] ?? null;

        return is_array($data) ? $data : [];
    }

    public function text(int $id): string
    {
        $data = $this->call('GET', '/inbox/'.$id.'/text')['data'] ?? null;

        return is_array($data) && is_string($data['text'] ?? null) ? $data['text'] : '';
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function putSuggestion(int $id, array $payload): void
    {
        $this->call('PUT', '/inbox/'.$id.'/suggestion', $payload);
    }

    /**
     * Settings the administrator entered for this module (GET /settings, milestone 12), secrets included.
     *
     * @return array<string, mixed>
     */
    public function settings(): array
    {
        $values = $this->call('GET', '/settings')['data']['values'] ?? null;

        return is_array($values) ? $values : [];
    }

    /**
     * Reports the module's own token usage (PUT /usage, scope usage:write, milestone 13): counts only.
     *
     * @param  list<array{date: string, provider: string, model: string, requests: int, succeeded: int, failed: int, input_tokens: int, output_tokens: int}>  $records
     */
    public function putUsage(array $records): void
    {
        $this->call('PUT', '/usage', ['records' => $records]);
    }

    /**
     * @return array<string, mixed>
     */
    public function me(): array
    {
        $data = $this->call('GET', '/me')['data'] ?? null;

        return is_array($data) ? $data : [];
    }

    /**
     * @param  array<string, mixed>|null  $body
     * @return array<mixed>
     */
    private function call(string $method, string $path, ?array $body = null): array
    {
        $headers = ['Authorization' => 'Bearer '.$this->token, 'Accept' => 'application/json'];
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
        }

        try {
            $response = $this->transport->sendRequest(new Request($method, rtrim($this->baseUrl, '/').'/api/ext/v1'.$path, $headers, $body === null ? null : (string) json_encode($body, JSON_UNESCAPED_UNICODE)));
        } catch (TransportException $e) {
            throw new ContexicoException($e->kind, $e->kind !== 'blocked_target');
        }

        if ($response->getStatusCode() >= 300) {
            throw ContexicoException::forStatus($response->getStatusCode(), $response->getStatusCode() === 403 ? self::errorCode((string) $response->getBody()) : null);
        }
        $decoded = json_decode((string) $response->getBody(), true);

        return is_array($decoded) ? $decoded : [];
    }

    private static function errorCode(string $body): ?string
    {
        $decoded = json_decode($body, true);
        $error = is_array($decoded) ? ($decoded['error'] ?? null) : null;

        return is_array($error) && is_string($error['code'] ?? null) ? $error['code'] : null;
    }
}
