<?php
// 0.11.0 B4: get_lighthouse_report from a recorded-style PSI answer (mu-plugins/it-lighthouse.php; no network), the
// 10-minute cache, sections under 20 KB, 429 without a key, and the key never in an answer or on the settings screen.

function it35_cleanup(): void
{
    foreach (['it_lh_mode', 'it_lh_requests', 'it_lh_last_query', 'divi5_mcp_performance'] as $o) {
        delete_option($o);
    }
    it_wpdb()->query("DELETE FROM " . it_wpdb()->options . " WHERE option_name LIKE '\\_transient\\_divi5\\_mcp\\_lh\\_%' OR option_name LIKE '\\_transient\\_timeout\\_divi5\\_mcp\\_lh\\_%'");
    wp_cache_flush();
}

function it35_requests(): int
{
    wp_cache_flush();
    return (int) get_option('it_lh_requests', 0);
}

scenario('lighthouse.sections_cache_and_key', function () {
    it35_cleanup();
    update_option('it_lh_mode', 'ok');
    $id = make_post(['title' => 'IT lighthouse', 'status' => 'publish', 'content' => divi_content(['<p>LH</p>'])]);
    $key = 'AIzaSyIT35' . str_repeat('k', 29);
    try {
        $s = ok_call('admin', 'get_lighthouse_report', ['post_id' => $id]);
        eq(['performance' => 52, 'accessibility' => 81, 'best-practices' => 78, 'seo' => 90], $s->data['summary']['scores']);
        eq(false, $s->data['from_cache']);
        eq(1, it35_requests());
        $q = get_option('it_lh_last_query');
        eq(['ACCESSIBILITY', 'BEST_PRACTICES', 'PERFORMANCE', 'SEO'], $q['categories'], 'one request with all four categories');

        foreach (['opportunities', 'console', 'network', 'accessibility', 'seo', 'diagnostics'] as $section) {
            $r = ok_call('admin', 'get_lighthouse_report', ['post_id' => $id, 'section' => $section]);
            eq(true, $r->data['from_cache'], $section . ' comes from the cache');
            ok(isset($r->data[$section]), $section . ' present');
            ok(strlen($r->text) < 20480, $section . ' answer under 20 KB (' . strlen($r->text) . ')');
        }
        eq(1, it35_requests(), 'no new request for other sections');
        $c = ok_call('admin', 'get_lighthouse_report', ['post_id' => $id, 'section' => ['console', 'network'], 'network_top' => 2])->data;
        eq(2, $c['console']['error_count']);
        eq(404, $c['network']['failed'][0]['status']);
        eq(2, count($c['network']['top']));
        has(ok_call('admin', 'get_lighthouse_report', ['post_id' => $id, 'section' => 'accessibility'])->text, 'viewport_zoom', 'fix_hint points to the site code tool');

        ok_call('admin', 'get_lighthouse_report', ['post_id' => $id, 'refresh' => true]);
        eq(2, it35_requests(), 'refresh measures again');
        ok_call('admin', 'get_lighthouse_report', ['post_id' => $id, 'strategy' => 'desktop']);
        eq(3, it35_requests(), 'another strategy is another report');

        err_call('admin', 'get_lighthouse_report', ['post_id' => $id, 'section' => 'everything'], 'section');
        err_call('admin', 'get_lighthouse_report', ['post_id' => make_post(['title' => 'IT lh draft'])], 'publish');

        // The key: stored, sent to Google, never returned.
        ok_call('admin', 'set_performance_settings', ['psi_api_key' => $key]);
        $r = ok_call('admin', 'get_lighthouse_report', ['post_id' => $id, 'refresh' => true]);
        eq(true, $r->data['used_api_key']);
        eq(true, get_option('it_lh_last_query')['has_key']);
        lacks($r->text, $key, 'the key is not in the answer');
        $log = (string) json_encode(it_wpdb()->get_col('SELECT arguments FROM ' . it_wpdb()->prefix . 'divi5_mcp_log'));
        lacks($log, $key, 'the key is not in the audit log');
        require_once ABSPATH . 'wp-admin/includes/template.php';
        ob_start();
        \Divi5Mcp\Wp\PsiKeyField::render();
        $html = (string) ob_get_clean();
        has($html, 'a key is stored');
        lacks($html, $key, 'the settings screen never prints the key');
        has($html, 'name="psi_api_key"');

        // 429 without a key: says exactly that and how to fix it.
        ok_call('admin', 'set_performance_settings', ['psi_api_key' => '']);
        update_option('it_lh_mode', '429');
        $e = err_call('admin', 'get_lighthouse_report', ['post_id' => $id, 'refresh' => true], '429');
        has($e->text, 'No API key is stored');
        has($e->text, 'Settings > Divi 5 MCP');
    } finally {
        it35_cleanup();
    }
});
