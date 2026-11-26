# Phase "redirects", sourced by in-container.sh (uses and updates its RC): the real 301 Redirects plugin
# (eps-301-redirects) from wordpress.org, then the redirects.* scenarios (60-redirects.php). Needs internet.
echo
echo "[it] phase redirects: installing 301 Redirects from wordpress.org"
T_REDIR=$(date +%s)
if wp plugin install eps-301-redirects --activate >/dev/null 2>&1; then
  echo "[it] 301 Redirects $(wp plugin get eps-301-redirects --field=version) active (took $(( $(date +%s) - T_REDIR ))s)"
  # Lines from installing and activating the plugin are not ours: the log starts empty.
  rm -f wp-content/debug.log
  RC_REDIR=0
  IT_PHASE=redirects php /it/runner.php "$@" || RC_REDIR=$?
  if [ "$RC_REDIR" -gt "$RC" ]; then RC=$RC_REDIR; fi
  wp plugin deactivate eps-301-redirects >/dev/null 2>&1 || true
else
  echo "[it] SKIPPED: 301 Redirects could not be installed (no network?). The redirects.* scenarios did not run."
fi
