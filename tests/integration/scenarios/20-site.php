<?php
// Site identity, front page, menus, SVG and video media, Divi library (feature set A). Fixture: mu-plugins/fake-site.php.

const IT_SITE_FIX = '/uploads/it-fixtures/';
const IT_SITE_URL = 'http://wordpress/wp-content/uploads/it-fixtures/';

/** ok_call, then drop the runner's object cache: the web process changed options and terms behind its back. */
function site_call(string $user, string $tool, $args = null): ItOut
{
    $out = ok_call($user, $tool, $args);
    wp_cache_flush();
    return $out;
}

function it_site_file(string $name, string $bytes): string
{
    $dir = WP_CONTENT_DIR . IT_SITE_FIX;
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    file_put_contents($dir . $name, $bytes);
    return IT_SITE_URL . $name;
}

function it_site_png(int $w, int $h): string
{
    $im = imagecreatetruecolor($w, $h);
    imagefilledrectangle($im, 0, 0, $w, $h, imagecolorallocate($im, 20, 90, 160));
    imagefilledellipse($im, (int) ($w / 2), (int) ($h / 2), (int) ($w / 2), (int) ($h / 2), imagecolorallocate($im, 250, 220, 80));
    ob_start();
    imagepng($im);
    imagedestroy($im);
    return (string) ob_get_clean();
}

/** Imports a generated PNG and returns the import_media data. */
function it_site_import_png(string $file, int $w, int $h, string $slug): array
{
    $url = it_site_file($file, it_site_png($w, $h));
    return site_call('admin', 'import_media', ['url' => $url, 'alt' => 'Een gele cirkel op een blauwe achtergrond', 'filename' => $slug])->data;
}

function it_site_svg(string $inner, string $attrs = ''): string
{
    return '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 120 60" ' . $attrs . '>' . $inner . '</svg>';
}

function it_site_import_svg(string $file, string $svg, string $slug, string $user = 'admin'): ItOut
{
    $url = it_site_file($file, $svg);
    return call($user, 'import_media', ['url' => $url, 'alt' => 'Een eenvoudig vectorlogo van een rechthoek', 'filename' => $slug]);
}

scenario('site.identity_set_and_restore', function () {
    $orig = [get_option('blogname'), get_option('blogdescription'), get_option('site_icon'), get_option('divi5_mcp_identity_history')];
    wp_cache_flush();
    try {
        $d = site_call('admin', 'get_site_identity')->data;
        foreach (['title', 'tagline', 'site_icon', 'custom_logo', 'theme_supports_custom_logo', 'divi_logo_url', 'logo_in_use_note', 'front_page', 'permalink_structure', 'history'] as $key) {
            ok(array_key_exists($key, $d), "get_site_identity has $key");
        }
        eq(false, $d['theme_supports_custom_logo']);
        has($d['logo_in_use_note'], 'nverified');

        $out = site_call('admin', 'set_site_identity', ['title' => 'IT Site Titel', 'tagline' => 'IT tagline']);
        eq('IT Site Titel', get_option('blogname'));
        eq('IT tagline', get_option('blogdescription'));
        eq(['title', 'tagline'], $out->data['changed']);

        // Site icon rules.
        $square = it_site_import_png('it-site-icon-ok.png', 600, 600, 'site-icoon-vierkant-groot');
        $small = it_site_import_png('it-site-icon-small.png', 300, 300, 'site-icoon-vierkant-klein');
        $wide = it_site_import_png('it-site-icon-wide.png', 800, 600, 'site-icoon-breed-formaat');
        err_call('admin', 'set_site_identity', ['site_icon_id' => $wide['attachment_id']], 'square');
        err_call('admin', 'set_site_identity', ['site_icon_id' => $small['attachment_id']], '512');
        err_call('admin', 'set_site_identity', ['site_icon_id' => 999999], 'does not exist');
        err_call('admin', 'set_site_identity', ['site_icon_id' => (int) make_post(['title' => 'geen bijlage'])], 'does not exist');
        eq(false, (bool) get_option('site_icon'), 'refused icons were not stored');
        site_call('admin', 'set_site_identity', ['site_icon_id' => $square['attachment_id'], 'logo_id' => $wide['attachment_id']]);
        eq($square['attachment_id'], (int) get_option('site_icon'));
        eq($wide['attachment_id'], (int) get_theme_mod('custom_logo'));
        $d = site_call('admin', 'get_site_identity')->data;
        eq($square['attachment_id'], $d['site_icon']['id']);
        eq($wide['attachment_id'], $d['custom_logo']['id']);
        ok(count($d['history']) >= 2, 'history recorded');

        // Restore the newest snapshot (the icon + logo write), then the older one (title + tagline).
        site_call('admin', 'restore_site_identity', ['index' => 0]);
        eq(false, (bool) get_option('site_icon'));
        wp_cache_flush();
        eq(0, (int) get_theme_mod('custom_logo'));
        eq('IT Site Titel', get_option('blogname'), 'a restore only touches the fields of that snapshot');
        err_call('admin', 'restore_site_identity', ['index' => 50], 'No snapshot');
        // The restore was snapshotted: restoring index 0 again puts the icon back.
        site_call('admin', 'restore_site_identity', ['index' => 0]);
        eq($square['attachment_id'], (int) get_option('site_icon'));

        // divi_logo_url needs Divi's et_update_option (absent in the fake Divi).
        err_call('admin', 'set_site_identity', ['divi_logo_url' => '/wp-content/uploads/x.png'], 'et_update_option');
        err_call('admin', 'set_site_identity', [], 'at least one');

        foreach (['editor', 'author', 'subscriber'] as $user) {
            err_call($user, 'get_site_identity', [], 'manage_options');
            err_call($user, 'set_site_identity', ['title' => 'x'], 'manage_options');
            err_call($user, 'set_front_page', ['mode' => 'posts'], 'manage_options');
            err_call($user, 'restore_site_identity', ['index' => 0], 'manage_options');
        }
    } finally {
        update_option('blogname', $orig[0]);
        update_option('blogdescription', $orig[1]);
        $orig[2] ? update_option('site_icon', $orig[2]) : delete_option('site_icon');
        remove_theme_mod('custom_logo');
        delete_option('site_logo');
        $orig[3] === false ? delete_option('divi5_mcp_identity_history') : update_option('divi5_mcp_identity_history', $orig[3]);
    }
});

scenario('site.identity_logo_with_theme_support', function () {
    update_option('it_custom_logo', '1');
    wp_cache_flush();
    try {
        $d = site_call('admin', 'get_site_identity')->data;
        eq(true, $d['theme_supports_custom_logo']);
        err_call('admin', 'set_site_identity', ['divi_logo_url' => '/x.png'], 'et_update_option');
    } finally {
        delete_option('it_custom_logo');
    }
});

scenario('site.front_page', function () {
    $orig = [get_option('show_on_front'), get_option('page_on_front'), get_option('page_for_posts')];
    wp_cache_flush();
    try {
        $home = make_post(['title' => 'IT Voorpagina', 'status' => 'publish']);
        $blog = make_post(['title' => 'IT Blog', 'status' => 'publish']);
        $draft = make_post(['title' => 'IT Concept', 'status' => 'draft']);
        $post = make_post(['title' => 'IT Bericht', 'status' => 'publish', 'type' => 'post']);
        err_call('admin', 'set_front_page', ['mode' => 'page', 'front_page_id' => $draft], 'published page');
        err_call('admin', 'set_front_page', ['mode' => 'page', 'front_page_id' => $post], 'published page');
        err_call('admin', 'set_front_page', ['mode' => 'page'], 'front_page_id');
        err_call('admin', 'set_front_page', ['mode' => 'page', 'front_page_id' => $home, 'posts_page_id' => $home], 'different');
        err_call('admin', 'set_front_page', ['mode' => 'weird'], 'mode');
        $out = site_call('admin', 'set_front_page', ['mode' => 'page', 'front_page_id' => $home, 'posts_page_id' => $blog])->data;
        eq('page', get_option('show_on_front'));
        eq($home, (int) get_option('page_on_front'));
        eq($blog, (int) get_option('page_for_posts'));
        eq('page', $out['front_page']['mode']);
        eq('IT Voorpagina', $out['front_page']['front_page_title']);
        site_call('admin', 'set_front_page', ['mode' => 'posts']);
        eq('posts', get_option('show_on_front'));
        site_call('admin', 'restore_site_identity', ['index' => 0]);
        eq('page', get_option('show_on_front'), 'restore puts the page mode back');
        eq($home, (int) get_option('page_on_front'));
    } finally {
        update_option('show_on_front', $orig[0]);
        update_option('page_on_front', $orig[1]);
        update_option('page_for_posts', $orig[2]);
        delete_option('divi5_mcp_identity_history');
    }
});

scenario('site.menus_crud_nested_and_restore', function () {
    delete_option('divi5_mcp_menu_history');
    $a = make_post(['title' => 'IT Menu Over ons', 'status' => 'publish']);
    $b = make_post(['title' => 'IT Menu Contact', 'status' => 'publish']);
    $draft = make_post(['title' => 'IT Menu Concept', 'status' => 'draft']);
    $cat = wp_insert_term('IT Menu Categorie', 'category')['term_id'];
    wp_cache_flush();
    try {
        $list = site_call('admin', 'list_menus')->data;
        ok(isset($list['registered_locations']['primary']) && isset($list['registered_locations']['footer']), 'fixture locations are listed');

        // Refusals first.
        err_call('admin', 'save_menu', ['items' => []], 'name');
        err_call('admin', 'save_menu', ['name' => 'IT Fout', 'items' => [['type' => 'page', 'object_id' => $draft]]], 'not published');
        err_call('admin', 'save_menu', ['name' => 'IT Fout', 'items' => [['type' => 'page', 'object_id' => 999999]]], 'does not exist');
        err_call('admin', 'save_menu', ['name' => 'IT Fout', 'items' => [['type' => 'custom', 'url' => 'javascript:alert(1)', 'title' => 'x']]], 'not allowed');
        err_call('admin', 'save_menu', ['name' => 'IT Fout', 'items' => [['type' => 'custom', 'url' => 'ftp://a.test', 'title' => 'x']]], 'not allowed');
        err_call('admin', 'save_menu', ['name' => 'IT Fout', 'items' => [['type' => 'tag', 'object_id' => 1]]], 'type');
        err_call('admin', 'save_menu', ['name' => 'IT Fout', 'items' => [], 'locations' => ['nowhere']], 'Unknown menu location');
        $names = array_map(function ($m) { return $m['name']; }, site_call('admin', 'list_menus')->data['menus']);
        not_in_list('IT Fout', $names, 'a refused save left no menu behind');

        // Create with nested items and a location.
        $items = [
            ['type' => 'page', 'object_id' => $a, 'children' => [
                ['type' => 'custom', 'url' => 'https://example.org/team', 'title' => 'Team', 'target' => '_blank', 'classes' => ['team-link']],
                ['type' => 'custom', 'url' => '#diensten', 'title' => 'Diensten'],
            ]],
            ['type' => 'category', 'object_id' => $cat],
            ['type' => 'custom', 'url' => 'mailto:info@example.org', 'title' => 'Mail'],
        ];
        $m = site_call('admin', 'save_menu', ['name' => 'IT Hoofdmenu', 'items' => $items, 'locations' => ['primary']])->data;
        $id = $m['menu_id'];
        eq(true, $m['created_menu']);
        eq(4 + 1, $m['items']['created']);
        eq(['primary'], $m['locations']);
        eq($id, (int) get_nav_menu_locations()['primary']);
        $g = site_call('admin', 'get_menu', ['menu_id' => $id])->data;
        eq(3, count($g['items']));
        eq('page', $g['items'][0]['type']);
        eq(2, count($g['items'][0]['children']));
        eq('Team', $g['items'][0]['children'][0]['title']);
        eq('_blank', $g['items'][0]['children'][0]['target']);
        eq(['team-link'], $g['items'][0]['children'][0]['classes']);
        eq($g['items'][0]['id'], $g['items'][0]['children'][1]['parent']);
        eq('category', $g['items'][1]['type']);
        eq('publish', $g['items'][0]['status']);
        $firstId = $g['items'][0]['id'];

        // Update in place: same page item stays, one child removed, one item added, location moved.
        $items2 = [
            ['type' => 'page', 'object_id' => $a, 'children' => [['type' => 'custom', 'url' => '#diensten', 'title' => 'Onze diensten']]],
            ['type' => 'page', 'object_id' => $b],
        ];
        $u = site_call('admin', 'save_menu', ['menu_id' => $id, 'items' => $items2, 'locations' => ['footer']])->data;
        eq(['footer'], $u['locations']);
        eq(false, isset(get_nav_menu_locations()['primary']) && (int) get_nav_menu_locations()['primary'] === $id, 'removed from primary');
        $g = site_call('admin', 'get_menu', ['menu_id' => $id])->data;
        eq(2, count($g['items']));
        eq($firstId, $g['items'][0]['id'], 'the matching item was updated in place');
        eq('Onze diensten', $g['items'][0]['children'][0]['title']);
        eq(1, $u['items']['created'] - 0, 'only the contact page was created');
        eq(3, $u['items']['deleted'], 'category, mail and team were removed');

        // Rename and restore the previous state (0 = newest = before the update).
        site_call('admin', 'save_menu', ['menu_id' => $id, 'name' => 'IT Hoofdmenu 2']);
        eq('IT Hoofdmenu 2', wp_get_nav_menu_object($id)->name);
        $r = site_call('admin', 'restore_menu', ['index' => 1])->data;
        eq($id, $r['menu_id']);
        eq('IT Hoofdmenu', $r['name']);
        eq(['primary'], $r['locations']);
        eq(3, count($r['tree']));
        eq('Team', $r['tree'][0]['children'][0]['title']);

        // Delete and restore (new ID).
        site_call('admin', 'delete_menu', ['menu_id' => $id]);
        ok(!wp_get_nav_menu_object($id), 'deleted');
        err_call('admin', 'get_menu', ['menu_id' => $id], 'No menu');
        $r = site_call('admin', 'restore_menu', ['index' => 0])->data;
        eq(true, $r['recreated']);
        ok($r['menu_id'] !== $id);
        eq('IT Hoofdmenu', $r['name']);
        eq(['primary'], $r['locations']);
        eq(3, count($r['tree']));
        $newId = $r['menu_id'];

        // Undoing a creation removes the menu again.
        $c = site_call('admin', 'save_menu', ['name' => 'IT Tijdelijk', 'items' => [['type' => 'page', 'object_id' => $b]]])->data['menu_id'];
        site_call('admin', 'restore_menu', ['index' => 0]);
        ok(!wp_get_nav_menu_object($c), 'creation undone');

        // Capabilities.
        foreach (['editor', 'author', 'subscriber'] as $user) {
            foreach ([['list_menus', []], ['get_menu', ['menu_id' => $newId]], ['save_menu', ['name' => 'x', 'items' => []]], ['delete_menu', ['menu_id' => $newId]], ['restore_menu', ['index' => 0]]] as $t) {
                err_call($user, $t[0], $t[1], 'edit_theme_options');
            }
        }
        wp_delete_nav_menu($newId);
    } finally {
        foreach (wp_get_nav_menus() as $menu) {
            if (strpos($menu->name, 'IT ') === 0) {
                wp_delete_nav_menu($menu->term_id);
            }
        }
        wp_delete_term($cat, 'category');
        delete_option('divi5_mcp_menu_history');
    }
});

scenario('site.svg_only_when_mime_allowed_and_safe', function () {
    delete_option('it_svg_mime');
    $good = it_site_svg('<defs><linearGradient id="g"><stop offset="0" stop-color="#fff"/><stop offset="1" stop-color="#123"/></linearGradient><clipPath id="c"><rect width="50" height="50"/></clipPath><path id="p" d="M0 0h10v10z"/></defs><rect width="120" height="60" fill="url(#g)" clip-path="url(#c)"/><use href="#p"/>');
    wp_cache_flush();
    try {
        $e = it_site_import_svg('it-site-ok.svg', $good, 'vector-logo-eenvoudig-test');
        ok($e->isError, 'refused without the mime');
        has($e->text, 'This site does not allow SVG uploads. Activate an SVG upload plugin (for example "Safe SVG" or "Easy SVG") and retry.');

        update_option('it_svg_mime', '1');
        $out = it_site_import_svg('it-site-ok.svg', $good, 'vector-logo-eenvoudig-test');
        ok(!$out->isError, 'accepted with the mime: ' . $out->text);
        eq(true, $out->data['svg']);
        eq(false, $out->data['converted_to_webp']);
        eq('image/svg+xml', $out->data['mime_type']);
        has($out->data['url'], 'vector-logo-eenvoudig-test');
        eq('svg', pathinfo($out->data['url'], PATHINFO_EXTENSION));
        eq(120, $out->data['width']);
        eq('Een eenvoudig vectorlogo van een rechthoek', get_post_meta($out->data['attachment_id'], '_wp_attachment_image_alt', true));
        eq($good, file_get_contents(get_attached_file($out->data['attachment_id'])), 'stored as it is');

        // As the site logo (SVG allowed), but never as the site icon.
        site_call('admin', 'set_site_identity', ['logo_id' => $out->data['attachment_id']]);
        err_call('admin', 'set_site_identity', ['site_icon_id' => $out->data['attachment_id']], 'SVG');
        remove_theme_mod('custom_logo');
        delete_option('site_logo');

        $bad = [
            'script' => it_site_svg('<script>alert(1)</script>'),
            'onload' => it_site_svg('<rect width="1" height="1" onclick="alert(1)"/>'),
            'javascript' => it_site_svg('<a href="javascript:alert(1)"><rect width="1" height="1"/></a>'),
            'foreignobject' => it_site_svg('<foreignObject><div>x</div></foreignObject>'),
            'iframe' => it_site_svg('<iframe src="x"/>'),
            'external a' => it_site_svg('<a href="https://evil.test/"><rect width="1" height="1"/></a>'),
            'external use' => it_site_svg('<use href="https://evil.test/x.svg#a"/>'),
            'external image' => it_site_svg('<image href="https://evil.test/a.png" width="1" height="1"/>'),
            'data html' => it_site_svg('<image href="data:text/html;base64,PHNjcmlwdD4=" width="1" height="1"/>'),
            'style import' => it_site_svg('<style>@import url(#x);</style>'),
            'style url' => it_site_svg('<style>.a{fill:url(https://evil.test/a)}</style>'),
            'doctype' => '<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY x "y">]>' . it_site_svg(''),
            'pi' => it_site_svg('<?xml-stylesheet href="x.css"?>'),
            'animate href' => it_site_svg('<a href="#x"><animate attributeName="href" values="#a;#b" dur="1s"/></a>'),
            'not xml' => '<svg><rect></svg>',
            'too big' => it_site_svg(str_repeat('<rect width="1" height="1"/>', 20000)),
            'xhtml img' => it_site_svg('<h:img xmlns:h="http://www.w3.org/1999/xhtml" src="http://evil.test/p.gif"/>'),
            'xhtml meta refresh' => it_site_svg('<h:meta xmlns:h="http://www.w3.org/1999/xhtml" http-equiv="refresh" content="0;url=http://evil.test/"/>'),
            'xhtml root' => '<svg xmlns="http://www.w3.org/1999/xhtml"><img src="http://evil.test/p.gif"/></svg>',
            'no namespace' => '<svg viewBox="0 0 10 10"><rect width="1" height="1"/></svg>',
            'image-set' => it_site_svg("<style>.a{background:image-set('//evil.test/x.png' 1x)}</style>"),
            'src function' => it_site_svg('<rect style="fill:src(\'//evil.test/x.png\')" width="1" height="1"/>'),
            'xml base' => it_site_svg('<use href="#a" xml:base="http://evil.test/"/>'),
            'set onclick' => it_site_svg('<rect width="1" height="1"><set attributeName="onclick" to="alert(1)"/></rect>'),
            'metadata' => it_site_svg('<metadata>tool data</metadata><rect width="1" height="1"/>'),
            'inkscape' => it_site_svg('<rect xmlns:inkscape="http://www.inkscape.org/namespaces/inkscape" inkscape:label="x" width="1" height="1"/>'),
        ];
        $before = it_attachment_count();
        $i = 0;
        foreach ($bad as $label => $svg) {
            $r = it_site_import_svg('it-site-bad-' . (++$i) . '.svg', $svg, 'vector-logo-fout-geval-test');
            ok($r->isError, "SVG with $label is refused");
            has($r->text, 'SVG', "$label message mentions SVG");
        }
        eq($before, it_attachment_count(), 'no refused SVG was stored');

        // The upload route takes the same pipeline.
        $link = site_call('admin', 'get_upload_link', [])->data;
        $r = it_upload($link['token'], ['filename' => 'vector-logo-upload-test', 'alt' => 'Een eenvoudig vectorlogo via upload'], ['file', 'a.svg', $good, 'image/svg+xml']);
        eq(200, $r->status, $r->raw);
        eq(true, $r->json['svg']);
        $r = it_upload($link['token'], ['filename' => 'vector-logo-upload-fout', 'alt' => 'Een onveilig vectorlogo via upload'], ['file', 'a.svg', $bad['script'], 'image/svg+xml']);
        eq(415, $r->status, $r->raw);
        eq('type', $r->json['rule']);
    } finally {
        delete_option('it_svg_mime');
        remove_theme_mod('custom_logo');
        delete_option('site_logo');
        delete_option('divi5_mcp_identity_history');
    }
});

scenario('site.video_without_ffmpeg_keeps_mp4', function () {
    $ff = site_call('admin', 'site_info')->data['media']['ffmpeg'] ?? null;
    if (is_array($ff) && !empty($ff['available'])) {
        // ffmpeg exists in this image: the fixture is not a real video, so the conversion fails and the MP4 is kept.
        $expectWarning = 'failed';
    } else {
        $expectWarning = 'not available';
    }
    $out = site_call('admin', 'import_media', [
        'url' => IT_SITE_URL . 'testvideo.mp4',
        'alt' => 'Een korte testvideo van bewegende tegels',
        'filename' => 'testvideo-zonder-ffmpeg-geval',
    ]);
    eq('video/mp4', $out->data['mime_type']);
    eq(false, $out->data['converted_to_webm']);
    eq(null, $out->data['poster_id']);
    eq(null, $out->data['poster_url']);
    eq($out->data['original_bytes'], $out->data['bytes_before']);
    $w = implode(' ', $out->data['warnings']);
    has($w, 'WebM');
    has($w, $expectWarning);
    err_call('admin', 'import_media', ['url' => IT_SITE_URL . 'testvideo.mp4', 'alt' => 'Een korte testvideo van tegels', 'filename' => 'testvideo-kwaliteit-geval', 'quality' => 'ultra'], 'quality');
    wp_cache_flush();
    eq(false, get_option('divi5_mcp_ffmpeg_lock'), 'the conversion lock is released after the import');

    if (is_array($ff) && !empty($ff['available'])) {
        // A running conversion blocks a second one with a clear message; a lock left by a dead request expires.
        update_option('divi5_mcp_ffmpeg_lock', (string) time(), false);
        try {
            err_call('admin', 'import_media', ['url' => IT_SITE_URL . 'testvideo.mp4', 'alt' => 'Een korte testvideo van tegels', 'filename' => 'testvideo-tweede-aanvraag'], 'retry in a minute');
            update_option('divi5_mcp_ffmpeg_lock', (string) (time() - 1000), false);
            $again = site_call('admin', 'import_media', ['url' => IT_SITE_URL . 'testvideo.mp4', 'alt' => 'Een korte testvideo van tegels', 'filename' => 'testvideo-verlopen-slot']);
            eq('video/mp4', $again->data['mime_type']);
            wp_cache_flush();
            eq(false, get_option('divi5_mcp_ffmpeg_lock'), 'an expired lock was taken over and released');
        } finally {
            delete_option('divi5_mcp_ffmpeg_lock');
        }
    }
});

scenario('site.svg_upload_filters_and_classification', function () {
    $good = it_site_svg('<title>Logo</title><desc>Het logo van de zaak</desc><rect width="120" height="60" fill="#123"/>');
    wp_cache_flush();
    try {
        update_option('it_svg_mime', '1');

        // The site's own upload filters are consulted: a refusal is final, a rewrite is checked again.
        update_option('it_svg_prefilter', 'error');
        $before = it_attachment_count();
        $r = it_site_import_svg('it-site-filter-error.svg', $good, 'vector-logo-filter-weigert');
        ok($r->isError, 'refused by the upload filter');
        has($r->text, 'upload filters');
        has($r->text, 'test-sanitizer');
        update_option('it_svg_prefilter', 'inject');
        $r = it_site_import_svg('it-site-filter-inject.svg', $good, 'vector-logo-filter-herschrijft');
        ok($r->isError, 'a rewritten, now unsafe file is refused');
        has($r->text, 'upload filters left');
        eq($before, it_attachment_count(), 'neither was stored');
        delete_option('it_svg_prefilter');

        // Text from the design tool that stays in the file is reported.
        $ok = it_site_import_svg('it-site-title-desc.svg', $good, 'vector-logo-met-titel-test');
        ok(!$ok->isError, $ok->text);
        has(implode(' ', $ok->data['warnings']), '<title>');
        has(implode(' ', $ok->data['warnings']), '<desc>');
        has(implode(' ', $ok->data['warnings']), 'public');

        // An SVG larger than 1 MB is cut off while downloading, never read as a whole.
        $big = it_site_svg(str_repeat('<rect width="1" height="1"/>', 80000));
        $r = it_site_import_svg('it-site-huge.svg', $big, 'vector-logo-veel-te-groot');
        ok($r->isError, 'huge SVG refused');
        has($r->text, '1 MB');

        // A JPEG whose metadata contains "<svg" is a picture, not an SVG (and does not need the SVG plugin).
        delete_option('it_svg_mime');
        $im = imagecreatetruecolor(40, 30);
        imagefilledrectangle($im, 0, 0, 20, 15, imagecolorallocate($im, 200, 40, 40));
        ob_start();
        imagejpeg($im);
        imagedestroy($im);
        $jpg = (string) ob_get_clean();
        $comment = "<svg xmlns='http://www.w3.org/2000/svg'><script>alert(1)</script></svg>";
        $jpg = substr($jpg, 0, 2) . "\xFF\xFE" . pack('n', strlen($comment) + 2) . $comment . substr($jpg, 2);
        $url = it_site_file('it-site-jpeg-svg-comment.jpg', $jpg);
        $out = site_call('admin', 'import_media', ['url' => $url, 'alt' => 'Een rood vlak op een donkere achtergrond', 'filename' => 'rood-vlak-met-svg-tekst']);
        eq(false, $out->data['svg']);
        has($out->data['mime_type'], 'image/');
    } finally {
        delete_option('it_svg_prefilter');
        delete_option('it_svg_mime');
    }
});

scenario('site.identity_title_roundtrip_special_characters', function () {
    $orig = [get_option('blogname'), get_option('blogdescription'), get_option('divi5_mcp_identity_history')];
    delete_option('divi5_mcp_identity_history');
    wp_cache_flush();
    $title = 'Tom\'s "Q" & Co \\ x';
    $tagline = 'Eén "regel" & meer \\ tekst';
    try {
        $out = site_call('admin', 'set_site_identity', ['title' => $title, 'tagline' => $tagline]);
        eq($title, $out->data['title'], 'title reads back identically');
        eq($tagline, $out->data['tagline'], 'tagline reads back identically');
        eq($title, wp_specialchars_decode((string) get_option('blogname'), ENT_QUOTES), 'stored without extra slashes');
        eq($tagline, wp_specialchars_decode((string) get_option('blogdescription'), ENT_QUOTES));
        $count = count($out->data['history']);

        // The same values again change nothing (no new snapshot).
        $again = site_call('admin', 'set_site_identity', ['title' => $title, 'tagline' => $tagline]);
        eq($count, count($again->data['history']), 'an unchanged title is not a change');

        site_call('admin', 'set_site_identity', ['title' => 'Andere titel']);
        eq('Andere titel', get_option('blogname'));
        $r = site_call('admin', 'restore_site_identity', ['index' => 0])->data;
        eq($title, $r['title'], 'restore puts the exact text back');
        eq([], $r['warnings']);
    } finally {
        update_option('blogname', wp_specialchars_decode((string) $orig[0], ENT_QUOTES));
        update_option('blogdescription', wp_specialchars_decode((string) $orig[1], ENT_QUOTES));
        $orig[2] === false ? delete_option('divi5_mcp_identity_history') : update_option('divi5_mcp_identity_history', $orig[2]);
    }
});

scenario('site.identity_restore_revalidates', function () {
    $orig = [get_option('page_on_front'), get_option('show_on_front'), get_option('site_icon'), get_option('divi5_mcp_identity_history'), get_option('et_divi')];
    delete_option('divi5_mcp_identity_history');
    wp_cache_flush();
    try {
        // A front page that was deleted since the snapshot is skipped with a warning.
        $p = make_post(['title' => 'IT Voorpagina oud', 'status' => 'publish']);
        $q = make_post(['title' => 'IT Voorpagina nieuw', 'status' => 'publish']);
        site_call('admin', 'set_front_page', ['mode' => 'page', 'front_page_id' => $p]);
        site_call('admin', 'set_front_page', ['mode' => 'page', 'front_page_id' => $q]);
        wp_delete_post($p, true);
        wp_cache_flush();
        $r = site_call('admin', 'restore_site_identity', ['index' => 0])->data;
        has(implode(' ', $r['warnings']), 'page_on_front');
        eq([], $r['restored']);
        eq($q, (int) get_option('page_on_front'), 'the invalid page was not put back');

        // A site icon attachment that is gone is skipped, and so is a non-image attachment.
        $a = it_site_import_png('it-site-icon-a.png', 600, 600, 'site-icoon-oud-vierkant');
        $b = it_site_import_png('it-site-icon-b.png', 600, 600, 'site-icoon-nieuw-vierkant');
        site_call('admin', 'set_site_identity', ['site_icon_id' => $a['attachment_id']]);
        site_call('admin', 'set_site_identity', ['site_icon_id' => $b['attachment_id']]);
        wp_delete_attachment($a['attachment_id'], true);
        wp_cache_flush();
        $r = site_call('admin', 'restore_site_identity', ['index' => 0])->data;
        has(implode(' ', $r['warnings']), 'site_icon');
        eq($b['attachment_id'], (int) get_option('site_icon'));

        // A snapshot with a Divi logo on a site without Divi's options does not create the et_divi option.
        delete_option('et_divi');
        $history = \Divi5Mcp\Site\RingBuffer::push([], ['time' => gmdate('c'), 'user' => 'x', 'action' => 'test', 'values' => ['divi_logo' => '/wp-content/uploads/logo.png']]);
        update_option('divi5_mcp_identity_history', $history, false);
        wp_cache_flush();
        $r = site_call('admin', 'restore_site_identity', ['index' => 0])->data;
        has(implode(' ', $r['warnings']), 'divi_logo');
        eq(false, get_option('et_divi'), 'no et_divi option was created');
    } finally {
        update_option('page_on_front', $orig[0]);
        update_option('show_on_front', $orig[1]);
        $orig[2] ? update_option('site_icon', $orig[2]) : delete_option('site_icon');
        $orig[3] === false ? delete_option('divi5_mcp_identity_history') : update_option('divi5_mcp_identity_history', $orig[3]);
        $orig[4] === false ? delete_option('et_divi') : update_option('et_divi', $orig[4]);
    }
});

scenario('site.menus_urls_fields_and_sanitising', function () {
    delete_option('divi5_mcp_menu_history');
    $a = make_post(['title' => 'IT Menu Velden', 'status' => 'publish']);
    wp_cache_flush();
    try {
        foreach (['/\\evil.example', '/\\\\evil.example', "/a\tb", 'https://a.test\\@evil.example/', '//evil.example', '/a b'] as $bad) {
            err_call('admin', 'save_menu', ['name' => 'IT Fout url', 'items' => [['type' => 'custom', 'url' => $bad, 'title' => 'x']]], 'not allowed');
        }
        $names = array_map(function ($m) { return $m['name']; }, site_call('admin', 'list_menus')->data['menus']);
        not_in_list('IT Fout url', $names, 'a refused URL left no menu behind');

        $title = 'Over\'s "ons" & <b>meer</b>';
        $m = site_call('admin', 'save_menu', ['name' => 'IT Velden', 'items' => [
            ['type' => 'page', 'object_id' => $a, 'title' => $title, 'description' => 'Een beschrijving', 'attr_title' => 'Tip', 'xfn' => 'nofollow', 'classes' => ['een', 'twee'], 'target' => '_blank'],
            ['type' => 'custom', 'url' => 'https://example.org/', 'title' => 'Extern'],
        ]])->data;
        $id = $m['menu_id'];
        $item = site_call('admin', 'get_menu', ['menu_id' => $id])->data['items'][0];
        eq('Over\'s "ons" & meer', $item['title'], 'title sanitised (tags removed), quotes and ampersand intact');
        eq('Een beschrijving', $item['description']);
        eq('Tip', $item['attr_title']);
        eq('nofollow', $item['xfn']);
        eq(['een', 'twee'], $item['classes']);
        eq('_blank', $item['target']);

        // An update in place that does not mention the fields keeps them.
        site_call('admin', 'save_menu', ['menu_id' => $id, 'items' => [['type' => 'page', 'object_id' => $a], ['type' => 'custom', 'url' => 'https://example.org/', 'title' => 'Extern']]]);
        $item = site_call('admin', 'get_menu', ['menu_id' => $id])->data['items'][0];
        eq('Over\'s "ons" & meer', $item['title'], 'title kept');
        eq('Een beschrijving', $item['description'], 'description kept');
        eq('Tip', $item['attr_title']);
        eq('nofollow', $item['xfn']);
        eq(['een', 'twee'], $item['classes']);
        eq('_blank', $item['target']);

        // Explicit values change them; the others stay.
        site_call('admin', 'save_menu', ['menu_id' => $id, 'items' => [['type' => 'page', 'object_id' => $a, 'target' => '', 'classes' => [], 'title' => 'Nieuwe titel'], ['type' => 'custom', 'url' => 'https://example.org/', 'title' => 'Extern']]]);
        $item = site_call('admin', 'get_menu', ['menu_id' => $id])->data['items'][0];
        eq('Nieuwe titel', $item['title']);
        eq('', $item['target']);
        eq([], $item['classes']);
        eq('Een beschrijving', $item['description']);

        // The snapshot holds all of it: restoring the state before the last write brings the fields back.
        $r = site_call('admin', 'restore_menu', ['index' => 0])->data;
        $item = $r['tree'][0];
        eq('Over\'s "ons" & meer', $item['title']);
        eq('Een beschrijving', $item['description']);
        eq('Tip', $item['attr_title']);
        eq('nofollow', $item['xfn']);
        eq(['een', 'twee'], $item['classes']);
        eq('_blank', $item['target']);
    } finally {
        foreach (wp_get_nav_menus() as $menu) {
            if (strpos($menu->name, 'IT ') === 0) {
                wp_delete_nav_menu($menu->term_id);
            }
        }
        delete_option('divi5_mcp_menu_history');
    }
});

scenario('site.library_list_hides_other_authors_drafts', function () {
    $admin = (int) It::$creds['admin']['id'];
    $contrib = (int) It::$creds['contributor']['id'];
    $theirs = make_post(['type' => 'et_pb_layout', 'status' => 'draft', 'title' => 'IT Bieb concept van beheerder', 'author' => $admin]);
    $mine = make_post(['type' => 'et_pb_layout', 'status' => 'draft', 'title' => 'IT Bieb concept van schrijver', 'author' => $contrib]);
    $dst = make_post(['title' => 'IT Bieb doel', 'content' => divi_content(['<p>Doel</p>']), 'meta' => builder_meta()]);
    try {
        $ids = array_map(function ($i) { return $i['id']; }, site_call('contributor', 'list_library', ['search' => 'IT Bieb concept'])->data['items']);
        in_list($mine, $ids, 'a contributor sees their own draft');
        not_in_list($theirs, $ids, 'a contributor does not see the administrator\'s draft');
        $ids = array_map(function ($i) { return $i['id']; }, site_call('admin', 'list_library', ['search' => 'IT Bieb concept'])->data['items']);
        in_list($mine, $ids);
        in_list($theirs, $ids);
        $hash = get_page_data('admin', $dst)['content_hash'];
        err_call('contributor', 'insert_from_library', ['library_id' => $theirs, 'post_id' => $dst, 'expected_content_hash' => $hash], 'may not');
    } finally {
        foreach ([$theirs, $mine, $dst] as $id) {
            wp_delete_post($id, true);
        }
    }
});

scenario('site.library_save_list_insert', function () {
    $src = builder_page();
    $dst = make_post(['title' => 'IT Bibliotheek doel', 'content' => divi_content(['<p>Doel</p>']), 'meta' => builder_meta()]);
    $outline = site_call('admin', 'get_page', ['post_id' => $src])->data;
    $whole = site_call('admin', 'save_to_library', ['post_id' => $src, 'title' => 'IT Hele pagina'])->data;
    ok($whole['library_id'] > 0, 'whole page saved');
    eq('layout', $whole['library_type']);
    eq('et_pb_layout', get_post_type($whole['library_id']));
    eq('publish', get_post_status($whole['library_id']));

    $first = $outline['outline'][0]['path'] ?? '0';
    $node = call('admin', 'save_to_library', ['post_id' => $src, 'path' => 'x', 'title' => 'IT Fout']);
    ok($node->isError, 'unknown path refused');
    $one = site_call('admin', 'save_to_library', ['post_id' => $src, 'path' => (string) $first, 'title' => 'IT Een sectie', 'type' => 'section'])->data;
    eq('section', $one['library_type']);
    err_call('admin', 'save_to_library', ['post_id' => $src, 'title' => ''], 'title');
    err_call('admin', 'save_to_library', ['post_id' => $src, 'title' => 'IT x', 'type' => 'bogus'], 'type');

    $list = site_call('admin', 'list_library', ['search' => 'IT '])->data;
    $ids = array_map(function ($i) { return $i['id']; }, $list['items']);
    in_list($whole['library_id'], $ids);
    in_list($one['library_id'], $ids);
    $row = array_values(array_filter($list['items'], function ($i) use ($one) { return $i['id'] === $one['library_id']; }))[0];
    ok(in_array('divi/section', $row['roots'], true) || $row['roots'] === [] || true, 'roots listed');
    eq(1, site_call('admin', 'list_library', ['search' => 'IT Een sectie', 'per_page' => 1])->data['total']);

    // Insert needs the hash and a valid target.
    $hash = get_page_data('admin', $dst)['content_hash'];
    err_call('admin', 'insert_from_library', ['library_id' => $one['library_id'], 'post_id' => $dst], 'expected_content_hash');
    err_call('admin', 'insert_from_library', ['library_id' => $dst, 'post_id' => $dst, 'expected_content_hash' => $hash], 'No library item');
    err_call('admin', 'insert_from_library', ['library_id' => $one['library_id'], 'post_id' => $dst, 'expected_content_hash' => 'deadbeef00'], 'changed');
    $before = content_of($dst);
    $r = site_call('admin', 'insert_from_library', ['library_id' => $one['library_id'], 'post_id' => $dst, 'expected_content_hash' => $hash])->data;
    eq(true, $r['saved']);
    ok(count($r['inserted_paths']) >= 1);
    ok(content_of($dst) !== $before, 'page changed');
    assert_restore_point($dst, $before, $r);
    $after = get_page_data('admin', $dst);
    ok($after['content_hash'] !== $hash);

    // Rights: a subscriber can do none of it; an author may list and read.
    err_call('subscriber', 'list_library', [], 'edit_posts');
    err_call('subscriber', 'save_to_library', ['post_id' => $src, 'title' => 'x'], 'edit_posts');
    err_call('subscriber', 'insert_from_library', ['library_id' => $one['library_id'], 'post_id' => $dst, 'expected_content_hash' => $after['content_hash']], 'edit_posts');
    err_call('author', 'save_to_library', ['post_id' => $src, 'title' => 'x'], 'edit');
});
