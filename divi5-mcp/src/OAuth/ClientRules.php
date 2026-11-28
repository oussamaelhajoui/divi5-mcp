<?php
namespace Divi5Mcp\OAuth;

/**
 * Validation of OAuth clients: dynamic registration requests (RFC 7591) and Client ID Metadata Documents
 * (draft-ietf-oauth-client-id-metadata-document). Every client is a public client: no secret is issued or accepted,
 * PKCE protects the code. Pure.
 */
final class ClientRules
{
    const MAX_REDIRECT_URIS = 10;
    const MAX_NAME = 80;
    const MAX_ID_URL = 500;
    const FALLBACK_NAME = 'Unnamed app';
    /** Shared-secret methods a metadata document may not ask for (it has no way to hold a secret). */
    const SECRET_METHODS = ['client_secret_post', 'client_secret_basic', 'client_secret_jwt'];

    /**
     * A registration request body.
     *
     * @param mixed $body decoded JSON
     * @return array{name: string, redirect_uris: string[]}|array{error: string, description: string}
     */
    public static function registration($body): array
    {
        if (!is_array($body)) {
            return self::error('invalid_client_metadata', 'The request body must be a JSON object.');
        }
        $uris = self::redirectUris($body['redirect_uris'] ?? null);
        if (isset($uris['error'])) {
            return $uris;
        }
        if (isset($body['grant_types']) && (!is_array($body['grant_types']) || !in_array('authorization_code', $body['grant_types'], true))) {
            return self::error('invalid_client_metadata', 'grant_types must include authorization_code.');
        }
        if (isset($body['response_types']) && (!is_array($body['response_types']) || !in_array('code', $body['response_types'], true))) {
            return self::error('invalid_client_metadata', 'response_types must include code.');
        }
        return ['name' => self::name($body['client_name'] ?? null, self::FALLBACK_NAME), 'redirect_uris' => $uris];
    }

    /**
     * @param mixed $value
     * @return string[]|array{error: string, description: string}
     */
    private static function redirectUris($value): array
    {
        if (!is_array($value) || $value === [] || array_values($value) !== $value) {
            return self::error('invalid_redirect_uri', 'redirect_uris must be a non-empty array of URLs.');
        }
        if (count($value) > self::MAX_REDIRECT_URIS) {
            return self::error('invalid_redirect_uri', sprintf('At most %d redirect URIs are accepted.', self::MAX_REDIRECT_URIS));
        }
        $out = [];
        foreach ($value as $uri) {
            if (!is_string($uri)) {
                return self::error('invalid_redirect_uri', 'Every redirect URI must be a string.');
            }
            $problem = RedirectUri::problem($uri);
            if ($problem !== null) {
                return self::error('invalid_redirect_uri', 'A redirect URI ' . $problem . '.');
            }
            if (!in_array($uri, $out, true)) {
                $out[] = $uri;
            }
        }
        return $out;
    }

    /**
     * A display name: one line of printable text, cut to MAX_NAME characters.
     *
     * @param mixed $value
     */
    public static function name($value, string $fallback): string
    {
        if (!is_string($value)) {
            return $fallback;
        }
        if (preg_match('//u', $value) !== 1) {
            return $fallback;
        }
        // Control characters, bidi overrides and zero-width characters could make the consent screen lie.
        $value = (string) preg_replace('/[\x00-\x1f\x7f]|\xE2\x80[\x8B-\x8F\xAA-\xAE]|\xE2\x81[\xA0-\xAF]|\xEF\xBB\xBF/', ' ', $value);
        $value = trim((string) preg_replace('/\s+/u', ' ', $value));
        if ($value === '') {
            return $fallback;
        }
        if (function_exists('mb_substr')) {
            return mb_substr($value, 0, self::MAX_NAME, 'UTF-8');
        }
        preg_match('/\A.{0,' . self::MAX_NAME . '}/us', $value, $m);
        return isset($m[0]) && $m[0] !== '' ? $m[0] : $fallback;
    }

    /** A client id this server issued at registration. */
    public static function isIssuedId(string $clientId): bool
    {
        return preg_match('/\Adivi5-[0-9a-f]{32}\z/', $clientId) === 1;
    }

    /** A client id that is the URL of a metadata document. */
    public static function isDocumentId(string $clientId): bool
    {
        return strncmp($clientId, 'https://', 8) === 0;
    }

    /**
     * Why a URL cannot be a client id, or null: https, a host name (no IP address, no port other than 443), a path,
     * no userinfo, fragment or dot segments. A query is refused too (the draft discourages it).
     */
    public static function documentUrlProblem(string $url): ?string
    {
        if (strlen($url) > self::MAX_ID_URL) {
            return 'the client id URL is too long';
        }
        if (preg_match('/\Ahttps:\/\/([a-z0-9.-]+)(?::443)?(\/[A-Za-z0-9\-._~\/%+]*)\z/', $url, $m) !== 1) {
            return 'the client id must be a plain https URL with a path, without port, query, fragment or userinfo';
        }
        $host = $m[1];
        $path = $m[2];
        if (preg_match('/\A[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+\z/', $host) !== 1 || preg_match('/\A[0-9.]+\z/', $host) === 1) {
            return 'the client id URL must name a public host';
        }
        if ($path === '/') {
            return 'the client id URL must have a path';
        }
        if (preg_match('#(^|/)(\.|%2e){1,2}(/|$)#i', $path) === 1 || strpos($path, '//') !== false) {
            return 'the client id URL must not contain dot segments';
        }
        return null;
    }

    /**
     * A fetched metadata document for the client id $url.
     *
     * @param mixed $document decoded JSON
     * @return array{name: string, redirect_uris: string[]}|array{error: string, description: string}
     */
    public static function document($document, string $url): array
    {
        if (!is_array($document)) {
            return self::error('invalid_client', 'The client metadata document is not a JSON object.');
        }
        if (!isset($document['client_id']) || !is_string($document['client_id']) || $document['client_id'] !== $url) {
            return self::error('invalid_client', 'The client_id in the metadata document is not the URL it was fetched from.');
        }
        if (array_key_exists('client_secret', $document) || array_key_exists('client_secret_expires_at', $document)) {
            return self::error('invalid_client', 'A client metadata document must not contain a client secret.');
        }
        $method = $document['token_endpoint_auth_method'] ?? 'none';
        if (!is_string($method) || in_array($method, self::SECRET_METHODS, true)) {
            return self::error('invalid_client', 'The client metadata document asks for a shared-secret authentication method.');
        }
        $uris = self::redirectUris($document['redirect_uris'] ?? null);
        if (isset($uris['error'])) {
            return self::error('invalid_client', 'The client metadata document has no acceptable redirect_uris: ' . $uris['description']);
        }
        $host = (string) parse_url($url, PHP_URL_HOST);
        return ['name' => self::name($document['client_name'] ?? null, $host), 'redirect_uris' => $uris];
    }

    /** @return array{error: string, description: string} */
    private static function error(string $code, string $description): array
    {
        return ['error' => $code, 'description' => $description];
    }
}
