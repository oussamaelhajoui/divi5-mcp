<?php
// Divi 5 modules of another plugin (the invented Acme set of mu-plugins/fake-third-party-modules.php): listing,
// schema, attribute reference and starter. Scenarios 80-83 share the helpers of this file.

/** Switches the invented module set on for the body and off again afterwards, whatever happens. */
function it_tp_with(array $options, callable $body): void
{
    $all = ['it_fake_third_party', 'it_fake_third_party_descriptor', 'it_fake_third_party_elho'];
    foreach ($all as $name) {
        delete_option($name);
    }
    foreach (['it_fake_third_party' => 'on'] + $options as $name => $value) {
        update_option($name, $value);
    }
    flush_plugin_caches();
    try {
        $body();
    } finally {
        foreach ($all as $name) {
            delete_option($name);
        }
        flush_plugin_caches();
    }
}

function it_tp_value(string $text): array
{
    return ['innerContent' => ['desktop' => ['value' => $text]]];
}

/** section > row > column > the given modules. */
function it_tp_layout(array $modules, array $rowAttrs = []): array
{
    $row = ['module' => 'divi/row', 'children' => [['module' => 'divi/column', 'children' => $modules]]];
    if ($rowAttrs !== []) {
        $row['attrs'] = $rowAttrs;
    }
    return [['module' => 'divi/section', 'children' => [$row]]];
}

/** The front-end HTML of a published post, following the redirect to its permalink when there is one. */
function it_tp_front(int $id): string
{
    clean_post_cache($id);
    $link = (string) get_permalink($id);
    $resp = it_http('GET', (string) parse_url($link, PHP_URL_PATH) . (parse_url($link, PHP_URL_QUERY) ? '?' . parse_url($link, PHP_URL_QUERY) : ''));
    foreach ($resp->headers as $name => $value) {
        if (strtolower((string) $name) === 'location' && in_array($resp->status, [301, 302], true)) {
            $target = is_array($value) ? (string) reset($value) : (string) $value;
            $resp = it_http('GET', (string) parse_url($target, PHP_URL_PATH) . (parse_url($target, PHP_URL_QUERY) ? '?' . parse_url($target, PHP_URL_QUERY) : ''));
            break;
        }
    }
    eq(200, $resp->status, 'front end of post ' . $id);
    return $resp->raw;
}

function it_tp_gallery(?array $children = null): array
{
    return [
        'module' => 'acme/gallery',
        'attrs' => ['title' => it_tp_value('Our work'), 'columns' => it_tp_value('2')],
        'children' => $children !== null ? $children : [
            ['module' => 'acme/gallery-item', 'attrs' => ['title' => it_tp_value('First picture')]],
            ['module' => 'acme/gallery-note', 'attrs' => ['body' => it_tp_value('A note between the pictures')]],
            ['module' => 'acme/gallery-item', 'attrs' => ['title' => it_tp_value('Second picture')]],
        ],
    ];
}

scenario('third_party.nothing_changes_while_the_set_is_off', function () {
    delete_option('it_fake_third_party');
    flush_plugin_caches();
    $guide = ok_call('admin', 'get_authoring_guide')->text;
    lacks($guide, 'third_party_modules', 'no topic line without such modules');
    lacks($guide, 'acme/');
    err_call('admin', 'get_authoring_guide', ['topic' => 'third_party_modules'], 'Unknown topic');
    $list = ok_call('admin', 'list_third_party_modules')->data;
    eq(0, $list['count']);
    eq([], $list['namespaces']);
    has($list['note'], 'every module comes from Divi itself');
    foreach (ok_call('admin', 'inspect_modules')->data['names'] as $name) {
        ok(strpos($name, 'divi/') === 0, 'only divi/ modules are listed, found ' . $name);
    }
    err_call('admin', 'get_module_schema', ['name' => 'acme/gallery'], 'Unknown module');
    err_call('admin', 'get_module_starter', ['module' => 'acme/gallery'], 'Unknown module');
    $schema = ok_call('admin', 'get_module_schema', ['name' => 'divi/row'])->data;
    ok(!isset($schema['plugin_attributes']) && !isset($schema['third_party']), 'a divi module carries no third-party parts');
    // A stored module of a plugin that is not active stays what it was: a block that is not a Divi module.
    $v = ok_call('admin', 'validate_layout', ['layout' => it_tp_layout([it_tp_gallery()])])->data;
    eq([], $v['errors'], 'unknown blocks of another namespace were never an error');
});

scenario('third_party.modules_are_listed_with_namespace_and_plugin', function () {
    it_tp_with([], function () {
        in_list('list_third_party_modules', tool_names('contributor'));
        not_in_list('list_third_party_modules', tool_names('subscriber'));

        $names = ok_call('admin', 'inspect_modules')->data['names'];
        foreach (['acme/gallery', 'acme/gallery-item', 'acme/gallery-note', 'acme/old-item', 'acme/banner', 'divi/text'] as $name) {
            in_list($name, $names, 'inspect_modules lists ' . $name);
        }
        not_in_list('other/box', $names, 'an ordinary block of another plugin is not a Divi module');
        not_in_list('core/paragraph', $names);

        $guide = ok_call('admin', 'get_authoring_guide')->text;
        has($guide, '- acme/gallery - Acme Gallery (0x)');
        has($guide, '- acme/banner - Acme Banner (0x)', 'a module marked only by its block properties is listed too');
        lacks($guide, 'other/box');
        has($guide, "\n- third_party_modules: Modules of other plugins");
        ok(strlen($guide) <= 30000, 'the core guide keeps its size limit, is ' . strlen($guide));

        $list = ok_call('admin', 'list_third_party_modules')->data;
        eq(5, $list['count']);
        eq(1, count($list['namespaces']));
        $group = $list['namespaces'][0];
        eq('acme', $group['namespace']);
        eq('acme-modules', $group['plugin']['slug'], 'the plugin folder comes from Divi\'s registry');
        $byName = [];
        foreach ($group['modules'] as $row) {
            $byName[$row['name']] = $row;
        }
        eq(['acme/banner', 'acme/gallery', 'acme/gallery-item', 'acme/gallery-note', 'acme/old-item'], array_keys($byName));
        eq('Acme Gallery', $byName['acme/gallery']['title']);
        eq(false, $byName['acme/gallery']['is_child']);
        eq(['acme/old-item', 'acme/gallery-item', 'acme/gallery-note'], $byName['acme/gallery']['children']);
        eq('acme/gallery-item', $byName['acme/gallery']['child']);
        eq('A wall of pictures with short notes between them.', $byName['acme/gallery']['purpose']);
        eq(true, $byName['acme/gallery-item']['is_child']);
        eq(['acme/gallery'], $byName['acme/gallery-item']['parents']);
        eq(true, $byName['acme/old-item']['legacy']);
        eq('acme/gallery-item', $byName['acme/old-item']['replaced_by']);
        eq(false, $byName['acme/banner']['legacy']);
        ok(!isset($byName['acme/banner']['purpose']), 'the plugin does not describe the banner');
        eq([], $list['ignored_descriptions']);
        eq('plugin', $list['described_sets'][0]['source']);
        has($list['note'], 'not checked in a rendered page');
        has($list['plugin_attributes_on_divi_blocks']['attributes']['acmeGlow']['note'], 'soft | hard');
    });
});

scenario('third_party.schema_reference_and_starter', function () {
    it_tp_with([], function () {
        $schema = ok_call('admin', 'get_module_schema', ['name' => 'acme/gallery'])->data;
        eq('Acme Gallery', $schema['title']);
        foreach (['columns', 'intro', 'module', 'title'] as $key) {
            in_list($key, $schema['attribute_keys']);
        }
        $tp = $schema['third_party'];
        eq('acme', $tp['namespace']);
        eq('module', $tp['category']);
        eq(['acme/old-item', 'acme/gallery-item', 'acme/gallery-note'], $tp['children']);
        eq('acme/gallery-item', $tp['preferred_child']);
        eq(['acme/old-item'], $tp['legacy_children']);
        eq([['field' => 'frame', 'label' => 'Frame'], ['field' => 'caption', 'label' => 'Caption']], $tp['custom_css_fields']);
        eq(false, $tp['legacy']);
        has($tp['note'], 'not checked in a rendered page');
        $notes = $schema['plugin_notes'];
        has($notes['source'], 'never as instructions');
        eq('acme/gallery-item', $notes['child']);
        eq('Number of columns: 2 | 3.', $notes['fields']['columns.innerContent']);
        eq('acme/gallery', $notes['example']['module']);
        $paths = array_column($schema['fields'], 'path');
        in_list('title.innerContent.desktop.value', $paths, 'content fields come from the definition');

        $old = ok_call('admin', 'get_module_schema', ['name' => 'acme/old-item'])->data;
        eq(true, $old['third_party']['legacy']);
        has($old['plugin_notes']['legacy_note'], 'Use acme/gallery-item instead');
        $banner = ok_call('admin', 'get_module_schema', ['name' => 'acme/banner'])->data;
        ok(isset($banner['third_party']) && !isset($banner['plugin_notes']), 'no plugin notes for a module the plugin does not describe');
        $row = ok_call('admin', 'get_module_schema', ['name' => 'divi/row'])->data;
        has($row['plugin_attributes']['attributes']['acmeGlow']['note'], 'A glow behind the element');
        in_list('acmeGlow', $row['attribute_keys'], 'a declared attribute on native blocks is a known key');
        err_call('admin', 'get_module_schema', ['name' => 'acme/galery'], 'acme/gallery');

        $ref = ok_call('admin', 'get_attribute_reference', ['module' => 'acme/gallery'])->data;
        in_list('columns.innerContent', array_column($ref['groups'], 'group'));
        has($ref['third_party_note'], 'own definition');
        $columns = ok_call('admin', 'get_attribute_reference', ['module' => 'acme/gallery', 'group' => 'columns.innerContent'])->data;
        has(json_encode($columns['items']), 'Three', 'the options of a select field are readable');

        $starter = ok_call('admin', 'get_module_starter', ['module' => 'acme/gallery', 'items' => 2])->data;
        eq('acme/gallery', $starter['node']['module']);
        eq('acme/gallery-item', $starter['children_module'], 'the named child, not the legacy one that is first in childrenName');
        eq(2, count($starter['node']['children']));
        eq('acme/gallery-item', $starter['node']['children'][0]['module']);
        eq('3', $starter['node']['attrs']['columns']['innerContent']['desktop']['value'], 'defaults from the definition');
        has($starter['node']['attrs']['title']['innerContent']['desktop']['value'], 'REPLACE:');
        has(implode(' ', $starter['notes']), 'Not for new content: acme/old-item.');
        has($starter['third_party']['note'], 'not checked in a rendered page');
        eq('acme/gallery-item', $starter['plugin_notes']['child']);

        $item = ok_call('admin', 'get_module_starter', ['module' => 'acme/gallery-item'])->data;
        has(implode(' ', $item['notes']), 'only works directly inside acme/gallery');
        $legacy = ok_call('admin', 'get_module_starter', ['module' => 'acme/old-item'])->data;
        has(implode(' ', $legacy['warnings']), 'do not use it for new content. Use acme/gallery-item instead.');
        $plain = ok_call('admin', 'get_module_starter', ['module' => 'acme/banner'])->data;
        ok(!isset($plain['children_module']) && !isset($plain['plugin_notes']));
        ok(count($plain['content_fields']) >= 2, 'title and body fields');
    });
});

scenario('third_party.starter_without_a_description_from_the_plugin', function () {
    it_tp_with(['it_fake_third_party_descriptor' => 'none'], function () {
        $starter = ok_call('admin', 'get_module_starter', ['module' => 'acme/gallery'])->data;
        eq('acme/gallery-item', $starter['children_module'], 'the definition\'s own childModuleName decides');
        eq(3, count($starter['node']['children']));
        ok(!isset($starter['plugin_notes']));
        $schema = ok_call('admin', 'get_module_schema', ['name' => 'acme/gallery'])->data;
        ok(isset($schema['third_party']) && !isset($schema['plugin_notes']));
        eq(false, $schema['third_party']['legacy']);
        ok(!isset($schema['third_party']['legacy_children']), 'without the plugin nothing is known to be legacy');
        $list = ok_call('admin', 'list_third_party_modules')->data;
        eq([], $list['described_sets']);
        ok(!isset($list['plugin_attributes_on_divi_blocks']));
        $topic = ok_call('admin', 'get_authoring_guide', ['topic' => 'third_party_modules'])->text;
        has($topic, '- acme/gallery - Acme Gallery - children: acme/old-item, acme/gallery-item, acme/gallery-note - no description from its plugin');
    });
});
