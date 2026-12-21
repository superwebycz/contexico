#!/usr/bin/env bash
# Self-check run by the agent (and humans) before any task is marked DONE.
# Usage: scripts/quality-gate.sh   |   composer quality
set -u
cd "$(dirname "$0")/.."

fail=0
step() { printf '\n==> %s\n' "$1"; }
run() { "$@" || { echo "FAILED: $*"; fail=1; }; }

step "QG-1 php -l on all PHP files"
while IFS= read -r f; do php -l "$f" >/dev/null 2>&1 || { echo "Syntax error: $f"; fail=1; }; done < <(find app bootstrap config database routes tests tools -name '*.php')

step "QG-2 Pint (code style)"
run vendor/bin/pint --test

step "QG-3 PHPStan/Larastan level 8"
run vendor/bin/phpstan analyse --memory-limit=1G --no-progress

step "QG-4 Test suite + QG-8 line coverage >= 90 %"
out=$(php artisan test --coverage --min=90 2>&1); code=$?
echo "$out" | tail -8
[ $code -eq 0 ] || { echo "FAILED: php artisan test --coverage --min=90"; fail=1; }

step "QG-5 Test count must not drop below baseline"
count=$(echo "$out" | sed 's/\x1b\[[0-9;]*m//g' | grep -oE '[0-9]+ passed|"passed":[0-9]+' | grep -oE '[0-9]+' | head -1)
min=4217
echo "tests: ${count:-0}, baseline: $min"
[ "${count:-0}" -ge "$min" ] || { echo "FAILED: fewer tests than baseline"; fail=1; }
skipped=$(echo "$out" | sed 's/\x1b\[[0-9;]*m//g' | grep -oE '[0-9]+ skipped|"skipped":[0-9]+' | grep -oE '[0-9]+' | head -1)
echo "skipped tests: ${skipped:-0} (group extraction-binaries needs poppler-utils and tesseract with ces+eng)"
if [ "${CONTEXICO_REQUIRE_BINARIES:-0}" = "1" ] && [ "${skipped:-0}" -gt 0 ]; then echo "FAILED: skipped tests with CONTEXICO_REQUIRE_BINARIES=1"; fail=1; fi

step "QG-6 Composer audit (known vulnerabilities)"
run composer audit --no-interaction

step "QG-7 Secrets are not tracked"
if [ -d .git ] && git ls-files --error-unmatch .env >/dev/null 2>&1; then echo "FAILED: .env is tracked"; fail=1; else echo "ok"; fi

step "QG-9 Module modules/ai-suggest: its own quality (lint, Pint, PHPStan 8, tests with coverage >= 90 %, audit)"
if [ ! -f modules/ai-suggest/vendor/autoload.php ]; then
    echo "FAILED: run composer install in modules/ai-suggest first"; fail=1
else
    (cd modules/ai-suggest && composer=${COMPOSER_BINARY:-composer}; command -v "$composer" >/dev/null 2>&1 || composer="$HOME/.local/bin/composer"; "$composer" quality --no-interaction) || { echo "FAILED: modules/ai-suggest quality"; fail=1; }
fi

step "QG-10 Module modules/reports: its own quality (lint, Pint, PHPStan 8, tests with coverage >= 90 %, audit)"
if [ ! -f modules/reports/vendor/autoload.php ]; then
    echo "FAILED: run composer install in modules/reports first"; fail=1
else
    (cd modules/reports && composer=${COMPOSER_BINARY:-composer}; command -v "$composer" >/dev/null 2>&1 || composer="$HOME/.local/bin/composer"; "$composer" quality --no-interaction) || { echo "FAILED: modules/reports quality"; fail=1; }
fi

echo
if [ $fail -eq 0 ]; then echo "QUALITY GATE: PASS"; else echo "QUALITY GATE: FAIL"; fi
exit $fail
