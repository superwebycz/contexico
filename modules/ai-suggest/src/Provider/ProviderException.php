<?php

namespace AiSuggest\Provider;

use RuntimeException;

/**
 * A failed call. Temporary failures (network, timeout, 429, 5xx) are retried with a growing delay; permanent
 * ones (invalid output, other 4xx, refusal) mark the job failed. The message never contains the prompt,
 * the document text or a key.
 */
final class ProviderException extends RuntimeException
{
    public function __construct(public readonly string $code_, public readonly bool $temporary)
    {
        parent::__construct($code_);
    }

    public static function temporary(string $code): self
    {
        return new self($code, true);
    }

    public static function permanent(string $code): self
    {
        return new self($code, false);
    }

    public static function forStatus(int $status): self
    {
        return $status === 429 || $status >= 500 ? self::temporary('http_'.$status) : self::permanent('http_'.$status);
    }
}
