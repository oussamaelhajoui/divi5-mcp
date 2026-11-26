<?php
// 0.11.0 B3: get_error_log (allowed locations only, redaction, filters, grouping, WordPress section) and php_notices
// in tool results. The deliberate log lines are removed again so the final debug-log check stays exact.

function it33_strip_log(array $needles): void
{
    $log = WP_CONTENT_DIR . '/debug.log';
    if (!is_file($log)) {
        return;
    }
    $keep = [];
    foreach (explode("\n", (string) file_get_contents($log)) as $line) {
        foreach ($needles as $n) {
            if (strpos($line, $n) !== false) {
                continue 2;
            }
        }
        if ($line !== '') {
            $keep[] = $line;
        }
    }
    if ($keep === []) {
        @unlink($log);
    } else {
        file_put_contents($log, implode("\n", $keep) . "\n");
    }
}

scenario('error_log.read_filter_redact', function () {
    $log = WP_CONTENT_DIR . '/debug.log';
    $root = rtrim(ABSPATH, '/');
    $now = time();
    $old = gmdate('d-M-Y H:i:s', $now - 3 * 86400) . ' UTC';
    $new = gmdate('d-M-Y H:i:s', $now - 60) . ' UTC';
    $lines = "[{$old}] PHP Notice:  it33 old notice in {$root}/wp-content/themes/it33-theme/functions.php on line 3\n"
        . "[{$new}] PHP Warning:  it33 warning for owner@example.test token=abc123secret in {$root}/wp-content/plugins/it33-plugin/main.php on line 7\n"
        . "[{$new}] PHP Warning:  it33 warning for owner@example.test token=abc123secret in {$root}/wp-content/plugins/it33-plugin/main.php on line 7\n"
        . "[{$new}] PHP Fatal error:  Uncaught Error: it33 fatal call in {$root}/wp-content/plugins/it33-plugin/main.php:9\nStack trace:\n#0 {$root}/wp-settings.php(545): include_once()\n#1 {main}\n  thrown in {$root}/wp-content/plugins/it33-plugin/main.php on line 9\n";
    file_put_contents($log, $lines, FILE_APPEND);
    wp_schedule_single_event($now - 3600, 'it33_overdue_hook');
    try {
        err_call('editor', 'get_error_log', null, 'manage_options');
        $all = ok_call('admin', 'get_error_log', ['contains' => 'it33']);
        $d = $all->data;
        eq(true, $d['logging']['readable']);
        eq('wp-content/debug.log', $d['logging']['path']);
        eq('WP_DEBUG_LOG', $d['logging']['kind']);
        eq(4, $d['entries_matched']);
        eq(3, count($d['groups']), 'identical warnings grouped');
        eq('fatal', $d['groups'][0]['level'], 'newest first (the fatal is the last line)');
        lacks($all->text, $root . '/', 'no absolute paths');
        lacks($all->text, 'owner@example.test', 'no e-mail addresses');
        lacks($all->text, 'abc123secret', 'no tokens');
        $warning = null;
        foreach ($d['groups'] as $g) {
            if ($g['level'] === 'warning') {
                $warning = $g;
            }
        }
        eq(2, $warning['count']);
        eq('wp-content/plugins/it33-plugin/main.php', $warning['file']);

        eq(3, ok_call('admin', 'get_error_log', ['contains' => 'it33', 'since' => '24h'])->data['entries_matched'], 'since drops the old notice');
        eq(1, ok_call('admin', 'get_error_log', ['contains' => 'it33', 'level' => 'fatal'])->data['entries_matched']);
        eq(3, ok_call('admin', 'get_error_log', ['plugin' => 'it33-plugin'])->data['entries_matched']);
        eq(1, ok_call('admin', 'get_error_log', ['theme' => 'it33-theme'])->data['entries_matched']);
        err_call('admin', 'get_error_log', ['plugin' => '../x'], 'slug');
        err_call('admin', 'get_error_log', ['since' => 'yesterday-ish'], 'not understood');
        err_call('admin', 'get_error_log', ['level' => 'loud'], 'level');

        $wp = $d['wordpress'];
        ok($wp['cron']['overdue_events'] >= 1, 'the overdue event is listed');
        in_list('it33_overdue_hook', array_column($wp['cron']['examples'], 'hook'));
        has((string) $wp['last_fatal']['message'], 'it33 fatal call');

        // A log outside the WordPress folder is never read.
        update_option('it_error_log_outside', '1');
        try {
            $out = ok_call('admin', 'get_error_log')->data;
        } finally {
            delete_option('it_error_log_outside');
        }
        eq(false, $out['logging']['readable']);
        has($out['logging']['reason'], 'outside the WordPress folder');
        lacks((string) json_encode($out), 'it-outside-php.log', 'the outside path is not shown');
        ok(isset($out['how_to_enable']), 'tells how to switch logging on');
    } finally {
        wp_clear_scheduled_hook('it33_overdue_hook');
        it33_strip_log(['it33']);
        // Remove the stack-trace lines of the fixture fatal too.
        it33_strip_log(['Stack trace:', '#0 ' . $root . '/wp-settings.php(545): include_once()', '#1 {main}', 'thrown in ' . $root . '/wp-content/plugins/it33-plugin']);
    }
});

scenario('error_log.php_notices_in_tool_result', function () {
    update_option('it_notice_probe', '1');
    try {
        $r = ok_call('admin', 'list_site_files');
        $n = $r->data['php_notices'] ?? [];
        ok(count($n) >= 1, 'php_notices present: ' . $r->text);
        eq('warning', $n[0]['level']);
        has($n[0]['message'], 'it-notice-probe');
        lacks($n[0]['message'], 'owner@example.test');
        lacks($n[0]['message'], 'hunter2');
        eq('wp-content/mu-plugins/it-error-log-probe.php', $n[0]['file']);
        ok($n[0]['count'] >= 1);
    } finally {
        delete_option('it_notice_probe');
        it33_strip_log(['it-notice-probe']);
    }
    ok(!isset(ok_call('admin', 'list_site_files')->data['php_notices']), 'no php_notices when nothing was raised');
});
