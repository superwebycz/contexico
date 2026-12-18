<?php

namespace AiSuggest\Provider;

use AiSuggest\Suggestion\Prompt;

/**
 * Ollama (local). POST /api/chat with the JSON schema in "format" (structured outputs), non-streaming,
 * temperature 0. Verified against docs.ollama.com on 2026-10-17.
 */
final class OllamaProvider extends HttpProvider
{
    /**
     * The context window asked for the field suggestion of an incoming item, the summary of a document and a question
     * about it: Ollama's default window cuts a long prompt silently, keeping its first tokens and its end. The prompt is
     * estimated at one token per CONTEXT_BYTES_PER_TOKEN bytes (Czech measured at about 2.25-2.6 bytes per token,
     * English about 4.7), CONTEXT_OUTPUT tokens are added for the answer, the sum is rounded up to a power of two, so
     * that consecutive calls rarely change the window (a change makes Ollama load the model again), and kept between
     * CONTEXT_MIN and CONTEXT_MAX.
     */
    public const CONTEXT_MIN = 4096;

    public const CONTEXT_MAX = 131072;

    public const CONTEXT_OUTPUT = 2048;

    public const CONTEXT_BYTES_PER_TOKEN = 2;

    public function name(): string
    {
        return 'ollama';
    }

    public function suggest(Prompt $prompt, array $schema): ProviderResult
    {
        [$response, $duration] = $this->post('/api/chat', [
            'model' => $this->model,
            'stream' => false,
            'format' => $schema,
            'options' => in_array($prompt->task, [Prompt::SUGGESTION, Prompt::DOCUMENT_SUMMARY, Prompt::DOCUMENT_QUESTION], true) ? ['temperature' => 0, 'num_ctx' => self::contextLength($prompt)] : ['temperature' => 0],
            'messages' => [
                ['role' => 'system', 'content' => $prompt->system],
                ['role' => 'user', 'content' => $prompt->user],
            ],
        ]);

        $message = is_array($response['message'] ?? null) ? $response['message'] : [];

        return new ProviderResult(
            JsonOutput::parse(is_string($message['content'] ?? null) ? $message['content'] : null),
            (int) ($response['prompt_eval_count'] ?? 0),
            (int) ($response['eval_count'] ?? 0),
            $duration,
            is_string($response['model'] ?? null) ? $response['model'] : $this->model,
        );
    }

    /**
     * num_ctx for a prompt about one document (see CONTEXT_MIN).
     */
    public static function contextLength(Prompt $prompt): int
    {
        $tokens = (int) ceil((strlen($prompt->system) + strlen($prompt->user)) / self::CONTEXT_BYTES_PER_TOKEN) + self::CONTEXT_OUTPUT;

        $length = self::CONTEXT_MIN;
        while ($length < $tokens) {
            $length *= 2;
        }

        return min(self::CONTEXT_MAX, $length);
    }
}
