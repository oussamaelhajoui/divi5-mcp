<?php
// 0.11.0 B1: site code snippets (head, body_open, footer) printed on the front end only, typed shortcuts, snapshots.

function it_site_code_reset(): void
{
    delete_option('divi5_mcp_site_code_snapshots');
    update_option('divi5_mcp_site_code', [], true);
}

function it_path_of(int $id): string
{
    $link = (string) get_permalink($id);
    return (string) parse_url($link, PHP_URL_PATH) . (parse_url($link, PHP_URL_QUERY) ? '?' . parse_url($link, PHP_URL_QUERY) : '');
}

scenario('site_code.write_output_and_restore', function () {
    it_site_code_reset();
    try {
        in_list('set_site_code', tool_names('admin'));
        err_call('editor', 'list_site_code', null, 'manage_options');
        err_call('admin', 'set_site_code', ['content' => '<?php echo 1; ?>'], 'PHP');
        err_call('admin', 'set_site_code', ['content' => '<div>x</div>'], 'not allowed');
        err_call('admin', 'set_site_code', ['content' => str_repeat('<meta name="a" content="b">', 800)], '20 KB');
        err_call('admin', 'set_site_code', ['content' => '<meta name="a">', 'location' => 'sidebar'], 'location');

        $dry = ok_call('admin', 'set_site_code', ['label' => 'Head marker', 'content' => '<meta name="it-head-marker" content="1">', 'dry_run' => true])->data;
        eq(true, $dry['dry_run']);
        eq([], get_option('divi5_mcp_site_code'), 'dry run stores nothing');

        $page = make_post(['title' => 'IT site code page', 'status' => 'publish', 'content' => divi_content(['<p>Site code</p>'])]);
        $other = make_post(['title' => 'IT site code other', 'status' => 'publish', 'content' => divi_content(['<p>Other</p>'])]);
        $h = ok_call('admin', 'list_site_code')->data['hash'];
        $a = ok_call('admin', 'set_site_code', ['label' => 'Head marker', 'content' => '<meta name="it-head-marker" content="1">', 'expected_hash' => $h])->data;
        eq('created', $a['action']);
        eq('head-marker', $a['snippet']['id']);
        err_call('admin', 'set_site_code', ['label' => 'x', 'content' => '<meta name="x">', 'expected_hash' => $h], 'changed since');
        ok_call('admin', 'set_site_code', ['label' => 'Body marker', 'location' => 'body_open', 'content' => '<noscript><img src="https://example.org/p.gif" alt=""></noscript>']);
        ok_call('admin', 'set_site_code', ['label' => 'Footer marker', 'location' => 'footer', 'scope' => [$page], 'content' => '<script>window.itFooterMarker = 1;</script>']);

        $html = it_http('GET', it_path_of($page))->raw;
        $headEnd = stripos($html, '</head>');
        $bodyAt = stripos($html, '<body');
        $marker = strpos($html, 'it-head-marker');
        ok($marker !== false && $marker < $headEnd, 'head snippet inside <head>');
        $img = strpos($html, 'example.org/p.gif');
        ok($img !== false && $img > $bodyAt, 'body_open snippet after <body>');
        $foot = strpos($html, 'itFooterMarker');
        ok($foot !== false && $foot > $img && $foot < strripos($html, '</body>'), 'footer snippet before </body>');
        $otherHtml = it_http('GET', it_path_of($other))->raw;
        has($otherHtml, 'it-head-marker', 'site-wide snippet on another page');
        lacks($otherHtml, 'itFooterMarker', 'scoped snippet only on its page');

        // Never outside a normal front-end view.
        lacks(it_http('GET', '/wp-login.php')->raw, 'it-head-marker', 'not on the login page');
        lacks(it_http('GET', '/feed/')->raw, 'it-head-marker', 'not in feeds');
        lacks(it_http('GET', it_path_of($page) . '?et_fb=1')->raw, 'it-head-marker', 'not in the Divi builder');
        lacks(it_http('GET', '/wp-json/')->raw, 'it-head-marker', 'not on REST');

        eq(3, ok_call('admin', 'site_info')->data['site_code']['active_snippets'], 'site_info counts the active snippets');

        // Disable, remove, restore.
        ok_call('admin', 'set_site_code', ['id' => 'head-marker', 'enabled' => false]);
        lacks(it_http('GET', it_path_of($page))->raw, 'it-head-marker', 'a disabled snippet is not printed');
        $list = ok_call('admin', 'list_site_code')->data;
        eq(2, $list['active']);
        ok(count($list['snapshots']) === 4, 'one snapshot per write');
        $rm = ok_call('admin', 'remove_site_code', ['id' => 'footer-marker'])->data;
        eq('footer-marker', $rm['removed']['id']);
        lacks(it_http('GET', it_path_of($page))->raw, 'itFooterMarker', 'removed');
        ok_call('admin', 'restore_site_code', ['index' => 0]);
        has(it_http('GET', it_path_of($page))->raw, 'itFooterMarker', 'restore brings the snippet back');
        err_call('admin', 'restore_site_code', ['index' => 99], 'No site code snapshot');
    } finally {
        it_site_code_reset();
    }
});

scenario('site_code.typed_shortcuts', function () {
    it_site_code_reset();
    try {
        $att = it_make_image('it-sc-hero', 1600, 800, 'Hero voor preload');
        $url = (string) wp_get_attachment_url($att);
        $page = make_post(['title' => 'IT preload page', 'status' => 'publish', 'content' => divi_content(['<p><img src="' . $url . '" width="1600" height="800" alt="x"></p>'])]);
        $p = ok_call('admin', 'set_site_code', ['preload_image' => ['post_id' => $page]])->data;
        eq('preload-image-' . $page, $p['snippet']['id']);
        eq([$page], $p['snippet']['scope']);
        eq($att, $p['lcp_candidate']['attachment_id']);
        has($p['snippet']['content'], 'rel="preload" as="image"');
        has($p['snippet']['content'], 'fetchpriority="high"');
        has($p['snippet']['content'], 'imagesrcset=');
        $html = it_http('GET', it_path_of($page))->raw;
        $pre = strpos($html, 'rel="preload" as="image" href="' . $url . '"');
        ok($pre !== false && $pre < stripos($html, '</head>'), 'preload in the head');

        $empty = make_post(['title' => 'IT no image', 'status' => 'publish', 'content' => divi_content(['<p>Geen beeld</p>'])]);
        err_call('admin', 'set_site_code', ['preload_image' => ['post_id' => $empty]], 'nothing to preload');

        ok_call('admin', 'set_site_code', ['preconnect' => ['origin' => 'https://fonts.gstatic.com/']]);
        err_call('admin', 'set_site_code', ['preconnect' => ['origin' => 'https://fonts.gstatic.com/css']], 'scheme and host');
        has(it_http('GET', '/')->raw, '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>');

        has(it_http('GET', '/')->raw, 'user-scalable=0', "the stand-in Divi viewport meta is printed before");
        $v = ok_call('admin', 'set_site_code', ['viewport_zoom' => true])->data;
        eq(true, $v['divi_viewport_meta_action']);
        $home = it_http('GET', '/')->raw;
        lacks($home, 'user-scalable=0', "Divi's non-zoomable viewport meta is gone");
        has($home, '<meta name="viewport" content="width=device-width, initial-scale=1">');
        err_call('admin', 'set_site_code', ['id' => 'other-vp', 'viewport_zoom' => true], 'already a viewport_zoom');
        err_call('admin', 'set_site_code', ['content' => '<meta name="a">', 'preconnect' => ['origin' => 'https://a.test']], 'only one');
    } finally {
        it_site_code_reset();
    }
});
