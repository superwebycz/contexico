<?php

namespace App\Documents;

use App\Classification\RuleText;
use App\Search\TextFolder;

/**
 * Document numbers as the linking sees them (milestone 18): a number token is letters and digits joined by - / . _
 * with at least one digit; a capital letter prefix of 2–5 letters may be followed by one space ("PO 4183") and, after
 * such a prefix, one more digit group of at least three digits may follow a space ("FV 2026 1042"); a search query
 * accepts the prefix in any case ("fv 2026 0042"). The canonical form
 * splits the token into groups at separators, spaces and letter/digit transitions, writes letters upper case without
 * diacritics, strips leading zeros of digit groups and joins the groups with a hyphen: FV-2026-0042, FV/2026/42,
 * fv 2026 0042 and FV2026-0042 are all FV-2026-42, FV20260042 is not. Never "digits only". Pure functions: no
 * database, no documents.
 */
final class ReferenceNumbers
{
    public const MAX_LENGTH = 60;

    private const TOKEN = '/(?<![\p{L}\p{N}])(?:(?<prefix>%s{2,5}) (?=\p{N}))?[\p{L}\p{N}]+(?:[\-\/._][\p{L}\p{N}]+)*(?(prefix)(?:(?<=\p{N}) \p{N}{3,}(?![\p{L}\p{N}]))?)/u';

    /**
     * Labels before a number that make it a company or tax identifier, never a document number.
     */
    private const IDENTIFIER_LABELS = ['ico', 'ic', 'dic', 'vat', 'vat id', 'vat no', 'vat id no', 'vat number', 'vat registration no', 'vat registration number', 'company id', 'company no', 'company number', 'company registration no', 'company registration number', 'reg no', 'tax id', 'employer id', 'employer id number', 'employer identification number', 'australian business number', 'ust idnr', 'ust id', 'umsatzsteuer id', 'uid nr', 'iban', 'swift', 'bic'];

    /**
     * Identifier labels compared with case, so the German "ein" or "fein" before a number is never one.
     */
    private const CASED_IDENTIFIER_LABELS = ['EIN', 'FEIN', 'ABN'];

    /**
     * Every number token of the text with its character offset, in order; $anyCase accepts a lower case prefix
     * before a space (search queries).
     *
     * @return list<array{token: string, offset: int, length: int}>
     */
    public static function tokens(string $text, bool $anyCase = false): array
    {
        if (preg_match_all(sprintf(self::TOKEN, $anyCase ? '\p{L}' : '\p{Lu}'), $text, $matches, PREG_OFFSET_CAPTURE) === false) {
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

    /**
     * The first number token of a value (a metadata field), or null.
     */
    public static function first(string $value): ?string
    {
        return self::tokens($value)[0]['token'] ?? null;
    }

    public static function canonical(string $token): string
    {
        $groups = preg_split('/[^\p{L}\p{N}]+|(?<=\p{L})(?=\p{N})|(?<=\p{N})(?=\p{L})/u', $token, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return implode('-', array_map(function (string $group) {
            if (preg_match('/^\p{N}+$/u', $group) === 1) {
                $trimmed = ltrim($group, '0');

                return $trimmed === '' ? '0' : $trimmed;
            }

            return mb_strtoupper(TextFolder::fold($group));
        }, $groups));
    }

    /**
     * Whether a token can be a document number: at least 4 characters and a digit; a number made only of digits
     * needs at least 5 of them and must not be a date (day, month and year in any order with . / - _, also with a
     * two-digit year, or a month and a year) or an amount (decimals, thousands groups); never an IBAN, a Czech VAT
     * number or an identifier with its label as the prefix ("IČO 12345678").
     */
    public static function acceptable(string $token): bool
    {
        $compact = (string) preg_replace('/[^\p{L}\p{N}]/u', '', $token);

        if (mb_strlen($token) > self::MAX_LENGTH || mb_strlen($compact) < 4 || preg_match('/\p{N}/u', $compact) !== 1) {
            return false;
        }
        if (preg_match('/^(\p{L}{2,5}) \p{N}/u', $token, $prefix) === 1 && (in_array(TextFolder::fold($prefix[1]), self::IDENTIFIER_LABELS, true) || in_array($prefix[1], self::CASED_IDENTIFIER_LABELS, true))) {
            return false;
        }
        if (preg_match('/^\p{N}+$/u', $compact) === 1) {
            return strlen($compact) >= 5 && ! self::dateOrAmount($token);
        }

        return preg_match('/^[A-Z]{2}\d{2}$/i', $token) !== 1 && preg_match('/^CZ\d{8,10}$/i', $compact) !== 1;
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

    /**
     * Whether the text right before a token (same line) names a company or tax identifier ("IČO:", "VAT", "IBAN").
     */
    public static function afterIdentifierLabel(string $before): bool
    {
        $line = mb_substr((string) strrchr("\n".$before, "\n"), 1);
        $window = mb_substr($line, -40);
        if (preg_match('/(?<![\p{L}\p{N}])(?:'.implode('|', self::CASED_IDENTIFIER_LABELS).')[^\p{L}\p{N}]*$/u', $window) === 1) {
            return true;
        }
        $tail = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', TextFolder::fold($window)));

        foreach (self::IDENTIFIER_LABELS as $label) {
            if ($tail === $label || str_ends_with($tail, ' '.$label)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Own numbers in a document name: a letter segment of 2–5 letters, or a segment mixing letters and digits,
     * followed by up to three digit segments; or up to three digit segments alone. Segments are runs of letters and
     * digits separated by exactly one of space _ - / .; the digit segments of one number are all joined the same way
     * (a space after "FV-2026-1042" starts something else, a date or a quantity). After a word (not a capital code)
     * joined by a space the digits alone are a candidate too ("dílo 2026/932" gives 2026/932). "102-order-po-2026-1103-brightline"
     * gives po-2026-1103.
     *
     * @return list<string>
     */
    public static function fromName(string $name): array
    {
        if (preg_match_all('/[\p{L}\p{N}]+/u', $name, $matches, PREG_OFFSET_CAPTURE) === false) {
            return [];
        }

        $segments = $matches[0];
        $numbers = [];
        $count = count($segments);
        for ($i = 0; $i < $count; $i++) {
            $first = $segments[$i][0];
            $letters = preg_match('/^\p{L}{2,5}$/u', $first) === 1;
            $mixed = preg_match('/\p{L}/u', $first) === 1 && preg_match('/\p{N}/u', $first) === 1;
            $digits = preg_match('/^\p{N}+$/u', $first) === 1;
            if (! $letters && ! $mixed && ! $digits) {
                continue;
            }

            $end = $i;
            $kind = null;
            while ($end + 1 < $count && $end - $i < 3 && preg_match('/^\p{N}+$/u', $segments[$end + 1][0]) === 1) {
                $gap = self::gap($name, $segments[$end], $segments[$end + 1]);
                if (! in_array($gap, [' ', '_', '-', '/', '.'], true)) {
                    break;
                }
                $join = $gap === ' ' ? 'space' : 'separator';
                if (! ($letters && $end === $i)) {
                    if ($kind !== null && $kind !== $join) {
                        break;
                    }
                    $kind = $join;
                }
                $end++;
            }
            if ($letters && $end === $i) {
                continue;
            }

            $start = $segments[$i][1];
            $length = $segments[$end][1] + strlen($segments[$end][0]);
            $word = $letters && mb_strtoupper($first) !== $first && self::gap($name, $segments[$i], $segments[$i + 1]) === ' ';
            foreach ([substr($name, $start, $length - $start), ...($word ? [substr($name, $segments[$i + 1][1], $length - $segments[$i + 1][1])] : [])] as $token) {
                if (self::acceptable($token)) {
                    $numbers[] = $token;
                }
            }
            $i = $end;
        }

        return array_values(array_unique($numbers));
    }

    /**
     * The number after each occurrence of a label in a text, with the character span of the label (to drop a label
     * found inside a longer one). On the label's line the first number token follows (at most three words without
     * a digit may stand between, "č.", "No.", "number", but never across a column gap into another cell with words);
     * when the rest of the line is empty, the first token of the next non-empty line — in a text with columns (tab)
     * from the cell under the label, only when that line has the same cells. A token that is not acceptable gives
     * nothing.
     *
     * @param  list<string>  $labels
     * @return list<array{label: string, token: string, start: int, end: int}>
     */
    public static function afterLabels(string $text, array $labels): array
    {
        return array_values(array_filter(self::labelMatches($text, $labels), fn (array $match) => $match['token'] !== null));
    }

    /**
     * Every occurrence of the labels with its span, also those followed by no acceptable number.
     *
     * @param  list<string>  $labels
     * @return list<array{label: string, token: string|null, start: int, end: int}>
     */
    public static function labelMatches(string $text, array $labels): array
    {
        $rule = new RuleText($text);
        $found = [];

        foreach ($labels as $label) {
            $pattern = RuleText::expressionPattern($label);
            if ($pattern === null || preg_match_all($pattern, $rule->normalized, $matches, PREG_OFFSET_CAPTURE) === false) {
                continue;
            }
            $byte = 0;
            $character = 0;
            $originalByte = 0;
            foreach ($matches[0] as [$match, $byteOffset]) {
                $start = $character + mb_strlen(substr($rule->normalized, $byte, $byteOffset - $byte));
                $end = $start + mb_strlen($match);
                $startByte = $originalByte + self::byteLength($rule->original, $originalByte, $start - $character);
                $endByte = $startByte + self::byteLength($rule->original, $startByte, $end - $start);
                $found[] = ['label' => $label, 'token' => self::nextNumber($rule->original, $startByte, $endByte), 'start' => $start, 'end' => $end];
                $byte = $byteOffset + strlen($match);
                $character = $end;
                $originalByte = $endByte;
            }
        }

        return $found;
    }

    /**
     * The byte length of the next $characters characters of a valid UTF-8 text from a byte offset (at most to its end).
     */
    private static function byteLength(string $text, int $from, int $characters): int
    {
        return strlen(mb_substr(substr($text, $from, 4 * $characters), 0, $characters));
    }

    private static function nextNumber(string $text, int $startByte, int $endByte): ?string
    {
        $lineStart = $startByte === 0 ? false : strrpos($text, "\n", $startByte - strlen($text) - 1);
        $lineStart = $lineStart === false ? 0 : $lineStart + 1;
        $labelLine = substr($text, $lineStart, $startByte - $lineStart);
        $newline = strpos($text, "\n", $endByte);
        $line = substr($text, $endByte, $newline === false ? null : $newline - $endByte);
        $tab = mb_strpos($line, "\t");
        $cellRest = $tab === false ? $line : mb_substr($line, 0, $tab);

        $nextCell = $tab === false ? '' : explode("\t", mb_substr($line, $tab + 1))[0];
        $valueBeside = $tab !== false && preg_match('/^\s*'.preg_quote(self::tokens($nextCell)[0]['token'] ?? "\x00", '/').'/u', $nextCell) === 1;
        if (preg_match('/[\p{L}\p{N}]/u', $cellRest) !== 1 && $newline !== false && ! $valueBeside) {
            $cell = substr_count($labelLine, "\t");
            $cells = $cell + 1 + substr_count($line, "\t");
            foreach (self::linesFrom($text, $newline + 1) as $next) {
                if (trim($next) === '') {
                    continue;
                }
                if ($cells > 1) {
                    $parts = explode("\t", $next);
                    if (count($parts) !== $cells) {
                        return null;
                    }
                    $next = $parts[$cell];
                }
                $token = self::tokens($next)[0] ?? null;

                return $token !== null && preg_match('/^\s*'.preg_quote($token['token'], '/').'/u', $next) === 1 && self::acceptable($token['token']) ? $token['token'] : null;
            }

            return null;
        }

        $token = self::tokens($line)[0] ?? null;
        if ($token === null) {
            return null;
        }
        $between = mb_substr($line, 0, $token['offset']);
        $lastCell = mb_strrpos($between, "\t");
        $words = preg_match_all('/\p{L}+/u', $between);
        if ($words > 3 || ($lastCell !== false && preg_match('/\p{L}/u', mb_substr($between, $lastCell)) === 1) || self::afterIdentifierLabel($between) || ! self::acceptable($token['token'])) {
            return null;
        }

        return $token['token'];
    }

    /**
     * The lines of a text from a byte offset, one at a time, so the rest of a long text is never split again for
     * every label.
     *
     * @return \Generator<int, string>
     */
    private static function linesFrom(string $text, int $from): \Generator
    {
        while (($end = strpos($text, "\n", $from)) !== false) {
            yield substr($text, $from, $end - $from);
            $from = $end + 1;
        }

        yield substr($text, $from);
    }

    /**
     * @param  array{0: string, 1: int}  $left
     * @param  array{0: string, 1: int}  $right
     */
    private static function gap(string $name, array $left, array $right): string
    {
        return substr($name, $left[1] + strlen($left[0]), $right[1] - $left[1] - strlen($left[0]));
    }
}
