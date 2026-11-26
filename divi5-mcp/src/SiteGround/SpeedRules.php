<?php
namespace Divi5Mcp\SiteGround;

use Divi5Mcp\Mcp\ToolException;

/**
 * Pure rules for SiteGround Speed Optimizer (sg-cachepress 7.8.x):
 * which settings exist, what they do, what is recommended on a Divi 5 site, which ones this plugin may change, typed
 * validation, the exclude lists, the "safe" and "balanced" profiles and the state hash. No WordPress functions.
 *
 * Every option is stored as "siteground_optimizer_<key>".
 */
final class SpeedRules
{
    const PREFIX = 'siteground_optimizer_';
    const HEARTBEAT_VALUES = [0, 15, 30, 60, 90, 120];
    const SAFE = 'safe';
    const TEST_AFTER = 'test_after';
    const CAN_BREAK = 'can_break_layout';

    const GROUPS = ['caching', 'environment', 'frontend', 'media'];

    const CHECK_PAGES = 'Open the home page and one Divi page logged out (private window) at 1440 and 390 px wide: layout, fonts and images as before; click the menu (mobile menu too), sliders, tabs/accordions and submit a form; no errors in the browser console.';
    const CHECK_CACHE = 'Edit a page, then open it logged out: the change must show (automatic purge). The Divi builder (logged in) must still load and save.';
    const CHECK_LAZY = 'Scroll a long page logged out: every image appears; the first (hero) image shows at once, not after a delay.';

    /**
     * key => [group, type (bool|heartbeat|number|list), settable, needs SiteGround hosting, what it does,
     *         recommended value (null = leave as is), reason, risk, what to check afterwards ('' = nothing visible)]
     */
    const SETTINGS = [
        'enable_cache' => ['caching', 'bool', true, true, 'Dynamic (NGINX) full-page cache on the SiteGround server.', 1, 'Visitors get cached pages; logged-in users (the Divi builder) are never served from it.', self::TEST_AFTER, self::CHECK_CACHE],
        'file_caching' => ['caching', 'bool', true, false, 'File-based full-page cache (adds wp-content/advanced-cache.php and WP_CACHE in wp-config.php).', 1, 'Fast page cache that also works outside SiteGround; logged-in users bypass it.', self::TEST_AFTER, self::CHECK_CACHE],
        'autoflush_cache' => ['caching', 'bool', true, false, 'Purges the cache automatically when content changes.', 1, 'Without it Divi edits stay invisible to visitors until a manual purge.', self::SAFE, ''],
        'purge_rest_cache' => ['caching', 'bool', true, false, 'Purges cached REST API answers when content changes.', 1, 'Keeps REST answers fresh after edits.', self::SAFE, ''],
        'user_agent_header' => ['caching', 'bool', false, false, 'Separate cache per browser type (mobile/desktop); rewrites .htaccess.', 0, 'Divi sends the same HTML to phones and desktops (responsive CSS), so one cache is enough.', self::SAFE, ''],
        'logged_in_cache' => ['caching', 'bool', false, false, 'File cache also for logged-in users.', 0, 'Logged-in users must see fresh pages: the Divi builder edits them.', self::TEST_AFTER, ''],
        'preheat_cache' => ['caching', 'bool', false, false, 'Warms the file cache by visiting pages after a purge.', null, 'Either is fine.', self::SAFE, ''],
        'enable_memcached' => ['caching', 'bool', true, true, 'Memcached object cache (SiteGround server feature; adds wp-content/object-cache.php).', 1, 'Faster database-heavy pages; switch it off again if settings or menus look outdated.', self::TEST_AFTER, 'Change a menu item or a site title in wp-admin and check that the site shows it.'],
        'ssl_enabled' => ['environment', 'bool', false, false, 'Forces HTTPS with a redirect rule in .htaccess.', 1, 'Use HTTPS once the certificate works; switch it in wp-admin yourself (a wrong certificate locks visitors out).', self::TEST_AFTER, ''],
        'fix_insecure_content' => ['environment', 'bool', false, false, 'Rewrites http:// links to https:// in every page.', null, 'Only needed when the browser reports mixed content.', self::TEST_AFTER, ''],
        'enable_gzip_compression' => ['environment', 'bool', true, false, 'GZIP compression rules in .htaccess (Apache).', 1, 'Smaller downloads; no visual effect. Note: switching it on removes other <IfModule mod_deflate.c> blocks from .htaccess.', self::SAFE, ''],
        'enable_browser_caching' => ['environment', 'bool', true, false, 'Browser caching (Expires) rules in .htaccess (Apache).', 1, 'Repeat visits load faster; Divi CSS/JS carry version numbers, so updates still arrive. Note: switching it on removes other <IfModule mod_expires.c> blocks from .htaccess.', self::SAFE, ''],
        'heartbeat_post_interval' => ['environment', 'heartbeat', true, false, 'WordPress Heartbeat interval in seconds in the post editor (0 = off; unset = WordPress default).', null, 'Leave the default; 0 disables autosave warnings and post locking in the editor.', self::TEST_AFTER, ''],
        'heartbeat_dashboard_interval' => ['environment', 'heartbeat', true, false, 'WordPress Heartbeat interval in seconds on the other wp-admin pages (0 = off).', null, 'Leave the default unless the server is short of CPU; 60 is a mild saving.', self::SAFE, ''],
        'heartbeat_frontend_interval' => ['environment', 'heartbeat', true, false, 'WordPress Heartbeat interval in seconds on the front end (0 = off).', null, 'Do not use 0: the Divi visual builder runs on the front end and uses Heartbeat for login and lock checks.', self::TEST_AFTER, 'Open the Divi builder on a page, wait two minutes, save: no "session expired" or lock message.'],
        'database_optimization' => ['environment', 'list', false, false, 'Weekly database clean-up tasks (deletes revisions, drafts, trash, spam).', null, 'Deletes revisions that Divi and this plugin use as restore points; choose it yourself in wp-admin if at all.', self::TEST_AFTER, ''],
        'optimize_html' => ['frontend', 'bool', true, false, 'Minifies the HTML of every page.', 1, 'Small gain; rarely breaks inline scripts.', self::TEST_AFTER, self::CHECK_PAGES],
        'optimize_css' => ['frontend', 'bool', true, false, 'Minifies CSS files.', 1, 'Smaller CSS; Divi\'s own static CSS is already compact, so test once.', self::TEST_AFTER, self::CHECK_PAGES],
        'combine_css' => ['frontend', 'bool', true, false, 'Combines CSS files into one.', 0, 'Known to break Divi layouts (per-page dynamic CSS and Theme Builder styles get mixed up or go stale). Manual only, never in a profile.', self::CAN_BREAK, self::CHECK_PAGES],
        'preload_combined_css' => ['frontend', 'bool', false, false, 'Preloads the combined CSS file (only with combine_css).', 0, 'Follows combine_css.', self::CAN_BREAK, ''],
        'optimize_javascript' => ['frontend', 'bool', true, false, 'Minifies JavaScript files.', 1, 'Smaller scripts; test the menu and sliders once.', self::TEST_AFTER, self::CHECK_PAGES],
        'combine_javascript' => ['frontend', 'bool', true, false, 'Combines JavaScript files into one.', 0, 'Known to break Divi (script order, inline scripts that expect jQuery). Manual only, never in a profile.', self::CAN_BREAK, self::CHECK_PAGES],
        'optimize_javascript_async' => ['frontend', 'bool', true, false, 'Defers render-blocking JavaScript.', 1, 'Better first paint; keep jQuery excluded (async_javascript_exclude) because Divi and inline scripts need it early.', self::TEST_AFTER, self::CHECK_PAGES],
        'optimize_web_fonts' => ['frontend', 'bool', true, false, 'Combines and preloads Google Fonts and adds font-display.', null, 'Optional: Divi has its own Google Fonts loading options; use one of the two and compare.', self::TEST_AFTER, 'Headings and body text use the right fonts on desktop and mobile.'],
        'remove_query_strings' => ['frontend', 'bool', true, false, 'Removes ?ver= from CSS/JS URLs.', 0, 'Browsers may keep old Divi CSS/JS after an update when the version is gone; little gain.', self::TEST_AFTER, self::CHECK_PAGES],
        'disable_emojis' => ['frontend', 'bool', true, false, 'Stops loading the WordPress emoji script.', 1, 'One script less; emojis still show as native characters.', self::SAFE, ''],
        'lazyload_images' => ['media', 'bool', true, false, 'Lazy-loads images, iframes and videos in content (replaces WordPress\'s own lazy loading).', 1, 'Less to download; exclude the hero image by its CSS class (excluded_lazy_load_classes) so it shows at once. Section background images are not affected.', self::TEST_AFTER, self::CHECK_LAZY],
        'webp_support' => ['media', 'bool', true, true, 'Creates WebP copies of new uploads and serves them (SiteGround server tool; existing images: "Generate WebP" in the plugin\'s Media page).', 1, 'Smaller images with no visual change.', self::SAFE, 'Images look the same; right-click > open image shows a .webp file.'],
        'compression_level' => ['media', 'number', false, true, 'Lossy/lossless compression of uploaded images (0 = off, 1-3; SiteGround server tool).', null, 'Rewrites image files; choose it yourself in wp-admin (keep backup_media on).', self::TEST_AFTER, ''],
        'backup_media' => ['media', 'bool', false, false, 'Keeps original images before compression.', 1, 'Keep originals if compression is used.', self::SAFE, ''],
        'resize_images' => ['media', 'number', false, false, 'Maximum width of new uploads in pixels (2560 = WordPress default).', null, 'Divi full-width images need at least 1920 px.', self::SAFE, ''],
    ];

    /** Exclude lists: list => [item kind, what it does]. Values are stored as a list of strings. */
    const LISTS = [
        'excluded_urls' => ['url', 'URL paths never cached (relative to the home URL, * as wildcard, e.g. "/checkout/*").'],
        'post_types_exclude' => ['post_type', 'Post types never cached.'],
        'minify_html_exclude' => ['url', 'URL paths whose HTML is not minified.'],
        'minify_css_exclude' => ['handle', 'Style handles not minified.'],
        'combine_css_exclude' => ['handle', 'Style handles kept out of the combined CSS.'],
        'minify_javascript_exclude' => ['handle', 'Script handles not minified.'],
        'combine_javascript_exclude' => ['handle', 'Script handles kept out of the combined JS.'],
        'async_javascript_exclude' => ['handle', 'Script handles never deferred (keep jquery, jquery-core and jquery-migrate here).'],
        'excluded_lazy_load_classes' => ['class', 'CSS classes on <img>, <iframe> or <video> that are never lazy-loaded (use it for the hero image).'],
        'excluded_lazy_load_media_types' => ['media_type', 'Media types left out of lazy loading.'],
    ];

    const LAZY_MEDIA_TYPES = ['lazyload_mobile', 'lazyload_iframes', 'lazyload_videos', 'lazyload_gravatars', 'lazyload_thumbnails', 'lazyload_responsive', 'lazyload_textwidgets', 'lazyload_shortcodes', 'lazyload_woocommerce'];
    const JQUERY_HANDLES = ['jquery', 'jquery-core', 'jquery-migrate'];
    const MAX_LIST = 200;

    /** @return string[] keys of the settings this plugin may change */
    public static function settableKeys(): array
    {
        $out = [];
        foreach (self::SETTINGS as $key => $def) {
            if ($def[2]) {
                $out[] = $key;
            }
        }
        return $out;
    }

    /** @param mixed $value raw stored option value @return mixed the value as reported */
    public static function readValue(string $key, $value)
    {
        $type = self::SETTINGS[$key][1];
        if ($type === 'bool') {
            return 1 === (int) (is_scalar($value) ? $value : 0) ? 1 : 0;
        }
        if ($type === 'heartbeat') {
            return $value === false || $value === null || $value === '' ? null : (int) $value;
        }
        if ($type === 'number') {
            return is_numeric($value) ? (int) $value : null;
        }
        return is_array($value) ? array_values(array_map('strval', $value)) : [];
    }

    /** setting => what must exist besides the option before its effect is real (files in wp-content, constants). */
    const EFFECT_NEEDS = [
        'file_caching' => ['advanced-cache.php', 'WP_CACHE'],
        'enable_memcached' => ['object-cache.php'],
    ];

    /** Settings that rewrite .htaccess (a copy of the file is kept in the snapshot). */
    const HTACCESS_SETTINGS = ['enable_gzip_compression', 'enable_browser_caching'];
    const HTACCESS_COPY_MAX = 204800;

    /**
     * Why a value from a snapshot must not be written back, or null. A front-end Heartbeat of 0 would break the Divi
     * builder, which runs on the front end.
     *
     * @param mixed $value
     */
    public static function unsafeToRestore(string $key, $value): ?string
    {
        if ($key === 'heartbeat_frontend_interval' && $value === 0) {
            return 'Heartbeat off on the front end would break the Divi visual builder';
        }
        return null;
    }

    /** Whether wp-config.php text switches the page cache constant on (a define line that is not commented out). */
    public static function wpCacheEnabledInConfig(string $text): bool
    {
        return preg_match('/^[ \t]*define\s*\(\s*[\'"]WP_CACHE[\'"]\s*,\s*true\s*\)/mi', $text) === 1;
    }

    /**
     * @param mixed $classes
     * @return string[] validated CSS classes; an empty list is valid (no extra class excluded)
     * @throws ToolException
     */
    public static function lazyClasses($classes, string $homeUrl): array
    {
        if (!is_array($classes) || ($classes !== [] && array_values($classes) !== $classes)) {
            throw new ToolException('"lazy_load_exclude_classes" must be a list of CSS class names (it may be empty).');
        }
        if ($classes === []) {
            return [];
        }
        $out = self::validateListEdits(['excluded_lazy_load_classes' => $classes], 'lazy_load_exclude_classes', $homeUrl);
        return $out['excluded_lazy_load_classes'];
    }

    /**
     * Blocks of an .htaccess text (a "# BEGIN x ... # END x" section or an "<IfModule ...> ... </IfModule>" section):
     * header line => list of full block texts.
     *
     * @return array<int, array{0: string, 1: string}> [header, text]
     */
    private static function htaccessBlocks(string $text): array
    {
        $blocks = [];
        $lines = preg_split('/\r\n|\n|\r/', $text);
        $n = count($lines);
        for ($i = 0; $i < $n; $i++) {
            $line = trim($lines[$i]);
            $end = null;
            if (preg_match('/^#\s*BEGIN\s+(.+)$/', $line, $m) === 1) {
                $end = '/^#\s*END\s+' . preg_quote(trim($m[1]), '/') . '\s*$/';
            } elseif (stripos($line, '<IfModule') === 0) {
                $end = '/^<\/IfModule>\s*$/i';
            }
            if ($end === null) {
                continue;
            }
            $depth = 1;
            $buf = [$lines[$i]];
            for ($j = $i + 1; $j < $n; $j++) {
                $buf[] = $lines[$j];
                $t = trim($lines[$j]);
                if ($end === '/^<\/IfModule>\s*$/i') {
                    if (stripos($t, '<IfModule') === 0) {
                        $depth++;
                    } elseif (preg_match($end, $t) === 1 && --$depth === 0) {
                        break;
                    }
                } elseif (preg_match($end, $t) === 1) {
                    break;
                }
            }
            $blocks[] = [$line, implode("\n", array_map('rtrim', $buf))];
            $i = $j;
        }
        return $blocks;
    }

    /**
     * Header lines of the .htaccess blocks that were in the old text and are gone or different in the new one.
     *
     * @return string[]
     */
    public static function blocksRemoved(string $before, string $after): array
    {
        $remaining = [];
        foreach (self::htaccessBlocks($after) as $b) {
            $remaining[] = $b[1];
        }
        $out = [];
        foreach (self::htaccessBlocks($before) as $b) {
            $pos = array_search($b[1], $remaining, true);
            if ($pos === false) {
                $out[] = $b[0];
            } else {
                unset($remaining[$pos]);
            }
        }
        return $out;
    }

    /**
     * Validates {key: value} for set_speed_settings.
     *
     * @param mixed $changes
     * @param bool $confirmDisableHeartbeat confirm_disable_heartbeat: allows 0 for the post and dashboard intervals
     * @param bool $confirmCanBreakLayout confirm_can_break_layout: allows switching on CSS/JS combining
     * @return array<string, int> normalised values (bool => 0/1, heartbeat => seconds)
     * @throws ToolException
     */
    public static function validateChanges($changes, bool $confirmDisableHeartbeat = false, bool $confirmCanBreakLayout = false): array
    {
        if ($changes === null) {
            return [];
        }
        if (is_object($changes)) {
            $changes = get_object_vars($changes);
        }
        if (!is_array($changes) || ($changes !== [] && array_values($changes) === $changes)) {
            throw new ToolException('"changes" must be an object {setting: value}. Settable: ' . implode(', ', self::settableKeys()) . '.');
        }
        $out = [];
        foreach ($changes as $key => $value) {
            $key = (string) $key;
            if (!isset(self::SETTINGS[$key])) {
                throw new ToolException(sprintf('Unknown Speed Optimizer setting "%s". Settable: %s.', $key, implode(', ', self::settableKeys())));
            }
            if (!self::SETTINGS[$key][2]) {
                throw new ToolException(sprintf('"%s" cannot be changed through the MCP: %s Change it yourself in wp-admin > Speed Optimizer if wanted.', $key, self::SETTINGS[$key][6]));
            }
            if (self::SETTINGS[$key][1] === 'bool') {
                if ($value === true || $value === 1 || $value === '1') {
                    $out[$key] = 1;
                } elseif ($value === false || $value === 0 || $value === '0') {
                    $out[$key] = 0;
                } else {
                    throw new ToolException(sprintf('"%s" must be true or false (or 1/0).', $key));
                }
                if ($out[$key] === 1 && self::SETTINGS[$key][7] === self::CAN_BREAK && !$confirmCanBreakLayout) {
                    throw new ToolException(sprintf('"%s" is known to break Divi layouts (%s) and is only switched on with confirm_can_break_layout: true, after the user explicitly asked for it. Nothing was changed.', $key, self::SETTINGS[$key][6]));
                }
            } else {
                if (!is_int($value) || !in_array($value, self::HEARTBEAT_VALUES, true)) {
                    throw new ToolException(sprintf('"%s" must be one of %s (seconds; 0 = Heartbeat off there).', $key, implode(', ', self::HEARTBEAT_VALUES)));
                }
                if ($value === 0 && $key === 'heartbeat_frontend_interval') {
                    throw new ToolException('"heartbeat_frontend_interval" cannot be 0: the Divi builder runs on the front end and needs Heartbeat for its login and lock checks. Use 15, 30, 60, 90 or 120 seconds, or leave it unset.');
                }
                if ($value === 0 && !$confirmDisableHeartbeat) {
                    throw new ToolException(sprintf('"%s" = 0 switches Heartbeat off (no autosave warnings or post locking in the editor). Only with confirm_disable_heartbeat: true, after the user agreed. Nothing was changed.', $key));
                }
                $out[$key] = $value;
            }
        }
        return $out;
    }

    /**
     * Validates exclude-list edits ({list: [items]}).
     *
     * @param mixed $edits
     * @return array<string, string[]>
     * @throws ToolException
     */
    public static function validateListEdits($edits, string $argName, string $homeUrl): array
    {
        if ($edits === null) {
            return [];
        }
        if (is_object($edits)) {
            $edits = get_object_vars($edits);
        }
        if (!is_array($edits) || ($edits !== [] && array_values($edits) === $edits)) {
            throw new ToolException(sprintf('"%s" must be an object {list: [items]}. Lists: %s.', $argName, implode(', ', array_keys(self::LISTS))));
        }
        $out = [];
        foreach ($edits as $list => $items) {
            $list = (string) $list;
            if (!isset(self::LISTS[$list])) {
                throw new ToolException(sprintf('Unknown exclude list "%s" in "%s". Lists: %s.', $list, $argName, implode(', ', array_keys(self::LISTS))));
            }
            if (!is_array($items) || array_values($items) !== $items || $items === []) {
                throw new ToolException(sprintf('"%s.%s" must be a non-empty list of strings.', $argName, $list));
            }
            foreach ($items as $item) {
                $clean = self::validateItem($list, $item, $homeUrl);
                if (!in_array($clean, $out[$list] ?? [], true)) {
                    $out[$list][] = $clean;
                }
            }
        }
        return $out;
    }

    /** @param mixed $item @throws ToolException */
    public static function validateItem(string $list, $item, string $homeUrl): string
    {
        if (!is_string($item) || trim($item) === '' || strlen($item) > 200) {
            throw new ToolException(sprintf('Items of "%s" must be non-empty text of at most 200 characters.', $list));
        }
        $item = trim($item);
        switch (self::LISTS[$list][0]) {
            case 'url':
                $home = rtrim($homeUrl, '/');
                if ($home !== '' && stripos($item, $home) === 0) {
                    $item = substr($item, strlen($home));
                }
                if (preg_match('#^/[A-Za-z0-9\-._~%!$&\'()*+,;=:@/?]*$#', $item) !== 1) {
                    throw new ToolException(sprintf('"%s" is not a URL path on this site. %s items are paths such as "/contact/" or "/shop/*" (a full URL of this site is shortened to its path).', $item, $list));
                }
                return $item;
            case 'post_type':
                if (preg_match('/^[a-z0-9_\-]{1,20}$/', $item) !== 1) {
                    throw new ToolException(sprintf('"%s" is not a post type name (lowercase letters, digits, _ and -; at most 20).', $item));
                }
                return $item;
            case 'handle':
                if (preg_match('/^[A-Za-z0-9_\-.]{1,100}$/', $item) !== 1) {
                    throw new ToolException(sprintf('"%s" is not a script or style handle (letters, digits, _ - and .), for example "jquery-core" or "divi-style".', $item));
                }
                return $item;
            case 'class':
                $item = ltrim($item, '.');
                if (preg_match('/^-?[_A-Za-z][_A-Za-z0-9\-]{0,99}$/', $item) !== 1) {
                    throw new ToolException(sprintf('"%s" is not a CSS class name (no dot, no spaces), for example "wp-image-123" or "no-lazy".', $item));
                }
                return $item;
            default:
                if (!in_array($item, self::LAZY_MEDIA_TYPES, true)) {
                    throw new ToolException(sprintf('"%s" is not a lazy-load media type. Valid: %s.', $item, implode(', ', self::LAZY_MEDIA_TYPES)));
                }
                return $item;
        }
    }

    /**
     * @param string[] $current
     * @param string[] $add
     * @param string[] $remove
     * @return string[]
     */
    public static function editList(array $current, array $add, array $remove): array
    {
        $out = [];
        foreach (array_merge(array_values($current), $add) as $item) {
            $item = (string) $item;
            if (!in_array($item, $remove, true) && !in_array($item, $out, true)) {
                $out[] = $item;
            }
        }
        if (count($out) > self::MAX_LIST) {
            throw new ToolException(sprintf('An exclude list can hold at most %d items.', self::MAX_LIST));
        }
        return $out;
    }

    /**
     * A profile as changes and list additions.
     *
     * @param string[] $present setting keys that exist in the installed plugin version
     * @param string[] $heroClasses CSS classes to keep out of lazy loading
     * @return array{changes: array<string, int>, list_add: array<string, string[]>, skipped: array<int, array{setting: string, reason: string}>, manual: array<int, array{setting: string, why: string}>, test_after: string[]}
     * @throws ToolException
     */
    public static function profile(string $name, bool $onSiteGround, array $present, array $heroClasses = []): array
    {
        if (!in_array($name, [self::SAFE, 'balanced'], true)) {
            throw new ToolException('"profile" must be "safe" or "balanced".');
        }
        $want = [
            'file_caching' => 1, 'autoflush_cache' => 1, 'enable_gzip_compression' => 1, 'enable_browser_caching' => 1,
            'optimize_html' => 1, 'disable_emojis' => 1, 'lazyload_images' => 1,
        ];
        if ($onSiteGround) {
            $want = ['enable_cache' => 1] + $want + ['webp_support' => 1];
        }
        $listAdd = [];
        if ($heroClasses !== []) {
            $listAdd['excluded_lazy_load_classes'] = $heroClasses;
        }
        if ($name === 'balanced') {
            $want += ['optimize_css' => 1, 'optimize_javascript' => 1, 'optimize_javascript_async' => 1];
            $listAdd['async_javascript_exclude'] = self::JQUERY_HANDLES;
        }
        $out = ['changes' => [], 'list_add' => $listAdd, 'skipped' => [], 'manual' => [], 'test_after' => []];
        if (!$onSiteGround) {
            foreach (['enable_cache', 'webp_support'] as $key) {
                $out['skipped'][] = ['setting' => $key, 'reason' => 'needs SiteGround hosting (not detected)'];
            }
        }
        foreach ($want as $key => $value) {
            if (!in_array($key, $present, true)) {
                $out['skipped'][] = ['setting' => $key, 'reason' => 'does not exist in the installed Speed Optimizer version'];
                continue;
            }
            $out['changes'][$key] = $value;
            if (self::SETTINGS[$key][7] !== self::SAFE) {
                $out['test_after'][] = $key;
            }
        }
        foreach (['combine_css', 'combine_javascript'] as $key) {
            $out['manual'][] = ['setting' => $key, 'why' => self::SETTINGS[$key][6]];
        }
        $out['manual'][] = ['setting' => 'optimize_web_fonts', 'why' => self::SETTINGS['optimize_web_fonts'][6]];
        if ($onSiteGround) {
            $out['manual'][] = ['setting' => 'enable_memcached', 'why' => 'Optional object cache: ' . self::SETTINGS['enable_memcached'][6]];
        }
        if ($name === self::SAFE) {
            $out['manual'][] = ['setting' => 'optimize_css, optimize_javascript, optimize_javascript_async', 'why' => 'Part of the "balanced" profile: switch them on one at a time after "safe" works, and test after each.'];
        }
        return $out;
    }

    /**
     * Keys whose wanted value differs from the current one.
     *
     * @param array<string, mixed> $current
     * @param array<string, int> $wanted
     * @return array<string, array{from: mixed, to: int}>
     */
    public static function diff(array $current, array $wanted): array
    {
        $out = [];
        foreach ($wanted as $key => $value) {
            $now = array_key_exists($key, $current) ? $current[$key] : null;
            if ($now !== $value) {
                $out[$key] = ['from' => $now, 'to' => $value];
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $values every setting
     * @param array<string, string[]> $lists every exclude list
     */
    public static function hash(array $values, array $lists): string
    {
        ksort($values);
        ksort($lists);
        return substr(sha1((string) json_encode(['v' => $values, 'l' => $lists])), 0, 16);
    }

    /**
     * Grouped description for get_speed_settings.
     *
     * @param array<string, mixed> $values current values; keys missing here do not exist in the installed version
     * @return array<string, array<string, array>>
     */
    public static function describe(array $values, bool $onSiteGround): array
    {
        $out = array_fill_keys(self::GROUPS, []);
        foreach (self::SETTINGS as $key => $def) {
            $entry = [
                'value' => array_key_exists($key, $values) ? $values[$key] : null,
                'what' => $def[4],
                'recommended_for_divi5' => ['value' => $def[5], 'reason' => $def[6]],
                'risk' => $def[7],
                'settable' => $def[2] && (!$def[3] || $onSiteGround),
            ];
            if (!array_key_exists($key, $values)) {
                $entry['settable'] = false;
                $entry['note'] = 'Not found in the installed Speed Optimizer version.';
            } elseif ($def[3] && !$onSiteGround) {
                $entry['note'] = 'Needs SiteGround hosting (not detected on this server).';
            } elseif (!$def[2]) {
                $entry['note'] = 'Change it in wp-admin > Speed Optimizer yourself.';
            }
            $out[$def[0]][$key] = $entry;
        }
        return $out;
    }
}
