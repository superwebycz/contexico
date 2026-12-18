<?php

namespace Reports\Report;

/**
 * R3 Kdo kolik schválil (milestone 20): decisions of approval steps (approved or rejected, decided in the period);
 * waiting, active and cancelled steps never count. Two levels of the same document are two decisions. The time of a
 * decision is decided_at − activated_at as the core measures it; average and longest only from steps with
 * activated_at (the average of a person is weighted by the timed steps of each outcome). Rows by total descending,
 * then user id; durations in whole seconds.
 */
final class ApprovalsByPerson
{
    /**
     * @param  array<mixed>  $decisions  rows of /stats/decisions
     * @param  array<string, mixed>  $params  from, to, department_id
     * @return array{head: array<string, mixed>, rows: list<array{group: string, row: array<string, mixed>}>}
     */
    public static function compute(array $decisions, array $params, string $zone): array
    {
        $people = [];
        $all = ['approved' => 0, 'rejected' => 0, 'seconds' => 0.0, 'timed' => 0];
        foreach ($decisions as $decision) {
            if (! is_array($decision)) {
                continue;
            }
            $user = $decision['user_id'] ?? null;
            $outcome = $decision['outcome'] ?? null;
            $count = $decision['count'] ?? null;
            if (! is_int($user) || ! in_array($outcome, ['approved', 'rejected'], true) || ! is_int($count) || $count < 0) {
                continue;
            }
            $person = $people[$user] ?? ['approved' => 0, 'rejected' => 0, 'seconds' => 0.0, 'timed' => 0, 'max' => null];
            $person[$outcome] += $count;
            $all[$outcome] += $count;
            $timed = is_int($decision['timed'] ?? null) ? $decision['timed'] : 0;
            $average = $decision['avg_seconds'] ?? null;
            if ($timed > 0 && (is_int($average) || is_float($average))) {
                $person['seconds'] += $average * $timed;
                $person['timed'] += $timed;
                $all['seconds'] += $average * $timed;
                $all['timed'] += $timed;
            }
            $max = $decision['max_seconds'] ?? null;
            if (is_int($max) || is_float($max)) {
                $person['max'] = max($person['max'] ?? $max, (int) round($max));
            }
            $people[$user] = $person;
        }

        $rows = [];
        foreach ($people as $user => $person) {
            $rows[] = [
                'user_id' => $user,
                'approved' => $person['approved'],
                'rejected' => $person['rejected'],
                'total' => $person['approved'] + $person['rejected'],
                'avg_seconds' => self::average($person['seconds'], $person['timed']),
                'max_seconds' => $person['max'],
            ];
        }
        usort($rows, fn (array $a, array $b) => $b['total'] <=> $a['total'] ?: $a['user_id'] <=> $b['user_id']);

        return [
            'head' => ['params' => $params, 'timezone' => $zone, 'tiles' => ['decisions' => $all['approved'] + $all['rejected'], 'approved' => $all['approved'], 'rejected' => $all['rejected'], 'avg_seconds' => self::average($all['seconds'], $all['timed'])]],
            'rows' => array_map(fn (array $row) => ['group' => '', 'row' => $row], $rows),
        ];
    }

    private static function average(float $seconds, int $timed): ?int
    {
        return $timed === 0 ? null : (int) round($seconds / $timed);
    }
}
