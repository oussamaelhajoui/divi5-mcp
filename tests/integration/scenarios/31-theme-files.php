<?php
// 0.11.0 B5: functions.php and style.css of the active child theme (group theme_files, off by default). The stack has
// no Divi theme, so a throw-away child of the active block theme is created in the volume and removed afterwards.

/** Removes the lines of the deliberate fatal (and its stack trace) from debug.log, so the final log check stays exact. */
function it31_clean_log(string $needle): void
{
    $log = WP_CONTENT_DIR . '/debug.log';
    if (!is_file($log)) {
        return;
    }
    $out = [];
    $skipping = false;
    foreach (explode("\n", (string) file_get_contents($log)) as $line) {
        if (strpos($line, $needle) !== false) {
            $skipping = true;
            continue;
        }
        if ($skipping && (preg_match('/^(Stack trace:|#\d+ |\s+thrown in )/', $line) === 1 || trim($line) === '')) {
            continue;
        }
        $skipping = false;
        $out[] = $line;
    }
    $text = trim(implode("\n", $out));
    if ($text === '') {
        @unlink($log);
    } else {
        file_put_contents($log, $text . "\n");
    }
}

scenario('theme_files.child_theme_edits', function () {
    $parent = get_template();
    $previous = get_stylesheet();
    $dir = get_theme_root() . '/it-child';
    not_in_list('update_child_theme_file', tool_names('admin'), 'group theme_files is off by default');
    $groups = it24_enable(['theme_files']);
    try {
        in_list('update_child_theme_file', tool_names('admin'), 'listed once the group is on');
        err_call('admin', 'get_child_theme_file', ['file' => 'functions.php'], 'No child theme is active');
        err_call('editor', 'get_child_theme_file', ['file' => 'functions.php'], 'edit_themes');

        @mkdir($dir);
        file_put_contents($dir . '/style.css', "/*\n Theme Name: IT Child\n Template: {$parent}\n*/\n.it-child-rule { color: red; }\n");
        file_put_contents($dir . '/functions.php', "<?php\n// IT child theme\n");
        chmod($dir . '/functions.php', 0640);
        switch_theme('it-child');
        wp_cache_flush();
        eq('it-child', get_stylesheet());

        err_call('admin', 'get_child_theme_file', ['file' => '../../wp-config.php'], 'functions.php');
        $f = ok_call('admin', 'get_child_theme_file', ['file' => 'functions.php'])->data;
        eq("<?php\n// IT child theme\n", $f['content']);
        $sha = $f['sha256'];

        // A syntax error is refused before anything is written (already at the preview).
        err_call('admin', 'update_child_theme_file', ['file' => 'functions.php', 'append' => "function it_broken( {\n", 'expected_sha256' => $sha], 'syntax error on line 3');
        err_call('admin', 'update_child_theme_file', ['file' => 'functions.php', 'append' => "\$x = 1;", 'expected_sha256' => str_repeat('0', 64)], 'changed since');
        eq($sha, hash_file('sha256', $dir . '/functions.php'), 'unchanged after the refusals');

        // A valid append takes effect on the front end.
        $append = "add_action('wp_head', function () { echo '<meta name=\"it-child-marker\" content=\"1\">'; });";
        list($first, $second) = it24_confirm('admin', 'update_child_theme_file', ['file' => 'functions.php', 'append' => $append, 'expected_sha256' => $sha]);
        has($first->data['preview']['diff'], '+' . $append);
        has(implode(' ', $first->data['preview']['warnings']), 'arbitrary PHP');
        ok(!$second->isError, 'confirmed write: ' . $second->text);
        eq(true, $second->data['written'], json_encode($second->data));
        eq(false, $second->data['rolled_back']);
        eq(true, $second->data['health']['healthy'], json_encode($second->data));
        clearstatcache();
        eq(0640, fileperms($dir . '/functions.php') & 0777, 'file mode kept');
        has(it_http('GET', '/')->raw, 'it-child-marker', 'the new hook runs on the front end');
        $good = $second->data['sha256'];
        eq([], glob($dir . '/.*.tmp') ?: [], 'no temp file left');

        // Parses, but fatals at run time: rolled back automatically, the site keeps answering.
        list(, $bad) = it24_confirm('admin', 'update_child_theme_file', ['file' => 'functions.php', 'append' => 'it_undefined_function_31();', 'expected_sha256' => $good]);
        ok(!$bad->isError, 'the call itself succeeds: ' . $bad->text);
        eq(true, $bad->data['rolled_back'], json_encode($bad->data));
        eq(false, $bad->data['written']);
        has($bad->data['reason'], 'HTTP 500');
        eq(true, $bad->data['health_after_rollback']['healthy'], json_encode($bad->data));
        eq($good, hash_file('sha256', $dir . '/functions.php'), 'previous functions.php is back');
        $home = it_http('GET', '/');
        eq(200, $home->status);
        has($home->raw, 'it-child-marker');
        it31_clean_log('it_undefined_function_31');

        // style.css: the header must stay; a valid change is served.
        $css = ok_call('admin', 'get_child_theme_file', ['file' => 'style.css'])->data;
        err_call('admin', 'update_child_theme_file', ['file' => 'style.css', 'content' => ".a { color: blue; }\n", 'expected_sha256' => $css['sha256']], 'header');
        err_call('admin', 'update_child_theme_file', ['file' => 'style.css', 'replace' => ['search' => "Template: {$parent}", 'replace' => 'Template: other'], 'expected_sha256' => $css['sha256']], 'Template: ' . $parent);
        list(, $c) = it24_confirm('admin', 'update_child_theme_file', ['file' => 'style.css', 'replace' => ['search' => 'color: red', 'replace' => 'color: rebeccapurple'], 'expected_sha256' => $css['sha256']]);
        ok(!$c->isError, $c->text);
        has(it_http('GET', '/wp-content/themes/it-child/style.css')->raw, 'rebeccapurple', 'the new style.css is served');

        // Versions and restore.
        $v = ok_call('admin', 'list_child_theme_file_versions')->data;
        eq(2, count($v['files']['functions.php']['versions']), 'one version per write of functions.php (the rolled-back one included)');
        eq(1, count($v['files']['style.css']['versions']));
        list(, $rs) = it24_confirm('admin', 'restore_child_theme_file', ['file' => 'style.css', 'index' => 0]);
        ok(!$rs->isError, $rs->text);
        has(it_http('GET', '/wp-content/themes/it-child/style.css')->raw, 'color: red');
        // Restoring functions.php is a dangerous write of PHP: preview with the diff, nothing changes before the code.
        $before = hash_file('sha256', $dir . '/functions.php');
        list($rp, $rf) = it24_confirm('admin', 'restore_child_theme_file', ['file' => 'functions.php', 'index' => 1]);
        has($rp->data['preview']['diff'], '-' . $append, 'the preview diff removes the current hook');
        has(implode(' ', $rp->data['preview']['warnings']), 'arbitrary PHP');
        ok(!$rf->isError, $rf->text);
        eq(true, $rf->data['health']['healthy'], json_encode($rf->data));
        eq("<?php\n// IT child theme\n", (string) file_get_contents($dir . '/functions.php'), 'restored to the original');
        ok($before !== hash_file('sha256', $dir . '/functions.php'));
        $code = ok_call('admin', 'restore_child_theme_file', ['file' => 'functions.php', 'index' => 0])->data['confirmation_code'];
        file_put_contents($dir . '/functions.php', "<?php\n// changed after the preview\n");
        err_call('admin', 'restore_child_theme_file', ['file' => 'functions.php', 'index' => 0, 'confirmation_code' => $code], 'confirmation');
        eq("<?php\n// changed after the preview\n", (string) file_get_contents($dir . '/functions.php'), 'a code is bound to the file it previewed');
        $kept = glob(WP_CONTENT_DIR . '/divi5-mcp-rollback/theme-files/*functions-php*') ?: [];
        ok(count($kept) > 0 && substr($kept[0], -4) === '.php' && strpos((string) file_get_contents($kept[0]), "<?php exit; ?>\n") === 0, 'versions are .php files that exit when requested');
        lacks(it_http('GET', '/')->raw, 'it-child-marker');
        lacks(ok_call('admin', 'list_child_theme_file_versions')->text, WP_CONTENT_DIR, 'no absolute paths');
        ok(!is_dir($dir . '/divi5-mcp') && count(glob($dir . '/*')) === 2, 'no backups inside the theme folder');
    } finally {
        switch_theme($previous);
        foreach (is_dir($dir) ? scandir($dir) : [] as $file) {
            if (is_file($dir . '/' . $file)) {
                @unlink($dir . '/' . $file);
            }
        }
        @rmdir($dir);
        delete_option('divi5_mcp_theme_file_versions');
        it24_restore($groups);
        it31_clean_log('it_undefined_function_31');
    }
});
