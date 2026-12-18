<?php

namespace App\Search;

/**
 * Dates written in the usual ways, turned into one canonical form (Y-m-d) for search (milestone 16): 17. 10. 2026,
 * 17.10.2026, 17. října 2026 (any case of a Czech month), 2026-10-17, October 17, 2026, 17 Oct 2026,
 * 17 October 2026 and 10/17/2026. A slash date whose both numbers are 1–12 (03/04/2026) is ambiguous and gives
 * both readings. Ranges and relative dates are not recognised.
 */
final class DateTokens
{
    /**
     * Month names and their forms, without diacritics, lower case.
     */
    private const MONTHS = [
        1 => ['leden', 'ledna', 'lednu', 'lednem', 'january', 'jan'],
        2 => ['unor', 'unora', 'unoru', 'unorem', 'february', 'feb'],
        3 => ['brezen', 'brezna', 'breznu', 'breznem', 'march', 'mar'],
        4 => ['duben', 'dubna', 'dubnu', 'dubnem', 'april', 'apr'],
        5 => ['kveten', 'kvetna', 'kvetnu', 'kvetnem', 'may'],
        6 => ['cerven', 'cervna', 'cervnu', 'cervnem', 'june', 'jun'],
        7 => ['cervenec', 'cervence', 'cervenci', 'cervencem', 'july', 'jul'],
        8 => ['srpen', 'srpna', 'srpnu', 'srpnem', 'august', 'aug'],
        9 => ['zari', 'zarim', 'september', 'sept', 'sep'],
        10 => ['rijen', 'rijna', 'rijnu', 'rijnem', 'october', 'oct'],
        11 => ['listopad', 'listopadu', 'listopadem', 'november', 'nov'],
        12 => ['prosinec', 'prosince', 'prosinci', 'prosincem', 'december', 'dec'],
    ];

    /**
     * Every date in a text, canonical and unique.
     *
     * @return list<string>
     */
    public static function find(string $text): array
    {
        $dates = [];
        foreach (self::matches($text) as $match) {
            array_push($dates, ...$match['dates']);
        }

        return array_values(array_unique($dates));
    }

    /**
     * The dates of a search query and the query without them; each date written in the query is one group of
     * readings (two for an ambiguous slash date).
     *
     * @return array{groups: list<list<string>>, rest: string}
     */
    public static function inQuery(string $query): array
    {
        $groups = [];
        $rest = $query;
        foreach (array_reverse(self::matches($query)) as $match) {
            $groups[] = $match['dates'];
            $rest = substr_replace($rest, ' ', $match['offset'], $match['length']);
        }

        return ['groups' => array_reverse($groups), 'rest' => $rest];
    }

    /**
     * Whether a word (folded: lower case without diacritics) is the name of a month in one of its forms.
     */
    public static function isMonthName(string $folded): bool
    {
        foreach (self::MONTHS as $names) {
            if (in_array($folded, $names, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The text with every date written in it blanked out (same byte length) and the dates as written (milestone 18:
     * a date is never read as a document number).
     *
     * @return array{text: string, dates: list<string>}
     */
    public static function blank(string $text): array
    {
        $written = [];
        foreach (self::matches($text) as $match) {
            $written[] = substr($text, $match['offset'], $match['length']);
            $text = substr_replace($text, str_repeat(' ', $match['length']), $match['offset'], $match['length']);
        }

        return ['text' => $text, 'dates' => $written];
    }

    /**
     * A regular expression (PHP with the ~ delimiter, MariaDB REGEXP_INSTR) for the usual written forms of the
     * given canonical dates, case and diacritics insensitive: shows where a date of the query was found.
     *
     * @param  list<string>  $dates
     */
    public static function pattern(array $dates): string
    {
        $forms = [];
        foreach ($dates as $date) {
            [$year, $month, $day] = array_map('intval', explode('-', $date));
            $names = implode('|', array_map(TextFolder::regex(...), self::MONTHS[$month] ?? []));
            [$d, $m] = ['0?'.$day, '0?'.$month];
            array_push($forms, "$year-$m-$d", "$d\\.\\s?$m\\.\\s?$year", "$m/$d/$year", "$d/$m/$year");
            if ($names !== '') {
                array_push($forms, "$d\\.?\\s+(?:$names)\\.?,?\\s+$year", "(?:$names)\\.?\\s+$d(?:st|nd|rd|th)?,?\\s+$year");
            }
        }

        return '(?i)(?<![\p{L}\p{N}])(?:'.implode('|', $forms).')(?!\d)';
    }

    /**
     * @return list<array{offset: int, length: int, dates: list<string>}>
     */
    private static function matches(string $text): array
    {
        $found = [];
        $taken = str_repeat("\0", strlen($text));
        $months = implode('|', array_map(fn (string $name) => preg_quote($name, '/'), array_merge(...array_values(self::MONTHS))));
        $patterns = [
            'iso' => '/(?<!\d)(\d{4})-(\d{1,2})-(\d{1,2})(?!\d)/u',
            'dotted' => '/(?<![\d.])(\d{1,2})\.\s?(\d{1,2})\.\s?(\d{4})(?!\d)/u',
            'slash' => '/(?<![\d\/])(\d{1,2})\/(\d{1,2})\/(\d{4})(?!\d)/u',
            'day_month' => '/(?<![\p{L}\d])(\d{1,2})\.?\s+(\p{L}+)\.?,?\s+(\d{4})(?!\d)/u',
            'month_day' => '/(?<![\p{L}\d])(\p{L}+)\.?\s+(\d{1,2})(?:st|nd|rd|th)?,?\s+(\d{4})(?!\d)/u',
        ];
        foreach ($patterns as $kind => $pattern) {
            preg_match_all($pattern, $text, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($all as $match) {
                [$whole, $offset] = $match[0];
                if (self::overlaps($taken, $offset, strlen($whole))) {
                    continue;
                }
                $dates = match ($kind) {
                    'iso' => self::date((int) $match[1][0], (int) $match[2][0], (int) $match[3][0]),
                    'dotted' => self::date((int) $match[3][0], (int) $match[2][0], (int) $match[1][0]),
                    'slash' => array_values(array_unique([...self::date((int) $match[3][0], (int) $match[1][0], (int) $match[2][0]), ...self::date((int) $match[3][0], (int) $match[2][0], (int) $match[1][0])])),
                    'day_month' => self::date((int) $match[3][0], self::month($match[2][0], $months), (int) $match[1][0]),
                    'month_day' => self::date((int) $match[3][0], self::month($match[1][0], $months), (int) $match[2][0]),
                };
                if ($dates !== []) {
                    $found[] = ['offset' => $offset, 'length' => strlen($whole), 'dates' => $dates];
                    self::take($taken, $offset, strlen($whole));
                }
            }
        }
        usort($found, fn (array $a, array $b) => $a['offset'] <=> $b['offset']);

        return $found;
    }

    private static function month(string $name, string $months): int
    {
        $folded = TextFolder::fold($name);
        if (preg_match('/^('.$months.')$/u', $folded) !== 1) {
            return 0;
        }
        foreach (self::MONTHS as $number => $names) {
            if (in_array($folded, $names, true)) {
                return $number;
            }
        }

        return 0;
    }

    /**
     * @return list<string> the canonical date, or nothing for an impossible one
     */
    private static function date(int $year, int $month, int $day): array
    {
        return $year >= 1900 && $year <= 2199 && checkdate($month, $day, $year) ? [sprintf('%04d-%02d-%02d', $year, $month, $day)] : [];
    }

    /**
     * Whether a byte range overlaps a date found before: $taken is the set of occupied byte positions of the text
     * (one byte per position, "\1" when occupied), so the check costs the length of the range, not the number of
     * dates (milestone 27, refinement 20).
     */
    private static function overlaps(string $taken, int $offset, int $length): bool
    {
        return str_contains(substr($taken, $offset, $length), "\1");
    }

    /**
     * Marks a byte range of the text as occupied by a date.
     */
    private static function take(string &$taken, int $offset, int $length): void
    {
        for ($position = $offset; $position < $offset + $length; $position++) {
            $taken[$position] = "\1";
        }
    }
}
