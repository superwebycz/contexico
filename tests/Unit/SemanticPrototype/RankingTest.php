<?php

namespace Tests\Unit\SemanticPrototype;

use PHPUnit\Framework\TestCase;
use SemanticPrototype\Ranking;
use SemanticPrototype\Vectors;

class RankingTest extends TestCase
{
    public function test_reciprocal_rank_fusion_adds_one_over_k_plus_rank(): void
    {
        $this->assertSame([2, 1, 4, 3], Ranking::fuse([[1, 2, 3], [2, 4]]), '2: 1/62 + 1/61, 1: 1/61, 4: 1/62, 3: 1/63.');
        $this->assertSame([2, 1, 3], Ranking::fuse([[1, 2], [3, 2]]), 'k = 60: two second places beat one first place.');
        $this->assertSame([1, 2, 3], Ranking::fuse([[1, 2], [3, 2]], 0), 'k = 0: all three score 1; ties keep the order in which documents were first seen.');
        $this->assertSame([1, 2, 3, 4], Ranking::fuse([[1, 3], [2, 4]]));
        $this->assertSame([], Ranking::fuse([[], []]));
    }

    public function test_recall_reciprocal_rank_and_the_summary(): void
    {
        $this->assertSame(0.5, Ranking::recallAt([5, 1, 9], [1, 2], 10));
        $this->assertSame(0.0, Ranking::recallAt([5, 9, 1], [1], 2), 'Only the first k count.');
        $this->assertSame(0.0, Ranking::recallAt([5], [], 10));
        $this->assertSame(1 / 3, Ranking::reciprocalRank([5, 9, 1, 2], [1, 2]));
        $this->assertSame(0.0, Ranking::reciprocalRank([], [1]));

        $summary = Ranking::summary([
            ['found' => [1, 2], 'expected' => [1], 'ms' => 10.0],
            ['found' => [3, 4], 'expected' => [4], 'ms' => 30.0],
            ['found' => [], 'expected' => [7], 'ms' => 2.0],
        ]);
        $this->assertSame(['queries' => 3, 'recall_at_10' => 0.667, 'mrr' => 0.5, 'empty' => 1, 'missed' => 1, 'unlabeled' => 0.7, 'average_ms' => 14.0, 'worst_ms' => 30.0], $summary);
        $this->assertSame(0, Ranking::summary([])['queries']);
    }

    public function test_vectors_are_packed_as_float32_and_compared_by_dot_product(): void
    {
        $vector = Vectors::normalize([3.0, 4.0]);
        $this->assertEqualsWithDelta([0.6, 0.8], $vector, 1e-9);
        $this->assertEqualsWithDelta($vector, Vectors::unpack(Vectors::pack($vector)), 1e-6);
        $this->assertSame(8, strlen(Vectors::pack($vector)));
        $this->assertEqualsWithDelta(1.0, Vectors::dot($vector, $vector), 1e-9);
        $this->assertSame([0.0, 0.0], Vectors::normalize([0.0, 0.0]));

        $this->expectException(\InvalidArgumentException::class);
        Vectors::dot([1.0], [1.0, 0.0]);
    }
}
