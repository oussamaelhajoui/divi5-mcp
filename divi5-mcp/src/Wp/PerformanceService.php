<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Perf\LighthouseReport;
use Divi5Mcp\Perf\PsiParser;

/**
 * Runs a Google PageSpeed Insights v5 measurement of one published page of this site. The API key lives in an option
 * (autoload off) and is never returned: only has_key. SiteGround's own speed test calls the same Google endpoint
 * without a key (and may call wp_send_json_error), so it adds nothing and is not used.
 */
final class PerformanceService
{
    const OPTION = 'divi5_mcp_performance';
    const ENDPOINT = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed';

    private static function key(): string
    {
        $o = get_option(self::OPTION, []);
        return is_array($o) && isset($o['psi_api_key']) && is_string($o['psi_api_key']) ? $o['psi_api_key'] : '';
    }

    public static function hasKey(): bool
    {
        return self::key() !== '';
    }

    /** Pure check of a key's shape (letters, digits, - and _). */
    public static function keyLooksValid(string $key): bool
    {
        return preg_match('/^[A-Za-z0-9_\-]{20,100}$/', $key) === 1;
    }

    /** Stores (or with "" removes) the key; the caller has validated it. */
    public static function storeKey(string $key): void
    {
        update_option(self::OPTION, ['psi_api_key' => $key], false);
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, bool>
     * @throws ToolException
     */
    public static function setSettings(array $args): array
    {
        if (!array_key_exists('psi_api_key', $args) || !is_string($args['psi_api_key'])) {
            throw new ToolException('Pass "psi_api_key": a Google API key (text), or "" to remove the stored key.');
        }
        $key = trim($args['psi_api_key']);
        if ($key !== '' && preg_match('/^[A-Za-z0-9_\-]{20,100}$/', $key) !== 1) {
            throw new ToolException('"psi_api_key" does not look like a Google API key (20-100 letters, digits, - and _). Nothing was stored.');
        }
        update_option(self::OPTION, ['psi_api_key' => $key], false);
        return ['has_key' => self::key() !== ''];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     * @throws ToolException
     */
    public static function measure(array $args): array
    {
        list($postId, $target, $strategy) = self::target($args);
        $key = self::key();
        $query = ['url' => $target, 'strategy' => $strategy, 'category' => 'performance'];
        if ($key !== '') {
            $query['key'] = $key;
        }
        $body = self::request(http_build_query($query, '', '&', PHP_QUERY_RFC3986), $key);
        try {
            $result = PsiParser::parse($body);
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
        return ['post_id' => $postId > 0 ? $postId : null, 'url' => $target, 'strategy' => $strategy, 'source' => 'Google PageSpeed Insights v5 (Lighthouse lab data)', 'used_api_key' => $key !== ''] + $result + [
            'note' => 'Lab results vary a few points between runs; measure twice before concluding. Fix what has can_fix_with_mcp, then purge_cache and measure again.',
        ];
    }

    /**
     * get_lighthouse_report: one PSI call for the requested categories (cached 10 minutes per URL + strategy +
     * categories), returned as compact sections.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     * @throws ToolException
     */
    public static function lighthouse(array $args): array
    {
        list($postId, $target, $strategy) = self::target($args);
        $categories = $args['categories'] ?? LighthouseReport::CATEGORIES;
        $categories = is_string($categories) ? [$categories] : (is_array($categories) ? array_values($categories) : []);
        foreach ($categories as $c) {
            if (!in_array($c, LighthouseReport::CATEGORIES, true)) {
                throw new ToolException('"categories" must be a list of: ' . implode(', ', LighthouseReport::CATEGORIES) . '.');
            }
        }
        if ($categories === []) {
            $categories = LighthouseReport::CATEGORIES;
        }
        sort($categories);
        $sections = $args['section'] ?? ['summary'];
        $sections = is_string($sections) ? [$sections] : (is_array($sections) ? array_values($sections) : []);
        foreach ($sections as $s) {
            if (!in_array($s, LighthouseReport::SECTIONS, true)) {
                throw new ToolException('"section" must be one or more of: ' . implode(', ', LighthouseReport::SECTIONS) . '.');
            }
        }
        if ($sections === []) {
            $sections = ['summary'];
        }
        $sort = isset($args['network_sort']) && $args['network_sort'] === 'start' ? 'start' : 'size';
        $top = isset($args['network_top']) && is_int($args['network_top']) ? $args['network_top'] : 25;
        $fresh = !empty($args['refresh']) && filter_var($args['refresh'], FILTER_VALIDATE_BOOLEAN);
        foreach (['offset', 'limit'] as $k) {
            if (isset($args[$k]) && (!is_int($args[$k]) || $args[$k] < ($k === 'offset' ? 0 : 1))) {
                throw new ToolException(sprintf('"%s" must be a whole number of at least %d.', $k, $k === 'offset' ? 0 : 1));
            }
        }
        $offset = isset($args['offset']) ? (int) $args['offset'] : 0;
        $limit = isset($args['limit']) ? (int) $args['limit'] : null;

        $cacheKey = 'divi5_mcp_lh_' . md5($target . '|' . $strategy . '|' . implode(',', $categories));
        $cached = $fresh ? false : get_transient($cacheKey);
        $key = self::key();
        if (is_array($cached) && isset($cached['body'], $cached['time'])) {
            $body = $cached['body'];
            $fetched = (int) $cached['time'];
            $fromCache = true;
        } else {
            $query = http_build_query(['url' => $target, 'strategy' => $strategy], '', '&', PHP_QUERY_RFC3986);
            foreach ($categories as $c) {
                $query .= '&category=' . rawurlencode(str_replace('-', '_', strtoupper($c)));
            }
            if ($key !== '') {
                $query .= '&key=' . rawurlencode($key);
            }
            $body = self::slim(self::request($query, $key));
            $fetched = time();
            $fromCache = false;
            set_transient($cacheKey, ['body' => $body, 'time' => $fetched], 10 * MINUTE_IN_SECONDS);
        }
        $head = [
            'post_id' => $postId > 0 ? $postId : null,
            'url' => $target,
            'strategy' => $strategy,
            'categories' => $categories,
            'sections' => $sections,
            'fetched' => gmdate('Y-m-d H:i:s', $fetched) . ' UTC',
            'from_cache' => $fromCache,
            'used_api_key' => $key !== '',
        ];
        $tail = [
            'other_sections' => array_values(array_diff(LighthouseReport::SECTIONS, $sections)),
            'note' => 'Ask for other sections with the same arguments: they come from the cached report (10 minutes; refresh: true measures again). For live console logs and the network during clicks and scrolling, also use your own browser tooling.',
        ];
        // Hard cap: the whole answer stays under 20 KB; the sections get what the rest leaves.
        $budget = self::LIGHTHOUSE_MAX_BYTES - LighthouseReport::bytes($head + $tail) - 300;
        try {
            $report = LighthouseReport::build($body, $sections, ['network_sort' => $sort, 'network_top' => $top, 'offset' => $offset, 'limit' => $limit, 'budget' => $budget]);
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
        return $head + $report + $tail;
    }

    const LIGHTHOUSE_MAX_BYTES = 20000;

    /**
     * Keeps only what LighthouseReport reads, so the cached copy stays small (no screenshots, no full-page-screenshot).
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private static function slim(array $body): array
    {
        $out = [];
        foreach (['loadingExperience', 'originLoadingExperience'] as $k) {
            if (isset($body[$k])) {
                $out[$k] = $body[$k];
            }
        }
        $lh = isset($body['lighthouseResult']) && is_array($body['lighthouseResult']) ? $body['lighthouseResult'] : [];
        $keep = [];
        foreach (['requestedUrl', 'finalUrl', 'finalDisplayedUrl', 'lighthouseVersion', 'runWarnings', 'runtimeError', 'categories'] as $k) {
            if (isset($lh[$k])) {
                $keep[$k] = $lh[$k];
            }
        }
        $keep['configSettings'] = ['formFactor' => $lh['configSettings']['formFactor'] ?? ''];
        $audits = [];
        foreach ((array) ($lh['audits'] ?? []) as $id => $a) {
            if (!is_array($a) || in_array($id, ['screenshot-thumbnails', 'final-screenshot', 'full-page-screenshot', 'main-thread-tasks', 'script-treemap-data', 'resource-summary'], true)) {
                continue;
            }
            unset($a['description']);
            if (isset($a['details']) && is_array($a['details'])) {
                unset($a['details']['debugData']);
            }
            $audits[$id] = $a;
        }
        $keep['audits'] = $audits;
        $out['lighthouseResult'] = $keep;
        return $out;
    }

    /**
     * @return array{0: int, 1: string, 2: string} post id (0 for a URL), target URL, strategy
     * @throws ToolException
     */
    private static function target(array $args): array
    {
        $postId = isset($args['post_id']) && is_numeric($args['post_id']) ? (int) $args['post_id'] : 0;
        $url = isset($args['url']) && is_string($args['url']) ? trim($args['url']) : '';
        if (($postId > 0) === ($url !== '')) {
            throw new ToolException('Pass exactly one of post_id (a published page or post) or url (a published URL on this site).');
        }
        if ($url !== '' && stripos($url, PreviewLink::QUERY_VAR) !== false) {
            throw new ToolException('This is a preview link: it carries a private token and must not be sent to Google. Pass the public URL or the post_id of a published page.');
        }
        $strategy = isset($args['strategy']) && is_string($args['strategy']) ? $args['strategy'] : 'mobile';
        if (!in_array($strategy, ['mobile', 'desktop'], true)) {
            throw new ToolException('"strategy" must be "mobile" (default) or "desktop".');
        }

        if ($postId > 0) {
            $post = get_post($postId);
            if (!$post) {
                throw new ToolException(sprintf('No post with ID %d. Use list_content to find valid IDs.', $postId));
            }
            if (!current_user_can('edit_post', $postId)) {
                throw new ToolException(sprintf('You may not edit post %d, so it cannot be measured through this tool.', $postId));
            }
            if ((string) $post->post_password !== '') {
                throw new ToolException(sprintf('Post %d is password-protected: Google cannot load it, and measuring it would only measure the password form. Remove the password first.', $postId));
            }
            if ((string) $post->post_status !== 'publish') {
                throw new ToolException(sprintf('Post %d is "%s". PageSpeed Insights loads the public URL, so drafts and private pages cannot be measured: publish the page first (set_page_meta with post_status publish), or use get_performance_hints for an offline check.', $postId, (string) $post->post_status));
            }
            $link = get_permalink($postId);
            $target = is_string($link) ? $link : '';
        } else {
            $host = wp_parse_url(home_url('/'), PHP_URL_HOST);
            if (!is_string($host) || !CacheService::isSameSite($url, $host)) {
                throw new ToolException('"url" must be a full http(s) URL on this site (' . (is_string($host) ? $host : 'unknown host') . ').');
            }
            $resolved = (int) url_to_postid($url);
            if ($resolved > 0) {
                $p = get_post($resolved);
                if (!current_user_can('edit_post', $resolved)) {
                    throw new ToolException('You may not edit the page behind this URL, so it cannot be measured through this tool.');
                }
                if ($p && (string) $p->post_password !== '') {
                    throw new ToolException('That page is password-protected, so Google cannot measure it.');
                }
                if ($p && (string) $p->post_status !== 'publish') {
                    throw new ToolException('That page is not published; PageSpeed Insights can only measure published pages.');
                }
            }
            $target = $url;
        }
        if ($target === '') {
            throw new ToolException('The page has no public URL.');
        }
        return [$postId, $target, $strategy];
    }

    /**
     * One GET to the PSI endpoint. The key is only in the query string sent to Google; it is cleaned from every message.
     *
     * @return array<string, mixed> decoded body
     * @throws ToolException
     */
    private static function request(string $query, string $key): array
    {
        $response = wp_remote_get(self::ENDPOINT . '?' . $query, ['timeout' => 60]);
        if (is_wp_error($response)) {
            throw new ToolException('The request to Google PageSpeed Insights failed: ' . self::clean($response->get_error_message(), $key) . '. Try again later.');
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        $body = json_decode((string) wp_remote_retrieve_body($response), true);
        if ($code !== 200 || !is_array($body)) {
            $message = is_array($body) && isset($body['error']['message']) && is_string($body['error']['message']) ? self::clean($body['error']['message'], $key) : '';
            if ($code === 429) {
                throw new ToolException('Google PageSpeed Insights answered 429 (quota exceeded).' . ($key === ''
                    ? ' No API key is stored, so the small quota shared by every site without a key applies. Fix: create a free Google API key with the PageSpeed Insights API enabled and store it in wp-admin > Settings > Divi 5 MCP (PageSpeed Insights API key), or with set_performance_settings {psi_api_key}. Or retry later.'
                    : ' The quota of the stored API key is used up; retry later or raise the quota in the Google Cloud console.'));
            }
            throw new ToolException(sprintf('Google PageSpeed Insights answered HTTP %d%s. The page must be publicly reachable from the internet (a local or password-protected site cannot be measured).', $code, $message !== '' ? ': ' . $message : ''));
        }
        return $body;
    }

    private static function clean(string $text, string $key): string
    {
        return $key !== '' ? str_replace($key, '[key]', $text) : $text;
    }
}
