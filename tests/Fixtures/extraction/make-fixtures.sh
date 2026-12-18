#!/usr/bin/env bash
# Regenerates the extraction fixtures. Requires soffice (LibreOffice), ImageMagick, ghostscript and python3.
# Usage: bash tests/Fixtures/extraction/make-fixtures.sh
set -euo pipefail
cd "$(dirname "$0")"
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

printf 'Smlouva o dílo číslo 2026/77.\nKontrolní slovo: borůvkovník.\nPříliš žluťoučký kůň úpěl ďábelské ódy.\n' > "$work/text.txt"
soffice --headless --convert-to pdf --outdir "$work" "$work/text.txt" >/dev/null
cp "$work/text.pdf" text.pdf

convert -size 1400x400 xc:white -font DejaVu-Sans -pointsize 56 -fill black \
    -annotate +40+120 'Kontrolní slovo:' -annotate +40+240 'šafránovník a žluťoučký kůň' scan.png
convert -density 150 scan.png -units PixelsPerInch scan.pdf

gs -q -sDEVICE=pdfwrite -o blank.pdf -c showpage
gs -q -sDEVICE=pdfwrite -sOwnerPassword=owner -sUserPassword=secret -o encrypted.pdf text.pdf
printf '%%PDF-1.4\n1 0 obj << /Type /Catalog >> broken\n%%%%EOF\n' > corrupt.pdf

python3 - <<'EOF'
import struct, zlib
def chunk(kind, data):
    return struct.pack('>I', len(data)) + kind + data + struct.pack('>I', zlib.crc32(kind + data) & 0xffffffff)
header = struct.pack('>IIBBBBB', 30000, 30000, 8, 0, 0, 0, 0)
open('huge.png', 'wb').write(b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', header) + chunk(b'IDAT', zlib.compress(b'\x00' * 64)) + chunk(b'IEND', b''))
EOF

printf 'Faktura – daňový doklad\nDodavatel: Kontrolní dodavatel s.r.o.\nČíslo faktury: FV-2026-0042\nVariabilní symbol: 20260042\nDatum splatnosti: 15. 10. 2026\nCelkem k úhradě: 12 345,50 Kč\nKontrolní slovo: klasifikovník\n' > "$work/klasifikace-faktura.txt"
soffice --headless --convert-to pdf --outdir "$work" "$work/klasifikace-faktura.txt" >/dev/null
cp "$work/klasifikace-faktura.pdf" ../files/klasifikace-faktura.pdf

printf 'Faktura – daňový doklad č. FV-2026-0907\nDodavatel:                              Odběratel:\nKancelář Plus Brno a.s.                 Testovací odběratel s.r.o.\nIČO: 12345678                           IČO: 87654321\nČíslo faktury: FV-2026-0907             Datum splatnosti: 15. 10. 2026\nCelkem                                  1 000,00 Kč\nCelkem k úhradě                         12 345,50 Kč\nKontrolní slovo: dvousloupcovník\n' > "$work/klasifikace-faktura-dvasloupce.txt"
soffice --headless --convert-to pdf --outdir "$work" "$work/klasifikace-faktura-dvasloupce.txt" >/dev/null
cp "$work/klasifikace-faktura-dvasloupce.pdf" ../files/klasifikace-faktura-dvasloupce.pdf

printf 'Kupní smlouva č. KS-2026-0300\nDodavatel: Kancelář Plus Brno a.s.\nIČO: 12345678\nOdběratel: Testovací odběratel s.r.o.\nIČO: 87654321\nKontrolní slovo: dvoustranník\n' > "$work/klasifikace-smlouva-dve-strany.txt"
soffice --headless --convert-to pdf --outdir "$work" "$work/klasifikace-smlouva-dve-strany.txt" >/dev/null
cp "$work/klasifikace-smlouva-dve-strany.pdf" ../files/klasifikace-smlouva-dve-strany.pdf

cp text.pdf ../files/search-text.pdf
cp scan.png ../files/search-scan.png
cp corrupt.pdf ../files/search-corrupt.pdf
echo "Fixtures regenerated."
