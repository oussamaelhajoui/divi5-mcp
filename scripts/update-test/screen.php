<?php
// The update block of the settings page and the link in the Plugins list, as an administrator sees them.
wp_set_current_user(1);
ob_start();
Divi5Mcp\Wp\Updater::render();
$block = (string) ob_get_clean();
$links = apply_filters('plugin_action_links_' . Divi5Mcp\Wp\Updater::basename(), []);
echo wp_strip_all_tags($block) . '|button:' . (strpos($block, 'action=upgrade-plugin') !== false ? 'yes' : 'no') . '|row:' . wp_strip_all_tags(implode(' ', $links));
