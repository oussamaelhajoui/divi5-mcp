<?php
// The debug-log scenarios are always the last ones, and always run (even with a filter): nothing above may have produced
// a PHP notice, warning, deprecation or fatal. WP_DEBUG and WP_DEBUG_LOG are on in the stack (see docker-compose.yml).

// Makes sure the checks below can fail at all: a line written by the web server must show up in debug.log.
scenario('debuglog.canary', function () {
    $log = WP_CONTENT_DIR . '/debug.log';
    update_option('it_log_canary', '1');
    try {
        ok_call('admin', 'site_info');
    } finally {
        delete_option('it_log_canary');
    }
    clearstatcache();
    has(is_file($log) ? (string) file_get_contents($log) : '', 'it-canary', 'web-side error_log() output reaches debug.log');
    if (getenv('IT_PHASE') !== 'aioseo') {
        @unlink($log); // the canary line is expected noise; start the real check from an empty log
    } else {
        // Keep other plugins' lines (informational below), drop only the canary.
        $keep = array_filter(explode("\n", (string) file_get_contents($log)), function ($line) {
            return $line !== '' && stripos($line, 'it-canary') === false;
        });
        file_put_contents($log, $keep ? implode("\n", $keep) . "\n" : '');
    }
}, ['phase' => 'both']);

// Phase 1 (no other plugins): the log must be completely empty.
scenario('debuglog.empty', function () {
    $log = WP_CONTENT_DIR . '/debug.log';
    $text = is_file($log) ? (string) file_get_contents($log) : '';
    eq('', trim($text), 'wp-content/debug.log must be empty or absent, found: ' . substr($text, 0, 1500));
});

// Phase 2 (All in One SEO active): its own notices are not ours. Nothing may mention divi5-mcp; the rest is printed.
scenario('debuglog.nothing_from_divi5_mcp', function () {
    $log = WP_CONTENT_DIR . '/debug.log';
    $lines = is_file($log) ? array_values(array_filter(explode("\n", (string) file_get_contents($log)))) : [];
    $ours = array_values(array_filter($lines, function ($line) {
        return stripos($line, 'divi5-mcp') !== false || stripos($line, 'divi5mcp') !== false || stripos($line, 'Divi5Mcp') !== false;
    }));
    eq([], $ours, 'debug.log lines that mention divi5-mcp');
    if ($lines) {
        echo '         (info) ' . count($lines) . " debug.log line(s) from other code, for example:\n";
        foreach (array_slice($lines, 0, 5) as $line) {
            echo '           ' . substr($line, 0, 220) . "\n";
        }
    }
}, ['phase' => 'aioseo']);
