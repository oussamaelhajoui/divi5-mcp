<?php
/**
 * Run with `wp eval-file /it/setup.php` after the core install: users with application passwords
 * (written to /tmp/it-creds.json for the runner) and the test image the import_media scenario downloads.
 */
$creds = [];
$users = ['admin' => 'administrator', 'editor' => 'editor', 'author' => 'author', 'contributor' => 'contributor', 'subscriber' => 'subscriber'];
foreach ($users as $login => $role) {
    $user = get_user_by('login', $login);
    if (!$user) {
        $id = wp_insert_user([
            'user_login' => $login,
            'user_pass' => wp_generate_password(24, true, true),
            'user_email' => $login . '@example.test',
            'role' => $role,
        ]);
        if (is_wp_error($id)) {
            fwrite(STDERR, 'user ' . $login . ': ' . $id->get_error_message() . "\n");
            exit(1);
        }
        $user = get_user_by('id', $id);
    }
    $made = WP_Application_Passwords::create_new_application_password($user->ID, ['name' => 'it']);
    if (is_wp_error($made)) {
        fwrite(STDERR, 'app password ' . $login . ': ' . $made->get_error_message() . "\n");
        exit(1);
    }
    $creds[$login] = ['id' => (int) $user->ID, 'pass' => $made[0]];
}
file_put_contents('/tmp/it-creds.json', json_encode($creds));

// A real, descriptive-looking JPEG served by the stack's own web server (http://wordpress/...).
$dir = WP_CONTENT_DIR . '/uploads/it-fixtures';
wp_mkdir_p($dir);
$im = imagecreatetruecolor(1600, 700);
for ($y = 0; $y < 700; $y++) {
    imagefilledrectangle($im, 0, $y, 1599, $y, imagecolorallocate($im, 20 + (int) ($y / 4), 90 + (int) ($y / 8), 160));
}
imagefilledellipse($im, 800, 350, 500, 300, imagecolorallocate($im, 240, 220, 120));
imagejpeg($im, $dir . '/testfoto.jpg', 85);
imagedestroy($im);
// Media hardening fixtures (all served by the stack's own web server):
// - enorm-vlak.png: 8000 x 7000 px (56 megapixels) single colour, tiny on disk (written as raw PNG, no GD memory needed)
// - te-groot.jpg: 16 MB of filler named .jpg, bigger than the 15 MB image cap, so the download is cut off
// - testvideo.mp4: a minimal MP4 header (a real video is not needed to exercise the video path)
$png = fopen($dir . '/enorm-vlak.png', 'wb');
$chunk = function ($type, $data) {
    return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
};
fwrite($png, chr(0x89) . 'PNG' . chr(13) . chr(10) . chr(0x1a) . chr(10) . $chunk('IHDR', pack('NNCCCCC', 8000, 7000, 8, 0, 0, 0, 0)));
$z = deflate_init(ZLIB_ENCODING_DEFLATE);
$row = str_repeat(chr(0), 8001);
$data = '';
for ($y = 0; $y < 7000; $y++) {
    $data .= deflate_add($z, $row, ZLIB_NO_FLUSH);
}
$data .= deflate_add($z, '', ZLIB_FINISH);
fwrite($png, $chunk('IDAT', $data) . $chunk('IEND', ''));
fclose($png);
file_put_contents($dir . '/te-groot.jpg', chr(0xFF) . chr(0xD8) . chr(0xFF) . chr(0xE0) . str_repeat(chr(0), 16 * 1048576));
file_put_contents($dir . '/testvideo.mp4', pack('N', 24) . 'ftypmp42' . pack('N', 0) . 'mp42isom' . pack('N', 8) . 'free' . str_repeat(chr(0), 2048));
// WP_TEMP_DIR (see docker-compose.yml): where downloads are staged. The scenarios check it is empty afterwards.
wp_mkdir_p(WP_CONTENT_DIR . '/it-tmp');
chmod(WP_CONTENT_DIR . '/it-tmp', 0777);
echo "[it] setup done: " . count($creds) . " users\n";
