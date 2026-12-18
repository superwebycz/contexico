<?php

namespace Tests\Unit;

use App\Search\DateTokens;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ComparesLongLists;
use Tests\TestCase;

/**
 * Milestone 16, part C: dates written in the usual ways get one canonical form for search.
 */
class DateTokensTest extends TestCase
{
    use ComparesLongLists;

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function texts(): array
    {
        return [
            'dotted with spaces' => ['Datum vystavení: 17. 10. 2026', ['2026-10-17']],
            'dotted' => ['17.10.2026', ['2026-10-17']],
            'dotted with leading zeros' => ['03.04.2026', ['2026-04-03']],
            'Czech month name' => ['V Praze dne 17. října 2026', ['2026-10-17']],
            'Czech months in other cases' => ['od 1. ledna 2026 do 28. února 2026', ['2026-01-01', '2026-02-28']],
            'Czech month in capitals' => ['17. ŘÍJNA 2026', ['2026-10-17']],
            'Czech month without diacritics' => ['17. rijna 2026', ['2026-10-17']],
            'ISO' => ['issued 2026-10-17', ['2026-10-17']],
            'English month first' => ['October 17, 2026', ['2026-10-17']],
            'English short month first' => ['Oct 17 2026', ['2026-10-17']],
            'English ordinal' => ['October 17th, 2026', ['2026-10-17']],
            'English day first' => ['17 Oct 2026', ['2026-10-17']],
            'English day first long' => ['17 October 2026', ['2026-10-17']],
            'US slash' => ['10/17/2026', ['2026-10-17']],
            'European slash' => ['17/10/2026', ['2026-10-17']],
            'ambiguous slash gives both readings' => ['03/04/2026', ['2026-03-04', '2026-04-03']],
            'same reading once' => ['04/04/2026', ['2026-04-04']],
            'several dates once each' => ['17.10.2026, 2026-10-17 a 18. 10. 2026', ['2026-10-17', '2026-10-18']],
            'impossible day' => ['31.02.2026', []],
            'impossible month' => ['17.13.2026', []],
            'not a month name' => ['17. faktury 2026', []],
            'invoice number' => ['faktura 2026-0412', []],
            'no year' => ['17. 10.', []],
            'digits only' => ['VS 17102026', []],
            'year out of range' => ['17.10.1850', []],
            'part of a longer number' => ['117.10.2026', []],
        ];
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('texts')]
    public function test_dates_are_found_in_the_canonical_form(string $text, array $expected): void
    {
        $this->assertSame($expected, DateTokens::find($text));
    }

    /**
     * Written dates that overlap (one candidate inside another) and the Office layout; the expected results are those
     * of the reading before milestone 27 (refinement 20: the faster check gives exactly the same result).
     *
     * @return array<string, array{string, list<string>, list<string>}>
     */
    public static function overlappingTexts(): array
    {
        return [
            'ISO before an overlapping dotted date' => ['17. 10. 2026-10-18', ['2026-10-18'], ['2026-10-18']],
            'dotted date inside ISO and dots' => ['2026-10-17. 11. 2026', ['2026-10-17'], ['2026-10-17']],
            'slash date glued to ISO' => ['2026-03-04/05/2026', ['2026-03-04'], ['2026-03-04']],
            'chained dotted dates' => ['1. 2. 2026. 3. 2026', ['2026-02-01'], ['1. 2. 2026']],
            'month names around one year' => ['17. října 2026 října 17 2026', ['2026-10-17'], ['17. října 2026', 'října 17 2026']],
            'an impossible ISO date leaves its digits free' => ['2026-02-31. 10. 2026', ['2026-10-31'], ['31. 10. 2026']],
            'ordinal glued to ISO' => ['October 17th, 2026-10-18', ['2026-10-18'], ['2026-10-18']],
            'Office row with date, time and duration' => ["2026-10-17 14:30   1 234,50   Položka   26:15:00\n2026-10-18 08:05:09   17. 10. 2026", ['2026-10-17', '2026-10-18'], ['2026-10-17', '2026-10-18', '17. 10. 2026']],
            'cells divided by three spaces' => ['17.10.2026   18.10.2026   10/19/2026   20 Oct 2026', ['2026-10-17', '2026-10-18', '2026-10-19', '2026-10-20'], ['17.10.2026', '18.10.2026', '10/19/2026', '20 Oct 2026']],
            'CRLF lines' => ["Datum vystavení:\r\n17. 10. 2026\r\nSplatnost: 31. října 2026\r\n", ['2026-10-17', '2026-10-31'], ['17. 10. 2026', '31. října 2026']],
            'Unicode around dates' => ["😀17. 10. 2026😀\u{00A0}Oct\u{00A0}18, 2026 ß 19. ŘÍJNA 2026", ['2026-10-17', '2026-10-18', '2026-10-19'], ['17. 10. 2026', "Oct\u{00A0}18, 2026", '19. ŘÍJNA 2026']],
            'ambiguous slash and the same day again' => ['03/04/2026 2026-03-04 4. 3. 2026', ['2026-03-04', '2026-04-03'], ['03/04/2026', '2026-03-04', '4. 3. 2026']],
        ];
    }

    /**
     * @param  list<string>  $dates
     * @param  list<string>  $written
     */
    #[DataProvider('overlappingTexts')]
    public function test_overlapping_dates_give_the_same_result_as_before(string $text, array $dates, array $written): void
    {
        $this->assertSame($dates, DateTokens::find($text));
        $this->assertSame($written, DateTokens::blank($text)['dates']);
    }

    /**
     * Milestone 27, refinement 20: the stored text of a sheet with a date column of 20 000 rows (a date with a time,
     * an amount, a text, a duration) reads in seconds; before, the check of overlaps walked all dates found so far.
     */
    public function test_twenty_thousand_dates_are_found_in_seconds(): void
    {
        $rows = [];
        $expected = [];
        $day = new \DateTimeImmutable('1970-01-01');
        for ($i = 0; $i < 20000; $i++) {
            $date = $day->modify("+$i days");
            $expected[] = $date->format('Y-m-d');
            $rows[] = $date->format('Y-m-d').' 08:30'."\t".(1000 + $i).',50'."\tPoložka $i\t26:15:00";
        }
        $text = implode("\n", $rows);

        $start = microtime(true);
        $found = DateTokens::find($text);
        $elapsed = microtime(true) - $start;

        $this->assertSameLongList($expected, $found);
        $this->assertLessThan(2.0, $elapsed, 'The check of overlaps must not walk all dates found so far.');
    }

    public function test_a_query_gives_its_dates_in_order_and_the_other_words(): void
    {
        $query = DateTokens::inQuery('faktura 17. října 2026 Alza 03/04/2026');

        $this->assertSame([['2026-10-17'], ['2026-03-04', '2026-04-03']], $query['groups']);
        $this->assertSame('faktura Alza', trim((string) preg_replace('/\s+/', ' ', $query['rest'])));
        $this->assertSame(['groups' => [], 'rest' => 'faktura 2026'], DateTokens::inQuery('faktura 2026'));
    }

    public function test_the_pattern_finds_every_written_form_of_a_date_and_nothing_else(): void
    {
        $pattern = '~'.DateTokens::pattern(['2026-10-17']).'~u';

        foreach (['17. 10. 2026', '17.10.2026', '17. října 2026', '17. ŘÍJNA 2026', '2026-10-17', 'October 17, 2026', 'Oct 17 2026', '17 Oct 2026', '17 October 2026', '10/17/2026', '17/10/2026'] as $written) {
            $this->assertSame(1, preg_match($pattern, "Datum: $written.", $match), $written);
            $this->assertSame($written, $match[0]);
        }

        foreach (['18.10.2026', '17.10.2025', '117.10.2026', '2026-10-170', '17. listopadu 2026'] as $other) {
            $this->assertSame(0, preg_match($pattern, $other), $other);
        }
    }
}
