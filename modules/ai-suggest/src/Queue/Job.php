<?php

namespace AiSuggest\Queue;

final class Job
{
    public function __construct(
        public readonly int $id,
        public readonly string $eventId,
        public readonly int $itemId,
        public readonly string $status,
        public readonly int $attempts,
        public readonly int $nextAttemptAt,
        public readonly ?string $result,
        public readonly ?string $provider,
        public readonly ?string $model,
        public readonly int $tokens,
        public readonly int $durationMs,
        public readonly int $updatedAt,
        /** @var array<string, string> */
        public readonly array $dropped = [],
    ) {}

    /**
     * @param  array<mixed>  $row
     */
    public static function fromRow(array $row): self
    {
        $text = fn (string $key) => is_string($row[$key] ?? null) ? $row[$key] : null;
        $int = fn (string $key) => is_numeric($row[$key] ?? null) ? (int) $row[$key] : 0;

        $dropped = is_string($row['dropped'] ?? null) ? json_decode($row['dropped'], true) : null;

        return new self($int('id'), (string) $text('event_id'), $int('item_id'), (string) $text('status'), $int('attempts'), $int('next_attempt_at'), $text('result'), $text('provider'), $text('model'), $int('tokens'), $int('duration_ms'), $int('updated_at'),
            is_array($dropped) ? array_filter(array_map(fn ($code) => is_string($code) ? $code : '', $dropped), fn (string $code) => $code !== '') : []);
    }
}
