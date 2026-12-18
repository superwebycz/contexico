<?php

namespace SemanticPrototype;

/**
 * Reciprocal Rank Fusion and the measures of the prototype: Recall@k and the reciprocal rank of the first
 * expected document (averaged to MRR).
 */
final class Ranking
{
    public const RRF_K = 60;

    /**
     * Score of a document = Σ 1 / (k + rank) over the rankings it appears in (rank from 1).
     *
     * @param  list<list<int>>  $rankings  document ids, best first
     * @return list<int>
     */
    public static function fuse(array $rankings, int $k = self::RRF_K): array
    {
        $scores = [];
        $firstSeen = [];
        $order = 0;

        foreach ($rankings as $ranking) {
            foreach (array_values($ranking) as $index => $documentId) {
                $scores[$documentId] = ($scores[$documentId] ?? 0.0) + 1 / ($k + $index + 1);
                $firstSeen[$documentId] ??= $order++;
            }
        }
        $ids = array_keys($scores);
        usort($ids, fn (int $a, int $b) => [$scores[$b], $firstSeen[$a]] <=> [$scores[$a], $firstSeen[$b]]);

        return $ids;
    }

    /**
     * @param  list<int>  $found
     * @param  list<int>  $expected
     */
    public static function recallAt(array $found, array $expected, int $k): float
    {
        if ($expected === []) {
            return 0.0;
        }

        return count(array_intersect(array_slice($found, 0, $k), $expected)) / count(array_unique($expected));
    }

    /**
     * @param  list<int>  $found
     * @param  list<int>  $expected
     */
    public static function reciprocalRank(array $found, array $expected): float
    {
        foreach (array_values($found) as $index => $documentId) {
            if (in_array($documentId, $expected, true)) {
                return 1 / ($index + 1);
            }
        }

        return 0.0;
    }

    /**
     * Unlabeled = results in the top k that are not among the expected documents: noise or a correct document
     * nobody labelled; it is reported next to Recall@k, not counted as an error.
     *
     * @param  list<array{found: list<int>, expected: list<int>, ms: float}>  $runs
     * @return array{queries: int, recall_at_10: float, mrr: float, empty: int, missed: int, unlabeled: float, average_ms: float, worst_ms: float}
     */
    public static function summary(array $runs, int $k = 10): array
    {
        $count = count($runs);

        return [
            'queries' => $count,
            'recall_at_10' => $count === 0 ? 0.0 : round(array_sum(array_map(fn (array $run) => self::recallAt($run['found'], $run['expected'], $k), $runs)) / $count, 3),
            'mrr' => $count === 0 ? 0.0 : round(array_sum(array_map(fn (array $run) => self::reciprocalRank($run['found'], $run['expected']), $runs)) / $count, 3),
            'empty' => count(array_filter($runs, fn (array $run) => $run['found'] === [])),
            'missed' => count(array_filter($runs, fn (array $run) => array_intersect(array_slice($run['found'], 0, $k), $run['expected']) === [])),
            'unlabeled' => $count === 0 ? 0.0 : round(array_sum(array_map(fn (array $run) => count(array_diff(array_slice($run['found'], 0, $k), $run['expected'])), $runs)) / $count, 1),
            'average_ms' => $count === 0 ? 0.0 : round(array_sum(array_column($runs, 'ms')) / $count, 1),
            'worst_ms' => $count === 0 ? 0.0 : round(max(array_column($runs, 'ms')), 1),
        ];
    }
}
