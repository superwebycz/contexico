<?php

namespace AiSuggest\Contexico;

use RuntimeException;

/**
 * A failed call to the Contexico API. "stale" = the item is gone or no longer new (404, 409), or Contexico refuses
 * its text by the module's excluded departments and types (403 item_excluded or item_unclassified, Contexico
 * 0.34.0): the job is closed as skipped. Temporary = network, 429, 5xx. Never contains the token.
 */
final class ContexicoException extends RuntimeException
{
    private const REFUSALS = ['item_excluded' => 'excluded_by_core', 'item_unclassified' => 'unclassified_by_core'];

    public function __construct(public readonly string $code_, public readonly bool $temporary, public readonly bool $stale = false)
    {
        parent::__construct($code_);
    }

    public static function forStatus(int $status, ?string $error = null): self
    {
        return match (true) {
            $status === 404 || $status === 409 => new self('stale_'.$status, false, true),
            $status === 403 && $error !== null && isset(self::REFUSALS[$error]) => new self(self::REFUSALS[$error], false, true),
            $status === 429 || $status >= 500 => new self('contexico_'.$status, true),
            default => new self('contexico_'.$status, false),
        };
    }
}
