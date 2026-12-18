<?php

namespace Reports\Report;

/**
 * The parameters of a question of the core, checked and completed with the defaults of the report (the core checks
 * them before it asks; the module checks again). The group of the overdue invoices only filters the table, so it is
 * not part of the computation.
 *
 * Defaults: documents created in the last 12 months (from the first day of the month eleven months back) by month;
 * approvals of the last 90 days.
 */
final class Params
{
    public const OVERDUE = 'overdue_invoices';

    public const CREATED = 'documents_created';

    public const APPROVALS = 'approvals_by_person';

    public const REPORTS = [self::OVERDUE, self::CREATED, self::APPROVALS];

    public const GROUPS = ['all', 'not_submitted', 'in_approval', 'rejected'];

    public const BUCKETS = ['month', 'week', 'day'];

    public const APPROVAL_DAYS = 90;

    /**
     * @param  array<mixed>  $params
     * @return array{ok: true, given: array<string, mixed>, params: array<string, mixed>, group: string}|array{ok: false, error: string}
     */
    public static function resolve(string $report, array $params, string $asOf): array
    {
        if ($report === self::OVERDUE) {
            $group = $params['group'] ?? 'all';

            return in_array($group, self::GROUPS, true) ? ['ok' => true, 'given' => [], 'params' => [], 'group' => (string) $group] : ['ok' => false, 'error' => 'failed'];
        }

        $from = $params['from'] ?? null;
        $to = $params['to'] ?? null;
        $department = $params['department_id'] ?? null;
        $department = is_string($department) && preg_match('/^[1-9]\d{0,9}$/', $department) === 1 ? (int) $department : $department;
        $bucket = $params['bucket'] ?? 'month';
        if (($from === null) !== ($to === null) || ($from !== null && (! Calendar::valid($from) || ! Calendar::valid($to) || $from > $to))
            || ($department !== null && (! is_int($department) || $department < 1)) || ($report === self::CREATED && ! in_array($bucket, self::BUCKETS, true))) {
            return ['ok' => false, 'error' => 'failed'];
        }
        $given = ['from' => $from, 'to' => $to, 'department_id' => $department];

        if ($report === self::CREATED) {
            $from ??= Calendar::monthsBack($asOf, 11);
            $to ??= $asOf;
            if (Calendar::periods((string) $from, (string) $to, (string) $bucket) > Calendar::LIMITS[$bucket]) {
                return ['ok' => false, 'error' => 'too_many_rows'];
            }

            return ['ok' => true, 'given' => [...$given, 'bucket' => $bucket], 'params' => ['from' => $from, 'to' => $to, 'bucket' => $bucket, 'department_id' => $department], 'group' => 'all'];
        }

        $from ??= Calendar::addDays($asOf, 1 - self::APPROVAL_DAYS);
        $to ??= $asOf;
        if (Calendar::diff((string) $from, (string) $to) + 1 > Calendar::MAX_DAYS) {
            return ['ok' => false, 'error' => 'failed'];
        }

        return ['ok' => true, 'given' => $given, 'params' => ['from' => $from, 'to' => $to, 'department_id' => $department], 'group' => 'all'];
    }
}
