<?php
/**
 * Plugin Name: Wordfence offline switch (integration tests)
 * Description: With the option it_wordfence_offline = on (phases/wordfence.sh; off by default), the real Wordfence
 * plugin never reaches the Wordfence servers, and its requests to this site itself work inside the container.
 *
 * - Requests to *.wordfence.com get an error instead of leaving the stack: the test site has no licence and must not
 *   register one, and the answers of a remote service would make the scenarios depend on the network.
 * - Wordfence starts a scan by calling admin-ajax.php on the site address (http://localhost:8089, the host-mapped
 *   port, which does not exist inside the web container): those calls are sent to http://localhost instead.
 */
if (!defined('ABSPATH')) {
    return;
}

add_filter('pre_http_request', function ($pre, $args, $url) {
    if ($pre !== false || get_option('it_wordfence_offline', 'off') !== 'on') {
        return $pre;
    }
    $url = (string) $url;
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    if ($host === 'wordfence.com' || substr($host, -14) === '.wordfence.com') {
        return new WP_Error('it_wordfence_offline', 'the integration test does not call the Wordfence servers');
    }
    if (strpos($url, '://localhost:8089/wp-admin/admin-ajax.php?action=wordfence_') !== false) {
        $args['headers'] = array_merge(is_array($args['headers'] ?? null) ? $args['headers'] : [], ['Host' => 'localhost:8089']);
        return wp_remote_request(str_replace('://localhost:8089/', '://localhost/', $url), $args);
    }
    return $pre;
}, 5, 3);
