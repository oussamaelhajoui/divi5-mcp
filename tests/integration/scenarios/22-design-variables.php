<?php
// Divi's own design system: design variables, global colours, the design-system sync, presets, effect recipes.
// Uses mu-plugins/fake-global-data.php (whole-catalogue replace, refusal of a missing id, silent no-op).

const IT_VARS_OPTIONS = ['et_divi_global_variables', 'et_divi', 'builder_global_presets_d5', 'divi5_mcp_variable_snapshots', 'divi5_mcp_preset_snapshots', 'it_fake_gd_silent', 'divi5_mcp_design_system',
    'divi5_mcp_variable_snapshot_pinned', 'divi5_mcp_preset_snapshot_pinned', 'it_fake_gd_locked', 'it_fake_no_sanitizer'];

function it_vars_reset(): void
{
    foreach (IT_VARS_OPTIONS as $option) {
        delete_option($option);
    }
}

/** An option as stored now (the HTTP requests write it; this process may have it cached). */
function it_opt(string $name)
{
    wp_cache_delete($name, 'options');
    wp_cache_delete('alloptions', 'options');
    wp_cache_delete('notoptions', 'options');
    return get_option($name);
}

function it_vars_hash(): string
{
    return ok_call('admin', 'list_variables')->data['state_hash'];
}

function it_vars_find(array $list, string $label): ?array
{
    foreach ($list as $item) {
        if (($item['label'] ?? '') === $label) {
            return $item;
        }
    }
    return null;
}

scenario('vars.list_save_verify_and_refusals', function () {
    it_vars_reset();
    try {
        $list = ok_call('admin', 'list_variables')->data;
        ok(is_string($list['state_hash']) && $list['state_hash'] !== '', 'state hash');
        eq(5, count($list['colors']), 'five customizer colours');
        eq(2, count($list['customizer_fonts']), 'customizer fonts listed apart');
        eq([], $list['variables']['numbers'], 'no number variables yet');
        in_list('list_variables', tool_names('editor'), 'editor may read');
        err_call('editor', 'save_variables', ['numbers' => [['label' => 'X', 'value' => '1rem']], 'expected_state_hash' => $list['state_hash']], 'manage_options');

        $args = ['numbers' => [['label' => 'Space / Section', 'value' => 'clamp(2.5rem, 3.7559vw + 1.6197rem, 5rem)']], 'colors' => [['label' => 'Brand / Primary', 'color' => '#0b5cad']]];
        $dry = ok_call('admin', 'save_variables', $args + ['dry_run' => true])->data;
        eq(true, $dry['dry_run']);
        eq(['create', 'create'], array_column($dry['items'], 'action'));
        eq(false, (bool) it_opt('et_divi_global_variables'), 'dry run stored nothing');

        err_call('admin', 'save_variables', $args, 'expected_state_hash');
        err_call('admin', 'save_variables', $args + ['expected_state_hash' => 'stale'], 'changed since');
        err_call('admin', 'save_variables', ['numbers' => [['label' => 'Bad', 'value' => 'url(x)']], 'expected_state_hash' => $list['state_hash']], 'not a valid number');
        // Divi prints image variables unquoted as url(VALUE) in :root{}: nothing may end that context
        $host = (string) wp_parse_url(home_url('/'), PHP_URL_HOST);
        err_call('admin', 'save_variables', ['images' => [['label' => 'Evil', 'value' => 'http://' . $host . '/a.jpg);}body{display:none}x{y:url(http://' . $host . '/b']], 'expected_state_hash' => $list['state_hash']], 'not a valid URL');
        err_call('admin', 'save_variables', ['fonts' => [['label' => 'Evil', 'value' => "Open Sans'"]], 'expected_state_hash' => $list['state_hash']], 'not a font family');
        err_call('admin', 'save_variables', ['strings' => [['label' => 'Evil', 'value' => 'a}b']], 'expected_state_hash' => $list['state_hash']], 'plain text');

        $saved = ok_call('admin', 'save_variables', $args + ['expected_state_hash' => $list['state_hash']])->data;
        eq(true, $saved['saved']);
        eq(true, $saved['verified']);
        foreach ($saved['items'] as $item) {
            eq(true, $item['verified'], $item['label']);
            ok(preg_match('/^g[cv]id-[a-z0-9]{10}$/', $item['id']) === 1, 'own id format ' . $item['id']);
        }
        $stored = it_opt('et_divi_global_variables');
        $byGroup = array_column($saved['items'], null, 'group');
        $saved['items'] = [$byGroup['numbers'], $byGroup['colors']];
        eq('clamp(2.5rem, 3.7559vw + 1.6197rem, 5rem)', $stored['numbers'][$saved['items'][0]['id']]['value'], 'stored through Divi');

        // update by id keeps every other id (the fake refuses a save that leaves one out)
        $after = ok_call('admin', 'list_variables')->data;
        $up = ok_call('admin', 'save_variables', ['numbers' => [['id' => $saved['items'][0]['id'], 'value' => '6rem'], ['label' => 'Radius / Base', 'value' => '10px']], 'expected_state_hash' => $after['state_hash']])->data;
        eq(true, $up['verified']);
        eq(2, count(it_opt('et_divi_global_variables')['numbers']));

        // Divi skipping the write silently is reported, not confirmed
        update_option('it_fake_gd_silent', '1');
        $silent = ok_call('admin', 'save_variables', ['numbers' => [['id' => $saved['items'][0]['id'], 'value' => '7rem']], 'expected_state_hash' => $up['state_hash']])->data;
        eq(false, $silent['verified'], 'silent no-op detected');
        eq(false, $silent['items'][0]['verified']);
        delete_option('it_fake_gd_silent');

        // Divi refusing (locked / stale) is a clear refusal, and colours in the same call are not written
        update_option('it_fake_gd_locked', '1');
        $locked = ok_call('admin', 'save_variables', ['numbers' => [['id' => $saved['items'][0]['id'], 'value' => '8rem']], 'colors' => [['label' => 'Brand / Locked', 'color' => '#123456']], 'expected_state_hash' => it_vars_hash()])->data;
        eq(false, $locked['saved_variables']);
        eq(false, $locked['saved_colors'], 'colours stop when the variables fail');
        has(implode(' ', $locked['errors']), 'Re-read');
        eq(null, it_vars_find(ok_call('admin', 'list_variables')->data['colors'], 'Brand / Locked'), 'colour not written');
        delete_option('it_fake_gd_locked');

        // a built-in colour slot is editable (colour only)
        $custom = ok_call('admin', 'save_variables', ['colors' => [['id' => 'gcid-secondary-color', 'color' => '#3b82c4']], 'expected_state_hash' => it_vars_hash()])->data;
        eq(true, $custom['verified']);
        eq('#3b82c4', it_opt('et_divi')['secondary_accent_color']);
        err_call('admin', 'save_variables', ['colors' => [['id' => 'gcid-secondary-color', 'label' => 'X']], 'expected_state_hash' => it_vars_hash()], 'Customizer colour');

        $ref = ok_call('admin', 'variable_reference', ['id' => $saved['items'][1]['id']])->data;
        eq('$variable({"type":"color","value":{"name":"' . $saved['items'][1]['id'] . '","settings":{}}})$', $ref['reference']);
        has(ok_call('admin', 'variable_reference', ['id' => $saved['items'][0]['id']])->data['reference'], '"type":"content"');
    } finally {
        it_vars_reset();
    }
});

scenario('vars.archive_usage_restore', function () {
    it_vars_reset();
    try {
        $saved = ok_call('admin', 'save_variables', ['numbers' => [['label' => 'Size / H1', 'value' => '3rem']], 'expected_state_hash' => it_vars_hash()])->data;
        $id = $saved['items'][0]['id'];
        // as the block serializer stores it: "--" escaped as --
        $dashes = chr(92) . 'u002d' . chr(92) . 'u002d';
        $content = str_replace('"content":{"innerContent"', '"module":{"decoration":{"sizing":{"desktop":{"value":{"maxWidth":"var(' . $dashes . $id . ')"}}}}},"content":{"innerContent"', divi_content(['<p>Hallo</p>']));
        has($content, $id, 'fixture carries the reference');
        $post = make_post(['content' => $content]);

        $usage = ok_call('admin', 'find_variable_usage', ['id' => $id])->data;
        eq($post, $usage['posts'][0]['post_id'] ?? null, 'usage found through the escaped dashes');
        $list = ok_call('admin', 'list_variables')->data;
        eq(1, $list['variables']['numbers'][0]['usage']);
        err_call('admin', 'archive_variable', ['id' => $id, 'expected_state_hash' => $list['state_hash']], 'still referenced');
        // save_variables with status archived goes through the same check
        err_call('admin', 'save_variables', ['numbers' => [['id' => $id, 'status' => 'archived']], 'expected_state_hash' => $list['state_hash']], 'still referenced');
        wp_delete_post($post, true);

        // page CSS counts as a use
        $cssPost = make_post([]);
        update_post_meta($cssPost, '_et_pb_custom_css', '.x{max-width:var(--' . $id . ')}');
        err_call('admin', 'archive_variable', ['id' => $id, 'expected_state_hash' => it_vars_hash()], 'still referenced');
        wp_delete_post($cssPost, true);

        // another variable aliasing it counts as a use
        $alias = ok_call('admin', 'save_variables', ['numbers' => [['label' => 'Size / Double', 'value' => 'calc(var(--' . $id . ') * 2)']], 'expected_state_hash' => it_vars_hash()])->data;
        err_call('admin', 'archive_variable', ['id' => $id, 'expected_state_hash' => it_vars_hash()], 'the value of ' . $alias['items'][0]['id']);
        ok_call('admin', 'archive_variable', ['id' => $alias['items'][0]['id'], 'expected_state_hash' => it_vars_hash()]);

        // a colour made now must survive a restore to an older snapshot (kept inactive)
        $later = ok_call('admin', 'save_variables', ['colors' => [['label' => 'Brand / Later', 'color' => '#abcdef']], 'expected_state_hash' => it_vars_hash()])->data;
        $laterId = $later['items'][0]['id'];

        $archived = ok_call('admin', 'archive_variable', ['id' => $id, 'expected_state_hash' => it_vars_hash()])->data;
        eq(true, $archived['verified']);
        eq('archived', it_opt('et_divi_global_variables')['numbers'][$id]['status']);

        $list = ok_call('admin', 'list_variables')->data;
        ok(count($list['snapshots']) >= 2, 'snapshots kept');
        $first = end($list['snapshots']); // oldest: before the first save (empty catalogue)
        $restored = ok_call('admin', 'restore_variables', ['index' => $first['index'], 'expected_state_hash' => $list['state_hash']])->data;
        eq(true, $restored['verified'], 'restore verified');
        eq('archived', it_opt('et_divi_global_variables')['numbers'][$id]['status'], 'an id made after the snapshot stays, archived');
        eq([$laterId], $restored['kept_inactive_colors']);
        eq('inactive', it_opt('et_divi')['et_global_data']['global_colors'][$laterId]['status'], 'a colour made after the snapshot is kept, inactive');
        err_call('editor', 'restore_variables', ['index' => 0, 'expected_state_hash' => 'x'], 'manage_options');
    } finally {
        it_vars_reset();
    }
});

scenario('vars.design_system_sync_idempotent_and_examples', function () {
    it_vars_reset();
    try {
        err_call('admin', 'apply_design_system_to_divi', ['expected_state_hash' => it_vars_hash()], 'set_design_system');
        ok_call('admin', 'set_design_system', IT_DESIGN);
        $dry = ok_call('admin', 'apply_design_system_to_divi', ['dry_run' => true])->data;
        eq(true, $dry['dry_run']);
        eq(false, (bool) it_opt('et_divi_global_variables'), 'dry run stored nothing');

        $first = ok_call('admin', 'apply_design_system_to_divi', ['expected_state_hash' => it_vars_hash()])->data;
        eq(true, $first['verified'], 'sync verified');
        $map = $first['mapping'];
        foreach (['colors.primary', 'fonts.heading', 'size.h1', 'space.section', 'radius.base', 'width.content'] as $role) {
            ok(isset($map[$role]), 'mapped ' . $role);
        }
        // Divi's own built-in colour slots now hold the palette (no longer the factory #2ea3f2)
        eq('gcid-primary-color', $map['colors.primary']);
        eq('#0b5cad', it_opt('et_divi')['accent_color'], 'primary in the built-in slot');
        eq('#102a43', it_opt('et_divi')['header_color'], 'dark in the heading colour slot');
        eq('#1a1a1a', it_opt('et_divi')['font_color'], 'text in the body colour slot');
        $colors = array_column(ok_call('admin', 'list_variables')->data['colors'], 'color', 'id');
        eq('#0b5cad', $colors['gcid-primary-color']);
        eq('#e8590c', $colors[$map['colors.accent']], 'accent as a custom global colour');
        eq('$variable({"type":"color","value":{"name":"gcid-primary-color","settings":{}}})$', $first['color_references']['colors.primary']['reference']);
        eq(true, $first['color_references']['colors.primary']['built_in']);
        has(ok_call('admin', 'get_authoring_guide', ['topic' => 'variables'])->text, 'never a hard-coded hex');
        $vars = it_opt('et_divi_global_variables');
        eq('clamp(2.125rem, 2.0657vw + 1.6408rem, 3.5rem)', $vars['numbers'][$map['size.h1']]['value'], 'Size / H1 is a fluid clamp');
        eq('Size / H1', $vars['numbers'][$map['size.h1']]['label']);
        $count = count($vars['numbers']) + count($vars['fonts']) + count(it_opt('et_divi')['et_global_data']['global_colors']);

        $second = ok_call('admin', 'apply_design_system_to_divi', ['expected_state_hash' => it_vars_hash()])->data;
        eq($map, $second['mapping'], 'same ids the second time');
        eq(false, $second['saved'], 'nothing changed');
        $vars = it_opt('et_divi_global_variables');
        eq($count, count($vars['numbers']) + count($vars['fonts']) + count(it_opt('et_divi')['et_global_data']['global_colors']), 'never duplicated');

        $pinned = array_values(array_filter(ok_call('admin', 'list_variables')->data['snapshots'], static function ($s) {
            return $s['pinned'];
        }));
        eq(1, count($pinned), 'the state before the first apply is pinned');
        eq(0, $pinned[0]['variables'], 'pinned snapshot holds the original (empty) catalogue');

        // a changed design system updates the same variable
        ok_call('admin', 'set_design_system', ['radius' => '12px']);
        $third = ok_call('admin', 'apply_design_system_to_divi', ['expected_state_hash' => it_vars_hash()])->data;
        eq($map['radius.base'], $third['mapping']['radius.base']);
        eq('12px', it_opt('et_divi_global_variables')['numbers'][$map['radius.base']]['value']);

        $ds = ok_call('admin', 'get_design_system')->data;
        eq(true, $ds['divi_variables']['applied']);
        eq($map['colors.primary'], $ds['divi_variables']['roles']['colors.primary']['id']);
        ok(!isset($ds['design_system']['divi_variables']), 'the mapping is not part of the design system values');

        $example = ok_call('admin', 'get_design_example', ['kind' => 'cta_band'])->data;
        $json = json_encode($example['layout']);
        has($json, $map['colors.primary'], 'band colour references the global colour');
        has($json, $map['fonts.heading'], 'heading family references the font variable');
        eq(true, $example['divi_variables']['used']);
        $page = ok_call('admin', 'create_page', ['title' => 'Variabelen', 'layout' => $example['layout']])->data;
        eq(true, $page['saved'], 'a page built from the example passes validation');
        has(content_of($page['post_id']), $map['colors.primary']);

        // a mapped colour that disappears from Divi falls back to its literal value, and the answer says so
        $theme = it_opt('et_divi');
        unset($theme['et_global_data']['global_colors'][$map['colors.accent']]);
        update_option('et_divi', $theme);
        $fallback = ok_call('admin', 'get_design_example', ['kind' => 'cta_band'])->data;
        lacks(json_encode($fallback['layout']), $map['colors.accent'], 'no token for a missing colour');
        has(json_encode($fallback['layout']), '#e8590c', 'the accent is a literal again');
        has($fallback['divi_variables']['note'], 'colors.accent');
        in_list('colors.accent', ok_call('admin', 'get_design_system')->data['divi_variables']['missing_in_divi']);

        ok_call('admin', 'set_design_system', ['use_divi_variables' => false]);
        lacks(json_encode(ok_call('admin', 'get_design_example', ['kind' => 'cta_band'])->data['layout']), $map['colors.primary'], 'switch off gives literals');
    } finally {
        it_vars_reset();
    }
});

scenario('vars.presets_save_apply_restore', function () {
    it_vars_reset();
    try {
        $list = ok_call('admin', 'list_presets')->data;
        eq([], $list['presets']);
        $group = ['kind' => 'group', 'module_or_group' => 'divi/font', 'name' => 'Heading / H2', 'group_id' => 'title.decoration.font', 'module_name' => 'divi/heading',
            'attrs' => J('{"title":{"decoration":{"font":{"font":{"desktop":{"value":{"size":"40px"}}}}}}}')];
        err_call('admin', 'save_preset', $group, 'expected_state_hash');
        err_call('admin', 'save_preset', ['module_or_group' => 'divi/unknown-group'] + $group + ['expected_state_hash' => $list['state_hash']], 'not an option group');
        err_call('editor', 'save_preset', $group + ['expected_state_hash' => $list['state_hash']], 'manage_options');
        // the plugin's own value checks and Divi's sanitiser
        err_call('admin', 'save_preset', ['attrs' => J('{"title":{"decoration":{"font":{"font":{"desktop":{"value":{"color":"red;}body{display:none"}}}}}}}')] + $group + ['expected_state_hash' => $list['state_hash']], 'not allowed in a preset value');
        update_option('it_fake_no_sanitizer', '1');
        err_call('admin', 'save_preset', $group + ['expected_state_hash' => $list['state_hash']], 'sanitiser');
        delete_option('it_fake_no_sanitizer');
        eq(false, (bool) it_opt('builder_global_presets_d5'), 'nothing written by the refusals');
        $g = ok_call('admin', 'save_preset', $group + ['expected_state_hash' => $list['state_hash']])->data;
        eq(true, $g['verified']);
        $gid = $g['items'][0]['id'];
        ok(preg_match('/^[0-9a-f-]{36}$/', $gid) === 1, 'uuid');

        $element = ['kind' => 'element', 'module_or_group' => 'divi/heading', 'name' => 'Heading / Section title', 'attrs' => J('{"title":{"decoration":{"font":{"font":{"desktop":{"value":{"headingLevel":"h2"}}}}}}}'),
            'group_presets' => ['title.decoration.font' => $gid], 'make_default' => true];
        $e = ok_call('admin', 'save_preset', $element + ['expected_state_hash' => $g['state_hash']])->data;
        eq(true, $e['verified']);
        $eid = $e['items'][0]['id'];
        $stored = it_opt('builder_global_presets_d5');
        eq($eid, $stored['module']['divi/heading']['default']);
        eq(['presetId' => [$gid], 'groupName' => 'divi/font'], $stored['module']['divi/heading']['items'][$eid]['groupPresets']['title.decoration.font']);
        eq('title.decoration.font', $stored['group']['divi/font']['items'][$gid]['groupId']);

        // same name: refused without overwrite, then updated instead of duplicated
        err_call('admin', 'save_preset', $element + ['expected_state_hash' => $e['state_hash']], 'already exists');
        $again = ok_call('admin', 'save_preset', $element + ['overwrite' => true, 'expected_state_hash' => $e['state_hash']])->data;
        eq($eid, $again['items'][0]['id']);
        eq('update', $again['items'][0]['action']);

        // apply to a heading module of a page
        $layout = [['module' => 'divi/section', 'children' => [['module' => 'divi/row', 'children' => [['module' => 'divi/column', 'children' => [
            ['module' => 'divi/heading', 'attrs' => ['title' => ['innerContent' => ['desktop' => ['value' => 'Kop']]]]],
        ]]]]]]];
        $page = ok_call('admin', 'create_page', ['title' => 'Presets', 'layout' => $layout])->data;
        $pageData = get_page_data('admin', $page['post_id']);
        err_call('admin', 'apply_preset', ['post_id' => $page['post_id'], 'path' => '0.0.0.0', 'preset_id' => $eid], 'expected');
        $applied = ok_call('admin', 'apply_preset', ['post_id' => $page['post_id'], 'path' => '0.0.0.0', 'preset_id' => $eid, 'group_presets' => ['title.decoration.font' => $gid], 'expected_content_hash' => $pageData['content_hash']])->data;
        eq(true, $applied['saved']);
        has(content_of($page['post_id']), '"modulePreset":["' . $eid . '"]');
        has(content_of($page['post_id']), '"groupPreset":{"title.decoration.font":{"presetId":["' . $gid . '"],"groupName":"divi/font"}}');

        // restoring the empty store keeps the presets the page still uses
        $snaps = ok_call('admin', 'list_presets')->data;
        $oldest = end($snaps['snapshots']);
        $kept = ok_call('admin', 'restore_presets', ['index' => $oldest['index'], 'expected_state_hash' => $snaps['state_hash']])->data;
        eq(true, $kept['verified']);
        in_list($eid, $kept['kept_in_use']);
        in_list($gid, $kept['kept_in_use']);
        ok(isset(it_opt('builder_global_presets_d5')['module']['divi/heading']['items'][$eid]), 'used preset survives the restore');

        $state = ok_call('admin', 'list_presets')->data;
        $usage = ok_call('admin', 'find_preset_usage', ['preset_id' => $gid])->data;
        eq($page['post_id'], $usage['posts'][0]['post_id']);
        in_list($eid, $usage['presets'], 'nested in the element preset');
        err_call('admin', 'delete_preset', ['preset_id' => $eid, 'expected_state_hash' => $state['state_hash']], 'still used');

        wp_delete_post($page['post_id'], true);
        $deleted = ok_call('admin', 'delete_preset', ['preset_id' => $eid, 'expected_state_hash' => $state['state_hash']])->data;
        eq(true, $deleted['verified']);
        $snaps = ok_call('admin', 'list_presets')->data;
        $newest = $snaps['snapshots'][0];
        $restored = ok_call('admin', 'restore_presets', ['index' => $newest['index'], 'expected_state_hash' => $snaps['state_hash']])->data;
        eq(true, $restored['verified']);
        ok(isset(it_opt('builder_global_presets_d5')['module']['divi/heading']['items'][$eid]), 'deleted preset restored');
    } finally {
        it_vars_reset();
    }
});

scenario('vars.starter_presets_and_effects', function () {
    it_vars_reset();
    try {
        ok_call('admin', 'set_design_system', IT_DESIGN);
        ok_call('admin', 'apply_design_system_to_divi', ['expected_state_hash' => it_vars_hash()]);
        $dry = ok_call('admin', 'create_starter_presets', ['dry_run' => true])->data;
        ok(count($dry['items']) >= 10, 'starter set planned');
        ok(count($dry['skipped']) >= 1, 'unverified parts are listed as skipped');
        $hash = ok_call('admin', 'list_presets')->data['state_hash'];
        $made = ok_call('admin', 'create_starter_presets', ['expected_state_hash' => $hash])->data;
        eq(true, $made['verified']);
        $stored = it_opt('builder_global_presets_d5');
        eq('', $stored['module']['divi/button']['default'], 'no default unless asked');
        $count = count(ok_call('admin', 'list_presets')->data['presets']);
        err_call('admin', 'create_starter_presets', ['expected_state_hash' => $made['state_hash']], 'overwrite');
        $again = ok_call('admin', 'create_starter_presets', ['overwrite' => true, 'make_default' => true, 'expected_state_hash' => $made['state_hash']])->data;
        $button = it_opt('builder_global_presets_d5')['module']['divi/button'];
        eq('Button / Primary', $button['items'][$button['default']]['name']);
        has(json_encode($button['items'][$button['default']]['attrs']), 'gcid-', 'button colour references the global colour');
        ok(count(array_filter(ok_call('admin', 'list_presets')->data['snapshots'], static function ($s) {
            return $s['pinned'];
        })) === 1, 'the state before the first starter run is pinned');
        eq(['update'], array_values(array_unique(array_column($again['items'], 'action'))), 'second run updates');
        eq($count, count(ok_call('admin', 'list_presets')->data['presets']), 'no duplicates');

        $recipe = ok_call('admin', 'get_effect_recipe', ['effect' => 'image_shadow'])->data;
        eq('image.decoration.boxShadow', $recipe['path']);
        eq('source-derived, not yet rendered', $recipe['status']);
        ok(json_decode($recipe['example_json']) !== null, 'example is JSON');
        err_call('admin', 'get_effect_recipe', ['effect' => 'sparkles'], 'Unknown effect');
        has(ok_call('admin', 'get_authoring_guide', ['topic' => 'variables'])->text, 'get_effect_recipe');
    } finally {
        it_vars_reset();
    }
});
