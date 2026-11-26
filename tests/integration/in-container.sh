#!/bin/sh
# Runs inside the wordpress:cli container: wait for WordPress, install it, load the fixtures, run the scenarios.
# Usage: sh /it/in-container.sh [filter]        (IT_AIOSEO=0 skips phase 2, the real All in One SEO plugin)
set -e
cd /var/www/html

START=$(date +%s)
echo "[it] waiting for the database and the web server"
i=0
until [ -f wp-config.php ] && wget -q -T 2 -O /dev/null http://wordpress/wp-includes/images/blank.gif 2>/dev/null && wp db check >/dev/null 2>&1; do
  i=$((i + 1))
  if [ "$i" -gt 120 ]; then echo "[it] WordPress did not come up in time" >&2; exit 2; fi
  sleep 1
done

echo "[it] installing WordPress"
wp core install --url=http://localhost:8089 --title="Divi5 MCP IT" --admin_user=admin --admin_password="$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')" --admin_email=admin@example.test --skip-email >/dev/null
wp rewrite structure "/%postname%/" --hard >/dev/null 2>&1
wp option update blogdescription "Integration test site" >/dev/null
# A writable copy of the read-only plugin source (see docker-compose.yml); update_self renames this folder.
rm -rf wp-content/plugins/divi5-mcp wp-content/upgrade/divi5-mcp-*
cp -R /plugin-src wp-content/plugins/divi5-mcp
wp plugin activate divi5-mcp >/dev/null
wp eval-file /it/setup.php

echo "[it] setup took $(( $(date +%s) - START ))s"

# Phase 1: everything that runs without All in One SEO (its absence is itself tested).
RC=0
php /it/runner.php "$@" || RC=$?

# Phase 2: the same site with the real All in One SEO plugin (official wordpress.org release; needs internet).
if [ "${IT_AIOSEO:-1}" != "0" ] && [ "$RC" -le 1 ]; then
  echo
  echo "[it] phase 2: installing All in One SEO from wordpress.org"
  T2=$(date +%s)
  if wp plugin install all-in-one-seo-pack --activate >/dev/null 2>&1; then
    echo "[it] All in One SEO $(wp plugin get all-in-one-seo-pack --field=version) active (install took $(( $(date +%s) - T2 ))s)"
    RC2=0
    IT_PHASE=aioseo php /it/runner.php "$@" || RC2=$?
    if [ "$RC2" -gt "$RC" ]; then RC=$RC2; fi
  else
    echo "[it] SKIPPED: All in One SEO could not be installed (no network?). The aioseo.* scenarios did not run."
  fi
fi
# Phase 3: the real TranslatePress (free, official wordpress.org release; needs internet). All in One SEO is switched off
# first so the debug-log check of this phase only sees TranslatePress and this plugin.
if [ "${IT_TRP:-1}" != "0" ] && [ "$RC" -le 1 ]; then
  echo
  echo "[it] phase 3: installing TranslatePress from wordpress.org"
  T3=$(date +%s)
  wp plugin deactivate all-in-one-seo-pack >/dev/null 2>&1 || true
  if wp plugin install translatepress-multilingual --activate >/dev/null 2>&1; then
    echo "[it] TranslatePress $(wp plugin get translatepress-multilingual --field=version) active (install took $(( $(date +%s) - T3 ))s)"
    # A first front-end request lets TranslatePress finish its own setup; then the log starts empty.
    wget -q -T 30 -O /dev/null --header="Host: localhost:8089" http://wordpress/ 2>/dev/null || true
    rm -f wp-content/debug.log
    RC3=0
    IT_PHASE=translatepress php /it/runner.php "$@" || RC3=$?
    if [ "$RC3" -gt "$RC" ]; then RC=$RC3; fi
    wp plugin deactivate translatepress-multilingual >/dev/null 2>&1 || true
  else
    echo "[it] SKIPPED: TranslatePress could not be installed (no network?). The trp.* scenarios did not run."
  fi
fi

# Phase siteground: the real SiteGround plugins (phase-siteground.sh).
if [ "${IT_SITEGROUND:-1}" != "0" ] && [ "$RC" -le 1 ]; then . /it/phase-siteground.sh; fi
# Further phases with real plugins: every phases/*.sh is sourced in name order, like phase-siteground.sh (it installs
# its plugins, runs its scenarios with IT_PHASE=<name>, raises RC and deactivates its plugins again). IT_PHASES limits
# the run to the named phases (space separated, file names without .sh); IT_PHASES=none skips them all.
for PHASE_FILE in /it/phases/*.sh; do
  [ -f "$PHASE_FILE" ] || continue
  PHASE_NAME=$(basename "$PHASE_FILE" .sh)
  if [ -n "${IT_PHASES:-}" ]; then
    case " $IT_PHASES " in *" $PHASE_NAME "*) ;; *) continue ;; esac
  fi
  if [ "$RC" -le 1 ]; then . "$PHASE_FILE"; fi
done
# The copy must be back to the source after scenario 26 (the host folder itself is mounted read-only).
if ! diff -r -q /plugin-src wp-content/plugins/divi5-mcp >/dev/null 2>&1; then
  echo "[it] FAILED: wp-content/plugins/divi5-mcp differs from the plugin source after the run:"
  diff -r -q /plugin-src wp-content/plugins/divi5-mcp | head -20
  RC=1
else
  echo "[it] the plugin copy matches the source"
fi
exit "$RC"
