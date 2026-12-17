# Phase "elho", sourced by in-container.sh (uses and updates its RC): the real plugin "Elho Modules for Divi 5", then
# the elho.* scenarios (85-elho-settings.php, 87-elho-quotes.php). The plugin's repository is private, so nothing is
# downloaded: the phase installs the plugin's zip from a local file and is skipped without it.
#   IT_ELHO_ZIP   path of the zip inside this container (absolute, or relative to /it = tests/integration).
#                 Default: local/elho-divi5-modules.zip, that is tests/integration/local/elho-divi5-modules.zip on the
#                 host (the folder is ignored by git). run.ps1 and run.sh pass only their own variables on, so copy
#                 the zip there, or run the cli container by hand with -e IT_ELHO_ZIP=...
# The stack runs a fake Divi. The plugin's page settings and its settings screen work without Divi's runtime; its quote
# form, the request table and its modules need Divi 5 itself (their classes implement Divi interfaces), so 87 creates
# the table with the plugin's own columns and the modules are covered by mu-plugins/fake-third-party-modules.php.
# Yoast SEO from wordpress.org is installed, not activated, when there is a network: one scenario switches it on to see
# who prints the SEO tags, and says so when it is missing.
echo
ELHO_ZIP="${IT_ELHO_ZIP:-local/elho-divi5-modules.zip}"
case "$ELHO_ZIP" in /*) ;; *) ELHO_ZIP="/it/$ELHO_ZIP" ;; esac
echo "[it] phase elho: installing Elho Modules for Divi 5 from $ELHO_ZIP"
T_ELHO=$(date +%s)
wp plugin deactivate all-in-one-seo-pack wordpress-seo seo-by-rank-math >/dev/null 2>&1 || true
if [ -f "$ELHO_ZIP" ] && wp plugin install "$ELHO_ZIP" --activate >/dev/null 2>&1 && wp plugin is-active elho-divi5-modules; then
  echo "[it] Elho Modules for Divi 5 $(wp plugin get elho-divi5-modules --field=version) active (took $(( $(date +%s) - T_ELHO ))s)"
  if wp plugin is-installed wordpress-seo || wp plugin install wordpress-seo >/dev/null 2>&1; then
    echo "[it] Yoast SEO $(wp plugin get wordpress-seo --field=version) installed (inactive) for the SEO overlap scenario"
  else
    echo "[it] Yoast SEO could not be installed: the scenario with a real SEO plugin is skipped"
  fi
  # A first front-end request lets the plugin finish its own setup; then the log starts empty.
  wget -q -T 30 -O /dev/null --header="Host: localhost:8089" http://wordpress/ 2>/dev/null || true
  rm -f wp-content/debug.log
  RC_ELHO=0
  IT_PHASE=elho php /it/runner.php "$@" || RC_ELHO=$?
  if [ "$RC_ELHO" -gt "$RC" ]; then RC=$RC_ELHO; fi
  wp plugin deactivate wordpress-seo elho-divi5-modules >/dev/null 2>&1 || true
else
  echo "[it] SKIPPED: Elho Modules for Divi 5 could not be installed (no zip at $ELHO_ZIP; it is not downloaded). The elho.* scenarios did not run."
fi
