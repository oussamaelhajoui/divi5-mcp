<?php
/**
 * Plugin Name: Admin tools fixture (integration tests)
 * Description: Test-only switches for the admin.* scenarios (24-admin.php).
 *
 * - Mail is never sent: pre_wp_mail short-circuits wp_mail() and counts the messages in the option it_admin_mails
 *   (no mail transport exists in the stack, and a failing mail() would write to the debug log).
 * - The plugin tools' loopback health check reaches the site at http://localhost (port 80 inside the web container)
 *   instead of the host-mapped http://localhost:8089, which does not exist inside the container.
 */
if (!defined('ABSPATH')) {
    return;
}

add_filter('pre_wp_mail', function ($short, $atts) {
    update_option('it_admin_mails', (int) get_option('it_admin_mails', 0) + 1, false);
    return true;
}, 10, 2);

// The hourly limit of dangerous calls (20) would stop the admin.* scenarios; only admin.hourly_limit sets it back to
// 20 through this option. The plugin honours the filter only when DIVI5_MCP_TESTING is defined (fake-divi.php).
add_filter('divi5_mcp_dangerous_per_hour', function ($limit) {
    return (int) get_option('it_dangerous_per_hour', 1000);
});

// The daily cap of non-dangerous audit rows per user (5000); admin.log_cap lowers it through this option.
add_filter('divi5_mcp_daily_log_cap', function ($cap) {
    return (int) get_option('it_log_cap', $cap);
});

add_filter('divi5_mcp_loopback_urls', function ($urls) {
    $out = [];
    foreach ((array) $urls as $url) {
        $out[] = str_replace('://localhost:8089', '://localhost', (string) $url);
    }
    return $out;
});
