<?php

namespace App\Extraction;

use App\Enums\ExtractionMethod;

final class ExtractionResult
{
    public function __construct(
        public readonly string $text,
        public readonly ExtractionMethod $method,
        public readonly ?int $pages = null,
        public readonly bool $truncated = false,
    ) {}
}
