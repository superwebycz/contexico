<?php

namespace SemanticPrototype;

/**
 * Embeddings from a local Ollama only: the address must be the loopback (127.0.0.0/8, ::1, localhost), without
 * credentials, proxies or redirects. Documents of the user are real data and never leave the machine.
 */
final class OllamaEmbedder implements Embedder
{
    private const BATCH = 16;

    public function __construct(private readonly string $baseUrl, private readonly string $model, private readonly int $timeout = 300)
    {
        self::assertLoopback($baseUrl);
    }

    public static function assertLoopback(string $url): void
    {
        $parts = parse_url($url);
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        $loopback = $host === 'localhost' || $host === '::1' || preg_match('/^127\.\d{1,3}\.\d{1,3}\.\d{1,3}$/', $host) === 1;

        if ($parts === false || ! in_array($parts['scheme'] ?? '', ['http', 'https'], true) || ! $loopback || isset($parts['user']) || isset($parts['pass'])) {
            throw new \InvalidArgumentException("Only a local Ollama on the loopback address is allowed, not \"$url\".");
        }
    }

    public function name(): string
    {
        return $this->model;
    }

    public function embed(array $texts, bool $query): array
    {
        $prefix = str_contains(strtolower($this->model), 'e5') ? ($query ? 'query: ' : 'passage: ') : '';
        $vectors = [];

        foreach (array_chunk($texts, self::BATCH) as $batch) {
            $response = $this->post('/api/embed', ['model' => $this->model, 'input' => array_map(fn (string $text) => $prefix.$text, $batch)]);
            $embeddings = $response['embeddings'] ?? null;
            if (! is_array($embeddings) || count($embeddings) !== count($batch)) {
                throw new \RuntimeException('Ollama returned no embeddings for model "'.$this->model.'".');
            }
            foreach ($embeddings as $embedding) {
                $vectors[] = Vectors::normalize(array_values(array_map(fn (mixed $value) => (float) $value, (array) $embedding)));
            }
        }

        return $vectors;
    }

    /**
     * Ollama version and the model's details for the report.
     *
     * @return array{ollama: string, model: string, family: string, parameters: string, quantization: string}
     */
    public function info(): array
    {
        $version = $this->request('GET', '/api/version', null);
        $show = $this->post('/api/show', ['model' => $this->model]);
        $details = is_array($show['details'] ?? null) ? $show['details'] : [];

        return [
            'ollama' => (string) ($version['version'] ?? '?'),
            'model' => $this->model,
            'family' => (string) ($details['family'] ?? '?'),
            'parameters' => (string) ($details['parameter_size'] ?? '?'),
            'quantization' => (string) ($details['quantization_level'] ?? '?'),
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function post(string $path, array $body): array
    {
        return $this->request('POST', $path, (string) json_encode($body, JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param  'GET'|'POST'  $method
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?string $body): array
    {
        $curl = curl_init(rtrim($this->baseUrl, '/').$path);
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_NOPROXY => '*',
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($curl, $options);
        $raw = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        curl_close($curl);

        if (! is_string($raw) || $status !== 200) {
            throw new \RuntimeException("Ollama at {$this->baseUrl} answered HTTP $status".($error !== '' ? " ($error)" : '').'. Is "ollama serve" running and the model pulled?');
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }
}
