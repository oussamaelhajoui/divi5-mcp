<?php
// What wp-cron does twice a day, limited to plugins. Runs inside the web container: after updating an active plugin
// WordPress requests the site itself and puts the old version back when that request fails.
$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
add_filter('automatic_updater_disabled', '__return_false');
add_filter('auto_update_core', '__return_false');
add_filter('auto_update_theme', '__return_false');
add_filter('auto_update_translation', '__return_false');
$updater = new WP_Automatic_Updater();
$updates = get_site_transient('update_plugins');
$item = $updates->response['divi5-mcp/divi5-mcp.php'] ?? null;
echo 'offered: ' . ($item ? $item->new_version : 'nothing') . '; enabled for: ' . implode(',', (array) get_site_option('auto_update_plugins', []));
echo '; disabled: ' . var_export($updater->is_disabled(), true) . '; should update: ' . var_export($item ? $updater->should_update('plugin', $item, WP_PLUGIN_DIR) : null, true) . "
";
$updater->run();
