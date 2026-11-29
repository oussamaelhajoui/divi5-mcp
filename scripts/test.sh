#!/bin/sh
# Runs the unit tests. Needs Docker; installs the test dependencies on first use.
. "$(dirname "$0")/lib.sh"
if [ ! -f "$ROOT/vendor/bin/phpunit" ]; then
  docker run --rm -v "$(host_path "$ROOT"):/app" -w /app composer:2 composer install --no-interaction --no-progress || exit 1
fi
docker run --rm -v "$(host_path "$ROOT"):/app" -w /app composer:2 vendor/bin/phpunit
