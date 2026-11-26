# Phase "yoast", sourced by in-container.sh (uses and updates its RC): the real Yoast SEO from wordpress.org, then the
# yoast.* scenarios (60-yoast-seo.php, 61-yoast-settings.php). Rank Math is installed but NOT activated: the conflict
# scenario switches it on for a moment. Needs internet. Only one SEO plugin is active at a time.
echo
echo "[it] phase yoast: installing Yoast SEO from wordpress.org"
TY=$(date +%s)
wp plugin deactivate all-in-one-seo-pack seo-by-rank-math >/dev/null 2>&1 || true
if wp plugin install wordpress-seo --activate >/dev/null 2>&1 && wp plugin install seo-by-rank-math >/dev/null 2>&1; then
  echo "[it] Yoast SEO $(wp plugin get wordpress-seo --field=version) active, Rank Math $(wp plugin get seo-by-rank-math --field=version) installed (took $(( $(date +%s) - TY ))s)"
  # A first front-end request lets Yoast finish its own setup; then the log starts empty.
  wget -q -T 30 -O /dev/null --header="Host: localhost:8089" http://wordpress/ 2>/dev/null || true
  rm -f wp-content/debug.log
  RCY=0
  IT_PHASE=yoast php /it/runner.php "$@" || RCY=$?
  if [ "$RCY" -gt "$RC" ]; then RC=$RCY; fi
  wp plugin deactivate seo-by-rank-math wordpress-seo >/dev/null 2>&1 || true
else
  echo "[it] SKIPPED: Yoast SEO could not be installed (no network?). The yoast.* scenarios did not run."
fi
