<?php

namespace App\ExtApi;

use RuntimeException;

/**
 * An error of the external API with its fixed code; rendered as {"error": {"code", "message"}}.
 */
class ExtApiException extends RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $errorCode, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $errorCode);
    }
}
