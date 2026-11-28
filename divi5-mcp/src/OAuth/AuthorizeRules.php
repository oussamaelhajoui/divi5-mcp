<?php
namespace Divi5Mcp\OAuth;

/**
 * The authorization request, after the client and its redirect URI are known to be good: what is left to check, and the
 * key that ties a consent form to exactly one request. Pure.
 */
final class AuthorizeRules
{
    const FIELDS = ['response_type', 'client_id', 'redirect_uri', 'code_challenge', 'code_challenge_method', 'state', 'scope', 'resource'];
    const MAX_STATE = 2000;
    const MAX_SCOPE = 500;

    /**
     * Only the known parameters, as strings; anything else (arrays, unknown names) is dropped.
     *
     * @param array<string, mixed> $input
     * @return array<string, string>
     */
    public static function fields(array $input): array
    {
        $out = [];
        foreach (self::FIELDS as $name) {
            $out[$name] = isset($input[$name]) && is_string($input[$name]) ? $input[$name] : '';
        }
        return $out;
    }

    /**
     * A problem that is reported to the client by redirect (RFC 6749 4.1.2.1), or null when the request is good.
     *
     * @param array<string, string> $fields from fields()
     * @return array{error: string, description: string}|null
     */
    public static function problem(array $fields, string $resource): ?array
    {
        if (strlen($fields['state']) > self::MAX_STATE || preg_match('/[\x00-\x1f\x7f]/', $fields['state']) === 1) {
            return ['error' => 'invalid_request', 'description' => 'The state parameter is too long or contains control characters.'];
        }
        if ($fields['response_type'] !== 'code') {
            return ['error' => 'unsupported_response_type', 'description' => 'Only response_type=code is supported.'];
        }
        if ($fields['code_challenge'] === '') {
            return ['error' => 'invalid_request', 'description' => 'PKCE is required: send code_challenge and code_challenge_method=S256.'];
        }
        if ($fields['code_challenge_method'] !== Pkce::METHOD) {
            return ['error' => 'invalid_request', 'description' => 'Only code_challenge_method=S256 is supported.'];
        }
        if (!Pkce::validChallenge($fields['code_challenge'])) {
            return ['error' => 'invalid_request', 'description' => 'The code_challenge is not a base64url SHA-256 value.'];
        }
        if (strlen($fields['scope']) > self::MAX_SCOPE) {
            return ['error' => 'invalid_scope', 'description' => 'The scope parameter is too long.'];
        }
        // Clients of older protocol revisions send no resource; this server protects one resource only.
        if ($fields['resource'] !== '' && !ResourceUri::same($fields['resource'], $resource)) {
            return ['error' => 'invalid_target', 'description' => 'The resource parameter does not name the MCP endpoint of this site.'];
        }
        return null;
    }

    /**
     * A fingerprint of the request shown on the consent screen. The form's nonce is made for this value, so an
     * approval cannot be moved to another client, redirect URI, challenge or state.
     *
     * @param array<string, string> $fields from fields()
     */
    public static function requestKey(array $fields): string
    {
        $parts = [];
        foreach (self::FIELDS as $name) {
            $parts[] = strlen($fields[$name]) . ':' . $fields[$name];
        }
        return hash('sha256', implode('|', $parts));
    }
}
