<?php
namespace Divi5Mcp\OAuth;

/** Resource indicators (RFC 8707) in the canonical form of the MCP authorization specification. Pure. */
final class ResourceUri
{
    /**
     * Lowercase scheme and host, no default port, no trailing slash, no fragment. Null when the value is not an
     * absolute http(s) URI or carries a fragment or userinfo.
     */
    public static function canonical(string $uri): ?string
    {
        if ($uri === '' || strlen($uri) > 2000 || preg_match('/[\x00-\x20\x7f#\\\\]/', $uri) === 1) {
            return null;
        }
        if (preg_match('/\A(https?):\/\/([^\/?@]+)(\/[^?]*)?(\?.*)?\z/i', $uri, $m) !== 1) {
            return null;
        }
        $scheme = strtolower($m[1]);
        $authority = strtolower($m[2]);
        $port = '';
        if (preg_match('/\A(.+):([0-9]+)\z/', $authority, $hp) === 1) {
            $authority = $hp[1];
            $port = $hp[2];
        }
        if ($authority === '' || preg_match('/\A(\[[0-9a-f:]+\]|[a-z0-9.-]+)\z/', $authority) !== 1) {
            return null;
        }
        if ($port !== '' && !(($scheme === 'https' && $port === '443') || ($scheme === 'http' && $port === '80'))) {
            $authority .= ':' . $port;
        }
        $path = isset($m[3]) ? rtrim($m[3], '/') : '';
        $query = isset($m[4]) ? $m[4] : '';
        return $scheme . '://' . $authority . $path . $query;
    }

    /** Both values name the same resource. False when either is not a usable URI. */
    public static function same(string $a, string $b): bool
    {
        $left = self::canonical($a);
        $right = self::canonical($b);
        return $left !== null && $right !== null && hash_equals($left, $right);
    }

    /** True for a host this plugin accepts over plain http: the machine itself (local development). */
    public static function isLocalHost(string $host): bool
    {
        $host = strtolower($host);
        return $host === 'localhost' || $host === '127.0.0.1' || $host === '[::1]' || $host === '::1'
            || substr($host, -10) === '.localhost';
    }

    /**
     * Why OAuth cannot be offered for this MCP URL, or null when it can: the URL must be a path (no query, so no
     * plain permalinks) and https, except on the machine itself.
     */
    public static function serverProblem(string $mcpUrl): ?string
    {
        if (strpos($mcpUrl, '?') !== false) {
            return 'plain permalinks';
        }
        $canonical = self::canonical($mcpUrl);
        if ($canonical === null) {
            return 'unusable site address';
        }
        $scheme = (string) parse_url($canonical, PHP_URL_SCHEME);
        $host = (string) parse_url($canonical, PHP_URL_HOST);
        if ($scheme !== 'https' && !self::isLocalHost($host)) {
            return 'no https';
        }
        return null;
    }
}
