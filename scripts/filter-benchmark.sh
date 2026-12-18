#!/usr/bin/env bash
# Milestone 23: seeds the synthetic dataset (20 000 documents, 8 000 invoices in three versions of the type, 400 business
# partners, 5 000 approval steps) into the TEST database and measures the filters of the Dokumenty list for the
# administrator, R1 and R2: through the API of the core (parts A5 and M), or with --sql (part 0 of the brief) the
# planned statements built with the query builder, with EXPLAIN; with --assistant the filter assistant through a copy of
# the AI module with the fake provider (part M, the risk "Souběh asistenta"). Never run against production data.
set -euo pipefail
export LC_NUMERIC=C
cd "$(dirname "$0")/.."
export DB_DATABASE="${BENCH_DB_DATABASE:-contexico_test}" APP_ENV=testing
case "$DB_DATABASE" in *test*) ;; *) echo "Refusing to run on $DB_DATABASE"; exit 1 ;; esac
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
export APP_CONFIG_CACHE="$work/no-config-cache.php"
effective=$(php -r 'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo Illuminate\Support\Facades\DB::connection()->getDatabaseName(), " ", $app->environment();')
case "$effective" in *test*" testing") ;; *) echo "Refusing to run: the application would use $effective"; exit 1 ;; esac
export MODULES_ENABLED=true MODULES_PATH="$work/modules" MODULES_ALLOW_PRIVATE_NETWORK=true

php artisan migrate:fresh --force >/dev/null
start=$(date +%s.%N)
php artisan db:seed --class='Database\Seeders\FilterBenchmarkSeeder' --force >/dev/null
end=$(date +%s.%N)
printf 'Seeding: 20000 documents, 8000 invoices, 400 business partners, 5000 approval steps in %.1f s\n' "$(echo "$end - $start" | bc)"
php scripts/filter-benchmark.php "$work" "$@"
