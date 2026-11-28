<?php
// find_unused_design_data and cleanup_design_data: unused and orphaned presets, variables and global colours.
// Uses mu-plugins/fake-global-data.php (GlobalData, GlobalPreset) and the canvas post type of fake-canvas-icons.php.

const IT_CLEAN_OPTIONS = ['et_divi_global_variables', 'et_divi', 'builder_global_presets_d5', 'divi5_mcp_variable_snapshots', 'divi5_mcp_preset_snapshots',
    'divi5_mcp_variable_snapshot_pinned', 'divi5_mcp_preset_snapshot_pinned', 'it_fake_gd_silent', 'it_fake_gd_locked', 'it_fake_no_sanitizer'];

function it_clean_reset(): void
{
    foreach (IT_CLEAN_OPTIONS as $option) {
        delete_option($option);
    }
    it_canvas_reset();
}

/** An option as stored now (the HTTP requests write it; this process may have it cached). */
function it_clean_opt(string $name)
{
    wp_cache_delete($name, 'options');
    wp_cache_delete('alloptions', 'options');
    wp_cache_delete('notoptions', 'options');
    return get_option($name);
}

/**
 * Presets, variables and colours in Divi's stores, and content that uses some of them:
 * a page, a canvas, a Theme Builder layout, a library item, another preset and another variable.
 */
function it_clean_fixture(): array
{
    $item = static function (string $id, string $name, array $more = []): array {
        return ['id' => $id, 'name' => $name, 'created' => 1, 'updated' => 1, 'version' => '5.18.2', 'type' => 'module', 'attrs' => ['module' => ['decoration' => ['spacing' => ['desktop' => ['value' => ['padding' => ['top' => '10px']]]]]]]] + $more;
    };
    update_option('builder_global_presets_d5', [
        'module' => [
            'divi/button' => ['default' => 'it-btn-default', 'items' => [
                'it-btn-default' => $item('it-btn-default', 'Button / Default'),
                'it-btn-unused' => $item('it-btn-unused', 'Button / Unused'),
                'it-btn-page' => $item('it-btn-page', 'Button / On a page', ['groupPresets' => ['button.decoration.font' => ['presetId' => ['it-font-nested']]]]),
                'it-btn-canvas' => $item('it-btn-canvas', 'Button / In a canvas'),
                'it-btn-interaction' => $item('it-btn-interaction', 'Button / Added by an interaction'),
            ]],
            'divi/text' => ['default' => '', 'items' => [
                'it-text-header' => $item('it-text-header', 'Text / In a header layout'),
                'it-text-library' => $item('it-text-library', 'Text / In the library'),
                // its attrs use the colour gcid-itinpreset
                'it-text-unused' => ['attrs' => ['content' => ['decoration' => ['bodyFont' => ['body' => ['font' => ['desktop' => ['value' => ['color' => 'gcid-itinpreset']]]]]]]]] + $item('it-text-unused', 'Text / Unused'),
            ]],
            'thirdparty/slider' => ['default' => '', 'items' => [
                'it-orphan' => $item('it-orphan', 'Slider / Orphan'),
            ]],
        ],
        'group' => [
            'divi/font' => ['default' => '', 'items' => [
                'it-font-nested' => ['groupId' => 'button.decoration.font', 'moduleName' => 'divi/button', 'type' => 'group'] + $item('it-font-nested', 'Type / Nested'),
                'it-font-unused' => ['groupId' => 'button.decoration.font', 'moduleName' => 'divi/button', 'type' => 'group'] + $item('it-font-unused', 'Type / Unused'),
            ]],
        ],
    ], false);
    $var = static function (string $id, string $label, string $value, string $status = 'active'): array {
        return ['id' => $id, 'label' => $label, 'value' => $value, 'status' => $status];
    };
    update_option('et_divi_global_variables', [
        'numbers' => [
            'gvid-itonpage01' => $var('gvid-itonpage01', 'Space / On a page', '4rem'),
            'gvid-itunused01' => $var('gvid-itunused01', 'Space / Unused', '1rem'),
            'gvid-itincanvas' => $var('gvid-itincanvas', 'Space / In a canvas', '2rem'),
            'gvid-italiased1' => $var('gvid-italiased1', 'Space / Base', '1rem'),
            'gvid-italiasof1' => $var('gvid-italiasof1', 'Space / Double', 'calc(var(--gvid-italiased1) * 2)'),
            'gvid-itarchived' => $var('gvid-itarchived', 'Space / Archived', '3rem', 'archived'),
        ],
        'strings' => ['gvid-itstring01' => $var('gvid-itstring01', 'Text / Unused', 'Hello')],
    ], false);
    update_option('et_divi', ['et_global_data' => ['global_colors' => [
        'gcid-itunused01' => ['color' => '#ff0000', 'label' => 'Brand / Unused', 'status' => 'active', 'folder' => '', 'usedInPosts' => []],
        'gcid-itinpreset' => ['color' => '#00ff00', 'label' => 'Brand / In a preset', 'status' => 'active', 'folder' => '', 'usedInPosts' => []],
        'gcid-itincss001' => ['color' => '#0000ff', 'label' => 'Brand / In page CSS', 'status' => 'active', 'folder' => '', 'usedInPosts' => []],
    ]]]);

    $v = '"builderVersion":"5.18.2"';
    // Divi writes a quote inside a block-comment value as backslash-u0022 and "--" as two backslash-u002d.
    $q = chr(92) . 'u0022';
    $dash = chr(92) . 'u002d';
    $wrap = static function (string $modules) use ($v): string {
        return '<!-- wp:divi/placeholder --><!-- wp:divi/section {' . $v . '} --><!-- wp:divi/row {' . $v . '} --><!-- wp:divi/column {' . $v . '} -->' . $modules
            . '<!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section --><!-- /wp:divi/placeholder -->';
    };
    $page = make_post(['title' => 'Cleanup page', 'content' => $wrap(
        '<!-- wp:divi/button {' . $v . ',"modulePreset":["it-btn-page"],"module":{"decoration":{"spacing":{"desktop":{"value":{"padding":{"top":"$variable({' . $q . 'type' . $q . ':' . $q . 'content' . $q . ',' . $q . 'value' . $q . ':{' . $q . 'name' . $q . ':' . $q . 'gvid-itonpage01' . $q . '}})$"}}}}}}} /-->'
        // an interaction that adds a preset mentions its id outside modulePreset / groupPreset
        . '<!-- wp:divi/text {' . $v . ',"module":{"decoration":{"interactions":{"desktop":{"value":{"interactions":[{"id":"x1","trigger":"click","effect":"addPreset","presetId":"it-btn-interaction","target":{"targetClass":"et-interaction-target-zz"}}]}}},"spacing":{"desktop":{"value":{"margin":{"top":"var(' . $dash . $dash . 'gvid-itmissing1)"}}}}}}} /-->'
    ), 'meta' => ['_et_pb_custom_css' => '.x{color:var(--gcid-itincss001)}']]);
    $canvas = it_canvas_post(['parent' => $page, 'title' => 'Cleanup canvas', 'content' => $wrap(
        '<!-- wp:divi/button {' . $v . ',"modulePreset":["it-btn-canvas"],"module":{"decoration":{"sizing":{"desktop":{"value":{"width":"var(' . $dash . $dash . 'gvid-itincanvas)"}}}}}} /-->'
    )]);
    $header = make_post(['type' => 'et_header_layout', 'status' => 'publish', 'title' => 'Cleanup header', 'content' => $wrap('<!-- wp:divi/text {' . $v . ',"modulePreset":["it-text-header"]} /-->')]);
    $library = make_post(['type' => 'et_pb_layout', 'status' => 'publish', 'title' => 'Cleanup library item', 'content' => $wrap('<!-- wp:divi/text {' . $v . ',"modulePreset":["it-text-library"]} /-->')]);
    return ['page' => $page, 'canvas' => $canvas, 'header' => $header, 'library' => $library];
}

function it_clean_by_id(array $items): array
{
    $out = [];
    foreach ($items as $item) {
        $out[$item['id']] = $item;
    }
    return $out;
}

scenario('cleanup.report_unused_and_orphaned', function () {
    it_clean_reset();
    try {
        $posts = it_clean_fixture();
        in_list('find_unused_design_data', tool_names('editor'), 'editors may read the report');
        not_in_list('find_unused_design_data', tool_names('subscriber'));

        $report = ok_call('admin', 'find_unused_design_data')->data;
        ok(is_string($report['state_hash']) && strlen($report['state_hash']) === 16, 'state hash');
        $presets = $report['presets'];
        eq(11, $presets['total']);
        eq(11, $presets['checked']);
        eq(null, $presets['next_offset']);
        eq(false, $presets['scan_truncated']);
        eq(['in_use' => 7, 'unused' => 4], $presets['counts']);
        $rows = it_clean_by_id($presets['items']);
        $ids = array_keys($rows);
        sort($ids);
        eq(['it-btn-unused', 'it-font-unused', 'it-orphan', 'it-text-unused'], $ids, 'only what nothing uses is listed by default');
        foreach ($rows as $row) {
            eq('unused', $row['state']);
            eq(true, $row['removable']);
        }
        eq(true, $rows['it-orphan']['orphaned']);
        has($rows['it-orphan']['orphan_reason'], 'thirdparty/slider');
        eq(false, $rows['it-btn-unused']['orphaned']);
        eq('group', $rows['it-font-unused']['kind']);
        eq('divi/font', $rows['it-font-unused']['group']);
        eq([], $presets['missing_references']);

        $variables = $report['variables'];
        $vrows = it_clean_by_id($variables['items']);
        $vids = array_keys($vrows);
        sort($vids);
        eq(['gcid-itunused01', 'gvid-italiasof1', 'gvid-itstring01', 'gvid-itunused01'], $vids, 'a variable that only points at another one is itself unused');
        foreach ($vrows as $row) {
            eq('unused', $row['state']);
            eq(true, $row['removable']);
        }
        eq('colors', $vrows['gcid-itunused01']['type']);
        eq('strings', $vrows['gvid-itstring01']['type']);
        $missing = it_clean_by_id($variables['missing_references']);
        eq(['id' => 'gvid-itmissing1', 'posts' => [$posts['page']], 'in_presets' => false], $missing['gvid-itmissing1'] ?? null, 'an id a page references that is not stored');
        eq(false, $variables['scan_truncated']);

        // With include_used every row says where it is used: page, canvas, Theme Builder layout, library, preset, variable, CSS.
        $all = ok_call('admin', 'find_unused_design_data', ['include_used' => true])->data;
        $p = it_clean_by_id($all['presets']['items']);
        eq(11, count($p));
        has($p['it-btn-default']['reason'], 'default preset of divi/button');
        eq(1, $p['it-btn-page']['used_on_posts']);
        eq(1, $p['it-btn-canvas']['used_on_posts'], 'a preset used only in a canvas is in use');
        eq(1, $p['it-text-header']['used_on_posts'], 'Theme Builder layout');
        eq(1, $p['it-text-library']['used_on_posts'], 'library item');
        eq(['it-btn-page'], $p['it-font-nested']['nested_in']);
        eq('in_use', $p['it-btn-interaction']['state'], 'a preset an interaction adds is in use');
        has($p['it-btn-interaction']['reason'], 'interaction');
        foreach (['it-btn-default', 'it-btn-page', 'it-btn-canvas', 'it-text-header', 'it-text-library', 'it-font-nested', 'it-btn-interaction'] as $id) {
            eq(false, $p[$id]['removable'], $id);
        }
        $vAll = it_clean_by_id($all['variables']['items']);
        eq('in_use', $vAll['gvid-itonpage01']['state']);
        eq('in_use', $vAll['gvid-itincanvas']['state'], 'a variable used only in a canvas is in use');
        eq(['gvid-italiasof1'], $vAll['gvid-italiased1']['used_by'], 'the value of another variable');
        eq(true, $vAll['gcid-itinpreset']['used_in_presets']);
        eq('in_use', $vAll['gcid-itincss001']['state'], 'page CSS');
        eq('retired', $vAll['gvid-itarchived']['state']);
        eq('built_in', $vAll['gcid-primary-color']['state']);

        // Parts and paging.
        $onlyPresets = ok_call('admin', 'find_unused_design_data', ['kind' => 'presets', 'limit' => 4])->data;
        ok(!isset($onlyPresets['variables']), 'kind presets leaves variables out');
        eq(4, $onlyPresets['presets']['checked']);
        eq(4, $onlyPresets['presets']['next_offset']);
        has(implode(' ', $onlyPresets['notes']), 'offset 4');
        $next = ok_call('admin', 'find_unused_design_data', ['kind' => 'presets', 'limit' => 4, 'offset' => 8])->data;
        eq(3, $next['presets']['checked']);
        eq(null, $next['presets']['next_offset']);
        ok(!isset(ok_call('admin', 'find_unused_design_data', ['kind' => 'variables'])->data['presets']), 'kind variables leaves presets out');
        err_call('admin', 'find_unused_design_data', ['kind' => 'fonts'], '"kind" must be');

        // The report changed nothing.
        eq($report['state_hash'], ok_call('admin', 'find_unused_design_data')->data['state_hash']);
        eq(false, (bool) it_clean_opt('divi5_mcp_preset_snapshots'));
    } finally {
        it_clean_reset();
    }
});

scenario('cleanup.remove_named_list_after_dry_run', function () {
    it_clean_reset();
    try {
        it_clean_fixture();
        $presetsBefore = it_clean_opt('builder_global_presets_d5');
        $variablesBefore = it_clean_opt('et_divi_global_variables');
        $ids = ['preset_ids' => ['it-btn-unused', 'it-orphan', 'it-font-unused'], 'variable_ids' => ['gvid-itunused01', 'gcid-itunused01']];

        err_call('editor', 'cleanup_design_data', $ids, 'manage_options');
        err_call('admin', 'cleanup_design_data', [], 'preset_ids and/or variable_ids');
        err_call('admin', 'cleanup_design_data', ['preset_ids' => 'it-btn-unused'], 'must be a list');
        err_call('admin', 'cleanup_design_data', ['variable_ids' => ['not-a-variable']], 'not a gvid');
        err_call('admin', 'cleanup_design_data', ['preset_ids' => ['bad id!']], 'not a preset id');

        // Anything in use refuses the whole call, and says which id and why.
        $inUse = err_call('admin', 'cleanup_design_data', ['preset_ids' => ['it-btn-unused', 'it-btn-page', 'it-btn-default', 'it-nope', 'it-btn-canvas', 'it-btn-interaction'], 'dry_run' => false, 'expected_state_hash' => 'x']);
        has($inUse->text, 'Nothing was removed');
        has($inUse->text, '"it-btn-page" (Button / On a page) cannot be removed');
        has($inUse->text, 'default preset');
        has($inUse->text, 'Preset "it-nope" does not exist');
        has($inUse->text, '"it-btn-canvas"');
        has($inUse->text, '"it-btn-interaction"');
        lacks($inUse->text, '"it-btn-unused" (', 'the removable one is not blamed');
        $varInUse = err_call('admin', 'cleanup_design_data', ['variable_ids' => ['gvid-itonpage01', 'gvid-itincanvas', 'gvid-italiased1', 'gcid-itinpreset', 'gcid-itincss001', 'gcid-primary-color', 'gvid-itarchived']]);
        foreach (['gvid-itonpage01', 'gvid-itincanvas', 'gvid-italiased1', 'gcid-itinpreset', 'gcid-itincss001', 'gcid-primary-color', 'gvid-itarchived'] as $id) {
            has($varInUse->text, '"' . $id . '"');
        }
        has($varInUse->text, 'Customizer colour');
        has($varInUse->text, 'the value of gvid-italiasof1');

        // Step 1: the dry run is the default and changes nothing.
        $dry = ok_call('admin', 'cleanup_design_data', $ids)->data;
        eq(true, $dry['dry_run']);
        eq(false, $dry['removed']);
        eq(['it-btn-unused', 'it-orphan', 'it-font-unused'], array_column($dry['would_delete_presets'], 'id'));
        eq(['gvid-itunused01', 'gcid-itunused01'], array_column($dry['would_retire_variables'], 'id'));
        has($dry['next_step'], $dry['state_hash']);
        eq($presetsBefore, it_clean_opt('builder_global_presets_d5'), 'dry run: presets untouched');
        eq($variablesBefore, it_clean_opt('et_divi_global_variables'), 'dry run: variables untouched');
        eq(false, (bool) it_clean_opt('divi5_mcp_preset_snapshots'), 'dry run: no snapshot');

        // Step 2 needs the hash of that preview.
        err_call('admin', 'cleanup_design_data', $ids + ['dry_run' => false], 'expected_state_hash');
        err_call('admin', 'cleanup_design_data', $ids + ['dry_run' => false, 'expected_state_hash' => 'stale'], 'changed since the dry run');
        eq($presetsBefore, it_clean_opt('builder_global_presets_d5'));

        $done = ok_call('admin', 'cleanup_design_data', $ids + ['dry_run' => false, 'expected_state_hash' => $dry['state_hash']])->data;
        eq(true, $done['removed']);
        eq(true, $done['verified']);
        eq([], $done['errors']);
        eq(['it-btn-unused', 'it-orphan', 'it-font-unused'], array_column($done['deleted_presets'], 'id'));
        eq(['gvid-itunused01', 'gcid-itunused01'], array_column($done['retired_variables'], 'id'));
        ok($done['state_hash'] !== $dry['state_hash'], 'a new state hash');

        $stored = it_clean_opt('builder_global_presets_d5');
        ok(!isset($stored['module']['divi/button']['items']['it-btn-unused']), 'preset deleted');
        ok(!isset($stored['module']['thirdparty/slider']['items']['it-orphan']), 'orphaned preset deleted');
        ok(!isset($stored['group']['divi/font']['items']['it-font-unused']), 'group preset deleted');
        ok(isset($stored['module']['divi/button']['items']['it-btn-page'], $stored['module']['divi/button']['items']['it-btn-default'], $stored['group']['divi/font']['items']['it-font-nested']), 'the others are kept');
        eq('it-btn-default', $stored['module']['divi/button']['default'], 'the default is kept');
        $vars = it_clean_opt('et_divi_global_variables');
        eq('archived', $vars['numbers']['gvid-itunused01']['status'], 'Divi never deletes a variable: archived');
        eq('active', $vars['numbers']['gvid-itonpage01']['status']);
        $colors = it_clean_opt('et_divi')['et_global_data']['global_colors'];
        eq('inactive', $colors['gcid-itunused01']['status'], 'a colour is set inactive');
        eq('active', $colors['gcid-itinpreset']['status']);

        // The report no longer offers them; the same call again is refused (they are gone or retired).
        $after = ok_call('admin', 'find_unused_design_data')->data;
        eq(['it-text-unused'], array_column($after['presets']['items'], 'id'));
        err_call('admin', 'cleanup_design_data', $ids, 'does not exist');

        // The existing restore tools bring everything back.
        $list = ok_call('admin', 'list_presets')->data;
        eq('cleanup_design_data', $list['snapshots'][0]['reason']);
        has($done['restore_presets'], 'index: ' . $list['snapshots'][0]['index']);
        $restored = ok_call('admin', 'restore_presets', ['index' => $list['snapshots'][0]['index'], 'expected_state_hash' => $list['state_hash']])->data;
        eq(true, $restored['restored']);
        eq($presetsBefore, it_clean_opt('builder_global_presets_d5'), 'presets are back exactly');
        $vlist = ok_call('admin', 'list_variables')->data;
        eq('cleanup_design_data', $vlist['snapshots'][0]['reason']);
        $vrestored = ok_call('admin', 'restore_variables', ['index' => $vlist['snapshots'][0]['index'], 'expected_state_hash' => $vlist['state_hash']])->data;
        eq(true, $vrestored['restored']);
        eq('active', it_clean_opt('et_divi_global_variables')['numbers']['gvid-itunused01']['status']);
        eq('active', it_clean_opt('et_divi')['et_global_data']['global_colors']['gcid-itunused01']['status']);

        // A preset whose only user is removed becomes removable: here the colour used by an unused preset.
        $dry2 = ok_call('admin', 'cleanup_design_data', ['preset_ids' => ['it-text-unused']])->data;
        ok_call('admin', 'cleanup_design_data', ['preset_ids' => ['it-text-unused'], 'dry_run' => false, 'expected_state_hash' => $dry2['state_hash']]);
        $dry3 = ok_call('admin', 'cleanup_design_data', ['variable_ids' => ['gcid-itinpreset']])->data;
        eq(['gcid-itinpreset'], array_column($dry3['would_retire_variables'], 'id'));

        // Divi refusing the write (its role editor): nothing is reported as removed.
        update_option('it_fake_gd_silent', '1');
        $silent = ok_call('admin', 'cleanup_design_data', ['variable_ids' => ['gcid-itinpreset', 'gvid-itstring01']])->data;
        $failed = ok_call('admin', 'cleanup_design_data', ['variable_ids' => ['gcid-itinpreset', 'gvid-itstring01'], 'dry_run' => false, 'expected_state_hash' => $silent['state_hash']])->data;
        eq(false, $failed['removed']);
        eq(false, $failed['verified']);
        ok(count($failed['errors']) > 0, 'the failure is reported');
        delete_option('it_fake_gd_silent');
        eq('active', it_clean_opt('et_divi_global_variables')['strings']['gvid-itstring01']['status']);
    } finally {
        it_clean_reset();
    }
});
