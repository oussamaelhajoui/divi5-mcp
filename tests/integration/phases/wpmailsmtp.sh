# Phase "wpmailsmtp", sourced by in-container.sh (uses and updates its RC): the real WP Mail SMTP from wordpress.org,
# then the wpmailsmtp.* scenarios (41-wpmailsmtp.php). Every e-mail is caught by mu-plugins/it-mail-activitylog.php
# (option it_mail_capture), so nothing leaves the container. Needs internet.
echo
echo "[it] phase wpmailsmtp: installing WP Mail SMTP from wordpress.org"
TP=$(date +%s)
wp option update it_mail_capture on >/dev/null
if wp plugin install wp-mail-smtp --activate >/dev/null 2>&1; then
  echo "[it] WP Mail SMTP $(wp plugin get wp-mail-smtp --field=version) active (took $(( $(date +%s) - TP ))s)"
  # A first request lets the plugin finish its own setup; then the log starts empty.
  wget -q -T 30 -O /dev/null --header="Host: localhost:8089" http://wordpress/ 2>/dev/null || true
  rm -f wp-content/debug.log
  RCP=0
  IT_PHASE=wpmailsmtp php /it/runner.php "$@" || RCP=$?
  if [ "$RCP" -gt "$RC" ]; then RC=$RCP; fi
  wp plugin deactivate wp-mail-smtp >/dev/null 2>&1 || true
else
  echo "[it] SKIPPED: WP Mail SMTP could not be installed (no network?). The wpmailsmtp.* scenarios did not run."
fi
wp option delete it_mail_capture >/dev/null 2>&1 || true
wp option delete it_wpms_constants >/dev/null 2>&1 || true
wp option delete it_mail_captured >/dev/null 2>&1 || true
