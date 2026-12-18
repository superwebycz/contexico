<?php

namespace AiSuggest\Provider;

use AiSuggest\Http\TransportException;
use Nyholm\Psr7\Request;
use Psr\Http\Client\ClientInterface;

/**
 * Shared JSON-over-HTTP call for the local providers.
 */
abstract class HttpProvider implements ModelProvider
{
    public function __construct(
        protected readonly ClientInterface $transport,
        protected readonly string $baseUrl,
        protected readonly string $model,
        protected readonly ?string $apiKey = null,
    ) {}

    public function isCloud(): bool
    {
        return false;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{0: array<string, mixed>, 1: int} decoded response and duration in ms
     *
     * @throws ProviderException
     */
    protected function post(string $path, array $body): array
    {
        $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json'];
        if ($this->apiKey !== null && $this->apiKey !== '') {
            $headers['Authorization'] = 'Bearer '.$this->apiKey;
        }
        $started = hrtime(true);

        try {
            $response = $this->transport->sendRequest(new Request('POST', rtrim($this->baseUrl, '/').$path, $headers, (string) json_encode($body, JSON_UNESCAPED_UNICODE)));
        } catch (TransportException $e) {
            throw $e->kind === 'blocked_target' ? ProviderException::permanent($e->kind) : ProviderException::temporary($e->kind);
        }

        $duration = (int) ((hrtime(true) - $started) / 1_000_000);
        if ($response->getStatusCode() >= 300) {
            throw ProviderException::forStatus($response->getStatusCode());
        }
        $decoded = json_decode((string) $response->getBody(), true);
        if (! is_array($decoded)) {
            throw ProviderException::permanent('invalid_response');
        }

        return [$decoded, $duration];
    }
}
