<?php

namespace Tests\Unit;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Concerns\ComparesLongLists;

/**
 * The comparison of the long lists in the speed tests of DateTokens and ReferenceNumbers: a wrong list of 40 000
 * entries fails within a second and names where it differs, instead of hanging while a diff is built.
 */
class ComparesLongListsTest extends TestCase
{
    use ComparesLongLists;

    /**
     * @return list<string>
     */
    private static function numbers(): array
    {
        return array_map(fn (int $i) => 'OBJ-2026-'.$i, range(10000, 49999));
    }

    public function test_the_same_long_list_passes(): void
    {
        $this->assertSameLongList(self::numbers(), self::numbers());
        $this->assertSameLongList([], []);
    }

    /**
     * @return array<string, array{list<mixed>, string}>
     */
    public static function wrongLists(): array
    {
        $numbers = self::numbers();
        $twice = array_merge(...array_map(fn (string $number) => [$number, $number], $numbers));
        $changed = array_map(fn (string $number) => $number === 'OBJ-2026-35000' ? 'OBJ-2026-35001' : $number, $numbers);
        $typed = $numbers;
        $typed[0] = 10000;

        return [
            'every entry twice' => [$twice, '80000 entries instead of 40000, the first difference at 1: expected \'OBJ-2026-10001\', got \'OBJ-2026-10000\''],
            'one more entry' => [[...$numbers, 'OBJ-2026-50000'], '40001 entries instead of 40000, the first difference at 40000: expected no entry, got \'OBJ-2026-50000\''],
            'one entry less' => [array_slice($numbers, 0, -1), '39999 entries instead of 40000, the first difference at 39999: expected \'OBJ-2026-49999\', got no entry'],
            'one entry changed' => [$changed, '40000 entries instead of 40000, the first difference at 25000: expected \'OBJ-2026-35000\', got \'OBJ-2026-35001\''],
            'another type' => [$typed, '40000 entries instead of 40000, the first difference at 0: expected \'OBJ-2026-10000\', got 10000'],
        ];
    }

    /**
     * @param  list<mixed>  $actual
     */
    #[DataProvider('wrongLists')]
    public function test_a_wrong_long_list_fails_at_once_and_names_the_first_difference(array $actual, string $difference): void
    {
        $start = microtime(true);
        try {
            $this->assertSameLongList(self::numbers(), $actual, 'Numbers:');
            $failure = null;
        } catch (AssertionFailedError $e) {
            $failure = $e->getMessage();
        }
        $elapsed = microtime(true) - $start;

        $this->assertNotNull($failure, 'A wrong list must fail.');
        $this->assertStringStartsWith('Numbers: '.$difference, $failure);
        $this->assertLessThan(1000, strlen($failure), 'The message names one entry, not the whole lists.');
        $this->assertLessThan(1.0, $elapsed, 'No diff of the whole lists is built.');
    }
}
