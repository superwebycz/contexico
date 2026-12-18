<?php

namespace AiSuggest\Worker;

use AiSuggest\Contexico\ContexicoApi;
use AiSuggest\Contexico\ContexicoException;
use AiSuggest\Queue\JobStore;

/**
 * Sends the counters of today and yesterday (UTC) to Contexico (PUT /usage, milestone 13): one record per
 * day, provider and model with absolute numbers, so a repeated report is harmless and a report after an
 * outage of Contexico catches up. Counts only — never text, item ids or settings. A failed report never
 * stops the worker; it is tried again on the next pass.
 */
final class UsageReporter
{
    public const PAUSE = 60;

    public const MAX_PAUSE = 3600;

    private int $last = 0;

    private int $pause = self::PAUSE;

    private bool $pending = false;

    public function __construct(private readonly JobStore $store, private readonly ContexicoApi $api) {}

    public function touch(): void
    {
        $this->pending = true;
    }

    public function due(int $now): bool
    {
        return ($this->pending && $now - $this->last >= 5) || $now - $this->last >= $this->pause;
    }

    public function pause(): int
    {
        return $this->pause;
    }

    /**
     * @return list<array{date: string, provider: string, model: string, requests: int, succeeded: int, failed: int, input_tokens: int, output_tokens: int}>
     */
    public function records(int $now): array
    {
        $merged = [];
        foreach ($this->store->usageSince(gmdate('Y-m-d', $now - 86400)) as $record) {
            $record['provider'] = self::name($record['provider']);
            $record['model'] = self::name($record['model']);
            $key = $record['date'].'|'.$record['provider'].'|'.$record['model'];
            if (isset($merged[$key])) {
                foreach (['requests', 'succeeded', 'failed', 'input_tokens', 'output_tokens'] as $counter) {
                    $merged[$key][$counter] += $record[$counter];
                }

                continue;
            }
            $merged[$key] = $record;
        }

        return array_values($merged);
    }

    /**
     * @return 'reported'|'nothing'|string 'reported', 'nothing' to report, or the error code
     */
    public function report(int $now): string
    {
        $outcome = $this->send($now);
        $this->last = $now;
        $this->pending = false;
        $this->pause = in_array($outcome, ['reported', 'nothing'], true) ? self::PAUSE : min(self::MAX_PAUSE, $this->pause * 2);

        return $outcome;
    }

    private function send(int $now): string
    {
        $records = $this->records($now);
        if ($records === []) {
            return 'nothing';
        }
        try {
            $this->api->putUsage($records);

            return 'reported';
        } catch (ContexicoException $e) {
            return $e->code_;
        }
    }

    /**
     * Provider and model names as Contexico accepts them: ^[A-Za-z0-9._:/-]+$, at most 80 characters.
     */
    public static function name(string $value): string
    {
        $clean = substr((string) preg_replace('#[^A-Za-z0-9._:/-]+#', '-', $value), 0, 80);

        return $clean === '' ? 'unknown' : $clean;
    }
}
