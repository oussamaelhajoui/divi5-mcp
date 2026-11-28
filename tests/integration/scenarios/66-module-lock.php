<?php
// lock_module, unlock_module, duplicate_module, and the writing tools that leave a locked module alone unless forced.
// Divi stores the lock on the block: {"locked": {"desktop": {"value": "on"}}}.

const IT_LOCK_ON = '"locked":{"desktop":{"value":"on"}}';
const IT_LOCK_OFF = '"locked":{"desktop":{"value":"off"}}';

/** section 0 > row 0.0 > column 0.0.0 > texts 0.0.0.0 and 0.0.0.1. */
function it_lock_page(array $o = []): int
{
    return make_post($o + ['content' => divi_content(['<p>First</p>', '<p>Second</p>']), 'title' => 'Lock page']);
}

scenario('lock.lock_and_unlock_a_module', function () {
    $page = it_lock_page();
    $before = content_of($page);
    foreach (['lock_module', 'unlock_module', 'duplicate_module'] as $tool) {
        in_list($tool, tool_names('contributor'), $tool . ' listed');
    }

    err_call('admin', 'lock_module', ['post_id' => $page, 'path' => '0.0.0.0'], 'expected_hash');
    err_call('admin', 'lock_module', ['post_id' => $page, 'path' => '0.0.0.0', 'expected_content_hash' => 'stale00000'], 'changed since');
    err_call('admin', 'lock_module', ['post_id' => $page, 'expected_content_hash' => content_hash_of($page)], '"path" is required');
    err_call('admin', 'lock_module', ['post_id' => $page, 'path' => '0.4', 'expected_content_hash' => content_hash_of($page)], 'No node at path');
    err_call('admin', 'lock_module', ['post_id' => 99999999, 'path' => '0', 'expected_content_hash' => 'x'], 'No post with ID');
    err_call('contributor', 'lock_module', ['post_id' => $page, 'path' => '0.0.0.0', 'expected_content_hash' => content_hash_of($page)], 'may not edit');
    eq($before, content_of($page));

    $locked = ok_call('admin', 'lock_module', ['post_id' => $page, 'path' => '0.0.0.0', 'expected_content_hash' => content_hash_of($page)])->data;
    eq(true, $locked['saved']);
    eq(true, $locked['locked']);
    eq('divi/text', $locked['module']);
    eq('0.0.0.0', $locked['path']);
    eq(content_hash_of($page), $locked['content_hash']);
    assert_restore_point($page, $before, $locked);
    eq(1, substr_count(content_of($page), IT_LOCK_ON), 'the lock is stored on the block, where Divi reads it');
    has(content_of($page), 'First');
    $attrs = outline_map(get_page_data('admin', $page)['outline'])['0.0.0.0']['attrs'];
    eq(['desktop' => ['value' => 'on']], $attrs['locked']);
    eq($locked['hash'], outline_map(get_page_data('admin', $page)['outline'])['0.0.0.0']['hash']);
    // The validator knows the attribute: no "unknown attribute key" warning.
    lacks(implode(' ', $locked['warnings']), 'unknown attribute');

    $again = ok_call('admin', 'lock_module', ['post_id' => $page, 'path' => '0.0.0.0', 'expected_hash' => $locked['hash']])->data;
    eq(false, $again['saved']);
    has($again['message'], 'already locked');

    $unlocked = ok_call('admin', 'unlock_module', ['post_id' => $page, 'path' => '0.0.0.0', 'expected_hash' => $locked['hash']])->data;
    eq(true, $unlocked['saved']);
    eq(false, $unlocked['locked']);
    eq(0, substr_count(content_of($page), IT_LOCK_ON));
    eq(1, substr_count(content_of($page), IT_LOCK_OFF), 'unlocking stores "off", as the Visual Builder does');
    $notLocked = ok_call('admin', 'unlock_module', ['post_id' => $page, 'path' => '0.0.0.1', 'expected_content_hash' => $unlocked['content_hash']])->data;
    eq(false, $notLocked['saved']);
    has($notLocked['message'], 'was not locked');

    // A lock on a parent covers its children: unlocking the child changes nothing and says so.
    $section = ok_call('admin', 'lock_module', ['post_id' => $page, 'path' => '0', 'expected_content_hash' => $unlocked['content_hash']])->data;
    eq('divi/section', $section['module']);
    $child = ok_call('admin', 'unlock_module', ['post_id' => $page, 'path' => '0.0.0.1', 'expected_content_hash' => $section['content_hash']])->data;
    eq(false, $child['saved']);
    eq('0', $child['locked_by_parent']);
    has($child['note'], 'stays protected');

    // Only Divi modules can be locked.
    $mixed = make_post(['content' => "<!-- wp:paragraph -->\n<p>Plain</p>\n<!-- /wp:paragraph -->"]);
    err_call('admin', 'lock_module', ['post_id' => $mixed, 'path' => '0', 'expected_content_hash' => content_hash_of($mixed)], 'Only Divi modules can be locked');
});

scenario('lock.writing_tools_leave_locked_modules_alone', function () {
    $page = it_lock_page();
    $lock = ok_call('admin', 'lock_module', ['post_id' => $page, 'path' => '0.0.0.0', 'expected_content_hash' => content_hash_of($page)])->data;
    $before = content_of($page);
    $hash = $lock['content_hash'];
    $newText = ['content' => ['innerContent' => ['desktop' => ['value' => '<p>Changed</p>']]]];

    // The locked module itself.
    $refused = err_call('admin', 'update_module', ['post_id' => $page, 'path' => '0.0.0.0', 'attrs' => $newText, 'expected_content_hash' => $hash]);
    has($refused->text, 'The module at "0.0.0.0" is locked in Divi, so it was not changed');
    has($refused->text, 'unlock_module');
    has($refused->text, 'force: true');
    err_call('admin', 'update_module', ['post_id' => $page, 'path' => '0.0.0.0', 'attrs' => $newText, 'force' => false, 'expected_content_hash' => $hash], 'is locked in Divi');
    err_call('admin', 'delete_module', ['post_id' => $page, 'path' => '0.0.0.0', 'expected_content_hash' => $hash], 'so it was not deleted');
    err_call('admin', 'move_module', ['post_id' => $page, 'path' => '0.0.0.0', 'index' => 1, 'expected_content_hash' => $hash], 'so it was not moved');
    // A container that holds it cannot be deleted either.
    err_call('admin', 'delete_module', ['post_id' => $page, 'path' => '0.0', 'expected_content_hash' => $hash], 'contains the locked module at "0.0.0.0"');
    eq($before, content_of($page), 'nothing was saved');

    // Unlocked modules next to it behave as before.
    $sibling = ok_call('admin', 'update_module', ['post_id' => $page, 'path' => '0.0.0.1', 'attrs' => $newText, 'expected_content_hash' => $hash])->data;
    eq(true, $sibling['saved']);
    has(content_of($page), 'Changed');
    $inserted = ok_call('admin', 'insert_module', ['post_id' => $page, 'parent_path' => '0.0.0', 'node' => ['module' => 'divi/text'], 'expected_content_hash' => $sibling['content_hash']])->data;
    eq('0.0.0.2', $inserted['path']);
    $moved = ok_call('admin', 'move_module', ['post_id' => $page, 'path' => '0.0.0.2', 'to_parent_path' => '0.0.0', 'index' => 1, 'expected_content_hash' => $inserted['content_hash']])->data;
    eq('0.0.0.1', $moved['path']);
    $deleted = ok_call('admin', 'delete_module', ['post_id' => $page, 'path' => '0.0.0.1', 'expected_content_hash' => $moved['content_hash']])->data;
    eq(true, $deleted['saved']);

    // force: true is the explicit way through.
    $forced = ok_call('admin', 'update_module', ['post_id' => $page, 'path' => '0.0.0.0', 'attrs' => $newText, 'force' => true, 'expected_content_hash' => $deleted['content_hash']])->data;
    eq(true, $forced['saved']);
    eq(1, substr_count(content_of($page), IT_LOCK_ON), 'a forced edit keeps the lock');
    lacks(content_of($page), 'First');

    // A locked container: nothing goes in, out or changes below it.
    $column = ok_call('admin', 'lock_module', ['post_id' => $page, 'path' => '0.0.0', 'expected_content_hash' => $forced['content_hash']])->data;
    $h = $column['content_hash'];
    $snapshot = content_of($page);
    err_call('admin', 'insert_module', ['post_id' => $page, 'parent_path' => '0.0.0', 'node' => ['module' => 'divi/text'], 'expected_content_hash' => $h], 'so it was not given a new module');
    $covered = err_call('admin', 'update_module', ['post_id' => $page, 'path' => '0.0.0.1', 'attrs' => $newText, 'expected_content_hash' => $h]);
    has($covered->text, 'The module at "0.0.0.1" is covered by the locked module at "0.0.0"');
    err_call('admin', 'delete_module', ['post_id' => $page, 'path' => '0.0.0.1', 'expected_content_hash' => $h], 'covered by the locked module');
    err_call('admin', 'move_module', ['post_id' => $page, 'path' => '0.0.0.1', 'index' => 0, 'expected_content_hash' => $h], 'covered by the locked module');
    // Moving something from outside into the locked column.
    $outside = ok_call('admin', 'insert_module', ['post_id' => $page, 'parent_path' => '0.0', 'node' => ['module' => 'divi/column', 'children' => [['module' => 'divi/text']]], 'expected_content_hash' => $h])->data;
    eq('0.0.1', $outside['path']);
    err_call('admin', 'move_module', ['post_id' => $page, 'path' => '0.0.1.0', 'to_parent_path' => '0.0.0', 'expected_content_hash' => $outside['content_hash']], 'so it was not given the moved module');
    err_call('admin', 'duplicate_module', ['post_id' => $page, 'path' => '0.0.0.1', 'expected_content_hash' => $outside['content_hash']], 'so it was not duplicated');
    $in = ok_call('admin', 'insert_module', ['post_id' => $page, 'parent_path' => '0.0.0', 'node' => ['module' => 'divi/text'], 'force' => true, 'expected_content_hash' => $outside['content_hash']])->data;
    eq('0.0.0.2', $in['path']);
    $out = ok_call('admin', 'move_module', ['post_id' => $page, 'path' => '0.0.0.2', 'to_parent_path' => '0.0.1', 'force' => true, 'expected_content_hash' => $in['content_hash']])->data;
    eq('0.0.1.1', $out['path']);
    $gone = ok_call('admin', 'delete_module', ['post_id' => $page, 'path' => '0.0.0', 'force' => true, 'expected_content_hash' => $out['content_hash']])->data;
    eq('divi/column', $gone['deleted_module']['module']);
    eq(0, substr_count(content_of($page), IT_LOCK_ON));

    // After unlock_module no force is needed.
    $page2 = it_lock_page();
    $l = ok_call('admin', 'lock_module', ['post_id' => $page2, 'path' => '0.0.0.0', 'expected_content_hash' => content_hash_of($page2)])->data;
    $u = ok_call('admin', 'unlock_module', ['post_id' => $page2, 'path' => '0.0.0.0', 'expected_content_hash' => $l['content_hash']])->data;
    eq(true, ok_call('admin', 'update_module', ['post_id' => $page2, 'path' => '0.0.0.0', 'attrs' => $newText, 'expected_content_hash' => $u['content_hash']])->data['saved']);

    // The tool list shows the new switch.
    foreach (rpc('admin', 'tools/list')->json['result']['tools'] as $tool) {
        if (in_array($tool['name'], ['update_module', 'insert_module', 'move_module', 'delete_module'], true)) {
            ok(isset($tool['inputSchema']['properties']['force']), $tool['name'] . ' documents force');
            not_in_list('force', $tool['inputSchema']['required'] ?? [], 'force stays optional');
        }
    }
});

scenario('lock.duplicate_module', function () {
    $v = '"builderVersion":"5.18.2"';
    $row = '<!-- wp:divi/row {' . $v . '} --><!-- wp:divi/column {' . $v . '} -->'
        . '<!-- wp:divi/button {' . $v . ',"module":{"decoration":{"interactionTrigger":"trig000001","interactions":{"desktop":{"value":{"interactions":[{"id":"i1","trigger":"click","effect":"toggleVisibility","target":{"targetClass":"et-interaction-target-inrow00001","label":"Text"},"triggerClass":"et-interaction-trigger-trig000001"}]}}}}}} /-->'
        . '<!-- wp:divi/text {' . $v . ',"module":{"decoration":{"interactionTarget":"inrow00001"}},"content":{"innerContent":{"desktop":{"value":"Target"}}}} /-->'
        . '<!-- /wp:divi/column --><!-- /wp:divi/row -->';
    $page = make_post(['content' => '<!-- wp:divi/placeholder --><!-- wp:divi/section {' . $v . '} -->' . $row . '<!-- /wp:divi/section --><!-- /wp:divi/placeholder -->', 'title' => 'Duplicate page']);
    $before = content_of($page);

    err_call('admin', 'duplicate_module', ['post_id' => $page, 'path' => '0.0'], 'expected_hash');
    err_call('admin', 'duplicate_module', ['post_id' => $page, 'path' => '0.7', 'expected_content_hash' => content_hash_of($page)], 'No node at path');
    err_call('contributor', 'duplicate_module', ['post_id' => $page, 'path' => '0.0', 'expected_content_hash' => content_hash_of($page)], 'may not edit');
    eq($before, content_of($page));

    // A plain module: the copy sits right after the original and is identical.
    $text = ok_call('admin', 'duplicate_module', ['post_id' => $page, 'path' => '0.0.0.0', 'expected_content_hash' => content_hash_of($page)])->data;
    eq(true, $text['saved']);
    eq('0.0.0.0', $text['source_path']);
    eq('0.0.0.1', $text['path']);
    eq('divi/button', $text['module']);
    eq(0, $text['new_interaction_targets']);
    assert_restore_point($page, $before, $text);
    $map = outline_map(get_page_data('admin', $page)['outline']);
    eq(['divi/button', 'divi/button', 'divi/text'], [$map['0.0.0.0']['module'], $map['0.0.0.1']['module'], $map['0.0.0.2']['module']]);
    eq($map['0.0.0.0']['hash'], $map['0.0.0.1']['hash'], 'the copy is byte-identical');
    eq($text['hash'], $map['0.0.0.1']['hash']);

    // A row with a target inside: the copy gets its own target and its button follows it.
    $rowCopy = ok_call('admin', 'duplicate_module', ['post_id' => $page, 'path' => '0.0', 'expected_content_hash' => $text['content_hash']])->data;
    eq('0.1', $rowCopy['path']);
    eq(1, $rowCopy['new_interaction_targets']);
    $map = outline_map(get_page_data('admin', $page)['outline']);
    eq('divi/row', $map['0.1']['module']);
    $newTarget = $map['0.1.0.2']['attrs']['module']['decoration']['interactionTarget'];
    ok(preg_match('/^[a-z0-9]{10}$/', $newTarget) === 1 && $newTarget !== 'inrow00001', 'a new target id: ' . $newTarget);
    eq('inrow00001', $map['0.0.0.2']['attrs']['module']['decoration']['interactionTarget'], 'the original keeps its id');
    foreach (['0.1.0.0', '0.1.0.1'] as $path) {
        $interaction = $map[$path]['attrs']['module']['decoration']['interactions']['desktop']['value']['interactions'][0];
        eq('et-interaction-target-' . $newTarget, $interaction['target']['targetClass'], 'the copied button opens the copied target');
        eq('i1', $interaction['id']);
    }
    eq('et-interaction-target-inrow00001', $map['0.0.0.0']['attrs']['module']['decoration']['interactions']['desktop']['value']['interactions'][0]['target']['targetClass']);
    eq(1, substr_count(content_of($page), '"interactionTarget":"inrow00001"'), 'no two modules share a target');

    // A top-level section.
    $section = ok_call('admin', 'duplicate_module', ['post_id' => $page, 'path' => '0', 'expected_content_hash' => $rowCopy['content_hash']])->data;
    eq('1', $section['path']);
    eq(2, count(get_page_data('admin', $page, ['max_depth' => 1])['outline']));
    eq(true, get_page_data('admin', $page)['wrapped'], 'still wrapped in divi/placeholder');

    // A locked module is copied locked; inside a locked parent the copy needs force.
    $lockPage = it_lock_page();
    $l = ok_call('admin', 'lock_module', ['post_id' => $lockPage, 'path' => '0.0.0.0', 'expected_content_hash' => content_hash_of($lockPage)])->data;
    $copy = ok_call('admin', 'duplicate_module', ['post_id' => $lockPage, 'path' => '0.0.0.0', 'expected_content_hash' => $l['content_hash']])->data;
    eq(true, $copy['locked']);
    has($copy['note'], 'unlock_module');
    eq(2, substr_count(content_of($lockPage), IT_LOCK_ON));
    $parent = ok_call('admin', 'lock_module', ['post_id' => $lockPage, 'path' => '0.0', 'expected_content_hash' => $copy['content_hash']])->data;
    err_call('admin', 'duplicate_module', ['post_id' => $lockPage, 'path' => '0.0.0.2', 'expected_content_hash' => $parent['content_hash']], 'covered by the locked module at "0.0"');
    $forced = ok_call('admin', 'duplicate_module', ['post_id' => $lockPage, 'path' => '0.0.0.2', 'force' => true, 'expected_content_hash' => $parent['content_hash']])->data;
    eq('0.0.0.3', $forced['path']);
    // The locked row itself can be copied: that does not change it.
    $rowDup = ok_call('admin', 'duplicate_module', ['post_id' => $lockPage, 'path' => '0.0', 'expected_content_hash' => $forced['content_hash']])->data;
    eq('0.1', $rowDup['path']);

    // A copied contact form field gets its own field id, like the Visual Builder's "_2".
    $field = static function (string $id) use ($v): string {
        return '<!-- wp:divi/contact-field {' . $v . ',"fieldItem":{"advanced":{"id":{"desktop":{"value":"' . $id . '"}}}}} /-->';
    };
    $form = make_post(['content' => '<!-- wp:divi/placeholder --><!-- wp:divi/section {' . $v . '} --><!-- wp:divi/row {' . $v . '} --><!-- wp:divi/column {' . $v . '} --><!-- wp:divi/contact-form {' . $v . '} -->'
        . $field('Name') . $field('Name_2') . '<!-- /wp:divi/contact-form --><!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section --><!-- /wp:divi/placeholder -->', 'title' => 'Form page']);
    // The contact form modules are registered only while this option is on (mu-plugins/fake-contact-form.php).
    update_option('it_fake_contact_form', 'on');
    flush_plugin_caches();
    try {
        $fieldCopy = ok_call('admin', 'duplicate_module', ['post_id' => $form, 'path' => '0.0.0.0.0', 'expected_content_hash' => content_hash_of($form)])->data;
        eq('0.0.0.0.1', $fieldCopy['path']);
        $ids = [];
        foreach (outline_map(get_page_data('admin', $form)['outline']) as $node) {
            if ($node['module'] === 'divi/contact-field') {
                $ids[] = $node['attrs']['fieldItem']['advanced']['id']['desktop']['value'];
            }
        }
        eq(['Name', 'Name_3', 'Name_2'], $ids, 'the copy takes the first free id');
    } finally {
        delete_option('it_fake_contact_form');
        flush_plugin_caches();
    }
});
