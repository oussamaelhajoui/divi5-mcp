# Phase "gtm4wp", sourced by in-container.sh (uses and updates its RC): the real GTM4WP (Google Tag Manager for
# WordPress) from wordpress.org, then the tracking.gtm4wp.* scenarios (60-tracking.php). Needs internet.
# IT_GTM4WP_VERSION picks another release than the one the tools were written against.
echo
echo "[it] phase gtm4wp: installing GTM4WP from wordpress.org"
T_GTM=$(date +%s)
if wp plugin install duracelltomi-google-tag-manager --version="${IT_GTM4WP_VERSION:-2.1.1}" --activate >/dev/null 2>&1; then
  echo "[it] GTM4WP $(wp plugin get duracelltomi-google-tag-manager --field=version) active (took $(( $(date +%s) - T_GTM ))s)"
  # A first front-end request lets the plugin finish its own setup; then the log starts empty.
  wget -q -T 30 -O /dev/null --header="Host: localhost:8089" http://wordpress/ 2>/dev/null || true
  rm -f wp-content/debug.log
  RC_GTM=0
  IT_PHASE=gtm4wp php /it/runner.php "$@" || RC_GTM=$?
  if [ "$RC_GTM" -gt "$RC" ]; then RC=$RC_GTM; fi
  wp plugin deactivate duracelltomi-google-tag-manager >/dev/null 2>&1 || true
else
  echo "[it] SKIPPED: GTM4WP could not be installed (no network?). The tracking.gtm4wp.* scenarios did not run."
fi
