<?php
/**
 * Plugin Name: Tracking fixture (integration tests)
 * Description: Test-only switches for the tracking.* scenarios (60-tracking.php). Everything is off by default.
 *
 * - option it_tracking_env = on: Site Kit may print its tags on this stack. Site Kit only prints on the environment
 *   type "production" and the stack is "local"; this uses Site Kit's own filter for that.
 * - option it_tracking_consent = on: defines the constant an active Complianz plugin defines, so the audit sees a
 *   consent plugin without installing one.
 * - option it_tracking_google = on: the Google API calls of Site Kit (Search Console, Analytics Data) are answered
 *   from canned JSON instead of going to Google, through Site Kit's own filter for its HTTP client. The number of
 *   calls and whether each carried a bearer token are counted in the option it_tracking_google_calls; the token
 *   itself is never stored.
 */
if (!defined('ABSPATH')) {
    return;
}

add_filter('googlesitekit_allowed_tag_environment_types', function ($types) {
    if (get_option('it_tracking_env', 'off') === 'on' && function_exists('wp_get_environment_type')) {
        $types = (array) $types;
        $types[] = wp_get_environment_type();
    }
    return $types;
});

if (get_option('it_tracking_consent', 'off') === 'on' && !defined('cmplz_version')) {
    define('cmplz_version', '7.4.0');
}

add_filter('googlesitekit_http_client_config', function ($config) {
    if (get_option('it_tracking_google', 'off') !== 'on' || !isset($config['handler']) || !is_object($config['handler'])) {
        return $config;
    }
    $config['handler']->setHandler(function ($request, $options) {
        $url = (string) $request->getUri();
        $calls = (array) get_option('it_tracking_google_calls', []);
        $calls[] = ['url' => preg_replace('~\?.*$~', '', $url), 'bearer' => strpos($request->getHeaderLine('Authorization'), 'Bearer ') === 0, 'body' => (string) $request->getBody()];
        update_option('it_tracking_google_calls', $calls, false);
        $status = 200;
        if (strpos($url, 'searchAnalytics/query') !== false) {
            $body = [
                'rows' => [
                    ['keys' => ['divi webdesign'], 'clicks' => 12, 'impressions' => 300, 'ctr' => 0.04, 'position' => 6.25],
                    ['keys' => ['mail jan@example.org'], 'clicks' => 40, 'impressions' => 90, 'ctr' => 0.4444, 'position' => 1.5],
                    ['keys' => ['contact'], 'clicks' => 2, 'impressions' => 50, 'ctr' => 0.04, 'position' => 9],
                ],
                'responseAggregationType' => 'byProperty',
            ];
        } elseif (strpos($url, ':runReport') !== false) {
            $body = [
                'dimensionHeaders' => [['name' => 'pagePath']],
                'metricHeaders' => [['name' => 'totalUsers', 'type' => 'TYPE_INTEGER'], ['name' => 'sessions', 'type' => 'TYPE_INTEGER']],
                'rows' => [
                    ['dimensionValues' => [['value' => '/']], 'metricValues' => [['value' => '210'], ['value' => '260']]],
                    ['dimensionValues' => [['value' => '/contact/']], 'metricValues' => [['value' => '45'], ['value' => '50']]],
                ],
                'totals' => [['dimensionValues' => [['value' => 'RESERVED_TOTAL']], 'metricValues' => [['value' => '255'], ['value' => '310']]]],
                'rowCount' => 2,
                'kind' => 'analyticsData#runReport',
            ];
        } else {
            $status = 400;
            $body = ['error' => ['code' => 400, 'message' => 'it-tracking: no canned answer for this URL', 'status' => 'INVALID_ARGUMENT']];
        }
        return \Google\Site_Kit_Dependencies\GuzzleHttp\Promise\Create::promiseFor(
            new \Google\Site_Kit_Dependencies\GuzzleHttp\Psr7\Response($status, ['Content-Type' => 'application/json; charset=UTF-8'], (string) wp_json_encode($body))
        );
    });
    return $config;
});
