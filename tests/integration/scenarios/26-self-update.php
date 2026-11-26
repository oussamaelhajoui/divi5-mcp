<?php
// update_self / rollback_self against the writable plugin copy in the throw-away volume (in-container.sh copies the
// read-only source /plugin-src to wp-content/plugins/divi5-mcp; the host folder is never written). The zips are built
// here from /plugin-src: the same code with the version bumped to 9.9.9, a broken one (every web request answers 500,
// no PHP error, so the debug log stays empty) and one with a path-traversal entry. At the end the copy is put back
// to the source, and in-container.sh fails the run if it still differs.

const IT26_SRC = '/plugin-src';

function it26_plugin_dir(): string
{
    return WP_PLUGIN_DIR . '/divi5-mcp';
}

/** Every file of the source as "divi5-mcp/<relative path>" => content. */
function it26_source_files(): array
{
    $out = [];
    // scandir, not a directory iterator: on a Docker Desktop bind mount the iterator silently drops entries of large folders.
    $walk = static function (string $dir) use (&$walk, &$out): void {
        foreach ((array) scandir($dir) as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir . '/' . $name;
            if (is_dir($path)) {
                $walk($path);
            } elseif (is_file($path)) {
                $out['divi5-mcp/' . str_replace(chr(92), '/', substr($path, strlen(IT26_SRC) + 1))] = (string) file_get_contents($path);
            }
        }
    };
    $walk(IT26_SRC);
    return $out;
}

function it26_with_version(array $files, string $version, string $extra = ''): array
{
    $main = $files['divi5-mcp/divi5-mcp.php'];
    $main = (string) preg_replace('/^(\s*\*\s*Version:\s*).*$/m', '${1}' . $version, $main, 1);
    $main = (string) preg_replace("/define\('DIVI5_MCP_VERSION', '[^']*'\);/", "define('DIVI5_MCP_VERSION', '" . $version . "');" . $extra, $main, 1);
    $files['divi5-mcp/divi5-mcp.php'] = $main;
    return $files;
}

function it26_zip(array $files): string
{
    $path = sys_get_temp_dir() . '/it26-' . wp_generate_password(8, false) . '.zip';
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        it_fail('could not create a test zip');
    }
    foreach ($files as $name => $content) {
        $zip->addFromString($name, $content);
    }
    $zip->close();
    return $path;
}

/** Uploads a zip through get_upload_link {"purpose": "plugin_update"}; returns the upload answer. */
function it26_upload(string $zipPath): array
{
    $link = ok_call('admin', 'get_upload_link', ['purpose' => 'plugin_update'])->data;
    eq('plugin_update', $link['purpose']);
    $boundary = 'it26' . wp_generate_password(12, false);
    $body = '--' . $boundary . "\r\n"
        . 'Content-Disposition: form-data; name="file"; filename="divi5-mcp.zip"' . "\r\n"
        . "Content-Type: application/zip\r\n\r\n" . file_get_contents($zipPath) . "\r\n"
        . '--' . $boundary . "--\r\n";
    $r = it_http('POST', '/wp-json/divi5-mcp/v1/upload', $body, [$link['token_header'] . ': ' . $link['token'], 'Content-Type: multipart/form-data; boundary=' . $boundary]);
    eq(200, $r->status, 'upload answer: ' . $r->raw);
    ok(preg_match('/^[0-9a-f]{32}$/', (string) ($r->json['upload_id'] ?? '')) === 1, 'an upload_id');
    return $r->json;
}

function it26_version(): string
{
    return (string) ok_call('admin', 'site_info')->data['plugin_version'];
}

function it26_copy_tree(string $from, string $to): void
{
    @mkdir($to, 0755, true);
    foreach (scandir($from) as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        if (is_dir($from . '/' . $entry)) {
            it26_copy_tree($from . '/' . $entry, $to . '/' . $entry);
        } else {
            copy($from . '/' . $entry, $to . '/' . $entry);
        }
    }
}

function it26_remove_tree(string $dir): void
{
    if (!is_dir($dir)) {
        @unlink($dir);
        return;
    }
    foreach (scandir($dir) as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            it26_remove_tree($dir . '/' . $entry);
        }
    }
    @rmdir($dir);
}

scenario('self_update.flow', function () {
    $original = it26_version();
    $zips = [];
    try {
        in_list('update_self', tool_names('admin'));
        not_in_list('update_self', tool_names('editor'), 'needs update_plugins');
        $files = it26_source_files();
        ok(count($files) > 100, 'the source was read');
        $zips['good'] = it26_zip(it26_with_version($files, '9.9.9'));
        $zips['broken'] = it26_zip(it26_with_version($files, '9.9.10', "\nif (PHP_SAPI !== 'cli') { http_response_code(500); echo 'it26 broken'; exit; }"));
        $noRollback = it26_with_version($files, '9.9.11');
        $noRollback['divi5-mcp/src/Tools/SelfUpdateTools.php'] = str_replace("'rollback_self',", "'rollback_self_gone',", $noRollback['divi5-mcp/src/Tools/SelfUpdateTools.php']);
        $zips['norollback'] = it26_zip($noRollback);
        $evil = $files;
        $evil['divi5-mcp/../it26-evil.php'] = '<?php echo 1;';
        $zips['evil'] = it26_zip($evil);
        $zips['other'] = it26_zip(['divi5-mcp/divi5-mcp.php' => "<?php\n/**\n * Plugin Name: Something Else\n * Version: 9.9.9\n */\n"]);

        // the upload is private and never an attachment
        $attachments = (int) wp_count_posts('attachment')->inherit;
        $up = it26_upload($zips['good']);
        eq(hash_file('sha256', $zips['good']), $up['sha256']);
        $stored = wp_upload_dir()['basedir'] . '/divi5-mcp-private/' . $up['upload_id'] . '.zip';
        ok(is_file($stored), 'stored in the private folder');
        ok(is_file(dirname($stored) . '/.htaccess') && is_file(dirname($stored) . '/index.php'), 'the private folder has deny rules');
        wp_cache_flush();
        eq($attachments, (int) wp_count_posts('attachment')->inherit, 'not in the media library');

        // the health route answers only to a valid one-time token
        eq(401, it_http('POST', '/wp-json/divi5-mcp/v1/health', '{}', ['Content-Type: application/json'])->status, 'no token: refused');
        eq(401, it_http('POST', '/wp-json/divi5-mcp/v1/health', '{}', ['Content-Type: application/json', 'X-Divi5-Health-Token: ' . str_repeat('ab', 16)])->status, 'a made-up token: refused');
        err_call('admin', 'update_self', ['upload_id' => $up['upload_id'], '__binding' => 'forged'], '__binding');

        // preview without the code installs nothing
        $first = ok_call('admin', 'update_self', ['upload_id' => $up['upload_id']]);
        has($first->data['preview']['summary'], $original . ' -> 9.9.9');
        eq(hash_file('sha256', $zips['good']), $first->data['preview']['sha256']);
        in_list('src/', $first->data['preview']['top_level_entries']);
        eq($original, it26_version(), 'the preview changed nothing');

        // a swapped file between preview and confirmation is refused (the code is bound to the SHA-256)
        $bytes = file_get_contents($stored);
        file_put_contents($stored, file_get_contents($zips['broken']));
        err_call('admin', 'update_self', ['upload_id' => $up['upload_id'], 'confirmation_code' => $first->data['confirmation_code']], 'arguments differ');
        file_put_contents($stored, $bytes);

        // with the code: installed, health-checked, reported by the new code
        list(, $done) = it24_confirm('admin', 'update_self', ['upload_id' => $up['upload_id']]);
        ok(!$done->isError, 'update_self: ' . $done->text);
        eq(true, $done->data['updated']);
        eq('9.9.9', $done->data['version']);
        has($done->data['next_step'], 'reconnect');
        eq('9.9.9', it26_version(), 'site_info reports the new version');
        clearstatcache();
        ok(!is_file($stored), 'the uploaded zip was deleted');
        $rows = ok_call('admin', 'get_audit_log', ['tool' => 'update_self', 'per_page' => 50])->data['rows'];
        $messages = implode(' | ', array_column($rows, 'message'));
        has($messages, $original . ' -> 9.9.9 OK');
        has($messages, hash_file('sha256', $zips['good']));
        ok($done->data['health_check']['reported']['has_rollback_self'] === true && $done->data['health_check']['reported']['version'] === '9.9.9', 'the new code answered the health route');
        $root = WP_CONTENT_DIR . '/divi5-mcp-rollback';
        ok(is_file($root . '/.htaccess') && is_file($root . '/index.php'), 'the rollback folder has deny rules');
        $backups = glob($root . '/backup-*/divi5-mcp/divi5-mcp.php');
        eq(1, count((array) $backups), 'one kept backup outside wp-content/upgrade');
        eq([], (array) glob(WP_CONTENT_DIR . '/upgrade/divi5-mcp*'), 'nothing in wp-content/upgrade');

        // a version without rollback_self is refused by the health check of the new code
        $nr = it26_upload($zips['norollback']);
        list(, $nrDone) = it24_confirm('admin', 'update_self', ['upload_id' => $nr['upload_id']]);
        eq(true, $nrDone->data['rolled_back'], 'rolled back: ' . $nrDone->text);
        has(implode(' ', $nrDone->data['failed']), 'rollback_self');
        eq('9.9.9', it26_version());

        // a broken version is rolled back
        $bad = it26_upload($zips['broken']);
        list(, $broken) = it24_confirm('admin', 'update_self', ['upload_id' => $bad['upload_id']]);
        ok(!$broken->isError, 'the broken update is reported: ' . $broken->text);
        eq(true, $broken->data['rolled_back']);
        eq('9.9.9', it26_version(), 'version unchanged after the rollback');
        eq(200, it_http('GET', '/')->status, 'the site still answers');

        // path traversal and another plugin are refused before anything is written
        $ev = it26_upload($zips['evil']);
        err_call('admin', 'update_self', ['upload_id' => $ev['upload_id']], 'path traversal');
        $ot = it26_upload($zips['other']);
        err_call('admin', 'update_self', ['upload_id' => $ot['upload_id']], 'not this plugin');
        ok(!file_exists(WP_CONTENT_DIR . '/it26-evil.php') && !file_exists(WP_PLUGIN_DIR . '/it26-evil.php'), 'nothing was extracted');
        err_call('admin', 'update_self', ['upload_id' => str_repeat('0', 32)], 'gone');

        // rollback_self puts the kept previous version back
        list($rp, $rolled) = it24_confirm('admin', 'rollback_self', []);
        has($rp->data['preview']['summary'], '9.9.9 -> ' . $original);
        ok(!$rolled->isError, 'rollback_self: ' . $rolled->text);
        eq($original, it26_version(), 'back to the original version');
    } finally {
        foreach ($zips as $zip) {
            @unlink($zip);
        }
        // Always end with the plugin copy equal to the source.
        clearstatcache();
        $main = it26_plugin_dir() . '/divi5-mcp.php';
        if (!is_file($main) || md5_file($main) !== md5_file(IT26_SRC . '/divi5-mcp.php')) {
            it26_remove_tree(it26_plugin_dir());
            it26_copy_tree(IT26_SRC, it26_plugin_dir());
            if (function_exists('opcache_reset')) {
                @opcache_reset();
            }
        }
        delete_option('divi5_mcp_self_update_lock');
    }
});
