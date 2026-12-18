<?php

namespace AiSuggest\Provider;

final class ProviderResult
{
    public function __construct(
        public readonly mixed $output,
        public readonly int $inputTokens,
        public readonly int $outputTokens,
        public readonly int $durationMs,
        public readonly string $model,
    ) {}
}
