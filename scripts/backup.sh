#!/usr/bin/env bash
# Full backup of the project: the database (mariadb-dump) and one archive of the complete project folder
# (every file including .git, .env, vendor/, node_modules/ and the stored documents). Every backup is
# self-contained; restoring needs nothing else. Target: $BACKUP_DIR (default ~/Zalohy/Contexico)/
# YYYY-MM-DD_HHMMSS/{db-<name>.sql.gz,Contexico.com.tar.gz,SHA256SUMS}.
# Usage: bash scripts/backup.sh
set -euo pipefail
cd "$(dirname "$0")/.."
folder=$(basename "$(pwd)")

env_value() { grep -E "^$1=" .env | tail -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//'; }

root="${BACKUP_DIR:-$HOME/Zalohy/Contexico}"
target="$root/$(date +%Y-%m-%d_%H%M%S)"
mkdir -p "$target"
trap 'echo "BACKUP FAILED: $target is incomplete" >&2' ERR

db=$(env_value DB_DATABASE)
cnf=$(mktemp)
trap 'rm -f "$cnf"' EXIT
chmod 600 "$cnf"
printf '[client]\nuser=%s\npassword=%s\nhost=%s\nport=%s\n' "$(env_value DB_USERNAME)" "$(env_value DB_PASSWORD)" "$(env_value DB_HOST)" "$(env_value DB_PORT)" > "$cnf"

mariadb-dump --defaults-extra-file="$cnf" --single-transaction --routines --triggers --default-character-set=utf8mb4 "$db" | gzip > "$target/db-$db.sql.gz"
gzip -t "$target/db-$db.sql.gz"
zcat "$target/db-$db.sql.gz" | grep -c "CREATE TABLE \`documents\`" > /dev/null

tar czf "$target/$folder.tar.gz" --warning=no-file-changed -C .. "$folder" || [ $? -eq 1 ]

expected=$(find . -type f | wc -l)
archived=$(tar tzf "$target/$folder.tar.gz" | grep -vc '/$')
if [ "$archived" -lt $((expected - 5)) ]; then
    echo "BACKUP FAILED: the archive has $archived files, the folder $expected" >&2
    exit 1
fi
(cd "$target" && sha256sum ./*.gz > SHA256SUMS)

echo "Backup: $target"
echo "  database: $(du -h "$target/db-$db.sql.gz" | cut -f1)"
echo "  files:    $(du -h "$target/$folder.tar.gz" | cut -f1) archive, $archived of $expected files"
