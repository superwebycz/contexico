<?php

namespace App\ExtApi\Stats;

use App\ExtApi\ExtApiException;
use App\Reports\TimeBuckets;
use Illuminate\Support\Facades\DB;

/**
 * GET /api/ext/v1/stats/decisions (scope stats:read, milestone 20): approval steps decided (approved or rejected) in
 * the range, per person and outcome, over the live approval tables (never the audit). The time of a decision is
 * TIMESTAMPDIFF over the columns (the difference of the stored UTC strings, right also across a change of the clock);
 * only steps with activated_at are timed. The department is the one of the approval round.
 */
class Decisions
{
    public function __construct(private readonly StatementCap $cap) {}

    /**
     * @return list<array{user_id: int, outcome: string, count: int, timed: int, avg_seconds: float|null, max_seconds: int|null}>
     */
    public function count(string $from, string $to, string $zone, ?int $department): array
    {
        $range = TimeBuckets::range($from, $to, $zone);
        $max = (int) config('contexico.stats.max_rows');
        $query = DB::table('approval_steps as s')
            ->join('approval_instances as i', 'i.id', '=', 's.approval_instance_id')
            ->selectRaw('s.decided_by AS user_id, s.status AS outcome, COUNT(*) AS decisions, SUM(s.activated_at IS NOT NULL) AS timed')
            ->selectRaw('AVG(TIMESTAMPDIFF(SECOND, s.activated_at, s.decided_at)) AS avg_seconds, MAX(TIMESTAMPDIFF(SECOND, s.activated_at, s.decided_at)) AS max_seconds')
            ->whereIn('s.status', ['approved', 'rejected'])
            ->whereNotNull('s.decided_by')
            ->where('s.decided_at', '>=', $range['from'])
            ->where('s.decided_at', '<', $range['to'])
            ->when($department !== null, fn ($q) => $q->where('i.department_id', $department))
            ->groupBy('s.decided_by', 's.status')
            ->orderBy('s.decided_by')
            ->orderBy('s.status')
            ->limit($max + 1);

        $rows = $this->cap->select($query);
        if (count($rows) > $max) {
            throw new ExtApiException(422, 'too_many_rows', 'More than '.$max.' rows; choose a shorter range.');
        }

        return array_map(fn (array $row) => [
            'user_id' => (int) $row['user_id'],
            'outcome' => (string) $row['outcome'],
            'count' => (int) $row['decisions'],
            'timed' => (int) $row['timed'],
            'avg_seconds' => $row['avg_seconds'] === null ? null : round((float) $row['avg_seconds'], 4),
            'max_seconds' => $row['max_seconds'] === null ? null : (int) $row['max_seconds'],
        ], $rows);
    }
}
