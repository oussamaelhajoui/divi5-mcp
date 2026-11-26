#!/bin/sh
# Scripted integration test of divi5-mcp against a throw-away WordPress (Docker) with a fake Divi.
#   ./run.sh [--keep] [--filter TEXT] [--no-aioseo] [--no-trp] [--plugin-dir DIR]
# Exit code 0 = all scenarios passed, 1 = a scenario failed, 2 = the stack could not be started.
cd "$(dirname "$0")" || exit 2
PROJECT="${IT_PROJECT:-divi5mcp-it}"
KEEP=0
FILTER=""
export MSYS_NO_PATHCONV=1   # Git Bash on Windows must not rewrite /it/... paths

while [ $# -gt 0 ]; do
  case "$1" in
    -k|--keep) KEEP=1 ;;
    -f|--filter) shift; FILTER="$1" ;;
    --no-aioseo) IT_AIOSEO=0; export IT_AIOSEO ;;
    --no-trp) IT_TRP=0; export IT_TRP ;;
    --plugin-dir) shift; DIVI5_PLUGIN_DIR="$(cd "$1" && pwd)"; export DIVI5_PLUGIN_DIR ;;
    *) echo "unknown option: $1" >&2; exit 2 ;;
  esac
  shift
done

START=$(date +%s)
CODE=2

cleanup() {
  if [ "$KEEP" -eq 1 ]; then
    echo "[it] --keep: the stack is still running on http://localhost:8089. Remove it with: docker compose -p $PROJECT --profile cli down -v"
  else
    docker compose -p "$PROJECT" --profile cli down -v --remove-orphans >/dev/null 2>&1
  fi
  case "$CODE" in 0) R=PASSED ;; 1) R=FAILED ;; *) R="ERROR (infrastructure)" ;; esac
  echo "[it] $R - total wall-clock $(( $(date +%s) - START ))s"
}
trap cleanup EXIT
trap 'exit 2' INT TERM

command -v docker >/dev/null 2>&1 || { echo "[it] docker was not found on PATH." >&2; exit 2; }

docker compose -p "$PROJECT" --profile cli down -v --remove-orphans >/dev/null 2>&1
echo "[it] starting the stack (database + WordPress)"
if docker compose -p "$PROJECT" up -d --wait; then
  docker compose -p "$PROJECT" --profile cli run --rm -T -e IT_AIOSEO="${IT_AIOSEO:-1}" -e IT_TRP="${IT_TRP:-1}" -e IT_SITEGROUND="${IT_SITEGROUND:-1}" -e IT_PHASES="${IT_PHASES:-}" cli sh /it/in-container.sh $FILTER
  RC=$?
  case "$RC" in 0) CODE=0 ;; 1) CODE=1 ;; *) CODE=2 ;; esac
else
  echo "[it] the stack did not start." >&2
fi
exit "$CODE"
