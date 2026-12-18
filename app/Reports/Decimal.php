<?php

namespace App\Reports;

/**
 * Amounts of the reports as decimal strings with exactly four places (milestone 20), converted from the JSON text of a
 * number without floating point and without bcmath: "27866.3" → "27866.3000", "-1e-3" → "-0.0010". The fifth place
 * rounds half away from zero. Values outside the range of a number field (MetadataSchema::NUMBER_LIMIT) are refused.
 */
final class Decimal
{
    public const PLACES = 4;

    public const PATTERN = '/^-?(0|[1-9]\d{0,14})\.\d{4}$/';

    /**
     * @return string|null null when the text is not a JSON number or lies outside the range
     */
    public static function fromJson(string $number): ?string
    {
        if (preg_match('/^(-)?(\d+)(?:\.(\d+))?(?:[eE]([+-]?\d{1,4}))?$/', trim($number), $m) !== 1) {
            return null;
        }
        $whole = $m[2];
        $fraction = $m[3] ?? '';
        $exponent = (int) ($m[4] ?? 0);
        $all = $whole.$fraction;
        $position = strlen($whole) + $exponent;
        if ($position < 0) {
            $all = str_repeat('0', -$position).$all;
            $position = 0;
        }
        if ($position > strlen($all)) {
            $all .= str_repeat('0', $position - strlen($all));
        }
        $integer = ltrim(substr($all, 0, $position), '0');
        $places = str_pad(substr($all, $position), self::PLACES + 1, '0');
        $units = ($integer === '' ? '0' : $integer).substr($places, 0, self::PLACES);
        if ($places[self::PLACES] >= '5') {
            $units = self::increment($units);
        }
        $units = ltrim($units, '0');
        $units = str_pad($units, self::PLACES + 1, '0', STR_PAD_LEFT);
        $integerPart = substr($units, 0, -self::PLACES);
        if (strlen($integerPart) > 15) {
            return null;
        }
        $negative = $m[1] === '-' && trim($units, '0') !== '';

        return ($negative ? '-' : '').$integerPart.'.'.substr($units, -self::PLACES);
    }

    /**
     * Adds one to a string of digits.
     */
    private static function increment(string $digits): string
    {
        $carry = 1;
        for ($i = strlen($digits) - 1; $i >= 0 && $carry === 1; $i--) {
            $sum = (int) $digits[$i] + $carry;
            $digits[$i] = (string) ($sum % 10);
            $carry = intdiv($sum, 10);
        }

        return ($carry === 1 ? '1' : '').$digits;
    }
}
