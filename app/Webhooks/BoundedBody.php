<?php

namespace App\Webhooks;

/**
 * Counts the bytes of the answer to an outbound request (webhooks and module calls); once the limit is passed every
 * further write is refused.
 */
final class BoundedBody
{
    public bool $exceeded = false;

    private int $received = 0;

    public function __construct(private readonly int $limit) {}

    public function accept(int $bytes): bool
    {
        if ($this->exceeded || $this->received + $bytes > $this->limit) {
            $this->exceeded = true;

            return false;
        }

        $this->received += $bytes;

        return true;
    }
}
