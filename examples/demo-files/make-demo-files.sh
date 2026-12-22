#!/usr/bin/env bash
# Regenerates the demo files. Requires soffice (LibreOffice). All names, numbers and companies are fictitious;
# company IDs deliberately fail the Czech IČO check digit, so they cannot belong to a real company.
# Usage: bash examples/demo-files/make-demo-files.sh
set -euo pipefail
cd "$(dirname "$0")"
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

printf 'Faktura – daňový doklad\nDodavatel: Ukázková dodávka s.r.o., IČO: 12345678\nOdběratel: Demo odběratel a.s., IČO: 87654321\nČíslo faktury: FV-2026-1001\nVariabilní symbol: 20261001\nDatum vystavení: 1. 10. 2026\nDatum splatnosti: 15. 10. 2026\nCelkem k úhradě: 24 200,00 Kč\n' > "$work/demo-faktura.txt"
printf 'Kupní smlouva č. KS-2026-0042\nProdávající: Ukázková dodávka s.r.o., IČO: 12345678\nKupující: Demo odběratel a.s., IČO: 87654321\nPředmět: dodávka kancelářského nábytku\nKupní cena: 150 000,00 Kč\nDatum podpisu: 2. 10. 2026\nPlatnost do: 31. 12. 2027\n' > "$work/demo-smlouva.txt"
printf 'Faktura – daňový doklad č. FV-2026-1002\nDodavatel:                              Odběratel:\nUkázková dodávka s.r.o.                 Demo odběratel a.s.\nIČO: 12345678                           IČO: 87654321\nČíslo faktury: FV-2026-1002             Datum splatnosti: 30. 10. 2026\nCelkem                                  1 000,00 Kč\nCelkem k úhradě                         12 100,00 Kč\n' > "$work/demo-faktura-dvasloupce.txt"

printf 'Objednávka č. OBJ-DEMO-0101\nDodavatel: Ukázková dodávka s.r.o., IČO: 12345678\nOdběratel: Demo odběratel a.s., IČO: 87654321\nNa základě rámcové smlouvy č. SML-DEMO-007 u Vás objednáváme:\n20 ks kancelářská židle\nDatum objednávky: 1. 10. 2026\nCelkem: 60 500,00 Kč\n' > "$work/demo-objednavka.txt"
printf 'Rámcová smlouva č. SML-DEMO-007\nProdávající: Ukázková dodávka s.r.o., IČO: 12345678\nKupující: Demo odběratel a.s., IČO: 87654321\nPředmět: průběžné dodávky kancelářského nábytku\nDatum podpisu: 1. 9. 2026\nPlatnost do: 31. 12. 2027\n' > "$work/demo-ramcova-smlouva.txt"
printf 'Faktura – daňový doklad\nDodavatel: Ukázková dodávka s.r.o., IČO: 12345678\nOdběratel: Demo odběratel a.s., IČO: 87654321\nČíslo faktury: FV-DEMO-0042\nČíslo objednávky: OBJ-DEMO-0101\nDle smlouvy č. SML-DEMO-007\nDatum splatnosti: 20. 10. 2026\nCelkem k úhradě: 60 500,00 Kč\n' > "$work/demo-faktura-k-objednavce.txt"
printf 'Opravný daňový doklad č. DB-DEMO-0044\nDodavatel: Ukázková dodávka s.r.o., IČO: 12345678\nOpravný daňový doklad k dokladu č. FV-DEMO-0042\nDůvod opravy: vrácení 2 ks židle\nCelkem: -6 050,00 Kč\n' > "$work/demo-dobropis.txt"
printf 'PURCHASE ORDER\nPO Number: PO-DEMO-0102\nVendor: Demo Supplies Ltd.\nShip to: Demo Customer Inc.\nOrder date: 2026-10-02\nItems: 5 standing desks\nTotal: 2 400.00 EUR\n' > "$work/demo-purchase-order.txt"
printf 'INVOICE\nInvoice No.: INV-DEMO-0043\nVendor: Demo Supplies Ltd.\nYour PO number: PO-DEMO-0102\nInvoice date: 2026-10-09\nTotal due: 2 400.00 EUR\n' > "$work/demo-invoice.txt"

for name in demo-faktura demo-smlouva demo-faktura-dvasloupce demo-objednavka demo-ramcova-smlouva demo-faktura-k-objednavce demo-dobropis demo-purchase-order demo-invoice; do
    soffice --headless --convert-to pdf --outdir "$work" "$work/$name.txt" >/dev/null
    cp "$work/$name.pdf" "$name.pdf"
done

mkdir -p "$work/en" en
printf 'Invoice\nSupplier: Demo Supplies Ltd., Company ID: 12345678\nCustomer: Demo Customer Inc., Company ID: 87654321\nInvoice No.: INV-2026-1001\nPayment reference: 20261001\nInvoice date: 1 October 2026\nDue date: 15 October 2026\nTotal due: EUR 24,200.00\n' > "$work/en/demo-invoice.txt"
printf 'Purchase Contract No. CT-2026-0042\nSeller: Demo Supplies Ltd., Company ID: 12345678\nBuyer: Demo Customer Inc., Company ID: 87654321\nSubject: supply of office furniture\nPurchase price: EUR 150,000.00\nDate of signature: 2 October 2026\nValid until: 31 December 2027\n' > "$work/en/demo-contract.txt"
printf 'Invoice No. INV-2026-1002\nSupplier:                               Customer:\nDemo Supplies Ltd.                      Demo Customer Inc.\nCompany ID: 12345678                    Company ID: 87654321\nInvoice No.: INV-2026-1002              Due date: 30 October 2026\nTotal                                   EUR 1,000.00\nTotal due                               EUR 12,100.00\n' > "$work/en/demo-invoice-two-columns.txt"
printf 'Purchase Order No. PO-DEMO-0101\nSupplier: Demo Supplies Ltd., Company ID: 12345678\nCustomer: Demo Customer Inc., Company ID: 87654321\nUnder the framework agreement No. AGR-DEMO-007 we order:\n20 office chairs\nOrder date: 1 October 2026\nTotal: EUR 60,500.00\n' > "$work/en/demo-purchase-order.txt"
printf 'Framework Agreement No. AGR-DEMO-007\nSeller: Demo Supplies Ltd., Company ID: 12345678\nBuyer: Demo Customer Inc., Company ID: 87654321\nSubject: ongoing supplies of office furniture\nDate of signature: 1 September 2026\nValid until: 31 December 2027\n' > "$work/en/demo-framework-agreement.txt"
printf 'Invoice\nSupplier: Demo Supplies Ltd., Company ID: 12345678\nCustomer: Demo Customer Inc., Company ID: 87654321\nInvoice No.: INV-DEMO-0042\nYour PO number: PO-DEMO-0101\nUnder agreement No. AGR-DEMO-007\nDue date: 20 October 2026\nTotal due: EUR 60,500.00\n' > "$work/en/demo-invoice-for-order.txt"
printf 'Credit Note No. CN-DEMO-0044\nSupplier: Demo Supplies Ltd., Company ID: 12345678\nCredit note for invoice INV-DEMO-0042\nReason: return of 2 office chairs\nTotal: EUR -6,050.00\n' > "$work/en/demo-credit-note.txt"

for name in demo-invoice demo-contract demo-invoice-two-columns demo-purchase-order demo-framework-agreement demo-invoice-for-order demo-credit-note; do
    soffice --headless --convert-to pdf --outdir "$work/en" "$work/en/$name.txt" >/dev/null
    cp "$work/en/$name.pdf" "en/$name.pdf"
done
