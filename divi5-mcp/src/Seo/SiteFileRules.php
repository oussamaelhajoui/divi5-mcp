<?php
namespace Divi5Mcp\Seo;

/** Root text files served virtually by WordPress (llms.txt and friends): the closed list, request matching, content checks. Pure. */
final class SiteFileRules
{
    /** name => maximum bytes */
    const FILES = [
        'llms.txt' => 102400,
        'llms-full.txt' => 512000,
        'humans.txt' => 20480,
        'security.txt' => 20480,
        'ads.txt' => 102400,
    ];

    /** @throws \InvalidArgumentException */
    public static function name($name): string
    {
        if (!is_string($name) || !isset(self::FILES[$name])) {
            throw new \InvalidArgumentException('"name" must be one of: ' . implode(', ', array_keys(self::FILES)) . '.');
        }
        return $name;
    }

    /** The URL paths (relative to the site's home path) a file is served at. */
    public static function paths(string $name): array
    {
        return $name === 'security.txt' ? ['/.well-known/security.txt', '/security.txt'] : ['/' . $name];
    }

    /**
     * The file a request path asks for, or null. $homePath is the path of home_url() ("" or "/" for a root install,
     * "/blog" for a site in a sub folder).
     */
    public static function nameForPath(string $requestPath, string $homePath): ?string
    {
        $home = rtrim($homePath, '/');
        if ($home !== '') {
            if (strpos($requestPath, $home . '/') !== 0) {
                return null;
            }
            $requestPath = substr($requestPath, strlen($home));
        }
        foreach (array_keys(self::FILES) as $name) {
            if (in_array($requestPath, self::paths($name), true)) {
                return $name;
            }
        }
        return null;
    }

    /**
     * Plain text only: valid UTF-8, no NUL or other control bytes, no PHP, no HTML tags, within the size limit. Line
     * endings become LF and the text ends with one newline.
     *
     * @throws \InvalidArgumentException
     */
    public static function content(string $name, string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = rtrim($text) . "\n";
        if (trim($text) === '') {
            throw new \InvalidArgumentException('The file is empty; use remove_site_file to delete it.');
        }
        if (strlen($text) > self::FILES[$name]) {
            throw new \InvalidArgumentException(sprintf('%s would be %d bytes; the limit is %d bytes.', $name, strlen($text), self::FILES[$name]));
        }
        if (preg_match('//u', $text) !== 1) {
            throw new \InvalidArgumentException('The text must be valid UTF-8.');
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $text) === 1) {
            throw new \InvalidArgumentException('The text contains control characters; plain text only.');
        }
        if (strpos($text, '<?') !== false) {
            throw new \InvalidArgumentException('The text contains "<?": PHP is never accepted.');
        }
        if (preg_match('#<\s*/?\s*[a-zA-Z!][^>]*>#', $text, $m) === 1) {
            throw new \InvalidArgumentException('The text contains HTML ("' . substr($m[0], 0, 40) . '"); these files are plain text (llms.txt is Markdown: use [text](url) links).');
        }
        return $text;
    }

    /**
     * Non-blocking remarks about a file's content (RFC 9116 for security.txt, the llmstxt.org shape for llms.txt).
     *
     * @return string[]
     */
    public static function warnings(string $name, string $text): array
    {
        $w = [];
        if ($name === 'security.txt') {
            if (preg_match('/^Contact:\s*\S+/mi', $text) !== 1) {
                $w[] = 'security.txt needs at least one "Contact:" line (RFC 9116), e.g. Contact: mailto:security@your-domain.';
            }
            if (preg_match('/^Expires:\s*(\S+)/mi', $text, $m) !== 1) {
                $w[] = 'security.txt needs an "Expires:" line (RFC 9116), e.g. Expires: ' . gmdate('Y-m-d', time() + 300 * 86400) . 'T00:00:00Z (less than a year ahead).';
            } elseif (strtotime($m[1]) !== false && strtotime($m[1]) < time()) {
                $w[] = 'The Expires date of security.txt is in the past.';
            }
        }
        if ($name === 'llms.txt' && preg_match('/^# \S/m', $text) !== 1) {
            $w[] = 'llms.txt should start with "# Site name" (llmstxt.org), followed by "> a one-line summary".';
        }
        if ($name === 'ads.txt' && preg_match('/^[^#\s][^,\n]*,\s*[^,\n]+,\s*(DIRECT|RESELLER)/mi', $text) !== 1) {
            $w[] = 'ads.txt has no "domain, publisher id, DIRECT|RESELLER" line; check the format your ad network gave.';
        }
        return $w;
    }

    /** True when the robots.txt group for "User-agent: *" contains "Disallow: /". */
    public static function robotsBlocksAll(string $robots): bool
    {
        $inStar = false;
        $lastWasAgent = false;
        foreach (preg_split('/\R/', $robots) ?: [] as $line) {
            $line = trim((string) preg_replace('/#.*$/', '', $line));
            if ($line === '' || strpos($line, ':') === false) {
                continue;
            }
            list($field, $value) = array_map('trim', explode(':', $line, 2));
            $field = strtolower($field);
            if ($field === 'user-agent') {
                $inStar = $lastWasAgent ? ($inStar || $value === '*') : $value === '*';
                $lastWasAgent = true;
                continue;
            }
            $lastWasAgent = false;
            if ($inStar && $field === 'disallow' && $value === '/') {
                return true;
            }
        }
        return false;
    }

    /**
     * Who answers a request for the file. A physical file in the web root is served by the web server before
     * WordPress runs; an SEO plugin that generates the file is next; then this plugin's stored copy.
     */
    public static function winner(bool $physical, bool $seoPluginGenerates, bool $stored): string
    {
        if ($physical) {
            return 'physical_file';
        }
        if ($seoPluginGenerates) {
            return 'seo_plugin';
        }
        return $stored ? 'divi5_mcp' : 'none';
    }
}
