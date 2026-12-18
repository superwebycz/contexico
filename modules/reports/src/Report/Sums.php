<?php

namespace Reports\Report;

/**
 * Count, sums per currency (no conversion; "without currency" for an amount without one and for a number field) and
 * the number of documents without an amount of one tile.
 */
final class Sums
{
    private int $count = 0;

    private int $withoutAmount = 0;

    /**
     * @var array<string, int> currency ('' = without currency) => ten-thousandths
     */
    private array $sums = [];

    /**
     * @param  array{value: int, currency: string|null}|null  $value
     */
    public function add(?array $value): void
    {
        $this->count++;
        if ($value === null) {
            $this->withoutAmount++;

            return;
        }
        $key = $value['currency'] ?? '';
        $this->sums[$key] = Decimal::add($this->sums[$key] ?? 0, $value['value']);
    }

    /**
     * Currencies alphabetically, the sum without currency last.
     *
     * @return array{count: int, sums: list<array{currency: string|null, value: string}>, without_amount: int}
     */
    public function tile(): array
    {
        $currencies = array_map('strval', array_keys($this->sums));
        usort($currencies, fn (string $a, string $b) => ($a === '') <=> ($b === '') ?: strcmp($a, $b));

        return [
            'count' => $this->count,
            'sums' => array_map(fn (string $currency) => ['currency' => $currency === '' ? null : $currency, 'value' => Decimal::format($this->sums[$currency])], $currencies),
            'without_amount' => $this->withoutAmount,
        ];
    }
}
