#!/usr/bin/env bash
# Clean-installation check (milestone 10, part D): install Contexico into a throw-away database, add the demo data,
# start the web server, queue and scheduler, and run a Playwright smoke test against it. The temporary database,
# directories and .env.installcheck are removed even when something fails. Existing databases (contexico,
# contexico_test, …) are never touched: the database name always starts with contexico_installcheck_.
#
# The database user from .env needs the right to create such databases, once, as the MariaDB administrator:
#   GRANT ALL PRIVILEGES ON `contexico\_installcheck\_%`.* TO '<DB_USERNAME>'@'localhost';
#
# Usage: composer install-check   (or bash scripts/install-check.sh)
set -uo pipefail
cd "$(dirname "$0")/.."
root=$(pwd)

env_value() { grep -E "^\s*$1\s*=" .env 2>/dev/null | tail -1 | cut -d= -f2- | tr -d "\"' "; }
say() { printf '%s\n' "$*"; }

# Artifacts of every run (output, server/queue/scheduler logs, Playwright report, traces, screenshots) stay in
# storage/e2e/runs/install-check/<time>/; only the newest 5 runs are kept.
runs=storage/e2e/runs/install-check
run_dir="$runs/$(date +%Y-%m-%d_%H%M%S)"
mkdir -p "$run_dir"
ls -1d "$runs"/*/ | sort | head -n -5 | xargs -r rm -rf
exec > >(tee -a "$run_dir/install-check.log") 2>&1
say "Artifacts: $run_dir"

suffix="$(date +%Y%m%d%H%M%S)_$RANDOM"
database="contexico_installcheck_$suffix"
case "$database" in contexico_installcheck_[0-9]*) ;; *) say "refusing database name $database"; exit 2 ;; esac
work=$(mktemp -d)
envfile="$root/.env.installcheck"
pids=()
port=$(php -r '$s = stream_socket_server("tcp://127.0.0.1:0"); echo explode(":", stream_socket_get_name($s, false))[1];')
url="http://127.0.0.1:$port"

db() { # runs one statement with the credentials of .env, without selecting a database
    DB_SQL="$1" php -r '
        try {
            $pdo = new PDO("mysql:host=".getenv("H").";port=".getenv("P"), getenv("U"), getenv("W"), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $pdo->exec(getenv("DB_SQL"));
        } catch (PDOException $e) {
            fwrite(STDERR, strtok($e->getMessage(), "\n"));
            exit(1);
        }'
}
export H="$(env_value DB_HOST)" P="$(env_value DB_PORT)" U="$(env_value DB_USERNAME)" W="$(env_value DB_PASSWORD)"
H=${H:-127.0.0.1}; P=${P:-3306}

cleanup() {
    for pid in "${pids[@]}"; do kill "$pid" 2>/dev/null; done
    sleep 1
    for pid in "${pids[@]}"; do kill -9 "$pid" 2>/dev/null; done
    cp "$work"/*.log "$run_dir"/ 2>/dev/null
    db "DROP DATABASE IF EXISTS \`$database\`" 2>/dev/null && say "removed temporary database $database"
    rm -rf "$work" "$envfile"
}
trap cleanup EXIT

say "==> IC-1 temporary database $database"
if ! err=$(db "CREATE DATABASE \`$database\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" 2>&1); then
    say "FAILED: cannot create a temporary database: $err"
    say "Run once as the MariaDB administrator (e.g. sudo mariadb):"
    say "  GRANT ALL PRIVILEGES ON \`contexico\\_installcheck\\_%\`.* TO '$U'@'localhost';"
    exit 1
fi

mkdir -p "$work/documents" "$work/inbox" "$work/modules"
cat >"$envfile" <<EOF
APP_NAME=Contexico
APP_ENV=installcheck
APP_KEY=
APP_DEBUG=false
APP_URL=$url
APP_LOCALE=cs
DB_CONNECTION=mariadb
DB_HOST=$H
DB_PORT=$P
DB_DATABASE=$database
DB_USERNAME=$U
DB_PASSWORD=$W
SESSION_DRIVER=database
CACHE_STORE=database
QUEUE_CONNECTION=database
LOG_CHANNEL=stderr
DOCUMENTS_STORAGE_ROOT=$work/documents
INBOX_ENABLED=true
INBOX_PATH=$work/inbox
INBOX_PROCESSED_PATH=
INBOX_REJECTED_PATH=
INBOX_SETTLE_SECONDS=0
MODULES_ENABLED=true
MODULES_PATH=$work/modules
EOF
export APP_ENV=installcheck

say "==> IC-2 contexico:install and contexico:demo-seed"
password="Instalace-$RANDOM-2026"
printf '%s\n' "$password" >"$work/password"
php artisan contexico:install --no-interaction --name="Správce kontroly" --email=install-check@example.test --password-file="$work/password" || { say "FAILED: contexico:install"; exit 1; }
grep -qE '^APP_KEY=base64:' "$envfile" || { say "FAILED: APP_KEY was not created"; exit 1; }
php artisan contexico:demo-seed || { say "FAILED: contexico:demo-seed"; exit 1; }

say "==> IC-3 web server, queue and scheduler on $url"
php artisan serve --host=127.0.0.1 --port="$port" >"$work/serve.log" 2>&1 & pids+=($!)
php artisan queue:work --queue=default,extraction --sleep=1 --tries=3 >"$work/queue.log" 2>&1 & pids+=($!)
php artisan schedule:work >"$work/schedule.log" 2>&1 & pids+=($!)
for _ in $(seq 1 60); do curl -sf -o /dev/null "$url/api/health" && break; sleep 1; done
curl -sf -o /dev/null "$url/api/health" || { say "FAILED: the web server did not start"; tail -20 "$work/serve.log"; exit 1; }

say "==> IC-4 Playwright smoke test"
INSTALL_CHECK_URL="$url" INSTALL_CHECK_EMAIL=install-check@example.test INSTALL_CHECK_PASSWORD="$password" INSTALL_CHECK_INBOX="$work/inbox" \
    INSTALL_CHECK_OUTPUT_DIR="$run_dir/results" INSTALL_CHECK_JSON_REPORT="$run_dir/report.json" \
    PLAYWRIGHT_BROWSERS_PATH=0 npx playwright test -c playwright.installcheck.config.ts
code=$?
if [ "$code" -ne 0 ]; then
    say "FAILED: smoke test (logs: serve, queue, scheduler follow)"
    for log in serve queue schedule; do say "--- $log"; tail -n 25 "$work/$log.log"; done
    say "--- inbox directory"; ls -la "$work/inbox"
    say "--- incoming items"; php artisan tinker --execute 'echo json_encode(DB::table("inbox_items")->get(["original_name", "status", "error_code"]));'
    say "INSTALL CHECK: FAIL"
    exit 1
fi
say "INSTALL CHECK: PASS"
