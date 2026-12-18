<?php

namespace App\System;

/**
 * What the supervisor knows about one startup service.
 */
final class ServiceState
{
    public ?int $pid = null;

    public ?int $startedAt = null;

    public int $restarts = 0;

    public int $failures = 0;

    public int $nextStart = 0;

    public ?string $error = null;

    /**
     * Asked to stop after its current job (fewer attachment workers); it keeps its number until it ends.
     */
    public bool $stopping = false;

    public ?int $stoppingSince = null;
}
