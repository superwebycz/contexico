<?php

namespace Tests\Concerns;

/**
 * assertSame for lists of tens of thousands of entries: a failure names the counts and the first entry that differs
 * at once, while assertSame would first build a diff of both whole lists, which takes minutes at that size.
 */
trait ComparesLongLists
{
    /**
     * Fails unless $actual is exactly $expected (same entries, types and order).
     *
     * @param  list<mixed>  $expected
     * @param  list<mixed>  $actual
     */
    protected function assertSameLongList(array $expected, array $actual, string $message = ''): void
    {
        $at = 0;
        while (array_key_exists($at, $expected) && array_key_exists($at, $actual) && $expected[$at] === $actual[$at]) {
            $at++;
        }
        $same = $at === count($expected) && $at === count($actual);

        $this->assertTrue($same, $same ? '' : ltrim(sprintf('%s %d entries instead of %d, the first difference at %d: expected %s, got %s', $message, count($actual), count($expected), $at,
            array_key_exists($at, $expected) ? var_export($expected[$at], true) : 'no entry', array_key_exists($at, $actual) ? var_export($actual[$at], true) : 'no entry')));
    }
}
