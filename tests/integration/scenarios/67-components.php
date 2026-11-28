<?php
// Divi components and slots (ComponentTools). The stack runs the fake Divi: mu-plugins/fake-components.php registers
// the Slot module and the library taxonomies. Nothing here runs against a real Divi; the stored shapes follow the
// Divi 5.18.2 source.

function it67_on(): void
{
    update_option('it_fake_library_taxonomies', 'on');
    foreach (['scope', 'layout_type'] as $taxonomy) {
        if (!taxonomy_exists($taxonomy)) {
            register_taxonomy($taxonomy, 'et_pb_layout', ['public' => false]);
        }
    }
    wp_cache_flush();
}

function it67_off(): void
{
    delete_option('it_fake_library_taxonomies');
    wp_cache_flush();
}

function it67_text(string $html, string $extra = ''): string
{
    return '<!-- wp:divi/text {"builderVersion":"5.18.2",' . $extra . '"content":{"innerContent":{"desktop":{"value":' . json_encode($html) . '}}}} /-->';
}

/** A component: section > row > column > fixed text, slot "it67-body" (label Body), slot "it67-extra". */
function it67_template(string $fixed = 'Fixed text'): string
{
    $v = '"builderVersion":"5.18.2"';
    return '<!-- wp:divi/placeholder -->'
        . '<!-- wp:divi/section {' . $v . ',"syncNodeId":"it67-root","localAttrsMap":[{"attrName":"module.decoration.background"}],"module":{"decoration":{"background":{"desktop":{"value":{"color":"#101010"}}}}}} -->'
        . '<!-- wp:divi/row {' . $v . ',"syncNodeId":"it67-row"} --><!-- wp:divi/column {' . $v . ',"syncNodeId":"it67-col"} -->'
        . it67_text($fixed, '"syncNodeId":"it67-text",')
        . '<!-- wp:divi/global-slot {' . $v . ',"slotId":"it67-body","syncNodeId":"it67-slot-a","module":{"meta":{"adminLabel":{"desktop":{"value":"Body"}}}}} --><!-- /wp:divi/global-slot -->'
        . '<!-- wp:divi/global-slot {' . $v . ',"slotId":"it67-extra","syncNodeId":"it67-slot-b"} --><!-- /wp:divi/global-slot -->'
        . '<!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section --><!-- /wp:divi/placeholder -->';
}

function it67_component(string $title, string $content, string $status = 'publish', bool $global = true): int
{
    $id = make_post(['type' => 'et_pb_layout', 'title' => $title, 'status' => $status, 'content' => $content, 'meta' => ['_et_pb_use_builder' => 'on']]);
    wp_set_object_terms($id, [$global ? 'global' : 'non_global'], 'scope');
    wp_set_object_terms($id, ['section'], 'layout_type');
    wp_cache_flush();
    return $id;
}

function it67_page(): int
{
    return make_post(['title' => 'IT67 page', 'content' => divi_content(['<p>Own text</p>']), 'meta' => builder_meta()]);
}

function it67_slot_text(string $html): array
{
    return ['module' => 'divi/text', 'attrs' => ['content' => ['innerContent' => ['desktop' => ['value' => $html]]]]];
}

function it67_insert(int $page, int $component, array $extra = []): array
{
    $hash = get_page_data('admin', $page)['content_hash'];
    $out = ok_call('admin', 'insert_component', ['post_id' => $page, 'component_id' => $component, 'expected_content_hash' => $hash] + $extra)->data;
    wp_cache_flush();
    return $out;
}

scenario('components.list_and_get', function () {
    it67_on();
    try {
        $component = it67_component('IT67 Hero component', it67_template());
        $plain = it67_component('IT67 plain item', divi_content(['<p>Plain</p>']), 'publish', false);

        $list = ok_call('admin', 'list_components', ['search' => 'IT67'])->data;
        eq(true, $list['available']);
        $ids = array_column($list['components'], 'id');
        in_list($component, $ids);
        not_in_list($plain, $ids, 'a library item without scope global is not a component');
        $row = array_values(array_filter($list['components'], function ($c) use ($component) { return $c['id'] === $component; }))[0];
        eq('divi/section', $row['root_module']);
        eq([['slot_id' => 'it67-body', 'label' => 'Body'], ['slot_id' => 'it67-extra', 'label' => '']], $row['slots']);
        eq('module.decoration.background', $row['fields'][0]['attr']);
        eq('root', $row['fields'][0]['on']);

        $one = ok_call('admin', 'get_component', ['component_id' => $component])->data;
        eq('IT67 Hero component', $one['title']);
        eq(true, $one['insertable']);
        eq('0.0.0.1', $one['slots'][0]['path']);
        eq(['color' => '#101010'], $one['fields'][0]['component_value']['desktop']['value']);
        eq([], $one['used_on']);
        ok(count($one['breaks_when']) >= 4, 'get_component says what breaks a component');
        ok(!isset($one['outline'][0]['attrs']), 'outline without attrs by default');
        ok(isset(ok_call('admin', 'get_component', ['component_id' => $component, 'with_attrs' => true])->data['outline'][0]['attrs']));

        err_call('admin', 'get_component', ['component_id' => $plain], 'not a component');
        err_call('admin', 'get_component', ['component_id' => 99999999], 'No library item');
        err_call('admin', 'get_component', [], 'No library item');
        err_call('subscriber', 'list_components', [], 'edit_posts');
        err_call('subscriber', 'get_component', ['component_id' => $component], 'edit_posts');
    } finally {
        it67_off();
    }
});

scenario('components.insert_and_read', function () {
    it67_on();
    try {
        $component = it67_component('IT67 Insert component', it67_template());
        $page = it67_page();
        $before = content_of($page);

        $r = it67_insert($page, $component, [
            'slots' => ['Body' => [it67_slot_text('<p>Slot text</p>')]],
            'fields' => ['module.decoration.background.desktop.value.color' => '#abcdef'],
        ]);
        eq(true, $r['saved']);
        eq('1', $r['path']);
        eq($component, $r['component']['id']);
        eq(['module.decoration.background.desktop.value.color'], $r['instance']['overrides']);
        assert_restore_point($page, $before, $r);

        $stored = content_of($page);
        has($stored, '<!-- wp:divi/global-layout {"globalModule":"' . $component . '","blockName":"divi/section"');
        has($stored, '"localAttrOverridePaths":["module.decoration.background.desktop.value.color"]');
        has($stored, '"color":"#abcdef"');
        has($stored, '"slotId":"it67-body"');
        has($stored, 'Slot text');
        has($stored, '<!-- /wp:divi/global-layout -->');
        lacks($stored, 'localAttrsMap', 'the snapshot carries no component metadata');

        // get_page explains the instance instead of leaving the raw block to guess from.
        $read = get_page_data('admin', $page);
        eq(1, count($read['components']));
        $c = $read['components'][0];
        eq('1', $c['path']);
        eq($component, $c['component_id']);
        eq('IT67 Insert component', $c['component_title']);
        eq('ok', $c['component_state']);
        eq('divi/section', $c['stands_for']);
        eq('Body', $c['slots'][0]['label']);
        eq(['divi/text'], $c['slots'][0]['filled_with']);
        has((string) $c['slots'][1]['filled_with'], 'nothing');
        ok(!isset(get_page_data('admin', it67_page())['components']), 'a page without components has no components key');

        $one = ok_call('admin', 'get_component', ['component_id' => $component])->data;
        eq($page, $one['used_on'][0]['post_id']);
        eq(['1'], $one['used_on'][0]['paths']);

        // The component's own page view names its slots.
        eq(['it67-body', 'it67-extra'], get_page_data('admin', $component)['component_slots']);

        // Refusals: nothing is written.
        $hash = get_page_data('admin', $page)['content_hash'];
        $args = ['post_id' => $page, 'component_id' => $component, 'expected_content_hash' => $hash];
        $stored = content_of($page);
        err_call('admin', 'insert_component', ['post_id' => $page, 'component_id' => $component], 'expected_content_hash');
        err_call('admin', 'insert_component', ['expected_content_hash' => 'deadbeef00'] + $args, 'changed');
        err_call('admin', 'insert_component', $args + ['slots' => ['nope' => [it67_slot_text('x')]]], 'has no slot "nope"');
        err_call('admin', 'insert_component', $args + ['slots' => ['Body' => [['module' => 'divi/section']]]], 'a slot holds modules');
        err_call('admin', 'insert_component', $args + ['slots' => ['Body' => [['module' => 'divi/nope']]]], 'unknown module');
        err_call('admin', 'insert_component', $args + ['fields' => ['module.decoration.spacing.desktop.value' => '1px']], 'is not a field of component');
        err_call('admin', 'insert_component', $args + ['parent_path' => '0.0.0'], 'divi/section');
        err_call('admin', 'insert_component', ['component_id' => $page] + $args, 'No library item');
        $plain = it67_component('IT67 plain', divi_content(['<p>Plain</p>']), 'publish', false);
        err_call('admin', 'insert_component', ['component_id' => $plain] + $args, 'not a component');
        $draft = it67_component('IT67 draft', it67_template(), 'draft');
        err_call('admin', 'insert_component', ['component_id' => $draft] + $args, 'not published');
        $self = ['post_id' => $component, 'component_id' => $component, 'expected_content_hash' => get_page_data('admin', $component)['content_hash'], 'parent_path' => '0.0.0'];
        err_call('admin', 'insert_component', $self, 'reference itself');
        err_call('subscriber', 'insert_component', $args, 'edit_posts');
        eq(md5($stored), md5(content_of($page)), 'refused inserts change nothing');

        // An unpublished component is reported on the page that uses it.
        wp_update_post(['ID' => $component, 'post_status' => 'draft']);
        wp_cache_flush();
        has(get_page_data('admin', $page)['components'][0]['component_state'], 'not published');
    } finally {
        it67_off();
    }
});

scenario('components.guard_against_breaking', function () {
    it67_on();
    try {
        $component = it67_component('IT67 Guard component', it67_template());
        $page = it67_page();
        it67_insert($page, $component, ['slots' => ['it67-body' => [it67_slot_text('<p>Slot text</p>')]]]);
        $slot = get_page_data('admin', $page)['components'][0]['slots'][0]['path'];
        eq('1.0.0.1', $slot);
        $hash = function () use ($page) {
            wp_cache_flush();
            return get_page_data('admin', $page)['content_hash'];
        };
        $stored = content_of($page);

        // Outside the slots an instance is Divi's: every writing tool refuses and says how to opt in.
        $new = ['content' => ['innerContent' => ['desktop' => ['value' => '<p>Hacked</p>']]]];
        err_call('admin', 'update_module', ['post_id' => $page, 'path' => '1', 'attrs' => ['globalModule' => '1'], 'expected_content_hash' => $hash()], 'force: true');
        err_call('admin', 'update_module', ['post_id' => $page, 'path' => '1.0.0.0', 'attrs' => $new, 'expected_content_hash' => $hash()], 'would break a Divi component');
        err_call('admin', 'insert_module', ['post_id' => $page, 'parent_path' => '1.0.0', 'node' => it67_slot_text('x'), 'expected_content_hash' => $hash()], 'component ' . $component);
        err_call('admin', 'move_module', ['post_id' => $page, 'path' => '1.0.0.0', 'to_parent_path' => '0.0.0', 'expected_content_hash' => $hash()], 'force: true');
        err_call('admin', 'delete_module', ['post_id' => $page, 'path' => '1.0.0.0', 'expected_content_hash' => $hash()], 'force: true');
        err_call('admin', 'delete_module', ['post_id' => $page, 'path' => '1', 'expected_content_hash' => $hash()], 'force: true');
        err_call('admin', 'replace_page', ['post_id' => $page, 'layout' => layout_of(['<p>New page</p>']), 'expected_content_hash' => $hash()], 'force: true');
        eq(md5($stored), md5(content_of($page)), 'refused edits change nothing');

        // Slot content is the page's own.
        ok_call('admin', 'update_module', ['post_id' => $page, 'path' => $slot . '.0', 'attrs' => ['content' => ['innerContent' => ['desktop' => ['value' => '<p>Slot changed</p>']]]], 'expected_content_hash' => $hash()]);
        ok_call('admin', 'insert_module', ['post_id' => $page, 'parent_path' => '1.0.0.2', 'node' => it67_slot_text('<p>Extra slot</p>'), 'expected_content_hash' => $hash()]);
        ok_call('admin', 'delete_module', ['post_id' => $page, 'path' => $slot . '.0', 'expected_content_hash' => $hash()]);
        has(content_of($page), 'Extra slot');
        lacks(content_of($page), 'Slot changed');

        // Other modules and moving the whole instance stay free.
        ok_call('admin', 'update_module', ['post_id' => $page, 'path' => '0.0.0.0', 'attrs' => $new, 'expected_content_hash' => $hash()]);
        $moved = ok_call('admin', 'move_module', ['post_id' => $page, 'path' => '1', 'index' => 0, 'expected_content_hash' => $hash()])->data;
        eq('0', $moved['path']);
        eq('0', get_page_data('admin', $page)['components'][0]['path']);

        // The component itself cannot go to the trash while a page still shows it.
        $stillUsed = err_call('admin', 'trash_content', ['post_id' => $component], 'force: true');
        has($stillUsed->text, 'post ' . $page);
        eq('publish', get_post_status($component));

        // force: true is the explicit opt-in.
        ok_call('admin', 'update_module', ['post_id' => $page, 'path' => '0.0.0.0', 'attrs' => $new, 'expected_content_hash' => $hash(), 'force' => true]);
        has(content_of($page), 'Hacked');
        ok_call('admin', 'delete_module', ['post_id' => $page, 'path' => '0', 'expected_content_hash' => $hash(), 'force' => true]);
        ok(!isset(get_page_data('admin', $page)['components']), 'the instance is gone');

        // A component keeps its slots: removing one needs force, changing the rest does not.
        $componentHash = function () use ($component) {
            wp_cache_flush();
            return get_page_data('admin', $component)['content_hash'];
        };
        err_call('admin', 'delete_module', ['post_id' => $component, 'path' => '0.0.0.2', 'expected_content_hash' => $componentHash()], 'slot "it67-extra"');
        err_call('admin', 'replace_page', ['post_id' => $component, 'layout' => layout_of(['<p>No slots</p>']), 'expected_content_hash' => $componentHash()], 'slot "it67-body"');
        ok_call('admin', 'update_module', ['post_id' => $component, 'path' => '0.0.0.0', 'attrs' => $new, 'expected_content_hash' => $componentHash()]);
        ok_call('admin', 'delete_module', ['post_id' => $component, 'path' => '0.0.0.2', 'expected_content_hash' => $componentHash(), 'force' => true]);
        eq(['it67-body'], get_page_data('admin', $component)['component_slots']);

        // Unused now, the component can be trashed like any library item; a used one only with force.
        ok_call('admin', 'trash_content', ['post_id' => $component]);
        wp_cache_flush();
        eq('trash', get_post_status($component));
        $other = it67_component('IT67 Forced component', it67_template());
        it67_insert(it67_page(), $other);
        err_call('admin', 'trash_content', ['post_id' => $other], 'Nothing was changed');
        ok_call('admin', 'trash_content', ['post_id' => $other, 'force' => true]);
    } finally {
        it67_off();
    }
});

scenario('components.absent_or_old_divi', function () {
    it67_on();
    try {
        $component = it67_component('IT67 Old Divi component', it67_template());
        $page = it67_page();
        $hash = get_page_data('admin', $page)['content_hash'];
        update_option('it_fake_divi_version', '5.14.0');
        wp_cache_flush();
        $list = ok_call('admin', 'list_components')->data;
        eq(false, $list['available']);
        has($list['note'], '5.15');
        err_call('admin', 'get_component', ['component_id' => $component], '5.15');
        err_call('admin', 'insert_component', ['post_id' => $page, 'component_id' => $component, 'expected_content_hash' => $hash], 'Nothing was saved');
    } finally {
        update_option('it_fake_divi_version', '5.18.2');
        it67_off();
    }
    // Without the scope taxonomy nothing can be told apart: the list says so.
    $list = ok_call('admin', 'list_components')->data;
    eq(0, $list['total']);
    has($list['note'], 'scope');
});
