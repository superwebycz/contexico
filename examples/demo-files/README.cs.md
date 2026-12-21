# Ukázkové soubory

[English](README.md) · Česky

**Uměle vytvořená** PDF pro vyzkoušení Contexica s ukázkovými daty (`php artisan contexico:demo-seed`).
Všechny osoby, firmy a čísla jsou smyšlené; IČO záměrně nesplňují kontrolní součet, takže nemohou patřit
skutečné firmě. Soubory vytváří `make-demo-files.sh` (LibreOffice převádí pevný text do PDF).

| Soubor | Obsah | Na čem je vidět |
|---|---|---|
| `demo-faktura.pdf` | faktura FV-2026-1001, splatnost 15. 10. 2026, 24 200,00 Kč | pravidlo zatřídění „Faktura“ a pravidla pro pole (číslo, splatnost, částka) |
| `demo-smlouva.pdf` | kupní smlouva KS-2026-0042 | zatřídění jako „Smlouva“ |
| `demo-faktura-dvasloupce.pdf` | faktura ve dvou sloupcích (dodavatel × odběratel) | čtení hodnoty do hranice sloupce, výskyt a rozsah štítku |
| `demo-objednavka.pdf` | objednávka OBJ-DEMO-0101 na základě rámcové smlouvy SML-DEMO-007 | propojení objednávky se smlouvou |
| `demo-ramcova-smlouva.pdf` | rámcová smlouva SML-DEMO-007 | cíl odkazů z objednávky a faktury |
| `demo-faktura-k-objednavce.pdf` | faktura FV-DEMO-0042 k objednávce OBJ-DEMO-0101 a smlouvě SML-DEMO-007 | Související doklady v detailu, sloupec v seznamu, hledání „smlouva k faktuře FV-DEMO-0042“ |
| `demo-dobropis.pdf` | opravný daňový doklad DB-DEMO-0044 k faktuře FV-DEMO-0042 | propojení dobropisu s fakturou |
| `demo-purchase-order.pdf`, `demo-invoice.pdf` | anglická objednávka PO-DEMO-0102 a faktura INV-DEMO-0043, která ji cituje | propojení anglických dokladů, hledání „order for invoice INV-DEMO-0043“ |

## Jak je vyzkoušet

1. V `.env` zapněte import: `INBOX_ENABLED=true` a `INBOX_PATH=/absolutni/cesta/k/prichozim`.
2. Zkopírujte PDF do adresáře příchozích, např. `cp examples/demo-files/*.pdf /absolutni/cesta/k/prichozim/`.
3. Běží-li fronta a plánovač, do minuty se soubory objeví v **Příchozí** s návrhem typu a hodnot
   (nebo v Administrace → Import klikněte na „Skenovat nyní“).

## Propojení dokladů

Šest souborů s čísly `…-DEMO-…` se po zatřídění samo propojí (faktura s objednávkou a smlouvou, objednávka se
smlouvou, dobropis s fakturou, anglická faktura s objednávkou). Předtím musí mít typy Faktura, Objednávka a Smlouva
nastavené **Propojení** (Administrace → Typy dokumentů → Použít doporučené propojení; ukázková data
`contexico:demo-seed` ho nastaví sama). Pozor: zatříděné doklady v archivu zůstanou — doklady se v Contexicu smazat
nedají. Soubory proto vkládejte jen do instance na zkoušení, ne do archivu se skutečnými doklady.
