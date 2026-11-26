<?php
// The log must stay empty in the TranslatePress phase too (in-container.sh empties it after installing TranslatePress).
// Its own file so it runs after every trp.* scenario (moved out of 27-translatepress-settings.php in 0.11.0).
scenario('trp.debuglog_empty', function () {
    $log = WP_CONTENT_DIR . '/debug.log';
    $text = is_file($log) ? (string) file_get_contents($log) : '';
    eq('', trim($text), 'wp-content/debug.log must be empty with the real TranslatePress, found: ' . substr($text, 0, 2000));
}, ['phase' => 'translatepress']);
