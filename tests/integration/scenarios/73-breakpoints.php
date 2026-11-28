<?php
// Divi's seven breakpoints: site_info reports the site's set, the validator accepts every breakpoint and warns about
// one that is not enabled, get_attribute_reference and the guide name them. The stack has no real Divi: the option
// et_divi_builder_breakpoints is written the way Divi 5.18.2 stores it (Framework/Breakpoint/Breakpoint.php).

/** A layout whose text module has a padding at each of the given breakpoints. */
function bp73_layout(array $breakpoints): array
{
    $spacing = [];
    foreach ($breakpoints as $name) {
        $spacing[$name] = ['value' => ['padding' => ['top' => '10px']]];
    }
    $layout = layout_of(['<p>Breakpoints</p>']);
    $layout[0]['children'][0]['children'][0]['children'][0]['attrs']['module'] = ['decoration' => ['spacing' => $spacing]];
    return $layout;
}

/** @return string[] the warnings about breakpoints */
function bp73_warnings(array $warnings): array
{
    return array_values(array_filter($warnings, static function ($w): bool {
        return is_string($w) && strpos($w, 'not enabled on this site') !== false;
    }));
}

function bp73_item(array $report, string $name): array
{
    foreach ($report['items'] as $item) {
        if ($item['name'] === $name) {
            return $item;
        }
    }
    it_fail('breakpoint ' . $name . ' is not in site_info');
    return [];
}

scenario('breakpoints.site_info_defaults', function () {
    delete_option('et_divi_builder_breakpoints');
    $bp = ok_call('admin', 'site_info')->data['breakpoints'];
    eq(['phone', 'tablet', 'desktop'], $bp['enabled']);
    eq(['phoneWide', 'tabletWide', 'widescreen', 'ultraWide'], $bp['disabled']);
    eq(7, count($bp['items']), 'all seven breakpoints are listed');
    eq('767px', bp73_item($bp, 'phone')['max_width']);
    eq('0-767px', bp73_item($bp, 'phone')['applies_to']);
    eq('980px', bp73_item($bp, 'tablet')['max_width']);
    eq('768-980px', bp73_item($bp, 'tablet')['applies_to']);
    eq(true, bp73_item($bp, 'desktop')['base']);
    eq('981px and up', bp73_item($bp, 'desktop')['applies_to']);
    eq('860px', bp73_item($bp, 'phoneWide')['max_width']);
    eq('1024px', bp73_item($bp, 'tabletWide')['max_width']);
    eq('1280px', bp73_item($bp, 'widescreen')['min_width']);
    eq('1440px', bp73_item($bp, 'ultraWide')['min_width']);
    eq(false, bp73_item($bp, 'ultraWide')['enabled']);
    ok(!isset(bp73_item($bp, 'ultraWide')['applies_to']), 'a disabled breakpoint covers no range');
    // The fields site_info had before are still there.
    $info = ok_call('editor', 'site_info')->data;
    foreach (['plugin_version', 'divi', 'page_tools', 'tool_groups', 'breakpoints'] as $key) {
        ok(array_key_exists($key, $info), 'site_info still has ' . $key);
    }
});

scenario('breakpoints.site_info_custom_set', function () {
    try {
        update_option('et_divi_builder_breakpoints', ['items' => [
            'phone' => ['enable' => true, 'maxWidth' => ['value' => '600px'], 'order' => 10, 'name' => 'phone'],
            'tablet' => ['enable' => false, 'order' => 30, 'name' => 'tablet'],
            'tabletWide' => ['enable' => true, 'order' => 40, 'name' => 'tabletWide'],
            'desktop' => ['enable' => true, 'baseDevice' => true, 'order' => 50, 'name' => 'desktop'],
            'widescreen' => ['enable' => true, 'minWidth' => ['value' => '1300px'], 'order' => 60, 'name' => 'widescreen'],
        ]]);
        $bp = ok_call('admin', 'site_info')->data['breakpoints'];
        eq(['phone', 'tabletWide', 'desktop', 'widescreen'], $bp['enabled']);
        eq(['phoneWide', 'tablet', 'ultraWide'], $bp['disabled']);
        eq('600px', bp73_item($bp, 'phone')['max_width']);
        eq('767px', bp73_item($bp, 'phone')['default'], 'a changed width names Divi\'s default');
        eq('601-1024px', bp73_item($bp, 'tabletWide')['applies_to']);
        eq('1025-1299px', bp73_item($bp, 'desktop')['applies_to']);
        eq('1300px and up', bp73_item($bp, 'widescreen')['applies_to']);

        // The validator follows the site: tablet is off here, tabletWide is on.
        $out = ok_call('admin', 'validate_layout', ['layout' => bp73_layout(['desktop', 'tablet', 'tabletWide'])])->data;
        eq([], $out['errors']);
        $warnings = bp73_warnings($out['warnings']);
        eq(1, count($warnings), 'one breakpoint warning');
        has($warnings[0], 'the breakpoint tablet, which is not enabled');
        has($warnings[0], 'Enabled here: phone, tabletWide, desktop, widescreen');

        $topic = ok_call('admin', 'get_authoring_guide', ['topic' => 'breakpoints'])->text;
        has($topic, '- tabletWide: 601-1024px');
        has($topic, 'Not enabled here: phoneWide, tablet, ultraWide');
    } finally {
        delete_option('et_divi_builder_breakpoints');
    }
});

scenario('breakpoints.validator_accepts_all_and_warns', function () {
    delete_option('et_divi_builder_breakpoints');
    $all = ['phone', 'phoneWide', 'tablet', 'tabletWide', 'desktop', 'widescreen', 'ultraWide'];

    // The classic three: exactly as before, no word about breakpoints.
    $classic = ok_call('admin', 'validate_layout', ['layout' => bp73_layout(['desktop', 'tablet', 'phone'])])->data;
    eq([], $classic['errors']);
    eq([], bp73_warnings($classic['warnings']));

    // All seven: accepted (no error), one warning that names the four that are off.
    $out = ok_call('admin', 'validate_layout', ['layout' => bp73_layout($all)])->data;
    eq([], $out['errors'], 'every breakpoint Divi knows is accepted');
    $warnings = bp73_warnings($out['warnings']);
    eq(1, count($warnings));
    has($warnings[0], '0.0.0.0 (divi/text): has values for the breakpoints phoneWide, tabletWide, widescreen, ultraWide');
    has($warnings[0], 'Enabled here: phone, tablet, desktop');

    // create_page and update_module save such a layout and repeat the warning.
    $created = ok_call('admin', 'create_page', ['title' => 'IT breakpoints', 'layout' => bp73_layout(['desktop', 'ultraWide'])])->data;
    eq(true, $created['saved']);
    eq(1, count(bp73_warnings($created['warnings'])));
    $id = (int) $created['post_id'];
    has(content_of($id), '"ultraWide"');
    $page = get_page_data('admin', $id);
    $hash = $page['content_hash'];
    $updated = ok_call('admin', 'update_module', [
        'post_id' => $id,
        'path' => '0.0.0.0',
        'expected_content_hash' => $hash,
        'attrs' => ['module' => ['decoration' => ['spacing' => ['widescreen' => ['value' => ['padding' => ['top' => '30px']]]]]]],
    ])->data;
    eq(true, $updated['saved']);
    has(implode("\n", bp73_warnings($updated['warnings'])), 'widescreen, ultraWide', 'the warning names both, smallest first');
    has(content_of($id), '"widescreen"');

    // With every breakpoint switched on in Divi the warning is gone.
    try {
        $items = [];
        foreach ($all as $name) {
            $items[$name] = ['enable' => true, 'name' => $name];
        }
        update_option('et_divi_builder_breakpoints', ['items' => $items]);
        $on = ok_call('admin', 'validate_layout', ['layout' => bp73_layout($all)])->data;
        eq([], $on['errors']);
        eq([], bp73_warnings($on['warnings']));
        eq($all, ok_call('admin', 'site_info')->data['breakpoints']['enabled']);
    } finally {
        delete_option('et_divi_builder_breakpoints');
        wp_delete_post($id, true);
    }
});

scenario('breakpoints.attribute_reference_names_them', function () {
    delete_option('et_divi_builder_breakpoints');
    $list = ok_call('admin', 'get_attribute_reference', ['module' => 'divi/blurb'])->data;
    eq(['phone', 'tablet', 'desktop'], $list['breakpoints']['enabled']);
    eq(7, count($list['breakpoints']['all']));
    $group = ok_call('admin', 'get_attribute_reference', ['module' => 'divi/blurb', 'group' => 'module.decoration.animation'])->data;
    eq(['phone', 'tablet', 'desktop'], $group['breakpoints']['enabled']);
    foreach (['phoneWide', 'tabletWide', 'widescreen', 'ultraWide'] as $name) {
        has($group['breakpoints']['note'], $name);
        in_list($name, $group['breakpoints']['all']);
    }
    has($group['attribute_path'], 'device desktop|tablet|phone', 'the path text is unchanged');
});
