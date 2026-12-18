<?php

namespace AiSuggest\Tests\Suggestion;

use AiSuggest\Suggestion\ValueRules;
use AiSuggest\Tests\Fixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ValueRulesTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: mixed}>
     */
    public static function values(): array
    {
        return [
            'text collapsed' => ['text', " FV-2026\n 1001 ", 'FV-2026 1001'],
            'empty text' => ['text', '   ', null],
            'czech number' => ['number', '1 250,5', 1250.5],
            'english number' => ['number', '1,250.50', 1250.5],
            'ambiguous thousands' => ['number', '1.234', null],
            'number with words' => ['number', 'asi 12 kusů', null],
            'negative' => ['number', '−12', -12],
            'too large' => ['number', '9999999999999999', null],
            'amount czk' => ['amount', '24 200,00 Kč', ['value' => 24200.0, 'currency' => 'CZK']],
            'amount code' => ['amount', '3 630 EUR', ['value' => 3630, 'currency' => 'EUR']],
            'amount symbol' => ['amount', '€ 99.90', ['value' => 99.9, 'currency' => 'EUR']],
            'amount without currency' => ['amount', '24 200,00', null],
            'amount without VAT' => ['amount', '5 436 000 Kč bez DPH', ['value' => 5436000, 'currency' => 'CZK']],
            'amount broken over two lines' => ['amount', "5 436\n000 Kč bez DPH", ['value' => 5436000, 'currency' => 'CZK']],
            'note in brackets' => ['amount', '5 436 000 Kč (bez DPH)', ['value' => 5436000, 'currency' => 'CZK']],
            'note after a comma' => ['amount', '5 436 000 Kč, bez DPH', ['value' => 5436000, 'currency' => 'CZK']],
            'amount with VAT keeps its number' => ['amount', '6 577 560 Kč vč. DPH', ['value' => 6577560, 'currency' => 'CZK']],
            'včetně DPH' => ['amount', '6 577 560 Kč včetně DPH', ['value' => 6577560, 'currency' => 'CZK']],
            's DPH' => ['amount', '6 577 560 Kč s DPH', ['value' => 6577560, 'currency' => 'CZK']],
            'plus DPH' => ['amount', '12 500 Kč + DPH', ['value' => 12500, 'currency' => 'CZK']],
            'bez daně' => ['amount', '12 500 Kč bez daně', ['value' => 12500, 'currency' => 'CZK']],
            'code first, plus VAT' => ['amount', 'EUR 12,500.00 plus VAT', ['value' => 12500.0, 'currency' => 'EUR']],
            'symbol after the number' => ['amount', '12 500 € bez DPH', ['value' => 12500, 'currency' => 'EUR']],
            'excl. VAT in brackets' => ['amount', '€ 99.90 (excl. VAT)', ['value' => 99.9, 'currency' => 'EUR']],
            'including VAT' => ['amount', '1,250.00 USD including VAT', ['value' => 1250.0, 'currency' => 'USD']],
            'ex VAT' => ['amount', '£1,200.00 ex VAT', ['value' => 1200.0, 'currency' => 'GBP']],
            'net' => ['amount', '£1,200.00 net', ['value' => 1200.0, 'currency' => 'GBP']],
            'gross' => ['amount', '1 200 EUR gross', ['value' => 1200, 'currency' => 'EUR']],
            'zzgl. MwSt.' => ['amount', '12.500,00 EUR zzgl. MwSt.', ['value' => 12500.0, 'currency' => 'EUR']],
            'inkl. MwSt.' => ['amount', '12.500,00 EUR inkl. MwSt.', ['value' => 12500.0, 'currency' => 'EUR']],
            'netto' => ['amount', '1 000 CHF netto', ['value' => 1000, 'currency' => 'CHF']],
            'brutto' => ['amount', '1 000 CHF brutto', ['value' => 1000, 'currency' => 'CHF']],
            'dash after the number' => ['amount', '5 000,- Kč', ['value' => 5000, 'currency' => 'CZK']],
            'en dash after the number' => ['amount', '5 000,– Kč včetně DPH', ['value' => 5000, 'currency' => 'CZK']],
            'other ISO 4217 code' => ['amount', '45 000 HUF', ['value' => 45000, 'currency' => 'HUF']],
            'monthly payment' => ['amount', '68 500 Kč bez DPH měsíčně', null],
            'price per piece' => ['amount', '120 Kč za kus', null],
            'two numbers' => ['amount', '5 436 000 Kč, tj. 6 577 560 Kč s DPH', null],
            'two amounts side by side' => ['amount', '1 000 Kč 200 000 Kč', null],
            'a number after the dash' => ['amount', '5 000,- 200 Kč', null],
            'DPH is no currency' => ['amount', '5 436 000 DPH', null],
            'VAT is no currency' => ['amount', '5 436 000 VAT', null],
            'GST is no currency' => ['amount', '1 200 GST', null],
            'unknown code' => ['amount', '1 200 ABC', null],
            'a tax word alone is no note' => ['amount', '5 436 000 Kč DPH', null],
            'two currencies' => ['amount', '1 200 Kč EUR', null],
            'number with a note' => ['number', '1 250 Kč bez DPH', 1250],
            'tax word in a number' => ['number', '5 436 000 DPH', null],
            'capitals that are no currency' => ['number', '12 PCS', null],
            'czech date' => ['date', '15. 10. 2026', '2026-10-15'],
            'iso date' => ['date', '2026-10-15', '2026-10-15'],
            'slash date' => ['date', '15/10/2026', '2026-10-15'],
            'month name' => ['date', '15. října 2026', '2026-10-15'],
            'English day first' => ['date', '13 September 2026', '2026-09-13'],
            'English short month' => ['date', '17 Oct 2026', '2026-10-17'],
            'English month first' => ['date', 'October 17, 2026', '2026-10-17'],
            'English ordinal' => ['date', 'March 2nd, 2026', '2026-03-02'],
            'English capitals' => ['date', '30 NOVEMBER 2026', '2026-11-30'],
            'US slashes when day first is impossible' => ['date', '10/17/2026', '2026-10-17'],
            'ambiguous slashes stay day first' => ['date', '03/04/2026', '2026-04-03'],
            'English month without a day' => ['date', 'September 2026', null],
            'two digit year' => ['date', '15. 10. 26', null],
            'impossible date' => ['date', '31. 2. 2026', null],
            'date in a sentence' => ['date', 'splatné 15. 10. 2026', null],
            'select folded' => ['select', 'PREVODEM', 'Převodem'],
            'unknown option' => ['select', 'kartou', null],
            'department by name' => ['department_ref', 'financni', 10],
            'unknown department' => ['department_ref', 'IT', null],
            'user never' => ['user_ref', 'Jana', null],
        ];
    }

    #[DataProvider('values')]
    public function test_values_convert_like_the_core_or_not_at_all(string $type, string $raw, mixed $expected): void
    {
        $rules = new ValueRules(Fixtures::catalog());

        $this->assertSame($expected, $rules->convert(['data_type' => $type, 'options' => ['Převodem', 'Hotově']], $raw));
    }
}
