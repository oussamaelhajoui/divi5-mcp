<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Site\ChildThemeRules;

/**
 * functions.php and style.css of the ACTIVE CHILD theme (never the parent theme). Every write keeps the previous file
 * as a version outside the theme folder (wp-content/divi5-mcp-rollback/theme-files, 20 per file), is atomic (temp
 * file + rename, file mode kept) and, for functions.php, is followed by a health check (the plugin's one-time-token
 * health route, the home page and wp-login.php); a failing check puts the previous file back automatically.
 */
final class ChildThemeFiles
{
    const VERSIONS = 'divi5_mcp_theme_file_versions';
    const KEEP = 20;
    const DIR = 'theme-files';
    const GUARD = "<?php exit; ?>\n";

    /** @throws ToolException */
    public static function environment(): void
    {
        if (!current_user_can('edit_themes') || !current_user_can('manage_options')) {
            throw new ToolException('Editing child theme files needs the edit_themes and manage_options capabilities (WordPress removes edit_themes when DISALLOW_FILE_EDIT is set or the file editor is switched off by apply_hardening).');
        }
        if (defined('DISALLOW_FILE_EDIT') && DISALLOW_FILE_EDIT) {
            throw new ToolException('DISALLOW_FILE_EDIT is set in wp-config.php, so theme files cannot be edited. Use the site_code tools (set_site_code) for head/footer code instead.');
        }
        if (function_exists('wp_is_file_mod_allowed') && !wp_is_file_mod_allowed('divi5_mcp_theme_files')) {
            throw new ToolException('File changes are disabled on this site (DISALLOW_FILE_MODS), so theme files cannot be edited. Use the site_code tools (set_site_code) instead.');
        }
        if (get_stylesheet() === get_template()) {
            throw new ToolException(sprintf('No child theme is active (the active theme "%s" is a parent theme). Parent theme files are never edited: a theme update would overwrite them. For head, body or footer code use the site_code tools (set_site_code: preloads, meta tags, scripts, styles); for CSS use set_page_css or the Divi theme options. A child theme must be created and activated by the site owner first.', get_stylesheet()));
        }
    }

    private static function path(string $file): string
    {
        return trailingslashit(get_stylesheet_directory()) . $file;
    }

    /** @return array{exists: bool, content: string, sha256: string} */
    private static function current(string $file): array
    {
        $path = self::path($file);
        if (!is_file($path)) {
            return ['exists' => false, 'content' => '', 'sha256' => ''];
        }
        $content = (string) file_get_contents($path);
        return ['exists' => true, 'content' => $content, 'sha256' => hash('sha256', $content)];
    }

    /** @throws ToolException */
    private static function fileArg(array $args): string
    {
        try {
            return ChildThemeRules::file($args['file'] ?? null);
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
    }

    public static function get(array $args): array
    {
        self::environment();
        $file = self::fileArg($args);
        $cur = self::current($file);
        return [
            'theme' => get_stylesheet(),
            'parent_theme' => get_template(),
            'file' => $file,
            'exists' => $cur['exists'],
            'bytes' => strlen($cur['content']),
            'sha256' => $cur['sha256'],
            'content' => $cur['content'],
            'next_step' => 'Change it with update_child_theme_file {file, content | append | replace: {search, replace}, expected_sha256: "' . $cur['sha256'] . '"}.',
        ];
    }

    /**
     * @return array{file: string, current: array, new: string, problem: ?string}
     * @throws ToolException
     */
    private static function plan(array $args): array
    {
        foreach (array_keys($args) as $key) {
            if (!in_array($key, ['file', 'content', 'append', 'replace', 'expected_sha256'], true)) {
                throw new ToolException(sprintf('Unknown argument "%s". Allowed: file, content, append, replace, expected_sha256.', (string) $key));
            }
        }
        self::environment();
        $file = self::fileArg($args);
        $cur = self::current($file);
        if (!array_key_exists('expected_sha256', $args) || !is_string($args['expected_sha256'])) {
            throw new ToolException('Pass "expected_sha256": the sha256 from get_child_theme_file (an empty string when the file does not exist yet).');
        }
        if (!hash_equals($cur['sha256'], strtolower($args['expected_sha256']))) {
            throw new ToolException('The file changed since you read it (expected_sha256 does not match). Read it again with get_child_theme_file.');
        }
        try {
            $new = ChildThemeRules::apply($cur['content'], $args);
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
        if ($new === $cur['content']) {
            throw new ToolException('The edit changes nothing.');
        }
        $problem = $file === 'functions.php' ? ChildThemeRules::phpProblem($new) : ChildThemeRules::cssProblem($new, get_template());
        if ($problem !== null) {
            throw new ToolException('Refused, nothing was written: ' . $problem);
        }
        return ['file' => $file, 'current' => $cur, 'new' => $new, 'problem' => null];
    }

    /** Confirmation binding: the current file's hash, so the file cannot change between preview and confirmation. */
    public static function binding(array $args): string
    {
        try {
            $file = ChildThemeRules::file($args['file'] ?? null);
            return self::current($file)['sha256'];
        } catch (\Throwable $e) {
            return '';
        }
    }

    public static function preview(array $args): array
    {
        $plan = self::plan($args);
        $isPhp = $plan['file'] === 'functions.php';
        return [
            'summary' => sprintf('Write %s of the child theme "%s" (%d -> %d bytes).', $plan['file'], get_stylesheet(), strlen($plan['current']['content']), strlen($plan['new'])),
            'diff' => ChildThemeRules::diff($plan['current']['content'], $plan['new'], $plan['file']),
            'checks' => $isPhp ? ['php_syntax' => 'ok (parsed in process)'] : ['theme_header' => 'ok (Theme Name and Template: ' . get_template() . ' kept)'],
            'warnings' => $isPhp
                ? ['This is arbitrary PHP that runs on every request of the site, wp-admin included, with full rights. A syntax check passed, but it cannot catch run-time errors or harmful code: read the diff.', 'After writing, the home page, wp-login.php and the plugin health route are loaded; on an error the previous file is put back automatically.']
                : ['The whole site cache is purged after the write.'],
            'undo' => 'The previous file is kept as a version: restore_child_theme_file {file, index: 0}.',
        ];
    }

    public static function update(array $args): array
    {
        self::lock();
        try {
            $plan = self::plan($args);
            return self::write($plan['file'], $plan['current'], $plan['new'], 'update_child_theme_file', true);
        } finally {
            self::unlock();
        }
    }

    const LOCK = 'divi5_mcp_theme_file_lock';

    /** One write of a child theme file at a time (plan, write and health check), so two sessions cannot interleave. */
    private static function lock(): void
    {
        if (!add_option(self::LOCK, time() + 180, '', 'no')) {
            if ((int) get_option(self::LOCK, 0) > time()) {
                throw new ToolException('Another write of a child theme file is running right now (it ends within 3 minutes). Nothing was written; read the file again and retry.');
            }
            update_option(self::LOCK, time() + 180, false);
        }
    }

    private static function unlock(): void
    {
        delete_option(self::LOCK);
    }

    /**
     * @param array{exists: bool, content: string, sha256: string} $cur
     * @param bool $needHealthyBaseline functions.php: refuse when the site fails the health check BEFORE the write
     *        (no loopback, already broken), because then a failure after the write could not be told apart
     * @throws ToolException
     */
    private static function write(string $file, array $cur, string $new, string $source, bool $needHealthyBaseline): array
    {
        $baseline = null;
        if ($file === 'functions.php') {
            $baseline = self::healthCheck();
            if (!$baseline['healthy'] && $needHealthyBaseline && count(array_diff($baseline['failed'], $baseline['fatal_text'])) > 0) {
                throw new ToolException('Refused, nothing was written: the site already fails the health check BEFORE the write (' . implode('; ', $baseline['failed']) . '), so a broken new functions.php could not be detected and rolled back. A host that blocks loopback requests cannot use this tool safely; fix the site or the loopback first.');
            }
        }
        $version = self::keepVersion($file, $cur, $source);
        self::atomicWrite(self::path($file), $new, $cur['exists']);
        $out = ['file' => $file, 'theme' => get_stylesheet(), 'written' => true, 'sha256' => hash('sha256', $new), 'bytes' => strlen($new), 'previous_version' => $version, 'rolled_back' => false];
        if (!self::$invalidated) {
            $out['warnings'][] = 'PHP OPcache did not accept the invalidation of the new file (opcache.restrict_api?). With opcache.validate_timestamps off the old code may keep running and the health check may have tested the OLD code; ask the host to reset OPcache and check the site.';
        }
        if ($file === 'functions.php') {
            $health = self::healthCheck();
            // A failure the site already had before the write (e.g. a post that quotes "Fatal error:") is not new.
            $fresh = array_values(array_diff($health['failed'], $baseline !== null ? $baseline['failed'] : []));
            $health['healthy'] = $fresh === [];
            $out['health'] = $health;
            if ($baseline !== null && !$baseline['healthy']) {
                $out['warnings'][] = 'The site already failed part of the health check before this write (' . implode('; ', $baseline['failed']) . '); only new failures count, so check the site yourself.';
            }
            if (!$health['healthy']) {
                $out['reason'] = implode('; ', $fresh);
                try {
                    if ($cur['exists']) {
                        self::atomicWrite(self::path($file), $cur['content'], true);
                    } elseif (!@unlink(self::path($file)) && is_file(self::path($file))) {
                        throw new ToolException('the new file could not be removed');
                    } else {
                        self::invalidate(self::path($file));
                    }
                } catch (ToolException $e) {
                    $out['site_broken'] = true;
                    $out['message'] = 'THE NEW functions.php BROKE THE SITE AND PUTTING THE PREVIOUS FILE BACK FAILED (' . $e->getMessage() . '). The broken file is still live. Try restore_child_theme_file {file: "functions.php", index: 0}; if that fails, the owner must replace the file by FTP or the hosting file manager.';
                    CacheService::markSiteWide();
                    return $out;
                }
                $out['written'] = false;
                $out['rolled_back'] = true;
                $out['health_after_rollback'] = self::healthCheck();
                $out['sha256'] = $cur['sha256'];
                $out['message'] = 'The new functions.php broke the site, so the previous file was put back automatically. Fix the code (see reason) and try again.';
                CacheService::markSiteWide();
                return $out;
            }
        }
        CacheService::markSiteWide();
        $out['undo'] = 'restore_child_theme_file {file: "' . $file . '", index: 0} puts the previous file back.';
        return $out;
    }

    /** @throws ToolException */
    private static function atomicWrite(string $path, string $content, bool $exists): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) || !is_writable($dir)) {
            throw new ToolException('The child theme folder is not writable by the web server, so the file cannot be changed.');
        }
        $mode = $exists ? (@fileperms($path) & 0777) : 0644;
        $tmp = $dir . '/.' . basename($path) . '.divi5-mcp-' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($tmp, $content) !== strlen($content)) {
            @unlink($tmp);
            throw new ToolException('The new file could not be written (disk full or no permission); nothing was changed.');
        }
        @chmod($tmp, $mode ?: 0644);
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new ToolException('The new file could not be moved into place; nothing was changed.');
        }
        self::invalidate($path);
    }

    /** @var bool false when OPcache is on and refused the last invalidation */
    private static $invalidated = true;

    private static function invalidate(string $path): void
    {
        clearstatcache(true, $path);
        self::$invalidated = true;
        if (function_exists('opcache_invalidate') && filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOLEAN) && (PHP_SAPI !== 'cli' || filter_var(ini_get('opcache.enable_cli'), FILTER_VALIDATE_BOOLEAN))) {
            // false also means "not cached yet", which is harmless; only a restricted API is worth a warning
            self::$invalidated = @opcache_invalidate($path, true) || (string) ini_get('opcache.restrict_api') === '';
        }
    }

    /** @return array{healthy: bool, failed: string[], fatal_text: string[], checked: array} */
    public static function healthCheck(): array
    {
        $failed = [];
        $fatalText = [];
        $checked = [];
        foreach (['home' => add_query_arg('divi5_mcp_health', (string) time(), home_url('/')), 'login' => wp_login_url()] as $name => $url) {
            $r = Loopback::get($url, 15);
            $status = (int) ($r['status'] ?? 0);
            $checked[] = ['url' => $url, 'status' => $status];
            if ($status === 0) {
                $failed[] = sprintf('%s gave no answer (%s)', $name === 'home' ? 'the home page' : 'wp-login.php', (string) ($r['error'] ?? 'no response'));
            } elseif ($status >= 500) {
                $failed[] = sprintf('%s answered HTTP %d', $name === 'home' ? 'the home page' : 'wp-login.php', $status);
            } elseif (ChildThemeRules::hasFatalMarker((string) ($r['body'] ?? ''))) {
                $failed[] = $fatalText[] = sprintf('%s shows a PHP fatal error', $name === 'home' ? 'the home page' : 'wp-login.php');
            }
        }
        $token = bin2hex(random_bytes(16));
        // The health route deletes the token row itself; this process's cache may still hold the previous token, which
        // would turn this update into an UPDATE of a missing row (the baseline check runs first, so this happens).
        wp_cache_delete(SelfUpdate::HEALTH_OPTION, 'options');
        wp_cache_delete('notoptions', 'options');
        update_option(SelfUpdate::HEALTH_OPTION, ['hash' => hash('sha256', $token), 'expires' => time() + 60], false);
        $h = Loopback::request('POST', rest_url(RestController::REST_NAMESPACE . '/health'), 15, [SelfUpdate::HEALTH_HEADER => $token, 'Content-Type' => 'application/json'], '{}');
        delete_option(SelfUpdate::HEALTH_OPTION);
        $status = (int) ($h['status'] ?? 0);
        $answer = json_decode((string) ($h['body'] ?? ''), true);
        $checked[] = ['url' => 'plugin health route', 'status' => $status];
        if ($status !== 200 || !is_array($answer) || (int) ($answer['tools'] ?? 0) < 1) {
            $failed[] = sprintf('the plugin health route did not answer correctly (HTTP %d)', $status);
        }
        return ['healthy' => $failed === [], 'failed' => $failed, 'fatal_text' => $fatalText, 'checked' => $checked];
    }

    // ------------------------------------------------------------------ versions

    private static function versionDir(): string
    {
        $root = SelfUpdate::root() . '/' . self::DIR;
        if (!is_dir($root) && !wp_mkdir_p($root)) {
            throw new ToolException('The version folder wp-content/' . SelfUpdate::ROOT_DIR . '/' . self::DIR . ' could not be created, so nothing was written.');
        }
        if (!is_file($root . '/index.php')) {
            @file_put_contents($root . '/index.php', "<?php\n// Silence is golden.\n");
        }
        return $root;
    }

    /** @return array<int, array<string, mixed>> newest first */
    private static function versions(): array
    {
        $v = get_option(self::VERSIONS, []);
        return is_array($v) ? array_values(array_filter($v, 'is_array')) : [];
    }

    /**
     * @param array{exists: bool, content: string, sha256: string} $cur
     * @throws ToolException
     */
    private static function keepVersion(string $file, array $cur, string $source): int
    {
        $dir = self::versionDir();
        // A .php file that exits at once: a web server that ignores the folder's .htaccess (nginx) runs it instead
        // of serving the copy (functions.php often holds API keys).
        $name = sprintf('%s-%s-%s.php', preg_replace('/[^a-z0-9_-]/i', '-', get_stylesheet()), str_replace('.', '-', $file), gmdate('Ymd-His') . '-' . bin2hex(random_bytes(8)));
        if ($cur['exists'] && @file_put_contents($dir . '/' . $name, self::GUARD . $cur['content']) !== strlen(self::GUARD . $cur['content'])) {
            throw new ToolException('The previous file could not be saved as a version, so nothing was written.');
        }
        $user = wp_get_current_user();
        $entry = ['theme' => get_stylesheet(), 'file' => $file, 'exists' => $cur['exists'], 'name' => $cur['exists'] ? $name : '', 'sha256' => $cur['sha256'], 'bytes' => strlen($cur['content']), 'time' => time(), 'user_login' => (string) $user->user_login, 'source' => $source];
        $all = self::versions();
        array_unshift($all, $entry);
        $keep = [];
        $count = [];
        foreach ($all as $v) {
            $k = ($v['theme'] ?? '') . '/' . ($v['file'] ?? '');
            $count[$k] = ($count[$k] ?? 0) + 1;
            if ($count[$k] <= self::KEEP) {
                $keep[] = $v;
            } elseif (!empty($v['name'])) {
                @unlink($dir . '/' . basename((string) $v['name']));
            }
        }
        update_option(self::VERSIONS, $keep, false);
        return 0;
    }

    /** @return array<int, array<string, mixed>> the versions of one file of the active child theme, newest first */
    private static function fileVersions(string $file): array
    {
        return array_values(array_filter(self::versions(), static function ($v) use ($file) {
            return ($v['theme'] ?? '') === get_stylesheet() && ($v['file'] ?? '') === $file;
        }));
    }

    public static function listVersions(array $args): array
    {
        self::environment();
        $files = isset($args['file']) && $args['file'] !== null ? [self::fileArg($args)] : ChildThemeRules::FILES;
        $out = [];
        foreach ($files as $file) {
            $list = [];
            foreach (self::fileVersions($file) as $i => $v) {
                $list[] = ['index' => $i, 'time' => gmdate('Y-m-d H:i:s', (int) $v['time']) . ' UTC', 'user_login' => (string) $v['user_login'], 'source' => (string) $v['source'], 'existed' => !empty($v['exists']), 'bytes' => (int) $v['bytes'], 'sha256' => (string) $v['sha256']];
            }
            $out[$file] = ['current_sha256' => self::current($file)['sha256'], 'versions' => $list];
        }
        return ['theme' => get_stylesheet(), 'files' => $out, 'note' => 'Each version is the file as it was before a write. restore_child_theme_file {file, index} puts one back (the current file becomes a new version first).'];
    }

    /**
     * @return array{file: string, index: int, version: array<string, mixed>, content: string, current: array{exists: bool, content: string, sha256: string}}
     * @throws ToolException
     */
    private static function restorePlan(array $args): array
    {
        self::environment();
        $file = self::fileArg($args);
        $index = $args['index'] ?? null;
        if (!is_int($index) || $index < 0) {
            throw new ToolException('"index" must be a version number (0 = newest); list_child_theme_file_versions lists them.');
        }
        $list = self::fileVersions($file);
        if (!isset($list[$index])) {
            throw new ToolException(sprintf('No version %d of %s; there are %d (0 = newest).', $index, $file, count($list)));
        }
        $v = $list[$index];
        if (empty($v['exists'])) {
            throw new ToolException(sprintf('Version %d is "the file did not exist yet". Restoring it would delete %s; empty the file with update_child_theme_file instead.', $index, $file));
        }
        $content = (string) @file_get_contents(self::versionDir() . '/' . basename((string) $v['name']));
        if (substr((string) $v['name'], -4) === '.php' && strpos($content, self::GUARD) === 0) {
            $content = (string) substr($content, strlen(self::GUARD));
        }
        if (hash('sha256', $content) !== (string) $v['sha256']) {
            throw new ToolException('The stored version file is missing or damaged (its sha256 does not match); nothing was restored.');
        }
        $cur = self::current($file);
        if ($cur['sha256'] === $v['sha256']) {
            throw new ToolException('The file already has exactly this content.');
        }
        $problem = $file === 'functions.php' ? ChildThemeRules::phpProblem($content) : ChildThemeRules::cssProblem($content, get_template());
        if ($problem !== null) {
            throw new ToolException('This version does not pass the checks, nothing was written: ' . $problem);
        }
        return ['file' => $file, 'index' => $index, 'version' => $v, 'content' => $content, 'current' => $cur];
    }

    /** Confirmation binding of a restore: the current file AND the chosen version, so neither can change in between. */
    public static function restoreBinding(array $args): string
    {
        try {
            $p = self::restorePlan($args);
            return $p['current']['sha256'] . '|' . (string) $p['version']['sha256'];
        } catch (\Throwable $e) {
            return '';
        }
    }

    public static function restorePreview(array $args): array
    {
        $p = self::restorePlan($args);
        $isPhp = $p['file'] === 'functions.php';
        $v = $p['version'];
        return [
            'summary' => sprintf('Put back version %d of %s of the child theme "%s" (saved %s UTC by %s; %d -> %d bytes).', $p['index'], $p['file'], get_stylesheet(), gmdate('Y-m-d H:i:s', (int) $v['time']), (string) $v['user_login'], strlen($p['current']['content']), strlen($p['content'])),
            'diff' => ChildThemeRules::diff($p['current']['content'], $p['content'], $p['file']),
            'checks' => $isPhp ? ['php_syntax' => 'ok (parsed in process)'] : ['theme_header' => 'ok'],
            'warnings' => $isPhp
                ? ['This writes arbitrary PHP that runs on every request of the site, wp-admin included: read the diff (current file -> restored version).', 'After writing, the home page, wp-login.php and the plugin health route are loaded; on an error the current file is put back automatically.']
                : ['The whole site cache is purged after the write.'],
            'undo' => 'The current file is kept as a version first: restore_child_theme_file {file, index: 0} brings it back.',
        ];
    }

    public static function restore(array $args): array
    {
        self::lock();
        try {
            $p = self::restorePlan($args);
            return ['restored_index' => $p['index']] + self::write($p['file'], $p['current'], $p['content'], 'restore_child_theme_file ' . $p['index'], false);
        } finally {
            self::unlock();
        }
    }
}
