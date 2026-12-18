<?php

namespace Reports\Tests\Report;

use PHPUnit\Framework\TestCase;
use Reports\Report\Decimal;
use Reports\Report\Sums;

final class DecimalTest extends TestCase
{
    public function test_decimal_strings_are_whole_ten_thousandths(): void
    {
        $this->assertSame(12105000, Decimal::units('1210.5000'));
        $this->assertSame(-1002500, Decimal::units('-100.2500'));
        $this->assertSame(0, Decimal::units('0.0000'));
        $this->assertSame(1, Decimal::units('0.0001'));
        foreach ([null, 12, 1.5, '1.5', '01.0000', '1,5000', '1e3', ' 1.0000', '1234567890123456.0000'] as $invalid) {
            $this->assertNull(Decimal::units($invalid), var_export($invalid, true));
        }
        $this->assertSame('1210.5000', Decimal::format(12105000));
        $this->assertSame('-100.2500', Decimal::format(-1002500));
        $this->assertSame('-0.0001', Decimal::format(-1));
        $this->assertSame('0.0000', Decimal::format(0));
        $this->assertSame('922337203685477.5807', Decimal::format(PHP_INT_MAX));
        $this->assertSame(PHP_INT_MAX, Decimal::units('922337203685477.5807'), 'The largest amount an integer holds.');
    }

    public function test_an_amount_beyond_an_integer_is_an_error_not_a_rounded_number(): void
    {
        $this->expectException(\OverflowException::class);
        Decimal::units('999999999999999.9999');
    }

    public function test_sums_check_overflow_in_both_directions(): void
    {
        $this->assertSame(PHP_INT_MAX, Decimal::add(PHP_INT_MAX - 1, 1));
        $this->assertSame(-PHP_INT_MAX, Decimal::add(-PHP_INT_MAX + 1, -1));
        foreach ([[PHP_INT_MAX, 1], [-PHP_INT_MAX, -1]] as [$a, $b]) {
            try {
                Decimal::add($a, $b);
                $this->fail('No overflow detected.');
            } catch (\OverflowException $e) {
                $this->assertSame('amount_overflow', $e->getMessage());
            }
        }
    }

    public function test_a_tile_sums_per_currency_alphabetically_without_currency_last(): void
    {
        $sums = new Sums;
        $sums->add(['value' => 10000, 'currency' => 'EUR']);
        $sums->add(['value' => 999900, 'currency' => null]);
        $sums->add(null);
        $sums->add(['value' => 12105000, 'currency' => 'CZK']);
        $sums->add(['value' => -1002500, 'currency' => 'CZK']);
        $sums->add(['value' => -10000, 'currency' => 'EUR']);

        $this->assertSame(['count' => 6, 'sums' => [
            ['currency' => 'CZK', 'value' => '1110.2500'],
            ['currency' => 'EUR', 'value' => '0.0000'],
            ['currency' => null, 'value' => '99.9900'],
        ], 'without_amount' => 1], $sums->tile());
        $this->assertSame(['count' => 0, 'sums' => [], 'without_amount' => 0], (new Sums)->tile());
    }
}
