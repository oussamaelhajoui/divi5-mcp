<?php
namespace Divi5Mcp\OAuth;

/**
 * Redirect URI rules. Pure.
 *
 * Accepted: https://host[:port]/path[?query], and http:// only on a loopback host (localhost, 127.0.0.1, [::1]) for
 * native apps (RFC 8252). No userinfo, no fragment, no dot segments, a narrow character set. At the authorization
 * endpoint the URI must equal a registered one exactly; only the port of a loopback URI may differ (RFC 8252 7.3).
 */
final class RedirectUri
{
    const MAX_LENGTH = 1000;
    const LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '[::1]'];

    /**
     * @return array{scheme: string, host: string, port: string, path: string, query: string}|null
     */
    public static function parts(string $uri): ?array
    {
        if ($uri === '' || strlen($uri) > self::MAX_LENGTH) {
            return null;
        }
        // No whitespace, control characters, quotes, angle brackets, backslashes, "#" or "@" anywhere.
        if (preg_match('/\A[A-Za-z0-9\-._~:\/?\[\]&=+%,;]+\z/', $uri) !== 1) {
            return null;
        }
        if (preg_match('/\A(https|http):\/\/(\[[0-9a-f:]+\]|[a-z0-9.-]+)(?::([0-9]{1,5}))?(\/[^?]*)?(?:\?(.*))?\z/', $uri, $m) !== 1) {
            return null;
        }
        $host = $m[2];
        $port = isset($m[3]) ? $m[3] : '';
        $path = isset($m[4]) && $m[4] !== '' ? $m[4] : '/';
        $query = isset($m[5]) ? $m[5] : '';
        if ($port !== '' && ((int) $port < 1 || (int) $port > 65535)) {
            return null;
        }
        if ($host[0] !== '[' && preg_match('/\A[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*\z/', $host) !== 1) {
            return null;
        }
        if ($host[0] === '[' && $host !== '[::1]') {
            return null;
        }
        // Dot segments, also percent-encoded, and encoded slashes or backslashes never appear in a real callback path.
        if (preg_match('#(^|/)(\.|%2e){1,2}(/|$)#i', $path) === 1 || preg_match('/%2f|%5c|%00/i', $path) === 1 || strpos($path, '//') !== false) {
            return null;
        }
        return ['scheme' => $m[1], 'host' => $host, 'port' => $port, 'path' => $path, 'query' => $query];
    }

    /** Why a URI may not be registered, or null when it may. */
    public static function problem(string $uri): ?string
    {
        $parts = self::parts($uri);
        if ($parts === null) {
            return 'is not a plain https URL (or http on localhost) without userinfo, fragment or unusual characters';
        }
        $loopback = in_array($parts['host'], self::LOOPBACK_HOSTS, true);
        if ($parts['scheme'] === 'http' && !$loopback) {
            return 'must use https (http is accepted on localhost, 127.0.0.1 and [::1] only)';
        }
        if ($parts['scheme'] === 'https' && !$loopback && (strpos($parts['host'], '.') === false || preg_match('/\A[0-9.]+\z/', $parts['host']) === 1)) {
            return 'must name a host, not an IP address or a single label';
        }
        return null;
    }

    public static function isLoopback(string $uri): bool
    {
        $parts = self::parts($uri);
        return $parts !== null && in_array($parts['host'], self::LOOPBACK_HOSTS, true);
    }

    /**
     * The registered URI the requested one stands for, or null. Exact string match; for http loopback URIs the port
     * may differ (native apps listen on a port chosen at run time).
     *
     * @param string[] $registered
     */
    public static function match(string $requested, array $registered): ?string
    {
        if (self::problem($requested) !== null) {
            return null;
        }
        foreach ($registered as $uri) {
            if (is_string($uri) && $uri === $requested) {
                return $uri;
            }
        }
        $asked = self::parts($requested);
        if ($asked === null || $asked['scheme'] !== 'http' || !in_array($asked['host'], self::LOOPBACK_HOSTS, true)) {
            return null;
        }
        foreach ($registered as $uri) {
            $known = is_string($uri) ? self::parts($uri) : null;
            if ($known !== null && $known['scheme'] === 'http' && $known['host'] === $asked['host']
                && $known['path'] === $asked['path'] && $known['query'] === $asked['query']) {
                return $uri;
            }
        }
        return null;
    }

    /** Host (with port) for the consent screen; empty when the URI is not acceptable. */
    public static function displayHost(string $uri): string
    {
        $parts = self::parts($uri);
        if ($parts === null) {
            return '';
        }
        return $parts['host'] . ($parts['port'] !== '' ? ':' . $parts['port'] : '');
    }

    /**
     * The URI with response parameters added to its query (RFC 6749 4.1.2: an existing query is kept).
     *
     * @param array<string, string> $params
     */
    public static function withParams(string $uri, array $params): string
    {
        $pairs = [];
        foreach ($params as $name => $value) {
            $pairs[] = rawurlencode((string) $name) . '=' . rawurlencode((string) $value);
        }
        if ($pairs === []) {
            return $uri;
        }
        return $uri . (strpos($uri, '?') === false ? '?' : '&') . implode('&', $pairs);
    }
}
