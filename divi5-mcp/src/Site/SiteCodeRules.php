<?php
namespace Divi5Mcp\Site;

/**
 * Site code snippets (head, after body open, footer): validation, typed tag builders and rendering. Pure: no WordPress.
 *
 * A snippet: id, label, location (head|body_open|footer), scope ("site" or a list of post ids), content (HTML made of
 * link/meta/style/script/noscript tags, never PHP), enabled, priority, type (html|preload_image|preconnect|viewport_zoom).
 */
final class SiteCodeRules
{
    const LOCATIONS = ['head', 'body_open', 'footer'];
    const TYPES = ['html', 'preload_image', 'preconnect', 'viewport_zoom'];
    const MAX_SNIPPET_BYTES = 20480;
    const MAX_TOTAL_BYTES = 102400;
    const MAX_SNIPPETS = 50;
    const MAX_SCOPE_IDS = 200;
    const MAX_LABEL = 80;
    /** Top-level elements a snippet may contain. */
    const ALLOWED_TAGS = ['link', 'meta', 'style', 'script', 'noscript'];
    /** Elements allowed only inside <noscript> (tracking fallbacks such as a tag manager iframe or a pixel). */
    const NOSCRIPT_TAGS = ['iframe', 'img'];
    const VIEWPORT_META = '<meta name="viewport" content="width=device-width, initial-scale=1">';

    /** @throws \InvalidArgumentException */
    public static function validId(string $id): string
    {
        if (preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $id) !== 1) {
            throw new \InvalidArgumentException('"id" must be 1-64 characters: lowercase letters, digits, - and _ (starting with a letter or digit).');
        }
        return $id;
    }

    /** A snippet id from a label: lowercase, dashes, at most 64 characters; "snippet" when nothing is left. */
    public static function slug(string $label): string
    {
        $s = strtolower(trim($label));
        $s = (string) preg_replace('/[^a-z0-9]+/', '-', $s);
        $s = trim($s, '-');
        $s = substr($s, 0, 64);
        $s = rtrim($s, '-');
        return $s === '' ? 'snippet' : $s;
    }

    /**
     * @param mixed $scope "site" or a list of positive post ids
     * @return string|int[]
     * @throws \InvalidArgumentException
     */
    public static function scope($scope)
    {
        if ($scope === null || $scope === 'site') {
            return 'site';
        }
        if (!is_array($scope) || $scope === [] || count($scope) > self::MAX_SCOPE_IDS) {
            throw new \InvalidArgumentException('"scope" must be "site" or a list of 1-' . self::MAX_SCOPE_IDS . ' post ids.');
        }
        $ids = [];
        foreach ($scope as $id) {
            if (is_string($id) && preg_match('/^\d+$/', $id) === 1) {
                $id = (int) $id;
            }
            if (!is_int($id) || $id < 1) {
                throw new \InvalidArgumentException('"scope" must be "site" or a list of positive post ids.');
            }
            $ids[$id] = $id;
        }
        $ids = array_values($ids);
        sort($ids);
        return $ids;
    }

    /**
     * Checks snippet HTML: no PHP, valid UTF-8, size limit, and nothing but link/meta/style/script/noscript elements
     * (iframe and img only inside noscript), every script/style/noscript closed, no stray text.
     *
     * @throws \InvalidArgumentException
     */
    public static function checkContent(string $content): string
    {
        $content = str_replace("\r\n", "\n", $content);
        if (trim($content) === '') {
            throw new \InvalidArgumentException('"content" is empty.');
        }
        if (strlen($content) > self::MAX_SNIPPET_BYTES) {
            throw new \InvalidArgumentException(sprintf('"content" is %d bytes; a snippet may be at most %d bytes (20 KB).', strlen($content), self::MAX_SNIPPET_BYTES));
        }
        if (preg_match('//u', $content) !== 1 || strpos($content, "\0") !== false) {
            throw new \InvalidArgumentException('"content" must be valid UTF-8 text without NUL bytes.');
        }
        if (strpos($content, '<?') !== false || stripos($content, '<%') !== false) {
            throw new \InvalidArgumentException('"content" contains "<?" (or "<%"): PHP is never accepted in a snippet. Snippets are HTML only (link, meta, style, script, noscript).');
        }
        // Remove comments and the bodies of script/style; what remains must be tags only.
        $rest = (string) preg_replace('/<!--.*?-->/s', '', $content);
        if (strpos($rest, '<!--') !== false) {
            throw new \InvalidArgumentException('"content" has an HTML comment that is not closed with -->.');
        }
        foreach (['script', 'style'] as $raw) {
            $count = preg_match_all('#<' . $raw . '\b#i', $rest);
            $rest = (string) preg_replace('#(<' . $raw . '\b[^>]*>).*?(</' . $raw . '\s*>)#is', '$1$2', $rest, -1, $closed);
            if ($count !== $closed) {
                throw new \InvalidArgumentException(sprintf('"content" has a <%s> without its closing </%s>.', $raw, $raw));
            }
        }
        $depthNoscript = 0;
        $offset = 0;
        $length = strlen($rest);
        while ($offset < $length) {
            $lt = strpos($rest, '<', $offset);
            $text = $lt === false ? substr($rest, $offset) : substr($rest, $offset, $lt - $offset);
            if (trim($text) !== '' && $depthNoscript === 0) {
                throw new \InvalidArgumentException('"content" has text outside a tag ("' . self::clip(trim($text), 40) . '"). Only link, meta, style, script and noscript elements are allowed.');
            }
            if ($lt === false) {
                break;
            }
            if (preg_match('#\G<(/?)([a-zA-Z][a-zA-Z0-9-]*)\b[^<>]*>#A', $rest, $m, 0, $lt) !== 1) {
                throw new \InvalidArgumentException('"content" has a "<" that does not start a valid tag near "' . self::clip(substr($rest, $lt, 40), 40) . '".');
            }
            $name = strtolower($m[2]);
            $closing = $m[1] === '/';
            if (in_array($name, self::NOSCRIPT_TAGS, true)) {
                if ($depthNoscript === 0) {
                    throw new \InvalidArgumentException(sprintf('<%s> is only allowed inside <noscript>.', $name));
                }
            } elseif (!in_array($name, self::ALLOWED_TAGS, true)) {
                throw new \InvalidArgumentException(sprintf('<%s> is not allowed in a snippet. Allowed: %s (iframe and img only inside noscript).', $name, implode(', ', self::ALLOWED_TAGS)));
            }
            if ($name === 'noscript') {
                $depthNoscript += $closing ? -1 : 1;
                if ($depthNoscript < 0 || $depthNoscript > 1) {
                    throw new \InvalidArgumentException('"content" has unbalanced or nested <noscript> tags.');
                }
            }
            $offset = $lt + strlen($m[0]);
        }
        if ($depthNoscript !== 0) {
            throw new \InvalidArgumentException('"content" has a <noscript> without its closing </noscript>.');
        }
        return trim($content);
    }

    /**
     * A preconnect origin: scheme + host (+ port), nothing else.
     *
     * @throws \InvalidArgumentException
     */
    public static function origin(string $origin): string
    {
        $origin = rtrim(trim($origin), '/');
        $p = parse_url($origin);
        if (!is_array($p) || !isset($p['scheme'], $p['host']) || !in_array(strtolower($p['scheme']), ['https', 'http'], true)
            || isset($p['user']) || isset($p['pass']) || isset($p['path']) || isset($p['query']) || isset($p['fragment'])
            || preg_match('/^[a-z0-9.-]+$/i', $p['host']) !== 1) {
            throw new \InvalidArgumentException('"origin" must be a scheme and host only, for example "https://fonts.gstatic.com" (no path, query or credentials).');
        }
        return strtolower($p['scheme']) . '://' . strtolower($p['host']) . (isset($p['port']) ? ':' . (int) $p['port'] : '');
    }

    public static function preconnectTag(string $origin, bool $crossorigin): string
    {
        return '<link rel="preconnect" href="' . self::attr($origin) . '"' . ($crossorigin ? ' crossorigin' : '') . '>';
    }

    public static function preloadImageTag(string $url, string $srcset = '', string $sizes = '', string $mime = ''): string
    {
        $tag = '<link rel="preload" as="image" href="' . self::attr($url) . '" fetchpriority="high"';
        if ($srcset !== '') {
            $tag .= ' imagesrcset="' . self::attr($srcset) . '"';
            if ($sizes !== '') {
                $tag .= ' imagesizes="' . self::attr($sizes) . '"';
            }
        }
        if ($mime === 'image/webp' || $mime === 'image/avif') {
            $tag .= ' type="' . $mime . '"';
        }
        return $tag . '>';
    }

    /**
     * @param array<string, mixed> $snippet
     */
    public static function appliesTo(array $snippet, int $postId): bool
    {
        if (empty($snippet['enabled'])) {
            return false;
        }
        $scope = $snippet['scope'] ?? 'site';
        if ($scope === 'site') {
            return true;
        }
        return $postId > 0 && is_array($scope) && in_array($postId, array_map('intval', $scope), true);
    }

    /**
     * Snippets for one location and page, ordered by priority (low first) and id.
     *
     * @param array<int, array<string, mixed>> $snippets
     * @return array<int, array<string, mixed>>
     */
    public static function select(array $snippets, string $location, int $postId): array
    {
        $out = [];
        foreach ($snippets as $s) {
            if (is_array($s) && ($s['location'] ?? '') === $location && self::appliesTo($s, $postId)) {
                $out[] = $s;
            }
        }
        usort($out, static function (array $a, array $b): int {
            return [(int) ($a['priority'] ?? 10), (string) ($a['id'] ?? '')] <=> [(int) ($b['priority'] ?? 10), (string) ($b['id'] ?? '')];
        });
        return $out;
    }

    /**
     * The HTML printed at one location. A viewport_zoom snippet prints its meta only when Divi's own viewport meta was
     * removed ($viewportReplaced), so a theme without that action never gets two viewport metas.
     *
     * @param array<int, array<string, mixed>> $snippets
     */
    public static function render(array $snippets, string $location, int $postId, bool $viewportReplaced): string
    {
        $html = '';
        foreach (self::select($snippets, $location, $postId) as $s) {
            if (($s['type'] ?? 'html') === 'viewport_zoom' && !$viewportReplaced) {
                continue;
            }
            $content = isset($s['content']) && is_string($s['content']) ? $s['content'] : '';
            // Defence in depth: stored content is checked on write; never print anything that looks like PHP.
            if ($content === '' || strpos($content, '<?') !== false) {
                continue;
            }
            $html .= $content . "\n";
        }
        return $html;
    }

    /**
     * Whether an enabled viewport_zoom snippet applies to this page.
     *
     * @param array<int, array<string, mixed>> $snippets
     */
    public static function wantsViewport(array $snippets, int $postId): bool
    {
        foreach ($snippets as $s) {
            if (is_array($s) && ($s['type'] ?? '') === 'viewport_zoom' && self::appliesTo($s, $postId)) {
                return true;
            }
        }
        return false;
    }

    /** @param array<int, array<string, mixed>> $snippets */
    public static function totalBytes(array $snippets): int
    {
        $n = 0;
        foreach ($snippets as $s) {
            $n += is_array($s) && isset($s['content']) && is_string($s['content']) ? strlen($s['content']) : 0;
        }
        return $n;
    }

    /** @param array<int, array<string, mixed>> $snippets */
    public static function activeCount(array $snippets): int
    {
        $n = 0;
        foreach ($snippets as $s) {
            if (is_array($s) && !empty($s['enabled'])) {
                $n++;
            }
        }
        return $n;
    }

    /**
     * Fingerprint of the whole set, for optimistic concurrency.
     *
     * @param array<int, array<string, mixed>> $snippets
     */
    public static function hash(array $snippets): string
    {
        return substr(hash('sha256', (string) json_encode(array_values($snippets), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), 0, 16);
    }

    /**
     * Adds or replaces one snippet (matched by id) and checks the set limits.
     *
     * @param array<int, array<string, mixed>> $snippets
     * @param array<string, mixed> $snippet
     * @return array{snippets: array<int, array<string, mixed>>, created: bool}
     * @throws \InvalidArgumentException
     */
    public static function upsert(array $snippets, array $snippet): array
    {
        $out = [];
        $created = true;
        foreach ($snippets as $s) {
            if (is_array($s) && ($s['id'] ?? null) === $snippet['id']) {
                $out[] = $snippet;
                $created = false;
            } else {
                $out[] = $s;
            }
        }
        if ($created) {
            $out[] = $snippet;
        }
        if (count($out) > self::MAX_SNIPPETS) {
            throw new \InvalidArgumentException(sprintf('At most %d snippets; remove one first (remove_site_code).', self::MAX_SNIPPETS));
        }
        if (self::totalBytes($out) > self::MAX_TOTAL_BYTES) {
            throw new \InvalidArgumentException(sprintf('All snippets together would be %d bytes; the limit is %d bytes (100 KB).', self::totalBytes($out), self::MAX_TOTAL_BYTES));
        }
        if (($snippet['type'] ?? '') === 'viewport_zoom') {
            foreach ($out as $s) {
                if (($s['type'] ?? '') === 'viewport_zoom' && $s['id'] !== $snippet['id']) {
                    throw new \InvalidArgumentException('There is already a viewport_zoom snippet ("' . $s['id'] . '"); change that one instead.');
                }
            }
        }
        return ['snippets' => $out, 'created' => $created];
    }

    private static function attr(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function clip(string $text, int $max): string
    {
        return strlen($text) > $max ? substr($text, 0, $max) . '...' : $text;
    }
}
