<?php
namespace Divi5Mcp\Wp\OAuth;

use Divi5Mcp\OAuth\ClientRules;
use Divi5Mcp\OAuth\Metadata;
use Divi5Mcp\OAuth\ResourceUri;
use Divi5Mcp\OAuth\Tokens;
use Divi5Mcp\Wp\RestController;

/**
 * The OAuth endpoints that are not screens: discovery documents (well-known URLs and REST routes), client registration,
 * the token and revocation endpoints, the redirect to the consent screen, and the gate of the two switches.
 *
 * Written against the MCP authorization specification, revision 2026-07-28 (and its predecessors 2025-11-25 and
 * 2025-06-18), RFC 9728, RFC 8414, RFC 7591, RFC 7636, RFC 8707, RFC 9207 and RFC 7009.
 */
final class OAuthRoutes
{
    const NS = RestController::REST_NAMESPACE;

    public static function register(): void
    {
        add_action('init', [self::class, 'serveWellKnown'], 0);
        add_action('rest_api_init', [self::class, 'routes']);
        add_filter('rest_pre_dispatch', [self::class, 'gate'], 1, 3);
        add_filter('rest_post_dispatch', [self::class, 'challenge'], 10, 3);
        add_filter('rest_pre_serve_request', [self::class, 'headers'], 20, 4);
        add_filter('rest_allowed_cors_headers', [self::class, 'allowedHeaders'], 10, 2);
        add_filter('rest_exposed_cors_headers', [self::class, 'exposedHeaders'], 10, 2);
    }

    public static function routes(): void
    {
        // Open to callers without a login, but only while the switches allow it (checked in the handler's own
        // permission callback, so no spelling of the route gets around them).
        $public = [self::class, 'permission'];
        $get = function (string $route, string $method) use ($public) {
            register_rest_route(self::NS, $route, ['methods' => 'GET', 'callback' => [self::class, $method], 'permission_callback' => $public]);
        };
        $post = function (string $route, string $method) use ($public) {
            register_rest_route(self::NS, $route, ['methods' => 'POST', 'callback' => [self::class, $method], 'permission_callback' => $public]);
        };
        // Fallbacks for hosts that never pass /.well-known/ to WordPress. The 401 of the MCP endpoint points at the
        // first; the last two are where "issuer + /.well-known/..." lands.
        $get('/oauth/protected-resource', 'protectedResource');
        $get('/oauth/authorization-server', 'authorizationServer');
        $get('/oauth/\.well-known/oauth-authorization-server', 'authorizationServer');
        $get('/oauth/\.well-known/openid-configuration', 'openidConfiguration');
        $get('/oauth/jwks', 'jwks');
        $get('/oauth/authorize', 'authorize');
        $post('/oauth/register', 'registerClient');
        $post('/oauth/token', 'token');
        $post('/oauth/revoke', 'revoke');
    }

    // ------------------------------------------------------------------ switches

    /** WordPress matches routes without regard to case and tolerates a trailing line break; so does this. */
    private static function normal(string $route): string
    {
        return strtolower(trim($route));
    }

    private static function isOAuthRoute(string $route): bool
    {
        return strpos(self::normal($route) . '/', OAuthSettings::OAUTH_BASE . '/') === 0;
    }

    /**
     * The permission callback of every OAuth REST route: MCP access off answers 403, OAuth off (or not possible on
     * this site) answers 404.
     *
     * @return true|\WP_Error
     */
    public static function permission()
    {
        if (!OAuthSettings::mcpOn()) {
            return new \WP_Error('divi5_mcp_disabled', OAuthSettings::DISABLED_MESSAGE, ['status' => 403]);
        }
        if (!OAuthSettings::available()) {
            return new \WP_Error('divi5_mcp_oauth_unavailable', (string) OAuthSettings::problem(), ['status' => 404]);
        }
        return true;
    }

    /**
     * The same refusals as the permission callbacks (RestController, UploadLink, permission() above), but with an
     * OAuth error body where clients expect one. The switches do not depend on this filter.
     *
     * MCP access off: the MCP endpoint, the upload route and every OAuth endpoint answer 403, whatever the login.
     * OAuth off (or not possible on this site): the OAuth endpoints answer 404, so clients find nothing to discover.
     *
     * @param mixed $result
     * @param mixed $server
     * @param mixed $request
     * @return mixed
     */
    public static function gate($result, $server, $request)
    {
        if ($result !== null || !($request instanceof \WP_REST_Request)) {
            return $result;
        }
        $route = self::normal((string) $request->get_route());
        $oauth = self::isOAuthRoute($route);
        if (!$oauth && $route !== OAuthSettings::MCP_ROUTE && $route !== '/' . self::NS . '/upload') {
            return $result;
        }
        if (!OAuthSettings::mcpOn()) {
            return $oauth
                ? self::oauthError('access_denied', OAuthSettings::DISABLED_MESSAGE, 403)
                : new \WP_Error('divi5_mcp_disabled', OAuthSettings::DISABLED_MESSAGE, ['status' => 403]);
        }
        if ($oauth && !OAuthSettings::available()) {
            return self::oauthError('not_found', (string) OAuthSettings::problem(), 404);
        }
        return $result;
    }

    /**
     * A 401 of the MCP endpoint tells OAuth clients where the resource metadata is (RFC 9728 5.1). The JSON body with
     * its application-password hint stays as it is.
     *
     * @param mixed $response
     * @param mixed $server
     * @param mixed $request
     * @return mixed
     */
    public static function challenge($response, $server, $request)
    {
        if ($response instanceof \WP_HTTP_Response && $request instanceof \WP_REST_Request
            && $request->get_route() === OAuthSettings::MCP_ROUTE && (int) $response->get_status() === 401 && OAuthSettings::available()) {
            $response->header('WWW-Authenticate', Metadata::challenge(OAuthSettings::endpoint('protected-resource'), BearerAuth::presented()));
        }
        return $response;
    }

    /**
     * OAuth answers are never cached, and browser-based clients may read them from any origin: they carry no cookie
     * and no credential of the visitor, so the wildcard replaces WordPress's "this origin, with credentials".
     *
     * @param mixed $served
     * @param mixed $result
     * @param mixed $request
     * @param mixed $server
     * @return mixed
     */
    public static function headers($served, $result, $request, $server)
    {
        if ($request instanceof \WP_REST_Request && self::isOAuthRoute((string) $request->get_route()) && !headers_sent()) {
            header('Cache-Control: no-store');
            header('Pragma: no-cache');
            if (self::normal((string) $request->get_route()) !== OAuthSettings::OAUTH_BASE . '/authorize') {
                header('Access-Control-Allow-Origin: *');
                header_remove('Access-Control-Allow-Credentials');
            }
        }
        return $served;
    }

    private static function isOurRequest($request): bool
    {
        if (!($request instanceof \WP_REST_Request)) {
            return false;
        }
        $route = self::normal((string) $request->get_route());
        return $route === OAuthSettings::MCP_ROUTE || self::isOAuthRoute($route);
    }

    /**
     * Browser-based MCP clients send the protocol headers; without these a preflight of the MCP endpoint fails.
     *
     * @param mixed $headers
     * @param mixed $request
     * @return mixed
     */
    public static function allowedHeaders($headers, $request = null)
    {
        if (is_array($headers) && self::isOurRequest($request)) {
            $headers = array_values(array_unique(array_merge($headers, ['MCP-Protocol-Version', 'Mcp-Session-Id', 'Accept'])));
        }
        return $headers;
    }

    /**
     * @param mixed $headers
     * @param mixed $request
     * @return mixed
     */
    public static function exposedHeaders($headers, $request = null)
    {
        if (is_array($headers) && self::isOurRequest($request)) {
            $headers = array_values(array_unique(array_merge($headers, ['WWW-Authenticate'])));
        }
        return $headers;
    }

    // ------------------------------------------------------------------ discovery

    /** The site's name without markup, for the resource metadata. */
    private static function resourceName(): string
    {
        $name = trim(wp_strip_all_tags(wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES)));
        return $name === '' ? 'Divi 5 MCP' : 'Divi 5 MCP: ' . $name;
    }

    /** @return array<string, mixed> */
    private static function document(string $which): array
    {
        if ($which === 'resource') {
            return Metadata::protectedResource(OAuthSettings::resource(), OAuthSettings::issuer(), self::resourceName());
        }
        return Metadata::authorizationServer(OAuthSettings::urls(), ClientDirectory::documentsSupported(), $which === 'openid');
    }

    public static function protectedResource(): \WP_REST_Response
    {
        return new \WP_REST_Response(self::document('resource'), 200);
    }

    public static function authorizationServer(): \WP_REST_Response
    {
        return new \WP_REST_Response(self::document('server'), 200);
    }

    public static function openidConfiguration(): \WP_REST_Response
    {
        return new \WP_REST_Response(self::document('openid'), 200);
    }

    /** No keys: tokens are opaque and no ID tokens are issued. Present because the OpenID discovery format names it. */
    public static function jwks(): \WP_REST_Response
    {
        return new \WP_REST_Response(['keys' => []], 200);
    }

    /**
     * /.well-known/oauth-protected-resource[/...] and /.well-known/oauth-authorization-server[/...] are not REST
     * routes: answered here, before WordPress looks for a page. Runs on init, costs one string search otherwise.
     */
    public static function serveWellKnown(): void
    {
        $uri = isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '';
        if (strpos($uri, '/.well-known/o') === false) {
            return;
        }
        try {
            $path = parse_url($uri, PHP_URL_PATH);
            $which = Metadata::wellKnown(
                is_string($path) ? $path : '',
                (string) parse_url(home_url(), PHP_URL_PATH),
                (string) parse_url(OAuthSettings::resource(), PHP_URL_PATH),
                (string) parse_url(OAuthSettings::issuer(), PHP_URL_PATH)
            );
            if ($which === null || ResourceUri::serverProblem(OAuthSettings::resource()) === 'plain permalinks') {
                return;
            }
            $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';
            $available = OAuthSettings::available();
            $body = $available ? self::document($which) : ['error' => 'not_found', 'error_description' => (string) OAuthSettings::problem()];
        } catch (\Throwable $e) {
            return;
        }
        nocache_headers();
        header('Cache-Control: no-store');
        header('Access-Control-Allow-Origin: *');
        header('X-Content-Type-Options: nosniff');
        if ($method === 'OPTIONS') {
            header('Access-Control-Allow-Methods: GET, OPTIONS');
            header('Access-Control-Allow-Headers: MCP-Protocol-Version, Accept');
            status_header(204);
            exit;
        }
        if ($method !== 'GET' && $method !== 'HEAD') {
            header('Allow: GET, OPTIONS');
            status_header(405);
            exit;
        }
        header('Content-Type: application/json; charset=UTF-8');
        status_header($available ? 200 : (OAuthSettings::mcpOn() ? 404 : 403));
        if ($method === 'GET') {
            echo wp_json_encode($body, JSON_UNESCAPED_SLASHES);
        }
        exit;
    }

    // ------------------------------------------------------------------ endpoints

    private static function oauthError(string $code, string $description, int $status = 400): \WP_REST_Response
    {
        return new \WP_REST_Response(['error' => $code, 'error_description' => $description], $status);
    }

    /**
     * The authorization endpoint, as advertised: it only forwards the browser to the consent screen in wp-admin (which
     * asks for a login first), with the request parameters as they came.
     */
    public static function authorize(\WP_REST_Request $request): \WP_REST_Response
    {
        $fields = \Divi5Mcp\OAuth\AuthorizeRules::fields($request->get_query_params());
        $target = ConsentScreen::url($fields);
        $response = new \WP_REST_Response(null, 302);
        $response->header('Location', $target);
        return $response;
    }

    /** Dynamic client registration (RFC 7591). Public clients only: no secret is issued. */
    public static function registerClient(\WP_REST_Request $request): \WP_REST_Response
    {
        if (strlen((string) $request->get_body()) > 20000) {
            return self::oauthError('invalid_client_metadata', 'The registration request is too large.');
        }
        $body = json_decode((string) $request->get_body(), true);
        $checked = ClientRules::registration($body);
        if (isset($checked['error'])) {
            return self::oauthError((string) $checked['error'], (string) $checked['description']);
        }
        $made = OAuthStore::registerClient($checked['name'], $checked['redirect_uris']);
        if ($made === OAuthStore::ERROR_RATE) {
            $response = self::oauthError('temporarily_unavailable', 'Too many apps were registered in the last hour. Try again later.', 429);
            $response->header('Retry-After', '3600');
            return $response;
        }
        if (!is_array($made)) {
            return self::oauthError('temporarily_unavailable', 'No more apps can be registered on this site right now.', 503);
        }
        return new \WP_REST_Response([
            'client_id' => $made['client_id'],
            'client_id_issued_at' => $made['created_at'],
            'client_name' => $checked['name'],
            'redirect_uris' => $checked['redirect_uris'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
        ], 201);
    }

    /** A body parameter as a string; the query string is never read (codes and tokens do not belong in URLs). */
    private static function bodyParam(\WP_REST_Request $request, string $name): string
    {
        $params = $request->get_body_params();
        if (!is_array($params) || $params === []) {
            $params = $request->get_json_params();
        }
        return is_array($params) && isset($params[$name]) && is_string($params[$name]) ? $params[$name] : '';
    }

    /** The token endpoint: authorization_code and refresh_token grants. */
    public static function token(\WP_REST_Request $request): \WP_REST_Response
    {
        $grantType = self::bodyParam($request, 'grant_type');
        $clientId = self::bodyParam($request, 'client_id');
        $resource = self::bodyParam($request, 'resource');
        if ($grantType !== 'authorization_code' && $grantType !== 'refresh_token') {
            return self::oauthError('unsupported_grant_type', 'Supported grant types: authorization_code, refresh_token.');
        }
        if ($clientId === '') {
            return self::oauthError('invalid_request', 'client_id is required.');
        }
        if ($resource !== '' && !ResourceUri::same($resource, OAuthSettings::resource())) {
            return self::oauthError('invalid_target', 'The resource parameter does not name the MCP endpoint of this site.');
        }
        if ($grantType === 'authorization_code') {
            $tokens = OAuthStore::redeemCode(
                self::bodyParam($request, 'code'),
                $clientId,
                self::bodyParam($request, 'redirect_uri'),
                self::bodyParam($request, 'code_verifier')
            );
            $failure = 'The authorization code is invalid, expired or already used, or it was issued for another client, redirect URI or code verifier.';
        } else {
            $tokens = OAuthStore::refresh(self::bodyParam($request, 'refresh_token'), $clientId);
            $failure = 'The refresh token is invalid, expired, revoked or already used.';
        }
        if ($tokens === null) {
            return self::oauthError('invalid_grant', $failure);
        }
        return new \WP_REST_Response($tokens, 200);
    }

    /** Token revocation (RFC 7009): always 200, whether the token was known or not. */
    public static function revoke(\WP_REST_Request $request): \WP_REST_Response
    {
        $token = self::bodyParam($request, 'token');
        if ($token !== '' && (Tokens::wellFormed($token, Tokens::ACCESS) || Tokens::wellFormed($token, Tokens::REFRESH))) {
            OAuthStore::revokeByToken($token);
        }
        return new \WP_REST_Response(new \stdClass(), 200);
    }
}
