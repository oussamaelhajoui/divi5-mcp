<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Mcp\ToolException;

/**
 * Cache layers this plugin knows about: SiteGround Speed Optimizer (public purge functions), Divi static CSS, the
 * WordPress post cache. Every call into a third-party plugin is guarded and wrapped; nothing here is ever fatal.
 * Only names and booleans are reported, never option values.
 */
final class CacheService
{
    /** Read-only SiteGround Speed Optimizer switches (feature => option key), from the plugin's own CLI status code. */
    const SG_OPTIONS = [
        'dynamic_cache' => 'siteground_optimizer_enable_cache',
        'file_cache' => 'siteground_optimizer_file_caching',
        'memcached' => 'siteground_optimizer_enable_memcached',
        'autoflush_cache' => 'siteground_optimizer_autoflush_cache',
        'html_minify' => 'siteground_optimizer_optimize_html',
        'js_minify' => 'siteground_optimizer_optimize_javascript',
        'js_combine' => 'siteground_optimizer_combine_javascript',
        'css_minify' => 'siteground_optimizer_optimize_css',
        'css_combine' => 'siteground_optimizer_combine_css',
        'lazy_load_images' => 'siteground_optimizer_lazyload_images',
        'webp' => 'siteground_optimizer_webp_support',
        'web_fonts_optimization' => 'siteground_optimizer_optimize_web_fonts',
    ];

    public static function siteGroundPresent(): bool
    {
        return function_exists('sg_cachepress_purge_cache') || function_exists('sg_cachepress_purge_everything');
    }

    /** @return array<string, mixed> */
    public static function status(): array
    {
        $sg = ['present' => self::siteGroundPresent(), 'purge_function' => function_exists('sg_cachepress_purge_cache'), 'purge_everything_function' => function_exists('sg_cachepress_purge_everything')];
        if ($sg['present']) {
            $state = [];
            foreach (self::SG_OPTIONS as $name => $option) {
                try {
                    $state[$name] = 1 === (int) get_option($option);
                } catch (\Throwable $e) {
                    $state[$name] = false;
                }
            }
            $sg['features_enabled'] = $state;
        }
        $divi = [
            'present' => defined('ET_BUILDER_VERSION'),
            'static_css_clear_available' => self::diviClearAvailable(),
        ];
        return [
            'siteground_speed_optimizer' => $sg,
            'divi_static_css' => $divi,
            'object_cache_dropin' => function_exists('wp_using_ext_object_cache') ? (bool) wp_using_ext_object_cache() : false,
            'notes' => ['Only names and on/off states are shown. SiteGround purges its dynamic (NGINX) cache only on SiteGround hosting; elsewhere the call is a no-op.'],
        ];
    }

    private static function diviClearAvailable(): bool
    {
        try {
            return function_exists('et_core_page_resource_auto_clear')
                || (class_exists('ET_Core_PageResource') && method_exists('ET_Core_PageResource', 'remove_static_resources'));
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Pure: is $url on host $siteHost (http/https, no credentials)? */
    public static function isSameSite(string $url, string $siteHost): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['host']) || !isset($parts['scheme']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        return in_array(strtolower($parts['scheme']), ['http', 'https'], true) && strtolower($parts['host']) === strtolower($siteHost);
    }

    /**
     * @param array<string, mixed> $args post_id, url, everything
     * @return array<string, mixed>
     * @throws ToolException
     */
    public static function purge(array $args): array
    {
        $postId = isset($args['post_id']) && is_numeric($args['post_id']) ? (int) $args['post_id'] : 0;
        $url = isset($args['url']) && is_string($args['url']) ? trim($args['url']) : '';
        $everything = !empty($args['everything']) && filter_var($args['everything'], FILTER_VALIDATE_BOOLEAN);
        $given = ($postId > 0 ? 1 : 0) + ($url !== '' ? 1 : 0) + ($everything ? 1 : 0);
        if ($given !== 1) {
            throw new ToolException('Pass exactly one of post_id (a page or post), url (a URL on this site) or everything: true (whole site; needs manage_options).');
        }

        if ($everything) {
            if (!current_user_can('manage_options')) {
                throw new ToolException('Purging the whole site cache needs the manage_options capability. Pass post_id or url to purge one page.');
            }
            $layers = [];
            $layers[] = self::run('siteground_speed_optimizer', 'sg_cachepress_purge_everything', []);
            $layers[] = self::diviAll();
            $layers[] = self::flushObjectCache();
            return self::report('everything', null, $layers);
        }

        if ($postId > 0) {
            $post = get_post($postId);
            if (!$post) {
                throw new ToolException(sprintf('No post with ID %d. Use list_content to find valid IDs.', $postId));
            }
            if (!current_user_can('edit_post', $postId)) {
                throw new ToolException(sprintf('You may not edit post %d, so its cache cannot be purged through this tool.', $postId));
            }
            $link = get_permalink($postId);
            $target = is_string($link) && $link !== '' ? $link : '';
            return self::report('post', $target, self::purgePost($postId, $target));
        }

        $host = wp_parse_url(home_url('/'), PHP_URL_HOST);
        if (!is_string($host) || !self::isSameSite($url, $host)) {
            throw new ToolException('"url" must be a full http(s) URL on this site (' . (is_string($host) ? $host : 'unknown host') . ').');
        }
        $resolved = (int) url_to_postid($url);
        if ($resolved > 0) {
            if (!current_user_can('edit_post', $resolved)) {
                throw new ToolException('You may not edit the page behind this URL, so its cache cannot be purged through this tool.');
            }
        } elseif (!current_user_can('manage_options')) {
            throw new ToolException('This URL does not belong to a page or post you can edit; purging it needs manage_options.');
        }
        return self::report('url', $url, self::purgePost($resolved, $url));
    }

    /** @return array<int, array<string, string>> */
    public static function purgePost(int $postId, string $url): array
    {
        $layers = [];
        $layers[] = $url !== '' ? self::run('siteground_speed_optimizer', 'sg_cachepress_purge_cache', [$url]) : ['layer' => 'siteground_speed_optimizer', 'status' => 'skipped', 'note' => 'no public URL (draft)'];
        $layers[] = self::diviPost($postId);
        if ($postId > 0) {
            try {
                clean_post_cache($postId);
                $layers[] = ['layer' => 'wordpress_post_cache', 'status' => 'purged'];
            } catch (\Throwable $e) {
                $layers[] = ['layer' => 'wordpress_post_cache', 'status' => 'failed'];
            }
        }
        return $layers;
    }

    /**
     * Pure: what a SiteGround purge call can mean. The public purge functions return early (and return nothing) unless
     * the dynamic cache or the file cache is switched on, so the outcome is never "purged": either the caches are off
     * and the call would do nothing, or the purge was requested and cannot be verified.
     */
    public static function siteGroundVerdict(bool $dynamicCacheOn, bool $fileCacheOn): string
    {
        return $dynamicCacheOn || $fileCacheOn ? 'requested' : 'skipped';
    }

    /** @return array<string, string> */
    private static function run(string $layer, string $function, array $args): array
    {
        if (!function_exists($function)) {
            return ['layer' => $layer, 'status' => 'unavailable', 'note' => $function . '() does not exist (plugin not active).'];
        }
        try {
            $verdict = self::siteGroundVerdict(
                1 === (int) get_option(self::SG_OPTIONS['dynamic_cache']),
                1 === (int) get_option(self::SG_OPTIONS['file_cache'])
            );
            if ($verdict === 'skipped') {
                return ['layer' => $layer, 'status' => 'skipped', 'note' => 'SiteGround caching is off (neither the dynamic cache nor the file cache is enabled), so there is nothing to purge and ' . $function . '() was not called.'];
            }
            call_user_func_array($function, $args);
            return ['layer' => $layer, 'status' => 'requested', 'note' => 'Called ' . $function . '(); it returns nothing, so the purge cannot be verified from here.'];
        } catch (\Throwable $e) {
            return ['layer' => $layer, 'status' => 'failed', 'note' => get_class($e)];
        }
    }

    /** wp_cache_flush() only when SiteGround's memcached is on: otherwise the object cache is the plain per-request cache. */
    private static function flushObjectCache(): array
    {
        try {
            if (1 !== (int) get_option(self::SG_OPTIONS['memcached'])) {
                return ['layer' => 'wordpress_object_cache', 'status' => 'skipped', 'note' => "wp_cache_flush() was not called: it is only called when SiteGround's memcached option is on (it is off or SiteGround is not active)."];
            }
            wp_cache_flush();
            return ['layer' => 'wordpress_object_cache', 'status' => 'purged', 'note' => "Called wp_cache_flush() because SiteGround's memcached option is on."];
        } catch (\Throwable $e) {
            return ['layer' => 'wordpress_object_cache', 'status' => 'failed', 'note' => get_class($e)];
        }
    }

    /** @return array<string, string> */
    private static function diviPost(int $postId): array
    {
        try {
            if ($postId > 0 && class_exists('ET_Core_PageResource') && method_exists('ET_Core_PageResource', 'remove_static_resources')) {
                call_user_func(['ET_Core_PageResource', 'remove_static_resources'], $postId, 'all');
                return ['layer' => 'divi_static_css', 'status' => 'purged'];
            }
        } catch (\Throwable $e) {
            return ['layer' => 'divi_static_css', 'status' => 'failed', 'note' => get_class($e)];
        }
        return ['layer' => 'divi_static_css', 'status' => 'unavailable', 'note' => 'Divi static CSS clearing is not available.'];
    }

    /** @return array<string, string> */
    private static function diviAll(): array
    {
        try {
            if (function_exists('et_core_page_resource_auto_clear')) {
                et_core_page_resource_auto_clear();
                return ['layer' => 'divi_static_css', 'status' => 'purged'];
            }
            if (class_exists('ET_Core_PageResource') && method_exists('ET_Core_PageResource', 'remove_static_resources')) {
                call_user_func(['ET_Core_PageResource', 'remove_static_resources'], 'all', 'all');
                return ['layer' => 'divi_static_css', 'status' => 'purged'];
            }
        } catch (\Throwable $e) {
            return ['layer' => 'divi_static_css', 'status' => 'failed', 'note' => get_class($e)];
        }
        return ['layer' => 'divi_static_css', 'status' => 'unavailable', 'note' => 'Divi static CSS clearing is not available.'];
    }

    /**
     * @param array<int, array<string, string>> $layers
     * @return array<string, mixed>
     */
    public static function report(string $scope, ?string $url, array $layers): array
    {
        $by = ['purged' => [], 'requested' => [], 'skipped' => [], 'unavailable' => [], 'failed' => []];
        foreach ($layers as $layer) {
            if (isset($by[$layer['status']])) {
                $by[$layer['status']][] = $layer['layer'];
            }
        }
        return [
            'scope' => $scope,
            'url' => $url,
            'layers' => $layers,
            'purged' => $by['purged'],
            'requested' => $by['requested'],
            'skipped' => $by['skipped'],
            'unavailable' => $by['unavailable'],
            'failed' => $by['failed'],
            'note' => '"purged" lists only layers whose purge this tool did itself and can verify; "requested" means a plugin function was called that returns nothing (SiteGround). This tool cannot see the hosting NGINX layer, so check the live page if it still looks old.',
        ];
    }

    // ------------------------------------------------------ automatic purge after this plugin's own writes

    /** True while the current request is a call to this plugin's MCP route. */
    /** Post types whose change shows on every page: one whole-site purge at the end of the request instead of one per post. */
    const SITE_WIDE_TYPES = ['nav_menu_item', 'et_template', 'et_theme_builder', 'et_header_layout', 'et_body_layout', 'et_footer_layout'];
    /** Options whose change shows on every page (variables, presets, global colours, identity, front page). */
    const SITE_WIDE_OPTIONS = ['et_divi_global_variables', 'builder_global_presets_d5', 'et_divi_builder_global_presets_d5', 'et_divi', 'blogname', 'blogdescription', 'site_icon', 'show_on_front', 'page_on_front', 'page_for_posts'];

    /** @var bool */
    private static $siteWide = false;

    /** Ask for one whole-site purge when this MCP request ends. */
    public static function markSiteWide(): void
    {
        if (!self::$siteWide) {
            self::$siteWide = true;
            add_action('shutdown', [self::class, 'purgeSiteWide'], 5);
        }
    }

    /** updated_option / added_option listener, only during MCP requests. Never throws. */
    public static function onOptionChange($option): void
    {
        try {
            if (!is_string($option) || !self::isMcpRequest()) {
                return;
            }
            if (in_array($option, self::SITE_WIDE_OPTIONS, true) || strpos($option, 'theme_mods_') === 0) {
                self::markSiteWide();
            }
        } catch (\Throwable $e) {
            // best effort
        }
    }

    /** shutdown listener. Never throws. */
    public static function purgeSiteWide(): void
    {
        try {
            if (self::$siteWide && current_user_can('manage_options')) {
                self::$siteWide = false;
                self::purge(['everything' => true]);
            }
        } catch (\Throwable $e) {
            // best effort
        }
    }

    public static function isMcpRequest(): bool
    {
        $uri = isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '';
        $route = isset($_GET['rest_route']) && is_string($_GET['rest_route']) ? $_GET['rest_route'] : '';
        return strpos($uri, 'divi5-mcp/v1/mcp') !== false || strpos($route, 'divi5-mcp/v1/mcp') !== false;
    }

    /**
     * Pure: the URL a page used to have in the cache when an update takes a published page offline or moves its permalink;
     * an empty string when nothing stale is left behind.
     */
    public static function staleUrl(string $beforeStatus, string $afterStatus, string $beforeLink, string $afterLink): string
    {
        if ($beforeStatus !== 'publish' || $beforeLink === '') {
            return '';
        }
        return $afterStatus !== 'publish' || $beforeLink !== $afterLink ? $beforeLink : '';
    }

    /** post_updated listener: purge the old URL of a page that left "publish" or got a new permalink, only during MCP requests. Never throws. */
    public static function onPostUpdated($postId, $after = null, $before = null): void
    {
        try {
            $postId = (int) $postId;
            if ($postId < 1 || !is_object($after) || !is_object($before) || !self::isMcpRequest() || wp_is_post_revision($postId)) {
                return;
            }
            $old = get_permalink($before);
            $new = get_permalink($after);
            $stale = self::staleUrl((string) $before->post_status, (string) $after->post_status, is_string($old) ? $old : '', is_string($new) ? $new : '');
            if ($stale !== '') {
                self::purgePost($postId, $stale);
            }
        } catch (\Throwable $e) {
            // best effort
        }
    }

    /** save_post listener. Purges the saved post's URL, only during MCP requests. Never throws. */
    public static function onSavePost($postId, $post = null): void
    {
        try {
            $postId = (int) $postId;
            if ($postId < 1 || !self::isMcpRequest() || wp_is_post_revision($postId) || wp_is_post_autosave($postId)) {
                return;
            }
            if (in_array((string) get_post_type($postId), self::SITE_WIDE_TYPES, true)) {
                self::markSiteWide();
                return;
            }
            if (get_post_status($postId) !== 'publish') {
                return;
            }
            $link = get_permalink($postId);
            if (is_string($link) && $link !== '') {
                self::purgePost($postId, $link);
            }
        } catch (\Throwable $e) {
            // best effort
        }
    }
}
