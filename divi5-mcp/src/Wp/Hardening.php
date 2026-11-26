<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Admin\HardeningRules;

/**
 * Enforces the hardening switches stored in the autoloaded option divi5_mcp_hardening (apply_hardening sets them).
 * When every switch is off this costs one autoloaded option read and no query. Logged-in users, the REST API for
 * them (application passwords included), this plugin's routes and the Divi builder are never affected.
 *
 * Wiring: divi5-mcp.php calls \Divi5Mcp\Wp\Hardening::boot() right after the autoloader.
 */
final class Hardening
{
    const OPTION = 'divi5_mcp_hardening';

    /** @var array<string, bool> */
    private static $on = [];

    public static function boot(): void
    {
        try {
            $raw = get_option(self::OPTION, null);
            if ($raw === null) {
                // First run after an update: store the option (autoloaded) so later requests never query for it.
                add_option(self::OPTION, [], '', true);
                return;
            }
            if (!HardeningRules::anyOn($raw)) {
                return;
            }
            self::$on = HardeningRules::normaliseSwitches($raw);
            self::hooks();
        } catch (\Throwable $e) {
            // never break a request
        }
    }

    /** @return array<string, bool> */
    public static function switches(): array
    {
        return HardeningRules::normaliseSwitches(get_option(self::OPTION, []));
    }

    private static function hooks(): void
    {
        if (self::$on['disable_xmlrpc']) {
            add_filter('xmlrpc_enabled', '__return_false', 99);
            add_filter('xmlrpc_methods', [self::class, 'xmlrpcMethods'], 99);
            add_filter('wp_headers', [self::class, 'withoutPingbackHeader'], 99);
            add_filter('pings_open', '__return_false', 99);
            remove_action('wp_head', 'rsd_link');
            if (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST) {
                add_action('init', [self::class, 'refuseXmlRpc'], 0);
            }
        }
        if (self::$on['hide_rest_users'] || self::$on['disable_comments']) {
            add_filter('rest_pre_dispatch', [self::class, 'restGate'], 10, 3);
        }
        if (self::$on['block_author_enumeration']) {
            add_filter('request', [self::class, 'authorQuery'], 1);
            add_filter('oembed_response_data', [self::class, 'oembedWithoutAuthor'], 99);
        }
        if (self::$on['hide_user_sitemap']) {
            add_filter('wp_sitemaps_add_provider', [self::class, 'noUserSitemap'], 99, 2);
        }
        if (self::$on['hide_version']) {
            remove_action('wp_head', 'wp_generator');
            add_filter('the_generator', '__return_empty_string', 99);
            add_filter('script_loader_src', [self::class, 'hideVersion'], 99);
            add_filter('style_loader_src', [self::class, 'hideVersion'], 99);
        }
        if (self::$on['disable_file_editor']) {
            add_filter('map_meta_cap', [self::class, 'noFileEditor'], 99, 2);
        }
        if (self::$on['disable_comments']) {
            add_filter('comments_open', '__return_false', 99);
            add_filter('pings_open', '__return_false', 99);
            add_filter('comments_array', [self::class, 'noComments'], 99);
            add_filter('get_comments_number', [self::class, 'zeroComments'], 99);
            add_filter('feed_links_show_comments_feed', '__return_false', 99);
            add_action('template_redirect', [self::class, 'noCommentFeed'], 1);
            add_action('widgets_init', [self::class, 'noRecentCommentsWidget'], 99);
            add_action('init', [self::class, 'noLatestCommentsBlock'], 99);
        }
    }

    /** xmlrpc.php answers every request with a fault (403), before any method runs. */
    public static function refuseXmlRpc(): void
    {
        status_header(403);
        header('Content-Type: text/xml; charset=UTF-8');
        echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<methodResponse><fault><value><struct>'
            . '<member><name>faultCode</name><value><int>405</int></value></member>'
            . '<member><name>faultString</name><value><string>XML-RPC services are disabled on this site.</string></value></member>'
            . '</struct></value></fault></methodResponse>';
        exit;
    }

    /** XML-RPC answers no method at all (pingback.ping included). */
    public static function xmlrpcMethods($methods): array
    {
        return [];
    }

    /** @param mixed $headers */
    public static function withoutPingbackHeader($headers)
    {
        if (is_array($headers)) {
            unset($headers['X-Pingback']);
        }
        return $headers;
    }

    /** Pure: a /wp/v2/users route (any case; WordPress matches routes case-insensitively). */
    public static function isUsersRoute(string $route): bool
    {
        return preg_match('#^/wp/v2/users(/|$)#i', $route) === 1;
    }

    /** Pure: a /wp/v2/comments route (any case). */
    public static function isCommentsRoute(string $route): bool
    {
        return preg_match('#^/wp/v2/comments(/|$)#i', $route) === 1;
    }

    /**
     * /wp/v2/users (hide_rest_users) and /wp/v2/comments (disable_comments) for logged-out visitors: 401. Runs per
     * dispatched request, batch sub-requests included.
     *
     * @param mixed $result
     * @param mixed $server
     * @param mixed $request
     * @return mixed
     */
    public static function restGate($result, $server, $request)
    {
        if ($result !== null || !$request instanceof \WP_REST_Request || is_user_logged_in()) {
            return $result;
        }
        $route = (string) $request->get_route();
        if (!empty(self::$on['hide_rest_users']) && self::isUsersRoute($route)) {
            return new \WP_Error('rest_user_cannot_view', 'Sorry, you are not allowed to list users.', ['status' => 401]);
        }
        if (!empty(self::$on['disable_comments']) && self::isCommentsRoute($route)) {
            return new \WP_Error('rest_cannot_read', 'Comments are switched off on this site.', ['status' => 401]);
        }
        return $result;
    }

    /** @param mixed $data */
    public static function oembedWithoutAuthor($data)
    {
        if (is_array($data) && !is_user_logged_in()) {
            unset($data['author_url']);
        }
        return $data;
    }

    /**
     * @param mixed $provider
     * @param mixed $name
     * @return mixed
     */
    public static function noUserSitemap($provider, $name)
    {
        return $name === 'users' ? false : $provider;
    }

    public static function noCommentFeed(): void
    {
        if (function_exists('is_comment_feed') && is_comment_feed()) {
            wp_die(esc_html__('Comments are switched off on this site.'), '', ['response' => 404]);
        }
    }

    public static function noRecentCommentsWidget(): void
    {
        if (function_exists('unregister_widget')) {
            unregister_widget('WP_Widget_Recent_Comments');
        }
    }

    public static function noLatestCommentsBlock(): void
    {
        if (class_exists('WP_Block_Type_Registry') && \WP_Block_Type_Registry::get_instance()->is_registered('core/latest-comments')) {
            unregister_block_type('core/latest-comments');
        }
    }

    /**
     * ?author=N for logged-out visitors on the front end becomes a 404 (no redirect to /author/login/).
     *
     * @param mixed $vars
     * @return mixed
     */
    public static function authorQuery($vars)
    {
        // The query var, not only $_GET: WordPress also reads public query vars from a POST body.
        if (!is_array($vars) || is_admin() || (!isset($vars['author']) && !isset($_GET['author'])) || is_user_logged_in()) {
            return $vars;
        }
        unset($vars['author']);
        $vars['error'] = '404';
        return $vars;
    }

    /** @param mixed $src */
    public static function hideVersion($src)
    {
        if (!is_string($src) || is_admin() || strpos($src, 'ver=') === false) {
            return $src;
        }
        $version = (string) get_bloginfo('version');
        $parts = wp_parse_url($src);
        if (!is_array($parts) || empty($parts['query'])) {
            return $src;
        }
        parse_str((string) $parts['query'], $query);
        if (!isset($query['ver']) || (string) $query['ver'] !== $version) {
            return $src; // plugin and theme versions stay
        }
        return add_query_arg('ver', substr(wp_hash('divi5-mcp-ver-' . $version), 0, 10), $src);
    }

    /**
     * @param string[] $caps
     * @param string $cap
     * @return string[]
     */
    public static function noFileEditor($caps, $cap)
    {
        if (in_array($cap, ['edit_themes', 'edit_plugins', 'edit_files'], true)) {
            return ['do_not_allow'];
        }
        return $caps;
    }

    /** @param mixed $comments */
    public static function noComments($comments): array
    {
        return is_admin() ? (array) $comments : [];
    }

    /** @param mixed $count */
    public static function zeroComments($count)
    {
        return is_admin() ? $count : 0;
    }
}
