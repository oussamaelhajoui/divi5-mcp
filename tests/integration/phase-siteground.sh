# Phase "siteground", sourced by in-container.sh (uses and updates its RC): the real SiteGround Speed Optimizer and
# Security Optimizer from wordpress.org, then the siteground.* scenarios (28-siteground.php). The stack is not SiteGround
# hosting, so settings that need it must be refused there. Needs internet; IT_SITEGROUND=0 skips the phase.
echo
echo "[it] phase siteground: installing Speed Optimizer and Security Optimizer from wordpress.org"
T3=$(date +%s)
# The fake purge functions in mu-plugins/fake-integrations.php would collide with the real plugin's functions.
wp option update it_fake_sg off >/dev/null
if wp plugin install sg-cachepress sg-security --activate >/dev/null 2>&1; then
  echo "[it] Speed Optimizer $(wp plugin get sg-cachepress --field=version) and Security Optimizer $(wp plugin get sg-security --field=version) active (took $(( $(date +%s) - T3 ))s)"
  RC3=0
  IT_PHASE=siteground php /it/runner.php "$@" || RC3=$?
  if [ "$RC3" -gt "$RC" ]; then RC=$RC3; fi
  wp plugin deactivate sg-security sg-cachepress >/dev/null 2>&1 || true
else
  echo "[it] SKIPPED: the SiteGround plugins could not be installed (no network?). The siteground.* scenarios did not run."
fi
wp option update it_fake_sg on >/dev/null
