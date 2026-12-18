<?php

namespace AiSuggest\Provider;

use AiSuggest\Config\Config;
use AiSuggest\Http\BlockingDiscovery;
use AiSuggest\Http\TransportException;
use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Http\Discovery\Psr18ClientDiscovery;
use Nyholm\Psr7\Request;
use Psr\Http\Client\ClientInterface;

/**
 * Which models the configured provider offers for the given key or server — the choices of the "model" field
 * in Administration → Modules → Settings, and the connection check of a connector (a key that can list the
 * models is a working key). Anthropic: Models API through the official SDK; Ollama: GET /api/tags;
 * OpenAI and compatible servers: GET /v1/models. Requests go only through the module transport.
 */
final class ModelCatalog
{
    public const FAKE_MODELS = ['fake-small', 'fake-large'];

    public function __construct(private readonly ClientInterface $transport) {}

    /**
     * @return list<array{value: string, label: string}>
     *
     * @throws ProviderException
     */
    public function models(Config $config): array
    {
        $provider = $config->provider();
        $base = rtrim($config->baseUrl(), '/');
        $key = $config->string('AI_API_KEY');

        return match ($provider) {
            'fake' => array_map(fn (string $model) => ['value' => $model, 'label' => $model], self::FAKE_MODELS),
            'anthropic' => $this->anthropic($base, $key),
            'ollama' => self::names($this->get($base.'/api/tags', null)['models'] ?? [], 'name'),
            'openai-compatible' => self::names($this->get($base.'/v1/models', $key)['data'] ?? [], 'id'),
            default => throw ProviderException::permanent('unknown_provider'),
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function anthropic(string $base, string $key): array
    {
        if ($key === '') {
            throw ProviderException::permanent('missing_key');
        }
        Psr18ClientDiscovery::prependStrategy(BlockingDiscovery::class);
        $client = new Client(apiKey: $key, baseUrl: $base, requestOptions: ['transporter' => $this->transport, 'maxRetries' => 0], openTelemetry: false);

        try {
            $models = [];
            foreach ($client->models->list(lifecycle: ['active'], limit: 100)->getItems() as $model) {
                $models[] = ['value' => $model->id, 'label' => $model->displayName.' ('.$model->id.')'];
            }

            return $models;
        } catch (APIStatusException $e) {
            throw ProviderException::forStatus((int) $e->status);
        } catch (APIConnectionException $e) {
            $previous = $e->getPrevious();
            throw $previous instanceof TransportException && $previous->kind === 'blocked_target' ? ProviderException::permanent('blocked_target') : ProviderException::temporary('connect_failed');
        }
    }

    /**
     * @return array<mixed>
     */
    private function get(string $url, ?string $key): array
    {
        $headers = ['Accept' => 'application/json'];
        if ($key !== null && $key !== '') {
            $headers['Authorization'] = 'Bearer '.$key;
        }
        try {
            $response = $this->transport->sendRequest(new Request('GET', $url, $headers));
        } catch (TransportException $e) {
            throw $e->kind === 'blocked_target' ? ProviderException::permanent($e->kind) : ProviderException::temporary($e->kind);
        }
        if ($response->getStatusCode() >= 300) {
            throw ProviderException::forStatus($response->getStatusCode());
        }
        $decoded = json_decode((string) $response->getBody(), true);

        return is_array($decoded) ? $decoded : throw ProviderException::permanent('invalid_response');
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private static function names(mixed $items, string $field): array
    {
        $models = [];
        foreach (is_array($items) ? $items : [] as $item) {
            if (is_array($item) && is_string($item[$field] ?? null) && $item[$field] !== '') {
                $models[] = ['value' => $item[$field], 'label' => $item[$field]];
            }
        }

        return $models;
    }
}
