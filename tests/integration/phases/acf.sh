# Phase "acf", sourced by in-container.sh (uses and updates its RC): the real Advanced Custom Fields plugin
# (advanced-custom-fields) from wordpress.org, then the acf.* scenarios (68-acf.php); after that the same scenarios
# against the real Secure Custom Fields plugin (secure-custom-fields). The two cannot be active together. Needs internet.
for ACF_SLUG in advanced-custom-fields secure-custom-fields; do
  echo
  echo "[it] phase acf: installing $ACF_SLUG from wordpress.org"
  T_ACF=$(date +%s)
  if wp plugin install "$ACF_SLUG" --activate >/dev/null 2>&1; then
    echo "[it] $ACF_SLUG $(wp plugin get "$ACF_SLUG" --field=version) active (took $(( $(date +%s) - T_ACF ))s)"
    # A first front-end request lets the plugin finish its activation; then the log starts empty.
    wget -q -T 30 -O /dev/null --header="Host: localhost:8089" http://wordpress/ 2>/dev/null || true
    rm -f wp-content/debug.log
    RC_ACF=0
    IT_PHASE=acf php /it/runner.php "$@" || RC_ACF=$?
    if [ "$RC_ACF" -gt "$RC" ]; then RC=$RC_ACF; fi
    wp plugin deactivate "$ACF_SLUG" >/dev/null 2>&1 || true
  else
    echo "[it] SKIPPED: $ACF_SLUG could not be installed (no network?). The acf.* scenarios did not run against it."
  fi
done
