<?php

namespace App\Classification;

use App\Documents\MetadataSchema;
use App\Enums\FieldType;
use App\Models\Department;
use App\Models\DocumentTypeField;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Converts a found piece of text into the value the document form expects. Whenever the conversion is
 * not unambiguous the result is null (no suggestion, no guessing).
 */
class ValueConverter
{
    private const ENGLISH_MONTHS = ['january' => 1, 'jan' => 1, 'february' => 2, 'feb' => 2, 'march' => 3, 'mar' => 3, 'april' => 4, 'apr' => 4, 'may' => 5, 'june' => 6, 'jun' => 6, 'july' => 7, 'jul' => 7, 'august' => 8, 'aug' => 8, 'september' => 9, 'sept' => 9, 'sep' => 9, 'october' => 10, 'oct' => 10, 'november' => 11, 'nov' => 11, 'december' => 12, 'dec' => 12];

    private const MONTHS = ['ledna' => 1, 'unora' => 2, 'brezna' => 3, 'dubna' => 4, 'kvetna' => 5, 'cervna' => 6, 'cervence' => 7, 'srpna' => 8, 'zari' => 9, 'rijna' => 10, 'listopadu' => 11, 'prosince' => 12];

    private const CURRENCIES = ['kc' => 'CZK', 'czk' => 'CZK', 'eur' => 'EUR', '€' => 'EUR', 'usd' => 'USD', '$' => 'USD'];

    /**
     * @return array{value: mixed, start: int, length: int}|null value and the character range it was read from
     */
    public function convert(DocumentTypeField $field, string $raw): ?array
    {
        return match ($field->data_type) {
            FieldType::Text => $this->text($raw),
            FieldType::Number => $this->number($raw),
            FieldType::Amount => $this->amount($raw),
            FieldType::Date => $this->date($raw),
            FieldType::Select => $this->select($raw, $field->options ?? []),
            FieldType::DepartmentRef => $this->reference($raw, Department::query()->where('active', true)->pluck('name', 'id')->all()),
            FieldType::UserRef => $this->reference($raw, User::query()->where('active', true)->pluck('name', 'id')->all()),
        };
    }

    /**
     * @return array{value: string, start: int, length: int}|null
     */
    private function text(string $raw): ?array
    {
        $value = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $raw)), 0, MetadataSchema::TEXT_MAX);

        return $value === '' ? null : ['value' => $value, 'start' => 0, 'length' => mb_strlen($value)];
    }

    /**
     * First number in the text: optional sign, thousands separated by spaces, dots or commas, a decimal
     * comma or dot. A single separator followed by exactly three digits (1.234, 1,234) is ambiguous.
     *
     * @return array{value: int|float, start: int, length: int}|null
     */
    public function number(string $raw): ?array
    {
        if (preg_match('/(?<![\p{L}\p{N}.,])(?:([-−+])\s*)?(\d(?:[\d \x{00A0}\x{202F}.,]*\d)?)/u', $raw, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        $value = $this->parseNumber($match[2][0], in_array($match[1][0], ['-', '−'], true));

        if ($value === null || abs($value) > MetadataSchema::NUMBER_LIMIT) {
            return null;
        }

        $start = mb_strlen(substr($raw, 0, $match[0][1]));

        return ['value' => $value, 'start' => $start, 'length' => mb_strlen($match[0][0])];
    }

    /**
     * @return array{value: array{value: int|float, currency: string|null}, start: int, length: int}|null
     */
    private function amount(string $raw): ?array
    {
        $number = $this->number($raw);

        if ($number === null) {
            return null;
        }

        $currency = null;
        $folded = RuleText::normalize($raw);

        foreach (self::CURRENCIES as $marker => $code) {
            if (preg_match('/(?<![\p{L}])'.preg_quote($marker, '/').'(?![\p{L}])/u', $folded) === 1) {
                $currency = $code;

                break;
            }
        }

        if ($currency !== null && ! DB::table('currencies')->where('code', $currency)->where('active', true)->exists()) {
            $currency = null;
        }

        return ['value' => ['value' => $number['value'], 'currency' => $currency], 'start' => $number['start'], 'length' => $number['length']];
    }

    /**
     * d.m.yyyy, d. m. yyyy, yyyy-mm-dd, d/m/yyyy (day first; month first only when day first is impossible, 10/17/2026),
     * d. <month in genitive> yyyy, d <English month> yyyy, <English month> d, yyyy; no two-digit years.
     *
     * @return array{value: string, start: int, length: int}|null
     */
    private function date(string $raw): ?array
    {
        $folded = (new RuleText($raw))->normalized;
        $patterns = [
            '/(?<!\d)(\d{4})-(\d{1,2})-(\d{1,2})(?!\d)/u' => fn (array $m) => [(int) $m[1][0], (int) $m[2][0], (int) $m[3][0], strlen($m[1][0])],
            '/(?<![\d.])(\d{1,2})\.\s*(\d{1,2})\.\s*(\d{2,4})(?![\d])/u' => fn (array $m) => [(int) $m[3][0], (int) $m[2][0], (int) $m[1][0], strlen($m[3][0])],
            '/(?<![\d\/])(\d{1,2})\/(\d{1,2})\/(\d{2,4})(?![\d\/])/u' => fn (array $m) => (int) $m[2][0] > 12 && (int) $m[1][0] <= 12
                ? [(int) $m[3][0], (int) $m[1][0], (int) $m[2][0], strlen($m[3][0])]
                : [(int) $m[3][0], (int) $m[2][0], (int) $m[1][0], strlen($m[3][0])],
            '/(?<!\d)(\d{1,2})\.\s*('.implode('|', array_keys(self::MONTHS)).')\s+(\d{2,4})(?!\d)/u' => fn (array $m) => [(int) $m[3][0], self::MONTHS[$m[2][0]], (int) $m[1][0], strlen($m[3][0])],
            '/(?<![\d.])(\d{1,2})(?:st|nd|rd|th)?\s+('.implode('|', array_keys(self::ENGLISH_MONTHS)).')(?![a-z])\.?,?\s+(\d{4})(?!\d)/u' => fn (array $m) => [(int) $m[3][0], self::ENGLISH_MONTHS[$m[2][0]], (int) $m[1][0], strlen($m[3][0])],
            '/(?<![a-z])('.implode('|', array_keys(self::ENGLISH_MONTHS)).')\.?\s+(\d{1,2})(?:st|nd|rd|th)?,?\s+(\d{4})(?!\d)/u' => fn (array $m) => [(int) $m[3][0], self::ENGLISH_MONTHS[$m[1][0]], (int) $m[2][0], strlen($m[3][0])],
        ];
        $best = null;

        foreach ($patterns as $pattern => $parts) {
            if (preg_match($pattern, $folded, $match, PREG_OFFSET_CAPTURE) === 1 && ($best === null || $match[0][1] < $best[0][0][1])) {
                $best = [$match, $parts];
            }
        }

        if ($best === null) {
            return null;
        }

        $parts = $best[1]($best[0]);
        [$year, $month, $day] = $parts;

        if ($parts[3] !== 4 || ! checkdate($month, $day, $year)) {
            return null;
        }

        return ['value' => sprintf('%04d-%02d-%02d', $year, $month, $day), 'start' => mb_strlen(substr($folded, 0, $best[0][0][1])), 'length' => mb_strlen($best[0][0][0])];
    }

    /**
     * @param  list<string>  $options
     * @return array{value: string, start: int, length: int}|null
     */
    private function select(string $raw, array $options): ?array
    {
        $wanted = RuleText::normalize($raw);

        foreach ($options as $option) {
            if (RuleText::normalize($option) === $wanted && $wanted !== '') {
                return ['value' => $option, 'start' => 0, 'length' => mb_strlen(trim($raw))];
            }
        }

        return null;
    }

    /**
     * @param  array<int, string>  $names
     * @return array{value: int, start: int, length: int}|null
     */
    private function reference(string $raw, array $names): ?array
    {
        $wanted = RuleText::normalize($raw);
        $ids = array_keys(array_filter($names, fn (string $name) => RuleText::normalize($name) === $wanted));

        return $wanted === '' || count($ids) !== 1 ? null : ['value' => (int) $ids[0], 'start' => 0, 'length' => mb_strlen(trim($raw))];
    }

    private function parseNumber(string $digits, bool $negative): int|float|null
    {
        $compact = (string) preg_replace('/[ \x{00A0}\x{202F}]/u', '', $digits);
        $spaced = $compact !== $digits;
        $dots = substr_count($compact, '.');
        $commas = substr_count($compact, ',');

        if ($dots > 0 && $commas > 0) {
            $decimal = strrpos($compact, '.') > strrpos($compact, ',') ? '.' : ',';
            $thousands = $decimal === '.' ? ',' : '.';

            if (substr_count($compact, $decimal) !== 1 || ! self::groupsOfThree(substr($compact, 0, (int) strrpos($compact, $decimal)), $thousands)) {
                return null;
            }

            $normalized = str_replace([$thousands, $decimal], ['', '.'], $compact);
        } elseif ($dots + $commas === 0) {
            if ($spaced && ! self::groupsOfThree($digits, ' ')) {
                return null;
            }
            $normalized = $compact;
        } else {
            $separator = $dots > 0 ? '.' : ',';
            $parts = explode($separator, $compact);

            if (count($parts) > 2) {
                if (! self::groupsOfThree($compact, $separator)) {
                    return null;
                }
                $normalized = str_replace($separator, '', $compact);
            } elseif (strlen($parts[1]) === 3 || ($spaced && ! self::groupsOfThree(explode($separator, $digits)[0], ' '))) {
                return null;
            } else {
                $normalized = $parts[0].'.'.$parts[1];
            }
        }

        if (preg_match('/^\d+(\.\d+)?$/', $normalized) !== 1) {
            return null;
        }

        $value = str_contains($normalized, '.') ? (float) $normalized : (int) $normalized;

        return $negative ? -$value : $value;
    }

    private static function groupsOfThree(string $number, string $separator): bool
    {
        $groups = preg_split('/['.preg_quote($separator, '/').' \x{00A0}\x{202F}]/u', trim($number)) ?: [];

        if (count($groups) <= 1) {
            return true;
        }

        if (strlen($groups[0]) < 1 || strlen($groups[0]) > 3) {
            return false;
        }

        foreach (array_slice($groups, 1) as $group) {
            if (strlen($group) !== 3) {
                return false;
            }
        }

        return true;
    }
}
