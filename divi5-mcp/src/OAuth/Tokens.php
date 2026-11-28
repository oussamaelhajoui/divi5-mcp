<?php
namespace Divi5Mcp\OAuth;

/**
 * Authorization codes, access tokens and refresh tokens: 256 random bits each, stored only as a SHA-256 hash.
 * Lifetimes and the decisions about a stored record. Pure (apart from the random source).
 */
final class Tokens
{
    const CODE = 'code';
    const ACCESS = 'access';
    const REFRESH = 'refresh';
    const PREFIXES = [self::CODE => 'd5c_', self::ACCESS => 'd5a_', self::REFRESH => 'd5r_'];

    /** An authorization code is valid for a minute. */
    const CODE_TTL = 60;
    /** A used or expired code stays known this long, so a replay is recognised and revokes what it produced. */
    const CODE_MEMORY = 600;
    const ACCESS_TTL = 3600;
    /** A connection that is not used for this long ends; every refresh starts the period again. */
    const REFRESH_TTL = 7776000; // 90 days

    const OK = 'ok';
    const UNKNOWN = 'unknown';
    const REUSED = 'reused';
    const EXPIRED = 'expired';
    const MISMATCH = 'mismatch';

    public static function generate(string $kind): string
    {
        return self::PREFIXES[$kind] . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** The shape generate() produces for this kind; anything else is never looked up. */
    public static function wellFormed(string $token, string $kind): bool
    {
        return isset(self::PREFIXES[$kind])
            && preg_match('/\A' . preg_quote(self::PREFIXES[$kind], '/') . '[A-Za-z0-9_-]{43}\z/', $token) === 1;
    }

    /** Constant-time check of a presented token against a stored hash. */
    public static function matches(string $token, string $storedHash): bool
    {
        return hash_equals($storedHash, self::hash($token));
    }

    /**
     * The token of an "Authorization: Bearer <token>" header value, or null when the header is something else.
     *
     * @param mixed $header
     */
    public static function bearer($header): ?string
    {
        if (!is_string($header) || preg_match('/\A\s*Bearer\s+(\S+)\s*\z/i', $header, $m) !== 1) {
            return null;
        }
        return $m[1];
    }

    /**
     * What a stored record says about a presented code, access token or refresh token.
     *
     * @param array{expires_at: int, used_at: int}|null $record
     */
    public static function state(?array $record, int $now): string
    {
        if ($record === null) {
            return self::UNKNOWN;
        }
        if ((int) $record['used_at'] > 0) {
            return self::REUSED;
        }
        if ((int) $record['expires_at'] <= $now) {
            return self::EXPIRED;
        }
        return self::OK;
    }

    /**
     * An authorization code is bound to the client, the redirect URI and the PKCE challenge it was issued for.
     *
     * @param array{client_id: string, redirect_uri: string, challenge: string} $issued
     */
    public static function codeBinding(array $issued, string $clientId, string $redirectUri, string $verifier): string
    {
        $client = hash_equals((string) $issued['client_id'], $clientId);
        $redirect = hash_equals((string) $issued['redirect_uri'], $redirectUri);
        $pkce = Pkce::verify($verifier, (string) $issued['challenge']);
        return $client && $redirect && $pkce ? self::OK : self::MISMATCH;
    }

    /**
     * The body of a successful token response (RFC 6749 5.1).
     *
     * @return array<string, mixed>
     */
    public static function response(string $access, string $refresh, string $scope): array
    {
        return [
            'access_token' => $access,
            'token_type' => 'Bearer',
            'expires_in' => self::ACCESS_TTL,
            'refresh_token' => $refresh,
            'scope' => $scope,
        ];
    }
}
