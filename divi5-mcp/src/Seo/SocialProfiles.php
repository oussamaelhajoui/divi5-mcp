<?php
namespace Divi5Mcp\Seo;

/**
 * Yoast SEO and Rank Math keep most social profiles in one list of URLs. This maps that list to the named profiles
 * of set_site_seo by the host of each URL, and back (pure).
 */
final class SocialProfiles
{
    /** friendly key => hosts (without www.) */
    const HOSTS = [
        'facebook' => ['facebook.com', 'fb.com'],
        'twitter' => ['x.com', 'twitter.com'],
        'instagram' => ['instagram.com'],
        'tiktok' => ['tiktok.com'],
        'pinterest' => ['pinterest.com'],
        'youtube' => ['youtube.com', 'youtu.be'],
        'linkedin' => ['linkedin.com'],
        'tumblr' => ['tumblr.com'],
        'yelp' => ['yelp.com'],
        'soundcloud' => ['soundcloud.com'],
        'wikipedia' => ['wikipedia.org'],
        'myspace' => ['myspace.com'],
        'google_places' => ['google.com', 'g.page', 'goo.gl'],
        'wordpress' => ['wordpress.org', 'wordpress.com'],
        'bluesky' => ['bsky.app'],
        'threads' => ['threads.net', 'threads.com'],
    ];

    /** The friendly key a URL belongs to, or null. */
    public static function keyOf(string $url): ?string
    {
        $host = parse_url(trim($url), PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return null;
        }
        $host = strtolower($host);
        foreach (self::HOSTS as $key => $hosts) {
            foreach ($hosts as $h) {
                if ($host === $h || substr($host, -strlen('.' . $h)) === '.' . $h) {
                    return $key;
                }
            }
        }
        return null;
    }

    /**
     * @param string[] $urls
     * @param string[] $skip friendly keys the plugin stores in a field of their own
     * @return array<string, string> friendly key => first URL of that network
     */
    public static function named(array $urls, array $skip = []): array
    {
        $out = [];
        foreach ($urls as $url) {
            $key = is_string($url) ? self::keyOf($url) : null;
            if ($key !== null && !in_array($key, $skip, true) && !isset($out[$key])) {
                $out[$key] = trim($url);
            }
        }
        return $out;
    }

    /**
     * The list after setting or clearing named profiles. URLs of other networks, and of unknown hosts, stay where
     * they are; a changed profile keeps its position; a new one is appended.
     *
     * @param string[] $urls
     * @param array<string, string> $changes friendly key => URL ('' removes it)
     * @return string[]
     */
    public static function apply(array $urls, array $changes): array
    {
        $out = [];
        $done = [];
        foreach ($urls as $url) {
            if (!is_string($url) || trim($url) === '') {
                continue;
            }
            $key = self::keyOf($url);
            if ($key === null || !array_key_exists($key, $changes)) {
                $out[] = trim($url);
                continue;
            }
            if (!isset($done[$key]) && $changes[$key] !== '') {
                $out[] = $changes[$key];
            }
            $done[$key] = true;
        }
        foreach ($changes as $key => $url) {
            if (!isset($done[$key]) && $url !== '') {
                $out[] = $url;
            }
        }
        return array_values(array_unique($out));
    }

    /** The account name of an X/Twitter URL or "@name"; '' when there is none. */
    public static function twitterHandle(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        if (preg_match('#^https?://(?:www\.)?(?:x|twitter)\.com/(?:\#!/)?@?([A-Za-z0-9_]{1,25})/?(?:[?\#].*)?$#i', $value, $m) === 1) {
            return $m[1];
        }
        return preg_match('/^@?([A-Za-z0-9_]{1,25})$/', $value, $m) === 1 ? $m[1] : '';
    }

    public static function twitterUrl(string $handle): string
    {
        $handle = self::twitterHandle($handle);
        return $handle === '' ? '' : 'https://x.com/' . $handle;
    }
}
