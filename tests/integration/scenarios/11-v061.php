<?php
// 0.6.1 review fixes: SEO only for pages and posts, word_count thresholds, upload route needs the "pages" group,
// validator placeholders. (CSS payloads: 09-v060.php; WebP with EXIF: 09-upload.php.) Uses it_seo_layout / it_check_map
// from 08b-seo-audit.php and 08-seo.php, and it_upload from 09-upload.php.

/** A text module with exactly $n words, to add to it_seo_layout(). */
function it_words_module(int $n): array
{
    return ['module' => 'divi/text', 'attrs' => ['content' => ['innerContent' => ['desktop' => ['value' => '<p>' . trim(str_repeat('tegel ', $n)) . '</p>']]]]];
}

scenario('v061.seo_check_and_seo_tools_only_for_pages_and_posts', function () {
    // A library layout (post type et_pb_layout): no seo_check, no SEO next_step, and the SEO tools refuse it.
    $lib = ok_call('admin', 'create_page', ['title' => 'Bibliotheek lay-out', 'post_type' => 'et_pb_layout', 'layout' => it_seo_layout('Tegelzetter in Breda voor badkamer en keuken')]);
    ok(!isset($lib->data['seo_check']), 'no seo_check for a library layout');
    lacks((string) ($lib->data['next_step'] ?? ''), 'audit_seo', 'no audit_seo next_step for a library layout');
    $id = $lib->data['post_id'];
    $u = ok_call('admin', 'update_module', ['post_id' => $id, 'path' => '0.0.0.0', 'attrs' => ['content' => ['innerContent' => ['desktop' => ['value' => '<p>Korte tekst.</p>']]]], 'expected_content_hash' => $lib->data['content_hash']]);
    ok(!isset($u->data['seo_check']), 'update_module on a layout has no seo_check');
    lacks((string) ($u->data['next_step'] ?? ''), 'audit_seo');
    foreach (['audit_seo', 'get_seo', 'set_seo'] as $tool) {
        $args = ['post_id' => $id] + ($tool === 'set_seo' ? ['title' => 'Een titel van voldoende lengte voor de test'] : []);
        err_call('admin', $tool, $args, 'pages and posts only');
    }

    // A theme-builder layout made directly (header): the same.
    $header = make_post(['type' => 'et_header_layout', 'status' => 'publish', 'content' => divi_content(), 'meta' => builder_meta(), 'title' => 'Kop']);
    err_call('admin', 'audit_seo', ['post_id' => $header], 'pages and posts only');

    // Pages and posts keep everything.
    $page = ok_call('admin', 'create_page', ['title' => 'Gewone pagina', 'layout' => it_seo_layout('Tegelzetter in Breda voor badkamer en keuken')]);
    ok(isset($page->data['seo_check']), 'seo_check on a page');
    has($page->data['next_step'], 'audit_seo');
    $post = ok_call('admin', 'create_page', ['title' => 'Gewoon bericht', 'post_type' => 'post', 'layout' => it_seo_layout('Tegelzetter in Breda voor badkamer en keuken')]);
    ok(isset($post->data['seo_check']), 'seo_check on a post');
    ok(isset(ok_call('admin', 'audit_seo', ['post_id' => $post->data['post_id']])->data['checks']), 'audit_seo works on a post');
});

scenario('v061.word_count_warns_between_half_and_the_minimum', function () {
    $status = function (int $words, ?string $type = null): string {
        $created = ok_call('admin', 'create_page', ['title' => 'Woorden ' . $words, 'layout' => it_seo_layout('Tegelzetter in Breda voor badkamer en keuken', [it_words_module($words)])]);
        $args = ['post_id' => $created->data['post_id']] + ($type !== null ? ['page_type' => $type] : []);
        return it_check_map(ok_call('admin', 'audit_seo', $args)->data)['word_count']['status'];
    };
    eq('fail', $status(60), 'about 75 words on a page is below half of 300');
    eq('warn', $status(200), 'about 215 words on a page: warn, not fail');
    eq('warn', $status(60, 'contact'), 'about 75 words on a contact page (minimum 100): warn');
    eq('fail', $status(20, 'contact'), 'about 35 words on a contact page: below half of 100');
    eq('fail', $status(250, 'service'), 'a service page keeps the hard minimum of 400');
});

scenario('v061.upload_route_needs_the_pages_group', function () {
    $link = it_upload_link();
    $groups = get_option('divi5_mcp_groups', []);
    update_option('divi5_mcp_groups', array_merge(is_array($groups) ? $groups : [], ['pages' => false]));
    try {
        $r = it_upload($link['token'], ['filename' => 'groep-uit-testfoto', 'alt' => 'Een blauw vlak als testbeeld'], ['file', 'a.jpg', it_test_jpeg(400, 300), 'image/jpeg']);
        eq(403, $r->status, 'refused while the pages group is off: ' . $r->raw);
        has($r->raw, 'switched off');
    } finally {
        update_option('divi5_mcp_groups', is_array($groups) ? $groups : []);
    }
    $r = it_upload($link['token'], ['filename' => 'groep-aan-testfoto', 'alt' => 'Een blauw vlak als testbeeld'], ['file', 'a.jpg', it_test_jpeg(400, 300), 'image/jpeg']);
    eq(200, $r->status, 'works again, and the refused call did not use the link up: ' . $r->raw);
    // A route that only mentions the upload path in its query string is not the upload route.
    $other = it_http('POST', '/wp-json/divi5-mcp/v1/mcp?x=divi5-mcp/v1/upload', '{}', ['Content-Type: application/json']);
    ok($other->status >= 400, 'the mcp route is still protected');
});

scenario('v061.validator_placeholders', function () {
    $text = function (string $html): array {
        return [['module' => 'divi/section', 'children' => [['module' => 'divi/row', 'children' => [['module' => 'divi/column', 'children' => [
            ['module' => 'divi/text', 'attrs' => ['content' => ['innerContent' => ['desktop' => ['value' => $html]]]]],
        ]]]]]]];
    };
    $errors = function (string $html) use ($text): string {
        return implode(' ', ok_call('admin', 'validate_layout', ['layout' => $text($html)])->data['errors']);
    };
    has($errors('<h2>REPLACE: heading</h2>'), 'REPLACE:');
    has($errors('REPLACE: just text'), 'REPLACE:');
    has($errors('<a href="https://example.com/x">link</a>'), 'example.com');
    eq('', $errors('<p>Bezoek example.com voor een voorbeeld, of mail info@example.com.</p>'), 'example.com in ordinary text is fine');
    eq('', $errors('<p>Wij vervangen oude tegels door nieuwe.</p>'));
});

// 0.6.2: newlines in page CSS are normalised before the checks, and what is stored is what was checked.
scenario('v062.css_bare_cr_is_refused_and_crlf_is_stored_as_lf', function () {
    $id = builder_page();
    ok_call('admin', 'set_page_css', ['post_id' => $id, 'css' => '.keep { color: red }']);
    foreach ([
        'bare CR' => "a{content:\"A\rB\" /* \" ; background:url(//evil.test/x); */}",
        'CRLF' => "a{content:\"A\r\nB\" /* \" ; background:url(//evil.test/x); */}",
        'form feed' => "a{content:\"A\fB\" /* \" ; background:url(//evil.test/x); */}",
    ] as $name => $css) {
        $e = err_call('admin', 'set_page_css', ['post_id' => $id, 'css' => $css], 'rule "string"');
        has($e->text, 'Nothing was stored', $name);
        eq('.keep { color: red }', meta_of($id, '_et_pb_custom_css'), "$name: the stored css is unchanged");
    }
    err_call('admin', 'set_page_css', ['post_id' => $id, 'css' => 'a{background:attr(data-x url)}'], 'rule "function"');
    err_call('admin', 'set_page_css', ['post_id' => $id, 'css' => 'a{background:url(x"y)}'], 'rule "url_unsafe"');
    eq('.keep { color: red }', meta_of($id, '_et_pb_custom_css'));

    ok_call('admin', 'set_page_css', ['post_id' => $id, 'css' => "/* a */\r\n.a {\r\n  color: red;\r\n}\r\n\r\n.b { top: 0 }\r\n"]);
    // v0.6.4: the leading comment is removed on save (replaced by a space, then trimmed)
    eq(".a {\n  color: red;\n}\n\n.b { top: 0 }", meta_of($id, '_et_pb_custom_css'), 'CRLF is stored as LF');
});
