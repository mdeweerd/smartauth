#!/usr/bin/env bash
# Report the real coverage of the SmartAuth test suites (PHPUnit unit, integration
# and HTTP) to the capTests recette server (project `smartauth`).
#
# Runs every suite, capturing its JUnit report, then reports them in a SINGLE
# report_run call. Reporting always happens, even on failure: that is what marks
# the failing cases as regressions. The script exits non-zero if any suite was red
# (so a CI job fails), but the reporting itself is best-effort and never aborted.
#
# report_run REPLACES the results of a (version, source) pair on each call: the
# three PHPUnit suites are therefore reported in one call, reading their three
# JUnit files. SmartAuth has no Playwright suite, so there is no second source.
#
# The suites run with the phpunit*.xml.ci configurations, which do not carry
# stopOnDefect: otherwise the first red test would leave the next ones out of the
# report.
#
# Usage:
#   test/captests/report.sh 2.0.70
#   CAPTESTS_VERSION=2.0.70 test/captests/report.sh
#
# Needs a capTests token. It is read from CAPTESTS_TOKEN, or from a token file:
# CAPTESTS_TOKEN_FILE when set, otherwise ~/.config/captests/token, otherwise the
# first .captests-token found walking up from the repository. That last one is how
# a team shares a single token through its common development directory, without
# ever writing it inside a repository. CAPTESTS_URL overrides the endpoint.

set -u

VERSION="${1:-${CAPTESTS_VERSION:-}}"
if [ -z "$VERSION" ]; then
    echo "ERROR: pass the version (test/captests/report.sh 2.0.70 or CAPTESTS_VERSION=...)" >&2
    exit 1
fi

# Repo root = two levels up from this script (test/captests/).
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
cd "$ROOT" || exit 1

# find_token_file : echo the first readable token file, nothing when there is none.
find_token_file() {
    if [ -n "${CAPTESTS_TOKEN_FILE:-}" ]; then
        [ -r "$CAPTESTS_TOKEN_FILE" ] && echo "$CAPTESTS_TOKEN_FILE"
        return
    fi
    if [ -r "$HOME/.config/captests/token" ]; then
        echo "$HOME/.config/captests/token"
        return
    fi
    local dir="$ROOT"
    while [ "$dir" != "/" ]; do
        if [ -r "$dir/.captests-token" ]; then
            echo "$dir/.captests-token"
            return
        fi
        dir="$(dirname "$dir")"
    done
}

if [ -z "${CAPTESTS_TOKEN:-}" ]; then
    TOKEN_FILE="$(find_token_file)"
    if [ -n "$TOKEN_FILE" ]; then
        # First non-empty line, so a commented file stays usable.
        CAPTESTS_TOKEN="$(grep -m1 -v '^[[:space:]]*\(#\|$\)' "$TOKEN_FILE" | tr -d '[:space:]')"
        export CAPTESTS_TOKEN
        echo "[captests] token read from ${TOKEN_FILE}"
    fi
fi

DIR="test/captests"
SHA="$(git rev-parse --short HEAD 2>/dev/null || echo local)"
CI_REF="${CAPTESTS_CI_REF:-$SHA}"
green=1

# run <label> <cmd...> : run a suite, never abort, flip `green` to 0 on failure.
run() {
    local label="$1"; shift
    echo "== ${label} =="
    "$@"
    local rc=$?
    if [ "$rc" -ne 0 ]; then
        green=0
        echo "[captests] suite KO (rc=${rc}): ${label}"
    fi
    return 0
}

# --- 1. Run every suite, capturing its report, never aborting. ---
# A report left by an earlier run would be sent as if this run had produced it.
rm -f "$DIR"/junit-*.xml
run "phpunit unit"        vendor/bin/phpunit -c phpunit.xml.ci --no-coverage \
    --log-junit "$DIR/junit-unit.xml"
run "phpunit integration" vendor/bin/phpunit -c phpunit-integration-dolibarr.xml.ci --no-coverage \
    --log-junit "$DIR/junit-integration.xml"
run "phpunit http"        vendor/bin/phpunit -c phpunit-http.xml.ci --no-coverage \
    --log-junit "$DIR/junit-http.xml"

# --- 2. Report the PHPUnit source in a SINGLE call (best-effort, never aborts the script). ---
reported=1
echo "== report phpunit =="
# --sync-links declares the level of every link (full, or partial when the source says so)
# before each report, so the platform always follows the tags of the sources.
php "$DIR/report-to-captests.php" --version "$VERSION" --ci-ref "$CI_REF" --sync-links \
    --junit "$DIR/junit-unit.xml" --junit "$DIR/junit-integration.xml" --junit "$DIR/junit-http.xml" \
    || { reported=0; echo "[captests] phpunit report failed, see the reason above"; }

if [ "$green" -ne 1 ]; then
    echo "[captests] at least one suite was red -- the cases it covers are reported as regressions."
    exit 1
fi
if [ "$reported" -ne 1 ]; then
    echo "[captests] all suites green, but the PHPUnit source was NOT reported for version ${VERSION}."
    exit 1
fi
echo "[captests] all suites green; coverage reported for version ${VERSION}."
