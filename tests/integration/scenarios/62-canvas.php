<?php
// Canvases: list, read, create, update, duplicate, trash and restore. Uses mu-plugins/fake-canvas-icons.php, which
// registers et_pb_canvas with Divi's own arguments (no revisions).

/** Removes every canvas and its revisions, so list totals are exact. */
function it_canvas_reset(): void
{
    $db = it_wpdb();
    foreach ($db->get_col("SELECT ID FROM {$db->posts} WHERE post_type = 'et_pb_canvas'") as $id) {
        wp_delete_post((int) $id, true);
    }
    delete_option('it_fake_no_canvas');
    delete_option('it_revisions_to_keep');
    delete_option('it_empty_trash_days');
}

/** A canvas post written straight to the database, the way Divi stores one. */
function it_canvas_post(array $o = []): int
{
    $meta = ['_divi_canvas_id' => $o['canvas_id'] ?? wp_generate_uuid4(), '_divi_canvas_created_at' => '2026-01-01T00:00:00.000Z'];
    if (!empty($o['parent'])) {
        $meta['_divi_canvas_parent_post_id'] = (string) $o['parent'];
    }
    if (!empty($o['context'])) {
        $meta['_divi_canvas_parent_context'] = $o['context'];
    }
    if (!empty($o['append'])) {
        $meta['_divi_canvas_append_to_main'] = $o['append'];
    }
    return make_post(['type' => 'et_pb_canvas', 'title' => $o['title'] ?? 'IT canvas', 'status' => $o['status'] ?? 'publish', 'content' => $o['content'] ?? divi_content(['<p>Canvas</p>']), 'meta' => $meta, 'author' => $o['author'] ?? (int) It::$creds['admin']['id']]);
}

/** What CanvasUtils::_fetch_canvas_post_content() runs on the front end: published canvases only. */
function it_canvas_divi_lookup(string $canvasId, ?int $parent): ?string
{
    $meta = [['key' => '_divi_canvas_id', 'value' => $canvasId]];
    if ($parent === null) {
        $meta[] = ['key' => '_divi_canvas_parent_post_id', 'compare' => 'NOT EXISTS'];
        $meta[] = ['key' => '_divi_canvas_parent_context', 'compare' => 'NOT EXISTS'];
    } else {
        $meta[] = ['key' => '_divi_canvas_parent_post_id', 'value' => $parent];
    }
    wp_cache_flush();
    $posts = get_posts(['post_type' => 'et_pb_canvas', 'posts_per_page' => 1, 'meta_query' => $meta]);
    return $posts ? (string) $posts[0]->post_content : null;
}

scenario('canvas.create_list_get', function () {
    it_canvas_reset();
    $page = make_post(['content' => divi_content(['<p>Page</p>'])]);
    $names = tool_names('admin');
    foreach (['list_canvases', 'get_canvas', 'create_canvas', 'update_canvas', 'duplicate_canvas', 'trash_canvas', 'restore_canvas', 'set_canvas_interaction', 'remove_canvas_interaction'] as $tool) {
        in_list($tool, $names, 'canvas tool listed');
    }
    eq(0, ok_call('admin', 'list_canvases')->data['total'], 'no canvases yet');

    $layout = layout_of(['<p>In the popup</p>']);
    err_call('admin', 'create_canvas', ['layout' => $layout, 'post_id' => $page], '"name" is required');
    err_call('admin', 'create_canvas', ['name' => 'X', 'post_id' => $page], '"layout" is required');
    err_call('admin', 'create_canvas', ['name' => 'X', 'layout' => [], 'post_id' => $page], 'layout is empty');
    err_call('admin', 'create_canvas', ['name' => 'X', 'layout' => [['module' => 'divi/text']], 'post_id' => $page], 'not valid');
    err_call('admin', 'create_canvas', ['name' => 'X', 'layout' => $layout, 'post_id' => 99999999], 'No post with ID');
    err_call('admin', 'create_canvas', ['name' => 'X', 'layout' => $layout, 'post_id' => $page, 'append_to_main' => 'left'], 'append_to_main');
    err_call('admin', 'create_canvas', ['name' => 'X', 'layout' => $layout, 'post_id' => $page, 'status' => 'private'], 'not allowed for a canvas');
    err_call('admin', 'create_canvas', ['name' => 'X', 'layout' => $layout, 'post_id' => $page, 'z_index' => -7], 'z_index');
    eq(0, post_count('et_pb_canvas'), 'refused calls created nothing');

    $made = ok_call('admin', 'create_canvas', ['name' => 'Popup <b>one</b>', 'layout' => $layout, 'post_id' => $page])->data;
    $id = $made['canvas_post_id'];
    eq(true, $made['saved']);
    eq('local', $made['scope']);
    eq($page, $made['parent_post_id']);
    eq('publish', $made['status']);
    eq(null, $made['append_to_main']);
    eq('Popup one', $made['name'], 'the name is plain text');
    eq(content_hash_of($id), $made['content_hash']);
    has($made['shown'], 'interaction');
    has($made['next_step'], 'set_canvas_interaction');
    ok(preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $made['canvas_id']) === 1, 'canvas id is a UUID: ' . $made['canvas_id']);

    // Stored the way Divi stores a local canvas.
    eq('et_pb_canvas', field_of($id, 'post_type'));
    eq($made['canvas_id'], meta_of($id, '_divi_canvas_id'));
    eq((string) $page, meta_of($id, '_divi_canvas_parent_post_id'));
    in_list('_divi_canvas_created_at', meta_keys($id));
    $content = content_of($id);
    ok(strpos($content, '<!-- wp:divi/placeholder -->') === 0, 'wrapped in divi/placeholder like Divi wraps a canvas');
    has($content, '"builderVersion":"5.18.2"');
    has($content, 'In the popup');
    eq($content, it_canvas_divi_lookup($made['canvas_id'], $page), 'Divi\'s front-end lookup finds the canvas');
    eq(null, it_canvas_divi_lookup($made['canvas_id'], null), 'and does not take it for a global canvas');

    $list = ok_call('admin', 'list_canvases', ['post_id' => $page])->data;
    eq(1, $list['total']);
    eq($id, $list['items'][0]['canvas_post_id']);
    eq('IT page', $list['items'][0]['parent_title']);
    eq(0, ok_call('admin', 'list_canvases', ['scope' => 'global'])->data['total']);
    eq(1, ok_call('admin', 'list_canvases')->data['total']);
    eq(0, ok_call('admin', 'list_canvases', ['search' => 'nothing-like-this'])->data['total']);
    err_call('admin', 'list_canvases', ['scope' => 'sideways'], '"scope" must be');
    err_call('admin', 'list_canvases', ['post_id' => 99999999], 'No post with ID');

    $read = ok_call('admin', 'get_canvas', ['canvas_post_id' => $id])->data;
    eq($made['content_hash'], $read['content_hash']);
    eq(true, $read['editable']);
    eq(true, $read['wrapped']);
    eq('divi/section', $read['outline'][0]['module']);
    eq('divi/text', outline_map($read['outline'])['0.0.0.0']['module']);
    eq([], $read['opened_by']);
    eq([], $read['portals']);
    eq([], $read['targets']);
    eq([], $read['versions']);
    err_call('admin', 'get_canvas', ['canvas_post_id' => $page], 'No canvas with canvas_post_id');

    // A global canvas is site-wide: administrators only; appended, it is live at once.
    err_call('editor', 'create_canvas', ['name' => 'Bar', 'layout' => $layout], 'manage_options');
    $global = ok_call('admin', 'create_canvas', ['name' => 'Bar', 'layout' => $layout, 'append_to_main' => 'below', 'z_index' => 50])->data;
    eq('global', $global['scope']);
    eq('below', $global['append_to_main']);
    eq('50', $global['z_index']);
    has(implode(' ', $global['warnings']), 'live now');
    has($global['shown'], 'every page');
    not_in_list('_divi_canvas_parent_post_id', meta_keys($global['canvas_post_id']), 'a global canvas has no parent meta');
    eq('below', meta_of($global['canvas_post_id'], '_divi_canvas_append_to_main'));
    ok(it_canvas_divi_lookup($global['canvas_id'], null) !== null, 'Divi finds it as a global canvas');
    eq([$global['canvas_post_id']], array_column(ok_call('admin', 'list_canvases', ['scope' => 'global'])->data['items'], 'canvas_post_id'));
    eq(2, ok_call('admin', 'list_canvases', ['post_id' => $page, 'scope' => 'all'])->data['total'], 'the page\'s canvas and the global one');

    // Local canvases follow the right to edit the owner.
    $byEditor = ok_call('editor', 'create_canvas', ['name' => 'Editor canvas', 'layout' => $layout, 'post_id' => $page, 'status' => 'draft'])->data;
    eq('draft', $byEditor['status']);
    has($byEditor['shown'], 'Not on the front end');
    eq(null, it_canvas_divi_lookup($byEditor['canvas_id'], $page), 'Divi\'s front end does not read a draft canvas');
    err_call('author', 'create_canvas', ['name' => 'No', 'layout' => $layout, 'post_id' => $page], 'may not edit');
    err_call('author', 'get_canvas', ['canvas_post_id' => $id], 'may not edit');
    eq(0, count(ok_call('author', 'list_canvases', ['scope' => 'local'])->data['items']), 'canvases of posts the user may not edit are not listed');
    not_in_list('create_canvas', tool_names('subscriber'));
});

scenario('canvas.update_and_restore_revision', function () {
    it_canvas_reset();
    $page = make_post(['content' => divi_content(['<p>Page</p>'])]);
    $made = ok_call('admin', 'create_canvas', ['name' => 'Panel', 'layout' => layout_of(['<p>First</p>']), 'post_id' => $page])->data;
    $id = $made['canvas_post_id'];
    $before = content_of($id);
    $hash = $made['content_hash'];

    err_call('admin', 'update_canvas', ['canvas_post_id' => $id, 'name' => 'New'], 'expected_content_hash');
    err_call('admin', 'update_canvas', ['canvas_post_id' => $id, 'name' => 'New', 'expected_content_hash' => 'stale00000'], 'changed since');
    err_call('admin', 'update_canvas', ['canvas_post_id' => $id, 'expected_content_hash' => $hash], 'Nothing to change');
    err_call('admin', 'update_canvas', ['canvas_post_id' => $id, 'layout' => [], 'expected_content_hash' => $hash], 'layout is empty');
    err_call('admin', 'update_canvas', ['canvas_post_id' => $id, 'layout' => [['module' => 'divi/nonsense']], 'expected_content_hash' => $hash], 'not valid');
    err_call('admin', 'update_canvas', ['canvas_post_id' => 99999999, 'name' => 'New', 'expected_content_hash' => $hash], 'No canvas');
    eq($before, content_of($id), 'refused calls changed nothing');
    eq([], revision_ids($id));

    // Divi's canvas post type keeps no revisions; the write still leaves a restore point.
    eq(false, post_type_supports('et_pb_canvas', 'revisions'), 'the fixture registers the type without revisions, like Divi');
    $updated = ok_call('admin', 'update_canvas', ['canvas_post_id' => $id, 'layout' => layout_of(['<p>Second</p>']), 'name' => 'Panel two', 'expected_content_hash' => $hash])->data;
    eq(true, $updated['saved']);
    eq(true, $updated['stored_identical']);
    eq('Panel two', $updated['name']);
    eq($id, $updated['canvas_post_id']);
    ok(!array_key_exists('visual_builder_url', $updated) && !array_key_exists('post_id', $updated), 'a canvas answer has no page urls');
    has(content_of($id), 'Second');
    lacks(content_of($id), 'First');
    eq(content_hash_of($id), $updated['content_hash']);
    assert_restore_point($id, $before, $updated);
    eq('Panel two', field_of($id, 'post_title'));
    eq((string) $page, meta_of($id, '_divi_canvas_parent_post_id'), 'the owner is kept');

    $read = ok_call('admin', 'get_canvas', ['canvas_post_id' => $id])->data;
    ok(count($read['versions']) >= 2, 'the versions list the restore point and the new state');
    in_list($updated['restore_revision_id'], array_column($read['versions'], 'revision_id'));

    // Settings only: no content change.
    $settings = ok_call('admin', 'update_canvas', ['canvas_post_id' => $id, 'append_to_main' => 'above', 'z_index' => 9, 'expected_content_hash' => $updated['content_hash']])->data;
    eq('above', $settings['append_to_main']);
    eq('9', $settings['z_index']);
    eq($updated['content_hash'], $settings['content_hash']);
    eq([], array_values(array_filter($settings['warnings'], static function ($w) {
        return strpos($w, 'live now') !== false;
    })), 'appended to a draft page: not live');
    has($settings['shown'], 'Appended above the main content of post ' . $page);
    $cleared = ok_call('admin', 'update_canvas', ['canvas_post_id' => $id, 'append_to_main' => 'none', 'z_index' => -1, 'status' => 'draft', 'expected_content_hash' => $updated['content_hash']])->data;
    eq(null, $cleared['append_to_main']);
    eq(null, $cleared['z_index']);
    eq('draft', $cleared['status']);
    has($cleared['shown'], 'Not on the front end');
    ok_call('admin', 'update_canvas', ['canvas_post_id' => $id, 'status' => 'publish', 'expected_content_hash' => $updated['content_hash']]);

    // A published owner makes an appended canvas live.
    wp_update_post(['ID' => $page, 'post_status' => 'publish']);
    $live = ok_call('admin', 'update_canvas', ['canvas_post_id' => $id, 'append_to_main' => 'below', 'expected_content_hash' => $updated['content_hash']])->data;
    has(implode(' ', $live['warnings']), 'live now');

    // Back to the first layout.
    err_call('admin', 'restore_canvas', ['canvas_post_id' => $id], 'not in the trash');
    err_call('admin', 'restore_canvas', ['canvas_post_id' => $id, 'revision_id' => 99999999], 'does not belong to canvas');
    $restored = ok_call('admin', 'restore_canvas', ['canvas_post_id' => $id, 'revision_id' => $updated['restore_revision_id']])->data;
    eq(true, $restored['restored']);
    eq(md5($before), md5(content_of($id)), 'the first layout is back byte for byte');
    eq('Panel', field_of($id, 'post_title'), 'and the name of that revision');
    ok($restored['restore_revision_id'] > 0, 'the state before the restore is kept too');

    // No restore point possible: refused.
    update_option('it_revisions_to_keep', '0');
    try {
        err_call('admin', 'update_canvas', ['canvas_post_id' => $id, 'layout' => layout_of(['<p>Third</p>']), 'expected_content_hash' => content_hash_of($id)], 'revisions');
        lacks(content_of($id), 'Third');
    } finally {
        delete_option('it_revisions_to_keep');
    }

    // Canvases of an archive context are read-only here.
    $context = it_canvas_post(['context' => 'term:category:1', 'title' => 'Archive canvas']);
    $facts = ok_call('admin', 'get_canvas', ['canvas_post_id' => $context])->data;
    eq('context', $facts['scope']);
    eq('term:category:1', $facts['parent_context']);
    err_call('admin', 'update_canvas', ['canvas_post_id' => $context, 'name' => 'X', 'expected_content_hash' => $facts['content_hash']], 'archive context');
    err_call('admin', 'trash_canvas', ['canvas_post_id' => $context], 'archive context');
    err_call('admin', 'duplicate_canvas', ['canvas_post_id' => $context], 'archive context');

    // An editor may not change a global canvas.
    $global = it_canvas_post(['title' => 'Global one']);
    $globalHash = content_hash_of($global);
    err_call('editor', 'update_canvas', ['canvas_post_id' => $global, 'name' => 'X', 'expected_content_hash' => $globalHash], 'manage_options');
    err_call('editor', 'trash_canvas', ['canvas_post_id' => $global], 'manage_options');
    eq('Global one', field_of($global, 'post_title'));
});

scenario('canvas.duplicate_trash_restore', function () {
    it_canvas_reset();
    $page = make_post(['content' => divi_content(['<p>Page</p>'])]);
    $other = make_post(['content' => divi_content(['<p>Other</p>']), 'title' => 'Other page']);
    $content = '<!-- wp:divi/placeholder --><!-- wp:divi/section {"builderVersion":"5.18.2","module":{"decoration":{"interactionTarget":"oldtarget01"}}} --><!-- wp:divi/row {"builderVersion":"5.18.2"} --><!-- wp:divi/column {"builderVersion":"5.18.2"} -->'
        . '<!-- wp:divi/button {"builderVersion":"5.18.2","module":{"decoration":{"interactionTrigger":"closer0001","interactions":{"desktop":{"value":{"interactions":[{"id":"close1","trigger":"click","effect":"removeVisibility","target":{"targetClass":"et-interaction-target-oldtarget01","label":"Self"},"triggerClass":"et-interaction-trigger-closer0001"}]}}}}}} /-->'
        . '<!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section --><!-- /wp:divi/placeholder -->';
    $id = it_canvas_post(['parent' => $page, 'content' => $content, 'title' => 'Menu', 'append' => 'above']);
    $canvasId = meta_of($id, '_divi_canvas_id');

    $read = ok_call('admin', 'get_canvas', ['canvas_post_id' => $id])->data;
    eq([['path' => '0', 'target_id' => 'oldtarget01', 'module' => 'divi/section']], $read['targets']);
    eq(1, count($read['opened_by']), 'the close button inside the canvas');
    eq(true, $read['opened_by'][0]['inside_canvas']);
    eq('0.0.0.0', $read['opened_by'][0]['path']);
    eq('0', $read['opened_by'][0]['target_path']);

    $copy = ok_call('admin', 'duplicate_canvas', ['canvas_post_id' => $id])->data;
    $copyId = $copy['canvas_post_id'];
    ok($copyId !== $id, 'a new post');
    eq('Menu (copy)', $copy['name']);
    eq($page, $copy['parent_post_id']);
    eq(null, $copy['append_to_main'], 'the copy is not appended');
    eq(1, $copy['new_interaction_targets']);
    ok($copy['canvas_id'] !== $canvasId, 'its own canvas id');
    $copied = content_of($copyId);
    lacks($copied, 'oldtarget01', 'the copy shares no target with the original');
    ok(preg_match('/"interactionTarget":"([a-z0-9]{10})"/', $copied, $m) === 1, 'the copy has a new target id');
    has($copied, 'et-interaction-target-' . $m[1], 'the close button inside the copy follows the new target');
    has($copied, 'et-interaction-trigger-closer0001');
    eq($content, content_of($id), 'the original is untouched');

    $toOther = ok_call('admin', 'duplicate_canvas', ['canvas_post_id' => $id, 'post_id' => $other, 'name' => 'Menu for other'])->data;
    eq($other, $toOther['parent_post_id']);
    eq('Menu for other', $toOther['name']);
    err_call('editor', 'duplicate_canvas', ['canvas_post_id' => $id, 'to_global' => true], 'manage_options');
    $toGlobal = ok_call('admin', 'duplicate_canvas', ['canvas_post_id' => $id, 'to_global' => true])->data;
    eq('global', $toGlobal['scope']);
    not_in_list('_divi_canvas_parent_post_id', meta_keys($toGlobal['canvas_post_id']));
    err_call('admin', 'duplicate_canvas', ['canvas_post_id' => $id, 'post_id' => 99999999], 'No post with ID');
    eq(4, post_count('et_pb_canvas'));

    // Trash: gone for Divi, kept for restore_canvas.
    err_call('author', 'trash_canvas', ['canvas_post_id' => $id], 'may not edit');
    update_option('it_empty_trash_days', '0');
    try {
        err_call('admin', 'trash_canvas', ['canvas_post_id' => $id], 'trash switched off');
        eq('publish', field_of($id, 'post_status'));
    } finally {
        delete_option('it_empty_trash_days');
    }
    $trashed = ok_call('admin', 'trash_canvas', ['canvas_post_id' => $id])->data;
    eq('trash', $trashed['status']);
    has($trashed['message'], 'restore_canvas');
    eq('trash', field_of($id, 'post_status'));
    eq($content, content_of($id), 'content kept');
    eq(null, it_canvas_divi_lookup((string) $canvasId, $page), 'Divi no longer finds it');
    wp_cache_flush();
    eq([], get_posts(['post_type' => 'et_pb_canvas', 'post_status' => 'any', 'include' => [$id]]), 'nor does the Visual Builder query (post_status any)');

    not_in_list($id, array_column(ok_call('admin', 'list_canvases', ['post_id' => $page])->data['items'], 'canvas_post_id'));
    in_list($id, array_column(ok_call('admin', 'list_canvases', ['post_id' => $page, 'include_trashed' => true])->data['items'], 'canvas_post_id'));
    eq('trash', ok_call('admin', 'get_canvas', ['canvas_post_id' => $id])->data['status'], 'a trashed canvas can still be read');
    err_call('admin', 'trash_canvas', ['canvas_post_id' => $id], 'already in the trash');
    err_call('admin', 'update_canvas', ['canvas_post_id' => $id, 'name' => 'X', 'expected_content_hash' => content_hash_of($id)], 'in the trash');
    err_call('admin', 'duplicate_canvas', ['canvas_post_id' => $id], 'in the trash');
    err_call('admin', 'restore_canvas', ['canvas_post_id' => $id, 'revision_id' => 5], 'Take it out first');

    $back = ok_call('admin', 'restore_canvas', ['canvas_post_id' => $id])->data;
    eq(true, $back['restored']);
    eq('publish', $back['status'], 'the status from before the trash, not draft');
    eq('publish', field_of($id, 'post_status'));
    eq('above', $back['append_to_main'], 'its settings are still there');
    eq($content, it_canvas_divi_lookup((string) $canvasId, $page), 'Divi finds it again');
});

scenario('canvas.absent_on_a_divi_without_canvases', function () {
    it_canvas_reset();
    $page = make_post(['content' => divi_content(['<p>Page</p>'])]);
    update_option('it_fake_no_canvas', '1');
    try {
        err_call('admin', 'list_canvases', [], 'does not register canvases');
        err_call('admin', 'get_canvas', ['canvas_post_id' => 1], 'does not register canvases');
        err_call('admin', 'create_canvas', ['name' => 'X', 'layout' => layout_of(), 'post_id' => $page], 'does not register canvases');
        err_call('admin', 'trash_canvas', ['canvas_post_id' => 1], 'does not register canvases');
        err_call('admin', 'set_canvas_interaction', ['canvas_post_id' => 1, 'trigger_path' => '0', 'expected_content_hash' => 'x'], 'does not register canvases');
    } finally {
        delete_option('it_fake_no_canvas');
    }
});
