<?php

namespace AiSuggest\Provider;

use AiSuggest\Config\Config;
use AiSuggest\Config\ConfigException;
use AiSuggest\Http\CurlTransport;
use AiSuggest\Settings\Messages;

/**
 * Builds the one configured provider and refuses unsafe setups before anything is sent:
 * a "local" provider whose address is outside loopback and private networks (unless AI_ALLOW_REMOTE_HOST=1),
 * the cloud provider without AI_ALLOW_CLOUD=1 and the exact AI_CLOUD_ACK text, the fake provider in production,
 * and a missing model or key.
 */
final class ProviderFactory
{
    /**
     * @param  (callable(string): list<string>)|null  $resolver  host name => addresses (tests replace DNS)
     */
    public function __construct(private readonly Config $config, private $resolver = null) {}

    public function create(CurlTransport $transport): ModelProvider
    {
        $provider = $this->config->provider();
        $model = $this->config->string('AI_MODEL');
        $base = $this->config->baseUrl();

        if (! in_array($provider, Config::PROVIDERS, true)) {
            throw new ConfigException("Unknown AI_PROVIDER \"$provider\"; use one of: ".implode(', ', Config::PROVIDERS).'.');
        }
        if ($provider === 'fake') {
            if ($this->config->isProduction()) {
                throw new ConfigException('The fake provider is only for tests and scenarios; it refuses to run with AI_ENV=production.');
            }

            return FakeProvider::fromFile($this->config->string('AI_FAKE_FIXTURE'));
        }
        if ($model === '') {
            throw new ConfigException('Set AI_MODEL (recommended models are listed in docs/administration.md).');
        }
        if (CurlTransport::origin($base) === null) {
            throw new ConfigException('Set AI_BASE_URL to the http(s) address of the model server.');
        }

        if ($provider === 'anthropic') {
            if (! $this->config->bool('AI_ALLOW_CLOUD') || $this->config->string('AI_CLOUD_ACK') !== Config::CLOUD_ACK) {
                throw new ConfigException('The cloud provider sends document text to Anthropic. Set AI_ALLOW_CLOUD=1 and AI_CLOUD_ACK='.Config::CLOUD_ACK.' to confirm.');
            }
            if ($this->config->string('AI_API_KEY') === '') {
                throw new ConfigException('Set AI_API_KEY (the Anthropic API key).');
            }

            return new AnthropicProvider($transport, $base, $this->config->string('AI_API_KEY'), $model, $this->config->string('AI_EFFORT'), $this->config->string('AI_ANTHROPIC_FALLBACKS', 'default') !== 'off');
        }

        if (! $this->config->bool('AI_ALLOW_REMOTE_HOST') && ! $this->isLocal($base)) {
            throw new ConfigException("AI_BASE_URL $base is outside this machine and the local network, so the \"local\" model may be someone else's service. Set AI_ALLOW_REMOTE_HOST=1 if that is intended.");
        }

        return $provider === 'ollama'
            ? new OllamaProvider($transport, $base, $model)
            : new OpenAiCompatibleProvider($transport, $base, $model, $this->config->string('AI_API_KEY'));
    }

    /**
     * Why a "local" provider must not be used at its address: outside this machine and the private networks
     * without AI_ALLOW_REMOTE_HOST (administration: "Povolit poskytovatele mimo tento server"). null = fine.
     */
    public function remoteRefusal(): ?string
    {
        if (! in_array($this->config->provider(), ['ollama', 'openai-compatible'], true) || $this->config->bool('AI_ALLOW_REMOTE_HOST') || $this->isLocal($this->config->baseUrl())) {
            return null;
        }

        return 'remote_host';
    }

    /**
     * One line for the start of serve/worker/status: provider, model and whether data leave the network.
     */
    public function describe(string $locale = Messages::CLI): string
    {
        $leaves = match ($this->leaves()) {
            'cloud' => Messages::text('describe_cloud', $locale),
            'fake' => Messages::text('describe_fake', $locale),
            'remote' => Messages::text('describe_remote', $locale, ['address' => $this->config->baseUrl()]),
            default => Messages::text('describe_local', $locale),
        };

        return Messages::text('describe', $locale, ['provider' => $this->config->provider(), 'model' => $this->config->string('AI_MODEL', '-'), 'address' => $this->config->baseUrl(), 'leaves' => $leaves]);
    }

    /**
     * Where the text goes with this configuration (Contexico 0.25 shows it under an answer of AI u dokladu): "cloud" for
     * the cloud provider, "remote" for a server outside this machine and the private networks allowed by
     * AI_ALLOW_REMOTE_HOST, "fake" for the test provider and "local" otherwise — the distinction describe() names.
     *
     * @return 'cloud'|'remote'|'local'|'fake'
     */
    public function leaves(): string
    {
        $provider = $this->config->provider();

        return match (true) {
            $provider === 'anthropic' => 'cloud',
            $provider === 'fake' => 'fake',
            $this->config->bool('AI_ALLOW_REMOTE_HOST') && ! $this->isLocal($this->config->baseUrl()) => 'remote',
            default => 'local',
        };
    }

    private function isLocal(string $url): bool
    {
        $host = trim((string) parse_url($url, PHP_URL_HOST), '[]');
        if ($host === '') {
            return false;
        }
        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : ($this->resolver !== null ? ($this->resolver)($host) : (gethostbynamel($host) ?: []));

        return $addresses !== [] && array_reduce($addresses, fn (bool $carry, string $address) => $carry && filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false, true);
    }
}
