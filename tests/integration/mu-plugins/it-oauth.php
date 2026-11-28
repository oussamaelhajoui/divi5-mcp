<?php
/**
 * Plugin Name: OAuth client metadata fixture (integration tests)
 * Description: Test-only, behind the option it_oauth_documents (absent by default; 93-oauth-admin.php sets it).
 *
 * The stack cannot reach a public https host, so a client metadata document cannot really be fetched. With the option
 * set to a map {host: {ip: "...", status: 200, body: "..."}}:
 * - the plugin's name lookup for such a host answers the given address (the plugin consults the filter
 *   divi5_mcp_oauth_resolve only when DIVI5_MCP_TESTING is defined, see fake-divi.php);
 * - a request to https://<host>/... is answered from the map instead of leaving the stack, and counted in the option
 *   it_oauth_fetches, so a scenario can prove that a refused address was never requested.
 */
if (!defined('ABSPATH')) {
    return;
}

// With the option it_oauth_early_user set, the current user is asked for while plugins are still loading, before
// WordPress can build REST URLs, as some plugins do. A bearer token must still log in (and only on the MCP route).
add_action('plugins_loaded', function () {
    if (get_option('it_oauth_early_user')) {
        get_current_user_id();
    }
}, 1);

// With the option it_oauth_probe set, the user WordPress sees on init and on wp_loaded (before the request is parsed)
// is written to the option it_oauth_probe_seen for requests that carry a bearer token.
foreach (['init', 'wp_loaded'] as $it_oauth_hook) {
    add_action($it_oauth_hook, function () use ($it_oauth_hook) {
        $header = isset($_SERVER['HTTP_AUTHORIZATION']) ? (string) $_SERVER['HTTP_AUTHORIZATION'] : '';
        if (stripos($header, 'Bearer ') === 0 && get_option('it_oauth_probe')) {
            $seen = (array) get_option('it_oauth_probe_seen', []);
            $seen[$it_oauth_hook] = get_current_user_id();
            update_option('it_oauth_probe_seen', $seen, false);
        }
    }, 99);
}

// A document answered by this fixture counts as fetched over a pinned connection, unless its entry says "unpinned"
// (what happens when WordPress uses another HTTP transport than cURL).
add_filter('divi5_mcp_oauth_pinned', function ($pinned, $host) {
    $map = get_option('it_oauth_documents');
    if (is_array($map) && isset($map[$host])) {
        return empty($map[$host]['unpinned']);
    }
    return $pinned;
}, 10, 2);

add_filter('divi5_mcp_oauth_resolve', function ($addresses, $host) {
    $map = get_option('it_oauth_documents');
    if (is_array($map) && isset($map[$host]['ip'])) {
        return [(string) $map[$host]['ip']];
    }
    return $addresses;
}, 10, 2);

add_filter('pre_http_request', function ($pre, $args, $url) {
    $map = get_option('it_oauth_documents');
    $host = strtolower((string) parse_url((string) $url, PHP_URL_HOST));
    if ($pre !== false || !is_array($map) || !isset($map[$host])) {
        return $pre;
    }
    update_option('it_oauth_fetches', (int) get_option('it_oauth_fetches', 0) + 1, false);
    return [
        'headers' => [],
        'body' => (string) ($map[$host]['body'] ?? ''),
        'response' => ['code' => (int) ($map[$host]['status'] ?? 200), 'message' => 'OK'],
        'cookies' => [],
        'filename' => null,
    ];
}, 5, 3);
