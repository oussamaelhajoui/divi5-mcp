<?php
namespace Divi5Mcp\OAuth;

/**
 * The discovery documents: protected resource metadata (RFC 9728) and authorization server metadata (RFC 8414), the
 * well-known paths clients ask for, and the WWW-Authenticate challenge. Pure.
 */
final class Metadata
{
    const SCOPE = 'mcp';
    const SCOPES = ['mcp', 'offline_access'];
    const DOCUMENTS = [
        'oauth-protected-resource' => 'resource',
        'oauth-authorization-server' => 'server',
        'openid-configuration' => 'openid',
    ];

    /** @return array<string, mixed> */
    public static function protectedResource(string $resource, string $issuer, string $name): array
    {
        return [
            'resource' => $resource,
            'authorization_servers' => [$issuer],
            // offline_access is left out on purpose: the MCP specification keeps it out of resource metadata.
            'scopes_supported' => [self::SCOPE],
            'bearer_methods_supported' => ['header'],
            'resource_name' => $name,
        ];
    }

    /**
     * @param array{issuer: string, authorize: string, token: string, register: string, revoke: string, jwks: string} $urls
     * @param bool $documents whether client id metadata documents can be fetched on this server
     * @param bool $openid the OpenID Connect discovery form of the same document
     * @return array<string, mixed>
     */
    public static function authorizationServer(array $urls, bool $documents, bool $openid): array
    {
        $data = [
            'issuer' => $urls['issuer'],
            'authorization_endpoint' => $urls['authorize'],
            'token_endpoint' => $urls['token'],
            'registration_endpoint' => $urls['register'],
            'revocation_endpoint' => $urls['revoke'],
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'revocation_endpoint_auth_methods_supported' => ['none'],
            'code_challenge_methods_supported' => [Pkce::METHOD],
            'scopes_supported' => self::SCOPES,
            'client_id_metadata_document_supported' => $documents,
            'authorization_response_iss_parameter_supported' => true,
        ];
        if ($openid) {
            // Members the OpenID discovery format requires, so clients that only reach this form can parse it. No ID
            // tokens are issued ("openid" is not a supported scope) and the key set is empty.
            $data['jwks_uri'] = $urls['jwks'];
            $data['subject_types_supported'] = ['public'];
            $data['id_token_signing_alg_values_supported'] = ['RS256'];
        }
        return $data;
    }

    /**
     * Which document a request path asks for: "resource", "server", "openid" or null.
     *
     * Accepted: /.well-known/<name> at the root of the host, the same followed by the path of the MCP URL (resource),
     * of the issuer (server) or of the site (RFC 9728 3.1 and RFC 8414 3.1 insert the well-known part before the
     * path), and <site path>/.well-known/<name> for a WordPress that lives in a subdirectory.
     *
     * @param string $path request path without query
     * @param string $homePath path of the site address, '' for the root
     * @param string $resourcePath path of the MCP URL
     * @param string $issuerPath path of the issuer
     */
    public static function wellKnown(string $path, string $homePath, string $resourcePath, string $issuerPath): ?string
    {
        $path = rtrim($path, '/');
        $homePath = rtrim($homePath, '/');
        foreach (self::DOCUMENTS as $name => $document) {
            $root = '/.well-known/' . $name;
            $suffixes = ['', $homePath, rtrim($document === 'resource' ? $resourcePath : $issuerPath, '/')];
            foreach ($suffixes as $suffix) {
                if ($path === $root . $suffix) {
                    return $document;
                }
            }
            if ($homePath !== '' && $path === $homePath . $root) {
                return $document;
            }
        }
        return null;
    }

    /** The WWW-Authenticate value of a 401 from the MCP endpoint (RFC 9728 5.1, RFC 6750 3). */
    public static function challenge(string $metadataUrl, bool $invalidToken): string
    {
        $value = 'Bearer resource_metadata="' . self::quoted($metadataUrl) . '", scope="' . self::SCOPE . '"';
        if ($invalidToken) {
            $value .= ', error="invalid_token", error_description="The access token is invalid or has expired."';
        }
        return $value;
    }

    private static function quoted(string $value): string
    {
        return (string) preg_replace('/[^\x21\x23-\x5b\x5d-\x7e]/', '', $value);
    }

    /**
     * The scope granted for a requested scope string: always "mcp", plus offline_access when it was asked for.
     *
     * @param mixed $requested
     */
    public static function grantedScope($requested): string
    {
        $asked = is_string($requested) ? preg_split('/\s+/', trim($requested)) : [];
        return is_array($asked) && in_array('offline_access', $asked, true) ? self::SCOPE . ' offline_access' : self::SCOPE;
    }
}
