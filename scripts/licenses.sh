#!/usr/bin/env bash
# Third-party license overview (milestone 10, part A). Offline: reads the installed Composer packages
# (composer licenses) and package-lock.json. Writes THIRD-PARTY-LICENSES.md and refreshes the generated part of
# docs/licenses.md. It gives no legal assessment.
#
# Usage: bash scripts/licenses.sh
set -euo pipefail
cd "$(dirname "$0")/.."
composer=${COMPOSER_BIN:-composer}
command -v "$composer" >/dev/null 2>&1 || composer="$HOME/.local/bin/composer"

all=$(mktemp) && prod=$(mktemp)
trap 'rm -f "$all" "$prod"' EXIT
"$composer" licenses --format=json >"$all" 2>/dev/null
"$composer" licenses --no-dev --format=json >"$prod" 2>/dev/null

python3 - "$all" "$prod" <<'PY'
import json, re, sys

PERMISSIVE = {"MIT", "BSD-2-Clause", "BSD-3-Clause", "0BSD", "Apache-2.0", "ISC"}

def permissive(expression):
    # "A OR B": one permissive option is enough; "A AND B" (or a list from Composer = choice) the same rule.
    options = [o.strip("() ") for o in re.split(r"\s+OR\s+", expression)]
    return any(all(part.strip("() ") in PERMISSIVE for part in re.split(r"\s+AND\s+", o)) for o in options)

composer_all = json.load(open(sys.argv[1]))["dependencies"]
composer_prod = set(json.load(open(sys.argv[2]))["dependencies"])
rows = []
for name, info in sorted(composer_all.items()):
    licenses = info.get("license") or ["unknown"]
    rows.append(("Composer", name, info.get("version", ""), " OR ".join(licenses), "runtime" if name in composer_prod else "development"))

lock = json.load(open("package-lock.json"))
for path, info in sorted(lock.get("packages", {}).items()):
    if not path:
        continue
    name = path.split("node_modules/")[-1]
    rows.append(("npm", name, info.get("version", ""), str(info.get("license") or "unknown"), "development" if info.get("dev") else "runtime"))

# Files shipped in the repository without a package manager (origin and licence recorded by hand).
BUNDLED = [("přibaleno", "Material Icons (Google) — public/icons/material.svg, error.svg", "font 2016-02-08 + link, link_off, refresh, translate, corporate_fare, filter_list, auto_awesome, bookmark_add, slideshow (woff2)", "Apache-2.0", "runtime")]
rows += BUNDLED

def table(items):
    out = ["| Ekosystém | Balíček | Verze | Licence | Použití |", "|---|---|---|---|---|"]
    out += [f"| {e} | `{n}` | {v} | {l} | {u} |" for e, n, v, l, u in items]
    return "\n".join(out)

other = [r for r in rows if not permissive(r[3])]
with open("THIRD-PARTY-LICENSES.md", "w") as f:
    f.write("# Licence závislostí třetích stran\n\n")
    f.write("Vygenerováno skriptem `scripts/licenses.sh` z nainstalovaných balíčků Composeru a `package-lock.json` "
            "(obnovuje se při vydání). Seznam je informativní a neobsahuje právní hodnocení; podklad k volbě licence je "
            "v `docs/licenses.md`.\n\n")
    f.write(f"Celkem {len(rows)} balíčků; *runtime* = součást běžící aplikace, *development* = jen vývoj a testy.\n\n")
    f.write(table(rows) + "\n")

generated = (f"Stav podle `scripts/licenses.sh`: {len(rows)} balíčků, z toho **{len(other)}** s licencí jinou než "
             "MIT / BSD / Apache-2.0 / ISC (k posouzení uživatelem):\n\n" + (table(other) if other else "žádné") + "\n")
doc = open("docs/licenses.md").read()
start, end = "<!-- licenses:start -->", "<!-- licenses:end -->"
before, rest = doc.split(start, 1)
_, after = rest.split(end, 1)
open("docs/licenses.md", "w").write(before + start + "\n" + generated + end + after)
print(f"{len(rows)} packages, {len(other)} with a license other than MIT/BSD/Apache-2.0/ISC")
PY
