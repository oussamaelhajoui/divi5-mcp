<?php
// Attributes a plugin stores on Divi's own blocks (an "extension group" on sections, rows, columns and native
// modules), and unknown attributes in general: every write tool keeps them byte for byte, and they are never an
// error. Helpers: 80-third-party-modules.php.

const IT_TP_ROW_EXTRA = '"acmeGlow":{"innerContent":{"desktop":{"value":"soft"}}},"acmeUnknown":{"z":1,"a":[1,2,{"k":"v"}]}';
const IT_TP_TEXT_EXTRA = '"acmeGlow":{"innerContent":{"desktop":{"value":"hard"}}}';
const IT_TP_SECTION_EXTRA = '"zzPlugin":{"b":2,"a":1}';
const IT_TP_BOX = '<!-- wp:other/box {"text":"plain"} --><div class="other-box-inner">Box text</div><!-- /wp:other/box -->';

/** section 0 > row 0.0 > column 0.0.0 > text 0.0.0.0, other/box 0.0.0.1, text 0.0.0.2; a second row 0.1 with one text. */
function it_tp_native_page(): int
{
    $v = '"builderVersion":"5.18.2"';
    $text = static function (string $html, string $extra = '') use ($v): string {
        return '<!-- wp:divi/text {' . $v . ($extra === '' ? '' : ',' . $extra) . ',"content":{"innerContent":{"desktop":{"value":' . str_replace(['<', '>'], [IT_LT, IT_GT], json_encode($html)) . '}}}} /-->';
    };
    $content = '<!-- wp:divi/placeholder -->'
        . '<!-- wp:divi/section {' . IT_TP_SECTION_EXTRA . ',' . $v . '} -->'
        . '<!-- wp:divi/row {' . $v . ',' . IT_TP_ROW_EXTRA . '} --><!-- wp:divi/column {' . $v . '} -->'
        . $text('<p>First</p>', IT_TP_TEXT_EXTRA) . IT_TP_BOX . $text('<p>Second</p>')
        . '<!-- /wp:divi/column --><!-- /wp:divi/row -->'
        . '<!-- wp:divi/row {' . $v . '} --><!-- wp:divi/column {' . $v . '} -->' . $text('<p>Third</p>') . '<!-- /wp:divi/column --><!-- /wp:divi/row -->'
        . '<!-- /wp:divi/section --><!-- /wp:divi/placeholder -->';
    return make_post(['content' => $content, 'title' => 'Native attributes']);
}

/** Every plugin attribute and the foreign block are still there, byte for byte. */
function it_tp_native_intact(int $id, string $step, int $rows = 1): void
{
    $content = content_of($id);
    eq($rows, substr_count($content, IT_TP_ROW_EXTRA), $step . ': attributes on the row');
    ok(substr_count($content, IT_TP_TEXT_EXTRA) >= 1, $step . ': attribute on the native module');
    eq(1, substr_count($content, IT_TP_SECTION_EXTRA), $step . ': attribute on the section');
    ok(substr_count($content, IT_TP_BOX) >= 1, $step . ': the block of another plugin');
}

scenario('third_party.plugin_attributes_on_native_blocks_survive_every_write', function () {
    it_tp_with([], function () {
        // The catalog learns attribute keys from stored pages: read it before the page with the unknown key exists.
        ok_call('admin', 'validate_layout', ['layout' => it_tp_layout([it_tp_gallery()])]);
        $id = it_tp_native_page();

        $page = get_page_data('admin', $id);
        $map = outline_map($page['outline']);
        eq('soft', $map['0.0']['attrs']['acmeGlow']['innerContent']['desktop']['value'], 'get_page shows the attribute');
        eq(['z' => 1, 'a' => [1, 2, ['k' => 'v']]], $map['0.0']['attrs']['acmeUnknown']);

        // update_module (merge) on the row itself, on the module carrying one, and next to them.
        $out = ok_call('admin', 'update_module', ['post_id' => $id, 'path' => '0.0', 'attrs' => ['module' => ['meta' => ['adminLabel' => ['desktop' => ['value' => 'Row A']]]]], 'expected_content_hash' => $page['content_hash']]);
        eq([], $out->data['errors'] ?? [], 'no validation error');
        lacks(implode(' ', $out->data['warnings']), 'unknown attribute key acmeGlow', 'an attribute its plugin declared is a known key');
        lacks(implode(' ', $out->data['warnings']), 'keys acmeGlow');
        has(implode(' ', $out->data['warnings']), 'unknown attribute key acmeUnknown', 'an undeclared one is a note, never an error');
        has(content_of($id), '<!-- wp:divi/row {"builderVersion":"5.18.2",' . IT_TP_ROW_EXTRA . ',"module":{"meta":{"adminLabel":{"desktop":{"value":"Row A"}}}}} -->', 'only the patched key was added, after the existing ones');
        it_tp_native_intact($id, 'update_module on the row');

        $out = ok_call('admin', 'update_module', ['post_id' => $id, 'path' => '0.0.0.0', 'attrs' => ['content' => it_tp_value('<p>First, changed</p>')], 'expected_content_hash' => $out->data['content_hash']]);
        has(content_of($id), 'First, changed');
        it_tp_native_intact($id, 'update_module on the module');

        // The plugin's own attribute can be set like any other.
        $out = ok_call('admin', 'update_module', ['post_id' => $id, 'path' => '0.1', 'attrs' => ['acmeGlow' => it_tp_value('hard')], 'expected_content_hash' => $out->data['content_hash']]);
        has(content_of($id), '<!-- wp:divi/row {"builderVersion":"5.18.2","acmeGlow":{"innerContent":{"desktop":{"value":"hard"}}}} -->');
        lacks(implode(' ', $out->data['warnings']), 'unknown attribute key acmeGlow');
        it_tp_native_intact($id, 'setting the attribute elsewhere');

        $out = ok_call('admin', 'insert_module', ['post_id' => $id, 'parent_path' => '0.0.0', 'index' => 0, 'node' => it_tp_gallery(), 'expected_content_hash' => $out->data['content_hash']]);
        it_tp_native_intact($id, 'insert_module');

        $out = ok_call('admin', 'move_module', ['post_id' => $id, 'path' => '0.0.0.1', 'to_parent_path' => '0.1.0', 'index' => 0, 'expected_content_hash' => $out->data['content_hash']]);
        it_tp_native_intact($id, 'move_module of the module that carries one');
        has(content_of($id), 'First, changed');

        $out = ok_call('admin', 'move_module', ['post_id' => $id, 'path' => '0.0', 'to_parent_path' => '0', 'index' => -1, 'expected_content_hash' => $out->data['content_hash']]);
        it_tp_native_intact($id, 'move_module of the row');

        $out = ok_call('admin', 'duplicate_module', ['post_id' => $id, 'path' => '0.1', 'expected_content_hash' => $out->data['content_hash']]);
        it_tp_native_intact($id, 'duplicate_module', 2);
        eq(2, substr_count(content_of($id), IT_TP_BOX), 'the copy carries the block of the other plugin too');

        $out = ok_call('admin', 'lock_module', ['post_id' => $id, 'path' => '0.1', 'expected_content_hash' => $out->data['content_hash']]);
        it_tp_native_intact($id, 'lock_module', 2);
        $out = ok_call('admin', 'unlock_module', ['post_id' => $id, 'path' => '0.1', 'expected_content_hash' => $out->data['content_hash']]);
        it_tp_native_intact($id, 'unlock_module', 2);

        $out = ok_call('admin', 'delete_module', ['post_id' => $id, 'path' => '0.2', 'expected_content_hash' => $out->data['content_hash']]);
        it_tp_native_intact($id, 'delete_module of the copy');

        // The block of the other plugin is not a Divi module: it is carried along, never edited.
        $map = outline_map(get_page_data('admin', $id)['outline']);
        $boxPath = null;
        foreach ($map as $path => $node) {
            if ($node['module'] === 'other/box') {
                $boxPath = $path;
            }
        }
        ok($boxPath !== null, 'the outline shows the other block');
        err_call('admin', 'update_module', ['post_id' => $id, 'path' => $boxPath, 'attrs' => ['text' => 'changed'], 'expected_content_hash' => $out->data['content_hash']], 'is not one');
        err_call('admin', 'lock_module', ['post_id' => $id, 'path' => $boxPath, 'expected_content_hash' => $out->data['content_hash']], 'Only Divi modules can be locked');

        // A null in a merge is the only thing that removes an attribute.
        $rowPath = null;
        foreach ($map as $path => $node) {
            if ($node['module'] === 'divi/row' && isset($node['attrs']['acmeUnknown'])) {
                $rowPath = $path;
            }
        }
        $out = ok_call('admin', 'update_module', ['post_id' => $id, 'path' => $rowPath, 'attrs' => ['acmeUnknown' => null], 'expected_content_hash' => $out->data['content_hash']]);
        lacks(content_of($id), 'acmeUnknown');
        has(content_of($id), '"acmeGlow":{"innerContent":{"desktop":{"value":"soft"}}}');

    });
});

scenario('third_party.unknown_attributes_survive_without_the_plugin_too', function () {
    // The set is off: the attributes belong to a plugin this site no longer runs. Nothing may be lost or refused.
    delete_option('it_fake_third_party');
    flush_plugin_caches();
    ok_call('admin', 'validate_layout', ['layout' => layout_of()]);
    $id = it_tp_native_page();
    $out = ok_call('admin', 'update_module', ['post_id' => $id, 'path' => '0.0.0.2', 'attrs' => ['content' => it_tp_value('<p>Second, changed</p>')], 'expected_content_hash' => content_hash_of($id)]);
    it_tp_native_intact($id, 'update_module');
    $out = ok_call('admin', 'move_module', ['post_id' => $id, 'path' => '0.0', 'to_parent_path' => '0', 'index' => -1, 'expected_content_hash' => $out->data['content_hash']]);
    it_tp_native_intact($id, 'move_module');
    $out = ok_call('admin', 'duplicate_module', ['post_id' => $id, 'path' => '0.1', 'expected_content_hash' => $out->data['content_hash']]);
    it_tp_native_intact($id, 'duplicate_module', 2);
    $v = ok_call('admin', 'update_module', ['post_id' => $id, 'path' => '0.1', 'attrs' => ['module' => ['meta' => ['adminLabel' => ['desktop' => ['value' => 'R']]]]], 'expected_content_hash' => $out->data['content_hash']])->data;
    eq([], $v['errors']);
    it_tp_native_intact($id, 'update_module on the row', 2);
});
