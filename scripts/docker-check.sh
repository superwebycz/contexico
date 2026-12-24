#!/usr/bin/env bash
# Check of the installation in Docker: starts docker-compose.yml as a separate project contexico-check on a free port,
# finishes the first setup like a browser (in Czech), signs in, adds the demo data, waits until contexico:doctor reports
# no error, and removes the project with its volumes again. Other containers and volumes are never touched. The built
# images keep the tag of docker-compose.yml, so do not run it where Contexico of the same version is in use.
#
# Usage: bash scripts/docker-check.sh           builds the images from this directory (downloads the base images)
#        bash scripts/docker-check.sh --pull    downloads the published images of the version in docker-compose.yml
set -euo pipefail
cd "$(dirname "$0")/.."

project=contexico-check
case "${1:-}" in
    '') source=--build ;;
    --pull) source=--no-build ;;
    *) echo "unknown option $1 (only --pull)"; exit 2 ;;
esac

say() { printf '==> %s\n' "$*"; }
fail() { printf 'DOCKER CHECK: FAIL (%s)\n' "$*"; exit 1; }
compose() { docker compose -f docker-compose.yml --env-file /dev/null -p "$project" "$@"; }

[ -z "$(docker ps -aq --filter "label=com.docker.compose.project=$project")" ] || { echo "The project $project already exists; remove it first: docker compose -p $project down -v"; exit 2; }

port=''
for candidate in $(seq 18080 18099); do
    (: </dev/tcp/127.0.0.1/"$candidate") 2>/dev/null || { port=$candidate; break; }
done
[ -n "$port" ] || fail 'no free port between 18080 and 18099'
export CONTEXICO_PORT=$port
url="http://127.0.0.1:$port"

work=$(mktemp -d)
cleanup() {
    code=$?
    if [ "$code" -ne 0 ]; then compose ps -a || true; compose logs --tail 40 --no-color || true; fi
    compose down -v --remove-orphans >/dev/null 2>&1 || true
    rm -rf "$work"
    exit "$code"
}
trap cleanup EXIT

if [ "$source" = --no-build ]; then
    say 'Downloading the images'
    compose pull --quiet
fi
say "Starting Contexico on $url"
compose up -d "$source"
for _ in $(seq 1 30); do curl -sf -o /dev/null --max-time 5 "$url/api/health" && break; sleep 1; done

request() { # method path [body file]: the status on the last line; cookies and Origin like a browser
    local method=$1 path=$2 body=${3:-}
    curl -sS --max-time 60 -X "$method" -b "$work/cookies" -c "$work/cookies" -H "Origin: $url" -H 'Accept: application/json' \
        -H 'Content-Type: application/json' -H "X-CSRF-TOKEN: ${token:-}" ${body:+--data-binary "@$body"} -w '\n%{http_code}' "$url$path"
}
page() { curl -sS --max-time 60 -b "$work/cookies" -c "$work/cookies" -w '\n%{http_code} %{redirect_url}' "$url$1"; }

say 'The first page is the setup, right after the start'
[ "$(page /login | tail -1)" = "302 $url/setup" ] || fail 'the sign-in page does not lead to the setup'
setup=$(page /setup)
[ "$(tail -1 <<<"$setup")" = '200 ' ] || fail 'the setup page does not open'
token=$(sed -nE 's/.*name="csrf-token" content="([^"]+)".*/\1/p' <<<"$setup")
[ -n "$token" ] || fail 'the setup page has no CSRF token'

say 'First setup in Czech'
password="Zkouska-$RANDOM$RANDOM-heslo"
printf '{"locale":"cs","name":"Docker check","email":"docker-check@example.test","password":"%s","password_confirmation":"%s"}' "$password" "$password" >"$work/setup.json"
[ "$(request POST /api/setup "$work/setup.json" | tail -1)" = 201 ] || fail 'the setup was refused'
[ "$(page /dashboard | tail -1)" = '200 ' ] || fail 'the administrator is not signed in after the setup'
me=$(request GET /api/me)
[ "$(tail -1 <<<"$me")" = 200 ] && grep -q '"locale":"cs"' <<<"$me" || fail 'the language of the instance is not Czech'

say 'The setup is closed and a new browser signs in'
rm -f "$work/cookies"
[ "$(page /setup | tail -1)" = "302 $url/login" ] || fail 'the setup is still open'
token=$(page /login | sed -nE 's/.*name="csrf-token" content="([^"]+)".*/\1/p')
[ "$(request POST /api/setup "$work/setup.json" | tail -1)" = 409 ] || fail 'the setup accepted a second administrator'
printf '{"email":"docker-check@example.test","password":"%s"}' "$password" >"$work/login.json"
[ "$(request POST /api/login "$work/login.json" | tail -1)" = 200 ] || fail 'the sign-in failed'

say 'Demo data, queue, scheduler and contexico:doctor'
compose exec -T app php artisan contexico:demo-seed >/dev/null || fail 'contexico:demo-seed'
for _ in $(seq 1 30); do
    if compose exec -T app php artisan contexico:doctor >"$work/doctor"; then break; fi
    sleep 5
done
compose exec -T app php artisan contexico:doctor || fail 'contexico:doctor reports an error'

echo 'DOCKER CHECK: PASS'
