#!/usr/bin/env bash
# Automated user tests run at the end of every milestone (after composer quality):
# headless Playwright e2e on contexico_test, then all scenarios in a visible browser window against the dev instance.
# Usage: scripts/user-tests.sh   |   composer user-tests
# Env: SCENARIO_HEADLESS=1 hides the window, SCENARIO_SLOWMO (default from .env.scenarios), USER_TESTS_RERUN_WAIT (default 65 s).
set -u
cd "$(dirname "$0")/.."

wait_s="${USER_TESTS_RERUN_WAIT:-65}"
# Browsers live in the project (node_modules), the user cache (~/.cache/ms-playwright) has been wiped twice.
export PLAYWRIGHT_BROWSERS_PATH="${PLAYWRIGHT_BROWSERS_PATH:-0}"
npx playwright install chromium >/dev/null 2>&1 || { echo "FAILED: npx playwright install chromium"; exit 1; }
[ -f node_modules/imapkit/package.json ] || { echo "FAILED: the test mail server of the e2e tests and scenarios (imapkit, devDependency) is not installed; run npm ci"; exit 1; }
fail=0
log=$(mktemp)
# The scenarios save the language of the SCENARIO_EMAIL account and the default language of the instance before the run
# and put them back in their global teardown (scripts/scenario-locale.php, milestone 21 D1). The trap restores them again
# also after Ctrl+C or SIGTERM (end of a time window, power-off); without a saved state the restore does nothing.
restore_locale() {
    local status=$? out
    if out=$(php scripts/scenario-locale.php restore 2>&1); then
        printf '%s\n' "$out" | sed 's/^/[scenario-locale] /' | tee -a "${progress:-/dev/null}"
    else
        printf '%s\n' "$out" "FAILED: the language of the scenario account or the default language was not restored; run php scripts/scenario-locale.php restore by hand" | sed 's/^/[scenario-locale] /' | tee -a "${progress:-/dev/null}"
        [ "$status" -eq 0 ] && { printf 'USER TESTS: FAIL\n' | tee -a "${progress:-/dev/null}"; status=1; }
    fi
    return "$status"
}
trap 'restore_locale; code=$?; rm -f "$log"; exit $code' EXIT
# Artifacts of every run (reports, traces, screenshots, videos, log) stay in storage/e2e/runs/user-tests/<time>/;
# only the newest 5 runs are kept.
runs=storage/e2e/runs/user-tests
run_dir="$runs/$(date +%Y-%m-%d_%H%M%S)"
mkdir -p "$run_dir"
ls -1d "$runs"/*/ | sort | head -n -5 | xargs -r rm -rf
# Live progress for watching from another terminal: tail -f storage/e2e/user-tests.log (points to the current run)
progress="$run_dir/user-tests.log"
: >"$progress"
ln -sfn "runs/user-tests/$(basename "$run_dir")/user-tests.log" storage/e2e/user-tests.log
started=$SECONDS
say() { printf '%s\n' "$1" | tee -a "$progress"; }
step() { say ""; say "==> $1"; }
elapsed() { printf '%02d:%02d' $(((SECONDS - started) / 60)) $(((SECONDS - started) % 60)); }
# Runs playwright, keeps the full log in $log and prints live progress "[done/total] elapsed ✓ test".
pw() {
    local total n=0 failed=0 line
    total=$(npx playwright test --list "$@" 2>/dev/null | grep -oE 'Total: [0-9]+' | grep -oE '[0-9]+')
    say "$(elapsed) running ${total:-?} tests"
    npx playwright test "$@" 2>&1 | sed -u 's/\x1b\[[0-9;]*m//g' | tee "$log" | while IFS= read -r line; do
        if [[ $line =~ ^[[:space:]]+(✓|✘|-)[[:space:]]+[0-9]+[[:space:]] ]]; then
            n=$((n + 1))
            [[ ${BASH_REMATCH[1]} == ✘ ]] && failed=$((failed + 1))
            say "[$n/${total:-?}] $(elapsed) failed:$failed $(echo "$line" | sed -E 's/^\s+//; s/\[chromium\] › //' | cut -c1-170)"
        elif [[ $line =~ ^[[:space:]]+[0-9]+[[:space:]](passed|failed|flaky|skipped) ]] || [[ $line =~ ^[[:space:]]+Error: ]]; then
            say "$(echo "$line" | cut -c1-200)"
        elif [[ $line == *'[scenario-locale] '* ]]; then
            say "$line"
        fi
    done
    return "${PIPESTATUS[0]}"
}

env_value() { grep -E "^\s*$2\s*=" "$1" 2>/dev/null | tail -1 | cut -d= -f2- | tr -d "\"' "; }
# Milestone 28: the dev queue is one worker for light jobs and workers for attachments, both started by the services
# supervisor (contexico:services, StartupServices::overview). Prints why the scenarios cannot rely on them, nothing when
# they can: the supervisor does not run, it runs an older generation that keeps the queue commands from before 0.28,
# the queue service is off, or the worker for light jobs or every worker for attachments is missing.
queue_workers_problem() {
    php -r '
        require "vendor/autoload.php";
        $app = require "bootstrap/app.php";
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $overview = $app->make(App\System\StartupServices::class)->overview();
        $supervisor = $overview["supervisor"];
        $queue = collect($overview["services"])->firstWhere("key", "queue");
        if (! $supervisor["running"]) {
            echo "the services supervisor (php artisan contexico:services) does not run";
        } elseif ($supervisor["outdated"]) {
            echo "the services supervisor runs an older generation (", $supervisor["generation"], ") that keeps the queue commands from before 0.28";
        } elseif (! is_array($queue) || ! $queue["enabled"]) {
            echo "the queue service is switched off in Settings, Startup services (switch it on)";
        } elseif (! $queue["running"] || ($queue["extraction"]["running"] ?? 0) < 1) {
            echo "the queue service does not run its workers (running: light jobs ", $queue["running"] ? 1 : 0, ", attachments ", $queue["extraction"]["running"] ?? 0, ")";
        }
    ' 2>&1 || echo "the state of the services supervisor could not be read (php -r failed, see above)"
}
# Milestone 33 (U9, T6): prints why the scenarios of Microsoft 365 (file 44) cannot run, nothing when they can: two fixed
# ports of the test server in the scenarios file, the three test addresses of the dev .env on exactly 127.0.0.1 and these
# ports, APP_URL of the dev .env equal to the address of the scenarios (the redirect URI and the check of the address
# come from APP_URL), and that address on localhost or 127.0.0.1 (SC-222 opens it at the other name). Arguments: the dev
# .env, .env.scenarios and the address of the scenarios.
microsoft_test_problem() {
    local env_file=$1 scenarios_file=$2 scenario_url=$3 oauth imap
    oauth=$(env_value "$scenarios_file" SCENARIO_MS_OAUTH_PORT)
    imap=$(env_value "$scenarios_file" SCENARIO_MS_IMAP_PORT)
    if ! [[ $oauth =~ ^[1-9][0-9]{3,4}$ && $imap =~ ^[1-9][0-9]{3,4}$ ]] || [ "$oauth" -lt 1024 ] || [ "$imap" -lt 1024 ] || [ "$oauth" -gt 65535 ] || [ "$imap" -gt 65535 ] || [ "$oauth" = "$imap" ]; then
        echo "the Microsoft 365 scenarios need two different fixed ports of their test server in .env.scenarios: SCENARIO_MS_OAUTH_PORT and SCENARIO_MS_IMAP_PORT (1024-65535)"
    elif [ "$(env_value "$env_file" MAIL_MS_TEST_AUTHORIZE_URL)" != "http://127.0.0.1:$oauth/authorize" ] || [ "$(env_value "$env_file" MAIL_MS_TEST_TOKEN_URL)" != "http://127.0.0.1:$oauth/token" ] || [ "$(env_value "$env_file" MAIL_MS_TEST_IMAP)" != "127.0.0.1:$imap" ]; then
        echo "the Microsoft 365 scenarios need the test addresses in the dev .env on their test server: MAIL_MS_TEST_AUTHORIZE_URL=http://127.0.0.1:$oauth/authorize, MAIL_MS_TEST_TOKEN_URL=http://127.0.0.1:$oauth/token and MAIL_MS_TEST_IMAP=127.0.0.1:$imap (ports from .env.scenarios; never set them on a production instance)"
    elif [ "$(env_value "$env_file" APP_URL | sed 's#/*$##')" != "$(printf '%s' "$scenario_url" | sed 's#/*$##')" ]; then
        echo "APP_URL in the dev .env must be the address of the scenarios ($scenario_url): Contexico builds the redirect URI of Microsoft 365 and checks the address of the page from APP_URL"
    elif ! [[ $scenario_url =~ ^https?://(localhost|127\.0\.0\.1)(:[0-9]+)?/*$ ]]; then
        echo "the Microsoft 365 scenarios need the address of the scenarios on localhost or 127.0.0.1 ($scenario_url): their test server runs on 127.0.0.1 of this computer, and SC-222 opens the same dev instance at the other of the two names (U7)"
    fi
}
url=$(grep -E '^\s*SCENARIO_URL\s*=' .env.scenarios 2>/dev/null | tail -1 | cut -d= -f2- | tr -d "\"' ")
url="${SCENARIO_URL:-${url:-http://localhost:8000}}"

# Counts from the JSON report: a skipped test is listed with its reason, never counted as passed.
summary() { say "$1: $(php scripts/playwright-summary.php "$2" 2>&1 | paste -sd'|' | sed 's/|/\n  /g')"; }

say "Artifacts: $run_dir"
step "UT-1 Playwright e2e (headless, DB ${E2E_DB_DATABASE:-contexico_test})"
E2E_DB_DATABASE="${E2E_DB_DATABASE:-contexico_test}" E2E_OUTPUT_DIR="$run_dir/e2e-results" E2E_REPORT_DIR="$run_dir/e2e-report" E2E_JSON_REPORT="$run_dir/e2e-report.json" pw || { say "FAILED: e2e"; fail=1; }
summary "e2e" "$run_dir/e2e-report.json"

step "UT-2 Scenarios in a browser window against $url"
scenario_inbox=$(env_value .env.scenarios SCENARIO_INBOX_PATH)
reader_php=$(env_value .env PHP_CLI_BIN)
reader_php="${reader_php:-php}"
reader_modules=$("$reader_php" -m 2>/dev/null)
if [ -z "$scenario_inbox" ] || [ "$(env_value .env.scenarios INBOX_SETTLE_SECONDS)" != "0" ] || [ "$(env_value .env INBOX_SETTLE_SECONDS)" != "0" ] || [ "$(env_value .env INBOX_PATH)" != "$scenario_inbox" ]; then
    say "FAILED: scenarios need SCENARIO_INBOX_PATH and INBOX_SETTLE_SECONDS=0 in .env.scenarios, and the dev .env must watch exactly that folder (INBOX_PATH) with INBOX_SETTLE_SECONDS=0"
    fail=1
elif [ -z "$(env_value .env.scenarios SCENARIO_MODULES_PATH)" ] || [ "$(env_value .env MODULES_ENABLED)" != "true" ] || [ "$(env_value .env MODULES_PATH)" != "$(env_value .env.scenarios SCENARIO_MODULES_PATH)" ] || [ "$(env_value .env MODULES_ALLOW_PRIVATE_NETWORK)" != "true" ]; then
    say "FAILED: module scenarios need SCENARIO_MODULES_PATH in .env.scenarios, and the dev .env must have MODULES_ENABLED=true, MODULES_PATH set to exactly that folder and MODULES_ALLOW_PRIVATE_NETWORK=true (webhook receivers run on 127.0.0.1)"
    fail=1
elif [ "$(env_value .env LOGIN_PER_MINUTE)" -lt 30 ] 2>/dev/null || [ -z "$(env_value .env LOGIN_PER_MINUTE)" ]; then
    say "FAILED: the scenarios log in far more often than 5 times a minute; set LOGIN_PER_MINUTE=60 in the dev .env (production keeps the default 5)"
    fail=1
elif [ "$(env_value .env USER_SECRETS_PER_MINUTE)" -lt 60 ] 2>/dev/null || [ -z "$(env_value .env USER_SECRETS_PER_MINUTE)" ]; then
    say "FAILED: the module settings scenarios save keys and check connectors far more often than 10 times a minute; set USER_SECRETS_PER_MINUTE=120 in the dev .env (production keeps the default 10)"
    fail=1
elif ms_problem=$(microsoft_test_problem .env .env.scenarios "$url") && [ -n "$ms_problem" ]; then
    say "FAILED: $ms_problem"
    fail=1
elif ! grep -qx zip <<<"$reader_modules" || ! grep -qx xmlreader <<<"$reader_modules"; then
    say "FAILED: the Office text scenarios need the zip and xmlreader extensions in the PHP of the queue worker ($reader_php, from PHP_CLI_BIN in the dev .env or php); php -m does not list both. Install them (sudo apt install php8.3-zip php8.3-xml), then run php artisan queue:restart"
    fail=1
elif queue_problem=$(queue_workers_problem) && [ -n "$queue_problem" ]; then
    say "FAILED: $queue_problem. Restart the services supervisor: restart the computer (cron @reboot starts it), or kill -TERM the process php artisan contexico:services, wait until it has exited (it stops the services one by one) and start php artisan contexico:services again in the background; administrator manual docs/administrace.md, chapter Aktualizace na 0.28"
    fail=1
elif ! curl -sf -o /dev/null "$url/api/health"; then
    say "FAILED: dev instance $url is not running (start it with: php artisan serve)"
    fail=1
else
    scenarios_started=$(date -u +%Y-%m-%dT%H:%M:%SZ)
    : >storage/e2e/scenario-runs.txt
fi
report1="$run_dir/scenario-report-1.json"
report2="$run_dir/scenario-report-2.json"
if [ -n "${scenarios_started:-}" ] && ! SCENARIO_JSON_REPORT="$report1" SCENARIO_OUTPUT_DIR="$run_dir/scenario-results-1" pw -c playwright.scenarios.config.ts; then
    mapfile -t files < <(grep '✘' "$log" | grep -oE 'tests/scenarios/[^:]+\.spec\.ts' | sort -u)
    if [ ${#files[@]} -eq 0 ]; then
        say "FAILED: visible scenarios (no failed test reported, see output above)"; fail=1
    else
        say "Failed files: ${files[*]}"
        say "Waiting ${wait_s}s for rate limits (throttle:app, login) to reset, then re-running the failed files ..."
        sleep "$wait_s"
        if SCENARIO_JSON_REPORT="$report2" SCENARIO_OUTPUT_DIR="$run_dir/scenario-results-2" pw -c playwright.scenarios.config.ts "${files[@]}"; then
            say "RERUN PASSED: first failures were transient (rate limit 'Příliš mnoho pokusů'); mention it in the checkpoint."
        else
            say "FAILED: visible scenarios"; fail=1
        fi
    fi
fi

if [ -n "${scenarios_started:-}" ]; then
    summary "scenarios" "$report1"
    [ -f "$report2" ] && summary "scenarios, rerun of failed files" "$report2"
fi

if [ -n "${scenarios_started:-}" ]; then
    step "UT-4 Remove the data of passed scenarios from the dev instance (failed files keep theirs)"
    if cleanup=$(SCENARIO_CLEANUP_MAX="${SCENARIO_CLEANUP_MAX:-800}" php scripts/scenario-cleanup.php "$scenarios_started" storage/e2e/scenario-runs.txt "$report1" "$report2" 2>&1); then
        say "$(echo "$cleanup" | tail -5)"
    else
        say "$(echo "$cleanup" | tail -5)"
        say "FAILED: scenario cleanup refused to run (see above), nothing was removed"
        fail=1
    fi
fi

echo
if [ $fail -eq 0 ]; then say "USER TESTS: PASS"; else say "USER TESTS: FAIL"; fi
exit $fail
