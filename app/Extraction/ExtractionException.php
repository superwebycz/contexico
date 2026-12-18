<?php

namespace App\Extraction;

use App\Enums\ExtractionError;
use RuntimeException;

class ExtractionException extends RuntimeException
{
    public function __construct(public readonly ExtractionError $error)
    {
        parent::__construct($error->value);
    }
}
