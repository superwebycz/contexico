<?php

namespace AiSuggest\Provider;

use AiSuggest\Suggestion\Prompt;

/**
 * Any server with an OpenAI-compatible chat completions API (llama.cpp server, LM Studio, vLLM, …).
 * response_format json_schema; servers that ignore it still work through the strict parser.
 */
final class OpenAiCompatibleProvider extends HttpProvider
{
    public function name(): string
    {
        return 'openai-compatible';
    }

    public function suggest(Prompt $prompt, array $schema): ProviderResult
    {
        $path = str_ends_with(rtrim($this->baseUrl, '/'), '/v1') ? '/chat/completions' : '/v1/chat/completions';
        [$response, $duration] = $this->post($path, [
            'model' => $this->model,
            'temperature' => 0,
            'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'contexico_suggestion', 'strict' => true, 'schema' => $schema]],
            'messages' => [
                ['role' => 'system', 'content' => $prompt->system],
                ['role' => 'user', 'content' => $prompt->user."\n\nAnswer with JSON matching this schema:\n".json_encode($schema)],
            ],
        ]);

        $choice = is_array($response['choices'][0] ?? null) ? $response['choices'][0] : [];
        $message = is_array($choice['message'] ?? null) ? $choice['message'] : [];
        $usage = is_array($response['usage'] ?? null) ? $response['usage'] : [];

        return new ProviderResult(
            JsonOutput::parse(is_string($message['content'] ?? null) ? $message['content'] : null),
            (int) ($usage['prompt_tokens'] ?? 0),
            (int) ($usage['completion_tokens'] ?? 0),
            $duration,
            is_string($response['model'] ?? null) ? $response['model'] : $this->model,
        );
    }
}
