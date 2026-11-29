<?php
require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
$info = plugins_api('plugin_information', ['slug' => 'divi5-mcp']);
echo is_wp_error($info) ? 'error' : $info->version . '|' . wp_strip_all_tags($info->sections['changelog'])
    . '|supported:' . (strpos((string) ($info->sections['supported_plugins'] ?? ''), 'TranslatePress') !== false ? 'yes' : 'no');
