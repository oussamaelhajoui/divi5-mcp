<?php
// Tool providers register themselves: the tool list and the settings groups are the same as before that refactor.

scenario('providers.tool_list_and_groups_unchanged', function () {
    $expected = [
        'audit_seo', 'clone_as_draft', 'create_page', 'delete_menu', 'delete_module', 'get_attribute_reference', 'get_authoring_guide',
        'get_design_example', 'get_design_system', 'get_menu', 'get_module_schema', 'get_module_starter', 'get_page', 'get_page_css',
        'get_preview_link', 'get_seo', 'get_site_identity', 'get_site_profile', 'get_upload_link', 'import_media', 'insert_from_library', 'insert_module',
        'inspect_design', 'inspect_modules', 'inspect_post', 'inspect_theme_builder', 'list_content', 'list_library', 'list_media', 'list_menus',
        'list_versions', 'move_module', 'read_divi_source', 'replace_page', 'restore_menu', 'restore_page_css', 'restore_site_identity', 'restore_version', 'save_menu', 'save_to_library',
        'search_divi_source', 'set_design_system', 'set_front_page', 'set_page_css', 'set_page_meta', 'set_seo', 'set_site_identity', 'set_site_profile',
        'site_info', 'trash_content', 'trash_media', 'update_media', 'update_module', 'validate_layout',
        // 0.11.0 (part A)
        'duplicate_page', 'get_structured_data', 'set_structured_data', 'validate_structured_data', 'remove_structured_data', 'restore_structured_data',
    ];
    $names = [];
    foreach (rpc('admin', 'tools/list')->json['result']['tools'] as $tool) {
        $names[] = $tool['name'];
    }
    // New providers add tools and groups without editing this file: the baseline must stay present, and no name may repeat.
    $missing = array_values(array_diff($expected, $names));
    eq([], $missing, 'baseline tools still listed');
    eq(count($names), count(array_unique($names)), 'no duplicate tool names');

    // 0.11.0 site tools (Part B): present by default; the theme_files group ships off.
    $v011 = ['list_site_code', 'set_site_code', 'remove_site_code', 'restore_site_code', 'list_site_files', 'get_site_file', 'set_site_file', 'remove_site_file', 'generate_llms_txt',
        'get_error_log', 'get_lighthouse_report', 'get_divi_performance_settings', 'set_divi_performance_settings', 'restore_divi_performance_settings', 'diagnose_style_flash'];
    eq([], array_values(array_diff($v011, $names)), '0.11.0 site tools listed');
    eq([], array_values(array_intersect(['get_child_theme_file', 'update_child_theme_file'], $names)), 'theme_files tools hidden while the group is off');

    $groups = ok_call('admin', 'site_info')->data['tool_groups'];
    eq(true, $groups['site_code'] ?? null, 'site_code group on by default');
    eq(false, $groups['theme_files'] ?? null, 'theme_files group off by default');
    foreach (['site', 'inspect', 'pages', 'seo', 'site_settings'] as $group) {
        ok(array_key_exists($group, $groups) && $groups[$group] === true, 'tool group ' . $group . ' is listed and on');
    }
    foreach ($groups as $group => $enabled) {
        ok(is_bool($enabled), 'tool group ' . $group . ' has a boolean state');
    }
});
