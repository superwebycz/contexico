#!/usr/bin/env bash
# Installs the versioned hooks from scripts/ into .git/hooks (run once after cloning).
set -e
cd "$(dirname "$0")/.."
install -m 0755 scripts/pre-commit .git/hooks/pre-commit
echo "Installed .git/hooks/pre-commit (quality gate before every commit)."
