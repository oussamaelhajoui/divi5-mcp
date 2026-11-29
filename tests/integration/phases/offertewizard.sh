# Phase "offertewizard", sourced by in-container.sh (uses and updates its RC): the real Offerte Wizard plugin, then the
# offerte.* scenarios (77-offerte.php, 78-offerte-audit.php, 79-offerte-requests.php). The plugin is not on
# wordpress.org: it is installed from the zip of its latest public GitHub release (no credentials needed). GTM4WP from
# wordpress.org is added when it can be installed: the "container loaded twice" checks need a second loader, and say
# so when it is missing. Needs internet. IT_OFFERTE_ZIP picks another zip (an address or a path inside the container).
echo
echo "[it] phase offertewizard: installing Offerte Wizard from its GitHub release"
T_OW=$(date +%s)
OW_ZIP="${IT_OFFERTE_ZIP:-https://github.com/oussamaelhajoui/wp-offerte-wizard/releases/latest/download/offerte-wizard.zip}"
if wp plugin install "$OW_ZIP" --activate >/dev/null 2>&1; then
  echo "[it] Offerte Wizard $(wp plugin get offerte-wizard --field=version) active (took $(( $(date +%s) - T_OW ))s)"
  if { wp plugin is-installed duracelltomi-google-tag-manager || wp plugin install duracelltomi-google-tag-manager --version="${IT_GTM4WP_VERSION:-2.1.1}" >/dev/null 2>&1; } \
    && wp plugin activate duracelltomi-google-tag-manager >/dev/null 2>&1; then
    echo "[it] GTM4WP $(wp plugin get duracelltomi-google-tag-manager --field=version) active as the second container loader"
  else
    echo "[it] GTM4WP could not be installed: the checks that need a second container loader are skipped"
  fi
  # A first front-end request lets the plugins finish their own setup; then the log starts empty.
  wget -q -T 30 -O /dev/null --header="Host: localhost:8089" http://wordpress/ 2>/dev/null || true
  rm -f wp-content/debug.log
  RC_OW=0
  IT_PHASE=offertewizard php /it/runner.php "$@" || RC_OW=$?
  if [ "$RC_OW" -gt "$RC" ]; then RC=$RC_OW; fi
  wp plugin deactivate offerte-wizard duracelltomi-google-tag-manager >/dev/null 2>&1 || true
else
  echo "[it] SKIPPED: Offerte Wizard could not be installed (no network?). The offerte.* scenarios did not run."
fi
