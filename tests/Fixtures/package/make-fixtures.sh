#!/usr/bin/env bash
# Regenerates the Office text fixtures (milestone 27) from the hand-written flat ODF sources in this directory.
# Requires LibreOffice 26.8 (soffice and its python3 UNO bridge) and PHP with the zip extension (composer install).
# Usage: bash tests/Fixtures/package/make-fixtures.sh [output directory, default ../files]
set -euo pipefail
cd "$(dirname "$0")"
out=$(realpath "${1:-../files}")
root=$(realpath ../../..)
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
profile="-env:UserInstallation=file://$work/profile"

convert() {
    soffice "$profile" --headless --convert-to "$2" --outdir "$work" "$1" >/dev/null
    mv "$work/${1%.*}.${2%%:*}" "$out/$3"
}
convert package-text.fodt 'docx:MS Word 2007 XML' package-text.docx
convert package-text.fodt 'odt:writer8' package-text.odt
convert package-sheet.fods 'xlsx:Calc MS Excel 2007 XML' package-sheet.xlsx
convert package-sheet.fods 'ods:calc8' package-sheet.ods
convert package-empty.fodt 'docx:MS Word 2007 XML' package-empty.docx
convert sample.fodt 'docx:MS Word 2007 XML' sample.docx
convert sample.fods 'xlsx:Calc MS Excel 2007 XML' sample.xlsx

# Impress marks a loaded presentation modified and --convert-to then overwrites the modification date and author;
# the presentations and the password-protected files are therefore stored through UNO as unmodified documents.
python3 - "$work" "$out" "contexico-fixtures-$$" <<'EOF'
import os, subprocess, sys, time
import uno
from com.sun.star.beans import PropertyValue

work, out, pipe = sys.argv[1], sys.argv[2], sys.argv[3]
JOBS = [
    ("package-slides.fodp", "package-slides.pptx", "Impress MS PowerPoint 2007 XML", None),
    ("package-slides.fodp", "package-slides.odp", "impress8", None),
    ("sample.fodt", "package-protected.docx", "MS Word 2007 XML", "fixture"),
    ("sample.fods", "package-protected.xlsx", "Calc MS Excel 2007 XML", "fixture"),
    ("sample.fodt", "package-protected.odt", "writer8", "fixture"),
    ("sample.fods", "package-protected.ods", "calc8", "fixture"),
]


def prop(name, value):
    p = PropertyValue()
    p.Name, p.Value = name, value
    return p


office = subprocess.Popen(["soffice", "-env:UserInstallation=file://" + work + "/profile", "--headless", "--invisible",
                           "--nologo", "--norestore", "--accept=pipe,name=" + pipe + ";urp;"])
local = uno.getComponentContext()
resolver = local.ServiceManager.createInstanceWithContext("com.sun.star.bridge.UnoUrlResolver", local)
context = None
for _ in range(120):
    try:
        context = resolver.resolve("uno:pipe,name=" + pipe + ";urp;StarOffice.ComponentContext")
        break
    except Exception:
        time.sleep(0.5)
if context is None:
    office.kill()
    sys.exit("LibreOffice did not accept the UNO connection")
desktop = context.ServiceManager.createInstanceWithContext("com.sun.star.frame.Desktop", context)
try:
    for source, target, filter_name, password in JOBS:
        document = desktop.loadComponentFromURL(uno.systemPathToFileUrl(os.path.abspath(source)), "_blank", 0, (prop("Hidden", True),))
        document.setModified(False)
        arguments = [prop("FilterName", filter_name), prop("Overwrite", True)]
        if password:
            arguments.append(prop("Password", password))
        document.storeToURL(uno.systemPathToFileUrl(os.path.join(out, target)), tuple(arguments))
        document.close(True)
finally:
    try:
        desktop.terminate()
    except Exception:
        pass
    office.wait(timeout=60)
EOF

php -- "$root" "$out" <<'EOF'
<?php
require $argv[1].'/vendor/autoload.php';

$builder = new class
{
    use Tests\Concerns\BuildsPackages;

    /** Saves the two packages finfo does not recognise into the directory. */
    public function save(string $directory): void
    {
        copy($this->macLayoutPackage('Rozložení Wordu pro Mac orchardine'), $directory.'/package-mac-layout.docx');
        copy($this->odfPackage('ods', 18, true, 'Tabulka s mimetype vzadu ferulovka'), $directory.'/package-mimetype-late.ods');
        $this->removeBuiltPackages();
    }
};
$builder->save($argv[2]);
EOF
echo "Fixtures regenerated."
