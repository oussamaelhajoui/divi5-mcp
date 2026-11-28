<?php
namespace Divi5Mcp\Wp\OAuth;

use Divi5Mcp\OAuth\ResourceUri;
use Divi5Mcp\Wp\RestController;

/** The switches (MCP access, OAuth connections, client metadata documents) and the addresses of this site's OAuth endpoints. */
final class OAuthSettings
{
    /** "off" switches the MCP endpoint, the upload route and the OAuth endpoints off, for every kind of login. */
    const ACCESS_OPTION = 'divi5_mcp_access';
    /** "off" switches connecting without an application password off; application passwords keep working. */
    const OAUTH_OPTION = 'divi5_mcp_oauth';
    /** "off": apps cannot identify themselves with a metadata document (this server then fetches nothing); they register instead. */
    const DOCUMENTS_OPTION = 'divi5_mcp_oauth_documents';
    const MCP_ROUTE = '/' . RestController::REST_NAMESPACE . RestController::ROUTE;
    const OAUTH_BASE = '/' . RestController::REST_NAMESPACE . '/oauth';
    const DISABLED_MESSAGE = 'MCP access is switched off on this site. An administrator can switch it on under Settings > Divi 5 MCP.';

    public static function mcpOn(): bool
    {
        return get_option(self::ACCESS_OPTION, 'on') !== 'off';
    }

    public static function oauthOn(): bool
    {
        return get_option(self::OAUTH_OPTION, 'on') !== 'off';
    }

    public static function documentsOn(): bool
    {
        return get_option(self::DOCUMENTS_OPTION, 'on') !== 'off';
    }

    /** The MCP endpoint: the protected resource. */
    public static function resource(): string
    {
        return rest_url(RestController::REST_NAMESPACE . RestController::ROUTE);
    }

    /** The issuer is a REST path, so "<issuer>/.well-known/openid-configuration" is a REST route of this plugin. */
    public static function issuer(): string
    {
        return rest_url(RestController::REST_NAMESPACE . '/oauth');
    }

    public static function endpoint(string $name): string
    {
        return rest_url(RestController::REST_NAMESPACE . '/oauth/' . $name);
    }

    /** @return array{issuer: string, authorize: string, token: string, register: string, revoke: string, jwks: string} */
    public static function urls(): array
    {
        return [
            'issuer' => self::issuer(),
            'authorize' => self::endpoint('authorize'),
            'token' => self::endpoint('token'),
            'register' => self::endpoint('register'),
            'revoke' => self::endpoint('revoke'),
            'jwks' => self::endpoint('jwks'),
        ];
    }

    /**
     * Why OAuth connections are not offered right now, in words for the site owner; null when they are.
     * (Plain permalinks give the MCP URL a query string, which neither an issuer nor a resource may have.)
     */
    public static function problem(): ?string
    {
        if (!self::mcpOn()) {
            return 'MCP access is switched off.';
        }
        if (!self::oauthOn()) {
            return 'Connecting without an application password is switched off.';
        }
        switch (ResourceUri::serverProblem(self::resource())) {
            case null:
                return null;
            case 'plain permalinks':
                return 'This site uses plain permalinks. Choose another structure under Settings > Permalinks to connect apps without an application password.';
            case 'no https':
                return 'This site is not served over https. Apps can only connect without an application password over https.';
            default:
                return 'The site address cannot be used as an OAuth resource.';
        }
    }

    public static function available(): bool
    {
        return self::problem() === null;
    }
}
