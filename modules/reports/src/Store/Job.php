<?php

namespace Reports\Store;

/**
 * One computation of the worker: a report with resolved parameters, the settings it depends on and the day it is
 * computed for (as_of), or a refresh of the catalogue copy.
 */
final class Job
{
    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $settings
     */
    public function __construct(
        public readonly int $id,
        public readonly string $kind,
        public readonly string $fingerprint,
        public readonly string $slot,
        public readonly string $report,
        public readonly array $params,
        public readonly array $settings,
        public readonly string $asOf,
        public readonly string $status,
        public readonly ?string $error,
        public readonly int $createdAt,
        public readonly ?int $finishedAt,
    ) {}

    /**
     * @param  array<mixed>  $row
     */
    public static function fromRow(array $row): self
    {
        $json = fn (string $key): array => is_string($row[$key] ?? null) && is_array($decoded = json_decode($row[$key], true)) ? $decoded : [];

        return new self((int) $row['id'], (string) $row['kind'], (string) $row['fingerprint'], (string) $row['slot'], (string) $row['report'], $json('params'), $json('settings'), (string) $row['as_of'],
            (string) $row['status'], is_string($row['error'] ?? null) ? $row['error'] : null, (int) $row['created_at'], is_numeric($row['finished_at'] ?? null) ? (int) $row['finished_at'] : null);
    }
}
