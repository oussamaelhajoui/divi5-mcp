<?php
// WordPress's own list of updates is up to 12 hours old; the plugin's release cache (1 hour) has just expired.
require_once ABSPATH . 'wp-admin/includes/admin.php';
set_current_screen('plugins');
delete_transient('divi5_mcp_release');
$file = Divi5Mcp\Wp\Updater::basename();
$stored = get_site_option('_site_transient_update_plugins');
$seen = get_site_transient('update_plugins');
echo 'stored:' . ($stored->response[$file]->new_version ?? 'none') . '|seen:' . ($seen->response[$file]->new_version ?? 'none');
