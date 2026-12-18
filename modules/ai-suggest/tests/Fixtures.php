<?php

namespace AiSuggest\Tests;

use AiSuggest\Catalog\Catalog;

final class Fixtures
{
    public static function catalog(): Catalog
    {
        return Catalog::fromApi(['data' => [
            ['id' => 1, 'code' => 'faktura', 'name' => 'Faktura', 'version' => 2, 'fields' => [
                ['key' => 'invoice_number', 'name' => 'Číslo faktury', 'data_type' => 'text', 'required' => true, 'options' => null],
                ['key' => 'due_date', 'name' => 'Datum splatnosti', 'data_type' => 'date', 'required' => true, 'options' => null],
                ['key' => 'amount_total', 'name' => 'Celkem k úhradě', 'data_type' => 'amount', 'required' => false, 'options' => null],
                ['key' => 'quantity', 'name' => 'Množství', 'data_type' => 'number', 'required' => false, 'options' => null],
                ['key' => 'payment', 'name' => 'Způsob úhrady', 'data_type' => 'select', 'required' => false, 'options' => ['Převodem', 'Hotově']],
                ['key' => 'cost_center', 'name' => 'Nákladové oddělení', 'data_type' => 'department_ref', 'required' => false, 'options' => null],
                ['key' => 'approver', 'name' => 'Schvalovatel', 'data_type' => 'user_ref', 'required' => false, 'options' => null],
            ]],
            ['id' => 2, 'code' => 'smlouva', 'name' => 'Smlouva', 'version' => 1, 'fields' => [
                ['key' => 'contract_number', 'name' => 'Číslo smlouvy', 'data_type' => 'text', 'required' => true, 'options' => null],
            ]],
            ['id' => 'x', 'code' => 'broken'],
        ]], ['data' => [['id' => 10, 'name' => 'Finanční'], ['id' => 11, 'name' => 'Obchodní'], ['name' => 'bez id']]]);
    }

    public const INVOICE = "Faktura – daňový doklad\nDodavatel: Ukázková dodávka s.r.o.\nČíslo faktury:   FV-2026-1001\nDatum splatnosti: 15. 10. 2026\nCelkem k úhradě: 24 200,00 Kč\nZpůsob úhrady: převodem\nMnožství: 1 250,5\nNákladové středisko: Finanční\n";
}
