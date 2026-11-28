<?php
// The interactions that open a canvas: set, read and remove them, and check the stored shape against what Divi 5.18
// reads (OffCanvasHooks::extract_interaction_target_ids_from_content and canvas_block_content_contains_target).

/** A page: section > row > column > button + text. */
function it_cint_page(array $o = []): int
{
    $v = '"builderVersion":"5.18.2"';
    $content = '<!-- wp:divi/placeholder --><!-- wp:divi/section {' . $v . '} --><!-- wp:divi/row {' . $v . '} --><!-- wp:divi/column {' . $v . '} -->'
        . '<!-- wp:divi/button {' . $v . ',"button":{"innerContent":{"desktop":{"value":{"text":"Open"}}}}} /-->'
        . '<!-- wp:divi/text {' . $v . ',"content":{"innerContent":{"desktop":{"value":"Hover me"}}}} /-->'
        . ($o['extra'] ?? '')
        . '<!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section --><!-- /wp:divi/placeholder -->';
    return make_post(['content' => $content, 'title' => $o['title'] ?? 'Trigger page', 'status' => $o['status'] ?? 'draft']);
}

/** The target ids Divi extracts from page content: the logic of OffCanvasHooks::_extract_target_ids_from_blocks. */
function it_cint_divi_target_ids(array $blocks): array
{
    $ids = [];
    foreach ($blocks as $block) {
        $list = $block['attrs']['module']['decoration']['interactions']['desktop']['value']['interactions'] ?? [];
        foreach (is_array($list) ? $list : [] as $interaction) {
            $class = $interaction['target']['targetClass'] ?? '';
            if ($class && preg_match('/et-interaction-target-([a-zA-Z0-9-]+)/', $class, $m)) {
                $ids[] = $m[1];
            }
        }
        if (!empty($block['innerBlocks'])) {
            $ids = array_merge($ids, it_cint_divi_target_ids($block['innerBlocks']));
        }
    }
    return $ids;
}

/** OffCanvasHooks::canvas_block_content_contains_target. */
function it_cint_divi_contains_target(string $content, string $targetId): bool
{
    return strpos($content, $targetId) !== false && strpos($content, 'interactionTarget') !== false
        && preg_match('/"interactionTarget"\s*:\s*"' . preg_quote($targetId, '/') . '"/', $content) === 1;
}

function it_cint_canvas(int $page, string $name = 'Popup'): array
{
    return ok_call('admin', 'create_canvas', ['name' => $name, 'layout' => layout_of(['<p>Inside</p>']), 'post_id' => $page])->data;
}

scenario('canvas.interaction_opens_a_local_canvas', function () {
    it_canvas_reset();
    $page = it_cint_page();
    $canvas = it_cint_canvas($page);
    $cid = $canvas['canvas_post_id'];
    $pageBefore = content_of($page);
    $canvasBefore = content_of($cid);
    $hash = content_hash_of($page);
    $base = ['canvas_post_id' => $cid, 'trigger_path' => '0.0.0.0'];

    err_call('admin', 'set_canvas_interaction', $base, 'expected_content_hash');
    err_call('admin', 'set_canvas_interaction', $base + ['expected_content_hash' => 'stale00000'], 'changed since');
    err_call('admin', 'set_canvas_interaction', $base + ['expected_content_hash' => $hash, 'trigger' => 'doubleClick'], 'Unknown trigger');
    err_call('admin', 'set_canvas_interaction', $base + ['expected_content_hash' => $hash, 'effect' => 'addPreset'], 'Unknown effect');
    err_call('admin', 'set_canvas_interaction', $base + ['expected_content_hash' => $hash, 'time_delay' => 'soon'], 'time_delay');
    err_call('admin', 'set_canvas_interaction', $base + ['expected_content_hash' => $hash, 'trigger' => 'load', 'hidden_on_load' => true], 'cannot be combined');
    err_call('admin', 'set_canvas_interaction', ['trigger_path' => '0.9'] + $base + ['expected_content_hash' => $hash], 'No node at path');
    err_call('admin', 'set_canvas_interaction', $base + ['expected_content_hash' => $hash, 'target_path' => '5'], 'No node at path');
    err_call('admin', 'set_canvas_interaction', ['canvas_post_id' => $cid, 'expected_content_hash' => $hash], '"trigger_path" is required');
    $elsewhere = it_cint_page(['title' => 'Elsewhere']);
    err_call('admin', 'set_canvas_interaction', $base + ['post_id' => $elsewhere, 'expected_content_hash' => content_hash_of($elsewhere)], 'local canvas of post ' . $page);
    err_call('author', 'set_canvas_interaction', $base + ['expected_content_hash' => $hash], 'may not edit');
    eq($pageBefore, content_of($page), 'refused calls left the page alone');
    eq($canvasBefore, content_of($cid), 'and the canvas');

    $set = ok_call('admin', 'set_canvas_interaction', $base + ['expected_content_hash' => $hash])->data;
    eq(true, $set['saved']);
    eq($page, $set['post_id']);
    eq('0.0.0.0', $set['path']);
    eq('0', $set['target_path']);
    eq([['trigger' => 'load', 'effect' => 'removeVisibility'], ['trigger' => 'click', 'effect' => 'toggleVisibility']], array_map(static function ($i) {
        return ['trigger' => $i['trigger'], 'effect' => $i['effect']];
    }, $set['interactions']), 'starts hidden, toggles on click');
    eq(true, $set['canvas']['changed'], 'the canvas section became a target');
    ok(preg_match('/^[a-z0-9]{10}$/', $set['target_id']) === 1, 'target id');
    eq(content_hash_of($page), $set['content_hash']);
    eq(content_hash_of($cid), $set['canvas']['content_hash']);
    assert_restore_point($page, $pageBefore, $set);
    ok($set['canvas']['restore_revision_id'] > 0, 'the canvas kept a restore point too');
    $db = it_wpdb();
    eq(md5($canvasBefore), md5((string) $db->get_var($db->prepare("SELECT post_content FROM {$db->posts} WHERE ID = %d", (int) $set['canvas']['restore_revision_id']))), 'canvas restore point holds the bytes from before');

    // The stored shape is the one Divi's own code reads.
    $stored = content_of($page);
    eq([$set['target_id'], $set['target_id']], it_cint_divi_target_ids(parse_blocks($stored)), 'Divi extracts the target id from both interactions of the page');
    eq(true, it_cint_divi_contains_target(content_of($cid), $set['target_id']), 'and finds that target in the canvas content');
    eq(false, it_cint_divi_contains_target($stored, $set['target_id']), 'the target is not on the main canvas, so Divi appends the canvas');
    $button = outline_map(get_page_data('admin', $page)['outline'])['0.0.0.0']['attrs'];
    $list = $button['module']['decoration']['interactions']['desktop']['value']['interactions'];
    eq(2, count($list));
    $triggerId = $button['module']['decoration']['interactionTrigger'];
    ok(preg_match('/^[a-z0-9]{10}$/', $triggerId) === 1, 'the module is marked as a trigger');
    foreach ($list as $item) {
        eq('et-interaction-trigger-' . $triggerId, $item['triggerClass']);
        eq('et-interaction-target-' . $set['target_id'], $item['target']['targetClass']);
        eq('Popup', $item['target']['label']);
        eq('on', $item['enableInteraction']);
        ok(preg_match('/^[a-z0-9]{10}$/', $item['id']) === 1, 'interaction id');
    }
    eq('Open', $button['button']['innerContent']['desktop']['value']['text'], 'the rest of the module is kept');

    // Asking again changes nothing.
    $again = ok_call('admin', 'set_canvas_interaction', $base + ['expected_content_hash' => $set['content_hash']])->data;
    eq(false, $again['saved']);
    has($again['message'], 'already');
    eq($stored, content_of($page));

    // A second opener on another module reuses the target; no hidden-on-load this time.
    $second = ok_call('admin', 'set_canvas_interaction', ['canvas_post_id' => $cid, 'trigger_path' => '0.0.0.1', 'trigger' => 'mouseEnter', 'effect' => 'addVisibility', 'hidden_on_load' => false, 'time_delay' => '300ms', 'expected_content_hash' => $set['content_hash']])->data;
    eq(1, count($second['interactions']));
    eq(false, $second['canvas']['changed'], 'the target already had its id');
    eq($set['target_id'], $second['target_id']);
    has(content_of($page), '"timeDelay":"300ms"');

    $read = ok_call('admin', 'get_canvas', ['canvas_post_id' => $cid])->data;
    eq([['path' => '0', 'target_id' => $set['target_id'], 'module' => 'divi/section']], $read['targets']);
    eq(3, count($read['opened_by']));
    eq(['0.0.0.0', '0.0.0.0', '0.0.0.1'], array_column($read['opened_by'], 'path'));
    eq([$page], array_values(array_unique(array_column($read['opened_by'], 'post_id'))));
    eq(false, $read['opened_by'][0]['inside_canvas']);
    eq('mouseEnter', $read['opened_by'][2]['trigger']);
    eq('300ms', $read['opened_by'][2]['time_delay']);

    // Remove one interaction by id, then the rest of that module.
    $pageHash = content_hash_of($page);
    $clickId = $set['interactions'][1]['interaction_id'];
    err_call('admin', 'remove_canvas_interaction', ['canvas_post_id' => $cid, 'path' => '0.0.0.0', 'interaction_id' => $clickId], 'expected_content_hash');
    err_call('admin', 'remove_canvas_interaction', ['canvas_post_id' => $cid, 'path' => '0.0.0.0', 'interaction_id' => 'nope', 'expected_content_hash' => $pageHash], 'has no interaction "nope"');
    err_call('admin', 'remove_canvas_interaction', ['canvas_post_id' => $cid, 'path' => '0.0', 'expected_content_hash' => $pageHash], 'has no interaction');
    $one = ok_call('admin', 'remove_canvas_interaction', ['canvas_post_id' => $cid, 'path' => '0.0.0.0', 'interaction_id' => $clickId, 'expected_content_hash' => $pageHash])->data;
    eq([$clickId], $one['removed_interactions']);
    $left = outline_map(get_page_data('admin', $page)['outline'])['0.0.0.0']['attrs']['module']['decoration'];
    eq(1, count($left['interactions']['desktop']['value']['interactions']));
    eq($triggerId, $left['interactionTrigger'], 'still a trigger');
    $rest = ok_call('admin', 'remove_canvas_interaction', ['canvas_post_id' => $cid, 'path' => '0.0.0.0', 'expected_content_hash' => $one['content_hash']])->data;
    eq(1, count($rest['removed_interactions']));
    $attrs = outline_map(get_page_data('admin', $page)['outline'])['0.0.0.0']['attrs'];
    ok(!isset($attrs['module']['decoration']['interactions']) && !isset($attrs['module']['decoration']['interactionTrigger']), 'the last interaction took the attribute and the trigger mark with it');
    eq('Open', $attrs['button']['innerContent']['desktop']['value']['text']);
    eq(1, count(ok_call('admin', 'get_canvas', ['canvas_post_id' => $cid])->data['opened_by']), 'only the text module still opens it');

    // Trashing a canvas names what still points at it.
    $trashed = ok_call('admin', 'trash_canvas', ['canvas_post_id' => $cid])->data;
    has(implode(' ', $trashed['warnings']), '1 interaction(s)');
    eq('0.0.0.1', $trashed['left_pointing_at_it']['interactions'][0]['path']);
});

scenario('canvas.interaction_global_draft_locked_and_portal', function () {
    it_canvas_reset();
    $portalCanvas = '11111111-2222-4333-8444-555555555555';
    $page = it_cint_page(['extra' => '<!-- wp:divi/canvas-portal {"builderVersion":"5.18.2","canvas":{"advanced":{"canvasId":{"desktop":{"value":"' . $portalCanvas . '"}}}}} /-->']);
    $global = it_canvas_post(['title' => 'Global menu', 'canvas_id' => $portalCanvas]);

    // A global canvas has no page of its own.
    err_call('admin', 'set_canvas_interaction', ['canvas_post_id' => $global, 'trigger_path' => '0.0.0.0', 'expected_content_hash' => content_hash_of($page)], '"post_id" is required');
    // The canvas must get a target id: only an administrator may change a global canvas.
    err_call('editor', 'set_canvas_interaction', ['canvas_post_id' => $global, 'post_id' => $page, 'trigger_path' => '0.0.0.0', 'expected_content_hash' => content_hash_of($page)], 'manage_options');
    $set = ok_call('admin', 'set_canvas_interaction', ['canvas_post_id' => $global, 'post_id' => $page, 'trigger_path' => '0.0.0.0', 'expected_content_hash' => content_hash_of($page)])->data;
    eq(2, count($set['interactions']));
    // Once the target exists, an editor can wire another page to it: only that page is written.
    $second = it_cint_page(['title' => 'Second page']);
    $byEditor = ok_call('editor', 'set_canvas_interaction', ['canvas_post_id' => $global, 'post_id' => $second, 'trigger_path' => '0.0.0.1', 'hidden_on_load' => false, 'expected_content_hash' => content_hash_of($second)])->data;
    eq(false, $byEditor['canvas']['changed']);

    $read = ok_call('admin', 'get_canvas', ['canvas_post_id' => $global])->data;
    $posts = array_values(array_unique(array_column($read['opened_by'], 'post_id')));
    sort($posts);
    eq([$page, $second], $posts, 'a site scan finds both pages that open the global canvas');
    eq([['post_id' => $page, 'post_type' => 'page', 'title' => 'Trigger page', 'inside_canvas' => false, 'path' => '0.0.0.2']], $read['portals'], 'and the Canvas Portal module that shows it');

    // A draft canvas: the interaction is stored, with a warning that Divi will not print it.
    $draft = ok_call('admin', 'create_canvas', ['name' => 'Draft popup', 'layout' => layout_of(['<p>x</p>']), 'post_id' => $second, 'status' => 'draft'])->data;
    $onDraft = ok_call('admin', 'set_canvas_interaction', ['canvas_post_id' => $draft['canvas_post_id'], 'trigger_path' => '0.0.0.0', 'expected_content_hash' => content_hash_of($second)])->data;
    has(implode(' ', $onDraft['warnings']), 'only prints published canvases');

    // A locked trigger module is left alone unless forced.
    $third = it_cint_page(['title' => 'Locked page']);
    $canvas = it_cint_canvas($third, 'For locked');
    $locked = ok_call('admin', 'lock_module', ['post_id' => $third, 'path' => '0.0.0.0', 'expected_content_hash' => content_hash_of($third)])->data;
    $before = content_of($third);
    err_call('admin', 'set_canvas_interaction', ['canvas_post_id' => $canvas['canvas_post_id'], 'trigger_path' => '0.0.0.0', 'expected_content_hash' => $locked['content_hash']], 'is locked in Divi');
    eq($before, content_of($third));
    eq($canvas['content_hash'], content_hash_of($canvas['canvas_post_id']), 'the canvas was not touched either');
    $forced = ok_call('admin', 'set_canvas_interaction', ['canvas_post_id' => $canvas['canvas_post_id'], 'trigger_path' => '0.0.0.0', 'force' => true, 'expected_content_hash' => $locked['content_hash']])->data;
    eq(true, $forced['saved']);
    err_call('admin', 'remove_canvas_interaction', ['canvas_post_id' => $canvas['canvas_post_id'], 'path' => '0.0.0.0', 'expected_content_hash' => $forced['content_hash']], 'is locked in Divi');
    $removed = ok_call('admin', 'remove_canvas_interaction', ['canvas_post_id' => $canvas['canvas_post_id'], 'path' => '0.0.0.0', 'force' => true, 'expected_content_hash' => $forced['content_hash']])->data;
    eq(2, count($removed['removed_interactions']));
    has(content_of($third), '"locked":{"desktop":{"value":"on"}}', 'the lock itself is kept');
});
