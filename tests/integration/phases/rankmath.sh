# Phase "rankmath", sourced by in-container.sh (uses and updates its RC): the real Rank Math from wordpress.org, then
# the rankmath.* scenarios (70-rankmath-seo.php, 71-rankmath-settings.php). Needs internet. Only one SEO plugin is
# active at a time.
echo
echo "[it] phase rankmath: installing Rank Math from wordpress.org"
TR=$(date +%s)
wp plugin deactivate all-in-one-seo-pack wordpress-seo >/dev/null 2>&1 || true
if wp plugin install seo-by-rank-math --activate >/dev/null 2>&1; then
  echo "[it] Rank Math $(wp plugin get seo-by-rank-math --field=version) active (took $(( $(date +%s) - TR ))s)"
  # A fresh Rank Math does nothing until its welcome screen is answered. This is what its "Skip" button stores; the
  # scenario rankmath.not_set_up_is_reported removes it for a moment to test the state before that choice.
  wp option add rank_math_registration_skip 1 >/dev/null 2>&1 || wp option update rank_math_registration_skip 1 >/dev/null
  # A first front-end request lets Rank Math finish its own setup; then the log starts empty.
  wget -q -T 30 -O /dev/null --header="Host: localhost:8089" http://wordpress/ 2>/dev/null || true
  rm -f wp-content/debug.log
  RCR=0
  IT_PHASE=rankmath php /it/runner.php "$@" || RCR=$?
  if [ "$RCR" -gt "$RC" ]; then RC=$RCR; fi
  wp plugin deactivate seo-by-rank-math >/dev/null 2>&1 || true
else
  echo "[it] SKIPPED: Rank Math could not be installed (no network?). The rankmath.* scenarios did not run."
fi
