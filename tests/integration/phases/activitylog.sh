# Phase "activitylog", sourced by in-container.sh (uses and updates its RC): the real WP Activity Log
# (wp-security-audit-log) from wordpress.org, then the activitylog.* scenarios (42-activitylog.php). Needs internet.
echo
echo "[it] phase activitylog: installing WP Activity Log from wordpress.org"
TP=$(date +%s)
if wp plugin install wp-security-audit-log --activate >/dev/null 2>&1; then
  echo "[it] WP Activity Log $(wp plugin get wp-security-audit-log --field=version) active (took $(( $(date +%s) - TP ))s)"
  # A first request lets the plugin create its tables and finish its own setup; then the log starts empty.
  wget -q -T 30 -O /dev/null --header="Host: localhost:8089" http://wordpress/ 2>/dev/null || true
  rm -f wp-content/debug.log
  RCP=0
  IT_PHASE=activitylog php /it/runner.php "$@" || RCP=$?
  if [ "$RCP" -gt "$RC" ]; then RC=$RCP; fi
  wp plugin deactivate wp-security-audit-log >/dev/null 2>&1 || true
else
  echo "[it] SKIPPED: WP Activity Log could not be installed (no network?). The activitylog.* scenarios did not run."
fi
