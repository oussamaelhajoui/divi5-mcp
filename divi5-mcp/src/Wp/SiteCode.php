<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Site\SiteCodeRules;

/**
 * Prints the site code snippets (set_site_code) on the FRONT END only: wp_head, wp_body_open and wp_footer. Never on
 * wp-admin, feeds, REST, AJAX, embeds or the Divi visual builder, so a broken snippet cannot lock anyone out of
 * wp-admin. Driven by one autoloaded option; with no snippet it costs that one read and adds no hook.
 *
 * Wiring: FeatureBoot::boot() calls SiteCode::boot().
 */
final class SiteCode
{
    const OPTION = 'divi5_mcp_site_code';
    /** Divi prints <meta name="viewport" ... user-scalable=0> from this wp_head callback (Divi theme functions.php). */
    const DIVI_VIEWPORT_CALLBACK = 'et_add_viewport_meta';

    /** @var array<int, array<string, mixed>> */
    private static $snippets = [];
    /** @var bool */
    private static $viewportReplaced = false;

    /** @return array<int, array<string, mixed>> */
    public static function stored(): array
    {
        $raw = get_option(self::OPTION, []);
        return is_array($raw) ? array_values(array_filter($raw, 'is_array')) : [];
    }

    public static function boot(): void
    {
        try {
            $raw = get_option(self::OPTION, null);
            if ($raw === null) {
                add_option(self::OPTION, [], '', true);
                return;
            }
            if (!is_array($raw) || SiteCodeRules::activeCount($raw) === 0 || is_admin()) {
                return;
            }
            self::$snippets = array_values(array_filter($raw, 'is_array'));
            add_action('wp', [self::class, 'prepare'], 99);
            add_action('wp_head', [self::class, 'printHead'], 1);
            add_action('wp_body_open', [self::class, 'printBodyOpen'], 1);
            add_action('wp_footer', [self::class, 'printFooter'], 20);
        } catch (\Throwable $e) {
            // never break a request
        }
    }

    /** True on a normal front-end page view. */
    public static function frontEnd(): bool
    {
        try {
            if (is_admin() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST) || (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST)
                || (defined('WP_CLI') && WP_CLI) || is_feed() || is_embed() || is_robots() || (function_exists('is_favicon') && is_favicon())) {
                return false;
            }
            return !self::builder();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** The Divi visual builder (or its preview) is loading this page. */
    public static function builder(): bool
    {
        foreach (['et_fb', 'et_bfb', 'et_pb_preview', 'et_tb'] as $param) {
            if (isset($_GET[$param])) {
                return true;
            }
        }
        try {
            return function_exists('et_core_is_fb_enabled') && et_core_is_fb_enabled();
        } catch (\Throwable $e) {
            return false;
        }
    }

    private static function postId(): int
    {
        try {
            return is_singular() ? (int) get_queried_object_id() : 0;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** On "wp": replace Divi's viewport meta when a viewport_zoom snippet applies (remove its action, print one meta). */
    public static function prepare(): void
    {
        try {
            if (!self::frontEnd() || !SiteCodeRules::wantsViewport(self::$snippets, self::postId())) {
                return;
            }
            $priority = has_action('wp_head', self::DIVI_VIEWPORT_CALLBACK);
            if ($priority !== false) {
                remove_action('wp_head', self::DIVI_VIEWPORT_CALLBACK, (int) $priority);
                self::$viewportReplaced = true;
            }
        } catch (\Throwable $e) {
            // never break a page
        }
    }

    public static function printHead(): void
    {
        self::output('head');
    }

    public static function printBodyOpen(): void
    {
        self::output('body_open');
    }

    public static function printFooter(): void
    {
        self::output('footer');
    }

    private static function output(string $location): void
    {
        try {
            if (!self::frontEnd()) {
                return;
            }
            echo SiteCodeRules::render(self::$snippets, $location, self::postId(), self::$viewportReplaced);
        } catch (\Throwable $e) {
            // never break a page
        }
    }
}
