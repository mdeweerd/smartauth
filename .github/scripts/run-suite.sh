#!/usr/bin/env bash
# run-suite.sh - run one suite of the project, the same script the CI
# jobs and build.sh call.
#
# Usage: bash .github/scripts/run-suite.sh <lint|phpstan|phpstan-24|unit|integration|http>
#
# Provenance: same commands as the upstream GitLab jobs of
# cap-rel/plugin-smartauth (.gitlab-ci.yml), kept in one canonical
# script so a local run and a CI run can never drift apart.
set -euo pipefail
cd "$(dirname "$0")/../.."

target="${1:?usage: run-suite.sh <lint|phpstan|phpstan-24|unit|integration|http>}"
mkdir -p .phpunit.cache

case "$target" in
lint)
	# Every PHP file of the module. xargs exits non-zero when one
	# php -l fails (find -exec ... \; always exits 0).
	find . \
		\( -path ./vendor -o -path ./node_modules -o -path ./.git -o -path ./.phpstan-tmp \) -prune \
		-o -name "*.php" -print0 | xargs -0 -n 50 php -l > /dev/null
	;;
phpstan)
	php vendor/bin/phpstan analyse -c .phpstan.github.neon --no-progress --memory-limit=2G
	;;
phpstan-24)
	# No direct upstream command: the GitLab runners drive the same
	# TARGETDOL=24 analysis through their private phpstan.sh.
	php vendor/bin/phpstan analyse -c .phpstan.github-24.neon --no-progress --memory-limit=2G
	;;
unit)
	php vendor/bin/phpunit -c phpunit.xml --colors=never \
		--log-junit .phpunit.cache/junit-unit.xml \
		2> .phpunit.cache/php-errors-unit.log
	;;
integration)
	php vendor/bin/phpunit -c phpunit-integration-dolibarr.xml --colors=never \
		--log-junit .phpunit.cache/junit-integration.xml \
		2> .phpunit.cache/php-errors-integration.log
	;;
http)
	php vendor/bin/phpunit -c phpunit-http.xml --colors=never \
		--log-junit .phpunit.cache/junit-http.xml \
		2> .phpunit.cache/php-errors-http.log
	;;
*)
	echo "unknown suite: $target" >&2
	exit 2
	;;
esac
