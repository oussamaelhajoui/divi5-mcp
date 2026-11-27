# Phase "wordfence", sourced by in-container.sh (uses and updates its RC): the real Wordfence Security from
# wordpress.org, then the wordfence.* scenarios (60-wordfence.php). Needs internet for the download only: while the
# plugin is active, mu-plugins/it-wordfence.php keeps it from calling the Wordfence servers (the site has no licence and
# does not register one). The firewall runs with basic protection: "optimizing" it edits .htaccess / .user.ini and is
# not done here.
echo
echo "[it] phase wordfence: installing Wordfence Security from wordpress.org"
TWF=$(date +%s)
wp option update it_wordfence_offline on >/dev/null
if wp plugin install wordfence --activate >/dev/null 2>&1; then
  # Wordfence switches WordPress application passwords off by default, and that is how the scenarios (and every MCP
  # client) log in. The owner's step, done here with the plugin's own config class; the scenarios test the default too.
  wp eval 'wfConfig::set("loginSec_disableApplicationPasswords", 0);' >/dev/null 2>&1
  echo "[it] Wordfence $(wp plugin get wordfence --field=version) active (took $(( $(date +%s) - TWF ))s)"
  RCWF=0
  IT_PHASE=wordfence php /it/runner.php "$@" || RCWF=$?
  if [ "$RCWF" -gt "$RC" ]; then RC=$RCWF; fi
  wp plugin deactivate wordfence >/dev/null 2>&1 || true
else
  echo "[it] SKIPPED: Wordfence could not be installed (no network?). The wordfence.* scenarios did not run."
fi
wp option update it_wordfence_offline off >/dev/null
