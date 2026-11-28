<?php
// Moving a design between two sites (TransferTools): export on "site A", chunks, upload and import on "site B".
// Both are this one test site: after the export the design is changed or wiped, so the import meets a site that
// differs. Fixtures: the fake Divi global data, Theme Builder and component mu-plugins; nothing runs against a real Divi.

use Divi5Mcp\Transfer\Bundle;

function it69_reset(): void
{
    it_vars_reset();
    tb_reset();
    $db = it_wpdb();
    foreach ($db->get_col("SELECT ID FROM {$db->posts} WHERE post_type = 'et_pb_layout' AND post_title LIKE 'IT69%'") as $id) {
        wp_delete_post((int) $id, true);
    }
    $db->query("DELETE FROM {$db->options} WHERE option_name LIKE 'divi5\\_mcp\\_tmp\\_bundle\\_%'");
    wp_cache_flush();
}

/** Runs a scenario body with the transfer group on and the library taxonomies registered. */
function it69_with(callable $body): void
{
    it69_reset();
    it67_on();
    $before = it24_enable(['transfer']);
    try {
        $body();
    } finally {
        it24_restore($before);
        it67_off();
        it69_reset();
    }
}

/** module + attrs + children of a stored layout, without paths and hashes. */
function it69_shape(int $postId): string
{
    wp_cache_flush();
    $strip = function (array $nodes) use (&$strip): array {
        $out = [];
        foreach ($nodes as $node) {
            $out[] = ['module' => $node['module'], 'attrs' => $node['attrs'] ?? [], 'children' => $strip($node['children'] ?? [])];
        }
        return $out;
    };
    return (string) json_encode($strip(get_page_data('admin', $postId)['outline']));
}

function it69_library_id(string $title): int
{
    $db = it_wpdb();
    return (int) $db->get_var($db->prepare("SELECT ID FROM {$db->posts} WHERE post_type = 'et_pb_layout' AND post_title = %s AND post_status = 'publish' ORDER BY ID DESC LIMIT 1", $title));
}

/**
 * The design of "site A": two colours and two variables, a group and an element preset that point at them, a design
 * system, a component, a library section that uses the component and one with an image and an e-mail address, and a
 * Theme Builder with a default template and a template for one page.
 *
 * @return array<string, mixed> ids to compare against later
 */
function it69_design(): array
{
    $saved = ok_call('admin', 'save_variables', [
        'colors' => [['label' => 'IT69 Brand', 'color' => '#112233'], ['label' => 'IT69 Accent', 'color' => '#445566']],
        'numbers' => [['label' => 'IT69 Space', 'value' => '4rem']],
        'images' => [['label' => 'IT69 Logo', 'value' => 'http://localhost:8089/wp-content/uploads/it69/logo.png']],
        'expected_state_hash' => it_vars_hash(),
    ])->data;
    eq(true, $saved['verified'], it_show($saved));
    $ids = [];
    foreach ($saved['items'] as $item) {
        $ids[$item['label']] = $item['id'];
    }
    $token = '$variable({"type":"color","value":{"name":"' . $ids['IT69 Brand'] . '","settings":{}}})$';

    $group = ok_call('admin', 'save_preset', [
        'kind' => 'group', 'module_or_group' => 'divi/font', 'name' => 'IT69 Heading font', 'group_id' => 'title.decoration.font', 'module_name' => 'divi/heading',
        'attrs' => ['title' => ['decoration' => ['font' => ['font' => ['desktop' => ['value' => ['size' => '40px', 'color' => $token]]]]]]],
        'expected_state_hash' => ok_call('admin', 'list_presets')->data['state_hash'],
    ])->data;
    eq(true, $group['verified'], it_show($group));
    $element = ok_call('admin', 'save_preset', [
        'kind' => 'element', 'module_or_group' => 'divi/heading', 'name' => 'IT69 Section title', 'make_default' => true,
        'attrs' => ['title' => ['decoration' => ['font' => ['font' => ['desktop' => ['value' => ['headingLevel' => 'h2']]]]]]],
        'group_presets' => ['title.decoration.font' => $group['items'][0]['id']],
        'expected_state_hash' => $group['state_hash'],
    ])->data;
    eq(true, $element['verified'], it_show($element));

    ok_call('admin', 'set_design_system', ['colors' => ['primary' => '#112233', 'accent' => '#445566'], 'fonts' => ['heading' => 'Rubik', 'body' => 'Lato'], 'radius' => '8px']);

    $component = it67_component('IT69 Component', it67_template('IT69 fixed'));
    $v = '"builderVersion":"5.18.2"';
    $withImage = '<!-- wp:divi/placeholder --><!-- wp:divi/section {' . $v . ',"module":{"decoration":{"background":{"desktop":{"value":{"color":' . json_encode($token) . '}}}}}} --><!-- wp:divi/row {' . $v . '} --><!-- wp:divi/column {' . $v . '} -->'
        . '<!-- wp:divi/text {' . $v . ',"content":{"innerContent":{"desktop":{"value":"Mail it69owner@example.org"}}}} /-->'
        . '<!-- wp:divi/image {' . $v . ',"image":{"innerContent":{"desktop":{"value":{"src":"http://localhost:8089/wp-content/uploads/it69/hero.png","alt":"Hero"}}}}} /-->'
        . '<!-- wp:divi/heading {' . $v . ',"modulePreset":["' . $element['items'][0]['id'] . '"],"title":{"innerContent":{"desktop":{"value":"IT69 title"}}}} /-->'
        . '<!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section --><!-- /wp:divi/placeholder -->';
    $plain = it67_component('IT69 Plain section', $withImage, 'publish', false);
    $user = it67_component('IT69 Uses component', divi_content(['<p>IT69 before the instance</p>']), 'publish', false);
    it67_insert($user, $component, ['slots' => ['Body' => [it67_slot_text('<p>IT69 slot</p>')]]]);

    $site = tb_site();
    $page = make_post(['title' => 'IT69 page', 'status' => 'publish']);
    $pageTemplate = tb_page_template($page, 'IT69 PAGE HEADER');

    return ['variables' => $ids, 'group_preset' => $group['items'][0]['id'], 'element_preset' => $element['items'][0]['id'], 'component' => $component, 'plain' => $plain, 'user' => $user,
        'site' => $site, 'page' => $page, 'page_template' => (int) $pageTemplate['template_id'], 'token' => $token];
}

/** Fetches every chunk of an export and returns the bundle text. */
function it69_fetch(array $export): string
{
    $text = '';
    for ($i = 0; $i < $export['chunk_count']; $i++) {
        $chunk = ok_call('admin', 'get_design_bundle_chunk', ['bundle_id' => $export['bundle_id'], 'index' => $i, 'chunk_size' => $export['chunk_size']])->data;
        eq($i, $chunk['index']);
        eq(Bundle::chunkHash($chunk['chunk']), $chunk['chunk_sha256']);
        $text .= $chunk['chunk'];
    }
    return $text;
}

/** Uploads a bundle text in chunks and returns the answer to the last chunk. */
function it69_upload(string $text, int $size = 4000): array
{
    $count = Bundle::chunkCount($text, $size);
    $importId = null;
    $last = [];
    for ($i = 0; $i < $count; $i++) {
        $chunk = (string) Bundle::chunk($text, $size, $i);
        $last = ok_call('admin', 'upload_design_bundle_chunk', ['index' => $i, 'chunk_count' => $count, 'chunk' => $chunk, 'chunk_sha256' => Bundle::chunkHash($chunk)] + ($importId === null ? [] : ['import_id' => $importId]))->data;
        $importId = $last['import_id'];
    }
    return $last;
}

function it69_rows(array $items, string $part): array
{
    return array_values(array_filter($items, function ($row) use ($part) { return $row['part'] === $part; }));
}

scenario('transfer.off_by_default', function () {
    $names = tool_names('admin');
    foreach (['export_design_bundle', 'get_design_bundle_chunk', 'upload_design_bundle_chunk', 'import_design_bundle', 'import_design_bundle_replace'] as $tool) {
        not_in_list($tool, $names, 'the transfer group is off until an administrator switches it on');
    }
});

scenario('transfer.export_and_chunks', function () {
    it69_with(function () {
        $design = it69_design();
        $export = ok_call('admin', 'export_design_bundle', ['chunk_size' => 2000])->data;
        // Library items other scenarios left behind are exported too: only the count of this scenario's own is fixed.
        ok($export['parts']['library'] >= 3, it_show($export['parts']));
        eq(['variables' => 9, 'presets' => 2, 'theme_builder' => 2, 'design_system' => 3], array_diff_key($export['parts'], ['library' => 0]), it_show($export));
        eq(2000, $export['chunk_size']);
        ok($export['chunk_count'] > 3, 'a design of this size takes several chunks');
        has(implode(' ', $export['notes']), 'acf_field_groups');
        has(implode(' ', $export['notes']), '1 e-mail address');
        $refs = array_column($export['media'], 'url_on_this_site', 'reference');
        eq('http://localhost:8089/wp-content/uploads/it69/hero.png', $refs['{{site_url}}/wp-content/uploads/it69/hero.png']);
        ok(isset($refs['{{site_url}}/wp-content/uploads/it69/logo.png']));

        $text = it69_fetch($export);
        eq($export['bytes'], strlen($text));
        $bundle = Bundle::unpack($text);
        eq($export['sha256'], $bundle['sha256']);
        // Nothing that identifies the site, its people or its secrets.
        lacks($text, 'localhost');
        lacks($text, 'it69owner');
        lacks($text, (string) get_option('admin_email'));
        foreach (['user_login', 'user_pass', 'user_email', 'application_password', 'auth_key'] as $needle) {
            lacks($text, $needle);
        }
        has($text, '{{site_url}}/wp-content/uploads/it69/hero.png');
        has($text, '{{email}}');
        $parts = $bundle['payload']->parts;
        eq(['variables', 'presets', 'library', 'theme_builder', 'design_system'], array_keys(get_object_vars($parts)));
        eq(1, $parts->library->version);
        $own = array_values(array_filter($parts->library->data, function ($item) { return strpos($item->title, 'IT69') === 0; }));
        eq(['IT69 Component', 'IT69 Plain section', 'IT69 Uses component'], array_map(function ($item) { return $item->title; }, $own));
        eq(['global', 'non_global', 'non_global'], array_map(function ($item) { return $item->scope; }, $own));
        eq(true, $parts->theme_builder->data[0]->default, 'the default template comes first');
        eq('custom', $parts->theme_builder->data[0]->areas->header->mode);
        eq('global', $parts->theme_builder->data[1]->areas->footer->mode);
        eq(['singular:post_type:page:id:' . $design['page']], $parts->theme_builder->data[1]->use_on);

        // One part only; default chunk size.
        $one = ok_call('admin', 'export_design_bundle', ['parts' => ['presets']])->data;
        eq(['presets' => 2], $one['parts']);
        eq(Bundle::CHUNK_DEFAULT, $one['chunk_size']);

        err_call('admin', 'export_design_bundle', ['parts' => ['users']], 'Unknown part');
        err_call('admin', 'get_design_bundle_chunk', ['bundle_id' => $export['bundle_id'], 'index' => 9999, 'chunk_size' => 2000], 'No chunk 9999');
        err_call('admin', 'get_design_bundle_chunk', ['bundle_id' => 'ffffffffffffffff', 'index' => 0], 'No exported bundle');
        err_call('admin', 'get_design_bundle_chunk', ['bundle_id' => '../x', 'index' => 0], 'No exported bundle');
        err_call('editor', 'export_design_bundle', [], 'manage_options');
        err_call('editor', 'get_design_bundle_chunk', ['bundle_id' => $export['bundle_id'], 'index' => 0], 'manage_options');
    });
});

scenario('transfer.upload_checks_untrusted_input', function () {
    it69_with(function () {
        it69_design();
        $text = it69_fetch(ok_call('admin', 'export_design_bundle')->data);
        $size = 3000;
        $count = Bundle::chunkCount($text, $size);
        $chunk = function (int $i) use ($text, $size) { return (string) Bundle::chunk($text, $size, $i); };

        // A chunk that changed on the way is refused at once when its hash is passed.
        $first = ok_call('admin', 'upload_design_bundle_chunk', ['index' => 1, 'chunk_count' => $count, 'chunk' => $chunk(1), 'chunk_sha256' => Bundle::chunkHash($chunk(1))])->data;
        eq(false, $first['complete']);
        in_list(0, $first['missing']);
        $id = $first['import_id'];
        err_call('admin', 'upload_design_bundle_chunk', ['import_id' => $id, 'index' => 0, 'chunk_count' => $count, 'chunk' => $chunk(0) . 'x', 'chunk_sha256' => Bundle::chunkHash($chunk(0))], 'does not match its chunk_sha256');
        err_call('admin', 'upload_design_bundle_chunk', ['import_id' => $id, 'index' => 0, 'chunk_count' => $count + 1, 'chunk' => $chunk(0)], 'was started with chunk_count');
        err_call('admin', 'upload_design_bundle_chunk', ['import_id' => $id, 'index' => $count, 'chunk_count' => $count, 'chunk' => 'x'], '"index" must be');
        err_call('admin', 'upload_design_bundle_chunk', ['import_id' => $id, 'index' => 0, 'chunk_count' => $count, 'chunk' => ''], '"chunk" must hold');
        err_call('admin', 'upload_design_bundle_chunk', ['import_id' => 'ffffffffffffffff', 'index' => 0, 'chunk_count' => $count, 'chunk' => 'x'], 'No import with that import_id');
        err_call('admin', 'import_design_bundle', ['import_id' => $id, 'dry_run' => true], 'has not arrived yet');
        err_call('editor', 'upload_design_bundle_chunk', ['index' => 0, 'chunk_count' => 1, 'chunk' => 'x'], 'manage_options');

        // Without the per-chunk hash a changed chunk is caught by the bundle's SHA-256 once everything is there.
        $last = [];
        for ($i = 0; $i < $count; $i++) {
            $body = $i === 0 ? str_replace('IT69 Brand', 'IT69 Brund', $chunk(0)) : $chunk($i);
            $last = ok_call('admin', 'upload_design_bundle_chunk', ['import_id' => $id, 'index' => $i, 'chunk_count' => $count, 'chunk' => $body])->data;
        }
        eq(false, $last['valid']);
        has($last['problem'], 'SHA-256');
        err_call('admin', 'import_design_bundle', ['import_id' => $id, 'dry_run' => true], 'SHA-256');
        // Sending the right chunk again repairs it.
        $fixed = ok_call('admin', 'upload_design_bundle_chunk', ['import_id' => $id, 'index' => 0, 'chunk_count' => $count, 'chunk' => $chunk(0)])->data;
        eq(true, $fixed['valid']);
        eq(true, $fixed['complete']);
        eq(9, $fixed['parts']['variables']);
        in_list('{{site_url}}/wp-content/uploads/it69/hero.png', $fixed['media']);
        eq('5.18.2', $fixed['source']['divi_version']);

        // Bundles that were never made by an export: wrong text, serialized PHP, ids that are not ids, unknown parts.
        $bad = it69_upload('{"this":"is not a bundle"}');
        eq(false, $bad['valid']);
        has($bad['problem'], 'not a design bundle');
        $payload = function (array $parts): string {
            return Bundle::pack(['created' => '2026-01-01T00:00:00Z', 'source' => ['divi_version' => '9.9.9'], 'parts' => $parts]);
        };
        $serialized = it69_upload($payload(['design_system' => ['version' => 1, 'data' => ['tone' => 'O:8:"stdClass":0:{}']]]));
        eq(false, $serialized['valid']);
        has($serialized['problem'], 'serialized PHP');
        $ids = it69_upload($payload(['variables' => ['version' => 1, 'data' => ['colors' => [['id' => 'gcid-x"; DROP', 'label' => 'L', 'color' => '#fff']], 'variables' => new stdClass()]]]));
        has($ids['problem'], 'every colour must be');
        $newer = it69_upload($payload(['canvases' => ['version' => 1, 'data' => []], 'presets' => ['version' => 7, 'data' => []], 'design_system' => ['version' => 1, 'data' => ['radius' => '4px']]]));
        eq(true, $newer['valid']);
        eq(['design_system' => 1], $newer['parts']);
        has(implode(' ', $newer['warnings']), '"canvases" is not known');
        has(implode(' ', $newer['warnings']), '"presets" has a newer version');
        has(implode(' ', $newer['warnings']), 'Divi 9.9.9');
        err_call('admin', 'import_design_bundle', ['import_id' => $newer['import_id'], 'parts' => ['presets'], 'dry_run' => true], 'has no part presets');

        // Layouts and values from elsewhere go through the same validators as the tools: bad ones are skipped, by name.
        $hostile = it69_upload($payload([
            'variables' => ['version' => 1, 'data' => ['colors' => [['id' => 'gcid-it69bad', 'label' => 'IT69 Bad colour', 'color' => 'red;}body{display:none']], 'variables' => ['numbers' => [['id' => 'gvid-it69bad', 'label' => 'IT69 Bad number', 'value' => 'expression(alert(1))']]]]],
            'presets' => ['version' => 1, 'data' => [['kind' => 'element', 'module_or_group' => 'divi/heading', 'id' => 'it69-bad-preset', 'name' => 'IT69 Bad preset', 'attrs' => ['title' => ['x' => 'red;}body{display:none']]]]],
            'library' => ['version' => 1, 'data' => [
                ['ref' => 5, 'title' => 'IT69 Unknown module', 'type' => 'section', 'scope' => 'non_global', 'layout' => [['module' => 'divi/section', 'children' => [['module' => 'divi/row', 'children' => [['module' => 'divi/column', 'children' => [['module' => 'divi/does-not-exist']]]]]]]]],
                ['ref' => 6, 'title' => 'IT69 Row at the top', 'type' => 'row', 'scope' => 'non_global', 'layout' => [['module' => 'divi/row']]],
                ['ref' => 7, 'title' => 'IT69 Orphan instance', 'type' => 'section', 'scope' => 'non_global', 'layout' => [['module' => 'divi/global-layout', 'attrs' => ['globalModule' => '424242', 'blockName' => 'divi/section']]]],
                ['ref' => 8, 'title' => 'IT69 Not a layout', 'type' => 'section', 'scope' => 'non_global', 'layout' => [['modul' => 'x']]],
            ]],
        ]));
        eq(true, $hostile['valid'], it_show($hostile));
        $libraryBefore = (int) it_wpdb()->get_var("SELECT COUNT(*) FROM " . it_wpdb()->posts . " WHERE post_type = 'et_pb_layout'");
        $plan = ok_call('admin', 'import_design_bundle', ['import_id' => $hostile['import_id'], 'dry_run' => true])->data;
        eq(0, $plan['counts']['add'], it_show($plan['items']));
        $reasons = array_column($plan['items'], 'reason', 'item');
        $reasonOf = function (string $needle) use ($reasons): string {
            foreach ($reasons as $item => $reason) {
                if (strpos($item, $needle) !== false) {
                    return (string) $reason;
                }
            }
            return '(no row for ' . $needle . ')';
        };
        has($reasonOf('IT69 Bad colour'), 'not a valid colour');
        has($reasonOf('IT69 Bad number'), 'not a valid number');
        has($reasonOf('IT69 Bad preset'), 'not allowed in a preset value');
        has($reasonOf('IT69 Unknown module'), 'unknown module');
        has($reasonOf('IT69 Row at the top'), 'top-level node must be divi/section');
        has($reasonOf('IT69 Orphan instance'), 'not in the bundle');
        has($reasonOf('IT69 Not a layout'), '"module" is required');
        // The real import skips the same items and writes nothing.
        $real = ok_call('admin', 'import_design_bundle', ['import_id' => $hostile['import_id'], 'expected_state_hash' => $plan['state_hash']])->data;
        eq(0, $real['counts']['add'] + $real['counts']['replace'], it_show($real['items']));
        eq($libraryBefore, (int) it_wpdb()->get_var("SELECT COUNT(*) FROM " . it_wpdb()->posts . " WHERE post_type = 'et_pb_layout'"));
        eq(null, it_vars_find(ok_call('admin', 'list_variables')->data['colors'], 'IT69 Bad colour'));
    });
});

scenario('transfer.round_trip_with_replace', function () {
    it69_with(function () {
        $design = it69_design();
        $shapes = ['plain' => it69_shape($design['plain']), 'user' => it69_shape($design['user']), 'component' => it69_shape($design['component']), 'header' => it69_shape($design['site']['header'])];
        $variablesBefore = ok_call('admin', 'list_variables')->data;
        $presetsBefore = it_opt('builder_global_presets_d5');
        $systemBefore = ok_call('admin', 'get_design_system')->data['design_system'];
        $text = it69_fetch(ok_call('admin', 'export_design_bundle')->data);

        // Change things after the export.
        $brand = $design['variables']['IT69 Brand'];
        ok_call('admin', 'save_variables', ['colors' => [['id' => $brand, 'label' => 'IT69 Brand', 'color' => '#ff00ff']], 'numbers' => [['id' => $design['variables']['IT69 Space'], 'label' => 'IT69 Space', 'value' => '9rem']], 'expected_state_hash' => it_vars_hash()]);
        ok_call('admin', 'save_preset', ['kind' => 'group', 'module_or_group' => 'divi/font', 'preset_id' => $design['group_preset'], 'name' => 'IT69 Heading font', 'group_id' => 'title.decoration.font', 'module_name' => 'divi/heading',
            'attrs' => ['title' => ['decoration' => ['font' => ['font' => ['desktop' => ['value' => ['size' => '99px']]]]]]], 'expected_state_hash' => ok_call('admin', 'list_presets')->data['state_hash']]);
        ok_call('admin', 'set_design_system', ['colors' => ['primary' => '#000000'], 'radius' => '0px']);
        ok_call('admin', 'replace_page', ['post_id' => $design['plain'], 'layout' => layout_of(['<p>IT69 changed</p>']), 'expected_content_hash' => get_page_data('admin', $design['plain'])['content_hash']]);
        ok_call('admin', 'replace_page', ['post_id' => $design['site']['header'], 'layout' => layout_of(['<p>HEADER CHANGED</p>']), 'expected_content_hash' => get_page_data('admin', $design['site']['header'])['content_hash']]);
        wp_delete_post($design['user'], true);
        wp_cache_flush();

        $upload = it69_upload($text);
        eq(true, $upload['valid'], it_show($upload));
        $importId = $upload['import_id'];

        // Add only: the plan says what exists; the real call adds the missing library item and touches nothing else.
        err_call('admin', 'import_design_bundle', ['import_id' => $importId], 'expected_state_hash');
        $plan = ok_call('admin', 'import_design_bundle', ['import_id' => $importId, 'dry_run' => true])->data;
        eq(true, $plan['dry_run']);
        eq('add only', $plan['mode']);
        eq(1, $plan['counts']['add'], it_show($plan['items']));
        eq(0, $plan['counts']['replace']);
        $adds = array_values(array_filter($plan['items'], function ($row) { return $row['action'] === 'add'; }));
        has($adds[0]['item'], 'IT69 Uses component');
        eq(2, count($plan['media_missing']));
        eq(0, it69_library_id('IT69 Uses component'), 'a dry run writes nothing');
        err_call('admin', 'import_design_bundle', ['import_id' => $importId, 'expected_state_hash' => 'deadbeefdeadbeef'], 'changed since the dry run');
        $added = ok_call('admin', 'import_design_bundle', ['import_id' => $importId, 'expected_state_hash' => $plan['state_hash']])->data;
        eq(true, $added['imported']);
        eq(1, $added['counts']['add'], it_show($added['items']));
        eq(0, $added['counts']['failed']);
        $newUser = it69_library_id('IT69 Uses component');
        ok($newUser > 0 && $newUser !== $design['user'], 'the missing library item was added');
        eq($shapes['user'], it69_shape($newUser), 'the added item equals the exported one, instance and slot content included');
        eq('#ff00ff', it_vars_find(ok_call('admin', 'list_variables')->data['colors'], 'IT69 Brand')['color'], 'add only leaves existing values alone');
        has(content_of($design['plain']), 'IT69 changed');
        // The bundle was dropped after a clean import: carry it over again for the replace.
        err_call('admin', 'import_design_bundle', ['import_id' => $importId, 'dry_run' => true], 'No import with that import_id');
        $importId = it69_upload($text)['import_id'];

        // Replace: dangerous, two steps; afterwards everything equals the state at export time.
        $first = ok_call('admin', 'import_design_bundle_replace', ['import_id' => $importId]);
        eq(true, $first->data['requires_confirmation']);
        has($first->data['preview']['summary'], 'REPLACE');
        ok($first->data['preview']['counts']['replace'] >= 6, it_show($first->data['preview']['counts']));
        wp_cache_flush();
        has(content_of($design['plain']), 'IT69 changed', 'the preview changes nothing');
        eq('#ff00ff', it_vars_find(ok_call('admin', 'list_variables')->data['colors'], 'IT69 Brand')['color'], 'the preview changes nothing');
        // The code is bound to the state the preview saw: a change in between makes it worthless.
        ok_call('admin', 'set_design_system', ['radius' => '1px']);
        err_call('admin', 'import_design_bundle_replace', ['import_id' => $importId, 'confirmation_code' => $first->data['confirmation_code']], 'confirmation');
        [, $second] = it24_confirm('admin', 'import_design_bundle_replace', ['import_id' => $importId]);
        ok(!$second->isError, 'replace confirmed: ' . $second->text);
        $done = $second->data;
        eq(true, $done['imported']);
        eq(0, $done['counts']['failed'], it_show($done['items']));
        has($done['restore_with']['variables'], 'restore_variables');
        has($done['restore_with']['theme_builder'], 'restore_theme_builder_version');
        eq('#000000', $done['previous_design_system']['colors']['primary']);
        eq('1px', $done['previous_design_system']['radius']);

        wp_cache_flush();
        $variablesAfter = ok_call('admin', 'list_variables')->data;
        eq($variablesBefore['colors'], $variablesAfter['colors'], 'colours are back');
        eq($variablesBefore['variables'], $variablesAfter['variables'], 'variables are back');
        $presetsAfter = it_opt('builder_global_presets_d5');
        eq($presetsBefore['group']['divi/font']['items'][$design['group_preset']]['attrs'], $presetsAfter['group']['divi/font']['items'][$design['group_preset']]['attrs']);
        eq($presetsBefore['module']['divi/heading']['items'][$design['element_preset']]['groupPresets'], $presetsAfter['module']['divi/heading']['items'][$design['element_preset']]['groupPresets']);
        eq($design['element_preset'], $presetsAfter['module']['divi/heading']['default']);
        eq($systemBefore, ok_call('admin', 'get_design_system')->data['design_system']);
        eq(str_replace('it69owner@example.org', '{{email}}', $shapes['plain']), it69_shape($design['plain']), 'the library item is back (its e-mail address is a placeholder)');
        eq($shapes['component'], it69_shape($design['component']));
        eq($shapes['header'], it69_shape($design['site']['header']), 'the default header is back');
        has(tb_header_html($design['page']), 'IT69 PAGE HEADER');
        // Every part left a restore point of its own tool.
        ok(count(ok_call('admin', 'list_variables')->data['snapshots']) >= 2);
        ok(count(ok_call('admin', 'list_presets')->data['snapshots']) >= 2);
        ok(!empty(it_opt('divi5_mcp_tb_versions')), 'the Theme Builder kept a version from before the import');
    });
});

scenario('transfer.onto_an_empty_site_maps_ids', function () {
    it69_with(function () {
        $design = it69_design();
        $shapes = ['plain' => it69_shape($design['plain']), 'user' => it69_shape($design['user']), 'component' => it69_shape($design['component'])];
        $text = it69_fetch(ok_call('admin', 'export_design_bundle')->data);

        // "Site B": none of this design exists, and the page the page template pointed at is gone.
        it69_reset();
        it67_on();
        wp_delete_post($design['page'], true);
        ok_call('admin', 'set_design_system', ['reset' => true]);
        wp_cache_flush();
        eq(null, it_vars_find(ok_call('admin', 'list_variables')->data['colors'], 'IT69 Brand'));

        $upload = it69_upload($text);
        $hero = 'http://localhost:8089/wp-content/uploads/2026/11/it69-hero-new.png';
        $mediaMap = ['{{site_url}}/wp-content/uploads/it69/hero.png' => $hero];
        err_call('admin', 'import_design_bundle', ['import_id' => $upload['import_id'], 'dry_run' => true, 'media_map' => ['{{site_url}}/nope.png' => $hero]], 'is not a media file this bundle names');
        err_call('admin', 'import_design_bundle', ['import_id' => $upload['import_id'], 'dry_run' => true, 'media_map' => ['{{site_url}}/wp-content/uploads/it69/hero.png' => 'https://elsewhere.example/hero.png']], 'on this site');
        $plan = ok_call('admin', 'import_design_bundle', ['import_id' => $upload['import_id'], 'dry_run' => true, 'media_map' => $mediaMap])->data;
        eq(0, $plan['counts']['replace']);
        eq(['{{site_url}}/wp-content/uploads/it69/logo.png'], array_column($plan['media_missing'], 'reference'));
        $done = ok_call('admin', 'import_design_bundle', ['import_id' => $upload['import_id'], 'media_map' => $mediaMap, 'expected_state_hash' => $plan['state_hash']])->data;
        eq(0, $done['counts']['failed'], it_show($done['items']));

        // Variables got ids of this site; presets and layouts point at them.
        wp_cache_flush();
        $list = ok_call('admin', 'list_variables')->data;
        $brand = it_vars_find($list['colors'], 'IT69 Brand');
        eq('#112233', $brand['color']);
        ok($brand['id'] !== $design['variables']['IT69 Brand'], 'a new colour id was made here');
        eq('4rem', it_vars_find($list['variables']['numbers'], 'IT69 Space')['value']);
        eq('http://localhost:8089/wp-content/uploads/it69/logo.png', it_vars_find($list['variables']['images'], 'IT69 Logo')['value'], 'an unmapped media reference points at this site');
        $presets = it_opt('builder_global_presets_d5');
        $groupPreset = $presets['group']['divi/font']['items'][$design['group_preset']];
        has((string) json_encode($groupPreset['attrs']), $brand['id']);
        lacks((string) json_encode($groupPreset['attrs']), $design['variables']['IT69 Brand']);
        eq([$design['group_preset']], $presets['module']['divi/heading']['items'][$design['element_preset']]['groupPresets']['title.decoration.font']['presetId']);
        eq($design['element_preset'], $presets['module']['divi/heading']['default']);

        // Library: the component is a component again, the instance points at its new id, media and ids follow.
        $component = it69_library_id('IT69 Component');
        $user = it69_library_id('IT69 Uses component');
        $plain = it69_library_id('IT69 Plain section');
        ok($component > 0 && $user > 0 && $plain > 0, 'three library items were added');
        eq(['global'], wp_get_object_terms($component, 'scope', ['fields' => 'slugs']));
        eq(['non_global'], wp_get_object_terms($plain, 'scope', ['fields' => 'slugs']));
        eq(['section'], wp_get_object_terms($component, 'layout_type', ['fields' => 'slugs']));
        in_list($component, array_column(ok_call('admin', 'list_components')->data['components'], 'id'));
        $instance = get_page_data('admin', $user)['components'][0];
        eq($component, $instance['component_id']);
        eq('ok', $instance['component_state']);
        eq(['divi/text'], $instance['slots'][0]['filled_with']);
        eq(str_replace('"globalModule":"' . $design['component'] . '"', '"globalModule":"' . $component . '"', $shapes['user']), it69_shape($user));
        eq($shapes['component'], it69_shape($component));
        $plainContent = content_of($plain);
        has($plainContent, $hero);
        lacks($plainContent, 'it69/hero.png');
        has($plainContent, $brand['id']);
        lacks($plainContent, '{{site_url}}');
        has($plainContent, '{{email}}');

        // Theme Builder: the default template with its layouts; the page template lost the condition for the missing page.
        $templates = tb_list()['templates'];
        eq(1, count($templates));
        $rows = it69_rows($done['items'], 'theme_builder');
        eq(['add', 'skip'], array_column($rows, 'action'), it_show($rows));
        eq(['singular:post_type:page:id:' . $design['page']], $rows[1]['conditions_dropped']);
        has($rows[1]['reason'], 'none of its use_on conditions exists on this site');
        $any = make_post(['title' => 'IT69 any page', 'status' => 'publish']);
        has(tb_header_html($any), 'HEADER-SITE');

        eq('#112233', ok_call('admin', 'get_design_system')->data['design_system']['colors']['primary']);

        // Importing the same bundle again adds nothing: everything is found by id, label, name or title.
        $again = it69_upload($text);
        $second = ok_call('admin', 'import_design_bundle', ['import_id' => $again['import_id'], 'dry_run' => true, 'media_map' => $mediaMap])->data;
        eq(0, $second['counts']['add'], it_show(array_values(array_filter($second['items'], function ($row) { return $row['action'] !== 'skip'; }))));
    });
});

it_acf('acf.transfer_field_groups', function () {
    it68_reset();
    $before = it24_enable(['transfer']);
    try {
        $key = it68_group();
        it68_add_hidden_fields($key);
        $fields = it68_stored_fields($key);
        $export = ok_call('admin', 'export_design_bundle', ['parts' => ['acf_field_groups']])->data;
        ok($export['parts']['acf_field_groups'] >= 1);
        has(implode(' ', $export['notes']), 'it68_secret (password)');
        $text = it69_fetch($export);
        lacks($text, 'field_it68secret');

        // Add onto a site without the group.
        [, $deleted] = it24_confirm('admin', 'delete_field_group', ['key' => $key]);
        ok(!$deleted->isError, $deleted->text);
        $upload = it69_upload($text);
        $plan = ok_call('admin', 'import_design_bundle', ['import_id' => $upload['import_id'], 'dry_run' => true])->data;
        $row = array_values(array_filter($plan['items'], function ($r) use ($key) { return strpos($r['item'], $key) !== false; }))[0];
        eq('add', $row['action']);
        eq([], it68_stored_fields($key), 'a dry run stores nothing');
        ok_call('admin', 'import_design_bundle', ['import_id' => $upload['import_id'], 'expected_state_hash' => $plan['state_hash']]);
        $expected = $fields;
        unset($expected['it68_secret'], $expected['it68_owner']);
        eq($expected, it68_stored_fields($key), 'the group is back with the same field keys, without the unsupported fields');

        // Replace after a change.
        ok_call('admin', 'save_field_group', ['definition' => ['key' => $key, 'title' => 'IT68 changed', 'fields' => [['label' => 'Only', 'name' => 'it68_only', 'type' => 'text']]], 'expected_state_hash' => it68_hash()]);
        $upload = it69_upload($text);
        $skip = ok_call('admin', 'import_design_bundle', ['import_id' => $upload['import_id'], 'dry_run' => true])->data;
        eq('skip', array_values(array_filter($skip['items'], function ($r) use ($key) { return strpos($r['item'], $key) !== false; }))[0]['action']);
        [, $second] = it24_confirm('admin', 'import_design_bundle_replace', ['import_id' => $upload['import_id']]);
        ok(!$second->isError, $second->text);
        eq($expected, it68_stored_fields($key));
        has($second->data['restore_with']['acf_field_groups'], 'restore_field_group');
    } finally {
        it24_restore($before);
        it68_reset();
        it_wpdb()->query("DELETE FROM " . it_wpdb()->options . " WHERE option_name LIKE 'divi5\\_mcp\\_tmp\\_bundle\\_%'");
    }
});
