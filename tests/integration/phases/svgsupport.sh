# Phase "svgsupport", sourced by in-container.sh (uses and updates its RC): the real SVG Support plugin (svg-support)
# from wordpress.org, then the svgsupport.* scenarios (61-svgsupport.php). Needs internet.
echo
echo "[it] phase svgsupport: installing SVG Support from wordpress.org"
T_SVG=$(date +%s)
# The stand-in SVG "plugin" of scenario 20 must be off: SVG Support itself has to allow the upload.
wp option delete it_svg_mime >/dev/null 2>&1 || true
wp option delete it_svg_prefilter >/dev/null 2>&1 || true
if wp plugin install svg-support --activate >/dev/null 2>&1; then
  echo "[it] SVG Support $(wp plugin get svg-support --field=version) active (took $(( $(date +%s) - T_SVG ))s)"
  # A first front-end request lets the plugin write its default settings; then the log starts empty.
  wget -q -T 30 -O /dev/null --header="Host: localhost:8089" http://wordpress/ 2>/dev/null || true
  rm -f wp-content/debug.log
  RC_SVG=0
  IT_PHASE=svgsupport php /it/runner.php "$@" || RC_SVG=$?
  if [ "$RC_SVG" -gt "$RC" ]; then RC=$RC_SVG; fi
  wp plugin deactivate svg-support >/dev/null 2>&1 || true
else
  echo "[it] SKIPPED: SVG Support could not be installed (no network?). The svgsupport.* scenarios did not run."
fi
