# Phase "sitekit", sourced by in-container.sh (uses and updates its RC): the real Site Kit by Google from wordpress.org
# together with the real GTM4WP (the duplicate-tag audit needs both), then the tracking.sitekit.* scenarios
# (60-tracking.php). Site Kit cannot be connected to a Google account here: the scenarios test the unconnected state
# and a connected state seeded through Site Kit's own storage classes. Needs internet.
# IT_SITEKIT_VERSION / IT_GTM4WP_VERSION pick other releases than the ones the tools were written against.
echo
echo "[it] phase sitekit: installing Site Kit by Google and GTM4WP from wordpress.org"
T_SK=$(date +%s)
if wp plugin install google-site-kit --version="${IT_SITEKIT_VERSION:-1.192.0}" --activate >/dev/null 2>&1 \
  && { wp plugin is-installed duracelltomi-google-tag-manager || wp plugin install duracelltomi-google-tag-manager --version="${IT_GTM4WP_VERSION:-2.1.1}" >/dev/null 2>&1; } \
  && wp plugin activate duracelltomi-google-tag-manager >/dev/null 2>&1; then
  echo "[it] Site Kit $(wp plugin get google-site-kit --field=version) and GTM4WP $(wp plugin get duracelltomi-google-tag-manager --field=version) active (took $(( $(date +%s) - T_SK ))s)"
  wget -q -T 30 -O /dev/null --header="Host: localhost:8089" http://wordpress/ 2>/dev/null || true
  rm -f wp-content/debug.log
  RC_SK=0
  IT_PHASE=sitekit php /it/runner.php "$@" || RC_SK=$?
  if [ "$RC_SK" -gt "$RC" ]; then RC=$RC_SK; fi
  wp plugin deactivate google-site-kit duracelltomi-google-tag-manager >/dev/null 2>&1 || true
else
  echo "[it] SKIPPED: Site Kit or GTM4WP could not be installed (no network?). The tracking.sitekit.* scenarios did not run."
  wp plugin deactivate google-site-kit duracelltomi-google-tag-manager >/dev/null 2>&1 || true
fi
