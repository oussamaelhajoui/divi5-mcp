#!/bin/sh
# Builds build/divi5-mcp.zip and the release file build/divi5-mcp.json that installed sites read to find updates.
# Usage:  ./scripts/sh/build.sh [--base-url https://github.com/OWNER/REPO/releases/latest/download] [--skip-checks]
#   The base url is the folder where the zip and the json are published; the json points at the zip there.
# Lint and unit tests run first, so a broken zip is never built. --skip-checks leaves them out.
. "$(dirname "$0")/lib.sh"
BASE_URL=""
SKIP=0
while [ $# -gt 0 ]; do
  case "$1" in
    --base-url) shift; BASE_URL="$1" ;;
    --skip-checks) SKIP=1 ;;
    *) echo "unknown option: $1" >&2; exit 2 ;;
  esac
  shift
done

if [ "$SKIP" -eq 0 ]; then
  sh "$ROOT/scripts/sh/lint.sh" || { echo 'Lint failed' >&2; exit 1; }
  sh "$ROOT/scripts/sh/test.sh" || { echo 'Unit tests failed' >&2; exit 1; }
fi

mkdir -p "$ROOT/build"
ZIP="$ROOT/build/divi5-mcp.zip"
make_zip "$ZIP" "$ROOT" || { echo 'Creating the zip failed' >&2; exit 1; }
SHA="$(sha256_of "$ZIP")"

docker run --rm -v "$(host_path "$ROOT"):/app" -w /app php:7.4-cli php scripts/release-file.php "$BASE_URL" "$SHA" > "$ROOT/build/divi5-mcp.json" \
  || { rm -f "$ROOT/build/divi5-mcp.json"; exit 1; }

echo "Built version $(plugin_version)"
echo "  $ZIP"
echo "  $ROOT/build/divi5-mcp.json"
[ -n "$BASE_URL" ] || echo 'Note: without --base-url the release file points at a placeholder and cannot be published.'
