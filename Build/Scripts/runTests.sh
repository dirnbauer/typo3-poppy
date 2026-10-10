#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
SUITE=unit
PHP_VERSION=
while getopts 's:p:' arg; do case "$arg" in s) SUITE="$OPTARG";; p) PHP_VERSION="$OPTARG";; *) exit 2;; esac; done
if [[ -n "$PHP_VERSION" && "$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')" != "$PHP_VERSION" ]]; then echo 'Wrong PHP version' >&2; exit 2; fi
PHPUNIT="$ROOT/vendor/bin/phpunit"
[[ -x "$PHPUNIT" ]] || PHPUNIT="$ROOT/../../vendor/bin/phpunit"
case "$SUITE" in
  unit) "$PHPUNIT" -c "$ROOT/Build/UnitTests.xml";;
  lint) find "$ROOT/Classes" "$ROOT/Configuration" "$ROOT/Tests" -name '*.php' -print0 | xargs -0 -n1 php -l;;
  ci) "$0" -s lint; "$0" -s unit;;
  *) echo "Unknown suite: $SUITE" >&2; exit 2;;
esac
