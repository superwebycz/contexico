<?php

namespace AiSuggest\Suggestion;

use AiSuggest\Catalog\Catalog;
use AiSuggest\Text\Folding;

/**
 * Converts a value the model wrote as text into the shape Contexico stores, with the rules of the core's value
 * converter for dates (d. m. yyyy / yyyy-mm-dd / d/m/yyyy / "15. října 2026"), Czech and English number formats,
 * select options and departments by name, but stricter for numbers and amounts: the value is exactly one number,
 * an amount with exactly one currency (a known marker or an ISO 4217 code; "DPH" or "VAT" never), and nothing else
 * than notes on tax and the price notation ("bez DPH", "vč. DPH", "excl. VAT", "zzgl. MwSt.", "netto", "5 000,-"),
 * which never change the number. Anything else or ambiguous ("měsíčně", a second number) gives null: the field is
 * left out. This is only a pre-check — Contexico validates again.
 */
final class ValueRules
{
    public const TEXT_MAX = 1000;

    public const NUMBER_LIMIT = 999999999999999;

    private const MONTHS = ['ledna' => 1, 'unora' => 2, 'brezna' => 3, 'dubna' => 4, 'kvetna' => 5, 'cervna' => 6, 'cervence' => 7, 'srpna' => 8, 'zari' => 9, 'rijna' => 10, 'listopadu' => 11, 'prosince' => 12];

    private const ENGLISH_MONTHS = ['january' => 1, 'jan' => 1, 'february' => 2, 'feb' => 2, 'march' => 3, 'mar' => 3, 'april' => 4, 'apr' => 4, 'may' => 5, 'june' => 6, 'jun' => 6, 'july' => 7, 'jul' => 7, 'august' => 8, 'aug' => 8, 'september' => 9, 'sept' => 9, 'sep' => 9, 'october' => 10, 'oct' => 10, 'november' => 11, 'nov' => 11, 'december' => 12, 'dec' => 12];

    private const CURRENCIES = ['kc' => 'CZK', 'czk' => 'CZK', 'eur' => 'EUR', '€' => 'EUR', 'usd' => 'USD', '$' => 'USD', 'gbp' => 'GBP', '£' => 'GBP', 'pln' => 'PLN', 'chf' => 'CHF'];

    private const ISO_4217 = ['AED', 'AFN', 'ALL', 'AMD', 'ANG', 'AOA', 'ARS', 'AUD', 'AWG', 'AZN', 'BAM', 'BBD', 'BDT', 'BGN', 'BHD', 'BIF', 'BMD', 'BND', 'BOB', 'BRL', 'BSD', 'BTN', 'BWP', 'BYN', 'BZD', 'CAD', 'CDF', 'CHF', 'CLP', 'CNY', 'COP', 'CRC', 'CUP', 'CVE', 'CZK', 'DJF', 'DKK', 'DOP', 'DZD', 'EGP', 'ERN', 'ETB', 'EUR', 'FJD', 'FKP', 'GBP', 'GEL', 'GHS', 'GIP', 'GMD', 'GNF', 'GTQ', 'GYD', 'HKD', 'HNL', 'HRK', 'HTG', 'HUF', 'IDR', 'ILS', 'INR', 'IQD', 'IRR', 'ISK', 'JMD', 'JOD', 'JPY', 'KES', 'KGS', 'KHR', 'KMF', 'KPW', 'KRW', 'KWD', 'KYD', 'KZT', 'LAK', 'LBP', 'LKR', 'LRD', 'LSL', 'LYD', 'MAD', 'MDL', 'MGA', 'MKD', 'MMK', 'MNT', 'MOP', 'MRU', 'MUR', 'MVR', 'MWK', 'MXN', 'MYR', 'MZN', 'NAD', 'NGN', 'NIO', 'NOK', 'NPR', 'NZD', 'OMR', 'PAB', 'PEN', 'PGK', 'PHP', 'PKR', 'PLN', 'PYG', 'QAR', 'RON', 'RSD', 'RUB', 'RWF', 'SAR', 'SBD', 'SCR', 'SDG', 'SEK', 'SGD', 'SHP', 'SLE', 'SOS', 'SRD', 'SSP', 'STN', 'SVC', 'SYP', 'SZL', 'THB', 'TJS', 'TMT', 'TND', 'TOP', 'TRY', 'TTD', 'TWD', 'TZS', 'UAH', 'UGX', 'USD', 'UYU', 'UZS', 'VED', 'VES', 'VND', 'VUV', 'WST', 'XAF', 'XCD', 'XCG', 'XOF', 'XPF', 'YER', 'ZAR', 'ZMW', 'ZWG'];

    private const TAX_NOTE = '(?:(?:bez|vcetne|s|plus|excluding|including|exclusive\s+of|inclusive\s+of|net\s+of|without|with|zuzuglich|inklusive|exklusive|ohne|mit)\s+|(?:vc|excl|incl|ex|zzgl|zuzgl|inkl|exkl)(?:\.\s*|\s+)|\+\s*)(?:dph|dane|dani|vat|tax|gst|mwst|ust|mehrwertsteuer)|vat\s+(?:excluded|included|exclusive|inclusive|excl|incl)|netto|brutto|nett|net|gross';

    public function __construct(private readonly Catalog $catalog) {}

    /**
     * @param  array{data_type: string, options: list<string>|null}  $field
     */
    public function convert(array $field, string $raw): mixed
    {
        return match ($field['data_type']) {
            'text' => $this->text($raw),
            'number' => $this->number($raw),
            'amount' => $this->amount($raw),
            'date' => $this->date($raw),
            'select' => $this->select($raw, $field['options'] ?? []),
            'department_ref' => $this->catalog->department($raw)['id'] ?? null,
            default => null, // user_ref: the module never sees users
        };
    }

    private function text(string $raw): ?string
    {
        $value = mb_substr(Folding::collapse($raw), 0, self::TEXT_MAX);

        return $value === '' ? null : $value;
    }

    public function number(string $raw): int|float|null
    {
        if (preg_match('/^\s*(?:([-−+])\s*)?(\d(?:[\d \x{00A0}\x{202F}.,]*\d)?)\s*$/u', $this->bareNumber($raw), $match) !== 1) {
            return null;
        }

        $value = $this->parseNumber($match[2], in_array($match[1], ['-', '−'], true));

        return $value === null || abs($value) > self::NUMBER_LIMIT ? null : $value;
    }

    /**
     * The one currency a text names with a known marker (Kč, CZK, €, EUR, …); null when none or several.
     */
    public function knownCurrency(string $raw): ?string
    {
        $found = $this->markedCurrencies($raw);

        return count($found) === 1 ? (string) array_key_first($found) : null;
    }

    /**
     * @return array<string, true>
     */
    private function markedCurrencies(string $raw): array
    {
        $folded = Folding::normalize($raw);
        $found = [];
        foreach (self::CURRENCIES as $marker => $code) {
            if (preg_match('/(?<![\p{L}])'.preg_quote($marker, '/').'(?![\p{L}])/u', $folded) === 1) {
                $found[$code] = true;
            }
        }

        return $found;
    }

    /**
     * @return array{value: int|float, currency: string}|null
     */
    private function amount(string $raw): ?array
    {
        $found = $this->markedCurrencies($raw);
        preg_match_all('/(?<![\p{L}])[A-Z]{3}(?![\p{L}])/u', $raw, $codes);
        foreach (array_intersect($codes[0], self::ISO_4217) as $code) {
            $found[$code] = true;
        }
        $number = $this->number($raw);

        return count($found) !== 1 || $number === null ? null : ['value' => $number, 'currency' => (string) array_key_first($found)];
    }

    private function date(string $raw): ?string
    {
        $folded = Folding::normalize($raw);
        $patterns = [
            '/^(\d{4})-(\d{1,2})-(\d{1,2})$/u' => fn (array $m) => [(int) $m[1], (int) $m[2], (int) $m[3], strlen($m[1])],
            '/^(\d{1,2})\.\s*(\d{1,2})\.\s*(\d{2,4})$/u' => fn (array $m) => [(int) $m[3], (int) $m[2], (int) $m[1], strlen($m[3])],
            '/^(\d{1,2})\/(\d{1,2})\/(\d{2,4})$/u' => fn (array $m) => (int) $m[2] > 12 && (int) $m[1] <= 12 ? [(int) $m[3], (int) $m[1], (int) $m[2], strlen($m[3])] : [(int) $m[3], (int) $m[2], (int) $m[1], strlen($m[3])],
            '/^(\d{1,2})\.\s*('.implode('|', array_keys(self::MONTHS)).')\s+(\d{2,4})$/u' => fn (array $m) => [(int) $m[3], self::MONTHS[$m[2]], (int) $m[1], strlen($m[3])],
            '/^(\d{1,2})(?:st|nd|rd|th)?\s+('.implode('|', array_keys(self::ENGLISH_MONTHS)).')\.?,?\s+(\d{4})$/u' => fn (array $m) => [(int) $m[3], self::ENGLISH_MONTHS[$m[2]], (int) $m[1], strlen($m[3])],
            '/^('.implode('|', array_keys(self::ENGLISH_MONTHS)).')\.?\s+(\d{1,2})(?:st|nd|rd|th)?,?\s+(\d{4})$/u' => fn (array $m) => [(int) $m[3], self::ENGLISH_MONTHS[$m[1]], (int) $m[2], strlen($m[3])],
        ];

        foreach ($patterns as $pattern => $parts) {
            if (preg_match($pattern, $folded, $match) === 1) {
                [$year, $month, $day, $digits] = $parts($match);

                return $digits === 4 && checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $options
     */
    private function select(string $raw, array $options): ?string
    {
        $wanted = Folding::normalize($raw);
        foreach ($options as $option) {
            if ($wanted !== '' && Folding::normalize($option) === $wanted) {
                return $option;
            }
        }

        return null;
    }

    private function bareNumber(string $raw): string
    {
        $text = (string) preg_replace('/(?<![\p{L}])(?:'.implode('|', self::ISO_4217).')(?![\p{L}])/u', "\x1F", Folding::collapse($raw));
        $markers = implode('|', array_map(fn (string $marker) => preg_quote($marker, '/'), array_keys(self::CURRENCIES)));
        $text = (string) preg_replace('/(?<![\p{L}])(?:'.$markers.')(?![\p{L}])\.?/u', "\x1F", Folding::fold($text));
        $text = (string) preg_replace('/(?:,\s*)?(?:\(\s*(?:'.self::TAX_NOTE.')\.?\s*\)|(?<![\p{L}])(?:'.self::TAX_NOTE.')\.?(?![\p{L}]))/u', "\x1F", $text);
        $text = (string) preg_replace('/(?<=\d)\s*[,.](?:-{1,2}|[–—−])(?![\p{N}])/u', "\x1F", $text);

        return trim($text, " \x1F");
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
