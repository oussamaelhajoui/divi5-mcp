<?php
/**
 * Plugin Name: Loopback host fixture (integration tests)
 * Description: Test-only, behind the option it_loopback_host (off by default; 60-redirects.php switches it on).
 *
 * The plugin's loopback requests reach the site as http://localhost (see fake-admin.php), so WordPress sees the host
 * "localhost" instead of the site's own "localhost:8089" and answers every page with a canonical redirect. With the
 * option on, those requests carry the site's real Host header, as a loopback request on a live site does.
 */
if (!defined('ABSPATH')) {
    return;
}

add_filter('http_request_args', function ($args, $url) {
    if (get_option('it_loopback_host') === '1' && strpos((string) $url, 'http://localhost/') === 0) {
        $args['headers'] = isset($args['headers']) && is_array($args['headers']) ? $args['headers'] : [];
        $args['headers']['Host'] = 'localhost:8089';
    }
    return $args;
}, 10, 2);
