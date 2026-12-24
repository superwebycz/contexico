#!/usr/bin/env bash
# Release cleanliness check (milestone 10, part A). Read-only and offline: scans the working tree (tracked and
# untracked-but-not-ignored files) and the whole git history for secrets, personal data, files that do not
# belong in the repository, placeholders and authorship metadata. Nothing is rewritten or deleted.
#
# Usage: bash scripts/release-check.sh [--repo DIR] [--report FILE] [--self-test]
#   exit 0 = no findings, 1 = findings (see the report), 2 = usage error
set -uo pipefail

repo=$(cd "$(dirname "$0")/.." && pwd)
report=""
self_test=0
while [ $# -gt 0 ]; do
    case "$1" in
        --repo) repo=$(cd "$2" && pwd); shift 2 ;;
        --report) report="$2"; shift 2 ;;
        --self-test) self_test=1; shift ;;
        *) echo "unknown option $1" >&2; exit 2 ;;
    esac
done

# A git hook in a linked worktree exports GIT_DIR of the real repository; the canary repository must never write there.
unset $(git rev-parse --local-env-vars)

if [ "$self_test" = 1 ]; then
    # A canary repository with planted findings in the tree and only in the history; the check must report all.
    tmp=$(mktemp -d)
    trap 'rm -rf "$tmp"' EXIT
    git -C "$tmp" init -q && git -C "$tmp" config user.email canary@example.test && git -C "$tmp" config user.name Canary
    printf 'APP_KEY=base64:%s\n' "$(printf 'canary%.0s' 1 2 3 4 5 6)" >"$tmp/.env"
    printf -- '-----BEGIN RSA PRIVATE KEY-----\ncanary\n' >"$tmp/history.pem"
    git -C "$tmp" add -A && git -C "$tmp" commit -qm canary-history
    git -C "$tmp" rm -q --cached history.pem .env && rm "$tmp/history.pem" "$tmp/.env" && git -C "$tmp" commit -qm remove
    printf 'Kontakt: DOPLNIT-KONTAKT\nnapiš jana.novakova@seznam.cz\ncesta /home/canary/x\nAuthorization: Bearer ctx_%s\nIČO: 96094401\nIČO: 12345678\n' "canary0123456789abcdefghij" >"$tmp/README.md"
    out="$tmp/report.txt"
    bash "$0" --repo "$tmp" --report "$out" >/dev/null
    code=$?
    missing=0
    for needle in 'HISTORY secret history.pem' 'HISTORY file .env' 'TREE placeholder README.md' 'TREE personal README.md:2' 'TREE path README.md:3' 'TREE secret README.md:4' 'TREE personal-id README.md:5'; do
        grep -qF "$needle" "$out" || { echo "self-test: missing finding: $needle"; missing=1; }
    done
    if [ "$code" = 1 ] && [ "$missing" = 0 ]; then echo "self-test: PASS (canary findings reported)"; exit 0; fi
    echo "self-test: FAIL (exit $code)"; cat "$out"; exit 1
fi

cd "$repo" || exit 2
report="${report:-$repo/storage/release-check-report.txt}"
mkdir -p "$(dirname "$report")"
: >"$report"
findings=0
allow="$repo/scripts/release-check.allow"

allowed() { # $1 = "path:line:text" or "path"
    [ -f "$allow" ] || return 1
    while IFS= read -r pattern; do
        [ -z "$pattern" ] || [ "${pattern:0:1}" = "#" ] && continue
        printf '%s' "$1" | grep -qE -- "$pattern" && return 0
    done <"$allow"
    return 1
}
finding() { # $1 = scope, $2 = kind, $3 = location, $4 = advice
    allowed "$3" && return
    findings=$((findings + 1))
    printf '%s %s %s\n    -> %s\n' "$1" "$2" "$3" "$4" >>"$report"
}

# Third-party metadata (package authors in lock files) is not ours to judge.
skip='^(composer\.lock|package-lock\.json):'

SECRET='(APP_KEY=base64:[A-Za-z0-9+/=]{8,}|-----BEGIN [A-Z ]*PRIVATE KEY-----|ctx_[A-Za-z0-9]{20,}|whsec_[A-Za-z0-9]{20,}|sk-ant-[A-Za-z0-9_-]{10,}|https?://[^/[:space:]:@]+:[^/[:space:]@]+@|(API_KEY|SECRET|PASSWORD|TOKEN)=[^[:space:]$]{6,})'
EMAIL='[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}'
FAKE_DOMAINS='@(example\.(test|org|com|net)|[a-z0-9.-]+\.test|[a-z0-9.-]+\.invalid|[a-z0-9.-]+\.example|localhost)$'
COMPANY_ID='(IČO|ICO|DIČ)[: ]*(CZ)?[0-9]{8}'
BANK_ACCOUNT='(číslo účtu|č\. ú\.|account)[: ]*[0-9-]{2,16}/[0-9]{4}'
HOME_PATH='/home/[a-z][a-z0-9_-]*/'
BAD_FILE='(^|/)(\.env(\..+)?|.+\.(pem|key|sql|sql\.gz|dump|log|swp)|jakspustit\.txt|\.idea/.*|\.vscode/.*|node_modules/.*|vendor/.*|storage/backups/.*|storage/scenario-[^/]+/.*|storage/e2e/.*|.+\.tar\.gz)$'
PLACEHOLDER='DOPLNIT-KONTAKT|\bTODO\b|\bFIXME\b|\bXXX\b'

files=$(git ls-files -co --exclude-standard)

# --- 1-3: the working tree ---------------------------------------------------------------------------------------
while IFS= read -r path; do
    [ -n "$path" ] || continue
    if printf '%s' "$path" | grep -qE "$BAD_FILE" && [ "${path##*/}" != ".env.example" ]; then
        finding TREE file "$path" "does not belong in the repository: remove it from version control (git rm --cached) and list it in .gitignore"
    fi
done <<<"$files"

scan_tree() { # $1 = kind, $2 = regex, $3 = advice, [$4 = grep -v filter on the matched text]
    git grep -nIE --untracked -e "$2" -- . ':(exclude,glob)**/composer.lock' ':(exclude,glob)**/package-lock.json' 2>/dev/null | while IFS= read -r hit; do
        if [ -n "${4:-}" ]; then
            matched=$(printf '%s' "${hit#*:*:}" | grep -oE "$EMAIL" | grep -viE "$4")
            [ -n "$matched" ] || continue
        fi
        location=$(printf '%s' "$hit" | cut -d: -f1-2)
        printf '%s\t%s\n' "$location" "$hit"
    done | while IFS=$'\t' read -r location hit; do
        allowed "$hit" && continue
        echo "$location"
    done | sort -u | while IFS= read -r location; do
        printf 'TREE %s %s\n    -> %s\n' "$1" "$location" "$3"
    done
}
{
    scan_tree secret "$SECRET" "a secret or credential: remove it and rotate it if it was real"
    scan_tree personal "$EMAIL" "an e-mail outside obviously fictitious domains (example.test, *.test, *.invalid): replace with @example.test" "$FAKE_DOMAINS"
    scan_tree personal-id "$BANK_ACCOUNT" "a bank account number: use an obviously fictitious value"
    # A company ID is reported only when its check digit is valid: only such a number can belong to a real company.
    git grep -nIoE --untracked -e "$COMPANY_ID" -- . ':(exclude,glob)**/composer.lock' ':(exclude,glob)**/package-lock.json' 2>/dev/null | while IFS= read -r hit; do
        digits=$(printf '%s' "${hit#*:*:}" | grep -oE '[0-9]{8}' | head -1)
        allowed "$hit" && continue
        awk -v d="$digits" 'BEGIN { s = 0; for (i = 1; i <= 7; i++) s += substr(d, i, 1) * (9 - i); c = (11 - s % 11) % 10; exit !(c == substr(d, 8, 1)) }' || continue
        printf '%s\n' "$(printf '%s' "$hit" | cut -d: -f1-2)"
    done | sort -u | while IFS= read -r location; do
        printf 'TREE personal-id %s\n    -> a company ID with a valid check digit (may be a real company): use a fictitious one that fails the check\n' "$location"
    done
    scan_tree path "$HOME_PATH" "a local home path: replace with a generic path or an environment variable"
} >"$report.tree"
while IFS= read -r line; do
    case "$line" in TREE*) findings=$((findings + 1)) ;; esac
done <"$report.tree"
cat "$report.tree" >>"$report" && rm -f "$report.tree"

# --- 4: placeholders in documentation -------------------------------------------------------------------------------
while IFS= read -r hit; do
    [ -n "$hit" ] || continue
    finding TREE placeholder "$(printf '%s' "$hit" | cut -d: -f1-2)" "unresolved placeholder in documentation: fill it in before publishing"
done < <(git grep -nIE --untracked -e "$PLACEHOLDER" -- '*.md' ':!.windsurf/*' ':!docs/milestones/*' 2>/dev/null)

# Test fixtures and examples must state their origin.
for dir in tests/Fixtures examples; do
    if [ -d "$dir" ] && [ ! -f "$dir/README.md" ]; then
        finding TREE provenance "$dir/README.md" "missing: describe where the files come from (they must be artificially created)"
    fi
done

# --- history ----------------------------------------------------------------------------------------------------
if git rev-parse --verify -q HEAD >/dev/null; then
    git log --all --format='@@%h' --name-only | awk '/^@@/{c=substr($0,3); next} NF{print c" "$0}' | sort -u -k2 | while read -r commit path; do
        if printf '%s' "$path" | grep -qE "$BAD_FILE" && [ "${path##*/}" != ".env.example" ]; then
            printf 'HISTORY file %s (commit %s)\n    -> was committed in the past; removing it from history needs the user'"'"'s explicit consent\n' "$path" "$commit"
        fi
    done >>"$report.hist"
    git log --all -p --no-color -U0 --format='@@%h' | awk -v re="$SECRET" '
        /^@@[0-9a-f]+$/ {c=substr($0,3); next}
        /^\+\+\+ b\// {f=substr($0,7); next}
        /^\+/ && $0 ~ re && f !~ /(^|\/)(composer\.lock|package-lock\.json)$/ {print "HISTORY secret " f " (commit " c ")"}
    ' | sort -u | while IFS= read -r line; do
        allowed "${line#HISTORY secret }" && continue
        printf '%s\n    -> secret-like content in history; if real, rotate it; rewriting history needs the user'"'"'s consent\n' "$line"
    done >>"$report.hist"
    # Personal data that was added in some commit (also when it is gone now): e-mails outside fictitious domains,
    # company IDs with a valid check digit, local home paths.
    git log --all -p --no-color -U0 --format='@@%h' | awk '
        /^@@[0-9a-f]+$/ {c=substr($0,3); next}
        /^\+\+\+ b\// {f=substr($0,7); next}
        /^\+/ && f !~ /(^|\/)(composer\.lock|package-lock\.json)$/ && ($0 ~ /@[A-Za-z0-9.-]+\.[A-Za-z][A-Za-z]/ || $0 ~ /\/home\/[a-z]/ || $0 ~ /(IČO|ICO|DIČ)[: ]*(CZ)?[0-9]/) {print c "\t" f "\t" substr($0,2)}
    ' | while IFS=$'\t' read -r commit path text; do
        allowed "$path (commit $commit)" && continue
        if printf '%s' "$text" | grep -oE "$EMAIL" | grep -qviE "$FAKE_DOMAINS"; then
            echo "HISTORY personal $path (commit $commit)"
        fi
        if printf '%s' "$text" | grep -qE "$HOME_PATH"; then
            echo "HISTORY path $path (commit $commit)"
        fi
        for digits in $(printf '%s' "$text" | grep -oE "$COMPANY_ID" | grep -oE '[0-9]{8}'); do
            awk -v d="$digits" 'BEGIN { s = 0; for (i = 1; i <= 7; i++) s += substr(d, i, 1) * (9 - i); c = (11 - s % 11) % 10; exit !(c == substr(d, 8, 1)) }' && echo "HISTORY personal-id $path (commit $commit)"
        done
    done | sort -u | while IFS= read -r line; do
        printf '%s\n    -> personal data in history; rewriting history needs the user'"'"'s explicit consent\n' "$line"
    done >>"$report.hist"
    while IFS= read -r line; do
        case "$line" in HISTORY*) findings=$((findings + 1)) ;; esac
    done <"$report.hist"
    cat "$report.hist" >>"$report"
    rm -f "$report.hist"
fi

# --- 5: metadata for the user to review (not findings) ------------------------------------------------------------
{
    echo
    echo "METADATA (for the user to review, not counted as findings)"
    if [ -f composer.json ]; then
        echo "composer.json: name=$(grep -m1 '"name"' composer.json | cut -d'"' -f4), license=$(grep -m1 '"license"' composer.json | cut -d'"' -f4 || true), authors=$(grep -c '"email"' composer.json) e-mail entries"
    fi
    echo "commit authors:"
    git log --all --format='  %an <%ae>' 2>/dev/null | sort | uniq -c
} >>"$report"

printf '\n%s finding(s). Report: %s\n' "$findings" "$report" | tee -a "$report"
[ "$findings" -eq 0 ]
