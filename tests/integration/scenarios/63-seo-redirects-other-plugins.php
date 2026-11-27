<?php
// The redirect tools without Rank Math: no SEO plugin (main phase) and Yoast SEO (phase "yoast"), where redirects are
// a Premium feature that these tools do not touch. Plus the settings tools without an SEO plugin.

scenario('seo.settings_and_redirects_without_seo_plugin', function () {
    $d = ok_call('admin', 'get_seo_settings')->data;
    eq(false, $d['active']);
    foreach (['All in One SEO', 'Yoast SEO', 'Rank Math', 'not active'] as $needle) {
        has($d['note'], $needle);
    }
    eq(null, $d['seo_plugin']['id']);
    foreach ([['set_seo_settings', ['changes' => ['enable_xml_sitemap' => true], 'dry_run' => true]], ['restore_seo_settings', ['index' => 0]], ['list_seo_redirects', []], ['save_seo_redirect', ['source' => 'oud', 'destination' => '/nieuw/']], ['delete_seo_redirect', ['id' => 1]]] as $call) {
        $e = err_call('admin', $call[0], $call[1], 'not active');
        has($e->text, 'Yoast SEO');
        has($e->text, 'Rank Math');
    }
    // The per-page and site-wide tools name the three plugins too.
    $id = builder_page();
    $e = err_call('admin', 'get_seo', ['post_id' => $id], 'not active');
    has($e->text, 'Yoast SEO');
    has($e->text, 'Rank Math');
    $e = err_call('admin', 'get_site_seo', [], 'not active');
    has($e->text, 'Rank Math');
    $a = ok_call('admin', 'audit_seo', ['post_id' => $id])->data;
    eq(null, $a['seo_plugin']['id']);
    has($a['seo_plugin']['note'], 'Yoast SEO');
    has(it_check_map($a)['seo_title_present']['message'], 'Rank Math');
    eq(null, ok_call('admin', 'audit_site_seo')->data['seo_plugin']['id']);
    foreach (['get_seo_settings', 'set_seo_settings', 'restore_seo_settings', 'list_seo_redirects', 'save_seo_redirect', 'delete_seo_redirect'] as $tool) {
        in_list($tool, tool_names('admin'), 'listed without an SEO plugin');
    }
});

scenario('yoast.redirects_are_premium', function () {
    foreach ([['list_seo_redirects', []], ['save_seo_redirect', ['source' => 'oud', 'destination' => '/nieuw/']], ['delete_seo_redirect', ['id' => 1]]] as $call) {
        $e = err_call('admin', $call[0], $call[1], 'Yoast SEO Premium');
        has($e->text, 'cannot be tested');
    }
}, ['phase' => 'yoast']);

scenario('aioseo.settings_tools_point_to_site_seo', function () {
    $d = ok_call('admin', 'get_seo_settings')->data;
    eq(true, $d['active']);
    eq(false, $d['settings_supported']);
    eq('All in One SEO', $d['seo_plugin']['name']);
    has($d['note'], 'get_site_seo');
    err_call('admin', 'set_seo_settings', ['changes' => ['x' => true], 'dry_run' => true], 'get_site_seo');
    err_call('admin', 'list_seo_redirects', [], 'All in One SEO Pro');
    // The existing answers gained the plugin field.
    $id = builder_page();
    eq('aioseo', ok_call('admin', 'get_seo', ['post_id' => $id])->data['seo_plugin']['id']);
    eq('All in One SEO', ok_call('admin', 'get_site_seo')->data['seo_plugin']['name']);
    eq('All in One SEO', ok_call('admin', 'audit_seo', ['post_id' => $id])->data['seo_plugin']['name']);
    eq([], ok_call('admin', 'set_seo', ['post_id' => $id, 'focus_keyphrase' => 'tegelwerken'])->data['not_supported_fields']);
});
