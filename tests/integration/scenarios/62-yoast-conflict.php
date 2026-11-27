<?php
// Phase "yoast": Yoast SEO is active and Rank Math is installed; switching Rank Math on as well must give a warning
// in every SEO answer, with Yoast SEO as the one the tools use (fixed order).

it60('yoast.two_seo_plugins_give_a_warning', function () {
    $id = it60_page();
    wp_cli('plugin activate seo-by-rank-math');
    try {
        $g = ok_call('admin', 'get_seo', ['post_id' => $id])->data;
        eq('yoast', $g['seo_plugin']['id'], 'fixed order: Yoast SEO before Rank Math');
        has($g['seo_plugin']['warning'], 'More than one SEO plugin is active');
        has($g['seo_plugin']['warning'], 'Yoast SEO, Rank Math');
        $d = ok_call('admin', 'set_seo', ['post_id' => $id, 'title' => IT60_TITLE])->data;
        eq(true, $d['saved']);
        has(implode(' ', $d['warnings']), 'More than one SEO plugin is active');
        eq(IT60_TITLE, meta_of($id, '_yoast_wpseo_title'), 'written to Yoast');
        eq(null, meta_of($id, 'rank_math_title'), 'not written to Rank Math');
        has(ok_call('admin', 'get_site_seo')->data['seo_plugin']['warning'], 'Rank Math');
        $audit = ok_call('admin', 'audit_site_seo')->data;
        $checks = array_column($audit['checks'], null, 'id');
        eq('fail', $checks['single_seo_plugin']['status']);
        has($checks['single_seo_plugin']['fix'], 'Deactivate');
        has(ok_call('admin', 'audit_seo', ['post_id' => $id])->data['seo_plugin']['warning'], 'More than one');
    } finally {
        wp_cli('plugin deactivate seo-by-rank-math');
    }
    $g = ok_call('admin', 'get_seo', ['post_id' => $id])->data;
    ok(!isset($g['seo_plugin']['warning']), 'no warning with one SEO plugin');
    ok(!isset(array_column(ok_call('admin', 'audit_site_seo')->data['checks'], null, 'id')['single_seo_plugin']), 'no conflict check with one SEO plugin');
});
