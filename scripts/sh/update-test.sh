#!/bin/sh
# End-to-end test of the updater: a throw-away WordPress with the built zip installed and a local update server that
# offers newer versions. Runs entirely in Docker and never writes to the source tree (the plugin is installed from
# the zip, not mounted). Needs build/divi5-mcp.zip: run ./scripts/sh/build.sh first.
# Exit code 0 when every check passed. --keep leaves the containers and the .wp-test folder for debugging.
. "$(dirname "$0")/lib.sh"
KEEP=0
[ "${1:-}" = "--keep" ] && KEEP=1
T="$ROOT/.wp-test"
NET="divi5mcp-update-test"
NAMES="divi5mcp-ut-db divi5mcp-ut-wp divi5mcp-ut-up"
FAILED=0

[ -f "$ROOT/build/divi5-mcp.zip" ] || { echo 'build/divi5-mcp.zip is missing: run scripts/sh/build.sh first.'; exit 2; }

rm -rf "$T"
mkdir -p "$T/zips" "$T/updates" "$T/next" "$T/mu"
cp "$ROOT/build/divi5-mcp.zip" "$T/zips/installed.zip"
# Test only: an mu-plugin points the plugin at the local update server; the rest are small PHP helpers for wp-cli.
cp "$ROOT/scripts/update-test/mu-update-test.php" "$T/mu/update-test.php"
for helper in refresh.php details.php auto-update.php screen.php stale.php outage.php mcp-update.php; do
  cp "$ROOT/scripts/update-test/$helper" "$T/zips/$helper"
done

INSTALLED="$(plugin_version)"
MAJOR_MINOR="${INSTALLED%.*}"
PATCH="${INSTALLED##*.}"
next_version() { echo "$MAJOR_MINOR.$((PATCH + $1))"; }

write_release() { # <version> <sha256>
  printf '{"version":"%s","download_url":"http://updates.test/divi5-mcp.zip","sha256":"%s","changelog":"Test update %s"}\n' "$1" "$2" "$1" > "$T/updates/divi5-mcp.json"
}

# Builds a copy of the plugin with another version number and publishes it on the update server.
publish_version() { # <version> [sha256 to announce instead of the real one]
  rm -rf "$T/next/divi5-mcp"
  cp -R "$ROOT/divi5-mcp" "$T/next/divi5-mcp"
  FILE="$T/next/divi5-mcp/divi5-mcp.php"
  sed -e "s/^ \* Version:[[:space:]]*[0-9.]*/ * Version: $1/" -e "s/define('DIVI5_MCP_VERSION', '[0-9.]*')/define('DIVI5_MCP_VERSION', '$1')/" "$FILE" > "$FILE.new" && mv "$FILE.new" "$FILE"
  make_zip "$T/updates/divi5-mcp.zip" "$T/next" || exit 2
  write_release "$1" "${2:-$(sha256_of "$T/updates/divi5-mcp.zip")}"
}

remove_stack() {
  docker rm -f $NAMES >/dev/null 2>&1
  docker network rm "$NET" >/dev/null 2>&1
}

cleanup() {
  if [ "$KEEP" -eq 1 ]; then
    echo "Stack kept (containers $NAMES); files in $T."
  else
    remove_stack
    rm -rf "$T"
  fi
}
trap cleanup EXIT

wp() {
  docker run --rm --network "$NET" --volumes-from divi5mcp-ut-wp -e WORDPRESS_DB_HOST=divi5mcp-ut-db -e WORDPRESS_DB_USER=wp \
    -e WORDPRESS_DB_PASSWORD=wp -e WORDPRESS_DB_NAME=wp --user 33:33 wordpress:cli wp "$@" 2>&1
}

check() { # <0 when it passed> <what> [detail]
  if [ "$1" -eq 0 ]; then echo "PASS  $2"; else FAILED=$((FAILED + 1)); echo "FAIL  $2"; [ -n "${3:-}" ] && echo "      $3"; fi
}
has() { printf '%s' "$1" | grep -q -F -- "$2"; }
current_version() { wp plugin get divi5-mcp --field=version | tail -n 1 | tr -d '[:space:]'; }
clear_cache() {
  wp transient delete divi5_mcp_release >/dev/null
  wp transient delete update_plugins --network >/dev/null
  wp eval-file /zips/refresh.php >/dev/null
}

remove_stack
docker network create "$NET" >/dev/null
docker run -d --name divi5mcp-ut-db --network "$NET" -e MARIADB_ROOT_PASSWORD=root -e MARIADB_DATABASE=wp -e MARIADB_USER=wp -e MARIADB_PASSWORD=wp mariadb:11 >/dev/null
docker run -d --name divi5mcp-ut-up --network "$NET" --network-alias updates.test -v "$(host_path "$T/updates"):/srv" php:8.3-cli php -S 0.0.0.0:80 -t /srv >/dev/null
docker run -d --name divi5mcp-ut-wp --network "$NET" -e WORDPRESS_DB_HOST=divi5mcp-ut-db -e WORDPRESS_DB_USER=wp -e WORDPRESS_DB_PASSWORD=wp -e WORDPRESS_DB_NAME=wp \
  -v "$(host_path "$T/zips"):/zips" -v "$(host_path "$T/mu"):/var/www/html/wp-content/mu-plugins" wordpress:latest >/dev/null

# Wait until WordPress has unpacked itself and the database answers.
READY=0
i=0
while [ "$i" -lt 40 ]; do
  i=$((i + 1))
  sleep 3
  OUT="$(wp core install --url=http://localhost --title=Test --admin_user=admin --admin_password=admin --admin_email=admin@example.test --skip-email)"
  if has "$OUT" 'installed successfully' || has "$OUT" 'already installed'; then READY=1; break; fi
done
[ "$READY" -eq 1 ] || { echo 'WordPress did not start.'; exit 2; }

wp plugin install /zips/installed.zip --activate >/dev/null
NOW="$(current_version)"
[ "$NOW" = "$INSTALLED" ]; check $? "the built zip installs as $INSTALLED" "$NOW"

V1="$(next_version 1)"
publish_version "$V1"
clear_cache
LIST="$(wp plugin list --name=divi5-mcp --fields=name,version,update,update_version --format=csv)"
has "$LIST" "divi5-mcp,$INSTALLED,available,$V1"; check $? "WordPress offers the update to $V1" "$LIST"

INFO="$(wp eval-file /zips/details.php)"
case "$INFO" in "$V1|"*"Test update $V1"*"|supported:yes") RC=0 ;; *) RC=1 ;; esac
check $RC 'the details window shows the version, the changelog and the supported plugins' "$INFO"

SCREEN="$(wp eval-file /zips/screen.php)"
has "$SCREEN" "Installed version: $INSTALLED" && has "$SCREEN" "Latest version: $V1" && has "$SCREEN" 'button:yes' && has "$SCREEN" 'row:Check for updates'
check $? 'the settings page shows both versions, an update button and the check link' "$SCREEN"

LATER="$(next_version 5)"
write_release "$LATER" "$(sha256_of "$T/updates/divi5-mcp.zip")"
STALE="$(wp eval-file /zips/stale.php)"
has "$STALE" "stored:$V1|seen:$LATER"; check $? "a release newer than WordPress's stored list shows up in wp-admin without a new check" "$STALE"
printf 'the release location is down' > "$T/updates/divi5-mcp.json"
OUTAGE="$(wp eval-file /zips/outage.php)"
has "$OUTAGE" "known:$LATER"; check $? 'a failed check keeps the release that was already known' "$OUTAGE"

publish_version "$V1" 0000000000000000000000000000000000000000000000000000000000000000
clear_cache
OUT="$(wp plugin update divi5-mcp)"
[ "$(current_version)" = "$INSTALLED" ] && has "$OUT" 'checksum'; check $? 'a download with a wrong checksum is refused' "$OUT"

publish_version "$V1"
clear_cache
OUT="$(wp plugin update divi5-mcp)"
[ "$(current_version)" = "$V1" ]; check $? "one-click update installs $V1" "$OUT"
ACTIVE="$(wp plugin is-active divi5-mcp)"; check $? 'the plugin is still active after the update' "$ACTIVE"
LIST="$(wp plugin list --name=divi5-mcp --fields=name,version,update --format=csv)"
has "$LIST" "divi5-mcp,$V1,none"; check $? 'no update is offered when the site is current' "$LIST"

SCREEN="$(wp eval-file /zips/screen.php)"
has "$SCREEN" 'This is the latest version' && has "$SCREEN" 'button:no'; check $? 'the settings page says the site is current after the update' "$SCREEN"

V2="$(next_version 2)"
publish_version "$V2"
wp plugin auto-updates enable divi5-mcp >/dev/null
clear_cache
wp option delete auto_updater.lock >/dev/null
OUT="$(docker exec -u 33 divi5mcp-ut-wp php /zips/auto-update.php 2>&1)"
[ "$(current_version)" = "$V2" ]; check $? "WordPress's automatic updater installs $V2 once auto-updates are enabled" "$OUT"

# The tool update_self without a zip: the AI installs the newest release itself.
# (The helper above runs the updater outside wp-cron, where WordPress leaves an updated plugin switched off.)
wp plugin activate divi5-mcp >/dev/null
V3="$(next_version 3)"
publish_version "$V3" 0000000000000000000000000000000000000000000000000000000000000000
clear_cache
OUT="$(docker exec -u 33 divi5mcp-ut-wp php /zips/mcp-update.php 2>&1)"
[ "$(current_version)" = "$V2" ] && has "$OUT" 'refused:' && has "$OUT" 'checksum'; check $? 'update_self refuses a release whose download has a wrong checksum' "$OUT"
publish_version "$V3"
clear_cache
OUT="$(docker exec -u 33 divi5mcp-ut-wp php /zips/mcp-update.php 2>&1)"
[ "$(current_version)" = "$V3" ] && has "$OUT" "preview:$V3|source:release|bound:release|updated:true|version:$V3"; check $? "update_self without a zip installs the newest release $V3" "$OUT"
ACTIVE="$(wp plugin is-active divi5-mcp)"; check $? 'the plugin is still active after update_self' "$ACTIVE"
OUT="$(docker exec -u 33 divi5mcp-ut-wp php /zips/mcp-update.php 2>&1)"
[ "$(current_version)" = "$V3" ] && has "$OUT" 'refused:Nothing to do'; check $? 'update_self says so when the site already runs the newest release' "$OUT"

publish_version "$(next_version 4)"
printf '{"version":"99.0.0","download_url":"http://updates.test/divi5-mcp.zip"}' > "$T/updates/divi5-mcp.json"
clear_cache
LIST="$(wp plugin list --name=divi5-mcp --fields=name,version,update --format=csv)"
has "$LIST" "divi5-mcp,$V3,none"; check $? 'a release file without a checksum is ignored' "$LIST"

if [ "$FAILED" -gt 0 ]; then echo "$FAILED check(s) failed."; exit 1; fi
echo 'All update checks passed.'
