<?php
namespace Divi5Mcp\Wp\OAuth;

use Divi5Mcp\OAuth\BearerScope;
use Divi5Mcp\OAuth\ResourceUri;
use Divi5Mcp\OAuth\Tokens;
use Divi5Mcp\Wp\RestController;

/**
 * Logs a request in with an OAuth access token, for the MCP endpoint only.
 *
 * The token counts when the request comes in through the front controller (never wp-admin, admin-ajax, XML-RPC or
 * cron) and everything WordPress could take the REST route from names the MCP route. Once WordPress has parsed the
 * request the route is checked again; anything else is logged out before a handler runs.
 */
final class BearerAuth
{
    /** @var bool */
    private static $decided = false;
    /** @var array{grant_id: int, user_id: int, app: string, resource: string}|null */
    private static $connection = null;
    /** @var bool a bearer token was sent to the MCP route (valid or not) */
    private static $presented = false;
    /** @var bool the connection's resource was compared with this site's MCP URL */
    private static $siteChecked = false;

    public static function register(): void
    {
        // After cookies (10) and application passwords (20).
        add_filter('determine_current_user', [self::class, 'determine'], 30);
        // Before rest_api_loaded (10) serves the request.
        add_action('parse_request', [self::class, 'verifyRoute'], 1);
        // Like application passwords: tells the cookie check (100) that this request is already authenticated.
        add_filter('rest_authentication_errors', [self::class, 'authenticated'], 90);
    }

    /**
     * @param mixed $userId
     * @return mixed
     */
    public static function determine($userId)
    {
        if (self::$decided) {
            return self::$presented ? (self::$connection !== null ? self::$connection['user_id'] : false) : $userId;
        }
        self::$decided = true;
        try {
            $token = Tokens::bearer(self::authorizationHeader());
            if ($token === null || !self::forMcpRoute()) {
                return $userId;
            }
            self::$presented = true;
            if (!OAuthSettings::mcpOn() || !OAuthSettings::oauthOn()) {
                return false;
            }
            self::$connection = OAuthStore::access($token);
            // Another plugin may ask for the current user before WordPress can build REST URLs; the comparison with
            // this site's MCP URL then waits for verifyRoute().
            if (self::$connection !== null && isset($GLOBALS['wp_rewrite'])) {
                self::$connection = self::forThisSite(self::$connection) ? self::$connection : null;
                self::$siteChecked = true;
            }
        } catch (\Throwable $e) {
            self::$connection = null;
        }
        return self::$connection !== null ? self::$connection['user_id'] : (self::$presented ? false : $userId);
    }

    /**
     * The Authorization header. Some servers hide it from PHP; WordPress's .htaccess rule and CGI setups pass it on as
     * REDIRECT_HTTP_AUTHORIZATION, and Apache still knows it through its own API.
     */
    private static function authorizationHeader(): ?string
    {
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'REDIRECT_REDIRECT_HTTP_AUTHORIZATION'] as $key) {
            if (isset($_SERVER[$key]) && is_string($_SERVER[$key]) && $_SERVER[$key] !== '') {
                return $_SERVER[$key];
            }
        }
        if (function_exists('getallheaders')) {
            foreach ((array) getallheaders() as $name => $value) {
                if (strtolower((string) $name) === 'authorization' && is_string($value) && $value !== '') {
                    return $value;
                }
            }
        }
        return null;
    }

    private static function forMcpRoute(): bool
    {
        if (is_admin() || wp_doing_ajax() || wp_doing_cron() || defined('XMLRPC_REQUEST') || (defined('WP_CLI') && WP_CLI)) {
            return false;
        }
        $script = isset($_SERVER['SCRIPT_FILENAME']) && is_string($_SERVER['SCRIPT_FILENAME']) ? basename($_SERVER['SCRIPT_FILENAME']) : '';
        if ($script !== 'index.php') {
            return false;
        }
        $uri = isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '';
        $prefix = function_exists('rest_get_url_prefix') ? (string) rest_get_url_prefix() : 'wp-json';
        return BearerScope::allowed(
            array_key_exists('rest_route', $_POST) ? $_POST['rest_route'] : null,
            array_key_exists('rest_route', $_GET) ? $_GET['rest_route'] : null,
            RestController::requestedRoute($uri, '', $prefix),
            OAuthSettings::MCP_ROUTE
        );
    }

    /**
     * WordPress has parsed the request: a token login stands only when the request is going to the MCP route.
     *
     * @param mixed $wp
     */
    public static function verifyRoute($wp): void
    {
        if (self::$connection === null) {
            return;
        }
        $route = is_object($wp) && isset($wp->query_vars['rest_route']) ? $wp->query_vars['rest_route'] : null;
        $ok = BearerScope::sameRoute($route, OAuthSettings::MCP_ROUTE);
        try {
            $ok = $ok && (self::$siteChecked || self::forThisSite(self::$connection));
        } catch (\Throwable $e) {
            $ok = false;
        }
        if (!$ok) {
            self::$connection = null;
            wp_set_current_user(0);
        }
    }

    /**
     * The token was issued for this site's MCP URL, and OAuth can be offered here at all (https, no plain permalinks).
     *
     * @param array{grant_id: int, user_id: int, app: string, resource: string} $connection
     */
    private static function forThisSite(array $connection): bool
    {
        return OAuthSettings::available() && ResourceUri::same($connection['resource'], OAuthSettings::resource());
    }

    /**
     * @param mixed $result
     * @return mixed
     */
    public static function authenticated($result)
    {
        if (!empty($result) || self::$connection === null) {
            return $result;
        }
        return get_current_user_id() === self::$connection['user_id'] ? true : $result;
    }

    /** The name of the connected app this request is made by; '' for application passwords and cookies. */
    public static function appName(): string
    {
        return self::$connection !== null ? self::$connection['app'] : '';
    }

    /** A bearer token was sent to the MCP route, whether it was valid or not. */
    public static function presented(): bool
    {
        return self::$presented;
    }
}
