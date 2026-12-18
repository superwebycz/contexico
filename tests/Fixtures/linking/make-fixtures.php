<?php

namespace Tests\Fixtures\Linking;

/**
 * Regenerates the document linking measurement set (milestones 18 and 19): one text file per document in documents/
 * and the hand-declared expected results in expected.json. All companies, numbers and people are fictitious; company IDs
 * deliberately fail the Czech IČO check digit. No number of the set may occur in real data (checked before use).
 * It also writes the documents as evaluation cases of the AI module (modules/ai-suggest/eval/fixtures/NN-link-*)
 * with the references the text cites (links, unresolved and ambiguous numbers written in the text; never the
 * dropped ones, except as "tolerated" those Contexico drops for data the model never sees, such as the IČO field), part G,
 * and the relations it mentions without a number (milestone 19, part B2).
 * Usage: php tests/Fixtures/linking/make-fixtures.php [--eval-only]
 */
$documents = [
    // orders
    'obj-alfa' => [
        'type' => 'order',
        'language' => 'cs',
        'name' => 'Objednávka OBJ-2026-1101 Kancelář Alfa',
        'fields' => ['amount_total' => ['value' => 120000, 'currency' => 'CZK']],
        'text' => <<<'TXT'
            OBJEDNÁVKA č. OBJ-2026-1101
            Dodavatel: Kancelář Alfa s.r.o., IČO: 12345678
            Odběratel: Měřicí odběratel a.s., IČO: 87654321
            Na základě rámcové smlouvy č. SML-2026-107 u Vás objednáváme:
            40 ks kancelářská židle Ergo
            Datum objednávky: 5. 10. 2026
            Celkem bez DPH: 120 000,00 Kč
            TXT,
    ],
    'po-northwind' => [
        'type' => 'order',
        'language' => 'en',
        'name' => 'Purchase order PO-2026-1102 Northwind',
        'fields' => ['amount_total' => ['value' => 8400, 'currency' => 'EUR']],
        'text' => <<<'TXT'
            PURCHASE ORDER
            PO Number: PO-2026-1102
            Vendor: Northwind Components Ltd.
            Ship to: Measurement Customer Inc.
            Order date: 2026-10-06
            Items: 12 network switches
            Total: 8 400.00 EUR
            TXT,
    ],
    'po-space' => [
        'type' => 'order',
        'language' => 'en',
        'name' => 'Purchase order Harbor Tools',
        'fields' => ['amount_total' => ['value' => 1260, 'currency' => 'EUR']],
        'text' => <<<'TXT'
            Harbor Tools GmbH
            Purchase Order No. PO 4183
            Order date: 7 October 2026
            Items: 3 cordless drills, 6 battery packs
            Total: 1 260.00 EUR
            TXT,
    ],
    'po-name-only' => [
        'type' => 'order',
        'language' => 'en',
        'name' => '102-order-po-2026-1103-brightline',
        'fields' => ['amount_total' => ['value' => 1840, 'currency' => 'EUR']],
        'text' => <<<'TXT'
            BRIGHTLINE SUPPLY LTD
            Order confirmation
            PO-2026-1103
            Items: printer paper, 40 boxes
            Total: 1 840.00 EUR
            TXT,
    ],
    'obj-dup-beta' => [
        'type' => 'order',
        'language' => 'cs',
        'name' => 'Objednávka OBJ-2026-1150 Beta',
        'fields' => ['amount_total' => ['value' => 18150, 'currency' => 'CZK']],
        'text' => <<<'TXT'
            OBJEDNÁVKA č. OBJ-2026-1150
            Dodavatel: Papírnictví Beta s.r.o., IČO: 11223344
            Objednáváme 200 balíků kopírovacího papíru.
            Celkem: 18 150,00 Kč
            TXT,
    ],
    'obj-dup-gama' => [
        'type' => 'order',
        'language' => 'cs',
        'name' => 'Objednávka OBJ-2026-1150 Gama',
        'fields' => ['amount_total' => ['value' => 9680, 'currency' => 'CZK']],
        'text' => <<<'TXT'
            OBJEDNÁVKA č. OBJ-2026-1150
            Dodavatel: Gama servis spol. s r.o., IČO: 24681357
            Objednáváme servis tiskáren ve dvou pobočkách.
            Celkem: 9 680,00 Kč
            TXT,
    ],
    // contracts
    'sod-delta' => [
        'type' => 'contract',
        'language' => 'cs',
        'name' => 'Smlouva o dílo SOD/2026/932',
        'fields' => ['contract_value' => ['value' => 450000, 'currency' => 'CZK']],
        'text' => <<<'TXT'
            SMLOUVA O DÍLO č. SOD/2026/932
            Zhotovitel: Stavby Delta s.r.o., IČO: 36925814
            Objednatel: Měřicí odběratel a.s., IČO: 87654321
            Předmět díla: rekonstrukce zasedací místnosti
            Cena díla: 450 000,00 Kč
            Datum podpisu: 1. 9. 2026
            TXT,
    ],
    'sml-ramcova' => [
        'type' => 'contract',
        'language' => 'cs',
        'name' => 'Rámcová smlouva Kancelář Alfa',
        'text' => <<<'TXT'
            RÁMCOVÁ SMLOUVA č. SML-2026-107
            Prodávající: Kancelář Alfa s.r.o., IČO: 12345678
            Kupující: Měřicí odběratel a.s., IČO: 87654321
            Předmět: průběžné dodávky kancelářského vybavení
            Platnost do: 31. 12. 2027
            TXT,
    ],
    'ctr-service' => [
        'type' => 'contract',
        'language' => 'en',
        'name' => 'Service agreement Northwind',
        'text' => <<<'TXT'
            SERVICE AGREEMENT
            Contract No.: CTR-2026-0311
            Provider: Northwind Components Ltd.
            Customer: Measurement Customer Inc.
            Term: 1 October 2026 to 30 September 2028
            TXT,
    ],
    'sml-dodatek' => [
        'type' => 'contract',
        'language' => 'cs',
        'name' => 'Dodatek č. 1 ke smlouvě SML-2026-107',
        'text' => <<<'TXT'
            DODATEK č. 1
            ke smlouvě č. SML-2026-107
            Smluvní strany se dohodly na prodloužení platnosti do 31. 12. 2028.
            Ostatní ujednání zůstávají beze změny.
            TXT,
    ],
    'ctr-amendment' => [
        'type' => 'contract',
        'language' => 'en',
        'name' => 'Amendment No. 1 to the service agreement',
        'text' => <<<'TXT'
            AMENDMENT No. 1
            Amendment to contract No. CTR-2026-0311
            The term is extended to 30 September 2029.
            TXT,
    ],
    // invoices and credit notes
    'fv-objednavka-smlouva' => [
        'type' => 'invoice',
        'language' => 'cs',
        'name' => 'Faktura FV-2026-1042 Kancelář Alfa',
        'fields' => ['amount_total' => ['value' => 145200, 'currency' => 'CZK']],
        'text' => <<<'TXT'
            FAKTURA – DAŇOVÝ DOKLAD
            Číslo faktury: FV-2026-1042
            Dodavatel: Kancelář Alfa s.r.o., IČO: 12345678, DIČ: CZ12345678
            Odběratel: Měřicí odběratel a.s., IČO: 87654321
            Číslo objednávky: OBJ-2026-01101
            Dle smlouvy č. SOD/2026/932
            Variabilní symbol: 20261042
            Datum vystavení: 12. 10. 2026
            Datum splatnosti: 26. 10. 2026
            Celkem k úhradě: 145 200,00 Kč
            TXT,
    ],
    'inv-po-contract' => [
        'type' => 'invoice',
        'language' => 'en',
        'name' => 'Invoice INV-2026-1042 Northwind',
        'fields' => ['amount_total' => ['value' => 8400, 'currency' => 'EUR']],
        'text' => <<<'TXT'
            INVOICE
            Invoice No.: INV-2026-1042
            Northwind Components Ltd.
            Your PO number:
            PO-2026-1102
            Contract No.: CTR-2026-0311
            Invoice date: 2026-10-13
            Total due: 8 400.00 EUR
            TXT,
    ],
    'inv-po-space' => [
        'type' => 'invoice',
        'language' => 'en',
        'name' => 'Invoice INV-2026-1043 Harbor Tools',
        'fields' => ['amount_total' => ['value' => 1260, 'currency' => 'EUR']],
        'text' => <<<'TXT'
            Harbor Tools GmbH
            Invoice number: INV-2026-1043
            Purchase Order No. PO 4183
            Delivery date: 9 October 2026
            Amount due: 1 260.00 EUR
            TXT,
    ],
    'fv-nejednoznacna' => [
        'type' => 'invoice',
        'language' => 'cs',
        'name' => 'Faktura FV-2026-1044',
        'fields' => ['amount_total' => ['value' => 18150, 'currency' => 'CZK']],
        'text' => <<<'TXT'
            Faktura – daňový doklad
            Číslo faktury: FV-2026-1044
            Dodavatel: Papírnictví Beta s.r.o., IČO: 11223344
            Fakturujeme Vám na základě objednávky č. OBJ-2026-1150 dodávku papíru.
            Celkem k úhradě: 18 150,00 Kč
            TXT,
    ],
    'fv-nenalezena' => [
        'type' => 'invoice',
        'language' => 'cs',
        'name' => 'Faktura FV-2026-1045',
        'fields' => ['amount_total' => ['value' => 3025, 'currency' => 'CZK']],
        'text' => <<<'TXT'
            Faktura – daňový doklad
            Číslo faktury: FV-2026-1045
            Dodavatel: Kancelář Alfa s.r.o., IČO: 12345678
            Vaše objednávka č.: OBJ-2026-1199
            Celkem k úhradě: 3 025,00 Kč
            TXT,
    ],
    'fv-smlouva-lomitka' => [
        'type' => 'invoice',
        'language' => 'cs',
        'name' => 'Faktura FV-2026-1046 Kancelář Alfa',
        'fields' => ['amount_total' => ['value' => 54450, 'currency' => 'CZK']],
        'text' => <<<'TXT'
            Faktura – daňový doklad
            Číslo faktury: FV-2026-1046
            Dodavatel: Kancelář Alfa s.r.o., IČO: 12345678
            Plnění podle smlouvy č. SML/2026/107, dodávka za říjen 2026.
            Celkem k úhradě: 54 450,00 Kč
            TXT,
    ],
    'inv-po-name' => [
        'type' => 'invoice',
        'language' => 'en',
        'name' => 'Invoice INV-2026-1047 Brightline',
        'fields' => ['amount_total' => ['value' => 1840, 'currency' => 'EUR']],
        'text' => <<<'TXT'
            BRIGHTLINE SUPPLY LTD, Company ID: 57913468, VAT: CZ57913468
            Invoice INV-2026-1047
            Invoice number: INV-2026-1047
            PO number: PO-2026-1103
            IBAN: CZ00 1234 5678 9012 3456 7890
            Variable symbol: 20261047
            Date: 2026-10-14
            Total: 1 840.00 EUR
            TXT,
    ],
    'inv-self' => [
        'type' => 'invoice',
        'language' => 'en',
        'name' => 'Invoice INV-2026-1048',
        'fields' => ['amount_total' => ['value' => 0, 'currency' => 'EUR']],
        'text' => <<<'TXT'
            INVOICE
            Invoice No.: INV-2026-1048
            Credit note for invoice INV-2026-1048
            Total due: 0.00 EUR
            TXT,
    ],
    'fv-pole-smlouva' => [
        'type' => 'invoice',
        'language' => 'cs',
        'name' => 'Faktura FV-2026-1049 Northwind',
        'fields' => ['invoice_number' => 'FV-2026-1049', 'contract_number' => 'CTR-2026-0311', 'amount_total' => ['value' => 24200, 'currency' => 'CZK']],
        'text' => <<<'TXT'
            Faktura – daňový doklad
            Číslo faktury: FV-2026-1049
            Dodavatel: Northwind Components Ltd.
            Servisní podpora za říjen 2026
            Celkem k úhradě: 24 200,00 Kč
            TXT,
    ],
    'fv-rusiva-cisla' => [
        'type' => 'invoice',
        'language' => 'cs',
        'name' => 'Faktura FV-2026-1050',
        'fields' => ['amount_total' => ['value' => 1210, 'currency' => 'CZK']],
        'text' => <<<'TXT'
            Faktura – daňový doklad
            Číslo faktury: FV-2026-1050
            Dodavatel: Gama servis spol. s r.o.
            IČO: 24681357
            Vaše objednávka č.: 20261101
            Číslo objednávky: 2026
            Číslo smlouvy: 555
            Datum vystavení: 15. 10. 2026
            Celkem k úhradě: 1 210,00 Kč
            TXT,
    ],
    'db-k-fakture' => [
        'type' => 'invoice',
        'language' => 'cs',
        'name' => 'Dobropis DB-2026-1201 k faktuře FV-2026-1042',
        'fields' => ['amount_total' => ['value' => -6050, 'currency' => 'CZK']],
        'text' => <<<'TXT'
            Opravný daňový doklad č. DB-2026-1201
            Dodavatel: Kancelář Alfa s.r.o., IČO: 12345678
            Opravný daňový doklad k dokladu č. FV-2026-1042
            Důvod opravy: vrácení 2 ks poškozeného zboží
            Variabilní symbol: 20261201
            Celkem: -6 050,00 Kč
            TXT,
    ],
    'cn-original' => [
        'type' => 'invoice',
        'language' => 'en',
        'name' => 'Credit note CN-2026-1203',
        'fields' => ['amount_total' => ['value' => -420, 'currency' => 'EUR']],
        'text' => <<<'TXT'
            CREDIT NOTE CN-2026-1203
            Harbor Tools GmbH
            Original invoice No.: INV-2026-1043
            Reason: one drill returned
            Total: -420.00 EUR
            TXT,
    ],
    'db-puvodni' => [
        'type' => 'invoice',
        'language' => 'cs',
        'name' => 'Opravný doklad Kancelář Alfa',
        'fields' => ['amount_total' => ['value' => -2420, 'currency' => 'CZK']],
        'text' => <<<'TXT'
            Opravný daňový doklad č. DB-2026-1204
            Původní daňový doklad č. FV-2026-1046
            Důvod opravy: sleva za pozdní dodání
            Celkem: -2 420,00 Kč
            TXT,
    ],
    'fv-ico-pod-stitkem' => [
        'type' => 'invoice',
        'language' => 'cs',
        'name' => 'Faktura FV-2026-1051 Gama',
        'fields' => ['invoice_number' => 'FV-2026-1051', 'supplier_ico' => '24681357', 'amount_total' => ['value' => 4840, 'currency' => 'CZK']],
        'text' => <<<'TXT'
            Faktura – daňový doklad
            Číslo faktury: FV-2026-1051
            Číslo objednávky:
            24681357
            Dodavatel: Gama servis spol. s r.o.
            Celkem k úhradě: 4 840,00 Kč
            TXT,
    ],
    'inv-sloupce' => [
        'type' => 'invoice',
        'language' => 'cs',
        'name' => 'Faktura FV-2026-1052 Kancelář Alfa',
        'fields' => ['amount_total' => ['value' => 12100, 'currency' => 'CZK']],
        'text' => "Faktura – daňový doklad\nČíslo faktury: FV-2026-1052\nČíslo smlouvy:\tČíslo objednávky:\nSML-2026-107\tOBJ-2026-1101\nCelkem k úhradě: 12 100,00 Kč",
    ],
    'cn-to-invoice' => [
        'type' => 'invoice',
        'language' => 'en',
        'name' => 'Credit note CN-2026-1202',
        'fields' => ['amount_total' => ['value' => -700, 'currency' => 'EUR']],
        'text' => <<<'TXT'
            CREDIT NOTE
            Credit note No.: CN-2026-1202
            Northwind Components Ltd.
            Credit note for invoice INV-2026-1042
            Reason: one switch returned
            Total: -700.00 EUR
            TXT,
    ],
];

/*
 * Milestone 19: the counterparty of a link (company and VAT IDs in the forms the reader meets), its currency,
 * documents a text mentions without a number (by date, parties and subject) with their distractors, and contracts
 * without the words of a search that only the order or invoice citing them contains (part A2).
 */
$added = [
    // orders
    'obj-omikron' => [
        'type' => 'order',
        'language' => 'cs',
        'name' => 'Objednávka OBJ-2026-1901 Nábytek Omikron',
        'fields' => ['amount_total' => ['value' => 64000, 'currency' => 'CZK']],
        'text' => <<<'TXT'
            OBJEDNÁVKA č. OBJ-2026-1901
            Dodavatel: Nábytek Omikron s.r.o., IČO: 61835297
            Odběratel: Měřicí odběratel a.s., IČO: 87654321
            Objednáváme 20 ks kancelářská židle Komfort.
            Datum objednávky: 2. 3. 2026
            Celkem bez DPH: 64 000,00 Kč
            TXT,
    ],
    'obj-omikron-stoly' => [
        'type' => 'order',
        'language' => 'cs',
        'name' => 'Objednávka OBJ-2026-1902 Nábytek Omikron',
        'fields' => ['amount_total' => ['value' => 52000, 'currency' => 'CZK']],
        'text' => <<<'TXT'
            OBJEDNÁVKA č. OBJ-2026-1902
            Dodavatel: Nábytek Omikron s.r.o., IČO: 61835297
            Objednáváme 4 ks konferenční stůl Oval.
            Celkem: 52 000,00 Kč
            TXT,
    ],
    'po-riverside' => [
        'type' => 'order',
        'language' => 'en',
        'name' => 'Purchase order PO-2026-1903 Riverside',
        'fields' => ['amount_total' => ['value' => 5600, 'currency' => 'EUR']],
        'text' => <<<'TXT'
            PURCHASE ORDER
            PO Number: PO-2026-1903
            Supplier: Riverside Logistics Ltd, Company ID: 70412583
            Buyer: Measurement Customer Inc., Company ID: 87654321
            Items: warehouse shelving, 14 units
            Total: 5 600.00 EUR
            TXT,
    ],
    'obj-zeta' => [
        'type' => 'order',
        'language' => 'cs',
        'name' => 'Objednávka OBJ-2026-1904 Úklid Zeta',
        'fields' => ['amount_total' => ['value' => 18000, 'currency' => 'CZK']],
        'text' => <<<'TXT'
            OBJEDNÁVKA č. OBJ-2026-1904
            Dodavatel: Úklid Zeta s.r.o., IČO: 72946153
            Předmět: úklid kanceláří v březnu 2026
            Celkem: 18 000,00 Kč
            TXT,
    ],
    'obj-zeta-okna' => [
        'type' => 'order',
        'language' => 'cs',
        'name' => 'Objednávka OBJ-2026-1905 Úklid Zeta',
        'fields' => ['amount_total' => ['value' => 9500, 'currency' => 'CZK']],
        'text' => <<<'TXT'
            OBJEDNÁVKA č. OBJ-2026-1905
            Dodavatel: Úklid Zeta s.r.o., IČO: 72946153
            Předmět: mytí oken v sídle firmy
            Celkem: 9 500,00 Kč
            TXT,
    ],
    'obj-eta' => [
        'type' => 'order',
        'language' => 'cs',
        'name' => 'Objednávka OBJ-2026-1906 Tiskárna Éta',
        'fields' => ['amount_total' => ['value' => 3000, 'currency' => 'CZK']],
        'text' => <<<'TXT'
            OBJEDNÁVKA č. OBJ-2026-1906
            Dodavatel: Tiskárna Éta a.s., IČO: 83057264
            Tisk 1 000 ks vizitek
            Celkem: 3 000,00 Kč
            TXT,
    ],
    'po-hollow-oak' => [
        'type' => 'order',
        'language' => 'en',
        'name' => 'Purchase order PO-2026-1907 Hollow Oak',
        'fields' => ['amount_total' => ['value' => 3200, 'currency' => 'EUR']],
        'text' => <<<'TXT'
            PURCHASE ORDER
            PO Number: PO-2026-1907
            Supplier: Hollow Oak Consulting Ltd, Company No.: 09417256
            Service: workshop on records retention, 2 days
            Total: 3 200.00 EUR
            TXT,
    ],
    'obj-lambda' => [
        'type' => 'order',
        'language' => 'cs',
        'name' => 'Objednávka OBJ-2026-1908 Lambda Facility',
        'fields' => ['amount_total' => ['value' => 7200, 'currency' => 'CZK']],
        'text' => <<<'TXT'
            OBJEDNÁVKA č. OBJ-2026-1908
            Dodavatel: Lambda Facility s.r.o., IČ: 49261735
            Předmět: revize hasicích přístrojů
            Celkem: 7 200,00 Kč
            TXT,
    ],
    'po-office-chairs' => [
        'type' => 'order',
        'language' => 'en',
        'name' => 'Purchase order PO-2026-1909 Oakridge Seating',
        'fields' => ['amount_total' => ['value' => 6250, 'currency' => 'EUR']],
        'text' => <<<'TXT'
            PURCHASE ORDER
            PO Number: PO-2026-1909
            Supplier: Oakridge Seating Ltd, Company ID: 31597264
            Agreement No.: CTR-2026-1912
            Items: 25 ergonomic office chairs
            Total: 6 250.00 EUR
            TXT,
    ],
    'obj-kappa' => [
        'type' => 'order',
        'language' => 'cs',
        'name' => 'Objednávka OBJ-2026-1941 Sedadla Kappa',
        'fields' => ['amount_total' => ['value' => 87000, 'currency' => 'CZK']],
        'text' => <<<'TXT'
            OBJEDNÁVKA č. OBJ-2026-1941
            Dodavatel: Sedadla Kappa s.r.o., IČO: 53718264
            Odběratel: Měřicí odběratel a.s., IČO: 87654321
            Na základě kupní smlouvy č. SML-2026-1940 u Vás objednáváme:
            30 ks kancelářská židle Libra
            Celkem bez DPH: 87 000,00 Kč
            TXT,
    ],
    // contracts
    'ctr-office-chairs' => [
        'type' => 'contract',
        'language' => 'en',
        'name' => 'Supply agreement CTR-2026-1912 Oakridge Seating',
        'fields' => ['contract_value' => ['value' => 25000, 'currency' => 'EUR']],
        'text' => <<<'TXT'
            SUPPLY AGREEMENT
            Agreement No.: CTR-2026-1912
            Supplier: Oakridge Seating Ltd, Company ID: 31597264
            Customer: Measurement Customer Inc., Company ID: 87654321
            Signed on 20 January 2026
            Scope: supply of ergonomic office chairs
            Total value: 25 000.00 EUR
            TXT,
    ],
    'sml-ramcova-omikron' => [
        'type' => 'contract',
        'language' => 'cs',
        'name' => 'Rámcová smlouva SML-2026-1920 Nábytek Omikron',
        'text' => <<<'TXT'
            RÁMCOVÁ SMLOUVA č. SML-2026-1920
            Prodávající: Nábytek Omikron s.r.o., IČO: 61835297
            Kupující: Měřicí odběratel a.s., IČO: 87654321
            Smlouva uzavřena dne 3. 2. 2026.
            Předmět: průběžné dodávky kancelářských židlí a stolů
            Platnost do: 31. 12. 2027
            TXT,
    ],
    'sml-kupni-omikron' => [
        'type' => 'contract',
        'language' => 'cs',
        'name' => 'Kupní smlouva SML-2026-1921 Nábytek Omikron',
        'fields' => ['contract_value' => ['value' => 80000, 'currency' => 'CZK']],
        'text' => <<<'TXT'
            KUPNÍ SMLOUVA č. SML-2026-1921
            Prodávající: Nábytek Omikron s.r.o., IČO: 61835297
            Kupující: Měřicí odběratel a.s., IČO: 87654321
            Smlouva uzavřena dne 15. 6. 2026.
            Předmět: dodávka 12 skříní do archivu
            Kupní cena: 80 000,00 Kč
            TXT,
    ],
    'sml-dodatek-omikron' => [
        'type' => 'contract',
        'language' => 'cs',
        'name' => 'Dodatek č. 1 k rámcové smlouvě Nábytek Omikron',
        'text' => <<<'TXT'
            DODATEK č. 1
            k rámcové smlouvě ze dne 3. 2. 2026
            uzavřené mezi Nábytek Omikron s.r.o., IČO: 61835297,
            a Měřicí odběratel a.s., IČO: 87654321
            Smluvní strany se dohodly na rozšíření sortimentu o konferenční stoly.
            TXT,
    ],
    'sml-eta-tisk' => [
        'type' => 'contract',
        'language' => 'cs',
        'name' => 'Smlouva SML-2026-1922 Tiskárna Éta',
        'text' => <<<'TXT'
            SMLOUVA č. SML-2026-1922
            Zhotovitel: Tiskárna Éta a.s., IČO: 83057264
            Objednatel: Měřicí odběratel a.s., IČO: 87654321
            Smlouva uzavřena dne 3. 2. 2026.
            Předmět: tisk firemních materiálů
            TXT,
    ],
    'sml-zeta-uklid' => [
        'type' => 'contract',
        'language' => 'cs',
        'name' => 'Smlouva o úklidu SML-2026-1923 Úklid Zeta',
        'text' => <<<'TXT'
            SMLOUVA č. SML-2026-1923 o úklidových službách
            Poskytovatel: Úklid Zeta s.r.o., IČO: 72946153
            Objednatel: Měřicí odběratel a.s., IČO: 87654321
            Smlouva uzavřena dne 1. 4. 2026.
            Předmět: pravidelný úklid kanceláří
            TXT,
    ],
    'sml-zeta-okna' => [
        'type' => 'contract',
        'language' => 'cs',
        'name' => 'Smlouva o mytí oken SML-2026-1924 Úklid Zeta',
        'text' => <<<'TXT'
            SMLOUVA č. SML-2026-1924 o mytí oken
            Poskytovatel: Úklid Zeta s.r.o., IČO: 72946153
            Objednatel: Měřicí odběratel a.s., IČO: 87654321
            Smlouva uzavřena dne 1. 4. 2026.
            Předmět: mytí oken dvakrát ročně
            TXT,
    ],
    'sml-servis-tiskaren' => [
        'type' => 'contract',
        'language' => 'cs',
        'name' => 'Smlouva o servisu tiskáren SML-2026-1925 Gama',
        'text' => <<<'TXT'
            SMLOUVA č. SML-2026-1925 o servisu tiskáren
            Zhotovitel: Gama servis spol. s r.o., IČO: 24681357
            Objednatel: Měřicí odběratel a.s., IČO: 87654321
            Smlouva uzavřena dne 12. 5. 2026.
            Předmět: pravidelný servis tiskáren ve všech pobočkách
            TXT,
    ],
    'sml-servis-tiskaren-starsi' => [
        'type' => 'contract',
        'language' => 'cs',
        'name' => 'Smlouva o servisu tiskáren SML-2026-1926 Tiskárna Éta',
        'text' => <<<'TXT'
            SMLOUVA č. SML-2026-1926 o servisu tiskáren
            Zhotovitel: Tiskárna Éta a.s., IČO: 83057264
            Objednatel: Měřicí odběratel a.s., IČO: 87654321
            Smlouva uzavřena dne 20. 1. 2026.
            Předmět: servis tiskáren v sídle firmy
            TXT,
    ],
    'sml-voda' => [
        'type' => 'contract',
        'language' => 'cs',
        'name' => 'Smlouva o dodávkách vody SML-2026-1927 Pramen Iota',
        'text' => <<<'TXT'
            SMLOUVA č. SML-2026-1927 o dodávkách vody
            Dodavatel: Pramen Iota s.r.o., IČO: 92847135
            Odběratel: Měřicí odběratel a.s., IČO: 87654321
            Smlouva uzavřena dne 12. 5. 2026.
            Předmět: dodávky balené vody do kanceláří
            TXT,
    ],
    'ctr-framework-riverside' => [
        'type' => 'contract',
        'language' => 'en',
        'name' => 'Framework agreement CTR-2026-1930 Riverside',
        'text' => <<<'TXT'
            FRAMEWORK AGREEMENT
            Agreement No.: CTR-2026-1930
            Provider: Riverside Logistics Ltd, Company ID: 70412583
            Customer: Measurement Customer Inc., Company ID: 87654321
            Date of agreement: 10 March 2026
            Scope: warehousing and transport services
            TXT,
    ],
    'ctr-riverside-courier' => [
        'type' => 'contract',
        'language' => 'en',
        'name' => 'Courier service agreement CTR-2026-1931 Riverside',
        'text' => <<<'TXT'
            SERVICE AGREEMENT
            Agreement No.: CTR-2026-1931
            Provider: Riverside Logistics Ltd, Company ID: 70412583
            Customer: Measurement Customer Inc., Company ID: 87654321
            Date of agreement: 4 May 2026
            Scope: courier services in Prague
            TXT,
    ],
    'ctr-cleaning-services' => [
        'type' => 'contract',
        'language' => 'en',
        'name' => 'Cleaning services agreement CTR-2026-1932 Clearbrook',
        'text' => <<<'TXT'
            CLEANING SERVICES AGREEMENT
            Agreement No.: CTR-2026-1932
            Provider: Clearbrook Cleaning Ltd, Company ID: 85274196
            Customer: Measurement Customer Inc., Company ID: 87654321
            Signed on 12 May 2026
            Scope: cleaning services for the headquarters
            TXT,
    ],
    'ctr-window-cleaning' => [
        'type' => 'contract',
        'language' => 'en',
        'name' => 'Window cleaning agreement CTR-2026-1933 Clearbrook',
        'text' => <<<'TXT'
            WINDOW CLEANING AGREEMENT
            Agreement No.: CTR-2026-1933
            Provider: Clearbrook Cleaning Ltd, Company ID: 85274196
            Customer: Measurement Customer Inc., Company ID: 87654321
            Signed on 10 March 2026
            Scope: window cleaning services twice a year
            TXT,
    ],
    'sml-kappa' => [
        'type' => 'contract',
        'language' => 'cs',
        'name' => 'Kupní smlouva SML-2026-1940 Sedadla Kappa',
        'fields' => ['contract_value' => ['value' => 174000, 'currency' => 'CZK']],
        'text' => <<<'TXT'
            KUPNÍ SMLOUVA č. SML-2026-1940
            Prodávající: Sedadla Kappa s.r.o., IČO: 53718264
            Kupující: Měřicí odběratel a.s., IČO: 87654321
            Smlouva uzavřena dne 8. 7. 2026.
            Předmět: průběžné dodávky sedacího nábytku
            Kupní cena: 174 000,00 Kč
            TXT,
    ],
    'ctr-willowmere' => [
        'type' => 'contract',
        'language' => 'en',
        'name' => 'Supply contract CTR-2026-1942 Willowmere',
        'fields' => ['contract_value' => ['value' => 18000, 'currency' => 'EUR']],
        'text' => <<<'TXT'
            SUPPLY CONTRACT
            Contract No.: CTR-2026-1942
            Supplier: Willowmere Furniture Ltd, Company ID: 46280593
            Customer: Measurement Customer Inc., Company ID: 87654321
            Signed on 14 July 2026
            Scope: seating for meeting rooms and reception areas
            Total value: 18 000.00 EUR
            TXT,
    ],
    // invoices
    'fv-slepene-sloupce' => [
        'type' => 'invoice',
        'language' => 'cs',
        'name' => 'Faktura FV-2026-1901 Nábytek Omikron',
        'fields' => ['amount_total' => ['value' => 38720, 'currency' => 'CZK']],
        'text' => <<<'TXT'
            FAKTURA – DAŇOVÝ DOKLAD
            Číslo faktury: FV-2026-1901
            Odběratel:Dodavatel:
            Měřicí odběratel a.s.Nábytek Omikron s.r.o.
            IČO: 87654321IČO: 61835297
            DIČ: CZ87654321DIČ: CZ61835297
            Číslo objednávky: OBJ-2026-1901
            Dodávka 10 ks kancelářská židle Komfort
            Datum vystavení: 9. 3. 2026
            Celkem k úhradě: 38 720,00 Kč
            TXT,
    ],
    'fv-jen-dic' => [
        'type' => 'invoice',
        'language' => 'cs',
        'name' => 'Faktura FV-2026-1902 Nábytek Omikron',
        'fields' => ['amount_total' => ['value' => 38720, 'currency' => 'CZK']],
        'text' => <<<'TXT'
            Faktura – daňový doklad
            Číslo faktury: FV-2026-1902
            Dodavatel: Nábytek Omikron s.r.o., DIČ: CZ61835297
            Odběratel: Měřicí odběratel a.s., IČO: 87654321
            Objednávka č. OBJ-2026-1901 – druhá část dodávky kancelářských židlí
            Celkem k úhradě: 38 720,00 Kč
            TXT,
    ],
    'fv-mena-eur' => [
        'type' => 'invoice',
        'language' => 'cs',
        'name' => 'Faktura FV-2026-1903 Nábytek Omikron',
        'fields' => ['amount_total' => ['value' => 2080, 'currency' => 'EUR']],
        'text' => <<<'TXT'
            Faktura – daňový doklad
            Číslo faktury: FV-2026-1903
            Dodavatel: Nábytek Omikron s.r.o., IČO: 61835297
            Číslo objednávky: OBJ-2026-1902
            Konferenční stůl Oval, 4 ks
            Celkem k úhradě: 2 080,00 EUR
            TXT,
    ],
    'inv-riverside' => [
        'type' => 'invoice',
        'language' => 'en',
        'name' => 'Invoice INV-2026-1904 Riverside',
        'fields' => ['amount_total' => ['value' => 5600, 'currency' => 'EUR']],
        'text' => <<<'TXT'
            INVOICE
            Invoice No.: INV-2026-1904
            Supplier: Riverside Logistics Ltd, Company ID: 70412583, VAT ID: CZ70412583
            Customer: Measurement Customer Inc.
            PO number: PO-2026-1903
            Total due: 5 600.00 EUR
            TXT,
    ],
    'fv-pole-ico' => [
        'type' => 'invoice',
        'language' => 'cs',
        'name' => 'Faktura FV-2026-1905 Úklid Zeta',
        'fields' => ['invoice_number' => 'FV-2026-1905', 'supplier_ico' => '72946153', 'amount_total' => ['value' => 21780, 'currency' => 'CZK']],
        'text' => <<<'TXT'
            Faktura – daňový doklad
            Číslo faktury: FV-2026-1905
            Dodavatel: Úklid Zeta s.r.o.
            Vaše objednávka č.: OBJ-2026-1904
            Úklid kanceláří za březen 2026
            Celkem k úhradě: 21 780,00 Kč
            TXT,
    ],
    'fv-bez-ico' => [
        'type' => 'invoice',
        'language' => 'cs',
        'name' => 'Faktura FV-2026-1906 Úklid Zeta',
        'fields' => ['amount_total' => ['value' => 1815, 'currency' => 'CZK']],
        'text' => <<<'TXT'
            Faktura – daňový doklad
            Číslo faktury: FV-2026-1906
            Dodavatel: Úklid Zeta s.r.o.
            Vaše objednávka č.: OBJ-2026-1904
            Doúčtování čisticích prostředků
            Celkem k úhradě: 1 815,00 Kč
            TXT,
    ],
    'fv-rozpor' => [
        'type' => 'invoice',
        'language' => 'cs',
        'name' => 'Faktura FV-2026-1907 Tiskárna Éta',
        'fields' => ['amount_total' => ['value' => 14520, 'currency' => 'CZK']],
        'text' => <<<'TXT'
            Faktura – daňový doklad
            Číslo faktury: FV-2026-1907
            Dodavatel: Tiskárna Éta a.s., IČO: 83057264
            Odběratel: Měřicí odběratel a.s., IČO: 87654321
            Číslo objednávky: OBJ-2026-1905
            Tisk 500 ks firemních brožur
            Celkem k úhradě: 14 520,00 Kč
            TXT,
    ],
    'fv-dic-jina-firma' => [
        'type' => 'invoice',
        'language' => 'cs',
        'name' => 'Faktura FV-2026-1908 Kancelář Alfa',
        'fields' => ['amount_total' => ['value' => 3630, 'currency' => 'CZK']],
        'text' => <<<'TXT'
            Faktura – daňový doklad
            Číslo faktury: FV-2026-1908
            Dodavatel: Kancelář Alfa s.r.o., DIČ: CZ12345678
            Číslo objednávky: OBJ-2026-1906
            Kopírovací papír A4, 30 balíků
            Celkem k úhradě: 3 630,00 Kč
            TXT,
    ],
    'inv-hollow-oak' => [
        'type' => 'invoice',
        'language' => 'en',
        'name' => 'Invoice INV-2026-1909 Hollow Oak',
        'fields' => ['amount_total' => ['value' => 3200, 'currency' => 'EUR']],
        'text' => <<<'TXT'
            INVOICE
            Invoice number: INV-2026-1909
            Hollow Oak Consulting Ltd, VAT No.: GB294173658
            Your PO: PO-2026-1907
            Workshop on records retention, 2 days
            Total due: 3 200.00 EUR
            TXT,
    ],
    'fv-lambda' => [
        'type' => 'invoice',
        'language' => 'cs',
        'name' => 'Faktura FV-2026-1910 Lambda Facility',
        'fields' => ['amount_total' => ['value' => 8712, 'currency' => 'CZK']],
        'text' => <<<'TXT'
            Faktura – daňový doklad
            Číslo faktury: FV-2026-1910
            Odběratel: Měřicí odběratel a.s., IČO: 87654321, DIČ: CZ87654321
            Dodavatel: Lambda Facility s.r.o.
            Číslo objednávky: OBJ-2026-1908
            Revize hasicích přístrojů – duben 2026
            Celkem k úhradě: 8 712,00 Kč
            TXT,
    ],
    'inv-office-chairs' => [
        'type' => 'invoice',
        'language' => 'en',
        'name' => 'Invoice INV-2026-1911 Oakridge Seating',
        'fields' => ['amount_total' => ['value' => 6250, 'currency' => 'EUR']],
        'text' => <<<'TXT'
            INVOICE
            Invoice No.: INV-2026-1911
            Oakridge Seating Ltd, Company ID: 31597264
            PO number: PO-2026-1909
            25 ergonomic office chairs
            Total due: 6 250.00 EUR
            TXT,
    ],
    'fv-omikron-dle-smlouvy' => [
        'type' => 'invoice',
        'language' => 'cs',
        'name' => 'Faktura FV-2026-1921 Nábytek Omikron',
        'fields' => ['amount_total' => ['value' => 96800, 'currency' => 'CZK']],
        'text' => <<<'TXT'
            Faktura – daňový doklad
            Číslo faktury: FV-2026-1921
            Dodavatel: Nábytek Omikron s.r.o., IČO: 61835297
            Odběratel: Měřicí odběratel a.s., IČO: 87654321
            Dodávka 12 skříní do archivu dle smlouvy ze dne 15. 6. 2026.
            Celkem k úhradě: 96 800,00 Kč
            TXT,
    ],
    'fv-zeta-dle-smlouvy' => [
        'type' => 'invoice',
        'language' => 'cs',
        'name' => 'Faktura FV-2026-1923 Úklid Zeta',
        'fields' => ['amount_total' => ['value' => 15730, 'currency' => 'CZK']],
        'text' => <<<'TXT'
            Faktura – daňový doklad
            Číslo faktury: FV-2026-1923
            Dodavatel: Úklid Zeta s.r.o., IČO: 72946153
            Úklid kanceláří za duben 2026 dle smlouvy ze dne 1. 4. 2026.
            Celkem k úhradě: 15 730,00 Kč
            TXT,
    ],
    'fv-servis-bez-protistrany' => [
        'type' => 'invoice',
        'language' => 'cs',
        'name' => 'Faktura FV-2026-1925 servis tiskáren',
        'fields' => ['amount_total' => ['value' => 4235, 'currency' => 'CZK']],
        'text' => <<<'TXT'
            Faktura – daňový doklad
            Číslo faktury: FV-2026-1925
            Fakturujeme servisní zásah v pobočce Brno na základě smlouvy o servisu tiskáren ze dne 12. 5. 2026.
            Celkem k úhradě: 4 235,00 Kč
            TXT,
    ],
    'inv-riverside-framework' => [
        'type' => 'invoice',
        'language' => 'en',
        'name' => 'Invoice INV-2026-1930 Riverside',
        'fields' => ['amount_total' => ['value' => 2400, 'currency' => 'EUR']],
        'text' => <<<'TXT'
            INVOICE
            Invoice No.: INV-2026-1930
            Supplier: Riverside Logistics Ltd, Company ID: 70412583
            Storage fees for June 2026 under the framework agreement dated 10 March 2026.
            Total due: 2 400.00 EUR
            TXT,
    ],
    'inv-cleaning-no-counterparty' => [
        'type' => 'invoice',
        'language' => 'en',
        'name' => 'Invoice INV-2026-1932 cleaning',
        'fields' => ['amount_total' => ['value' => 1150, 'currency' => 'EUR']],
        'text' => <<<'TXT'
            INVOICE
            Invoice No.: INV-2026-1932
            Cleaning of the headquarters in June 2026
            under the cleaning services agreement dated 12 May 2026.
            Total due: 1 150.00 EUR
            TXT,
    ],
    'inv-willowmere' => [
        'type' => 'invoice',
        'language' => 'en',
        'name' => 'Invoice INV-2026-1943 Willowmere',
        'fields' => ['amount_total' => ['value' => 2940, 'currency' => 'EUR']],
        'text' => <<<'TXT'
            INVOICE
            Invoice No.: INV-2026-1943
            Willowmere Furniture Ltd, Company ID: 46280593
            Contract No.: CTR-2026-1942
            12 mesh office chairs
            Total due: 2 940.00 EUR
            TXT,
    ],
    'obj-voda-bez-protistrany' => [
        'type' => 'order',
        'language' => 'cs',
        'name' => 'Objednávka balené vody',
        'fields' => ['amount_total' => ['value' => 3200, 'currency' => 'CZK']],
        'text' => <<<'TXT'
            OBJEDNÁVKA
            Objednáváme 40 barelů balené vody pro recepci
            dle smlouvy o dodávkách vody ze dne 12. 5. 2026.
            Datum objednávky: 2. 6. 2026
            Celkem: 3 200,00 Kč
            TXT,
    ],
    'obj-tisk-bez-protistrany' => [
        'type' => 'order',
        'language' => 'cs',
        'name' => 'Objednávka letáků',
        'fields' => ['amount_total' => ['value' => 18500, 'currency' => 'CZK']],
        'text' => <<<'TXT'
            OBJEDNÁVKA
            Objednáváme 2 000 letáků na veletrh
            na základě smlouvy o tisku firemních materiálů ze dne 3. 2. 2026.
            Datum objednávky: 9. 6. 2026
            Celkem: 18 500,00 Kč
            TXT,
    ],
    'po-riverside-courier' => [
        'type' => 'order',
        'language' => 'en',
        'name' => 'Purchase order Riverside courier',
        'fields' => ['amount_total' => ['value' => 980, 'currency' => 'EUR']],
        'text' => <<<'TXT'
            PURCHASE ORDER
            Supplier: Riverside Logistics Ltd, Company ID: 70412583
            Buyer: Measurement Customer Inc., Company ID: 87654321
            Courier deliveries in June 2026 under the service agreement dated 4 May 2026.
            Total: 980.00 EUR
            TXT,
    ],
    'inv-willowmere-sofas' => [
        'type' => 'invoice',
        'language' => 'en',
        'name' => 'Invoice Willowmere sofas',
        'fields' => ['amount_total' => ['value' => 3100, 'currency' => 'EUR']],
        'text' => <<<'TXT'
            INVOICE
            Supplier: Willowmere Furniture Ltd, Company ID: 46280593
            Customer: Measurement Customer Inc., Company ID: 87654321
            Two reception sofas as per the supply contract signed on 14 July 2026.
            Total due: 3 100.00 EUR
            TXT,
    ],
    'po-window-cleaning-no-counterparty' => [
        'type' => 'order',
        'language' => 'en',
        'name' => 'Purchase order window cleaning',
        'fields' => ['amount_total' => ['value' => 420, 'currency' => 'EUR']],
        'text' => <<<'TXT'
            PURCHASE ORDER
            Extra window cleaning of the ground floor
            under the window cleaning agreement dated 10 March 2026.
            Order date: 2 June 2026
            Total: 420.00 EUR
            TXT,
    ],
    'po-storage-no-counterparty' => [
        'type' => 'order',
        'language' => 'en',
        'name' => 'Purchase order pallet storage',
        'fields' => ['amount_total' => ['value' => 760, 'currency' => 'EUR']],
        'text' => <<<'TXT'
            PURCHASE ORDER
            Pallet storage for July 2026
            under the transport services agreement dated 10 March 2026.
            Order date: 1 July 2026
            Total: 760.00 EUR
            TXT,
    ],
];

/*
 * Ground truth, declared by hand (never computed by the matcher). Links are [from, to] in the direction of the
 * reference; numbers are written as in the document. Types: order (Objednávka), invoice (Faktura), contract (Smlouva).
 * Milestone 19: the counterparty of a document is its identifiers without our company; the currency of a link comes
 * only from the amount fields (amount_total, contract_value); candidates follow the rules of part B2. A search lists
 * the direct hits after the type filter (documents) and the documents of the type found only through one active link
 * to a document of another type that has a word of the rest (via_link, part A2; words as prefixes of SearchQuery::stem).
 */
$company = fn (string $value, string $source = 'text') => ['kind' => 'company', 'value' => $value, 'source' => $source];
$vat = fn (string $value) => ['kind' => 'vat', 'value' => $value, 'source' => 'text'];
$milestone = array_fill_keys(array_keys($documents), 18) + array_fill_keys(array_keys($added), 19);
$documents += $added;
$expected = [
    'types' => ['order' => 'Objednávka', 'invoice' => 'Faktura', 'contract' => 'Smlouva'],
    'own_numbers' => [
        'obj-alfa' => ['OBJ-2026-1101'],
        'po-northwind' => ['PO-2026-1102'],
        'po-space' => ['PO 4183'],
        'po-name-only' => ['PO-2026-1103'],
        'obj-dup-beta' => ['OBJ-2026-1150'],
        'obj-dup-gama' => ['OBJ-2026-1150'],
        'sod-delta' => ['SOD/2026/932'],
        'sml-ramcova' => ['SML-2026-107'],
        'ctr-service' => ['CTR-2026-0311'],
        'sml-dodatek' => [],
        'ctr-amendment' => [],
        'fv-objednavka-smlouva' => ['FV-2026-1042'],
        'inv-po-contract' => ['INV-2026-1042'],
        'inv-po-space' => ['INV-2026-1043'],
        'fv-nejednoznacna' => ['FV-2026-1044'],
        'fv-nenalezena' => ['FV-2026-1045'],
        'fv-smlouva-lomitka' => ['FV-2026-1046'],
        'inv-po-name' => ['INV-2026-1047'],
        'inv-self' => ['INV-2026-1048'],
        'fv-pole-smlouva' => ['FV-2026-1049'],
        'fv-rusiva-cisla' => ['FV-2026-1050'],
        'db-k-fakture' => ['DB-2026-1201'],
        'cn-to-invoice' => ['CN-2026-1202'],
        'cn-original' => ['CN-2026-1203'],
        'db-puvodni' => ['DB-2026-1204'],
        'fv-ico-pod-stitkem' => ['FV-2026-1051'],
        'inv-sloupce' => ['FV-2026-1052'],
        'obj-omikron' => ['OBJ-2026-1901'],
        'obj-omikron-stoly' => ['OBJ-2026-1902'],
        'po-riverside' => ['PO-2026-1903'],
        'obj-zeta' => ['OBJ-2026-1904'],
        'obj-zeta-okna' => ['OBJ-2026-1905'],
        'obj-eta' => ['OBJ-2026-1906'],
        'po-hollow-oak' => ['PO-2026-1907'],
        'obj-lambda' => ['OBJ-2026-1908'],
        'po-office-chairs' => ['PO-2026-1909'],
        'obj-kappa' => ['OBJ-2026-1941'],
        'ctr-office-chairs' => ['CTR-2026-1912'],
        'sml-ramcova-omikron' => ['SML-2026-1920'],
        'sml-kupni-omikron' => ['SML-2026-1921'],
        'sml-dodatek-omikron' => [],
        'sml-eta-tisk' => ['SML-2026-1922'],
        'sml-zeta-uklid' => ['SML-2026-1923'],
        'sml-zeta-okna' => ['SML-2026-1924'],
        'sml-servis-tiskaren' => ['SML-2026-1925'],
        'sml-servis-tiskaren-starsi' => ['SML-2026-1926'],
        'sml-voda' => ['SML-2026-1927'],
        'ctr-framework-riverside' => ['CTR-2026-1930'],
        'ctr-riverside-courier' => ['CTR-2026-1931'],
        'ctr-cleaning-services' => ['CTR-2026-1932'],
        'ctr-window-cleaning' => ['CTR-2026-1933'],
        'sml-kappa' => ['SML-2026-1940'],
        'ctr-willowmere' => ['CTR-2026-1942'],
        'fv-slepene-sloupce' => ['FV-2026-1901'],
        'fv-jen-dic' => ['FV-2026-1902'],
        'fv-mena-eur' => ['FV-2026-1903'],
        'inv-riverside' => ['INV-2026-1904'],
        'fv-pole-ico' => ['FV-2026-1905'],
        'fv-bez-ico' => ['FV-2026-1906'],
        'fv-rozpor' => ['FV-2026-1907'],
        'fv-dic-jina-firma' => ['FV-2026-1908'],
        'inv-hollow-oak' => ['INV-2026-1909'],
        'fv-lambda' => ['FV-2026-1910'],
        'inv-office-chairs' => ['INV-2026-1911'],
        'fv-omikron-dle-smlouvy' => ['FV-2026-1921'],
        'fv-zeta-dle-smlouvy' => ['FV-2026-1923'],
        'fv-servis-bez-protistrany' => ['FV-2026-1925'],
        'inv-riverside-framework' => ['INV-2026-1930'],
        'inv-cleaning-no-counterparty' => ['INV-2026-1932'],
        'inv-willowmere' => ['INV-2026-1943'],
        'obj-voda-bez-protistrany' => [],
        'obj-tisk-bez-protistrany' => [],
        'po-riverside-courier' => [],
        'inv-willowmere-sofas' => [],
        'po-window-cleaning-no-counterparty' => [],
        'po-storage-no-counterparty' => [],
    ],
    'links' => [
        ['from' => 'obj-alfa', 'to' => 'sml-ramcova', 'number' => 'SML-2026-107', 'why' => 'order cites its framework contract', 'counterparty' => 'same', 'currency' => 'unknown'],
        ['from' => 'sml-dodatek', 'to' => 'sml-ramcova', 'number' => 'SML-2026-107', 'why' => 'amendment to contract (same type)', 'counterparty' => 'unknown', 'currency' => 'unknown'],
        ['from' => 'fv-objednavka-smlouva', 'to' => 'obj-alfa', 'number' => 'OBJ-2026-01101', 'why' => 'leading zero in the digit group', 'counterparty' => 'same', 'currency' => 'same'],
        ['from' => 'fv-objednavka-smlouva', 'to' => 'sod-delta', 'number' => 'SOD/2026/932', 'why' => 'slashes', 'counterparty' => 'different', 'currency' => 'same', 'note' => 'intentional conflict: an invoice of Kancelář Alfa cites the contract of Stavby Delta'],
        ['from' => 'inv-po-contract', 'to' => 'po-northwind', 'number' => 'PO-2026-1102', 'why' => 'label and value on separate lines', 'counterparty' => 'unknown', 'currency' => 'same'],
        ['from' => 'inv-po-contract', 'to' => 'ctr-service', 'number' => 'CTR-2026-0311', 'why' => 'English contract label', 'counterparty' => 'unknown', 'currency' => 'unknown'],
        ['from' => 'inv-po-space', 'to' => 'po-space', 'number' => 'PO 4183', 'why' => 'space between prefix and digits', 'counterparty' => 'unknown', 'currency' => 'same'],
        ['from' => 'fv-smlouva-lomitka', 'to' => 'sml-ramcova', 'number' => 'SML/2026/107', 'why' => 'slashes against hyphens', 'counterparty' => 'same', 'currency' => 'unknown'],
        ['from' => 'inv-po-name', 'to' => 'po-name-only', 'number' => 'PO-2026-1103', 'why' => 'target own number only in the document name', 'counterparty' => 'unknown', 'currency' => 'same'],
        ['from' => 'fv-pole-smlouva', 'to' => 'ctr-service', 'number' => 'CTR-2026-0311', 'why' => 'reference only in a metadata field', 'counterparty' => 'unknown', 'currency' => 'unknown'],
        ['from' => 'db-k-fakture', 'to' => 'fv-objednavka-smlouva', 'number' => 'FV-2026-1042', 'why' => 'credit note to invoice; INV-2026-1042 must not match', 'counterparty' => 'same', 'currency' => 'same'],
        ['from' => 'cn-to-invoice', 'to' => 'inv-po-contract', 'number' => 'INV-2026-1042', 'why' => 'credit note to invoice; FV-2026-1042 must not match', 'counterparty' => 'unknown', 'currency' => 'same'],
        ['from' => 'ctr-amendment', 'to' => 'ctr-service', 'number' => 'CTR-2026-0311', 'why' => 'the own label Contract No. inside the longer cited label', 'counterparty' => 'unknown', 'currency' => 'unknown'],
        ['from' => 'cn-original', 'to' => 'inv-po-space', 'number' => 'INV-2026-1043', 'why' => 'the own label Invoice No. inside Original invoice No.', 'counterparty' => 'unknown', 'currency' => 'same'],
        ['from' => 'db-puvodni', 'to' => 'fv-smlouva-lomitka', 'number' => 'FV-2026-1046', 'why' => 'the own label Daňový doklad č. inside Původní daňový doklad č.', 'counterparty' => 'unknown', 'currency' => 'same'],
        ['from' => 'inv-sloupce', 'to' => 'sml-ramcova', 'number' => 'SML-2026-107', 'why' => 'two columns: the cell under the label', 'counterparty' => 'unknown', 'currency' => 'unknown'],
        ['from' => 'inv-sloupce', 'to' => 'obj-alfa', 'number' => 'OBJ-2026-1101', 'why' => 'two columns: the cell under the label', 'counterparty' => 'unknown', 'currency' => 'same'],
        ['from' => 'fv-slepene-sloupce', 'to' => 'obj-omikron', 'number' => 'OBJ-2026-1901', 'why' => 'IČO and DIČ of both parties in glued columns (pdftotext)', 'counterparty' => 'same', 'currency' => 'same'],
        ['from' => 'fv-jen-dic', 'to' => 'obj-omikron', 'number' => 'OBJ-2026-1901', 'why' => 'only the DIČ against only the IČO of the same company (CZ + IČO)', 'counterparty' => 'same', 'currency' => 'same'],
        ['from' => 'fv-mena-eur', 'to' => 'obj-omikron-stoly', 'number' => 'OBJ-2026-1902', 'why' => 'the same counterparty; the invoice in EUR, the order in CZK (information only)', 'counterparty' => 'same', 'currency' => 'different'],
        ['from' => 'inv-riverside', 'to' => 'po-riverside', 'number' => 'PO-2026-1903', 'why' => 'English Company ID and VAT ID in the middle of the line', 'counterparty' => 'same', 'currency' => 'same'],
        ['from' => 'fv-pole-ico', 'to' => 'obj-zeta', 'number' => 'OBJ-2026-1904', 'why' => 'the IČO only in the field of the invoice and only in the text of the order', 'counterparty' => 'same', 'currency' => 'same'],
        ['from' => 'fv-bez-ico', 'to' => 'obj-zeta', 'number' => 'OBJ-2026-1904', 'why' => 'the invoice has no IČO or DIČ', 'counterparty' => 'unknown', 'currency' => 'same'],
        ['from' => 'fv-rozpor', 'to' => 'obj-zeta-okna', 'number' => 'OBJ-2026-1905', 'why' => 'intentional conflict: the number matches, the IČO of the supplier differs', 'counterparty' => 'different', 'currency' => 'same'],
        ['from' => 'fv-dic-jina-firma', 'to' => 'obj-eta', 'number' => 'OBJ-2026-1906', 'why' => 'intentional conflict: the Czech DIČ of one company against the IČO of another', 'counterparty' => 'different', 'currency' => 'same'],
        ['from' => 'inv-hollow-oak', 'to' => 'po-hollow-oak', 'number' => 'PO-2026-1907', 'why' => 'a foreign VAT No. and a Company No. are not comparable', 'counterparty' => 'unknown', 'currency' => 'same'],
        ['from' => 'fv-lambda', 'to' => 'obj-lambda', 'number' => 'OBJ-2026-1908', 'why' => 'only our IČO and DIČ (Odběratel) and the supplier name without IČO', 'counterparty' => 'unknown', 'counterparty_with_remembered_names' => 'same', 'currency' => 'same'],
        ['from' => 'inv-office-chairs', 'to' => 'po-office-chairs', 'number' => 'PO-2026-1909', 'why' => 'Company ID after the name at the start of the line', 'counterparty' => 'same', 'currency' => 'same'],
        ['from' => 'po-office-chairs', 'to' => 'ctr-office-chairs', 'number' => 'CTR-2026-1912', 'why' => 'English order cites its supply agreement', 'counterparty' => 'same', 'currency' => 'same'],
        ['from' => 'obj-kappa', 'to' => 'sml-kappa', 'number' => 'SML-2026-1940', 'why' => 'order cites its purchase contract, which has none of the words of the order (part A2)', 'counterparty' => 'same', 'currency' => 'same'],
        ['from' => 'inv-willowmere', 'to' => 'ctr-willowmere', 'number' => 'CTR-2026-1942', 'why' => 'English invoice cites its contract, which has none of the words of the invoice (part A2)', 'counterparty' => 'same', 'currency' => 'same'],
    ],
    'unresolved' => [
        ['document' => 'fv-nenalezena', 'type' => 'order', 'number' => 'OBJ-2026-1199', 'why' => 'no such order'],
        ['document' => 'fv-rusiva-cisla', 'type' => 'order', 'number' => '20261101', 'why' => 'digits only; must not match OBJ-2026-1101'],
    ],
    'ambiguous' => [
        ['document' => 'fv-nejednoznacna', 'type' => 'order', 'number' => 'OBJ-2026-1150', 'candidates' => ['obj-dup-beta', 'obj-dup-gama'], 'counterparty' => ['obj-dup-beta' => 'same', 'obj-dup-gama' => 'different']],
    ],
    'dropped' => [
        ['document' => 'inv-self', 'type' => 'invoice', 'number' => 'INV-2026-1048', 'why' => 'the document cites its own number'],
        ['document' => 'fv-rusiva-cisla', 'type' => 'order', 'number' => '2026', 'why' => 'a year'],
        ['document' => 'fv-rusiva-cisla', 'type' => 'contract', 'number' => '555', 'why' => 'too short'],
        ['document' => 'fv-ico-pod-stitkem', 'type' => 'order', 'number' => '24681357', 'why' => 'the IČO field of the document', 'hidden_from_text' => true],
    ],
    'noise' => ['12345678', '87654321', '11223344', 'CZ12345678', 'CZ00 1234 5678 9012 3456 7890', '20261042', '20261047', '20261201', '2026-10-13', '2026-10-14',
        '24681357', '36925814', '57913468', 'CZ57913468', '61835297', 'CZ61835297', 'CZ87654321', '70412583', 'CZ70412583', '72946153', '83057264', '09417256',
        'GB294173658', '49261735', '31597264', '85274196', '92847135', '53718264', '46280593'],
    'our_company' => [['name' => 'Měřicí odběratel a.s.', 'ico' => '87654321', 'dic' => 'CZ87654321']],
    'identifiers' => [
        'obj-alfa' => [$company('12345678'), $company('87654321')],
        'po-northwind' => [],
        'po-space' => [],
        'po-name-only' => [],
        'obj-dup-beta' => [$company('11223344')],
        'obj-dup-gama' => [$company('24681357')],
        'sod-delta' => [$company('36925814'), $company('87654321')],
        'sml-ramcova' => [$company('12345678'), $company('87654321')],
        'ctr-service' => [],
        'sml-dodatek' => [],
        'ctr-amendment' => [],
        'fv-objednavka-smlouva' => [$company('12345678'), $vat('CZ12345678'), $company('87654321')],
        'inv-po-contract' => [],
        'inv-po-space' => [],
        'fv-nejednoznacna' => [$company('11223344')],
        'fv-nenalezena' => [$company('12345678')],
        'fv-smlouva-lomitka' => [$company('12345678')],
        'inv-po-name' => [$company('57913468'), $vat('CZ57913468')],
        'inv-self' => [],
        'fv-pole-smlouva' => [],
        'fv-rusiva-cisla' => [$company('24681357')],
        'db-k-fakture' => [$company('12345678')],
        'cn-to-invoice' => [],
        'cn-original' => [],
        'db-puvodni' => [],
        'fv-ico-pod-stitkem' => [$company('24681357', 'field')],
        'inv-sloupce' => [],
        'obj-omikron' => [$company('61835297'), $company('87654321')],
        'obj-omikron-stoly' => [$company('61835297')],
        'po-riverside' => [$company('70412583'), $company('87654321')],
        'obj-zeta' => [$company('72946153')],
        'obj-zeta-okna' => [$company('72946153')],
        'obj-eta' => [$company('83057264')],
        'po-hollow-oak' => [$company('09417256')],
        'obj-lambda' => [$company('49261735')],
        'po-office-chairs' => [$company('31597264')],
        'obj-kappa' => [$company('53718264'), $company('87654321')],
        'ctr-office-chairs' => [$company('31597264'), $company('87654321')],
        'sml-ramcova-omikron' => [$company('61835297'), $company('87654321')],
        'sml-kupni-omikron' => [$company('61835297'), $company('87654321')],
        'sml-dodatek-omikron' => [$company('61835297'), $company('87654321')],
        'sml-eta-tisk' => [$company('83057264'), $company('87654321')],
        'sml-zeta-uklid' => [$company('72946153'), $company('87654321')],
        'sml-zeta-okna' => [$company('72946153'), $company('87654321')],
        'sml-servis-tiskaren' => [$company('24681357'), $company('87654321')],
        'sml-servis-tiskaren-starsi' => [$company('83057264'), $company('87654321')],
        'sml-voda' => [$company('92847135'), $company('87654321')],
        'ctr-framework-riverside' => [$company('70412583'), $company('87654321')],
        'ctr-riverside-courier' => [$company('70412583'), $company('87654321')],
        'ctr-cleaning-services' => [$company('85274196'), $company('87654321')],
        'ctr-window-cleaning' => [$company('85274196'), $company('87654321')],
        'sml-kappa' => [$company('53718264'), $company('87654321')],
        'ctr-willowmere' => [$company('46280593'), $company('87654321')],
        'fv-slepene-sloupce' => [$company('87654321'), $company('61835297'), $vat('CZ87654321'), $vat('CZ61835297')],
        'fv-jen-dic' => [$vat('CZ61835297'), $company('87654321')],
        'fv-mena-eur' => [$company('61835297')],
        'inv-riverside' => [$company('70412583'), $vat('CZ70412583')],
        'fv-pole-ico' => [$company('72946153', 'field')],
        'fv-bez-ico' => [],
        'fv-rozpor' => [$company('83057264'), $company('87654321')],
        'fv-dic-jina-firma' => [$vat('CZ12345678')],
        'inv-hollow-oak' => [$vat('GB294173658')],
        'fv-lambda' => [$company('87654321'), $vat('CZ87654321')],
        'inv-office-chairs' => [$company('31597264')],
        'fv-omikron-dle-smlouvy' => [$company('61835297'), $company('87654321')],
        'fv-zeta-dle-smlouvy' => [$company('72946153')],
        'fv-servis-bez-protistrany' => [],
        'inv-riverside-framework' => [$company('70412583')],
        'inv-cleaning-no-counterparty' => [],
        'inv-willowmere' => [$company('46280593')],
        'obj-voda-bez-protistrany' => [],
        'obj-tisk-bez-protistrany' => [],
        'po-riverside-courier' => [$company('70412583'), $company('87654321')],
        'inv-willowmere-sofas' => [$company('46280593'), $company('87654321')],
        'po-window-cleaning-no-counterparty' => [],
        'po-storage-no-counterparty' => [],
    ],
    'remembered_names' => [
        ['name' => 'Lambda Facility', 'identifier' => ['kind' => 'company', 'value' => '49261735'], 'documents' => ['obj-lambda', 'fv-lambda'],
            'why' => 'fv-lambda names its supplier without an IČO; the name gives it only when the document has no IČO or DIČ of a counterparty from a label or a field'],
    ],
    'relations_without_number' => [
        ['document' => 'sml-dodatek-omikron', 'language' => 'cs', 'type' => 'contract', 'quote' => 'k rámcové smlouvě ze dne 3. 2. 2026', 'dates' => ['2026-02-03'], 'subject_words' => ['rámcové'],
            'counterparty_known' => true, 'target' => 'sml-ramcova-omikron', 'candidates' => ['sml-ramcova-omikron'],
            'distractors' => ['sml-kupni-omikron' => 'same counterparty, another date', 'sml-eta-tisk' => 'same date, another counterparty'], 'why' => 'an amendment cites its framework contract by date and parties'],
        ['document' => 'fv-omikron-dle-smlouvy', 'language' => 'cs', 'type' => 'contract', 'quote' => 'dle smlouvy ze dne 15. 6. 2026', 'dates' => ['2026-06-15'], 'subject_words' => [],
            'counterparty_known' => true, 'target' => 'sml-kupni-omikron', 'candidates' => ['sml-kupni-omikron'],
            'distractors' => ['sml-ramcova-omikron' => 'same counterparty, another date', 'sml-dodatek-omikron' => 'same counterparty, another date'], 'why' => 'an invoice "dle smlouvy ze dne …"'],
        ['document' => 'fv-zeta-dle-smlouvy', 'language' => 'cs', 'type' => 'contract', 'quote' => 'dle smlouvy ze dne 1. 4. 2026', 'dates' => ['2026-04-01'], 'subject_words' => [],
            'counterparty_known' => true, 'target' => 'sml-zeta-uklid', 'candidates' => ['sml-zeta-uklid', 'sml-zeta-okna'],
            'distractors' => (object) [], 'why' => 'two contracts of the same counterparty from the same day: both are candidates, the user chooses'],
        ['document' => 'inv-riverside-framework', 'language' => 'en', 'type' => 'contract', 'quote' => 'under the framework agreement dated 10 March 2026', 'dates' => ['2026-03-10'], 'subject_words' => ['framework'],
            'counterparty_known' => true, 'target' => 'ctr-framework-riverside', 'candidates' => ['ctr-framework-riverside'],
            'distractors' => ['ctr-riverside-courier' => 'same counterparty, another date', 'ctr-window-cleaning' => 'same date, another counterparty'], 'why' => 'English "under the framework agreement dated …"'],
        ['document' => 'fv-servis-bez-protistrany', 'language' => 'cs', 'type' => 'contract', 'quote' => 'smlouvy o servisu tiskáren ze dne 12. 5. 2026', 'dates' => ['2026-05-12'], 'subject_words' => ['servisu', 'tiskáren'],
            'counterparty_known' => false, 'target' => 'sml-servis-tiskaren', 'candidates' => ['sml-servis-tiskaren'],
            'distractors' => ['sml-voda' => 'same date, other subject', 'ctr-cleaning-services' => 'same date, other subject', 'sml-servis-tiskaren-starsi' => 'same subject, another date'],
            'why' => 'no counterparty: the date and every subject word'],
        ['document' => 'inv-cleaning-no-counterparty', 'language' => 'en', 'type' => 'contract', 'quote' => 'under the cleaning services agreement dated 12 May 2026', 'dates' => ['2026-05-12'], 'subject_words' => ['cleaning', 'services'],
            'counterparty_known' => false, 'target' => 'ctr-cleaning-services', 'candidates' => ['ctr-cleaning-services'],
            'distractors' => ['ctr-window-cleaning' => 'same subject, another date', 'sml-servis-tiskaren' => 'same date, other subject', 'sml-voda' => 'same date, other subject'],
            'why' => 'no counterparty: the date and every subject word'],
        ['document' => 'obj-voda-bez-protistrany', 'language' => 'cs', 'type' => 'contract', 'quote' => 'dle smlouvy o dodávkách vody ze dne 12. 5. 2026', 'dates' => ['2026-05-12'], 'subject_words' => ['dodávkách', 'vody'],
            'counterparty_known' => false, 'target' => 'sml-voda', 'candidates' => ['sml-voda'],
            'distractors' => ['sml-servis-tiskaren' => 'same date, other subject', 'ctr-cleaning-services' => 'same date, other subject'],
            'why' => 'an order without a counterparty: the date and every subject word'],
        ['document' => 'obj-tisk-bez-protistrany', 'language' => 'cs', 'type' => 'contract', 'quote' => 'na základě smlouvy o tisku firemních materiálů ze dne 3. 2. 2026', 'dates' => ['2026-02-03'], 'subject_words' => ['tisku', 'firemních', 'materiálů'],
            'counterparty_known' => false, 'target' => 'sml-eta-tisk', 'candidates' => ['sml-eta-tisk'],
            'distractors' => ['sml-ramcova-omikron' => 'same date, other subject', 'sml-dodatek-omikron' => 'the same date in its text, other subject'],
            'why' => 'an order without a counterparty "na základě smlouvy o … ze dne …"'],
        ['document' => 'po-riverside-courier', 'language' => 'en', 'type' => 'contract', 'quote' => 'under the service agreement dated 4 May 2026', 'dates' => ['2026-05-04'], 'subject_words' => ['service'],
            'counterparty_known' => true, 'target' => 'ctr-riverside-courier', 'candidates' => ['ctr-riverside-courier'],
            'distractors' => ['ctr-framework-riverside' => 'same counterparty, another date'],
            'why' => 'an English order of a counterparty with two agreements'],
        ['document' => 'inv-willowmere-sofas', 'language' => 'en', 'type' => 'contract', 'quote' => 'as per the supply contract signed on 14 July 2026', 'dates' => ['2026-07-14'], 'subject_words' => ['supply'],
            'counterparty_known' => true, 'target' => 'ctr-willowmere', 'candidates' => ['ctr-willowmere'],
            'distractors' => ['ctr-office-chairs' => 'a supply agreement of another counterparty and date'],
            'why' => 'English "as per the … contract signed on …"'],
        ['document' => 'po-window-cleaning-no-counterparty', 'language' => 'en', 'type' => 'contract', 'quote' => 'under the window cleaning agreement dated 10 March 2026', 'dates' => ['2026-03-10'], 'subject_words' => ['window', 'cleaning'],
            'counterparty_known' => false, 'target' => 'ctr-window-cleaning', 'candidates' => ['ctr-window-cleaning'],
            'distractors' => ['ctr-framework-riverside' => 'same date, other subject', 'ctr-cleaning-services' => 'one subject word, another date'],
            'why' => 'no counterparty: the date and every subject word'],
        ['document' => 'po-storage-no-counterparty', 'language' => 'en', 'type' => 'contract', 'quote' => 'under the transport services agreement dated 10 March 2026', 'dates' => ['2026-03-10'], 'subject_words' => ['transport', 'services'],
            'counterparty_known' => false, 'target' => 'ctr-framework-riverside', 'candidates' => ['ctr-framework-riverside'],
            'distractors' => ['ctr-window-cleaning' => 'same date, one subject word only', 'ctr-riverside-courier' => 'courier services, another date'],
            'why' => 'no counterparty: the date and every subject word, one of them shared by a distractor'],
    ],
    'searches_without_number' => [
        ['query' => 'smlouvy na kancelářské židle', 'language' => 'cs', 'types' => ['contract'], 'rest' => 'na kancelářské židle', 'documents' => ['sml-ramcova', 'sml-ramcova-omikron'],
            'via_link' => [['document' => 'sml-kappa', 'via' => ['obj-kappa']]]],
        ['query' => 'hledám smlouvy na kancelářské židle', 'language' => 'cs', 'types' => ['contract'], 'rest' => 'na kancelářské židle', 'documents' => ['sml-ramcova', 'sml-ramcova-omikron'],
            'via_link' => [['document' => 'sml-kappa', 'via' => ['obj-kappa']]]],
        ['query' => 'objednávky kancelářských židlí', 'language' => 'cs', 'types' => ['order'], 'rest' => 'kancelářských židlí', 'documents' => ['obj-alfa', 'obj-omikron', 'obj-kappa'],
            'via_link' => []],
        ['query' => 'faktury na kancelářské židle', 'language' => 'cs', 'types' => ['invoice'], 'rest' => 'na kancelářské židle', 'documents' => ['fv-slepene-sloupce', 'fv-jen-dic'],
            'via_link' => [['document' => 'fv-objednavka-smlouva', 'via' => ['obj-alfa']], ['document' => 'fv-smlouva-lomitka', 'via' => ['sml-ramcova']], ['document' => 'inv-sloupce', 'via' => ['obj-alfa', 'sml-ramcova']]]],
        ['query' => 'faktury za úklid', 'language' => 'cs', 'types' => ['invoice'], 'rest' => 'za úklid', 'documents' => ['fv-pole-ico', 'fv-bez-ico', 'fv-zeta-dle-smlouvy'],
            'via_link' => [['document' => 'fv-rozpor', 'via' => ['obj-zeta-okna']]]],
        ['query' => 'smlouvy o servisu tiskáren', 'language' => 'cs', 'types' => ['contract'], 'rest' => 'o servisu tiskáren', 'documents' => ['sml-servis-tiskaren', 'sml-servis-tiskaren-starsi'],
            'via_link' => [['document' => 'ctr-service', 'via' => ['fv-pole-smlouva']]]],
        ['query' => 'contracts for office chairs', 'language' => 'en', 'types' => ['contract'], 'rest' => 'for office chairs', 'documents' => ['ctr-office-chairs'],
            'via_link' => [['document' => 'ctr-willowmere', 'via' => ['inv-willowmere']]]],
        ['query' => 'orders for office chairs', 'language' => 'en', 'types' => ['order'], 'rest' => 'for office chairs', 'documents' => ['po-office-chairs'],
            'via_link' => []],
        ['query' => 'invoices for office chairs', 'language' => 'en', 'types' => ['invoice'], 'rest' => 'for office chairs', 'documents' => ['inv-office-chairs', 'inv-willowmere'],
            'via_link' => []],
        ['query' => 'invoices for cleaning', 'language' => 'en', 'types' => ['invoice'], 'rest' => 'for cleaning', 'documents' => ['inv-cleaning-no-counterparty'],
            'via_link' => []],
    ],
];

$dir = __DIR__;
$evalDir = dirname($dir, 3).'/modules/ai-suggest/eval/fixtures';
$codes = ['invoice' => 'faktura', 'order' => 'objednavka', 'contract' => 'smlouva'];
$departments = ['invoice' => 'Finanční', 'order' => 'Obchodní', 'contract' => 'Obchodní'];
foreach (glob($evalDir.'/*-link-*', GLOB_ONLYDIR) ?: [] as $stale) {
    array_map('unlink', glob($stale.'/*') ?: []);
    rmdir($stale);
}
$cited = [];
foreach ($expected['links'] as $link) {
    $cited[$link['from']][] = ['type_code' => $codes[$documents[$link['to']]['type']], 'number' => $link['number']];
}
foreach ([...$expected['unresolved'], ...$expected['ambiguous']] as $reference) {
    $cited[$reference['document']][] = ['type_code' => $codes[$reference['type']], 'number' => $reference['number']];
}
$tolerated = [];
foreach ($expected['dropped'] as $reference) {
    if ($reference['hidden_from_text'] ?? false) {
        $tolerated[$reference['document']][] = ['type_code' => $codes[$reference['type']], 'number' => $reference['number']];
    }
}
$relations = [];
foreach ($expected['relations_without_number'] as $relation) {
    $relations[$relation['document']][] = ['type_code' => $codes[$relation['type']], 'quote' => $relation['quote']];
}
$case = 28;
foreach ($documents as $key => $document) {
    $references = array_values(array_filter($cited[$key] ?? [], fn (array $reference) => str_contains($document['text'], $reference['number'])));
    $name = sprintf('%s/%02d-link-%s', $evalDir, $case++, $key);
    mkdir($name);
    file_put_contents($name.'/document.txt', $document['text']."\n");
    file_put_contents($name.'/expected.json', json_encode([
        'language' => $document['language'], 'note' => 'propojení (milník '.$milestone[$key].'): '.$document['name'],
        'document_type_code' => $codes[$document['type']], 'department' => $departments[$document['type']], 'fields' => (object) [], 'references' => $references,
        ...(isset($tolerated[$key]) ? ['tolerated' => $tolerated[$key]] : []),
        'relations' => $relations[$key] ?? [],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
}
echo 'AI module evaluation cases written: '.count($documents)."\n";
if (in_array('--eval-only', $argv, true)) {
    exit(0);
}

if (! is_dir($dir.'/documents')) {
    mkdir($dir.'/documents');
}
foreach (glob($dir.'/documents/*.txt') ?: [] as $stale) {
    unlink($stale);
}
$index = [];
foreach ($documents as $key => $document) {
    file_put_contents($dir.'/documents/'.$key.'.txt', $document['text']."\n");
    $index[$key] = [
        'type' => $document['type'],
        'language' => $document['language'],
        'name' => $document['name'],
        'file' => 'documents/'.$key.'.txt',
        'fields' => (object) ($document['fields'] ?? []),
        'milestone' => $milestone[$key],
    ];
}
foreach (['own_numbers', 'identifiers'] as $list) {
    $unknown = array_diff(array_keys($expected[$list]), array_keys($index));
    if ($unknown !== [] || count($expected[$list]) !== count($index)) {
        fwrite(STDERR, $list.' must list every document exactly once'."\n");
        exit(1);
    }
}
$named = [...array_column($expected['links'], 'from'), ...array_column($expected['links'], 'to'), ...array_merge(...array_column($expected['searches_without_number'], 'documents'))];
foreach (array_merge(...array_column($expected['searches_without_number'], 'via_link')) as $found) {
    array_push($named, $found['document'], ...$found['via']);
}
foreach ($expected['relations_without_number'] as $relation) {
    array_push($named, $relation['document'], $relation['target'], ...$relation['candidates'], ...array_keys((array) $relation['distractors']));
}
if (array_diff($named, array_keys($index)) !== []) {
    fwrite(STDERR, 'unknown documents: '.implode(', ', array_unique(array_diff($named, array_keys($index))))."\n");
    exit(1);
}
file_put_contents($dir.'/expected.json', json_encode(['documents' => $index] + $expected, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
echo 'Linking fixtures regenerated: '.count($index)." documents.\n";
