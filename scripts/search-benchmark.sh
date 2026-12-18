#!/usr/bin/env bash
# Seeds the synthetic dataset (10 000 documents, 30 000 attachments) into the TEST database and measures
# indexing (bulk insert with FULLTEXT maintenance) and search. Never run against production data.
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

php artisan migrate:fresh --force >/dev/null
start=$(date +%s.%N)
php artisan db:seed --class='Database\Seeders\SearchBenchmarkSeeder' --force >/dev/null
end=$(date +%s.%N)
printf 'Indexing: seeded and indexed 10000 documents / 30000 attachment texts in %.1f s\n' "$(echo "$end - $start" | bc)"
php scripts/search-benchmark.php
