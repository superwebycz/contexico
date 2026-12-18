<?php

namespace AiSuggest\Provider;

/**
 * Strict parsing of a model answer: the whole answer must be one JSON object, or exactly one fenced
 * ```json block (for servers without structured output). Anything else is a permanent failure.
 */
final class JsonOutput
{
    /**
     * @return array<string, mixed>
     *
     * @throws ProviderException
     */
    public static function parse(?string $content): array
    {
        $content = trim((string) $content);
        if ($content === '') {
            throw ProviderException::permanent('empty_output');
        }

        $decoded = json_decode($content, true);
        if (! is_array($decoded) && preg_match_all('/```(?:json)?\s*(\{.*?\})\s*```/s', $content, $blocks) === 1) {
            $decoded = json_decode($blocks[1][0], true);
        }

        if (! is_array($decoded) || array_is_list($decoded)) {
            throw ProviderException::permanent('invalid_json');
        }

        return $decoded;
    }
}
