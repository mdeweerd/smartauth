#!/usr/bin/env bash
# build.sh - local build: run the same suites the GitHub CI runs,
# through the same script (.github/scripts/run-suite.sh).
#
# Usage: bash build.sh [lint|phpstan|unit|integration|http|all]
#        (default: all)
set -u
cd "$(dirname "$0")" || exit 1

for tool in php composer; do
	if ! command -v "$tool" >/dev/null 2>&1; then
		echo "$tool not found: it is required to run the suites" >&2
		exit 1
	fi
done

if [ ! -f vendor/autoload.php ]; then
	composer install --prefer-dist --no-progress --no-interaction
fi

targets="${1:-all}"
if [ "$targets" = "all" ]; then
	targets="lint phpstan unit integration http"
fi

status=0
for target in $targets; do
	echo "==== $target"
	if ! bash .github/scripts/run-suite.sh "$target"; then
		status=1
	fi
done

if [ "$status" -ne 0 ]; then
	echo "build: at least one suite failed" >&2
fi
exit "$status"
