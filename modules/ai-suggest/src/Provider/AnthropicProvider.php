<?php

namespace AiSuggest\Provider;

use AiSuggest\Http\BlockingDiscovery;
use AiSuggest\Http\TransportException;
use AiSuggest\Suggestion\Prompt;
use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Http\Discovery\Psr18ClientDiscovery;
use Psr\Http\Client\ClientInterface;

/**
 * Anthropic Messages API (cloud) through the official PHP SDK, with structured output
 * (output_config.format json_schema). The SDK sends every request through the module's transport (only
 * AI_BASE_URL), does not retry by itself (the worker does) and emits no OpenTelemetry spans.
 * fallbacks "default" lets the API retry a policy refusal on its default fallback model; on a model without
 * fallbacks the request simply runs alone. Verified against the Claude API documentation on 2026-10-17.
 */
final class AnthropicProvider implements ModelProvider
{
    public const MAX_TOKENS = 4096;

    private readonly Client $client;

    public function __construct(
        ClientInterface $transport,
        string $baseUrl,
        string $apiKey,
        private readonly string $model,
        private readonly ?string $effort = null,
        private readonly bool $fallbacks = true,
    ) {
        Psr18ClientDiscovery::prependStrategy(BlockingDiscovery::class);
        $this->client = new Client(
            apiKey: $apiKey,
            baseUrl: $baseUrl,
            requestOptions: ['transporter' => $transport, 'maxRetries' => 0],
            openTelemetry: false,
        );
    }

    public function name(): string
    {
        return 'anthropic';
    }

    public function isCloud(): bool
    {
        return true;
    }

    public function suggest(Prompt $prompt, array $schema): ProviderResult
    {
        $outputConfig = ['format' => ['type' => 'json_schema', 'schema' => $schema], 'effort' => match ($this->effort) {
            'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max', default => null,
        }];
        $started = hrtime(true);

        try {
            $message = $this->client->beta->messages->create(
                maxTokens: self::MAX_TOKENS,
                messages: [['role' => 'user', 'content' => $prompt->user]],
                model: $this->model,
                outputConfig: $outputConfig,
                system: $prompt->system,
                fallbacks: $this->fallbacks ? 'default' : null,
                betas: $this->fallbacks ? ['server-side-fallback-2026-07-01'] : null,
            );
        } catch (APIStatusException $e) {
            throw ProviderException::forStatus((int) $e->status);
        } catch (APIConnectionException $e) {
            $previous = $e->getPrevious();
            throw $previous instanceof TransportException && $previous->kind === 'blocked_target'
                ? ProviderException::permanent('blocked_target')
                : ProviderException::temporary($previous instanceof TransportException && $previous->kind === 'timeout' ? 'timeout' : 'connect_failed');
        }

        if ($message->stopReason === 'refusal') {
            throw ProviderException::permanent('refusal');
        }
        if ($message->stopReason === 'max_tokens') {
            throw ProviderException::permanent('output_truncated');
        }

        $text = null;
        foreach ($message->content as $block) {
            if (($block->type ?? null) === 'text' && is_string($block->text ?? null)) {
                $text = $block->text;
                break;
            }
        }

        return new ProviderResult(
            JsonOutput::parse($text),
            $message->usage->inputTokens,
            $message->usage->outputTokens,
            (int) ((hrtime(true) - $started) / 1_000_000),
            $message->model,
        );
    }
}
