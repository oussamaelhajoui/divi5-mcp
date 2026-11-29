<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Guard\Guard;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Mcp\Transport;
use Divi5Mcp\Tools\Providers;

final class RestController
{
    const REST_NAMESPACE = 'divi5-mcp/v1';
    const ROUTE = '/mcp';

    public function register(): void
    {
        register_rest_route(self::REST_NAMESPACE, self::ROUTE, [
            [
                'methods' => 'POST',
                'callback' => [$this, 'handlePost'],
                'permission_callback' => [$this, 'permission'],
            ],
            [
                'methods' => 'GET',
                'callback' => [$this, 'handleGet'],
                'permission_callback' => '__return_true',
            ],
        ]);

        // One-time upload links: the token in the X-Divi5-Upload-Token header is the credential (no cookie, no application password).
        register_rest_route(self::REST_NAMESPACE, '/upload', [
            [
                'methods' => 'POST',
                'callback' => [UploadLink::class, 'handle'],
                'permission_callback' => [UploadLink::class, 'permission'],
            ],
        ]);

        // Health check of update_self / rollback_self: a one-time token from the loopback request is the credential.
        register_rest_route(self::REST_NAMESPACE, '/health', [
            [
                'methods' => 'POST',
                'callback' => [SelfUpdate::class, 'healthAnswer'],
                'permission_callback' => [SelfUpdate::class, 'healthPermission'],
            ],
        ]);

        // The upload route authenticates by its token only: a stray _wpnonce must not trigger WordPress's cookie check.
        add_filter('rest_authentication_errors', [$this, 'ignoreNonceOnUpload'], 1);

        add_filter('rest_pre_serve_request', [$this, 'serveEmptyBodyForNotifications'], 10, 4);

        // WordPress answers its own rest_invalid_json for a cut-off body sent as application/json; show the plugin's hint instead.
        add_filter('rest_pre_dispatch', [$this, 'parseErrorForInvalidJson'], 10, 3);
    }

    /**
     * For a logged-in caller whose body to the MCP route is not valid JSON, answer with the plugin's JSON-RPC parse error
     * (which says the call was probably cut off) before WordPress's generic invalid-JSON error. Everything else is untouched.
     *
     * @param mixed $result
     * @param mixed $server
     * @param \WP_REST_Request $request
     * @return mixed
     */
    public function parseErrorForInvalidJson($result, $server, $request)
    {
        if ($result !== null || !($request instanceof \WP_REST_Request) || $request->get_method() !== 'POST'
            || $request->get_route() !== '/' . self::REST_NAMESPACE . self::ROUTE || !is_user_logged_in()) {
            return $result;
        }
        $body = $request->get_body();
        if (is_string($body) && $body !== '') {
            json_decode($body);
            if (json_last_error() !== JSON_ERROR_NONE) {
                return new \WP_REST_Response(Transport::parseError(), 400);
            }
        }
        return $result;
    }

    /**
     * @param mixed $result
     * @return mixed
     */
    public function ignoreNonceOnUpload($result)
    {
        $uri = isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '';
        $param = isset($_GET['rest_route']) && is_string($_GET['rest_route']) ? $_GET['rest_route'] : '';
        $prefix = function_exists('rest_get_url_prefix') ? (string) rest_get_url_prefix() : 'wp-json';
        if (self::requestedRoute($uri, $param, $prefix) === '/' . self::REST_NAMESPACE . '/upload') {
            unset($_REQUEST['_wpnonce'], $_GET['_wpnonce'], $_POST['_wpnonce']);
            if (isset($_SERVER['HTTP_X_WP_NONCE'])) {
                unset($_SERVER['HTTP_X_WP_NONCE']);
            }
        }
        return $result;
    }

    /**
     * The REST route a request is for, as "/namespace/route" without a trailing slash: the rest_route parameter when
     * present (plain permalinks), else the part of the URL path after "/wp-json/". Pure.
     */
    public static function requestedRoute(string $uri, string $restRouteParam, string $prefix): string
    {
        if ($restRouteParam !== '') {
            $route = $restRouteParam;
        } else {
            $path = parse_url($uri, PHP_URL_PATH);
            $path = is_string($path) ? $path : '';
            $marker = '/' . trim($prefix, '/') . '/';
            $at = strpos($path, $marker);
            $route = $at === false ? '' : substr($path, $at + strlen($marker) - 1);
        }
        $route = '/' . trim($route, '/');
        return $route === '/' ? '' : $route;
    }

    /** @return true|\WP_Error */
    public function permission()
    {
        // The "MCP access" switch is enforced here, in the handler, so no spelling of the route gets around it.
        if (!OAuth\OAuthSettings::mcpOn()) {
            return new \WP_Error('divi5_mcp_disabled', OAuth\OAuthSettings::DISABLED_MESSAGE, ['status' => 403]);
        }
        if (is_user_logged_in()) {
            return true;
        }
        return new \WP_Error(
            'divi5_mcp_unauthorized',
            'Authentication required. Send an Authorization: Basic header built from a WordPress username and application password.',
            ['status' => 401]
        );
    }

    public function handleGet(\WP_REST_Request $request): \WP_REST_Response
    {
        $response = new \WP_REST_Response(
            ['error' => 'This MCP endpoint accepts POST only; server-initiated streams are not offered.'],
            405
        );
        $response->header('Allow', 'POST');
        return $response;
    }

    public function handlePost(\WP_REST_Request $request): \WP_REST_Response
    {
        $message = json_decode($request->get_body(), true);
        if ($message === null && json_last_error() !== JSON_ERROR_NONE) {
            return new \WP_REST_Response(Transport::parseError(), 400);
        }

        AppPasswordClients::seen();

        // Second decode without assoc: only objects keep [] and {} apart for the tools.
        $raw = json_decode($request->get_body());

        $reply = $this->transport()->handle($message, $raw);
        if ($reply === null) {
            return new \WP_REST_Response(null, 202);
        }

        return new \WP_REST_Response($reply, 200);
    }

    /**
     * A JSON-RPC notification is answered with 202 and no body. Without this
     * WordPress would print the JSON literal "null".
     *
     * @param bool $served
     * @param \WP_HTTP_Response $result
     * @param \WP_REST_Request $request
     * @param \WP_REST_Server $server
     */
    public function serveEmptyBodyForNotifications($served, $result, $request, $server): bool
    {
        if (
            !$served
            && $request->get_route() === '/' . self::REST_NAMESPACE . self::ROUTE
            && $result->get_status() === 202
        ) {
            return true;
        }
        return (bool) $served;
    }

    /** Every tool of every available provider (groups and capabilities are applied later by the Guard). */
    public static function registry(): ToolRegistry
    {
        $registry = new ToolRegistry();
        foreach (Providers::all() as $provider) {
            try {
                if ($provider::available()) {
                    $provider::register($registry);
                }
            } catch (\Throwable $e) {
                continue;
            }
        }
        return $registry;
    }

    private function transport(): Transport
    {
        $registry = self::registry();
        $user = wp_get_current_user();
        // Test stacks may raise the hourly limit of dangerous calls; production always uses the fixed limit.
        $perHour = defined('DIVI5_MCP_TESTING') ? (int) apply_filters('divi5_mcp_dangerous_per_hour', Transport::DANGEROUS_PER_HOUR) : Transport::DANGEROUS_PER_HOUR;

        return new Transport(
            $registry,
            new Guard(new WpAccess()),
            ['name' => 'divi5-mcp', 'version' => DIVI5_MCP_VERSION],
            new \Divi5Mcp\Guard\Confirmation(new OptionConfirmationStore(), (int) $user->ID, null, null, (string) $user->user_login, (string) wp_salt('auth')),
            new AuditLog(),
            new DbRateLimiter((int) $user->ID),
            $perHour
        );
    }
}
