<?php
// Elho Modules for Divi 5, settings tools (ElhoTools, groups "elho", "elho_entries" and the code tools in "site_code").
// Main phase: the plugin is not installed. Every tool is listed, says so and never fatals; nothing is stored.
// The real plugin is covered by phase "elho" (85-elho-settings.php, 87-elho-quotes.php).

const IT84_READ = ['get_elho_settings', 'audit_elho', 'get_elho_quote_requests_summary'];
const IT84_ADMIN = ['get_elho_settings', 'set_elho_settings', 'restore_elho_settings', 'enable_elho_uninstall_data_removal', 'audit_elho', 'get_elho_quote_requests_summary', 'set_elho_code', 'restore_elho_code'];
const IT84_PAGE = ['get_elho_page_settings', 'set_elho_page_settings', 'restore_elho_page_settings'];

scenario('elho_absent.tools_are_listed_and_explain', function () {
    $admin = tool_names('admin');
    foreach (array_merge(IT84_ADMIN, IT84_PAGE) as $tool) {
        in_list($tool, $admin);
    }
    $editor = tool_names('editor');
    foreach (IT84_PAGE as $tool) {
        in_list($tool, $editor, 'page settings follow the right to edit pages');
    }
    foreach (array_diff(IT84_ADMIN, ['set_elho_code', 'restore_elho_code']) as $tool) {
        not_in_list($tool, $editor, $tool . ' needs an administrator');
    }
    // The code tools are listed like set_site_code (unfiltered_html) and check manage_options when called.
    eq(in_array('set_site_code', $editor, true), in_array('set_elho_code', $editor, true));
    not_in_list('get_elho_quote_requests', $admin, 'the elho_entries group is off by default');

    $id = make_post(['title' => 'IT elho absent', 'status' => 'draft']);
    foreach (IT84_READ as $tool) {
        $out = ok_call('admin', $tool)->data;
        eq(false, $out['active'], $tool);
        has($out['note'], 'Elho Modules for Divi 5 is not active on this site', $tool);
    }
    $page = ok_call('admin', 'get_elho_page_settings', ['post_id' => $id])->data;
    eq(false, $page['active']);
    has($page['note'], 'is not active on this site');

    err_call('admin', 'set_elho_page_settings', ['post_id' => $id, 'changes' => ['meta_description' => 'x'], 'dry_run' => true], 'is not active on this site');
    err_call('admin', 'restore_elho_page_settings', ['post_id' => $id, 'index' => 0], 'is not active on this site');
    err_call('admin', 'set_elho_settings', ['changes' => ['provider_mode' => 'never'], 'dry_run' => true], 'is not active on this site');
    err_call('admin', 'restore_elho_settings', ['index' => 0], 'is not active on this site');
    err_call('admin', 'set_elho_code', ['post_id' => $id, 'head' => '<meta name="it84" content="x">', 'dry_run' => true], 'is not active on this site');
    err_call('admin', 'restore_elho_code', ['index' => 0], 'is not active on this site');
    $switch = err_call('admin', 'enable_elho_uninstall_data_removal', ['expected_state_hash' => 'x'], 'is not active on this site');
    ok(strpos($switch->text, 'confirmation_code') === false, 'no confirmation code is issued without the plugin');

    // Nothing was written for the plugin.
    eq([], array_values(array_filter(meta_keys($id), static function (string $key): bool {
        return strpos($key, '_elho_') === 0 || strpos($key, '_divi5_mcp_elho') === 0;
    })));
    ok(get_option('oedh_divi5_seo_defaults', null) === null);
    ok(get_option('oedh_divi5_delete_data_on_uninstall', null) === null);
    ok(get_option('divi5_mcp_elho_snapshots', null) === null);
});

scenario('elho_absent.the_entries_group_and_the_guide', function () {
    err_call('admin', 'get_elho_quote_requests', [], 'tool group "elho_entries" is switched off');
    $before = it24_enable(['elho_entries']);
    try {
        $requests = ok_call('admin', 'get_elho_quote_requests')->data;
        eq(false, $requests['active']);
        has($requests['note'], 'is not active on this site');
        not_in_list('get_elho_quote_requests', tool_names('editor'));
    } finally {
        it24_restore($before);
    }
    // The topic is only listed while the plugin is active.
    lacks(ok_call('admin', 'get_authoring_guide')->text, '- elho:');
    // audit_seo is as before on a site without the plugin.
    $page = make_post(['title' => 'IT elho audit seo', 'status' => 'publish', 'content' => divi_content(['<h1>Kop</h1><p>Tekst.</p>']), 'meta' => builder_meta()]);
    ok(!array_key_exists('elho_seo', ok_call('admin', 'audit_seo', ['post_id' => $page])->data), 'no elho_seo key without the plugin');
});
