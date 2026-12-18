<?php

namespace Reports\Http;

use RuntimeException;

final class TransportException extends RuntimeException
{
    /**
     * @param  'timeout'|'connect_failed'|'blocked_target'  $kind
     */
    public function __construct(public readonly string $kind)
    {
        parent::__construct($kind);
    }
}
