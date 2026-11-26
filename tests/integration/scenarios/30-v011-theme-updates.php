<?php
// 0.11.0 A6: list_themes / update_theme in the plugins group (off by default), with WordPress's own Theme_Upgrader. A
// throw-away theme gets a fake update through the update_themes transient (mu-plugins/fake-theme-updates.php), with its
// package served by the stack's own web server. Uses the helpers of 24-admin.php.

function it30_write_theme(string $dir, string $version): void
{
    wp_mkdir_p($dir);
    file_put_contents($dir . '/style.css', "/*\nTheme Name: IT Throwaway\nVersion: {$version}\nDescription: integration test theme\n*/\n");
    file_put_contents($dir . '/index.php', "<?php\n// silence\n");
}

function it30_zip(string $zipFile, string $version): void
{
    require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';
    $tmp = WP_CONTENT_DIR . '/it-tmp/it30-src';
    it30_write_theme($tmp . '/it-throwaway', $version);
    @unlink($zipFile);
    $zip = new PclZip($zipFile);
    $ok = $zip->create($tmp . '/it-throwaway', PCLZIP_OPT_REMOVE_PATH, $tmp);
    @unlink($tmp . '/it-throwaway/style.css');
    @unlink($tmp . '/it-throwaway/index.php');
    @rmdir($tmp . '/it-throwaway');
    @rmdir($tmp);
    ok($ok !== 0, 'test zip built: ' . $zip->errorInfo(true));
}

scenario('admin.v011_theme_updates', function () {
    $themeDir = get_theme_root() . '/it-throwaway';
    $zipFile = WP_CONTENT_DIR . '/uploads/it-fixtures/it-throwaway-1.1.0.zip';
    $package = 'http://wordpress/wp-content/uploads/it-fixtures/it-throwaway-1.1.0.zip';
    $before = null;
    $enabled = false;
    try {
        it30_write_theme($themeDir, '1.0.0');
        it30_zip($zipFile, '1.1.0');
        update_option('it_theme_update', ['stylesheet' => 'it-throwaway', 'new_version' => '1.1.0', 'package' => '']);

        // Group off: not listed, and the refusal names the theme tools.
        foreach (['list_themes', 'update_theme'] as $t) {
            not_in_list($t, tool_names('admin'), "$t is hidden while the plugins group is off");
        }
        $off = err_call('admin', 'list_themes', [], 'switched off');
        has($off->text, 'update_theme');
        has(ok_call('admin', 'site_info')->data['theme_updates'], '"plugins" tool group');

        $before = it24_enable(['plugins']);
        $enabled = true;
        in_list('list_themes', tool_names('admin'));
        in_list('update_theme', tool_names('admin'));
        not_in_list('update_theme', tool_names('editor'), 'needs update_themes');
        has(ok_call('admin', 'site_info')->data['theme_updates'], 'list_themes');

        // Listed without a package: the licence is missing.
        $l = ok_call('admin', 'list_themes')->data;
        $rows = array_column($l['themes'], null, 'stylesheet');
        ok(isset($rows['it-throwaway']), 'the throw-away theme is listed');
        eq('1.0.0', $rows['it-throwaway']['version']);
        eq('1.1.0', $rows['it-throwaway']['update']['new_version']);
        eq(false, $rows['it-throwaway']['update']['package_offered']);
        has($rows['it-throwaway']['update']['why_no_package'], 'licence or API key');
        $active = array_values(array_filter($l['themes'], function ($t) { return $t['active']; }));
        eq(1, count($active), 'exactly one active theme');
        err_call('admin', 'update_theme', ['stylesheet' => 'it-throwaway'], 'without a download package');
        err_call('admin', 'update_theme', ['stylesheet' => 'no-such-theme'], 'No installed theme');
        err_call('admin', 'update_theme', ['stylesheet' => '../etc'], 'folder name');

        // With a package: preview, confirm, version bump.
        update_option('it_theme_update', ['stylesheet' => 'it-throwaway', 'new_version' => '1.1.0', 'package' => $package]);
        $only = ok_call('admin', 'update_theme', ['stylesheet' => 'it-throwaway'])->data;
        eq(true, $only['requires_confirmation']);
        clearstatcache();
        has((string) file_get_contents($themeDir . '/style.css'), 'Version: 1.0.0', 'the preview changed nothing');
        list($p, $done) = it24_confirm('admin', 'update_theme', ['stylesheet' => 'it-throwaway']);
        has($p->data['preview']['summary'], 'from 1.0.0 to 1.1.0');
        has(implode(' ', $p->data['preview']['warnings']), 'BACKUP');
        ok(!$done->isError, 'update_theme confirmed: ' . $done->text);
        eq('1.1.0', $done->data['version']);
        eq('1.0.0', $done->data['from']);
        eq(false, $done->data['site_broken'], json_encode($done->data['health_check']));
        clearstatcache();
        has((string) file_get_contents($themeDir . '/style.css'), 'Version: 1.1.0', 'the new files are on disk');

        // Nothing offered any more.
        update_option('it_theme_update', []);
        err_call('admin', 'update_theme', ['stylesheet' => 'it-throwaway'], 'No update is available');
    } finally {
        delete_option('it_theme_update');
        if ($enabled) {
            it24_restore($before);
        }
        @unlink($themeDir . '/style.css');
        @unlink($themeDir . '/index.php');
        @rmdir($themeDir);
        @unlink($zipFile);
        delete_site_transient('update_themes');
    }
});

// I5: the tools never delete update_themes. An update entry that a premium theme's updater adds only in wp-admin
// (mu-plugins/fake-theme-updates.php, option it_theme_update_admin_only) survives list_themes and update_theme, also
// when WordPress's last check is stale: the refresh runs in a background request with the admin hooks loaded.
scenario('admin.v011_admin_only_update_entry_survives', function () {
    $themeDir = get_theme_root() . '/it-adminonly';
    $before = null;
    $enabled = false;
    $entry = ['theme' => 'it-adminonly', 'new_version' => '2.0.0', 'url' => '', 'package' => 'http://wordpress/wp-content/uploads/it-fixtures/it-adminonly-2.0.0.zip', 'requires' => '', 'requires_php' => ''];
    try {
        it30_write_theme($themeDir, '1.0.0');
        update_option('it_theme_update_admin_only', ['stylesheet' => 'it-adminonly', 'new_version' => '2.0.0', 'package' => $entry['package']]);
        $before = it24_enable(['plugins']);
        $enabled = true;
        // What wp-admin stored at its last check, 13 hours ago (stale for every context, so WordPress checks again).
        $t = new stdClass();
        $t->last_checked = time() - 13 * HOUR_IN_SECONDS;
        $t->checked = [];
        $t->response = ['it-adminonly' => $entry];
        $t->no_update = [];
        $t->translations = [];
        set_site_transient('update_themes', $t);

        $l = ok_call('admin', 'list_themes')->data;
        $rows = array_column($l['themes'], null, 'stylesheet');
        eq('2.0.0', $rows['it-adminonly']['update']['new_version'] ?? null, 'the admin-only entry is listed: ' . json_encode($rows['it-adminonly'] ?? null) . ' ' . $l['update_check']);
        has($l['update_check'], 'background');
        wp_cache_flush();
        $raw = get_site_transient('update_themes');
        ok(is_object($raw) && isset($raw->response['it-adminonly']), 'the entry is still in WordPress\'s transient');
        ok((int) $raw->last_checked > time() - 600, 'the stale check ran again (in the background request, with the admin hooks)');

        $p = ok_call('admin', 'update_theme', ['stylesheet' => 'it-adminonly'])->data;
        eq(true, $p['requires_confirmation'], 'update_theme finds the admin-only update');
        has($p['preview']['summary'], '2.0.0');
        wp_cache_flush();
        ok(isset(get_site_transient('update_themes')->response['it-adminonly']), 'still there after update_theme');
    } finally {
        delete_option('it_theme_update_admin_only');
        if ($enabled) {
            it24_restore($before);
        }
        @unlink($themeDir . '/style.css');
        @unlink($themeDir . '/index.php');
        @rmdir($themeDir);
        delete_site_transient('update_themes');
    }
});
