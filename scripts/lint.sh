#!/bin/sh
# Checks every PHP file of the plugin against PHP 7.4, the oldest version it supports. Needs Docker.
. "$(dirname "$0")/lib.sh"
OUT="$(docker run --rm -v "$(host_path "$ROOT"):/app" -w /app php:7.4-cli find divi5-mcp -name '*.php' -exec php -l '{}' ';')"   # stdout only: Docker reports image downloads on stderr
CODE=$?
BAD="$(printf '%s\n' "$OUT" | grep -v '^No syntax errors detected' | grep -v '^$')"
if [ -n "$BAD" ] || [ "$CODE" -ne 0 ]; then
  printf '%s\n' "$BAD"
  echo 'Lint failed.'
  exit 1
fi
echo "Lint OK ($(printf '%s\n' "$OUT" | grep -c '^No syntax errors detected') files)."
