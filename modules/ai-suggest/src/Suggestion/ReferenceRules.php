<?php

namespace AiSuggest\Suggestion;

use AiSuggest\Text\Folding;

/**
 * Document numbers as Contexico's linking reads them (ReferenceNumbers of the core, milestone 18) — the same
 * rules, kept in step by hand, so that the module sends only references the core will accept: a number token is
 * letters and digits joined by - / . _ with at least one digit; a capital prefix of 2–5 letters may be followed by
 * one space ("PO 4183"); the canonical form writes letters upper case without diacritics, strips leading zeros of
 * digit groups and joins the groups with a hyphen (FV/2026/0042 = FV-2026-42); never a date, an amount, an IBAN, a
 * Czech VAT number or an identifier after its label. Contexico checks every reference again.
 */
final class ReferenceRules
{
    public const MAX_LENGTH = 60;

    private const WINDOW = 2000;

    private const TOKEN = '/(?<![\p{L}\p{N}])(?:(?<prefix>\p{Lu}{2,5}) (?=\p{N}))?[\p{L}\p{N}]+(?:[\-\/._][\p{L}\p{N}]+)*(?(prefix)(?:(?<=\p{N}) \p{N}{3,}(?![\p{L}\p{N}]))?)/u';

    private const IDENTIFIER_LABELS = ['ico', 'ic', 'dic', 'vat', 'vat id', 'vat no', 'vat id no', 'vat number', 'vat registration no', 'vat registration number', 'company id', 'company no', 'company number', 'company registration no', 'company registration number', 'reg no', 'tax id', 'employer id', 'employer id number', 'employer identification number', 'australian business number', 'ust idnr', 'ust id', 'umsatzsteuer id', 'uid nr', 'iban', 'swift', 'bic'];

    private const CASED_IDENTIFIER_LABELS = ['EIN', 'FEIN', 'ABN'];

    public static function canonical(string $token): string
    {
        $groups = preg_split('/[^\p{L}\p{N}]+|(?<=\p{L})(?=\p{N})|(?<=\p{N})(?=\p{L})/u', $token, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return implode('-', array_map(function (string $group) {
            if (preg_match('/^\p{N}+$/u', $group) === 1) {
                $trimmed = ltrim($group, '0');

                return $trimmed === '' ? '0' : $trimmed;
            }

            return mb_strtoupper(Folding::fold($group));
        }, $groups));
    }

    public static function acceptable(string $token): bool
    {
        $compact = (string) preg_replace('/[^\p{L}\p{N}]/u', '', $token);

        if (mb_strlen($token) > self::MAX_LENGTH || mb_strlen($compact) < 4 || preg_match('/\p{N}/u', $compact) !== 1) {
            return false;
        }
        if (preg_match('/^(\p{L}{2,5}) \p{N}/u', $token, $prefix) === 1 && (in_array(Folding::fold($prefix[1]), self::IDENTIFIER_LABELS, true) || in_array($prefix[1], self::CASED_IDENTIFIER_LABELS, true))) {
            return false;
        }
        if (preg_match('/^\p{N}+$/u', $compact) === 1) {
            return strlen($compact) >= 5 && ! self::dateOrAmount($token);
        }

        return preg_match('/^[A-Z]{2}\d{2}$/i', $token) !== 1 && preg_match('/^CZ\d{8,10}$/i', $compact) !== 1;
    }

    /**
     * The number as a whole token of the text inside an occurrence of the evidence (whitespace of the evidence matches
     * any whitespace of the text, line breaks stay), with the same canonical form, a number by the rules itself and
     * not right after an identifier label on its line — as the text writes it; null when there is none (an evidence
     * that cuts a longer number finds none). The same check as Contexico's.
     */
    public static function inText(string $number, string $evidence, string $text): ?string
    {
        $canonical = self::canonical($number);
        $words = preg_split('/\s+/u', $evidence, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === [] || ! preg_match_all('/'.implode('\s+', array_map(fn (string $word) => preg_quote($word, '/'), $words)).'/u', $text, $matches, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        foreach ($matches[0] as [$occurrence, $at]) {
            $start = self::lineStart($text, $at);
            $end = self::lineEnd($text, $at + strlen($occurrence));
            if ($start === null || $end === null) {
                continue;
            }
            $window = substr($text, $start, $end - $start);
            $from = mb_strlen(substr($text, $start, $at - $start));
            $to = $from + mb_strlen($occurrence);
            foreach (self::tokens($window) as $token) {
                if ($token['offset'] >= $from && $to >= $token['offset'] + $token['length'] && self::canonical($token['token']) === $canonical
                    && self::acceptable($token['token']) && ! self::afterIdentifierLabel(mb_substr($window, 0, $token['offset']))) {
                    return $token['token'];
                }
            }
        }

        return null;
    }

    /**
     * Every number token of the text with its character offset, in order.
     *
     * @return list<array{token: string, offset: int, length: int}>
     */
    public static function tokens(string $text): array
    {
        if (preg_match_all(self::TOKEN, $text, $matches, PREG_OFFSET_CAPTURE) === false) {
            return [];
        }
        $tokens = [];
        $byte = 0;
        $char = 0;
        foreach ($matches[0] as [$token, $byteOffset]) {
            $char += mb_strlen(substr($text, $byte, $byteOffset - $byte));
            $byte = $byteOffset;
            if (preg_match('/\p{N}/u', $token) === 1) {
                $tokens[] = ['token' => $token, 'offset' => $char, 'length' => mb_strlen($token)];
            }
        }

        return $tokens;
    }

    private static function lineStart(string $text, int $at): ?int
    {
        $from = max(0, $at - self::WINDOW);
        $before = substr($text, $from, $at - $from);
        $line = strrpos($before, "\n");
        if ($line !== false || $from === 0) {
            return $line === false ? 0 : $from + $line + 1;
        }
        $space = strpos($before, ' ');

        return $space === false ? null : $from + $space + 1;
    }

    private static function lineEnd(string $text, int $at): ?int
    {
        $after = substr($text, $at, self::WINDOW);
        $line = strpos($after, "\n");
        if ($line !== false || $at + strlen($after) >= strlen($text)) {
            return $line === false ? strlen($text) : $at + $line;
        }
        $space = strrpos($after, ' ');

        return $space === false ? null : $at + $space;
    }

    private static function afterIdentifierLabel(string $before): bool
    {
        $line = mb_substr((string) strrchr("\n".$before, "\n"), 1);
        $window = mb_substr($line, -40);
        if (preg_match('/(?<![\p{L}\p{N}])(?:'.implode('|', self::CASED_IDENTIFIER_LABELS).')[^\p{L}\p{N}]*$/u', $window) === 1) {
            return true;
        }
        $tail = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', Folding::fold($window)));

        foreach (self::IDENTIFIER_LABELS as $label) {
            if ($tail === $label || str_ends_with($tail, ' '.$label)) {
                return true;
            }
        }

        return false;
    }

    private static function dateOrAmount(string $token): bool
    {
        $day = '(?:0?[1-9]|[12]\d|3[01])';
        $month = '(?:0?[1-9]|1[0-2])';
        $year = '(?:19|20)\d{2}';
        $sep = '[.\/\-_]';
        foreach ([
            "^$day$sep$month$sep(?:\\d{2}|\\d{4})$",
            "^$month$sep$day$sep(?:\\d{2}|\\d{4})$",
            "^$year$sep$month$sep$day$",
            "^$month$sep$year$",
            "^$year$sep$month$",
            '^\d+[.,]\d{2}$',
            '^\d{1,3}(?:[.,]\d{3})+(?:[.,]\d{2})?$',
        ] as $pattern) {
            if (preg_match('/'.$pattern.'/', $token) === 1) {
                return true;
            }
        }

        return false;
    }
}
