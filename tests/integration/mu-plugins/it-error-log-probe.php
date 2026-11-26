<?php
/**
 * Test-only switches for 33-error-log.php:
 * - option it_notice_probe: a PHP warning is raised whenever the plugin makes a loopback request (inside a tool call),
 *   so the scenario can check php_notices in the tool result.
 * - option it_error_log_outside: this request's PHP error_log points outside the WordPress folder (/tmp), so the
 *   scenario can check that get_error_log refuses to read it.
 */
if (!defined('ABSPATH')) {
    return;
}

add_filter('divi5_mcp_loopback_urls', function ($urls) {
    if (get_option('it_notice_probe')) {
        trigger_error('it-notice-probe raised for owner@example.test with password=hunter2', E_USER_WARNING);
    }
    return $urls;
}, 5);

if (get_option('it_error_log_outside')) {
    ini_set('error_log', '/tmp/it-outside-php.log');
}
