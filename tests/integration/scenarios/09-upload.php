<?php
// get_upload_link and the one-time upload route (multipart, token in a header, no cookie, no application password).

const IT_UPLOAD_PATH = '/wp-json/divi5-mcp/v1/upload';

/**
 * POSTs multipart form data. $fields are text fields; $file is [fieldName, fileName, bytes, contentType] or null.
 * $token goes in the X-Divi5-Upload-Token header (null = no header). No cookie, no Authorization header.
 */
function it_upload(?string $token, array $fields, ?array $file, string $query = ''): ItResp
{
    $boundary = '----it' . bin2hex(random_bytes(8));
    $body = '';
    foreach ($fields as $name => $value) {
        $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$name\"\r\n\r\n$value\r\n";
    }
    if ($file !== null) {
        $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"{$file[0]}\"; filename=\"{$file[1]}\"\r\nContent-Type: {$file[3]}\r\n\r\n{$file[2]}\r\n";
    }
    $body .= "--$boundary--\r\n";
    $headers = ['Content-Type: multipart/form-data; boundary=' . $boundary];
    if ($token !== null) {
        $headers[] = 'X-Divi5-Upload-Token: ' . $token;
    }
    return it_http('POST', IT_UPLOAD_PATH . $query, $body, $headers);
}

function it_test_jpeg(int $w = 1600, int $h = 700): string
{
    $im = imagecreatetruecolor($w, $h);
    imagefilledrectangle($im, 0, 0, $w, $h, imagecolorallocate($im, 30, 120, 200));
    imagefilledellipse($im, (int) ($w / 2), (int) ($h / 2), (int) ($w / 3), (int) ($h / 3), imagecolorallocate($im, 240, 200, 60));
    ob_start();
    imagejpeg($im, null, 85);
    imagedestroy($im);
    return (string) ob_get_clean();
}

function it_upload_link(string $user = 'admin', array $args = []): array
{
    return ok_call($user, 'get_upload_link', $args)->data;
}

function it_upload_row(string $token): ?array
{
    wp_cache_flush(); // the web process changed it; this process must not answer from its own cache
    return \Divi5Mcp\Wp\TempStore::get(\Divi5Mcp\Mcp\UploadToken::key(\Divi5Mcp\Mcp\UploadToken::hash($token))) ?: null;
}

scenario('upload.link_and_happy_path', function () {
    $link = it_upload_link('admin', ['max_files' => 5, 'ttl_minutes' => 10]);
    eq('X-Divi5-Upload-Token', $link['token_header']);
    eq(1, preg_match('/^[0-9a-f]{64}$/', $link['token']));
    eq(5, $link['remaining']);
    ok(strpos($link['upload_url'], '/wp-json/divi5-mcp/v1/upload') !== false);
    lacks($link['upload_url'], $link['token'], 'the token is not in the url');
    ok(strtotime($link['expires_at']) > time() + 8 * 60 && strtotime($link['expires_at']) <= time() + 10 * 60 + 5, 'expires in about 10 minutes');
    has($link['example_curl'], 'X-Divi5-Upload-Token: ' . $link['token']);
    has($link['example_curl'], '-F "file=@');
    has($link['example_powershell'], 'curl.exe');
    has($link['note'], 'should not be shared');
    foreach (['file', 'filename', 'alt', 'title', 'caption', 'max_width'] as $field) {
        ok(isset($link['fields'][$field]), "field $field documented");
    }
    // Only the hash is stored.
    $stored = it_upload_row($link['token']);
    ok($stored !== null, 'record stored under the hash');
    eq(hash('sha256', $link['token']), $stored['hash']);
    eq(5, $stored['remaining']);
    eq((int) It::$creds['admin']['id'], (int) $stored['user_id']);
    eq(false, \Divi5Mcp\Wp\TempStore::get('divi5_mcp_up_' . substr($link['token'], 0, 16)), 'not stored under the token itself');

    // A JPEG becomes a stored WebP with alt and a descriptive name; no cookie, no Authorization, a junk _wpnonce is ignored.
    $r = it_upload($link['token'], ['filename' => 'oranje-upload-testfoto', 'alt' => 'Een gele ellips op een blauwe achtergrond', 'title' => 'Upload testfoto', 'caption' => 'Bijschrift'], ['file', 'foto.jpg', it_test_jpeg(), 'image/jpeg'], '?_wpnonce=garbage');
    eq(200, $r->status, 'upload ok: ' . $r->raw);
    $d = $r->json;
    ok($d['attachment_id'] > 0);
    eq(4, $d['remaining']);
    $id = $d['attachment_id'];
    eq('attachment', field_of($id, 'post_type'));
    eq('Een gele ellips op een blauwe achtergrond', meta_of($id, '_wp_attachment_image_alt'));
    eq('Upload testfoto', field_of($id, 'post_title'));
    eq('Bijschrift', field_of($id, 'post_excerpt'));
    eq((int) It::$creds['admin']['id'], (int) field_of($id, 'post_author'), 'stored as the user who requested the link');
    if ($d['converted_to_webp']) {
        eq('image/webp', $d['mime_type']);
        ok(preg_match('/^oranje-upload-testfoto(-\d+)?\.webp$/', $d['filename_final']) === 1, 'descriptive name, got ' . $d['filename_final']);
    }
    ok(is_file(get_attached_file($id)), 'file in uploads');
    $h = strtolower(implode(' ', array_keys($r->headers)) . ' ' . ($r->headers['cache-control'] ?? ''));
    has($h, 'no-store', 'not cacheable');
    eq([], glob(get_temp_dir() . 'oranje-upload-testfoto*') ?: [], 'no temporary files left');
    eq(4, it_upload_row($link['token'])['remaining']);
});

scenario('upload.webp_that_fits_is_kept_byte_identical', function () {
    if (!function_exists('imagewebp')) {
        return;
    }
    $link = it_upload_link();
    $im = imagecreatetruecolor(900, 500);
    imagefilledrectangle($im, 0, 0, 900, 500, imagecolorallocate($im, 10, 160, 90));
    ob_start();
    imagewebp($im, null, 80);
    $webp = (string) ob_get_clean();
    imagedestroy($im);
    $r = it_upload($link['token'], ['filename' => 'groene-webp-testfoto', 'alt' => 'Een egaal groen vlak als testbeeld'], ['file', 'x.webp', $webp, 'image/webp']);
    eq(200, $r->status, $r->raw);
    $path = get_attached_file($r->json['attachment_id']);
    eq(md5($webp), md5_file($path), 'the bytes were not re-encoded');
    eq('image/webp', $r->json['mime_type']);
    eq(true, $r->json['metadata_stripped'], 'a WebP without metadata is reported as clean');
    eq(900, $r->json['width']);
    // A WebP wider than max_width is resized.
    $small = it_upload($link['token'], ['filename' => 'groene-webp-verkleind', 'alt' => 'Een egaal groen vlak als testbeeld', 'max_width' => '320'], ['file', 'x.webp', $webp, 'image/webp']);
    eq(200, $small->status, $small->raw);
    eq(320, $small->json['width']);
    // A broken WebP is refused.
    $bad = it_upload($link['token'], ['filename' => 'kapotte-webp-testfoto', 'alt' => 'Een kapot bestand als testbeeld'], ['file', 'x.webp', 'RIFF' . str_repeat('x', 40) . 'WEBP', 'image/webp']);
    ok($bad->status >= 400 && $bad->status < 500, 'broken webp refused: ' . $bad->raw);
});

/** Adds an EXIF chunk (with a recognisable marker) to a WebP made by GD: VP8X with the EXIF flag, image chunk(s), EXIF. */
function it_webp_with_exif(string $webp, string $marker): string
{
    $chunk = static function (string $fourcc, string $payload): string {
        return $fourcc . pack('V', strlen($payload)) . $payload . (strlen($payload) % 2 === 1 ? "\0" : '');
    };
    $rest = substr($webp, 12);
    if (substr($rest, 0, 4) === 'VP8X') {
        $size = unpack('V', substr($rest, 4, 4))[1];
        $payload = substr($rest, 8, $size);
        $payload[0] = chr(ord($payload[0]) | 0x08);
        $rest = $chunk('VP8X', $payload) . substr($rest, 8 + $size + ($size % 2));
    } else {
        $info = getimagesizefromstring($webp);
        $w = $info[0] - 1;
        $h = $info[1] - 1;
        $vp8x = chr(0x08) . "\0\0\0" . substr(pack('V', $w), 0, 3) . substr(pack('V', $h), 0, 3);
        $rest = $chunk('VP8X', $vp8x) . $rest;
    }
    $body = 'WEBP' . $rest . $chunk('EXIF', "Exif\0\0" . $marker);
    return 'RIFF' . pack('V', strlen($body)) . $body;
}

scenario('upload.webp_with_exif_is_reencoded_and_stripped', function () {
    if (!function_exists('imagewebp')) {
        return;
    }
    $link = it_upload_link();
    $im = imagecreatetruecolor(900, 500);
    imagefilledrectangle($im, 0, 0, 900, 500, imagecolorallocate($im, 90, 60, 160));
    ob_start();
    imagewebp($im, null, 80);
    $plain = (string) ob_get_clean();
    imagedestroy($im);
    $marker = 'GPS-TEST-MARKER-51.5N';
    $tagged = it_webp_with_exif($plain, $marker);
    ok(strpos($tagged, $marker) !== false, 'the test file carries the marker');
    $r = it_upload($link['token'], ['filename' => 'webp-met-exif-testfoto', 'alt' => 'Een paars vlak als testbeeld'], ['file', 'x.webp', $tagged, 'image/webp']);
    eq(200, $r->status, $r->raw);
    $path = get_attached_file($r->json['attachment_id']);
    ok(md5_file($path) !== md5($tagged), 'the file was re-encoded, not kept');
    ok(strpos((string) file_get_contents($path), $marker) === false, 'the EXIF data is gone from the stored file');
    eq(true, $r->json['metadata_stripped']);
    eq('image/webp', $r->json['mime_type']);
    eq(true, $r->json['converted_to_webp']);
    eq(900, $r->json['width']);
});

scenario('upload.token_rules', function () {
    $good = it_upload_link('admin', ['max_files' => 2]);
    $fields = ['filename' => 'token-regels-testfoto', 'alt' => 'Een blauw vlak als testbeeld'];
    $file = ['file', 'a.jpg', it_test_jpeg(400, 300), 'image/jpeg'];

    foreach (['no header' => null, 'junk' => 'abc', 'unknown' => str_repeat('a', 64), 'upper' => strtoupper($good['token'])] as $name => $token) {
        $r = it_upload($token, $fields, $file);
        eq(401, $r->status, "$name: " . $r->raw);
        lacks($r->raw, 'exist', "$name: never says whether the token ever existed");
    }
    $one = it_upload($good['token'], $fields, $file);
    eq(200, $one->status, $one->raw);
    eq(1, $one->json['remaining']);
    $two = it_upload($good['token'], $fields, $file);
    eq(200, $two->status, $two->raw);
    eq(0, $two->json['remaining']);
    $three = it_upload($good['token'], $fields, $file);
    eq(401, $three->status, 'the third upload of a 2-file link is refused');
    eq(0, it_upload_row($good['token'])['remaining']);
    // The same answer for an exhausted, an unknown and a malformed token.
    eq(it_upload($str = str_repeat('b', 64), $fields, $file)->raw, $three->raw);

    // Expired.
    $exp = it_upload_link();
    $record = it_upload_row($exp['token']);
    $record['expires'] = time() - 5;
    \Divi5Mcp\Wp\TempStore::set(\Divi5Mcp\Mcp\UploadToken::key($record['hash']), $record, 600);
    eq(401, it_upload($exp['token'], $fields, $file)->status, 'expired');

    // The user lost the capability after asking for the link.
    $link = it_upload_link('author');
    $user = new WP_User((int) It::$creds['author']['id']);
    $user->add_cap('upload_files', false);
    try {
        clean_user_cache($user->ID);
        $r = it_upload($link['token'], $fields, $file);
        ok($r->status === 403 || $r->status === 401, 'refused without the capability: ' . $r->status . ' ' . $r->raw);
    } finally {
        $user->remove_cap('upload_files');
        clean_user_cache($user->ID);
    }
    // And it works again once the user may upload.
    eq(200, it_upload($link['token'], $fields, $file)->status);

    // Argument limits and who may ask.
    err_call('admin', 'get_upload_link', ['max_files' => 0], 'from 1 to 200');
    err_call('admin', 'get_upload_link', ['max_files' => 201], 'from 1 to 200');
    err_call('admin', 'get_upload_link', ['ttl_minutes' => 4], 'from 5 to 120');
    err_call('admin', 'get_upload_link', ['ttl_minutes' => 121], 'from 5 to 120');
    err_call('subscriber', 'get_upload_link', []);
    err_call('contributor', 'get_upload_link', [], 'upload_files');
    in_list('get_upload_link', tool_names('author'));
    not_in_list('get_upload_link', tool_names('contributor'));
});

scenario('upload.refusals_use_the_import_rules', function () {
    $link = it_upload_link('admin', ['max_files' => 20]);
    $jpg = ['file', 'a.jpg', it_test_jpeg(400, 300), 'image/jpeg'];
    $good = ['filename' => 'regels-testfoto-blauw', 'alt' => 'Een blauw vlak als testbeeld'];

    $r = it_upload($link['token'], ['filename' => 'image-1', 'alt' => $good['alt']], $jpg);
    eq(400, $r->status);
    eq('filename', $r->json['rule']);
    has($r->json['error'], 'descriptive name');
    $r = it_upload($link['token'], ['alt' => $good['alt']], $jpg);
    eq(400, $r->status);
    eq('filename', $r->json['rule']);
    $r = it_upload($link['token'], ['filename' => $good['filename'], 'alt' => 'kort'], $jpg);
    eq(400, $r->status);
    eq('alt', $r->json['rule']);
    has($r->json['error'], '8 characters');
    $r = it_upload($link['token'], ['filename' => $good['filename'], 'alt' => 'regels testfoto blauw'], $jpg);
    eq('alt', $r->json['rule'], 'alt that only repeats the file name');
    $r = it_upload($link['token'], $good + ['max_width' => '100'], $jpg);
    eq(400, $r->status);
    eq('max_width', $r->json['rule']);

    // Not an image.
    $r = it_upload($link['token'], $good, ['file', 'a.jpg', "just some text, definitely not a picture\n", 'image/jpeg']);
    eq(415, $r->status, $r->raw);
    eq('type', $r->json['rule']);
    // SVG.
    $r = it_upload($link['token'], $good, ['file', 'a.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"></svg>', 'image/svg+xml']);
    ok($r->status === 415 || $r->status === 400, 'svg refused: ' . $r->raw);
    // Too many pixels (the 56 megapixel PNG fixture, uploaded from disk).
    $png = (string) file_get_contents(WP_CONTENT_DIR . '/uploads/it-fixtures/enorm-vlak.png');
    $r = it_upload($link['token'], $good, ['file', 'a.png', $png, 'image/png']);
    eq(413, $r->status, $r->raw);
    eq('size', $r->json['rule']);
    has($r->json['error'], 'megapixels');
    // A payload over every limit (16 MB of filler).
    $r = it_upload($link['token'], $good, ['file', 'a.jpg', chr(0xFF) . chr(0xD8) . chr(0xFF) . chr(0xE0) . str_repeat(chr(0), 16 * 1048576), 'image/jpeg']);
    eq(413, $r->status, $r->raw);
    eq('size', $r->json['rule']);

    // No file at all: refused and not counted.
    $before = it_upload_row($link['token'])['remaining'];
    $r = it_upload($link['token'], $good, null);
    eq(400, $r->status);
    eq('file', $r->json['rule']);
    eq($before, it_upload_row($link['token'])['remaining'], 'a request without a file is refunded');

    // Refused uploads left nothing in the library or the temp dir.
    $attachments = (int) it_wpdb()->get_var("SELECT COUNT(*) FROM " . it_wpdb()->posts . " WHERE post_type = 'attachment' AND post_title LIKE 'Regels testfoto%'");
    eq(0, $attachments);
    eq([], glob(get_temp_dir() . 'regels-testfoto*') ?: [], 'no temporary files left');
});
