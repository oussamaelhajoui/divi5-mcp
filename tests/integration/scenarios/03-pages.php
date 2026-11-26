<?php
// create_page, replace_page, set_page_meta, trash_content, versions, malformed pages, post types, revisions limit, permissions.

scenario('create.page_with_learned_conventions', function () {
    $reference = builder_page(); // newest published, flagged, wrapped Divi page: the conventions come from here
    // Explicit far-future modification time: the container clock is not monotonic, and the plugin picks "newest modified".
    it_wpdb()->update(it_wpdb()->posts, ['post_modified' => '2099-01-01 00:00:00', 'post_modified_gmt' => '2099-01-01 00:00:00'], ['ID' => $reference]);
    clean_post_cache($reference);
    $out = ok_call('admin', 'create_page', ['title' => 'Nieuwe pagina', 'layout' => layout_of(['<h2>Welkom</h2>', '<p>Tekst</p>'])]);
    $d = $out->data;
    $id = $d['post_id'];
    ok($id > 0, 'post_id');
    eq(true, $d['saved']);
    eq('draft', $d['status'], 'draft by default');
    eq('draft', field_of($id, 'post_status'));
    eq('page', field_of($id, 'post_type'));
    eq('Nieuwe pagina', field_of($id, 'post_title'));
    eq('post ' . $reference, $d['conventions_source'], 'conventions learned from the newest published Divi page');
    eq(true, $d['wrapped']);

    $content = content_of($id);
    ok(strpos($content, '<!-- wp:divi/placeholder -->') === 0, 'starts with the divi/placeholder wrapper');
    ok(substr($content, -strlen('<!-- /wp:divi/placeholder -->')) === '<!-- /wp:divi/placeholder -->', 'ends with the wrapper');
    $openers = preg_match_all('/<!-- wp:divi\/(?!placeholder)/', $content);
    eq(5, $openers, 'section, row, column and two texts');
    eq($openers, substr_count($content, '"builderVersion":"5.18.2"'), 'every module carries the site builderVersion');
    eq(true, $d['render']['ok']);
    ok($d['render']['html_length'] > 0, 'test render produced HTML');
    ok($d['edit_url'] !== null && $d['preview_url'] !== null && $d['visual_builder_url'] !== null, 'edit, preview and visual builder URLs');

    // Meta: both Divi 5 flags, the learned layout, and nothing page-specific from the reference.
    eq('on', meta_of($id, '_et_pb_use_builder'));
    eq('on', meta_of($id, '_et_pb_use_divi_5'));
    eq('et_right_sidebar', meta_of($id, '_et_pb_page_layout'), 'learned _et_pb_page_layout');
    foreach (meta_keys($id) as $key) {
        if (strpos($key, '_et') !== 0) {
            continue;
        }
        ok(preg_match('/^_et_(pb|builder)_/', $key) === 1, "unexpected meta key $key");
        foreach (['post_settings', 'shortcode', '_ab_', 'css', 'cache', 'first_image'] as $excluded) {
            lacks($key, $excluded, 'page-specific meta key copied');
        }
    }
    ok(meta_of($id, '_et_pb_post_settings_title') === null, 'reference title meta not copied');
    ok(meta_of($id, '_et_pb_ab_current_shortcode') === null, 'reference shortcode meta not copied');
    $round = get_page_data('admin', $id);
    eq($d['content_hash'], $round['content_hash'], 'get_page agrees with the create_page hash');
    eq(2, count(array_filter(outline_map($round['outline']), function ($n) { return $n['module'] === 'divi/text'; })));
});

scenario('create.reference_without_wrapper_and_errors', function () {
    // An explicit reference page decides the storage form, here: no divi/placeholder wrapper.
    $unwrapped = str_replace(['<!-- wp:divi/placeholder -->', '<!-- /wp:divi/placeholder -->'], '', divi_content(['<p>x</p>']));
    $ref = make_post(['content' => $unwrapped, 'status' => 'publish', 'meta' => ['_et_pb_use_builder' => 'on', '_et_pb_use_divi_5' => 'on', '_et_pb_page_layout' => 'et_no_sidebar']]);
    $out = ok_call('admin', 'create_page', ['title' => 'Zonder wrapper', 'layout' => layout_of(), 'reference_post_id' => $ref]);
    $id = $out->data['post_id'];
    eq('post ' . $ref, $out->data['conventions_source']);
    eq(false, $out->data['wrapped']);
    ok(strpos(content_of($id), '<!-- wp:divi/section') === 0, 'stored without the wrapper');
    eq('et_no_sidebar', meta_of($id, '_et_pb_page_layout'));
    eq('on', meta_of($id, '_et_pb_use_divi_5'));

    err_call('admin', 'create_page', ['title' => 'x', 'layout' => layout_of(), 'reference_post_id' => 99999999], 'No post with ID');
    err_call('admin', 'create_page', ['title' => 'x', 'layout' => layout_of(), 'template' => 'does-not-exist.php'], 'Unknown template');
    err_call('admin', 'create_page', ['title' => '   ', 'layout' => layout_of()], 'title');
    err_call('admin', 'create_page', ['title' => 'x'], 'layout');
    err_call('admin', 'create_page', ['title' => 'x', 'layout' => [['module' => 'divi/text']]], 'top-level');
    err_call('admin', 'create_page', ['title' => 'x', 'layout' => layout_of(), 'status' => 'trash'], 'not allowed');
});

scenario('create.publish_permissions', function () {
    builder_page();
    // Contributors may write drafts but not publish.
    $e = err_call('contributor', 'create_page', ['title' => 'Publiceren', 'layout' => layout_of(), 'post_type' => 'post', 'status' => 'publish'], 'may not publish');
    $draft = ok_call('contributor', 'create_page', ['title' => 'Concept', 'layout' => layout_of(), 'post_type' => 'post']);
    eq('draft', field_of($draft->data['post_id'], 'post_status'));
    eq((int) It::$creds['contributor']['id'], (int) field_of($draft->data['post_id'], 'post_author'));
    // Authors cannot create pages at all (no edit_pages), but may publish their own posts.
    $before = post_count('page');
    err_call('author', 'create_page', ['title' => 'Auteurspagina', 'layout' => layout_of()], 'page');
    eq($before, post_count('page'), 'refused create made no page');
    $post = ok_call('author', 'create_page', ['title' => 'Auteurspost', 'layout' => layout_of(), 'post_type' => 'post', 'status' => 'publish']);
    eq('publish', field_of($post->data['post_id'], 'post_status'), 'author has publish_posts');
    // Admin publishes a page.
    $slug = 'gepubliceerd-' . dechex(mt_rand(4096, 65535));
    $page = ok_call('admin', 'create_page', ['title' => 'Gepubliceerd', 'layout' => layout_of(), 'status' => 'publish', 'slug' => $slug]);
    eq('publish', $page->data['status']);
    eq('publish', field_of($page->data['post_id'], 'post_status'));
    eq($slug, field_of($page->data['post_id'], 'post_name'));
    // Unsupported type is refused before the status is looked at.
    err_call('contributor', 'create_page', ['title' => 'x', 'layout' => layout_of(), 'post_type' => 'et_template', 'status' => 'publish'], 'et_template');
});

scenario('replace_page.divi_page', function () {
    $id = builder_page();
    $original = content_of($id);
    $d = get_page_data('admin', $id);
    $layout = layout_of(['<h2>Binnenkort</h2>', '<p>Nieuw verhaal</p>']);

    $e = err_call('admin', 'replace_page', ['post_id' => $id, 'layout' => $layout], 'expected_content_hash');
    err_call('admin', 'replace_page', ['post_id' => $id, 'layout' => $layout, 'expected_content_hash' => 'deadbeef00'], 'changed since you read it');
    eq($original, content_of($id));

    $out = ok_call('admin', 'replace_page', ['post_id' => $id, 'layout' => $layout, 'expected_content_hash' => $d['content_hash']]);
    eq(true, $out->data['saved']);
    eq(true, $out->data['wrapped'], 'wrapper kept');
    ok(strpos(content_of($id), '<!-- wp:divi/placeholder -->') === 0);
    $dropped = json_encode($out->data['dropped_texts'], JSON_UNESCAPED_UNICODE);
    has($dropped, 'Voorbeeld tegelwerken', 'dropped text reported');
    has($dropped, 'Meld je aan om op de hoogte te blijven', 'dropped text reported');
    lacks($dropped, 'Binnenkort', 'a text that is still on the page is not reported as dropped');
    assert_restore_point($id, $original, $out->data);
    eq('on', meta_of($id, '_et_pb_use_divi_5'));
    eq($out->data['content_hash'], get_page_data('admin', $id)['content_hash']);
});

scenario('replace_page.empty_layout', function () {
    $id = builder_page();
    $original = content_of($id);
    $h = get_page_data('admin', $id)['content_hash'];
    err_call('admin', 'replace_page', ['post_id' => $id, 'layout' => [], 'expected_content_hash' => $h], 'allow_empty');
    eq($original, content_of($id), 'empty layout refused, page untouched');
    $out = ok_call('admin', 'replace_page', ['post_id' => $id, 'layout' => [], 'allow_empty' => true, 'expected_content_hash' => $h]);
    eq(true, $out->data['saved']);
    eq([], get_page_data('admin', $id)['outline'], 'page is empty now');
    assert_restore_point($id, $original, $out->data);
});

scenario('replace_page.converts_non_divi_page', function () {
    $core = '<!-- wp:paragraph --><p>Gewone alinea in een blok</p><!-- /wp:paragraph --><!-- wp:quote --><blockquote class="wp-block-quote"><p>Een citaat</p></blockquote><!-- /wp:quote -->';
    $cases = ['core blocks' => $core, 'plain html' => '<p>Los HTML zonder blokken</p>'];
    foreach ($cases as $label => $content) {
        $id = make_post(['content' => $content]);
        eq(null, meta_of($id, '_et_pb_use_divi_5'), "$label: no flags before");
        $d = get_page_data('admin', $id);
        eq(false, $d['wrapped'], "$label: not wrapped before");
        $out = ok_call('admin', 'replace_page', ['post_id' => $id, 'layout' => layout_of(['<p>Nieuw</p>']), 'expected_content_hash' => $d['content_hash']]);
        eq(true, $out->data['wrapped'], "$label: wrapper added");
        ok(strpos(content_of($id), '<!-- wp:divi/placeholder -->') === 0, "$label: stored with wrapper");
        eq('on', meta_of($id, '_et_pb_use_builder'), "$label: builder flag");
        eq('on', meta_of($id, '_et_pb_use_divi_5'), "$label: divi 5 flag");
        has(implode(' ', $out->data['warnings']), 'not a Divi 5 layout', "$label: warning");
        $dropped = json_encode($out->data['dropped_texts'], JSON_UNESCAPED_UNICODE);
        has($dropped, $label === 'core blocks' ? 'Gewone alinea' : 'Los HTML', "$label: old text reported as dropped");
        assert_restore_point($id, $content, $out->data);
    }

    // On a non-Divi page, single-module edits do not apply.
    $id = make_post(['content' => $core]);
    $d = get_page_data('admin', $id);
    err_call('admin', 'update_module', ['post_id' => $id, 'path' => '0', 'attrs' => ['a' => 1], 'expected_content_hash' => $d['content_hash']], 'Divi blocks');
    err_call('admin', 'insert_module', ['post_id' => $id, 'node' => ['module' => 'divi/section'], 'expected_content_hash' => $d['content_hash']], 'replace_page');
    eq($core, content_of($id));
});

scenario('page.set_page_meta', function () {
    $id = builder_page(['status' => 'draft']);
    $original = content_of($id);
    $h = get_page_data('admin', $id)['content_hash'];

    ok_call('admin', 'set_page_meta', ['post_id' => $id, 'title' => 'Nieuwe titel']);
    eq('Nieuwe titel', field_of($id, 'post_title'));
    ok_call('admin', 'set_page_meta', ['post_id' => $id, 'slug' => 'Nieuwe Slug!']);
    eq('nieuwe-slug', field_of($id, 'post_name'), 'slug is sanitized');
    ok_call('admin', 'set_page_meta', ['post_id' => $id, 'excerpt' => 'Korte samenvatting']);
    eq('Korte samenvatting', field_of($id, 'post_excerpt'));
    $out = ok_call('admin', 'set_page_meta', ['post_id' => $id, 'status' => 'publish']);
    eq('publish', field_of($id, 'post_status'));
    eq($original, content_of($id), 'content untouched by every metadata change');
    eq($h, get_page_data('admin', $id)['content_hash']);

    // Templates: a valid one is stored, "default" is accepted, unknown and empty ones are refused.
    ok_call('admin', 'set_page_meta', ['post_id' => $id, 'template' => 'page-no-title']);
    eq('page-no-title', wp_cli('post meta get ' . $id . ' _wp_page_template'), 'template stored (verified with wp-cli)');
    eq('page-no-title', get_page_data('admin', $id)['template']);
    ok_call('admin', 'set_page_meta', ['post_id' => $id, 'template' => 'default']);
    eq('default', meta_of($id, '_wp_page_template'));
    $e = err_call('admin', 'set_page_meta', ['post_id' => $id, 'template' => 'does-not-exist.php'], 'Unknown template');
    has($e->text, 'Available', 'lists the available templates');
    err_call('admin', 'set_page_meta', ['post_id' => $id, 'template' => ''], 'empty');
    eq('default', meta_of($id, '_wp_page_template'), 'refused template did not change anything');

    // Refusals.
    err_call('admin', 'set_page_meta', ['post_id' => $id, 'status' => 'trash'], 'trash_content');
    err_call('admin', 'set_page_meta', ['post_id' => $id, 'status' => 'bogus'], 'not allowed');
    err_call('admin', 'set_page_meta', ['post_id' => $id], 'Nothing to change');
    err_call('admin', 'set_page_meta', ['post_id' => $id, 'title' => '  '], 'empty');
    err_call('admin', 'set_page_meta', ['post_id' => $id, 'parent' => 99999999], 'parent');
    err_call('admin', 'set_page_meta', ['post_id' => 99999999, 'title' => 'x'], 'No post with ID');
    eq('publish', field_of($id, 'post_status'), 'status unchanged by the refused calls');
    eq($original, content_of($id));
});

scenario('page.trash_content', function () {
    $id = builder_page();
    $out = ok_call('admin', 'trash_content', ['post_id' => $id]);
    eq('trash', $out->data['status']);
    eq('trash', field_of($id, 'post_status'));
    ok(field_of($id, 'post_content') !== '', 'trash is not a delete: the content is still there');
    err_call('admin', 'trash_content', ['post_id' => $id], 'already in the trash');
    err_call('admin', 'trash_content', ['post_id' => 99999999], 'No post with ID');
    // trashed pages do not show in the default listing
    $ids = array_column(ok_call('admin', 'list_content', ['per_page' => 100])->data['items'], 'id');
    not_in_list($id, $ids, 'trashed page in list_content');

    $other = builder_page();
    err_call('author', 'trash_content', ['post_id' => $other], 'may not');
    eq('publish', field_of($other, 'post_status'));
    ok_call('editor', 'trash_content', ['post_id' => $other]);
    eq('trash', field_of($other, 'post_status'));

    $attachment = make_post(['type' => 'attachment', 'status' => 'inherit', 'title' => 'bijlage']);
    err_call('admin', 'trash_content', ['post_id' => $attachment], 'attachment');
    eq('inherit', field_of($attachment, 'post_status'));
});

scenario('versions.list_and_exact_restore', function () {
    $id = builder_page();
    $original = content_of($id);
    $d = get_page_data('admin', $id);
    $edit = ok_call('admin', 'update_module', ['post_id' => $id, 'path' => '0.0.0.0', 'attrs' => ['content' => ['innerContent' => ['desktop' => ['value' => '<h2>Versie twee</h2>']]]], 'expected_content_hash' => $d['content_hash']]);
    $edited = content_of($id);
    ok($edited !== $original);
    assert_restore_point($id, $original, $edit->data);
    $restoreId = $edit->data['restore_revision_id'];

    $list = ok_call('admin', 'list_versions', ['post_id' => $id])->data;
    eq($edit->data['content_hash'], $list['current_content_hash']);
    ok($list['total'] >= 1 && $list['shown'] >= 1);
    $byId = [];
    foreach ($list['revisions'] as $rev) {
        $byId[$rev['revision_id']] = $rev;
        ok(preg_match('/^[0-9a-f]{10}$/', $rev['content_hash']) === 1, 'revision content_hash');
        ok(is_bool($rev['is_current']) && is_bool($rev['autosave']), 'flags');
    }
    ok(isset($byId[$restoreId]), 'the restore point is listed');
    eq($d['content_hash'], $byId[$restoreId]['content_hash'], 'restore point carries the original content hash');
    eq(false, $byId[$restoreId]['is_current']);
    eq(false, $byId[$restoreId]['autosave']);
    if (!empty($edit->data['revision_id'])) {
        eq(true, $byId[$edit->data['revision_id']]['is_current'], 'the revision after the edit is the current content');
    }

    $restored = ok_call('admin', 'restore_version', ['post_id' => $id, 'revision_id' => $restoreId]);
    eq(IT_FIXTURE_MD5, md5_of($id), 'restore gives the original bytes back');
    eq($d['content_hash'], $restored->data['content_hash']);
    // The restore is itself undoable: its restore point holds the edited state.
    $undo = $restored->data['restore_revision_id'];
    ok($undo > 0, 'restore_revision_id of the restore');
    eq(md5($edited), md5((string) it_wpdb()->get_var(it_wpdb()->prepare('SELECT post_content FROM ' . it_wpdb()->posts . ' WHERE ID = %d', $undo))), 'restore point of the restore holds the edited bytes');
    ok_call('admin', 'restore_version', ['post_id' => $id, 'revision_id' => $undo]);
    eq(md5($edited), md5_of($id), 'the restore can be undone');

    // A revision of another post is refused.
    $other = builder_page();
    $otherEdit = ok_call('admin', 'update_module', ['post_id' => $other, 'path' => '0.0.0.0', 'attrs' => ['content' => ['innerContent' => ['desktop' => ['value' => '<h2>x</h2>']]]], 'expected_content_hash' => get_page_data('admin', $other)['content_hash']]);
    err_call('admin', 'restore_version', ['post_id' => $id, 'revision_id' => $otherEdit->data['restore_revision_id']], 'does not belong');
    err_call('admin', 'restore_version', ['post_id' => $id, 'revision_id' => 0], 'does not belong');
});

scenario('malformed.page_is_read_only', function () {
    $v = '"builderVersion":"5.18.2"';
    $cases = [
        'unclosed section' => '<!-- wp:divi/placeholder --><!-- wp:divi/section {' . $v . '} --><!-- wp:divi/row {' . $v . '} -->',
        'stray closing tag' => '<!-- wp:divi/placeholder --><!-- wp:divi/section {' . $v . '} --><!-- /wp:divi/section --><!-- /wp:divi/row --><!-- /wp:divi/placeholder -->',
        'mismatched nesting' => '<!-- wp:divi/section {' . $v . '} --><!-- wp:divi/row {' . $v . '} --><!-- /wp:divi/section --><!-- /wp:divi/row -->',
    ];
    foreach ($cases as $label => $content) {
        $id = make_post(['content' => $content, 'status' => 'publish', 'meta' => builder_meta()]);
        $d = get_page_data('admin', $id);
        eq(false, $d['editable'], "$label: editable");
        ok(isset($d['warning']) && $d['warning'] !== '', "$label: get_page explains why");
        $h = $d['content_hash'];
        $attrs = ['content' => ['innerContent' => ['desktop' => ['value' => 'x']]]];
        $node = ['module' => 'divi/text', 'attrs' => $attrs];
        $refused = [
            ['update_module', ['path' => '0', 'attrs' => $attrs, 'expected_content_hash' => $h]],
            ['insert_module', ['node' => $node, 'parent_path' => '0', 'expected_content_hash' => $h]],
            ['insert_module', ['node' => ['module' => 'divi/section'], 'expected_content_hash' => $h]],
            ['move_module', ['path' => '0', 'to_parent_path' => '0', 'expected_content_hash' => $h]],
            ['delete_module', ['path' => '0', 'expected_content_hash' => $h]],
            ['replace_page', ['layout' => layout_of(), 'expected_content_hash' => $h]],
            ['replace_page', ['layout' => [], 'allow_empty' => true, 'expected_content_hash' => $h]],
            ['set_page_meta', ['title' => 'Nieuwe titel']],
            ['set_page_meta', ['status' => 'draft']],
            ['validate_layout', ['layout' => layout_of()]],
        ];
        foreach ($refused as [$tool, $args]) {
            err_call('admin', $tool, ['post_id' => $id] + $args, 'could not be parsed completely');
        }
        eq($content, content_of($id), "$label: bytes unchanged after every refused edit");
        eq('IT page', field_of($id, 'post_title'), "$label: title unchanged");
        eq('publish', field_of($id, 'post_status'), "$label: status unchanged");
        // Reading and housekeeping tools are not editing tools.
        ok_call('admin', 'list_versions', ['post_id' => $id]);
    }
    ok_call('admin', 'trash_content', ['post_id' => $id]);
});

scenario('posttypes.rules', function () {
    $types = ['page', 'post', 'et_pb_layout', 'et_header_layout', 'et_body_layout', 'et_footer_layout', 'et_template', 'et_theme_builder'];
    $editable = ['page', 'post', 'et_pb_layout', 'et_header_layout', 'et_body_layout', 'et_footer_layout'];
    $createable = ['page', 'post', 'et_pb_layout'];
    $ids = [];
    foreach ($types as $type) {
        $ids[$type] = make_post(['type' => $type, 'status' => 'publish', 'content' => divi_content(['<p>Inhoud ' . $type . '</p>']), 'meta' => builder_meta(), 'title' => 'IT ' . $type]);
    }

    foreach ($types as $type) {
        $id = $ids[$type];
        $stored = content_of($id);
        $args = ['post_id' => $id];
        if (in_array($type, $editable, true)) {
            $d = get_page_data('admin', $id);
            eq('divi/section', $d['outline'][0]['module'], "$type: get_page");
            eq($type, $d['post_type']);
            ok_call('admin', 'update_module', $args + ['path' => '0.0.0.0', 'attrs' => ['content' => ['innerContent' => ['desktop' => ['value' => '<p>Bewerkt</p>']]]], 'expected_content_hash' => $d['content_hash']]);
            has(content_of($id), 'Bewerkt', "$type: edited");
            ok_call('admin', 'list_versions', $args);
            ok_call('admin', 'set_page_meta', $args + ['title' => 'Titel ' . $type]);
            eq('Titel ' . $type, field_of($id, 'post_title'), "$type: set_page_meta");
            $list = ok_call('admin', 'list_content', ['post_type' => $type])->data;
            ok(in_array($id, array_column($list['items'], 'id'), true), "$type: listed");
        } else {
            foreach ([
                ['get_page', $args],
                ['update_module', $args + ['path' => '0.0.0.0', 'attrs' => ['a' => 1], 'expected_content_hash' => 'deadbeef00']],
                ['insert_module', $args + ['node' => ['module' => 'divi/section'], 'expected_content_hash' => 'deadbeef00']],
                ['replace_page', $args + ['layout' => layout_of(), 'expected_content_hash' => 'deadbeef00']],
                ['list_versions', $args],
                ['set_page_meta', $args + ['title' => 'x']],
                ['trash_content', $args],
                ['list_content', ['post_type' => $type]],
                ['create_page', ['title' => 'x', 'layout' => layout_of(), 'post_type' => $type]],
            ] as [$tool, $a]) {
                err_call('admin', $tool, $a, $type);
            }
            eq($stored, content_of($id), "$type: untouched");
            eq('publish', field_of($id, 'post_status'), "$type: not trashed");
        }
    }

    // Creating and trashing is limited to page, post and et_pb_layout.
    foreach ($editable as $type) {
        if (in_array($type, $createable, true)) {
            $new = ok_call('admin', 'create_page', ['title' => 'Nieuw ' . $type, 'layout' => layout_of(), 'post_type' => $type]);
            eq($type, field_of($new->data['post_id'], 'post_type'));
            ok_call('admin', 'trash_content', ['post_id' => $new->data['post_id']]);
            eq('trash', field_of($new->data['post_id'], 'post_status'));
        } else {
            $e = err_call('admin', 'create_page', ['title' => 'Nieuw ' . $type, 'layout' => layout_of(), 'post_type' => $type], $type);
            has($e->text, 'Allowed', "$type create: lists the allowed types");
            $e = err_call('admin', 'trash_content', ['post_id' => $ids[$type]], $type);
            has($e->text, 'Allowed', "$type trash: lists the allowed types");
            eq('publish', field_of($ids[$type], 'post_status'), "$type: still published");
        }
    }
    err_call('admin', 'get_page', ['post_id' => make_post(['type' => 'attachment', 'status' => 'inherit'])], 'attachment');
    err_call('admin', 'list_content', ['post_type' => 'wp_block'], 'wp_block');
});

scenario('revisions.limit_refuses_edits', function () {
    $id = builder_page();
    $original = content_of($id);
    $d = get_page_data('admin', $id);
    $first = ok_call('admin', 'update_module', ['post_id' => $id, 'path' => '0.0.0.0', 'attrs' => ['content' => ['innerContent' => ['desktop' => ['value' => '<h2>Eerst</h2>']]]], 'expected_content_hash' => $d['content_hash']]);
    $restoreId = $first->data['restore_revision_id'];
    $content = content_of($id);
    $h = $first->data['content_hash'];
    $attrs = ['content' => ['innerContent' => ['desktop' => ['value' => '<h2>Tweede</h2>']]]];
    try {
        foreach ([1, 0] as $limit) {
            update_option('it_revisions_to_keep', $limit);
            eq($limit, ok_call('admin', 'site_info')->data['revisions_to_keep'], "site_info reports the limit $limit");
            foreach ([
                ['update_module', ['path' => '0.0.0.0', 'attrs' => $attrs, 'expected_content_hash' => $h]],
                ['insert_module', ['node' => ['module' => 'divi/text'], 'parent_path' => '0.0.0', 'expected_content_hash' => $h]],
                ['move_module', ['path' => '0.0.0.0', 'to_parent_path' => '0.0.0', 'expected_content_hash' => $h]],
                ['delete_module', ['path' => '0.0.0.1', 'expected_content_hash' => $h]],
                ['replace_page', ['layout' => layout_of(), 'expected_content_hash' => $h]],
                ['restore_version', ['revision_id' => $restoreId]],
            ] as [$tool, $args]) {
                err_call('admin', $tool, ['post_id' => $id] + $args, 'WP_POST_REVISIONS');
            }
            eq($content, content_of($id), "limit $limit: nothing was written");
        }
        // A change that does not touch the content needs no restore point. (Last: saving the post lets WordPress
        // prune old revisions down to the limit.)
        update_option('it_revisions_to_keep', 1);
        ok_call('admin', 'set_page_meta', ['post_id' => $id, 'excerpt' => 'limit 1']);
        eq($content, content_of($id), 'set_page_meta left the content alone');
        update_option('it_revisions_to_keep', -1);
        eq(-1, ok_call('admin', 'site_info')->data['revisions_to_keep']);
        ok_call('admin', 'update_module', ['post_id' => $id, 'path' => '0.0.0.0', 'attrs' => $attrs, 'expected_content_hash' => $h]);
        has(content_of($id), 'Tweede', 'unlimited revisions: edits work');
    } finally {
        delete_option('it_revisions_to_keep');
    }
    ok_call('admin', 'update_module', ['post_id' => $id, 'path' => '0.0.0.0', 'attrs' => ['content' => ['innerContent' => ['desktop' => ['value' => '<h2>Derde</h2>']]]], 'expected_content_hash' => get_page_data('admin', $id)['content_hash']]);
    has(content_of($id), 'Derde', 'edits work again once the override is gone');
});

scenario('permissions.editing_rights', function () {
    $adminPage = builder_page();
    $original = content_of($adminPage);
    $h = get_page_data('admin', $adminPage)['content_hash'];
    $attrs = ['content' => ['innerContent' => ['desktop' => ['value' => '<p>x</p>']]]];

    // An author has no edit_pages: no page is editable, not even to read, whoever owns it.
    foreach ([
        ['get_page', []],
        ['update_module', ['path' => '0.0.0.0', 'attrs' => $attrs, 'expected_content_hash' => $h]],
        ['insert_module', ['node' => ['module' => 'divi/text'], 'parent_path' => '0.0.0', 'expected_content_hash' => $h]],
        ['move_module', ['path' => '0.0.0.0', 'to_parent_path' => '0.0.0', 'expected_content_hash' => $h]],
        ['delete_module', ['path' => '0.0.0.1', 'expected_content_hash' => $h]],
        ['replace_page', ['layout' => layout_of(), 'expected_content_hash' => $h]],
        ['set_page_meta', ['title' => 'x']],
        ['list_versions', []],
        ['restore_version', ['revision_id' => 1]],
        ['trash_content', []],
        ['validate_layout', ['layout' => layout_of()]],
    ] as [$tool, $args]) {
        err_call('author', $tool, ['post_id' => $adminPage] + $args);
    }
    eq($original, content_of($adminPage), 'author changed nothing');
    eq('publish', field_of($adminPage, 'post_status'));

    // The editor may edit it.
    ok_call('editor', 'get_page', ['post_id' => $adminPage]);
    ok_call('editor', 'list_versions', ['post_id' => $adminPage]);
    ok_call('editor', 'update_module', ['post_id' => $adminPage, 'path' => '0.0.0.1', 'attrs' => $attrs, 'expected_content_hash' => $h]);

    // Authors work on their own posts only.
    $own = ok_call('author', 'create_page', ['title' => 'Eigen post', 'layout' => layout_of(['<p>a</p>', '<p>b</p>']), 'post_type' => 'post']);
    $ownId = $own->data['post_id'];
    $d = ok_call('author', 'get_page', ['post_id' => $ownId])->data;
    ok_call('author', 'update_module', ['post_id' => $ownId, 'path' => '0.0.0.1', 'attrs' => ['content' => ['innerContent' => ['desktop' => ['value' => '<p>door auteur</p>']]]], 'expected_content_hash' => $d['content_hash']]);
    has(content_of($ownId), 'door auteur');
    $foreign = make_post(['type' => 'post', 'status' => 'publish', 'content' => divi_content(), 'meta' => builder_meta()]);
    err_call('author', 'get_page', ['post_id' => $foreign], 'may not edit');

    // list_content: scoped to what the user may edit, with totals that do not leak other people's items.
    $list = ok_call('author', 'list_content', ['post_type' => 'post'])->data;
    $ids = array_column($list['items'], 'id');
    in_list($ownId, $ids);
    not_in_list($foreign, $ids, 'foreign post in the author listing');
    eq(count($list['items']), $list['total'], 'total counts only what the author may edit');
    err_call('author', 'list_content', ['post_type' => 'page'], 'may not edit');
    err_call('subscriber', 'list_content', [], 'unavailable');
    $adminList = ok_call('admin', 'list_content', ['post_type' => 'post', 'per_page' => 1, 'page' => 2])->data;
    eq(2, $adminList['page']);
    eq(1, count($adminList['items']), 'pagination');
    ok($adminList['total'] >= 2 && $adminList['total_pages'] >= 2, 'totals');
});
