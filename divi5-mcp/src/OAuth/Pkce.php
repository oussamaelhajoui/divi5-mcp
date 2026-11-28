<?php
namespace Divi5Mcp\OAuth;

/** PKCE (RFC 7636), method S256 only. Pure. */
final class Pkce
{
    const METHOD = 'S256';

    /** A code verifier: 43 to 128 unreserved characters (RFC 7636 section 4.1). */
    public static function validVerifier(string $verifier): bool
    {
        return preg_match('/\A[A-Za-z0-9._~-]{43,128}\z/', $verifier) === 1;
    }

    /** An S256 challenge is the base64url form of a SHA-256 hash: exactly 43 characters, no padding. */
    public static function validChallenge(string $challenge): bool
    {
        return preg_match('/\A[A-Za-z0-9_-]{43}\z/', $challenge) === 1;
    }

    public static function challengeFor(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    /** BASE64URL(SHA256(verifier)) == challenge, compared in constant time; false for malformed input. */
    public static function verify(string $verifier, string $challenge): bool
    {
        if (!self::validVerifier($verifier) || !self::validChallenge($challenge)) {
            return false;
        }
        return hash_equals($challenge, self::challengeFor($verifier));
    }
}
