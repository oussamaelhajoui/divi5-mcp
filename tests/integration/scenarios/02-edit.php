<?php
// Reading and editing the real stored page: outline, byte identity, [] / {} fidelity, hashes, validation.

scenario('guide.authoring_and_schema', function () {
    $guide = ok_call('admin', 'get_authoring_guide');
    ok(strlen($guide->text) > 2000, 'guide is substantial');
    ok(preg_match('//u', $guide->text) === 1, 'guide is valid UTF-8');
    has($guide->text, 'divi/section');
    has($guide->text, 'divi/row');

    $schema = ok_call('admin', 'get_module_schema', ['name' => 'divi/text']);
    eq('divi/text', $schema->data['name']);
    $unknown = err_call('admin', 'get_module_schema', ['name' => 'divi/txt']);
    has($unknown->text, 'divi/text', 'suggestion for a typo');
});

scenario('page.get_outline_real_page', function () {
    $id = builder_page();
    $d = get_page_data('admin', $id);
    eq(true, $d['wrapped'], 'wrapped in divi/placeholder');
    eq(true, $d['editable']);
    eq('publish', $d['status']);
    eq('Binnenkort', $d['title']);
    eq(content_hash_of($id), $d['content_hash'], 'content_hash is sha1(content)[0:10]');
    ok($d['edit_url'] !== null && $d['preview_url'] !== null && $d['visual_builder_url'] !== null, 'urls');

    eq(1, count($d['outline']), 'one root: the section (the placeholder wrapper is not shown)');
    $map = outline_map($d['outline']);
    eq('divi/section', $map['0']['module']);
    $count = [];
    foreach ($map as $node) {
        $count[$node['module']] = ($count[$node['module']] ?? 0) + 1;
    }
    eq(['divi/section' => 1, 'divi/row' => 3, 'divi/column' => 4, 'divi/text' => 3, 'divi/divider' => 1, 'divi/signup' => 1], $count, 'module counts');
    eq('divi/row', $map['0.1.0.0']['module'], 'a row nested in a column');
    eq('divi/signup', $map['0.1.0.0.1.0']['module']);
    eq('divi/text', $map['0.0.0.0']['module']);
    foreach ($map as $path => $node) {
        ok(preg_match('/^[0-9a-f]{10}$/', $node['hash']) === 1, "hash of $path");
    }

    // Reduced views.
    $lean = get_page_data('admin', $id, ['with_attrs' => false]);
    foreach (outline_map($lean['outline']) as $node) {
        ok(!array_key_exists('attrs', $node), 'with_attrs=false leaves attrs out');
    }
    $shallow = get_page_data('admin', $id, ['max_depth' => 2]);
    $m2 = outline_map($shallow['outline']);
    eq(['0', '0.0', '0.1'], array_map('strval', array_keys($m2)), 'max_depth 2');
    ok($m2['0.0']['children_count'] > 0, 'children_count at the cut-off');
    $part = get_page_data('admin', $id, ['path' => '0.1']);
    eq('0.1', $part['outline'][0]['path']);

    $list = ok_call('admin', 'list_content', ['search' => 'Binnenkort'])->data;
    $row = null;
    foreach ($list['items'] as $item) {
        if ($item['id'] === $id) {
            $row = $item;
        }
    }
    ok($row !== null && $row['is_divi'] === true, 'list_content shows the page as a Divi page');
});

scenario('edit.update_module_byte_identity', function () {
    $id = builder_page();
    $original = content_of($id);
    eq(IT_FIXTURE_MD5, md5($original), 'fixture bytes');
    $d = get_page_data('admin', $id);
    $old = outline_map($d['outline'])['0.0.0.0']['attrs']['content']['innerContent']['desktop']['value'];
    eq('<h2>Binnenkort</h2>', $old);
    $oldEncoded = json_escape_like_divi($old);
    eq(1, substr_count($original, $oldEncoded), 'the old text occurs exactly once in the stored bytes (as ' . $oldEncoded . ')');

    $new = '<h2>Getest en klaar</h2>';
    $out = ok_call('admin', 'update_module', [
        'post_id' => $id, 'path' => '0.0.0.0',
        'attrs' => ['content' => ['innerContent' => ['desktop' => ['value' => $new]]]],
        'expected_content_hash' => $d['content_hash'],
    ]);
    eq(true, $out->data['saved']);

    $expected = str_replace($oldEncoded, json_escape_like_divi($new), $original);
    $stored = content_of($id);
    ok($stored !== $original, 'content changed');
    eq(md5($expected), md5($stored), 'only the target text differs, every other byte is identical (\\u003c escapes included)');
    eq(substr_count($original, IT_LT), substr_count($stored, IT_LT), 'the escapes of the untouched blocks are intact');
    eq($stored, $expected);
    eq(true, $out->data['stored_identical']);
    assert_restore_point($id, $original, $out->data);

    // An ampersand is stored in Divi's escaped form but reads back as typed.
    $d2 = get_page_data('admin', $id);
    ok_call('admin', 'update_module', ['post_id' => $id, 'path' => '0.0.0.0', 'attrs' => ['content' => ['innerContent' => ['desktop' => ['value' => '<p>Tegels & voegen</p>']]]], 'expected_content_hash' => $d2['content_hash']]);
    eq('<p>Tegels & voegen</p>', outline_map(get_page_data('admin', $id)['outline'])['0.0.0.0']['attrs']['content']['innerContent']['desktop']['value'], 'ampersand round-trips');

    // The other two text blocks are byte-identical.
    foreach (['<h1>Voorbeeld tegelwerken</h1>', '<h2>Meld je aan om op de hoogte te blijven</h2>'] as $untouched) {
        ok(strpos($stored, json_escape_like_divi($untouched)) !== false, 'untouched text still stored as before');
    }
});

scenario('edit.empty_list_and_object_fidelity', function () {
    $id = builder_page();
    $original = content_of($id);
    eq(4, substr_count($original, '"style":[]'), 'fixture has four "style":[]');
    $d = ok_call('admin', 'get_page', ['post_id' => $id]);
    $signup = outline_node_obj($d->obj->outline, '0.1.0.0.1.0');
    eq('divi/signup', $signup->module);

    // replace with the attrs exactly as get_page returned them: the stored bytes must not change at all
    $out = ok_call('admin', 'update_module', [
        'post_id' => $id, 'path' => '0.1.0.0.1.0', 'attrs' => $signup->attrs, 'mode' => 'replace',
        'expected_content_hash' => $d->data['content_hash'],
    ]);
    eq(IT_FIXTURE_MD5, md5_of($id), 'replace with copied attrs leaves the page byte-identical');
    eq($d->data['content_hash'], $out->data['content_hash'], 'content hash unchanged');

    // merge changes one value and keeps [] where it was
    $out = ok_call('admin', 'update_module', [
        'post_id' => $id, 'path' => '0.1.0.0.1.0', 'mode' => 'merge',
        'attrs' => J('{"module":{"meta":{"adminLabel":{"desktop":{"value":"Aanmelden"}}}}}'),
        'expected_content_hash' => $out->data['content_hash'],
    ]);
    $stored = content_of($id);
    ok($stored !== $original, 'merge changed the page');
    eq(4, substr_count($stored, '"style":[]'), 'merge keeps "style":[]');
    eq(0, substr_count($stored, '"style":{}'), 'merge does not turn [] into {}');
    eq(substr_count($original, '{}'), substr_count($stored, '{}'), 'no {} appeared or vanished');
    has($stored, 'Aanmelden');

    // a new module with both an empty list and an empty object keeps them apart
    $page = make_post(['content' => divi_content(['<p>x</p>']), 'meta' => builder_meta()]);
    $h = get_page_data('admin', $page)['content_hash'];
    $node = J('{"module":"divi/text","attrs":{"a":[],"b":{}}}');
    $ins = ok_call('admin', 'insert_module', ['post_id' => $page, 'node' => $node, 'parent_path' => '0.0.0', 'expected_content_hash' => $h]);
    has(content_of($page), '{"a":[],"b":{},"builderVersion":"5.18.2"}', 'empty list and empty object stored as sent');
});

scenario('edit.hashes_required_and_chain', function () {
    $id = builder_page();
    $original = content_of($id);
    $d = get_page_data('admin', $id);
    $h = $d['content_hash'];
    $textAttrs = ['content' => ['innerContent' => ['desktop' => ['value' => '<h2>Nieuw</h2>']]]];
    $node = ['module' => 'divi/text', 'attrs' => $textAttrs];

    // Every content edit needs a hash.
    err_call('admin', 'update_module', ['post_id' => $id, 'path' => '0.0.0.0', 'attrs' => $textAttrs], 'expected_content_hash');
    err_call('admin', 'insert_module', ['post_id' => $id, 'node' => $node, 'parent_path' => '0.0.0'], 'expected_content_hash');
    err_call('admin', 'move_module', ['post_id' => $id, 'path' => '0.0.0.0', 'to_parent_path' => '0.0.0'], 'expected_content_hash');
    err_call('admin', 'delete_module', ['post_id' => $id, 'path' => '0.0.0.1'], 'expected_content_hash');
    err_call('admin', 'replace_page', ['post_id' => $id, 'layout' => layout_of()], 'expected_content_hash');
    eq(IT_FIXTURE_MD5, md5_of($id), 'nothing written without hashes');

    // A wrong hash is refused with the instruction to read again.
    foreach ([
        ['update_module', ['path' => '0.0.0.0', 'attrs' => $textAttrs]],
        ['insert_module', ['node' => $node, 'parent_path' => '0.0.0']],
        ['move_module', ['path' => '0.0.0.0', 'to_parent_path' => '0.0.0']],
        ['delete_module', ['path' => '0.0.0.1']],
        ['replace_page', ['layout' => layout_of()]],
    ] as [$tool, $args]) {
        err_call('admin', $tool, ['post_id' => $id, 'expected_content_hash' => 'deadbeef00'] + $args, 'changed since you read it');
    }
    err_call('admin', 'update_module', ['post_id' => $id, 'path' => '0.0.0.0', 'attrs' => $textAttrs, 'expected_hash' => 'deadbeef00'], 'changed since you read it');
    eq(IT_FIXTURE_MD5, md5_of($id), 'nothing written with wrong hashes');

    // The module hash alone is accepted for a module edit.
    $moduleHash = outline_map($d['outline'])['0.0.0.0']['hash'];
    $step = ok_call('admin', 'update_module', ['post_id' => $id, 'path' => '0.0.0.0', 'attrs' => $textAttrs, 'expected_hash' => $moduleHash]);
    $h = $step->data['content_hash'];
    $afterUpdate = content_of($id);
    assert_restore_point($id, $original, $step->data);

    // Chain of 4 edits using only hashes and paths from the previous answers.
    $before = content_of($id);
    $step = ok_call('admin', 'update_module', ['post_id' => $id, 'path' => '0.0.0.1', 'attrs' => ['content' => ['innerContent' => ['desktop' => ['value' => '<h1>Chain</h1>']]]], 'expected_content_hash' => $h]);
    assert_restore_point($id, $before, $step->data);
    $h = $step->data['content_hash'];
    $afterEdit1 = content_of($id);

    $before = content_of($id);
    $step = ok_call('admin', 'insert_module', ['post_id' => $id, 'node' => $node, 'parent_path' => '0.0.0', 'index' => 0, 'expected_content_hash' => $h]);
    eq('0.0.0.0', $step->data['path'], 'inserted first in the column');
    assert_restore_point($id, $before, $step->data);
    $h = $step->data['content_hash'];
    $insertedPath = $step->data['path'];

    $before = content_of($id);
    $step = ok_call('admin', 'move_module', ['post_id' => $id, 'path' => $insertedPath, 'to_parent_path' => '0.0.0', 'index' => -1, 'expected_hash' => $step->data['hash']]);
    assert_restore_point($id, $before, $step->data);
    $h = $step->data['content_hash'];
    $movedPath = $step->data['path'];
    eq('0.0.0.2', $movedPath, 'moved to the end of the column');

    $before = content_of($id);
    $step = ok_call('admin', 'delete_module', ['post_id' => $id, 'path' => $movedPath, 'expected_content_hash' => $h]);
    assert_restore_point($id, $before, $step->data);
    $h = $step->data['content_hash'];
    // The container's whitespace-only text nodes between blocks (real newlines; newlines inside values are escaped) are not kept
    // when its children change, so compare without them. Every block must be byte-identical.
    eq(md5(str_replace("
", '', $afterEdit1)), md5(str_replace("
", '', content_of($id))), 'insert + move + delete of the new module restores every block byte for byte');
    eq($h, get_page_data('admin', $id)['content_hash'], 'the last returned hash equals what get_page reports');
});

scenario('validation.blocks_and_dry_run', function () {
    $id = builder_page();
    $h = get_page_data('admin', $id)['content_hash'];
    $text = ['module' => 'divi/text', 'attrs' => ['content' => ['innerContent' => ['desktop' => ['value' => '<p>x</p>']]]]];

    $e = err_call('admin', 'insert_module', ['post_id' => $id, 'node' => $text, 'parent_path' => '0', 'expected_content_hash' => $h], 'cannot be a direct child of divi/section');
    has($e->text, 'Nothing was saved');
    has($e->text, 'divi/row', 'says what is valid');
    $e = err_call('admin', 'insert_module', ['post_id' => $id, 'node' => ['module' => 'divi/txt'], 'parent_path' => '0.0.0', 'expected_content_hash' => $h], 'unknown module');
    has($e->text, 'divi/text', 'suggests the closest known module');
    err_call('admin', 'insert_module', ['post_id' => $id, 'node' => ['module' => 'divi/column'], 'parent_path' => '0', 'expected_content_hash' => $h], 'divi/column');
    err_call('admin', 'insert_module', ['post_id' => $id, 'node' => ['module' => 'divi/row'], 'expected_content_hash' => $h], 'top-level');
    // move a text into the section
    err_call('admin', 'move_module', ['post_id' => $id, 'path' => '0.0.0.0', 'to_parent_path' => '0', 'expected_content_hash' => $h], 'direct child of divi/section');
    // move a module into its own subtree
    err_call('admin', 'move_module', ['post_id' => $id, 'path' => '0.1', 'to_parent_path' => '0.1.0', 'expected_content_hash' => $h], 'own subtree');
    // delete with the wrong module hash
    err_call('admin', 'delete_module', ['post_id' => $id, 'path' => '0.1', 'expected_hash' => 'deadbeef00'], 'changed since you read it');
    eq(IT_FIXTURE_MD5, md5_of($id), 'content unchanged after every refusal');

    // The dry run reports the same errors and writes nothing.
    $bad = ok_call('admin', 'validate_layout', ['layout' => [['module' => 'divi/section', 'children' => [$text]]]]);
    eq(false, $bad->data['saved']);
    ok(count($bad->data['errors']) >= 1, 'validate_layout reports the error');
    has(implode(' ', $bad->data['errors']), 'direct child of divi/section');
    $good = ok_call('admin', 'validate_layout', ['layout' => layout_of()]);
    eq([], $good->data['errors']);
    eq(false, $good->data['saved']);
    $unknown = ok_call('admin', 'validate_layout', ['layout' => [['module' => 'divi/section', 'children' => [['module' => 'divi/row', 'children' => [['module' => 'divi/column', 'children' => [['module' => 'divi/txt']]]]]]]]]);
    has(implode(' ', $unknown->data['errors']), 'Closest known modules');
    eq(IT_FIXTURE_MD5, md5_of($id), 'validate_layout wrote nothing');
});

scenario('validation.preexisting_error_is_warning', function () {
    $v = '"builderVersion":"5.18.2"';
    $txt = function ($html) use ($v) {
        return '<!-- wp:divi/text {' . $v . ',"content":{"innerContent":{"desktop":{"value":"' . $html . '"}}}} /-->';
    };
    // A text directly in a section is invalid, and already present.
    $content = '<!-- wp:divi/placeholder --><!-- wp:divi/section {' . $v . '} -->' . $txt('Direct') . '<!-- wp:divi/row {' . $v . '} --><!-- wp:divi/column {' . $v . '} -->'
        . $txt('In column') . '<!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section --><!-- /wp:divi/placeholder -->';
    $id = make_post(['content' => $content, 'meta' => builder_meta()]);
    $d = get_page_data('admin', $id);
    $map = outline_map($d['outline']);
    eq('divi/text', $map['0.0']['module']);
    eq('divi/text', $map['0.1.0.0']['module']);

    // Editing another module works; the old violation is only a warning.
    $out = ok_call('admin', 'update_module', [
        'post_id' => $id, 'path' => '0.1.0.0', 'expected_content_hash' => $d['content_hash'],
        'attrs' => ['content' => ['innerContent' => ['desktop' => ['value' => 'Changed']]]],
    ]);
    $warnings = implode("\n", $out->data['warnings']);
    has($warnings, 'divi/text cannot be a direct child of divi/section');
    has($warnings, '(already present before this edit)');
    $afterEdit = content_of($id);

    // A second, identical violation is blocked.
    $e = err_call('admin', 'insert_module', [
        'post_id' => $id, 'parent_path' => '0', 'node' => ['module' => 'divi/text'], 'expected_content_hash' => $out->data['content_hash'],
    ], 'direct child of divi/section');
    has($e->text, 'Nothing was saved');
    eq($afterEdit, content_of($id), 'blocked insert wrote nothing');

    // And the violation does not make the pair valid on another page (no "observed pairs" override).
    $other = builder_page();
    err_call('admin', 'insert_module', [
        'post_id' => $other, 'parent_path' => '0', 'node' => ['module' => 'divi/text'], 'expected_content_hash' => get_page_data('admin', $other)['content_hash'],
    ], 'direct child of divi/section');
});

scenario('edit.backslash_guard', function () {
    $id = builder_page();
    $d = get_page_data('admin', $id);
    $pages = post_count('page');
    foreach (['<p>ends with a backslash\\', '<p>two\\\\', '<p>after html</p>\\'] as $bad) {
        $attrs = ['content' => ['innerContent' => ['desktop' => ['value' => $bad]]]];
        err_call('admin', 'update_module', ['post_id' => $id, 'path' => '0.0.0.0', 'attrs' => $attrs, 'expected_content_hash' => $d['content_hash']], 'cannot be stored safely');
        err_call('admin', 'insert_module', ['post_id' => $id, 'parent_path' => '0.0.0', 'node' => ['module' => 'divi/text', 'attrs' => $attrs], 'expected_content_hash' => $d['content_hash']], 'cannot be stored safely');
        $v = call('admin', 'validate_layout', ['layout' => layout_of([$bad])]);
        ok($v->isError || !empty($v->data['errors']), 'validate_layout refuses a trailing backslash');
        err_call('admin', 'create_page', ['title' => 'Backslash', 'layout' => layout_of([$bad])], 'cannot be stored safely');
    }
    eq(IT_FIXTURE_MD5, md5_of($id), 'nothing saved');
    eq($pages, post_count('page'), 'create_page created nothing');

    // A backslash inside a value round-trips.
    $out = ok_call('admin', 'update_module', ['post_id' => $id, 'path' => '0.0.0.0', 'attrs' => ['content' => ['innerContent' => ['desktop' => ['value' => '<p>a\\b</p>']]]], 'expected_content_hash' => $d['content_hash']]);
    $back = get_page_data('admin', $id);
    eq('<p>a\\b</p>', outline_map($back['outline'])['0.0.0.0']['attrs']['content']['innerContent']['desktop']['value'], 'inner backslash round-trips');
    eq(true, $out->data['stored_identical']);
});

scenario('edit.external_change_is_not_overwritten', function () {
    $id = builder_page();
    $d = get_page_data('admin', $id);
    // Someone else edits the page between get_page and the edit.
    $db = it_wpdb();
    $changed = str_replace('Binnenkort', 'Extern gewijzigd', content_of($id));
    $db->update($db->posts, ['post_content' => $changed], ['ID' => $id]);
    clean_post_cache($id);

    $attrs = ['content' => ['innerContent' => ['desktop' => ['value' => '<p>mine</p>']]]];
    err_call('admin', 'update_module', ['post_id' => $id, 'path' => '0.0.0.1', 'attrs' => $attrs, 'expected_content_hash' => $d['content_hash']], 'changed since you read it');
    err_call('admin', 'replace_page', ['post_id' => $id, 'layout' => layout_of(), 'expected_content_hash' => $d['content_hash']], 'changed since you read it');
    eq($changed, content_of($id), 'the external edit stays intact');
    // With fresh hashes the edit goes through and keeps the external change.
    $fresh = get_page_data('admin', $id);
    ok_call('admin', 'update_module', ['post_id' => $id, 'path' => '0.0.0.1', 'attrs' => $attrs, 'expected_content_hash' => $fresh['content_hash']]);
    has(content_of($id), 'Extern gewijzigd');
});
