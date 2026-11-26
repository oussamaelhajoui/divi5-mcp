<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Seo\LlmsTxt;
use Divi5Mcp\Seo\SiteFileRules;

/**
 * Root text files (llms.txt, llms-full.txt, humans.txt, security.txt, ads.txt) served virtually by WordPress from
 * options: no file is ever written to the web root. A physical file with the same name wins (the web server serves it
 * before WordPress runs) and is shown read-only; All in One SEO's own llms.txt generation also wins (this plugin then
 * steps aside), so a visitor never gets two versions.
 *
 * Wiring: FeatureBoot::boot() calls SiteFiles::maybeServe() on plugins_loaded.
 */
final class SiteFiles
{
    /** Autoloaded index: name => [updated, sha256, bytes]. Contents live in non-autoloaded options. */
    const INDEX = 'divi5_mcp_site_files';
    const HISTORY = 'divi5_mcp_site_files_history';
    const PREFIX = 'divi5_mcp_site_file_';
    const KEEP = 5;
    const PHYSICAL_READ_MAX = 524288;

    public static function optionName(string $name): string
    {
        return self::PREFIX . str_replace(['.', '-'], '_', $name);
    }

    /** @return array<string, array<string, mixed>> */
    private static function index(): array
    {
        $i = get_option(self::INDEX, []);
        return is_array($i) ? $i : [];
    }

    // ------------------------------------------------------------------ serving

    public static function maybeServe(): void
    {
        try {
            $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';
            $uri = isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '';
            if (($method !== 'GET' && $method !== 'HEAD') || substr((string) strtok($uri, '?'), -4) !== '.txt') {
                return;
            }
            $path = (string) parse_url($uri, PHP_URL_PATH);
            $name = SiteFileRules::nameForPath(rawurldecode($path), (string) parse_url(home_url('/'), PHP_URL_PATH));
            if ($name === null) {
                return;
            }
            $index = self::index();
            if (!isset($index[$name]) || self::seoPluginGenerates($name) !== null) {
                return;
            }
            $content = get_option(self::optionName($name), '');
            if (!is_string($content) || $content === '') {
                return;
            }
            $etag = '"' . substr(hash('sha256', $content), 0, 32) . '"';
            status_header(200);
            header('Content-Type: text/plain; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: public, max-age=3600');
            header('ETag: ' . $etag);
            header('Last-Modified: ' . gmdate('D, d M Y H:i:s', (int) ($index[$name]['updated'] ?? time())) . ' GMT');
            $match = isset($_SERVER['HTTP_IF_NONE_MATCH']) ? trim((string) $_SERVER['HTTP_IF_NONE_MATCH']) : '';
            if ($match !== '' && $match === $etag) {
                status_header(304);
                exit;
            }
            header('Content-Length: ' . strlen($content));
            if ($method === 'GET') {
                echo $content;
            }
            exit;
        } catch (\Throwable $e) {
            // let WordPress answer normally
        }
    }

    // ------------------------------------------------------------------ detection

    public static function webRoot(): string
    {
        try {
            if (!function_exists('get_home_path')) {
                require_once ABSPATH . 'wp-admin/includes/file.php';
            }
            $root = (string) get_home_path();
        } catch (\Throwable $e) {
            $root = '';
        }
        return rtrim($root !== '' ? $root : ABSPATH, '/\\');
    }

    /** @return array{exists: bool, path?: string, bytes?: int, symlink?: bool} for the first physical copy of a name */
    public static function physical(string $name): array
    {
        $root = self::webRoot();
        foreach (SiteFileRules::paths($name) as $rel) {
            $file = $root . $rel;
            if (is_link($file)) {
                return ['exists' => true, 'path' => ltrim($rel, '/'), 'symlink' => true, 'bytes' => 0];
            }
            if (is_file($file)) {
                return ['exists' => true, 'path' => ltrim($rel, '/'), 'symlink' => false, 'bytes' => (int) @filesize($file)];
            }
        }
        return ['exists' => false];
    }

    private static function physicalContent(array $physical): ?string
    {
        if (empty($physical['exists']) || !empty($physical['symlink'])) {
            return null;
        }
        $text = @file_get_contents(self::webRoot() . '/' . $physical['path'], false, null, 0, self::PHYSICAL_READ_MAX);
        if (!is_string($text)) {
            return null;
        }
        return preg_match('//u', $text) === 1 ? $text : (string) json_decode((string) json_encode($text, JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /** The SEO plugin that generates this file, or null. All in One SEO 4.8.4+ writes llms.txt itself when its llms.txt option is on. */
    public static function seoPluginGenerates(string $name): ?string
    {
        if ($name !== 'llms.txt' && $name !== 'llms-full.txt') {
            return null;
        }
        try {
            if (!function_exists('aioseo')) {
                return null;
            }
            $llms = aioseo()->options->sitemap->llms;
            $on = $name === 'llms.txt' ? (bool) $llms->enable : ((bool) $llms->enable && (bool) $llms->enableFull);
            return $on ? 'All in One SEO' : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    // ------------------------------------------------------------------ tools

    /** @throws ToolException */
    private static function nameArg(array $args): string
    {
        try {
            return SiteFileRules::name($args['name'] ?? null);
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
    }

    private static function urls(string $name): array
    {
        return array_map(static function ($p) {
            return home_url($p);
        }, SiteFileRules::paths($name));
    }

    private static function status(string $name): array
    {
        $index = self::index();
        $physical = self::physical($name);
        $seo = self::seoPluginGenerates($name);
        $winner = SiteFileRules::winner(!empty($physical['exists']), $seo !== null, isset($index[$name]));
        $out = [
            'name' => $name,
            'urls' => self::urls($name),
            'stored' => isset($index[$name]) ? ['bytes' => (int) ($index[$name]['bytes'] ?? 0), 'updated' => gmdate('Y-m-d H:i', (int) ($index[$name]['updated'] ?? 0)) . ' UTC'] : null,
            'physical_file' => $physical,
            'generated_by_seo_plugin' => $seo,
            'served_by' => $winner,
        ];
        $notes = [
            'physical_file' => 'A real file "' . ($physical['path'] ?? $name) . '" exists in the web root: the web server serves it and WordPress never sees the request. It is shown read-only; change or delete it with the hosting file manager (this plugin never writes to the web root).',
            'seo_plugin' => (string) $seo . ' generates this file (its llms.txt setting is on), so this plugin does not serve its own copy. Switch that setting off in ' . (string) $seo . ' to serve the text from set_site_file instead.',
            'divi5_mcp' => 'Served by WordPress from this plugin\'s stored text (text/plain, UTF-8).',
            'none' => 'Not present: a request answers 404.',
        ];
        $out['note'] = $notes[$winner];
        if ($winner === 'physical_file' && $seo !== null) {
            $out['note'] .= ' ' . $seo . ' writes this file itself (llms.txt setting on) and rewrites it regularly.';
        }
        return $out;
    }

    public static function listFiles(array $args): array
    {
        $files = [];
        foreach (array_keys(SiteFileRules::FILES) as $name) {
            $files[] = self::status($name);
        }
        return ['files' => $files, 'robots_and_sitemap' => self::robotsCheck()];
    }

    public static function get(array $args): array
    {
        $name = self::nameArg($args);
        $out = self::status($name);
        $stored = get_option(self::optionName($name), '');
        $out['stored_content'] = is_string($stored) && $stored !== '' ? $stored : null;
        $out['physical_content'] = self::physicalContent($out['physical_file']);
        if ($out['physical_content'] !== null) {
            $out['physical_content_read_only'] = true;
        }
        $out['versions'] = self::versionList($name);
        return $out;
    }

    public static function set(array $args): array
    {
        foreach (array_keys($args) as $key) {
            if (!in_array($key, ['name', 'content', 'restore_version', 'dry_run'], true)) {
                throw new ToolException(sprintf('Unknown argument "%s". Allowed: name, content, restore_version, dry_run.', (string) $key));
            }
        }
        $name = self::nameArg($args);
        $hasContent = isset($args['content']);
        $hasRestore = isset($args['restore_version']);
        if ($hasContent === $hasRestore) {
            throw new ToolException('Pass exactly one of "content" (the plain text) or "restore_version" (an index from get_site_file versions).');
        }
        $physical = self::physical($name);
        if (!empty($physical['exists'])) {
            throw new ToolException(sprintf('A physical file "%s" exists in the web root, and the web server serves it instead of WordPress, so a stored copy would never be seen. Change that file with the hosting file manager, or delete it there and then use set_site_file. get_site_file shows its content.', $physical['path']));
        }
        if ($hasRestore) {
            $versions = self::history()[$name] ?? [];
            $i = $args['restore_version'];
            if (!is_int($i) || !isset($versions[$i])) {
                throw new ToolException(sprintf('No version %s of %s; get_site_file lists %d.', is_scalar($i) ? (string) $i : '?', $name, count($versions)));
            }
            $text = (string) $versions[$i]['content'];
            if ($text === '') {
                throw new ToolException('That version is "the file did not exist"; use remove_site_file instead.');
            }
        } else {
            if (!is_string($args['content'])) {
                throw new ToolException('"content" must be text.');
            }
            $text = $args['content'];
        }
        try {
            $text = SiteFileRules::content($name, $text);
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
        return self::store($name, $text, !empty($args['dry_run']) && filter_var($args['dry_run'], FILTER_VALIDATE_BOOLEAN), $hasRestore ? 'restore' : 'set_site_file');
    }

    private static function store(string $name, string $text, bool $dryRun, string $source): array
    {
        $warnings = SiteFileRules::warnings($name, $text);
        $seo = self::seoPluginGenerates($name);
        if ($seo !== null) {
            $warnings[] = $seo . ' generates ' . $name . ' itself (its llms.txt setting is on): the stored text is kept but not served until that setting is switched off.';
        }
        $current = get_option(self::optionName($name), '');
        $out = ['name' => $name, 'dry_run' => $dryRun, 'bytes' => strlen($text), 'unchanged' => $current === $text, 'urls' => self::urls($name), 'warnings' => $warnings];
        if ($dryRun) {
            return $out + ['content' => $text, 'note' => 'Nothing was stored.'];
        }
        if ($current !== $text) {
            self::pushVersion($name, is_string($current) ? $current : '', $source);
            update_option(self::optionName($name), $text, false);
            $index = self::index();
            $index[$name] = ['updated' => time(), 'bytes' => strlen($text), 'sha256' => hash('sha256', $text)];
            update_option(self::INDEX, $index, true);
            self::purge($name);
        }
        return $out + ['served_by' => self::status($name)['served_by'], 'undo' => 'The previous text is version 0 of get_site_file; set_site_file {name, restore_version: 0} puts it back.'];
    }

    public static function remove(array $args): array
    {
        $name = self::nameArg($args);
        $index = self::index();
        if (!isset($index[$name])) {
            $p = self::physical($name);
            throw new ToolException(!empty($p['exists'])
                ? sprintf('%s is a physical file in the web root; this plugin never deletes files there. Remove it with the hosting file manager.', $name)
                : sprintf('This plugin stores no %s.', $name));
        }
        $current = (string) get_option(self::optionName($name), '');
        if (!empty($args['dry_run']) && filter_var($args['dry_run'], FILTER_VALIDATE_BOOLEAN)) {
            return ['name' => $name, 'dry_run' => true, 'would_remove_bytes' => strlen($current), 'note' => 'Nothing was changed.'];
        }
        self::pushVersion($name, $current, 'remove_site_file');
        delete_option(self::optionName($name));
        unset($index[$name]);
        update_option(self::INDEX, $index, true);
        self::purge($name);
        return ['name' => $name, 'dry_run' => false, 'removed' => true, 'served_by' => self::status($name)['served_by'], 'undo' => 'set_site_file {name, restore_version: 0} puts the removed text back.'];
    }

    private static function purge(string $name): void
    {
        foreach (self::urls($name) as $url) {
            try {
                CacheService::purgePost(0, $url);
            } catch (\Throwable $e) {
                // best effort
            }
        }
    }

    /** @return array<string, array<int, array<string, mixed>>> */
    private static function history(): array
    {
        $h = get_option(self::HISTORY, []);
        return is_array($h) ? $h : [];
    }

    private static function pushVersion(string $name, string $content, string $source): void
    {
        $h = self::history();
        $list = isset($h[$name]) && is_array($h[$name]) ? $h[$name] : [];
        $user = wp_get_current_user();
        array_unshift($list, ['content' => $content, 'time' => time(), 'user_login' => (string) $user->user_login, 'source' => $source]);
        $h[$name] = array_slice($list, 0, self::KEEP);
        update_option(self::HISTORY, $h, false);
    }

    private static function versionList(string $name): array
    {
        $out = [];
        foreach (self::history()[$name] ?? [] as $i => $v) {
            $out[] = ['index' => $i, 'time' => gmdate('Y-m-d H:i', (int) ($v['time'] ?? 0)) . ' UTC', 'user_login' => (string) ($v['user_login'] ?? ''), 'source' => (string) ($v['source'] ?? ''), 'bytes' => strlen((string) ($v['content'] ?? '')), 'existed' => (string) ($v['content'] ?? '') !== ''];
        }
        return $out;
    }

    // ------------------------------------------------------------------ llms.txt

    public static function generateLlms(array $args): array
    {
        $dry = !array_key_exists('dry_run', $args) || $args['dry_run'] === null || filter_var($args['dry_run'], FILTER_VALIDATE_BOOLEAN);
        $profile = SiteProfile::resolved();
        $summary = (string) get_bloginfo('description');
        if (trim($summary) === '') {
            $summary = trim($profile['primary_keyword'] . ($profile['location'] !== '' ? ' in ' . $profile['location'] : ''));
        }
        list($language, $languages) = self::languages();
        $site = ['name' => $profile['brand'], 'summary' => $summary, 'url' => home_url('/'), 'language' => $language, 'languages' => $languages, 'keyword' => $profile['primary_keyword'], 'location' => $profile['location']];
        $biz = [];
        if (LocalBusinessStore::isConfigured()) {
            $p = LocalBusinessStore::get();
            foreach (['name', 'street', 'postal_code', 'city', 'region', 'country', 'phone', 'email'] as $k) {
                $biz[$k] = isset($p[$k]) && is_scalar($p[$k]) ? (string) $p[$k] : '';
            }
            $biz['area_served'] = isset($p['area_served']) && is_array($p['area_served']) ? implode(', ', array_map('strval', array_filter($p['area_served'], 'is_scalar'))) : '';
        }
        $pages = self::pages();
        $text = LlmsTxt::build($site, $biz, $pages);
        $status = self::status('llms.txt');
        $sha = hash('sha256', $text);
        $out = ['dry_run' => $dry, 'pages' => count($pages), 'served_by_now' => $status['served_by'], 'content' => $text, 'sha256' => $sha];
        if ($status['served_by'] === 'physical_file') {
            $out['warning'] = 'A physical llms.txt exists in the web root and is what visitors get; this text cannot replace it from here (see get_site_file).';
        }
        if ($dry) {
            return $out + ['next_step' => 'Review the text with the user. To store exactly this text, call generate_llms_txt {dry_run: false, expected_sha256: "' . $sha . '"}, or edit it and store it with set_site_file {name: "llms.txt", content}.'];
        }
        if ($status['served_by'] === 'physical_file') {
            throw new ToolException($out['warning']);
        }
        // Only the text that was reviewed is stored: when the pages changed in between, the new text differs.
        $expected = isset($args['expected_sha256']) && is_string($args['expected_sha256']) ? strtolower($args['expected_sha256']) : '';
        if (!hash_equals($sha, $expected)) {
            throw new ToolException(($expected === '' ? 'Pass expected_sha256 (the sha256 of the dry run whose text the user reviewed).' : 'The generated text changed since the reviewed dry run (pages, profile or languages changed).') . ' Nothing was stored: call generate_llms_txt again (dry run), review the text, then store it with that sha256.');
        }
        try {
            $text = SiteFileRules::content('llms.txt', $text);
        } catch (\InvalidArgumentException $e) {
            throw new ToolException('The generated llms.txt cannot be stored: ' . $e->getMessage());
        }
        return ['generated' => true, 'pages' => count($pages)] + self::store('llms.txt', $text, false, 'generate_llms_txt');
    }

    /** @return array{0: string, 1: string[]} default language and the other languages (TranslatePress, else the WordPress locale) */
    private static function languages(): array
    {
        try {
            $trp = get_option('trp_settings', null);
            if (class_exists('TRP_Translate_Press') && is_array($trp) && !empty($trp['default-language'])) {
                $default = (string) $trp['default-language'];
                $others = array_values(array_filter(array_map('strval', (array) ($trp['translation-languages'] ?? [])), static function ($l) use ($default) {
                    return $l !== '' && $l !== $default;
                }));
                return [$default, $others];
            }
        } catch (\Throwable $e) {
            // below
        }
        return [(string) get_locale(), []];
    }

    /** @return array<int, array{id: int, parent: int, title: string, url: string, description: string}> */
    private static function pages(): array
    {
        $posts = get_posts(['post_type' => 'page', 'post_status' => 'publish', 'has_password' => false, 'numberposts' => LlmsTxt::MAX_PAGES, 'orderby' => ['menu_order' => 'ASC', 'title' => 'ASC'], 'suppress_filters' => false]);
        $front = (int) get_option('page_on_front');
        $seo = SeoStore::isAvailable();
        $out = [];
        foreach ($posts as $post) {
            $description = '';
            if ($seo) {
                $a = SeoStore::forAudit($post);
                $description = !empty($a['available']) ? (string) ($a['effective_description'] ?? $a['description'] ?? '') : '';
                if (strpos($description, '#') !== false) {
                    $description = ''; // unreplaced smart tags
                }
            }
            if ($description === '' && has_excerpt($post)) {
                $description = (string) $post->post_excerpt;
            }
            $row = ['id' => (int) $post->ID, 'parent' => (int) $post->post_parent, 'title' => (string) get_the_title($post), 'url' => (string) get_permalink($post), 'description' => $description];
            if ((int) $post->ID === $front) {
                array_unshift($out, $row);
            } else {
                $out[] = $row;
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ robots.txt and sitemap

    /** Anonymous GET with the site's own Host header (so a loopback address mapped by divi5_mcp_loopback_urls is not redirected to the canonical host). */
    private static function fetch(string $url): array
    {
        $p = parse_url($url);
        $host = is_array($p) && isset($p['host']) ? $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '') : '';
        return Loopback::request('GET', $url, 8, $host !== '' ? ['Host' => $host] : []);
    }

    private static function robotsCheck(): array
    {
        $out = ['robots_txt' => null, 'sitemap' => null, 'notes' => []];
        $physical = is_file(self::webRoot() . '/robots.txt');
        $r = self::fetch(home_url('/robots.txt'));
        $body = (string) ($r['body'] ?? '');
        $sitemaps = [];
        if (preg_match_all('/^\s*Sitemap:\s*(\S+)/mi', $body, $m)) {
            $sitemaps = array_values(array_unique($m[1]));
        }
        $blocksAll = SiteFileRules::robotsBlocksAll($body);
        $out['robots_txt'] = ['status' => (int) ($r['status'] ?? 0), 'physical_file' => $physical, 'sitemap_lines' => $sitemaps, 'blocks_everything' => $blocksAll, 'source' => $physical ? 'physical file in the web root' : 'WordPress (do_robots; an SEO plugin may change it)'];
        $candidate = $sitemaps[0] ?? (function_exists('get_sitemap_url') && get_sitemap_url('index') ? (string) get_sitemap_url('index') : home_url('/sitemap.xml'));
        $host = (string) parse_url(home_url('/'), PHP_URL_HOST);
        if (!CacheService::isSameSite($candidate, $host)) {
            $out['sitemap'] = ['url' => $candidate, 'checked' => false, 'note' => 'The sitemap is on another host; not requested.'];
        } else {
            $s = self::fetch($candidate);
            $sb = (string) ($s['body'] ?? '');
            $out['sitemap'] = ['url' => $candidate, 'status' => (int) ($s['status'] ?? 0), 'is_sitemap_xml' => stripos($sb, '<urlset') !== false || stripos($sb, '<sitemapindex') !== false];
        }
        $out['robots_references_sitemap'] = $sitemaps !== [];
        if ((int) ($r['status'] ?? 0) !== 200) {
            $out['notes'][] = 'robots.txt does not answer 200.';
        }
        if ($sitemaps === []) {
            $out['notes'][] = 'robots.txt has no "Sitemap:" line. WordPress core adds one when its own sitemap is on and the site is public; SEO plugins add theirs. Check the SEO plugin settings.';
        }
        if (empty($out['sitemap']['is_sitemap_xml']) && !empty($out['sitemap']['checked'] ?? true)) {
            $out['notes'][] = 'The sitemap URL does not answer with a sitemap.';
        }
        if ($blocksAll) {
            $out['notes'][] = 'robots.txt blocks everything ("Disallow: /" for all user agents); check Settings > Reading > Search engine visibility.';
        }
        $out['note'] = 'robots.txt and the sitemap stay with WordPress and the SEO plugin; this is a read-only check.';
        return $out;
    }
}
