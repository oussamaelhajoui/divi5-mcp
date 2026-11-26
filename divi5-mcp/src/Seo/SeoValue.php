<?php
namespace Divi5Mcp\Seo;

/**
 * Pure equivalence rules for SEO values: decides whether what All in One SEO
 * stored is the value that was sent, allowing for harmless normalisation, and
 * explains (hint) why a value counts as not stored.
 */
final class SeoValue
{
    const URL_KEYS = ['canonical_url', 'og_image_url'];
    const FLAG_KEYS = ['noindex', 'nofollow', 'robots_use_site_default'];
    /** Fields All in One SEO stores as empty when they equal its default format. */
    const DEFAULT_FORMAT_KEYS = ['title', 'description', 'og_title', 'og_description', 'twitter_title', 'twitter_description'];

    const HINT_DEFAULT_FORMAT = 'All in One SEO stores a value equal to its default format as empty, or All in One SEO rejected the text; send a different text, or accept the default.';
    const HINT_DIFFERENT = 'The stored value differs from what was sent; do not retry with the same value.';

    /**
     * @param mixed $sent
     * @param mixed $stored
     */
    public static function equals(string $key, $sent, $stored): bool
    {
        if (in_array($key, self::FLAG_KEYS, true)) {
            return SeoRecord::norm($sent) === SeoRecord::norm($stored);
        }
        if (is_array($sent) || is_array($stored)) {
            $a = array_values(array_map([self::class, 'text'], is_array($sent) ? $sent : ($sent === null || $sent === '' ? [] : [$sent])));
            $b = array_values(array_map([self::class, 'text'], is_array($stored) ? $stored : ($stored === null || $stored === '' ? [] : [$stored])));
            return $a === $b;
        }
        if (in_array($key, self::URL_KEYS, true)) {
            return self::urlEquals(self::scalar($sent), self::scalar($stored));
        }
        return self::text($sent) === self::text($stored);
    }

    /**
     * Why a passed field counts as not stored.
     *
     * @param mixed $sent
     * @param mixed $stored
     */
    public static function hint(string $key, $sent, $stored): string
    {
        if (in_array($key, self::DEFAULT_FORMAT_KEYS, true) && self::text($stored) === '' && trim(self::scalar($sent)) !== '') {
            return self::HINT_DEFAULT_FORMAT;
        }
        return self::HINT_DIFFERENT;
    }

    /**
     * Text compared after decoding HTML entities, collapsing whitespace and trimming.
     *
     * @param mixed $value
     */
    public static function text($value): string
    {
        $text = html_entity_decode(self::scalar($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $collapsed = preg_replace('/[\s\x{00A0}]+/u', ' ', $text);
        return trim(is_string($collapsed) ? $collapsed : $text);
    }

    /**
     * Two URLs are equal when they differ only by: the case of scheme and host; a
     * default port (80 for http, 443 for https) versus no port; an empty path versus
     * "/" or one trailing slash on the path; the hex case of percent escapes; an
     * escaped unreserved character (A-Z a-z 0-9 - . _ ~) versus the literal one; and
     * a literal non-ASCII, space or control byte versus its percent escape (so
     * /caf%C3%A9 equals /café, as UTF-8). The URL is split into its parts on the
     * raw string, before any decoding, so an escaped reserved character (%2F, %3F,
     * %23, %26, %2B ...) never equals the literal one. Userinfo, path, query and
     * fragment are compared case-sensitively; query order matters. Nothing else
     * is equivalent.
     */
    public static function urlEquals(string $a, string $b): bool
    {
        return self::url($a) === self::url($b);
    }

    private static function url(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        if (preg_match('#^([a-z][a-z0-9+.\-]*)://([^/?\#]*)([^?\#]*)(\?[^\#]*)?(\#.*)?$#is', $url, $m) !== 1) {
            return self::escapes($url); // not an absolute URL: only escape normalisation
        }
        $scheme = strtolower($m[1]);
        $authority = $m[2];
        $userinfo = '';
        $at = strrpos($authority, '@');
        if ($at !== false) {
            $userinfo = self::escapes(substr($authority, 0, $at)) . '@';
            $authority = substr($authority, $at + 1);
        }
        $port = '';
        if (preg_match('#^(.*?)(?::(\d*))?$#s', $authority, $hp) === 1) {
            $authority = $hp[1];
            $port = isset($hp[2]) ? $hp[2] : '';
        }
        $host = strtolower($authority);
        if (($scheme === 'http' && $port === '80') || ($scheme === 'https' && $port === '443')) {
            $port = '';
        }
        $path = self::escapes($m[3]);
        if (substr($path, -1) === '/') {
            $path = substr($path, 0, -1); // "" and "/" are equal; one trailing slash is ignored
        }
        $query = isset($m[4]) ? self::escapes($m[4]) : '';
        $fragment = isset($m[5]) ? self::escapes($m[5]) : '';
        return $scheme . '://' . $userinfo . $host . ($port !== '' ? ':' . $port : '') . $path . $query . $fragment;
    }

    /**
     * Percent-escapes non-ASCII, space and control bytes, decodes escapes of
     * unreserved characters and upper-cases the hex of all other escapes.
     */
    private static function escapes(string $part): string
    {
        $encoded = preg_replace_callback('/[\x00-\x20\x7F-\xFF]/', static function (array $c): string {
            return sprintf('%%%02X', ord($c[0]));
        }, $part);
        $encoded = is_string($encoded) ? $encoded : $part;
        $out = preg_replace_callback('/%([0-9A-Fa-f]{2})/', static function (array $e): string {
            $char = chr((int) hexdec($e[1]));
            return preg_match('/^[A-Za-z0-9\-._~]$/', $char) === 1 ? $char : '%' . strtoupper($e[1]);
        }, $encoded);
        return is_string($out) ? $out : $encoded;
    }

    /** @param mixed $value */
    private static function scalar($value): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        return is_scalar($value) ? (string) $value : '';
    }
}
