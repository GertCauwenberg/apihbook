#!/usr/bin/env bash
# Run the PHPUnit suites inside the WordPress container.
#
#   unit         — pure PHP tests (no WordPress bootstrap)
#   differential — parity tests against real HBook inside WordPress
set -euo pipefail

WP_ROOT="${HBOOK_AI_WP_ROOT:-/var/www/html}"
PHPUNIT_PHAR="${HBOOK_AI_PHPUNIT_PHAR:-/tmp/phpunit.phar}"

if [ ! -f "$PHPUNIT_PHAR" ]; then
    # PHPUnit 11 runs on PHP 8.2+ (container ships 8.3).
    curl -sSL -o "$PHPUNIT_PHAR" https://phar.phpunit.de/phpunit-11.phar
    php "$PHPUNIT_PHAR" --version
fi

cd /tests

SUITE="${1:-all}"
STATUS=0

if [ "$SUITE" = "all" ] || [ "$SUITE" = "unit" ]; then
    php "$PHPUNIT_PHAR" -c phpunit.xml || STATUS=1
fi

if [ "$SUITE" = "all" ] || [ "$SUITE" = "differential" ]; then
    HBOOK_AI_WP_ROOT="$WP_ROOT" php "$PHPUNIT_PHAR" -c phpunit-differential.xml || STATUS=1
fi

exit $STATUS
