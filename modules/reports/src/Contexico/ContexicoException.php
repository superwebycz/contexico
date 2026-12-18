<?php

namespace Reports\Contexico;

use RuntimeException;

/**
 * A failed call to the Contexico API: the HTTP status (0 = no answer), the error code of the answer
 * ({error: {code}}, or the kind of the network failure) and the keys of the invalid fields of a 422. Never the token.
 */
final class ContexicoException extends RuntimeException
{
    /**
     * @param  list<string>  $fields
     */
    public function __construct(public readonly int $status, public readonly string $errorCode, public readonly array $fields = [])
    {
        parent::__construct($errorCode);
    }

    /**
     * No answer, or an answer of an unavailable server: the core is not reachable now.
     */
    public function unreachable(): bool
    {
        return $this->status === 0 || $this->status >= 500;
    }
}
