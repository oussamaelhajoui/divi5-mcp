<?php
/**
 * Test-only PageSpeed answer for 35-lighthouse.php (no request ever reaches Google):
 * - option it_lh_mode "ok": PSI requests are answered from it-lighthouse.psi.json (a recorded-style Lighthouse 12
 *   report, the same file the unit tests parse); "429": a quota error. Unset: fake-integrations.php answers as before.
 * - option it_lh_requests: number of PSI requests answered here, and it_lh_last_query: the categories asked for.
 */
if (!defined('ABSPATH')) {
    return;
}

add_filter('pre_http_request', function ($pre, $args, $url) {
    $mode = get_option('it_lh_mode', '');
    if ($mode === '' || strpos((string) $url, 'googleapis.com/pagespeedonline') === false) {
        return $pre;
    }
    update_option('it_lh_requests', (int) get_option('it_lh_requests', 0) + 1, false);
    preg_match_all('/[?&]category=([A-Z_]+)/', (string) $url, $m);
    update_option('it_lh_last_query', ['categories' => $m[1], 'has_key' => strpos((string) $url, '&key=') !== false], false);
    if ($mode === '429') {
        return ['headers' => [], 'body' => '{"error":{"code":429,"message":"Quota exceeded for quota metric"}}', 'response' => ['code' => 429, 'message' => 'Too Many Requests'], 'cookies' => [], 'filename' => null];
    }
    return ['headers' => ['content-type' => 'application/json'], 'body' => (string) file_get_contents(__DIR__ . '/it-lighthouse.psi.json'), 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
}, 20, 3); // after fake-integrations.php (priority 10), which answers every PageSpeed request regardless of $pre
