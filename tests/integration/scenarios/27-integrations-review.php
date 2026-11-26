<?php
// Review findings of the integrations feature: honest cache status, strict business profile read-back, input rules.
// Uses the helpers and the fake SiteGround functions of 23-integrations.php.

function it_fresh_option(string $name)
{
    wp_cache_delete($name, 'options');
    wp_cache_delete('alloptions', 'options');
    wp_cache_delete('notoptions', 'options');
    return get_option($name, null);
}

scenario('integ.cache_status_is_honest', function () {
    delete_option('it_sg_calls');
    foreach (['siteground_optimizer_enable_cache', 'siteground_optimizer_file_caching', 'siteground_optimizer_enable_memcached'] as $o) {
        delete_option($o);
    }
    try {
        $id = builder_page();
        // Both SiteGround caches off: nothing is purged, the call is not even made.
        $off = ok_call('admin', 'purge_cache', ['post_id' => $id])->data;
        in_list('siteground_speed_optimizer', $off['skipped']);
        not_in_list('siteground_speed_optimizer', $off['purged']);
        not_in_list('siteground_speed_optimizer', $off['requested']);
        $layer = array_column($off['layers'], null, 'layer')['siteground_speed_optimizer'];
        eq('skipped', $layer['status']);
        has($layer['note'], 'SiteGround caching is off');
        eq([], it_sg_calls(), 'no call to SiteGround while its caches are off');
        in_list('wordpress_post_cache', $off['purged'], 'a layer this tool clears itself stays purged');

        // The file cache alone is enough: the purge is requested, never claimed as done.
        update_option('siteground_optimizer_file_caching', 1);
        $file = ok_call('admin', 'purge_cache', ['post_id' => $id])->data;
        in_list('siteground_speed_optimizer', $file['requested']);
        not_in_list('siteground_speed_optimizer', $file['purged']);
        eq(1, count(it_sg_calls()));
        delete_option('siteground_optimizer_file_caching');

        // everything: the WordPress object cache is only flushed when SiteGround's memcached option is on.
        $all = ok_call('admin', 'purge_cache', ['everything' => true])->data;
        $obj = array_column($all['layers'], null, 'layer')['wordpress_object_cache'];
        eq('skipped', $obj['status']);
        has($obj['note'], 'memcached');
        update_option('siteground_optimizer_enable_memcached', 1);
        $mem = ok_call('admin', 'purge_cache', ['everything' => true])->data;
        eq('purged', array_column($mem['layers'], null, 'layer')['wordpress_object_cache']['status']);
        in_list('wordpress_object_cache', $mem['purged']);
    } finally {
        foreach (['siteground_optimizer_enable_cache', 'siteground_optimizer_file_caching', 'siteground_optimizer_enable_memcached', 'it_sg_calls'] as $o) {
            delete_option($o);
        }
    }
});

scenario('integ.cache_purges_old_url_when_page_goes_offline', function () {
    update_option('siteground_optimizer_enable_cache', 1);
    delete_option('it_sg_calls');
    try {
        $id = builder_page();
        $old = get_permalink($id);
        ok_call('admin', 'set_page_meta', ['post_id' => $id, 'status' => 'draft']);
        in_list($old, array_column(it_sg_calls(), 'arg'), 'the URL a page had while published is purged when it leaves publish');

        // A new slug of a published page: the old URL goes too.
        ok_call('admin', 'set_page_meta', ['post_id' => $id, 'status' => 'publish']);
        delete_option('it_sg_calls');
        $before = get_permalink($id);
        ok_call('admin', 'set_page_meta', ['post_id' => $id, 'slug' => 'nieuwe-slug-voor-cache']);
        in_list($before, array_column(it_sg_calls(), 'arg'), 'the old URL is purged when the permalink changes');
    } finally {
        delete_option('siteground_optimizer_enable_cache');
        delete_option('it_sg_calls');
    }
});

scenario('integ.business_profile_review_findings', function () {
    it_reset_business();
    delete_option('divi5_mcp_local_business_scope');
    try {
        // URL fields and opening hours
        foreach (['url' => 'https://example.test/a"b', 'same_as' => ['https://example.test/<x>']] as $field => $value) {
            err_call('admin', 'set_business_profile', it_business_args([$field => $value]), 'http(s) URL');
        }
        err_call('admin', 'set_business_profile', it_business_args(['url' => "https://example.test/it's"]), 'http(s) URL');
        err_call('admin', 'set_business_profile', it_business_args(['opening_hours' => [['days' => ['Monday'], 'opens' => '17:00', 'closes' => '08:00']]]), 'earlier than closes');
        eq(false, ok_call('admin', 'get_business_profile')->data['configured'], 'refused calls stored nothing');

        // Strict read-back from the database.
        $set = ok_call('admin', 'set_business_profile', it_business_args())->data;
        eq(true, $set['saved']);
        eq(true, $set['verified']);
        $again = ok_call('admin', 'set_business_profile', ['name' => 'Voorbeeld Tegelwerken'])->data;
        eq(false, $again['saved'], 'nothing changed, nothing saved');
        eq(true, $again['verified']);

        // The scope option follows "pages" (the profile option itself is not autoloaded).
        eq('front', it_fresh_option('divi5_mcp_local_business_scope'));
        ok_call('admin', 'set_business_profile', ['pages' => 'all']);
        eq('all', it_fresh_option('divi5_mcp_local_business_scope'));
        $page = builder_page();
        eq(1, count(it_jsonld_nodes(it_http('GET', it_path(get_permalink($page)), null, [])->raw, 'divi5-mcp-schema')), 'pages: all with the scope option');
        // A profile saved before the scope option existed still works.
        delete_option('divi5_mcp_local_business_scope');
        eq(1, count(it_jsonld_nodes(it_http('GET', it_path(get_permalink($page)), null, [])->raw, 'divi5-mcp-schema')), 'pages: all without the scope option');
        ok_call('admin', 'set_business_profile', ['pages' => 'front']);
        eq('front', it_fresh_option('divi5_mcp_local_business_scope'));
        eq(0, count(it_jsonld_nodes(it_http('GET', it_path(get_permalink($page)), null, [])->raw, 'divi5-mcp-schema')), 'front only again');
        ok_call('admin', 'restore_business_profile', ['index' => 0]);
        eq('all', it_fresh_option('divi5_mcp_local_business_scope'), 'restore follows the restored pages setting');
    } finally {
        it_reset_business();
        delete_option('divi5_mcp_local_business_scope');
    }
});

scenario('integ.performance_refuses_preview_links_and_protected_pages', function () {
    $id = builder_page();
    $link = get_permalink($id);
    err_call('admin', 'measure_performance', ['url' => $link . (strpos($link, '?') === false ? '?' : '&') . 'divi5_mcp_preview=abc'], 'preview link');
    $protected = builder_page(['title' => 'Beschermd']);
    wp_update_post(['ID' => $protected, 'post_password' => 'geheim']);
    err_call('admin', 'measure_performance', ['post_id' => $protected], 'password-protected');
    err_call('admin', 'measure_performance', ['url' => get_permalink($protected)], 'password-protected');
});
