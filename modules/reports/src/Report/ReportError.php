<?php

namespace Reports\Report;

use RuntimeException;

/**
 * A report cannot be computed: the error the core shows (not_configured, too_many_rows, core_unreachable, failed) and
 * a short detail for the worker's log (never a value of a document).
 */
final class ReportError extends RuntimeException
{
    public function __construct(public readonly string $error, string $detail = '')
    {
        parent::__construct($detail !== '' ? $detail : $error);
    }
}
