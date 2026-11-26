<?php
// 0.6.0: get_attribute_reference, page CSS, list_media / update_media, next_step on module tools.

function it_anim_block(string $style): string
{
    return '<!-- wp:divi/blurb {"module":{"decoration":{"animation":{"desktop":{"value":{"style":"' . $style . '","duration":"800ms"}}}}}} /-->';
}

scenario('reference.groups_and_subtree', function () {
    $r = ok_call('admin', 'get_attribute_reference', ['module' => 'divi/blurb']);
    $groups = array_column($r->data['groups'], 'group');
    foreach (['module.decoration.animation', 'module.decoration.scroll', 'module.advanced.dividers', 'module.decoration.boxShadow'] as $g) {
        in_list($g, $groups);
    }
    $byGroup = [];
    foreach ($r->data['groups'] as $entry) {
        $byGroup[$entry['group']] = $entry;
    }
    eq('Animation Style', $byGroup['module.decoration.animation']['label']);
    eq('Box Shadow', $byGroup['module.decoration.boxShadow']['label']);
    ok(!isset($byGroup['module.decoration.scroll']['label']), 'no label when the metadata has none');
    ok(isset($r->data['next']), 'tells how to continue');

    // No content uses animation yet: the subtree is there, the examples are not, and the note says what to do.
    $g = ok_call('admin', 'get_attribute_reference', ['module' => 'divi/blurb', 'group' => 'module.decoration.animation'])->data;
    eq('module', $g['element']);
    eq('decoration', $g['section']);
    eq(2, count($g['items']));
    eq('Animation Style', $g['items'][0]['label']);
    eq('Pick the style of the animation.', $g['items'][0]['description']);
    eq('style', $g['items'][0]['subName']);
    eq('module.decoration.animation.desktop.value.style', $g['items'][0]['value_path']);
    eq('divi/select', $g['items'][0]['component']);
    eq([['value' => 'fade', 'label' => 'Fade'], ['value' => 'slide', 'label' => 'Slide']], $g['items'][0]['options']);
    eq('fade', $g['items'][0]['default']);
    eq('1000ms', $g['items'][1]['default']);
    eq(false, $g['clipped']);
    // The real stored page already has an animation value (hover) on a row: that is a real example.
    ok(count($g['examples']) >= 1, 'a real example from the stored page');
    eq('divi/row', $g['examples'][0]['module']);
    eq('once', $g['examples'][0]['value']['desktop']['hover']['repeat']);

    // An empty registered group is not an error.
    $scroll = ok_call('admin', 'get_attribute_reference', ['module' => 'divi/blurb', 'group' => 'module.decoration.scroll'])->data;
    eq([], $scroll['items']);
    has($scroll['metadata_note'], 'without item metadata');
    eq([], $scroll['examples'], 'nothing uses scroll yet');
    has($scroll['examples_note'], 'Nothing on this site uses');
    has($scroll['examples_note'], 'get_preview_link');

    // Real values: a draft page and a layout (et_pb_layout) both count; a trashed post does not.
    $draft = make_post(['content' => it_anim_block('fade'), 'status' => 'draft']);
    $layout = make_post(['content' => it_anim_block('slide'), 'type' => 'et_pb_layout', 'status' => 'publish']);
    $trashed = make_post(['content' => it_anim_block('zoom'), 'status' => 'trash']);
    $again = ok_call('admin', 'get_attribute_reference', ['module' => 'divi/blurb', 'group' => 'module.decoration.animation'])->data;
    eq(3, count($again['examples']), 'at most three real examples');
    $styles = [];
    $ids = [];
    foreach ($again['examples'] as $example) {
        $styles[] = $example['value']['desktop']['value']['style'] ?? '(hover)';
        $ids[] = $example['post_id'];
    }
    sort($styles);
    eq(['(hover)', 'fade', 'slide'], $styles);
    in_list($draft, $ids);
    in_list($layout, $ids);
    not_in_list($trashed, $ids);
    has($again['examples_note'], 'copy the shape');
});

scenario('reference.errors_and_modules_without_metadata', function () {
    $e = err_call('admin', 'get_attribute_reference', ['module' => 'divi/blurp'], 'Unknown module');
    has($e->text, 'divi/blurb', 'closest name');
    err_call('admin', 'get_attribute_reference', [], '"module" is required');
    $e = err_call('admin', 'get_attribute_reference', ['module' => 'divi/blurb', 'group' => 'module.decoration.sparkle'], 'Unknown group');
    has($e->text, 'module.decoration.animation', 'lists the valid groups');
    err_call('admin', 'get_attribute_reference', ['module' => 'divi/blurb', 'group' => 'nonsense'], 'Valid groups');
    // A module registered without settings: never fatal.
    $plain = ok_call('admin', 'get_attribute_reference', ['module' => 'divi/text'])->data;
    eq([], $plain['groups']);
    has($plain['note'], 'no registered attribute metadata');
    err_call('admin', 'get_attribute_reference', ['module' => 'divi/text', 'group' => 'module.decoration.animation'], 'no registered groups');
    err_call('subscriber', 'get_attribute_reference', ['module' => 'divi/blurb']);
});

scenario('css.set_get_history_restore', function () {
    $id = builder_page();
    delete_post_meta($id, '_divi5_mcp_css_history');
    $get = ok_call('admin', 'get_page_css', ['post_id' => $id])->data;
    eq('', $get['css']);
    eq([], $get['history']);
    ok(!empty($get['content_hash']));
    has($get['note'], 'this page only');

    $one = '.hero h1 { font-size: clamp(2rem, 5vw, 4rem); }';
    $r = ok_call('admin', 'set_page_css', ['post_id' => $id, 'css' => $one, 'expected_content_hash' => $get['content_hash']])->data;
    eq(true, $r['saved']);
    eq(true, $r['changed']);
    eq(true, $r['previous_css_restorable']);
    eq('this page only', $r['applies_to']);
    has(implode(' ', $r['notes']), 'this page only');
    has($r['next_step'], 'get_preview_link');
    eq($one, meta_of($id, '_et_pb_custom_css'), 'stored in _et_pb_custom_css');

    // Slashes survive (the CSS has a backslash escape and quotes).
    $two = ".a::before { content: \"\\201C\"; }\n.b { color: red }";
    ok_call('admin', 'set_page_css', ['post_id' => $id, 'css' => $two]);
    eq($two, meta_of($id, '_et_pb_custom_css'), 'backslashes and quotes intact');

    $h = ok_call('admin', 'get_page_css', ['post_id' => $id])->data;
    eq($two, $h['css']);
    eq(md5($two), $h['css_hash']);
    eq(2, count($h['history']));
    eq(0, $h['history'][0]['index']);
    eq($one, maybe_unserialize(meta_of($id, '_divi5_mcp_css_history'))[0]['css'], 'newest history entry is the previous value');
    eq('admin', $h['history'][0]['user']);

    // Identical CSS changes nothing and makes no snapshot.
    $same = ok_call('admin', 'set_page_css', ['post_id' => $id, 'css' => $two])->data;
    eq(false, $same['changed']);
    eq(false, $same['previous_css_restorable']);
    eq(2, count(ok_call('admin', 'get_page_css', ['post_id' => $id])->data['history']));

    // Restore index 0 (= $one), which is itself undoable.
    $restored = ok_call('admin', 'restore_page_css', ['post_id' => $id, 'index' => 0])->data;
    eq(0, $restored['restored_index']);
    eq($one, meta_of($id, '_et_pb_custom_css'));
    eq($two, maybe_unserialize(meta_of($id, '_divi5_mcp_css_history'))[0]['css'], 'the replaced css was kept');
    err_call('admin', 'restore_page_css', ['post_id' => $id, 'index' => 9], 'Valid indexes');
    err_call('admin', 'restore_page_css', ['post_id' => $id], '"index" is required');

    // Clearing.
    ok_call('admin', 'set_page_css', ['post_id' => $id, 'css' => '']);
    eq('', (string) meta_of($id, '_et_pb_custom_css'));

    // Stale page hash: nothing is written.
    ok_call('admin', 'set_page_css', ['post_id' => $id, 'css' => $one]);
    err_call('admin', 'set_page_css', ['post_id' => $id, 'css' => $two, 'expected_content_hash' => 'deadbeef00'], 'changed since you read it');
    eq($one, meta_of($id, '_et_pb_custom_css'));
});

scenario('css.history_keeps_ten', function () {
    $id = builder_page();
    delete_post_meta($id, '_divi5_mcp_css_history');
    for ($i = 1; $i <= 13; $i++) {
        ok_call('admin', 'set_page_css', ['post_id' => $id, 'css' => '.n' . $i . ' { top: 0 }']);
    }
    $h = ok_call('admin', 'get_page_css', ['post_id' => $id])->data['history'];
    eq(10, count($h));
    has($h[0]['preview'], '.n12');
    has($h[9]['preview'], '.n3');
});

scenario('css.rules_refuse_each_kind', function () {
    $id = builder_page();
    ok_call('admin', 'set_page_css', ['post_id' => $id, 'css' => '.keep { color: red }']);
    $cases = [
        'length' => [str_repeat('a', 20001), 'rule "length"'],
        'html' => ['a { } </style><script>alert(1)</script>', 'rule "html"'],
        'angle' => ['a { content: "<" }', 'rule "html"'],
        'import' => ['@import url("https://fonts.googleapis.com/css?family=Rubik");', 'rule "import"'],
        'expression' => ['a { width: expression(1) }', 'rule "function"'],
        // 0.6.3: "(" makes this a bad url token in CSS, refused before its value is even looked at
        'javascript' => ['a { background: url(javascript:alert(1)) }', 'rule "url_unsafe"'],
        'javascript quoted' => ['a { background: url("javascript:alert(1)") }', 'rule "script_url"'],
        'external url' => ['a { background: url(https://evil.test/x.png) }', 'rule "url_external"'],
        'big data uri' => ['a { background: url(data:image/png;base64,' . str_repeat('A', 2100) . ') }', 'rule "url_data"'],
        'braces' => ['a { color: red', 'rule "braces"'],
        // v0.6.1: payloads that a browser turns into //evil.test
        'escaped backslash' => ['a { background: url(/\5c evil.test/x) }', 'rule "url_unsafe"'],
        'double backslash' => ['a { background: url(/\\\\evil.test/x) }', 'rule "url_unsafe"'],
        'tab between slashes' => ["a { background: url(\"/\t/evil.test/x\") }", 'rule "url_unsafe"'],
        'escaped tab' => ['a { background: url(/\9 /evil.test/x) }', 'rule "url_unsafe"'],
        'escaped url keyword' => ['a { background: u\72l(//evil.test/x) }', 'rule "url_external"'],
        'spaced upper case' => ['a { background: URL( //evil.test ) }', 'rule "url_external"'],
        'escaped slashes' => ['a { background: url(\2f\2f evil.test) }', 'rule "url_external"'],
        'escaped import' => ['@im\70ort "x.css";', 'rule "import"'],
        'escaped style close' => ['a { } </st\79le>', 'rule "html"'],
    ];
    foreach ($cases as $name => [$css, $needle]) {
        $e = err_call('admin', 'set_page_css', ['post_id' => $id, 'css' => $css], $needle);
        has($e->text, 'Nothing was stored', $name);
        eq('.keep { color: red }', meta_of($id, '_et_pb_custom_css'), "$name: the stored css is unchanged");
    }
    // Allowed: this site's own host, a relative path, a small data:image.
    $host = wp_parse_url(home_url('/'), PHP_URL_HOST);
    $ok = ".a { background: url(https://$host/wp-content/uploads/a.webp) } .b { background: url(/wp-content/uploads/b.webp) } .c { background: url(data:image/png;base64,AAAA) }";
    ok_call('admin', 'set_page_css', ['post_id' => $id, 'css' => $ok]);
    eq($ok, meta_of($id, '_et_pb_custom_css'));
    err_call('admin', 'set_page_css', ['post_id' => $id], '"css" is required');
});

// v0.6.4: the stored CSS is comment-free, and CSS that only turns dangerous when storage or a minifier changes it is refused.
scenario('css.comments_removed_and_lossy_storage_payloads_refused', function () {
    $id = builder_page();
    delete_post_meta($id, '_divi5_mcp_css_history');
    $r = ok_call('admin', 'set_page_css', ['post_id' => $id, 'css' => "/* secret-note-7c1 */\n.a { color: red } /* second-note-7c1 */\n.b { top: 0 }"])->data;
    eq(true, $r['saved']);
    eq(false, $r['stored_differs']);
    $stored = (string) meta_of($id, '_et_pb_custom_css');
    lacks($stored, '/*', 'comment markers are not stored');
    lacks($stored, 'note-7c1', 'comment text is not stored');
    eq(".a { color: red }  \n.b { top: 0 }", $stored, 'each comment became one space');
    lacks(ok_call('admin', 'get_page_css', ['post_id' => $id])->data['css'], 'note-7c1');

    $keep = $stored;
    $cases = [
        'emoji inside an ident' => ["a{background:u\xF0\x9F\x98\x80rl(//evil.test/x.png)}", 'rule "encoding"'],
        'emoji in a string' => ["a{content:\"\xF0\x9F\x98\x80\"}", 'rule "encoding"'],
        'comment splits url' => ['a{b:u/**/rl(//evil.test)}', 'rule "comment"'],
        'comment after hex escape' => ['a{b:\\31/**/x}', 'rule "comment"'],
        'non-ASCII ident char joins url' => ["a{b:u\xC3\xA9rl(//evil.test)}", 'rule "encoding"'],
    ];
    foreach ($cases as $name => [$css, $needle]) {
        $e = err_call('admin', 'set_page_css', ['post_id' => $id, 'css' => $css], $needle);
        has($e->text, 'Nothing was stored', $name);
        eq($keep, meta_of($id, '_et_pb_custom_css'), "$name: the stored css is unchanged");
    }
    // A non-ASCII letter inside a string is fine.
    $ok = ".q::after { content: \"caf\xC3\xA9\"; }";
    ok_call('admin', 'set_page_css', ['post_id' => $id, 'css' => $ok]);
    eq($ok, meta_of($id, '_et_pb_custom_css'));
});

scenario('css.permissions', function () {
    $own = make_post(['type' => 'post', 'author' => (int) It::$creds['author']['id'], 'content' => divi_content(), 'meta' => builder_meta()]);
    // An author may edit their own post but lacks unfiltered_html: reading works, writing is refused.
    ok_call('author', 'get_page_css', ['post_id' => $own]);
    err_call('author', 'set_page_css', ['post_id' => $own, 'css' => 'a { color: red }'], 'unfiltered_html');
    err_call('author', 'restore_page_css', ['post_id' => $own, 'index' => 0], 'unfiltered_html');
    eq('', (string) meta_of($own, '_et_pb_custom_css'));
    not_in_list('set_page_css', tool_names('author'));
    in_list('get_page_css', tool_names('author'));
    in_list('set_page_css', tool_names('admin'));
    // Somebody else's page: refused even for reading.
    $other = builder_page();
    err_call('author', 'get_page_css', ['post_id' => $other], 'may not edit');
    err_call('subscriber', 'get_page_css', ['post_id' => $own]);
    // Non-editable post types and missing posts.
    $tpl = make_post(['type' => 'et_template']);
    err_call('admin', 'get_page_css', ['post_id' => $tpl], 'cannot be');
    err_call('admin', 'set_page_css', ['post_id' => 999999, 'css' => 'a{}'], 'No post');
});

scenario('css.is_printed_in_the_front_end_html', function () {
    $id = make_post(['status' => 'publish', 'title' => 'Css voorbeeld', 'content' => divi_content(), 'meta' => builder_meta()]);
    ok_call('admin', 'set_page_css', ['post_id' => $id, 'css' => '.marker-css-9f3 { letter-spacing: 0.02em; }']);
    $path = it_path(get_permalink($id));
    $html = it_http('GET', $path)->raw;
    has($html, 'et-builder-page-custom-style', 'style element in the head');
    has($html, '.marker-css-9f3 { letter-spacing: 0.02em; }');
    ok_call('admin', 'set_page_css', ['post_id' => $id, 'css' => '']);
    lacks(it_http('GET', $path)->raw, 'marker-css-9f3', 'cleared css is gone from the page');
});

/** An image attachment with real file and metadata, created in-process. */
function it_make_image(string $name, int $w, int $h, string $alt = '', string $title = '', int $secondsAgo = 0): int
{
    require_once ABSPATH . 'wp-admin/includes/image.php';
    $dir = wp_upload_dir();
    $file = $dir['path'] . '/' . $name . '.jpg';
    $im = imagecreatetruecolor($w, $h);
    imagefilledrectangle($im, 0, 0, $w, $h, imagecolorallocate($im, 200, 120, 40));
    imagejpeg($im, $file, 80);
    imagedestroy($im);
    $id = wp_insert_attachment(['post_mime_type' => 'image/jpeg', 'post_title' => $title !== '' ? $title : $name, 'post_status' => 'inherit', 'post_author' => (int) It::$creds['admin']['id'], 'post_date' => gmdate('Y-m-d H:i:s', time() - $secondsAgo), 'post_date_gmt' => gmdate('Y-m-d H:i:s', time() - $secondsAgo)], $file);
    wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, $file));
    if ($alt !== '') {
        update_post_meta($id, '_wp_attachment_image_alt', $alt);
    }
    return (int) $id;
}

scenario('media.list_media_filters_and_usage', function () {
    $wide = it_make_image('it-lm-breed', 1600, 800, 'Een brede oranje testfoto', '', 30);
    $tall = it_make_image('it-lm-hoog', 600, 900, '', '', 20);
    $square = it_make_image('it-lm-vierkant', 700, 700, 'Een vierkante oranje testfoto', '', 10);
    $video = wp_insert_attachment(['post_mime_type' => 'video/mp4', 'post_title' => 'it-lm-video', 'post_status' => 'inherit', 'post_author' => (int) It::$creds['admin']['id'], 'guid' => 'http://wordpress/wp-content/uploads/it-lm-video.mp4']);

    $r = ok_call('admin', 'list_media', ['search' => 'it-lm'])->data;
    eq(3, $r['total'], 'images only by default');
    eq(1, $r['total_pages']);
    eq('image', $r['mime']);
    $items = [];
    foreach ($r['items'] as $item) {
        $items[$item['id']] = $item;
    }
    not_in_list($video, array_keys($items));
    $w = $items[$wide];
    eq(1600, $w['width']);
    eq(800, $w['height']);
    eq('image/jpeg', $w['mime']);
    eq(false, $w['is_webp']);
    eq(true, $w['has_alt']);
    eq('Een brede oranje testfoto', $w['alt']);
    eq('it-lm-breed.jpg', $w['filename']);
    ok($w['filesize'] > 0, 'filesize');
    ok(strpos($w['thumbnail_url'], 'it-lm-breed-300x150') !== false, 'medium size thumbnail, got ' . $w['thumbnail_url']);
    ok(strpos($w['url'], 'it-lm-breed.jpg') !== false);
    ok(strtotime($w['uploaded']) > 0, 'uploaded date');
    eq(false, $items[$tall]['has_alt']);
    eq([], $w['used_in']);
    // Newest first.
    eq($square, $r['items'][0]['id']);

    $all = ok_call('admin', 'list_media', ['search' => 'it-lm', 'mime' => 'all'])->data;
    eq(4, $all['total']);
    eq(1, ok_call('admin', 'list_media', ['search' => 'it-lm', 'mime' => 'video'])->data['total']);
    eq(0, ok_call('admin', 'list_media', ['search' => 'it-lm', 'mime' => 'image/webp'])->data['total']);
    eq($wide, ok_call('admin', 'list_media', ['search' => 'it-lm', 'orientation' => 'landscape'])->data['items'][0]['id']);
    eq($tall, ok_call('admin', 'list_media', ['search' => 'it-lm', 'orientation' => 'portrait'])->data['items'][0]['id']);
    eq($square, ok_call('admin', 'list_media', ['search' => 'it-lm', 'orientation' => 'square'])->data['items'][0]['id']);
    $min = ok_call('admin', 'list_media', ['search' => 'it-lm', 'min_width' => 700])->data;
    eq(2, $min['total']);
    eq(1, $min['total_pages']);
    $paged = ok_call('admin', 'list_media', ['search' => 'it-lm', 'per_page' => 1, 'page' => 2])->data;
    eq(3, $paged['total']);
    eq(3, $paged['total_pages']);
    eq(1, count($paged['items']));
    $both = ok_call('admin', 'list_media', ['search' => 'it-lm', 'min_width' => 650, 'orientation' => 'landscape'])->data;
    eq(1, $both['total']);
    err_call('admin', 'list_media', ['orientation' => 'diagonal'], 'orientation');
    err_call('admin', 'list_media', ['mime' => 'image jpeg!'], 'mime');
    err_call('admin', 'list_media', ['min_width' => -5], 'min_width');

    // used_in: the url in a page, the attachment id in a module, and a featured image.
    $url = $w['url'];
    $p1 = make_post(['title' => 'Gebruikt via url', 'content' => '<!-- wp:divi/image {"image":{"innerContent":{"desktop":{"value":{"src":"' . $url . '"}}}}} /-->', 'status' => 'publish']);
    $p2 = make_post(['title' => 'Gebruikt via id', 'content' => '<!-- wp:divi/image {"image":{"innerContent":{"desktop":{"value":{"id":' . $wide . ',"alt":"x"}}}}} /-->']);
    $p3 = make_post(['title' => 'Uitgelicht', 'content' => 'x']);
    set_post_thumbnail($p3, $wide);
    $trash = make_post(['title' => 'Prullenbak', 'content' => $url, 'status' => 'trash']);
    $used = ok_call('admin', 'list_media', ['search' => 'it-lm-breed'])->data['items'][0]['used_in'];
    $ids = array_column($used, 'post_id');
    sort($ids);
    $expected = [$p1, $p2, $p3];
    sort($expected);
    eq($expected, $ids, 'used_in');
    not_in_list($trash, $ids);
    $titles = array_column($used, 'title');
    in_list('Uitgelicht', $titles);
    eq([], ok_call('admin', 'list_media', ['search' => 'it-lm-hoog'])->data['items'][0]['used_in']);

    // More than 20 items on a page: used_in is skipped with a note.
    $big = ok_call('admin', 'list_media', ['per_page' => 25])->data;
    if (count($big['items']) > 20) {
        ok(!isset($big['items'][0]['used_in']), 'used_in skipped for big pages');
        has($big['used_in_note'], 'at most 20');
    }

    // Capability: upload_files.
    err_call('contributor', 'list_media', [], 'upload_files');
    err_call('subscriber', 'list_media', []);
});

scenario('media.update_media', function () {
    $id = it_make_image('it-um-testfoto', 900, 600, '', 'Oude titel');
    $r = ok_call('admin', 'update_media', ['attachment_id' => $id, 'alt' => 'Een oranje vlak als testbeeld', 'title' => 'Oranje testbeeld', 'caption' => 'Alleen voor tests'])->data;
    eq(['alt', 'title', 'caption'], $r['updated']);
    eq('Een oranje vlak als testbeeld', meta_of($id, '_wp_attachment_image_alt'));
    eq('Oranje testbeeld', field_of($id, 'post_title'));
    eq('Alleen voor tests', field_of($id, 'post_excerpt'));
    eq(true, $r['item']['has_alt']);
    has($r['note'], 'not changed');
    $url = wp_get_attachment_url($id);
    ok_call('admin', 'update_media', ['attachment_id' => $id, 'caption' => '']);
    eq('', (string) field_of($id, 'post_excerpt'), 'an empty caption clears it');
    eq($url, wp_get_attachment_url($id), 'the url never changes');

    // Same rules as import_media.
    err_call('admin', 'update_media', ['attachment_id' => $id, 'alt' => 'kort'], '8 characters');
    err_call('admin', 'update_media', ['attachment_id' => $id, 'alt' => 'it um testfoto'], 'file name');
    err_call('admin', 'update_media', ['attachment_id' => $id, 'title' => '  '], 'title');
    err_call('admin', 'update_media', ['attachment_id' => $id], 'Nothing to change');
    err_call('admin', 'update_media', ['attachment_id' => 999999, 'alt' => 'Een lang genoeg alt'], 'No media item');
    $page = builder_page();
    err_call('admin', 'update_media', ['attachment_id' => $page, 'alt' => 'Een lang genoeg alt'], 'No media item');
    eq('Een oranje vlak als testbeeld', meta_of($id, '_wp_attachment_image_alt'), 'refused calls changed nothing');

    // Capabilities: upload_files, plus the right to edit that item.
    err_call('contributor', 'update_media', ['attachment_id' => $id, 'alt' => 'Een lang genoeg alt'], 'upload_files');
    err_call('author', 'update_media', ['attachment_id' => $id, 'alt' => 'Een lang genoeg alt'], 'may not edit');
    eq('Een oranje vlak als testbeeld', meta_of($id, '_wp_attachment_image_alt'));
    in_list('update_media', tool_names('author'));
    not_in_list('update_media', tool_names('contributor'));
});

scenario('responses.next_step_on_module_tools', function () {
    $page = builder_page();
    $h = get_page_data('admin', $page);
    $text = '0.0.0.0';
    $u = ok_call('admin', 'update_module', ['post_id' => $page, 'path' => $text, 'attrs' => ['content' => ['innerContent' => ['desktop' => ['value' => '<p>Anders</p>']]]], 'expected_content_hash' => $h['content_hash']]);
    has($u->data['next_step'], 'get_preview_link');
    $i = ok_call('admin', 'insert_module', ['post_id' => $page, 'parent_path' => '0.0.0', 'node' => ['module' => 'divi/text', 'attrs' => ['content' => ['innerContent' => ['desktop' => ['value' => '<p>Nieuw</p>']]]]], 'expected_content_hash' => $u->data['content_hash']]);
    has($i->data['next_step'], 'get_preview_link');
    $m = ok_call('admin', 'move_module', ['post_id' => $page, 'path' => $i->data['path'], 'to_parent_path' => '0.0.0', 'index' => 0, 'expected_content_hash' => $i->data['content_hash']]);
    has($m->data['next_step'], 'get_preview_link');
    $d = ok_call('admin', 'delete_module', ['post_id' => $page, 'path' => $m->data['path'], 'expected_content_hash' => $m->data['content_hash']]);
    has($d->data['next_step'], 'get_preview_link');
    $r = ok_call('admin', 'replace_page', ['post_id' => $page, 'layout' => layout_of(['<p>y</p>']), 'expected_content_hash' => $d->data['content_hash']]);
    has($r->data['next_step'], 'get_preview_link');
    // Write warnings point at get_preview_link, not at preview_url.
    foreach ([$u, $i, $m, $d, $r] as $out) {
        lacks(implode(' ', $out->data['warnings']), 'preview_url');
    }
});

scenario('tools.list_v060_tools', function () {
    $admin = tool_names('admin');
    foreach (['get_attribute_reference', 'get_page_css', 'set_page_css', 'restore_page_css', 'list_media', 'update_media'] as $name) {
        in_list($name, $admin);
    }
    $r = rpc('admin', 'tools/list');
    $by = [];
    foreach ($r->obj->result->tools as $tool) {
        $by[$tool->name] = $tool;
    }
    eq(['module'], $by['get_attribute_reference']->inputSchema->required);
    eq(['post_id', 'css'], $by['set_page_css']->inputSchema->required);
    eq(['landscape', 'portrait', 'square'], $by['list_media']->inputSchema->properties->orientation->enum);
    eq(['attachment_id'], $by['update_media']->inputSchema->required);
    ok(isset($by['get_design_example']->inputSchema->properties->count), 'example options in the schema');
});
