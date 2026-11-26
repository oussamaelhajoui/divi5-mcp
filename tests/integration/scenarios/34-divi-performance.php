<?php
// 0.11.0 B6: Divi Performance options (et_divi keys; the stack's Divi is fake, so Divi's own et_update_option() is
// absent and the option is written directly) and diagnose_style_flash against a page whose styles arrive late.

scenario('divi_performance.settings_snapshot_restore', function () {
    $before = get_option('et_divi', null);
    delete_option('divi5_mcp_divi_performance_snapshots');
    try {
        $g = ok_call('admin', 'get_divi_performance_settings')->data;
        ok(count($g['settings']) >= 13, 'all known settings listed');
        eq('on', $g['settings']['critical_css']['value']);
        eq(false, $g['settings']['critical_css']['stored']);
        err_call('editor', 'set_divi_performance_settings', ['changes' => ['critical_css' => 'off']], 'manage_options');
        err_call('admin', 'set_divi_performance_settings', ['changes' => ['critical_css' => 'maybe']], 'on" or "off');
        err_call('admin', 'set_divi_performance_settings', ['changes' => ['nonsense' => 'on']], 'Unknown setting');

        $dry = ok_call('admin', 'set_divi_performance_settings', ['changes' => ['critical_css' => 'off'], 'dry_run' => true])->data;
        eq(['from' => 'on', 'to' => 'off', 'changes' => true], $dry['plan']['critical_css']);
        eq($before, get_option('et_divi', null), 'dry run changes nothing');

        $s = ok_call('admin', 'set_divi_performance_settings', ['changes' => ['critical_css' => 'off', 'critical_threshold_height' => 'high']])->data;
        eq(['critical_css' => true, 'critical_threshold_height' => true], $s['stored']);
        wp_cache_flush();
        $o = get_option('et_divi');
        eq('off', $o['divi_critical_css']);
        eq('High', $o['divi_critical_threshold_height']);
        eq('off', ok_call('admin', 'get_divi_performance_settings')->data['settings']['critical_css']['value']);

        ok_call('admin', 'restore_divi_performance_settings', ['index' => 0]);
        wp_cache_flush();
        $o = get_option('et_divi', []);
        ok(!isset($o['divi_critical_css']) && !isset($o['divi_critical_threshold_height']), 'restore removes the keys that did not exist before');
        eq(2, count(ok_call('admin', 'get_divi_performance_settings')->data['snapshots']));
    } finally {
        if ($before === null) {
            delete_option('et_divi');
        } else {
            update_option('et_divi', $before);
        }
        delete_option('divi5_mcp_divi_performance_snapshots');
    }
});

scenario('divi_performance.diagnose_style_flash', function () {
    update_option('divi5_mcp_site_code', [], true);
    delete_option('divi5_mcp_site_code_snapshots');
    $page = make_post(['title' => 'IT flash', 'status' => 'publish', 'content' => '<div class="et_pb_section et_pb_section_0"><div class="et_pb_row et_pb_row_0"><a class="et_pb_button et_pb_button_0" href="/">Go</a></div></div>']);
    try {
        $css = '<style id="it-flash-styles">:root{--gcid-primary-color:#1f6f4a}.et_pb_button_0{background:var(--gcid-primary-color)}</style>';
        ok_call('admin', 'set_site_code', ['id' => 'it-flash', 'location' => 'footer', 'content' => $css]);
        $d = ok_call('admin', 'diagnose_style_flash', ['post_id' => $page])->data;
        eq(true, $d['first_module_found']);
        eq(false, $d['global_variables_before_first_module']);
        $ids = array_column($d['causes'], 'id');
        in_list('global_variables_late', $ids);
        in_list('module_styles_late', $ids);
        has($d['verdict'], 'Likely style flash');
        ok(isset($d['divi_settings']['critical_css']));

        ok_call('admin', 'set_site_code', ['id' => 'it-flash', 'location' => 'head']);
        $d = ok_call('admin', 'diagnose_style_flash', ['post_id' => $page])->data;
        eq(true, $d['global_variables_before_first_module']);
        eq(true, $d['module_styles_before_first_module']);
        not_in_list('global_variables_late', array_column($d['causes'], 'id'));

        $draft = make_post(['title' => 'IT flash draft']);
        err_call('admin', 'diagnose_style_flash', ['post_id' => $draft], 'published');
        err_call('admin', 'diagnose_style_flash', ['url' => 'https://example.org/'], 'on this site');
    } finally {
        update_option('divi5_mcp_site_code', [], true);
        delete_option('divi5_mcp_site_code_snapshots');
    }
});
