<?php
// Pages with Divi 5 modules of another plugin: build, read, edit, move, duplicate, delete, lock, validation.
// Helpers: 80-third-party-modules.php.

scenario('third_party.build_read_and_render_a_page', function () {
    it_tp_with([], function () {
        $made = ok_call('admin', 'create_page', ['title' => 'Acme page', 'status' => 'publish', 'layout' => it_tp_layout([it_tp_gallery(), ['module' => 'acme/banner', 'attrs' => ['title' => it_tp_value('Banner heading')]]])])->data;
        $id = (int) $made['post_id'];
        $content = content_of($id);
        has($content, '<!-- wp:acme/gallery {');
        has($content, '<!-- wp:acme/gallery-item {');
        has($content, '<!-- /wp:acme/gallery -->');
        eq(8, substr_count($content, '"builderVersion":"5.18.2"'), 'section, row, column and each of the five third-party modules got the builder version');
        lacks(implode(' ', $made['warnings'] ?? []), 'unknown');

        $page = get_page_data('admin', $id);
        $map = outline_map($page['outline']);
        eq('acme/gallery', $map['0.0.0.0']['module']);
        eq('acme/gallery-item', $map['0.0.0.0.0']['module']);
        eq('acme/gallery-note', $map['0.0.0.0.1']['module']);
        eq('acme/banner', $map['0.0.0.1']['module']);
        eq('Our work', $map['0.0.0.0']['attrs']['title']['innerContent']['desktop']['value']);

        $html = it_tp_front($id);
        has($html, '<div class="fake-acme-gallery"><div class="title">Our work</div>');
        has($html, '<div class="fake-acme-gallery-item"><div class="title">First picture</div>');
        has($html, '<div class="fake-acme-gallery-note"><div class="body">A note between the pictures</div>');
        has($html, '<div class="fake-acme-banner"><div class="title">Banner heading</div>');
    });
});

scenario('third_party.edit_move_duplicate_delete_and_lock', function () {
    it_tp_with([], function () {
        $id = (int) ok_call('admin', 'create_page', ['title' => 'Acme edit', 'layout' => it_tp_layout([it_tp_gallery()])])->data['post_id'];

        $up = ok_call('admin', 'update_module', ['post_id' => $id, 'path' => '0.0.0.0', 'attrs' => ['title' => it_tp_value('Our best work')], 'expected_content_hash' => content_hash_of($id)])->data;
        has(content_of($id), '"value":"Our best work"');
        has(content_of($id), '"columns":{"innerContent":{"desktop":{"value":"2"}}}', 'a merge keeps the other fields');
        $child = ok_call('admin', 'update_module', ['post_id' => $id, 'path' => '0.0.0.0.1', 'attrs' => ['body' => it_tp_value('A changed note')], 'expected_content_hash' => $up['content_hash']])->data;
        has(content_of($id), 'A changed note');

        $ins = ok_call('admin', 'insert_module', ['post_id' => $id, 'parent_path' => '0.0.0.0', 'index' => 0,
            'node' => ['module' => 'acme/gallery-item', 'attrs' => ['title' => it_tp_value('Zeroth picture')]], 'expected_content_hash' => $child['content_hash']])->data;
        $map = outline_map(get_page_data('admin', $id)['outline']);
        eq('Zeroth picture', $map['0.0.0.0.0']['attrs']['title']['innerContent']['desktop']['value']);
        eq(4, count($map['0.0.0.0']['children']));

        $moved = ok_call('admin', 'move_module', ['post_id' => $id, 'path' => '0.0.0.0.0', 'to_parent_path' => '0.0.0.0', 'index' => -1, 'expected_content_hash' => $ins['content_hash']])->data;
        $map = outline_map(get_page_data('admin', $id)['outline']);
        eq('Zeroth picture', $map['0.0.0.0.3']['attrs']['title']['innerContent']['desktop']['value'], 'moved to the end');

        // A child cannot leave its parent, and a parent takes nothing but its children.
        err_call('admin', 'move_module', ['post_id' => $id, 'path' => '0.0.0.0.3', 'to_parent_path' => '0.0.0', 'expected_content_hash' => $moved['content_hash']], 'acme/gallery-item is an item module');
        err_call('admin', 'insert_module', ['post_id' => $id, 'parent_path' => '0.0.0.0', 'node' => ['module' => 'divi/text'], 'expected_content_hash' => $moved['content_hash']], 'divi/text cannot be placed inside acme/gallery');
        err_call('admin', 'insert_module', ['post_id' => $id, 'parent_path' => '0.0.0', 'node' => ['module' => 'acme/galery'], 'expected_content_hash' => $moved['content_hash']], 'unknown module "acme/galery"');
        eq($moved['content_hash'], content_hash_of($id), 'refused calls changed nothing');

        $dup = ok_call('admin', 'duplicate_module', ['post_id' => $id, 'path' => '0.0.0.0', 'expected_content_hash' => $moved['content_hash']])->data;
        eq(2, substr_count(content_of($id), '<!-- wp:acme/gallery {'), 'the parent was copied with its children');
        eq(2, substr_count(content_of($id), 'Zeroth picture'));

        $locked = ok_call('admin', 'lock_module', ['post_id' => $id, 'path' => '0.0.0.1', 'expected_content_hash' => $dup['content_hash']])->data;
        eq('acme/gallery', $locked['module']);
        err_call('admin', 'update_module', ['post_id' => $id, 'path' => '0.0.0.1.0', 'attrs' => ['title' => it_tp_value('x')], 'expected_content_hash' => $locked['content_hash']], 'locked');
        $unlocked = ok_call('admin', 'unlock_module', ['post_id' => $id, 'path' => '0.0.0.1', 'expected_content_hash' => $locked['content_hash']])->data;

        $del = ok_call('admin', 'delete_module', ['post_id' => $id, 'path' => '0.0.0.1', 'expected_content_hash' => $unlocked['content_hash']])->data;
        eq(1, substr_count(content_of($id), '<!-- wp:acme/gallery {'));
        $delChild = ok_call('admin', 'delete_module', ['post_id' => $id, 'path' => '0.0.0.0.1', 'expected_content_hash' => $del['content_hash']])->data;
        lacks(content_of($id), 'A changed note');

        $replaced = ok_call('admin', 'replace_page', ['post_id' => $id, 'layout' => it_tp_layout([['module' => 'acme/banner', 'attrs' => ['title' => it_tp_value('Only a banner')]]]), 'expected_content_hash' => $delChild['content_hash']])->data;
        has(json_encode($replaced['dropped_texts']), 'Our best work', 'texts of third-party modules count as dropped texts');
        has(content_of($id), '<!-- wp:acme/banner {');
    });
});

scenario('third_party.validation_follows_the_module_definitions', function () {
    it_tp_with([], function () {
        $check = static function (array $modules): array {
            return ok_call('admin', 'validate_layout', ['layout' => it_tp_layout($modules)])->data;
        };
        eq([], $check([it_tp_gallery()])['errors']);
        eq([], $check([['module' => 'acme/banner']])['errors']);

        $wrong = $check([it_tp_gallery([['module' => 'divi/text', 'attrs' => ['content' => it_tp_value('<p>x</p>')]]])]);
        eq(1, count($wrong['errors']));
        has($wrong['errors'][0], 'divi/text cannot be placed inside acme/gallery; a acme/gallery may only contain acme/old-item or acme/gallery-item or acme/gallery-note');

        $loose = $check([['module' => 'acme/gallery-note', 'attrs' => ['body' => it_tp_value('Loose note')]]]);
        has(implode(' ', $loose['errors']), 'acme/gallery-note is an item module: it only works directly inside acme/gallery');

        $nested = $check([it_tp_gallery([['module' => 'acme/banner']])]);
        has(implode(' ', $nested['errors']), 'acme/banner cannot be placed inside acme/gallery');

        $typo = $check([['module' => 'acme/galery']]);
        has(implode(' ', $typo['errors']), 'unknown module "acme/galery". Closest known modules: acme/gallery');

        $top = ok_call('admin', 'validate_layout', ['layout' => [it_tp_gallery()]])->data;
        has(implode(' ', $top['errors']), 'a top-level node must be divi/section, found acme/gallery');

        // The legacy child is still valid in stored layouts, with a warning that it is not for new content.
        $legacy = $check([it_tp_gallery([['module' => 'acme/old-item', 'attrs' => ['title' => it_tp_value('Old')]]])]);
        eq([], $legacy['errors']);
        has(implode(' ', $legacy['warnings']), 'kept by its plugin only so that stored layouts stay readable');
        has(implode(' ', $legacy['warnings']), 'Use acme/gallery-item for new content.');

        // An unknown attribute on a third-party module is a warning, not an error.
        $extra = $check([['module' => 'acme/banner', 'attrs' => ['title' => it_tp_value('T'), 'mystery' => ['a' => 1]]]]);
        eq([], $extra['errors']);
        has(implode(' ', $extra['warnings']), 'unknown attribute key mystery');

        // An ordinary block of another plugin is not a module: no "unknown module", and it cannot be edited.
        $box = $check([['module' => 'other/box']]);
        eq([], $box['errors']);
    });
});

scenario('third_party.canvas_and_library_take_the_modules', function () {
    it_tp_with([], function () {
        $page = make_post(['content' => divi_content(['<p>Host</p>']), 'title' => 'Acme canvas host']);
        $made = ok_call('admin', 'create_canvas', ['name' => 'Acme popup', 'layout' => it_tp_layout([it_tp_gallery()]), 'post_id' => $page])->data;
        eq(true, $made['saved']);
        $canvas = (int) $made['canvas_post_id'];
        has(content_of($canvas), '<!-- wp:acme/gallery {');
        has(ok_call('admin', 'get_canvas', ['canvas_post_id' => $canvas])->text, 'acme/gallery');

        // An interaction can target a third-party module in the canvas.
        $set = call('admin', 'set_canvas_interaction', ['post_id' => $page, 'canvas_post_id' => $canvas, 'trigger_path' => '0.0.0.0', 'target_path' => '0.0.0.0', 'expected_content_hash' => content_hash_of($page)]);
        ok(!$set->isError, 'set_canvas_interaction on a third-party target: ' . $set->text);
        has(content_of($canvas), 'interactionTarget');
    });
});
