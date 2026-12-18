<?php

namespace Reports\Webhook;

use Reports\Report\Calendar;
use Reports\Report\JobSpec;
use Reports\Report\Params;
use Reports\Settings\ReportSettings;
use Reports\Settings\SystemZone;
use Reports\Store\Store;

/**
 * POST /reports and POST /reports/result of "serve" (Contexico 0.20, Reporty): only from the stored results, never
 * a question to Contexico. A result of the same fingerprint younger than RESULT_TTL is "ready"; an older one, another
 * fingerprint (also a new day in the module's zone) or Obnovit queue a computation and the answer is "computing" with
 * the newest result of the same slot. A failed computation is answered as an error until Obnovit or until RESULT_TTL
 * passes. While the worker waits after a 401 of Contexico (the stored results are deleted), every question is answered
 * core_unreachable. One page of the table at most page_size (≤ 100) rows; the answer stays under the 64 KB the core
 * reads.
 */
final class ReportsEndpoint
{
    public const MAX_PAGE_SIZE = 100;

    public const MAX_ANSWER = 60000;

    /**
     * Approvers of one row kept when a page would not fit MAX_ANSWER.
     */
    public const FEW_APPROVERS = 10;

    public function __construct(private readonly Store $store, private readonly SystemZone $zone) {}

    /**
     * @param  array<mixed>  $payload
     * @return array<string, mixed>
     */
    public function offered(array $payload): array
    {
        $settings = ReportSettings::fromPayload(is_array($payload['settings'] ?? null) ? $payload['settings'] : [], $this->zone);
        if (! $settings->enabled) {
            return ['reports' => []];
        }
        $zone = $settings->zone !== null;
        $reports = [['key' => Params::OVERDUE, 'configured' => $zone && $settings->overdueConfigured()], ['key' => Params::CREATED, 'configured' => $zone]];
        if ($settings->approvals) {
            $reports[] = ['key' => Params::APPROVALS, 'configured' => $zone];
        }

        return ['reports' => $reports];
    }

    /**
     * @param  array<mixed>  $payload
     * @return array<string, mixed>
     */
    public function result(array $payload, int $now): array
    {
        $settings = ReportSettings::fromPayload(is_array($payload['settings'] ?? null) ? $payload['settings'] : [], $this->zone);
        $report = $payload['report'] ?? null;
        if (! in_array($report, Params::REPORTS, true)) {
            return self::error('failed', null);
        }
        if ($settings->zone === null || ($report === Params::OVERDUE && ! $settings->overdueConfigured()) || ($report === Params::APPROVALS && ! $settings->approvals)) {
            return self::error('not_configured', null);
        }
        $asOf = Calendar::today($now, $settings->zone);
        $resolved = Params::resolve($report, is_array($payload['params'] ?? null) ? $payload['params'] : [], $asOf);
        if (! $resolved['ok']) {
            return self::error($resolved['error'], $asOf);
        }
        if ($this->store->authPausedUntil($now) !== null) {
            return self::error('core_unreachable', $asOf);
        }
        $spec = new JobSpec($report, $resolved['given'], $resolved['params'], $settings->relevant($report), $asOf);
        $fingerprint = $spec->fingerprint();
        $group = $resolved['group'] === 'all' ? null : $resolved['group'];
        $page = is_int($payload['page'] ?? null) ? max(1, $payload['page']) : 1;
        $size = is_int($payload['page_size'] ?? null) ? max(1, min(self::MAX_PAGE_SIZE, $payload['page_size'])) : self::MAX_PAGE_SIZE;

        $pending = $this->store->pending($fingerprint);
        if (($payload['refresh'] ?? false) === true || ! $pending) {
            $result = $this->store->result($fingerprint);
            $last = $this->store->lastJob($fingerprint);
            $failed = $last !== null && $last->status === 'failed' && $last->finishedAt !== null && $last->finishedAt > $now - JobSpec::RESULT_TTL && ($result === null || $result['computed_at'] <= $last->finishedAt);
            if (($payload['refresh'] ?? false) !== true && $failed) {
                return self::error((string) $last->error, $asOf);
            }
            if (($payload['refresh'] ?? false) !== true && $result !== null && $result['computed_at'] > $now - JobSpec::RESULT_TTL) {
                return $this->answer('ready', $result, $group, $page, $size);
            }
            $this->store->enqueue('report', $fingerprint, $spec->slot(), $report, $spec->params, $spec->settings, $asOf, $now);
        }

        $latest = $this->store->latest($spec->slot());

        return $latest === null ? ['state' => 'computing', 'error' => null, 'computed_at' => null, 'as_of' => null, 'data' => null] : $this->answer('computing', $latest, $group, $page, $size);
    }

    /**
     * @param  array{id: int, as_of: string, computed_at: int, head: array<string, mixed>}  $result
     * @return array<string, mixed>
     */
    private function answer(string $state, array $result, ?string $group, int $page, int $size): array
    {
        $rows = $this->store->rows($result['id'], $group, ($page - 1) * $size, $size);
        $answer = ['state' => $state, 'error' => null, 'computed_at' => gmdate('Y-m-d\TH:i:s\Z', $result['computed_at']), 'as_of' => $result['as_of'],
            'data' => [...$result['head'], 'rows' => $rows, 'total_rows' => $this->store->countRows($result['id'], $group)]];
        if (strlen((string) json_encode($answer)) > self::MAX_ANSWER) {
            foreach ($rows as $index => $row) {
                if (is_array($row['approval']['approver_ids'] ?? null)) {
                    $rows[$index]['approval']['approver_ids'] = array_slice($row['approval']['approver_ids'], 0, self::FEW_APPROVERS);
                }
            }
            $answer['data']['rows'] = $rows;
        }

        return $answer;
    }

    /**
     * @return array<string, mixed>
     */
    private static function error(string $error, ?string $asOf): array
    {
        return ['state' => 'error', 'error' => $error, 'computed_at' => null, 'as_of' => $asOf, 'data' => null];
    }
}
