<?php

namespace Reports\Report;

use OverflowException;

/**
 * Exact amounts without floating point and without bcmath: the core sends a decimal string with four places
 * ("1210.5000", "-100.2500"); it is read as a whole number of ten-thousandths, summed with a check of overflow and
 * written back with four places. A sum outside the range of an integer is an error, never a rounded number.
 */
final class Decimal
{
    public const PATTERN = '/^(-?)(0|[1-9]\d{0,14})\.(\d{4})$/';

    /**
     * Ten-thousandths of a decimal string, or null when it is not one.
     *
     * @throws OverflowException
     */
    public static function units(mixed $value): ?int
    {
        if (! is_string($value) || preg_match(self::PATTERN, $value, $m) !== 1) {
            return null;
        }
        $whole = (int) $m[2];
        $fraction = (int) $m[3];
        if ($whole > intdiv(PHP_INT_MAX - $fraction, 10000)) {
            throw new OverflowException('amount_overflow');
        }
        $units = $whole * 10000 + $fraction;

        return $m[1] === '-' ? -$units : $units;
    }

    /**
     * @throws OverflowException
     */
    public static function add(int $a, int $b): int
    {
        if (($b > 0 && $a > PHP_INT_MAX - $b) || ($b < 0 && $a < -PHP_INT_MAX - $b)) {
            throw new OverflowException('amount_overflow');
        }

        return $a + $b;
    }

    public static function format(int $units): string
    {
        $digits = str_pad((string) abs($units), 5, '0', STR_PAD_LEFT);

        return ($units < 0 ? '-' : '').substr($digits, 0, -4).'.'.substr($digits, -4);
    }
}
