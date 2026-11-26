<?php
// Site profile and import_media.

const IT_PHOTO = 'http://wordpress/wp-content/uploads/it-fixtures/testfoto.jpg';

scenario('site.profile', function () {
    delete_option('divi5_mcp_site_profile');
    try {
        $p = ok_call('admin', 'get_site_profile')->data;
        eq(get_bloginfo('name'), $p['brand'], 'brand falls back to the site title');
        eq(['brand'], $p['defaults_used']);
        eq(false, $p['brand_in_filenames']);
        eq(sanitize_title(get_bloginfo('name')), $p['brand_slug']);

        $set = ok_call('admin', 'set_site_profile', ['brand' => 'Voorbeeld Tegelwerken', 'primary_keyword' => 'tegelzetter', 'location' => 'Eindhoven', 'brand_in_filenames' => true])->data;
        eq('Voorbeeld Tegelwerken', $set['brand']);
        eq(true, $set['brand_in_filenames']);
        $p = ok_call('admin', 'get_site_profile')->data;
        eq('Voorbeeld Tegelwerken', $p['brand']);
        eq('voorbeeld-tegelwerken', $p['brand_slug']);
        eq('tegelzetter', $p['primary_keyword']);
        eq('Eindhoven', $p['location']);
        eq([], $p['defaults_used']);

        // Fields left out stay as they are.
        ok_call('admin', 'set_site_profile', ['location' => 'Veldhoven']);
        $p = ok_call('admin', 'get_site_profile')->data;
        eq('Veldhoven', $p['location']);
        eq('tegelzetter', $p['primary_keyword']);
        eq(true, $p['brand_in_filenames']);

        err_call('admin', 'set_site_profile', ['brand' => str_repeat('a', 81)], 'too long');
        err_call('admin', 'set_site_profile', ['brand_in_filenames' => 'misschien'], 'true or false');
        err_call('admin', 'set_site_profile', ['brand' => 123], 'must be text');
        err_call('admin', 'set_site_profile', [], 'Nothing to change');
        err_call('editor', 'set_site_profile', ['brand' => 'x'], 'manage_options');
        eq('Voorbeeld Tegelwerken', ok_call('editor', 'get_site_profile')->data['brand'], 'everyone with edit_posts may read it');
        eq('Veldhoven', ok_call('admin', 'get_site_profile')->data['location'], 'refused calls changed nothing');
    } finally {
        delete_option('divi5_mcp_site_profile');
    }
});

scenario('media.import_refusals_without_internet', function () {
    $alt = 'Blauwe vlakken met een gele ellips';
    $name = 'blauwe-vlakken-testfoto';
    $attachments = (int) it_wpdb()->get_var("SELECT COUNT(*) FROM " . it_wpdb()->posts . " WHERE post_type = 'attachment'");

    // URL rules: refused before anything is fetched.
    foreach ([
        'file:///etc/passwd' => 'http',
        'ftp://example.com/a.jpg' => 'http',
        'javascript:alert(1)' => 'complete',
        'dit is geen url' => 'complete',
        'http://localhost/a.jpg' => 'localhost',
        'http://localhost:8089/a.jpg' => 'localhost',
        'http://tegels.localhost/a.jpg' => 'localhost',
        'http://127.0.0.1/a.jpg' => 'private',
        'http://[::1]/a.jpg' => 'private',
        'http://10.1.2.3/a.jpg' => 'private',
        'http://192.168.1.1/a.jpg' => 'private',
        'http://169.254.169.254/latest/meta-data' => 'private',
        'http://user:geheim@example.com/a.jpg' => 'user name',
    ] as $url => $needle) {
        err_call('admin', 'import_media', ['url' => $url, 'alt' => $alt, 'filename' => $name], $needle);
    }
    // Other spellings of loopback (decimal, octal; a hex host would need a slow DNS lookup) are refused too, by the plugin or by WordPress's safe HTTP.
    foreach (['http://2130706433/a.jpg', 'http://0177.0.0.1/a.jpg'] as $url) {
        err_call('admin', 'import_media', ['url' => $url, 'alt' => $alt, 'filename' => $name]);
    }

    // File names must describe the picture.
    foreach (['image-1', 'foto', 'photo', 'image', '12345', 'dsc-0042', 'unsplash-download', 'berg', 'screenshot-final'] as $bad) {
        err_call('admin', 'import_media', ['url' => IT_PHOTO, 'alt' => $alt, 'filename' => $bad], 'filename');
    }
    err_call('admin', 'import_media', ['url' => IT_PHOTO, 'alt' => $alt], 'filename');
    // Alt text must be real.
    foreach (['', 'kort', '1234567'] as $badAlt) {
        err_call('admin', 'import_media', ['url' => IT_PHOTO, 'alt' => $badAlt, 'filename' => $name], 'alt');
    }
    err_call('admin', 'import_media', ['url' => IT_PHOTO, 'filename' => $name], 'alt');
    err_call('admin', 'import_media', ['url' => IT_PHOTO, 'alt' => 'blauwe vlakken testfoto', 'filename' => $name], 'repeat the file name');
    // max_width range.
    foreach ([100, 5000, 'abc'] as $width) {
        err_call('admin', 'import_media', ['url' => IT_PHOTO, 'alt' => $alt, 'filename' => $name, 'max_width' => $width], 'max_width');
    }
    // Capability: contributors cannot upload, subscribers see no tools.
    err_call('contributor', 'import_media', ['url' => IT_PHOTO, 'alt' => $alt, 'filename' => $name], 'upload_files');
    err_call('subscriber', 'import_media', ['url' => IT_PHOTO, 'alt' => $alt, 'filename' => $name]);

    eq($attachments, (int) it_wpdb()->get_var("SELECT COUNT(*) FROM " . it_wpdb()->posts . " WHERE post_type = 'attachment'"), 'no attachment was created');
});

// WordPress's safe-HTTP rules refuse hosts on private addresses, and the stack's web server is one. The fake-Divi mu-plugin
// allows exactly the host "wordpress" through the http_request_host_is_external filter (a WordPress hook, no plugin change),
// so the image generated by setup.php can be downloaded for a real end-to-end import.
scenario('media.import_local_image', function () {
    delete_option('divi5_mcp_site_profile');
    $out = ok_call('admin', 'import_media', ['url' => IT_PHOTO, 'alt' => 'Blauwe vlakken met een gele ellips', 'filename' => 'blauwe-vlakken-testfoto']);
    $d = $out->data;
    $id = $d['attachment_id'];
    ok($id > 0, 'attachment_id');
    eq('attachment', field_of($id, 'post_type'));
    eq('Blauwe vlakken met een gele ellips', meta_of($id, '_wp_attachment_image_alt'), 'alt stored');
    if ($d['converted_to_webp']) {
        eq('image/webp', $d['mime_type']);
        ok(preg_match('/^blauwe-vlakken-testfoto(-\d+)?\.webp$/', $d['filename_final']) === 1, 'descriptive file name, got ' . $d['filename_final']);
    }
    ok(strpos($d['url'], '/wp-content/uploads/') !== false && substr($d['url'], -strlen($d['filename_final'])) === $d['filename_final'], 'url points at the stored file');
    eq(1600, $d['width'], 'never enlarged beyond the source');
    ok($d['filesize'] > 0 && $d['original_bytes'] > 0, 'sizes');
    $file = get_attached_file($id);
    ok(is_file($file), 'file exists in uploads');
    $leftovers = glob(get_temp_dir() . 'blauwe-vlakken-testfoto*');
    eq([], $leftovers ?: [], 'no temporary files left behind');

    // A smaller max_width resizes down; the brand is appended only when the profile says so.
    $small = ok_call('admin', 'import_media', ['url' => IT_PHOTO, 'alt' => 'Blauwe vlakken met een gele ellips', 'filename' => 'kleine-testfoto-vlakken', 'max_width' => 800])->data;
    eq(800, $small['width']);
    ok($small['filesize'] < $d['original_bytes'], 'smaller file');
    try {
        ok_call('admin', 'set_site_profile', ['brand' => 'Tegelhuis', 'brand_in_filenames' => true]);
        $branded = ok_call('admin', 'import_media', ['url' => IT_PHOTO, 'alt' => 'Blauwe vlakken met een gele ellips', 'filename' => 'merkplaat-testfoto-vlakken'])->data;
        has($branded['filename_final'], 'tegelhuis', 'brand appended when brand_in_filenames is on');
    } finally {
        delete_option('divi5_mcp_site_profile');
    }

    // The imported URL can be used in a module and survives in the stored layout.
    $page = builder_page();
    $h = get_page_data('admin', $page)['content_hash'];
    ok_call('admin', 'insert_module', ['post_id' => $page, 'parent_path' => '0.0.0', 'node' => ['module' => 'divi/image', 'attrs' => ['image' => ['innerContent' => ['desktop' => ['value' => ['src' => $d['url'], 'alt' => 'Blauwe vlakken']]]]]], 'expected_content_hash' => $h]);
    has(content_of($page), $d['url'], 'the imported URL is in the stored content');

    // A URL that answers but is not an image is refused and leaves nothing behind.
    $before = (int) it_wpdb()->get_var("SELECT COUNT(*) FROM " . it_wpdb()->posts . " WHERE post_type = 'attachment'");
    err_call('admin', 'import_media', ['url' => 'http://wordpress/license.txt', 'alt' => 'Een licentietekst als afbeelding', 'filename' => 'licentie-tekstbestand-test']);
    eq($before, (int) it_wpdb()->get_var("SELECT COUNT(*) FROM " . it_wpdb()->posts . " WHERE post_type = 'attachment'"), 'refused download created no attachment');
    err_call('admin', 'import_media', ['url' => 'http://wordpress/wp-content/uploads/it-fixtures/bestaat-niet.jpg', 'alt' => 'Een afbeelding die niet bestaat', 'filename' => 'bestaat-niet-afbeelding']);
});
