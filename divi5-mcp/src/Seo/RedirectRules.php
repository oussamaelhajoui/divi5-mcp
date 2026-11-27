<?php
namespace Divi5Mcp\Seo;

/**
 * Rules for a redirect made through save_seo_redirect (pure). A redirect can make parts of a site unreachable, so
 * the source may never match the home page, wp-admin, the login page or the REST API (this connection runs over
 * it), regular expressions are left to wp-admin, and "contains", "start" and "end" need a pattern of some length.
 */
final class RedirectRules
{
    const COMPARISONS = ['exact', 'contains', 'start', 'end'];
    const CODES = [301, 302, 307, 410, 451];
    const STATUSES = ['active', 'inactive'];
    const MIN_LOOSE_LENGTH = 4;
    const MAX_LENGTH = 500;

    /** Request paths (without the leading slash) that a redirect may never catch. */
    const PROTECTED_PATHS = ['', 'wp-admin', 'wp-admin/admin-ajax.php', 'wp-admin/admin-post.php', 'wp-login.php', 'wp-json', 'wp-json/divi5-mcp/v1/mcp', 'wp-cron.php', 'xmlrpc.php', 'index.php', 'wp-content/uploads', 'wp-includes', 'robots.txt', 'sitemap_index.xml', 'sitemap.xml', 'favicon.ico'];

    /**
     * The source as Rank Math stores it: a path without the leading slash. A full URL of this site is accepted.
     *
     * @throws \InvalidArgumentException
     */
    public static function source(string $source, string $siteHost): string
    {
        $source = trim($source);
        if (preg_match('#^https?://([^/?\#]+)(.*)$#i', $source, $m) === 1) {
            $host = strtolower((string) preg_replace('/^www\./', '', $m[1]));
            if ($host !== strtolower((string) preg_replace('/^www\./', '', $siteHost))) {
                throw new \InvalidArgumentException('"source" must be a path on this site (for example "old-page" or "/old-page/"), not a URL of another site.');
            }
            $source = $m[2];
        }
        $path = ltrim($source, '/');
        if ($path === '') {
            throw new \InvalidArgumentException('"source" must be a path on this site such as "old-page"; the home page cannot be redirected through this tool.');
        }
        if (strlen($path) > self::MAX_LENGTH || preg_match('/[\x00-\x1F<>"]/', $path) === 1) {
            throw new \InvalidArgumentException('"source" contains characters that are not allowed in a path, or is longer than ' . self::MAX_LENGTH . ' characters.');
        }
        return $path;
    }

    /** @throws \InvalidArgumentException */
    public static function comparison(string $comparison, string $path): string
    {
        if ($comparison === 'regex') {
            throw new \InvalidArgumentException('Regular expression redirects are not made through this tool: one wrong pattern can redirect the whole site. Create it in wp-admin > Rank Math > Redirections.');
        }
        if (!in_array($comparison, self::COMPARISONS, true)) {
            throw new \InvalidArgumentException('"comparison" must be one of: ' . implode(', ', self::COMPARISONS) . '.');
        }
        if ($comparison !== 'exact' && strlen(trim($path, '/')) < self::MIN_LOOSE_LENGTH) {
            throw new \InvalidArgumentException(sprintf('With comparison "%s" the source must be at least %d characters, so it cannot match half the site by accident.', $comparison, self::MIN_LOOSE_LENGTH));
        }
        return $comparison;
    }

    /** Whether a source pattern matches a request path, the way Rank Math compares them. */
    public static function matches(string $pattern, string $comparison, string $path): bool
    {
        $pattern = strtolower(trim($pattern, '/'));
        $path = strtolower(trim($path, '/'));
        switch ($comparison) {
            case 'exact':
                return $pattern === $path;
            case 'contains':
                return $pattern !== '' && strpos($path, $pattern) !== false;
            case 'start':
                return $pattern !== '' && strpos($path, $pattern) === 0;
            case 'end':
                return $pattern !== '' && substr($path, -strlen($pattern)) === $pattern;
        }
        return false;
    }

    /**
     * The protected path a source would catch, or null. Also catches a source inside a protected area
     * (wp-admin/..., wp-json/...).
     *
     * @param string[] $extra more protected paths (for example the path of the REST API on this site)
     */
    public static function protectedMatch(string $pattern, string $comparison, array $extra = []): ?string
    {
        $clean = strtolower(trim($pattern, '/'));
        foreach (array_merge(self::PROTECTED_PATHS, $extra) as $protected) {
            $protected = strtolower(trim($protected, '/'));
            if (self::matches($pattern, $comparison, $protected)) {
                return $protected === '' ? 'the home page' : '/' . $protected;
            }
            if ($protected !== '' && in_array($protected, ['wp-admin', 'wp-json', 'wp-includes', 'wp-content/uploads'], true) && ($clean === $protected || strpos($clean, $protected . '/') === 0)) {
                return '/' . $protected;
            }
        }
        return null;
    }

    /**
     * @param mixed $code
     * @throws \InvalidArgumentException
     */
    public static function code($code): int
    {
        if ((is_int($code) || (is_string($code) && ctype_digit($code))) && in_array((int) $code, self::CODES, true)) {
            return (int) $code;
        }
        throw new \InvalidArgumentException('"code" must be one of: 301 (moved for good), 302 or 307 (temporary), 410 (content deleted), 451 (unavailable for legal reasons).');
    }

    /**
     * The destination: a full http(s) URL or a path on this site starting with "/". Empty for 410 and 451.
     *
     * @throws \InvalidArgumentException
     */
    public static function destination(string $destination, int $code): string
    {
        $destination = trim($destination);
        if (in_array($code, [410, 451], true)) {
            return '';
        }
        if ($destination === '') {
            throw new \InvalidArgumentException('"destination" is required for a ' . $code . ' redirect: a full http(s) URL or a path on this site such as "/new-page/".');
        }
        // "//host/path" is a URL of another site in disguise, not a path.
        $ok = preg_match('#^/(?!/)[^\s<>"]*$#', $destination) === 1 ||(preg_match('#^https?://[^\s<>"]+$#i', $destination) === 1 && filter_var($destination, FILTER_VALIDATE_URL) !== false);
        if (!$ok || strlen($destination) > self::MAX_LENGTH) {
            throw new \InvalidArgumentException('"destination" must be a full http(s) URL or a path on this site starting with "/" (for example "/new-page/").');
        }
        return $destination;
    }

    /** Whether a redirect would send a path to itself. */
    public static function loops(string $pattern, string $comparison, string $destination, string $siteHost): bool
    {
        if ($destination === '') {
            return false;
        }
        $path = $destination;
        if (preg_match('#^https?://([^/?\#]+)([^?\#]*)#i', $destination, $m) === 1) {
            if (strtolower((string) preg_replace('/^www\./', '', $m[1])) !== strtolower((string) preg_replace('/^www\./', '', $siteHost))) {
                return false;
            }
            $path = $m[2];
        } else {
            $path = (string) preg_replace('/[?\#].*$/', '', $path);
        }
        return self::matches($pattern, $comparison, $path);
    }

    /** @throws \InvalidArgumentException */
    public static function status(string $status): string
    {
        if (!in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException('"status" must be active or inactive.');
        }
        return $status;
    }
}
