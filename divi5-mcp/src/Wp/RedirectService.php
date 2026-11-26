<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Mcp\StrictFlag;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Redirects\RedirectRules;
use Divi5Mcp\Site\RingBuffer;

/**
 * The redirect tools for the "301 Redirects" plugin (eps-301-redirects). Rows are read with the plugin's own
 * EPS_Redirects::get_all() and written with EPS_Redirects::_save_redirects(), the function its admin screen uses; a row
 * is deleted the way its AJAX handler does. The whole table is copied to a snapshot before every change.
 */
final class RedirectService
{
    const SNAPSHOTS = 'divi5_mcp_redirect_snapshots';
    const LOG_OPTION = 'eps_redirects_404_log';
    const READ_TOOL = 'list_redirects';
    const TARGET_CHECKS = 10;
    const PAGE_SCAN = 2000;

    /** Version of the active 301 Redirects plugin, or null. */
    public static function version(): ?string
    {
        return defined('EPS_REDIRECT_VERSION') && class_exists('EPS_Redirects') && is_callable(['EPS_Redirects', '_save_redirects'])
            ? (string) constant('EPS_REDIRECT_VERSION')
            : null;
    }

    public static function missingMessage(): string
    {
        $pro = defined('WF301_PLUGIN_FILE') ? ' WP 301 Redirects PRO is active instead; it stores its rules differently and is not supported by these tools.' : '';
        return 'The plugin "301 Redirects" (eps-301-redirects) is not active on this site, so there are no redirects to read or change.' . $pro
            . ' To get it: install_plugin {"slug": "eps-301-redirects"}, then activate_plugin (plugins group, switched off by default; an administrator enables it in wp-admin > Settings > Divi 5 MCP). Or install it in wp-admin > Plugins.';
    }

    /** @throws ToolException */
    private static function requireActive(): void
    {
        if (self::version() === null) {
            throw new ToolException(self::missingMessage());
        }
        if (!self::tableExists()) {
            throw new ToolException('The 301 Redirects plugin is active but its database table is missing. Open wp-admin > Settings > 301 Redirects once (it offers to create the table), then retry.');
        }
    }

    private static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'redirects';
    }

    private static function tableExists(): bool
    {
        global $wpdb;
        $table = self::table();
        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table;
    }

    /** @return array<int, array<string, mixed>> raw table rows, newest first */
    private static function raw(): array
    {
        $out = [];
        foreach ((array) call_user_func(['EPS_Redirects', 'get_all']) as $row) {
            $row = (array) $row;
            $out[] = [
                'id' => (int) ($row['id'] ?? 0),
                'url_from' => (string) ($row['url_from'] ?? ''),
                'url_to' => (string) ($row['url_to'] ?? ''),
                'status' => (string) ($row['status'] ?? ''),
                'type' => (string) ($row['type'] ?? 'url'),
                'count' => (int) ($row['count'] ?? 0),
            ];
        }
        return $out;
    }

    private static function home(): string
    {
        return (string) home_url();
    }

    /** Where a stored target sends the visitor: the plugin treats a numeric target as a post id. */
    private static function targetUrl(string $stored): string
    {
        if (is_numeric($stored)) {
            $link = get_permalink((int) $stored);
            return is_string($link) ? $link : '';
        }
        return urldecode(html_entity_decode($stored));
    }

    /**
     * @param array<int, array<string, mixed>> $raw
     * @return array<int, array<string, mixed>> rows for RedirectRules
     */
    private static function rows(array $raw): array
    {
        $out = [];
        foreach ($raw as $row) {
            $out[] = [
                'id' => (int) $row['id'],
                'source' => (string) $row['url_from'],
                'target' => (string) $row['url_to'],
                'status' => (string) $row['status'],
                'type' => is_numeric($row['url_to']) ? 'post' : 'url',
                'hits' => (int) $row['count'],
                'target_url' => self::targetUrl((string) $row['url_to']),
            ];
        }
        return $out;
    }

    /** Paths (relative to the site address) that carry the REST API and the MCP endpoint. */
    private static function protectedPaths(): array
    {
        $paths = [function_exists('rest_get_url_prefix') ? (string) rest_get_url_prefix() : 'wp-json'];
        $key = RedirectRules::requestKey((string) rest_url(RestController::REST_NAMESPACE . RestController::ROUTE), self::home());
        if ($key !== null && $key !== '' && strpos($key, '?') === false) {
            $paths[] = $key;
            $paths[] = dirname($key);
        }
        return array_values(array_unique(array_filter($paths, static function ($path) {
            return is_string($path) && $path !== '' && $path !== '.';
        })));
    }

    /** The published post a path on this site shows, or 0. */
    private static function publishedPostAt(string $storedSource): int
    {
        if (strpos($storedSource, '?') !== false) {
            return 0;
        }
        $id = (int) url_to_postid(home_url('/' . $storedSource));
        return $id > 0 && get_post_status($id) === 'publish' ? $id : 0;
    }

    private static function view(array $row): array
    {
        $isPost = $row['type'] === 'post';
        $status = (string) $row['status'];
        return [
            'id' => (int) $row['id'],
            'source' => '/' . ltrim((string) $row['source'], '/'),
            'target' => $isPost ? null : (string) $row['target_url'],
            'target_post_id' => $isPost ? (int) $row['target'] : null,
            'target_url' => (string) $row['target_url'],
            'status' => ctype_digit($status) ? (int) $status : $status,
            'active' => RedirectRules::isActive($status),
            'hits' => (int) $row['hits'],
        ];
    }

    /** @return array<int, array{index: int, time: string, user_login: string, source: string, rows: int}> */
    private static function snapshotList(): array
    {
        $out = [];
        $stored = get_option(self::SNAPSHOTS, []);
        foreach (is_array($stored) ? array_values($stored) : [] as $i => $entry) {
            $out[] = [
                'index' => $i,
                'time' => gmdate('Y-m-d H:i', (int) ($entry['time'] ?? 0)) . ' UTC',
                'user_login' => (string) ($entry['user_login'] ?? ''),
                'source' => (string) ($entry['source'] ?? ''),
                'rows' => is_array($entry['state'] ?? null) ? count($entry['state']) : 0,
            ];
        }
        return $out;
    }

    private static function pushSnapshot(array $raw, string $source): void
    {
        $stored = get_option(self::SNAPSHOTS, []);
        $user = wp_get_current_user();
        $entry = ['state' => array_values($raw), 'time' => time(), 'user_login' => (string) $user->user_login, 'source' => $source];
        update_option(self::SNAPSHOTS, RingBuffer::push(is_array($stored) ? array_values($stored) : [], $entry, RedirectRules::SNAPSHOT_LIMIT), false);
    }

    /** @throws ToolException */
    private static function assertHash($expected, string $actual): void
    {
        if (!is_string($expected) || $expected === '') {
            throw new ToolException(sprintf('Pass expected_state_hash (state_hash from your latest %s call), so an outdated view cannot overwrite newer redirects. Current: %s.', self::READ_TOOL, $actual));
        }
        if ($expected !== $actual) {
            throw new ToolException(sprintf('The redirects changed since you read them (expected %s, now %s). Call %s again and retry.', $expected, $actual, self::READ_TOOL));
        }
    }

    /** @throws ToolException */
    private static function assertSmallEnough(array $raw): void
    {
        if (count($raw) > RedirectRules::MAX_ROWS) {
            throw new ToolException(sprintf('This site has %d redirects; above %d the table is too large to snapshot before a change, so these tools do not write to it. Manage the redirects in wp-admin > Settings > 301 Redirects.', count($raw), RedirectRules::MAX_ROWS));
        }
    }

    /** Purges the cached copy of the old address, so the redirect is seen at once. Never throws. */
    private static function purge(array $storedSources): array
    {
        $out = [];
        foreach (array_slice(array_values(array_unique($storedSources)), 0, 20) as $source) {
            $url = home_url('/' . $source);
            try {
                $report = CacheService::purge(['url' => $url]);
                $out[] = ['url' => $url, 'purged' => $report['purged'] ?? [], 'requested' => $report['requested'] ?? [], 'skipped' => $report['skipped'] ?? []];
            } catch (\Throwable $e) {
                $out[] = ['url' => $url, 'note' => 'not purged: ' . $e->getMessage()];
            }
        }
        return $out;
    }

    // ---------------------------------------------------------------- read

    public static function listRedirects(array $args): array
    {
        if (self::version() === null) {
            return ['active' => false, 'note' => self::missingMessage()];
        }
        StrictFlag::onlyArgs($args, ['search', 'page', 'per_page', 'check_targets']);
        self::requireActive();
        $search = isset($args['search']) && is_string($args['search']) ? strtolower(trim($args['search'])) : '';
        $perPage = isset($args['per_page']) && is_numeric($args['per_page']) ? max(1, min(200, (int) $args['per_page'])) : 50;
        $page = isset($args['page']) && is_numeric($args['page']) ? max(1, (int) $args['page']) : 1;
        $checkTargets = array_key_exists('check_targets', $args) && $args['check_targets'] !== null ? StrictFlag::parse($args['check_targets'], 'check_targets') : true;

        $raw = self::raw();
        $rows = self::rows($raw);
        $home = self::home();
        $problems = RedirectRules::problems($rows, $home);
        $matching = [];
        foreach ($rows as $row) {
            if ($search !== '' && strpos(strtolower($row['source'] . ' ' . $row['target_url'] . ' ' . $row['target']), $search) === false) {
                continue;
            }
            $matching[] = $row;
        }
        $total = count($matching);
        $slice = array_slice($matching, ($page - 1) * $perPage, $perPage);
        $checked = 0;
        $notChecked = 0;
        $items = [];
        foreach ($slice as $row) {
            $found = $problems[(int) $row['id']];
            $active = RedirectRules::isActive((string) $row['status']);
            if ($row['type'] === 'post') {
                $state = get_post_status((int) $row['target']);
                if ($state !== 'publish') {
                    $found[] = ['code' => 'target_missing', 'detail' => $state === false ? 'The target post ' . (int) $row['target'] . ' does not exist (any more).' : 'The target post ' . (int) $row['target'] . ' is not published (status: ' . $state . '), so visitors get a 404.'];
                }
            } elseif ($active && $checkTargets && $row['target_url'] !== '' && RedirectRules::requestKey((string) $row['target_url'], $home) !== null) {
                // Only addresses of this site (same host and port, inside the site address) are ever requested.
                $postId = (int) url_to_postid((string) $row['target_url']);
                if ($postId > 0 && get_post_status($postId) === 'publish') {
                    // A published page: no request needed.
                } elseif ($checked >= self::TARGET_CHECKS) {
                    $notChecked++;
                } else {
                    $checked++;
                    $probe = Loopback::request('GET', (string) $row['target_url'], 4);
                    if (isset($probe['status']) && in_array((int) $probe['status'], [404, 410], true)) {
                        $found[] = ['code' => 'target_404', 'detail' => 'The target answers HTTP ' . (int) $probe['status'] . '.'];
                    }
                }
            }
            if ($active) {
                $hidden = self::publishedPostAt((string) $row['source']);
                if ($hidden > 0) {
                    $found[] = ['code' => 'hides_published_page', 'detail' => 'A published page or post (id ' . $hidden . ') lives at this address; the redirect makes it unreachable.', 'post_id' => $hidden];
                }
                $reason = RedirectRules::protectedReason((string) $row['source'], self::protectedPaths());
                if ($reason !== null) {
                    $found[] = ['code' => 'protected_source', 'detail' => $reason];
                }
            }
            $items[] = self::view($row) + ['problems' => $found];
        }
        return [
            'active' => true,
            'plugin_version' => self::version(),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'redirects' => $items,
            'target_requests_made' => $checked,
            'targets_not_checked' => $notChecked,
            'notes' => array_values(array_filter([
                'The plugin matches the whole request (path and query string, lowercase, trailing slash ignored); a visit with extra query parameters such as ?utm_source=... does not match. Of duplicates the newest active row wins. It stores a hit counter but no time of the last hit.',
                $notChecked > 0 ? $notChecked . ' internal target(s) on this page were not requested (at most ' . self::TARGET_CHECKS . ' requests per call); use test_redirect for those.' : '',
                !$checkTargets ? 'check_targets is off: targets were not requested, so target_404 is not reported.' : '',
            ])),
            'state_hash' => RedirectRules::hash($raw),
            'snapshots' => self::snapshotList(),
        ];
    }

    public static function log404(array $args): array
    {
        if (self::version() === null) {
            return ['active' => false, 'note' => self::missingMessage()];
        }
        StrictFlag::onlyArgs($args, ['limit']);
        $limit = isset($args['limit']) && is_numeric($args['limit']) ? max(1, min(200, (int) $args['limit'])) : 50;
        $stored = get_option(self::LOG_OPTION, []);
        $groups = RedirectRules::log404($stored);
        $out = [];
        foreach (array_slice($groups, 0, $limit) as $group) {
            $out[] = [
                'path' => $group['path'],
                'count' => $group['count'],
                'last_seen' => $group['last_seen'] > 0 ? gmdate('Y-m-d H:i', $group['last_seen']) : null,
                'query_string_removed' => $group['had_query'],
            ];
        }
        return [
            'active' => true,
            'entries_in_log' => is_array($stored) ? count($stored) : 0,
            'paths' => $out,
            'notes' => [
                'The free plugin keeps only the latest 404 requests (50 by default), so counts cover a short period. last_seen is in the site\'s time zone.',
                'It stores no referrer, so none is given. Query strings, user agents and visitor data are left out on purpose.',
                'suggest_redirects proposes targets for paths that match a published page.',
            ],
        ];
    }

    /** @return array<int, array{id: int, slug: string, path: string}> */
    private static function publishedPages(): array
    {
        $types = array_values(array_diff((array) get_post_types(['public' => true]), ['attachment']));
        if ($types === []) {
            return [];
        }
        $ids = get_posts(['post_type' => $types, 'post_status' => 'publish', 'numberposts' => self::PAGE_SCAN, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'DESC', 'suppress_filters' => true]);
        $home = self::home();
        $out = [];
        foreach ((array) $ids as $id) {
            $link = get_permalink((int) $id);
            $key = is_string($link) ? RedirectRules::requestKey($link, $home) : null;
            if ($key === null || $key === '' || strpos($key, '?') !== false) {
                continue;
            }
            $out[] = ['id' => (int) $id, 'slug' => (string) get_post_field('post_name', (int) $id), 'path' => $key];
        }
        return $out;
    }

    public static function suggest(array $args): array
    {
        if (self::version() === null) {
            return ['active' => false, 'note' => self::missingMessage()];
        }
        StrictFlag::onlyArgs($args, []);
        self::requireActive();
        $log = RedirectRules::log404(get_option(self::LOG_OPTION, []));
        $existing = [];
        foreach (self::raw() as $row) {
            $existing[] = RedirectRules::key((string) $row['url_from']);
        }
        $suggestions = RedirectRules::suggestions($log, self::publishedPages(), $existing, self::protectedPaths());
        foreach ($suggestions as $i => $suggestion) {
            $suggestions[$i]['target_url'] = (string) get_permalink((int) $suggestion['target_post_id']);
            $suggestions[$i]['save_with'] = ['source' => $suggestion['source'], 'target' => (int) $suggestion['target_post_id'], 'status' => 301];
        }
        return [
            'active' => true,
            'paths_in_404_log' => count($log),
            'suggestions' => $suggestions,
            'notes' => [
                'Only 404 paths whose last part is (nearly) the slug of exactly one published page are listed; everything else needs a human decision. Nothing was saved.',
                'Show the list to the user before saving: a "medium" match can be a different page with a similar name. Save with save_redirect or import_redirects.',
            ],
        ];
    }

    public static function test(array $args): array
    {
        StrictFlag::onlyArgs($args, ['path']);
        $path = $args['path'] ?? null;
        if (!is_string($path) || trim($path) === '' || preg_match('#^[a-z][a-z0-9+.-]*:#i', trim($path)) === 1 || strpos(trim($path), '//') === 0 || preg_match('/[\x00-\x20\x7f\\\\#]/', trim($path)) === 1 || strlen($path) > RedirectRules::MAX_LENGTH) {
            throw new ToolException('"path" must be a path on this site without scheme and host, for example "/old-page" (a query string is allowed).');
        }
        $path = '/' . ltrim(trim($path), '/');
        $url = home_url($path);
        $probe = Loopback::request('GET', $url, 8);
        $status = isset($probe['status']) ? (int) $probe['status'] : null;
        $location = isset($probe['location']) ? (string) $probe['location'] : null;
        $out = [
            'requested' => $url,
            'status' => $status,
            'location' => $location,
            'redirects' => $status !== null && $status >= 300 && $status < 400 && $location !== null,
        ];
        if ($status === null) {
            $out['error'] = 'The request from the server to itself failed: ' . (string) ($probe['error'] ?? 'unknown error') . '. Test the address in a browser or with curl -I instead.';
        }
        if (self::version() !== null && self::tableExists()) {
            $home = self::home();
            $rows = self::rows(self::raw());
            $key = RedirectRules::requestKey($url, $home);
            $match = $key !== null ? (RedirectRules::effective($rows)[$key] ?? null) : null;
            if ($match !== null) {
                $pos = strpos($path, '?');
                $expected = (string) $match['target_url'] . ($pos !== false ? '?' . substr($path, $pos + 1) : '');
                $out['stored_redirect'] = ['id' => (int) $match['id'], 'status' => (int) $match['status'], 'expected_location' => $expected];
                if ($status === null) {
                    $out['verdict'] = 'unknown: the request failed.';
                } elseif (!$out['redirects']) {
                    $out['verdict'] = 'NOT WORKING: redirect ' . (int) $match['id'] . ' is stored for this path but the site answered HTTP ' . $status . ' without a redirect. A page cache may still hold the old answer (purge_cache {"everything": true}), or the web server answers this path before WordPress runs (a real file or folder).';
                } elseif ($location !== $expected || $status !== (int) $match['status']) {
                    $out['verdict'] = 'DIFFERENT: the site redirects, but not as redirect ' . (int) $match['id'] . ' says (expected ' . (int) $match['status'] . ' to ' . $expected . '). Something else answers first: a cache, a server rule or another plugin.';
                } else {
                    $out['verdict'] = 'OK: redirect ' . (int) $match['id'] . ' fires as stored.';
                }
            } elseif ($out['redirects']) {
                $out['verdict'] = 'The site redirects this path, but not through a stored 301 Redirects rule (WordPress itself, the web server or another plugin does it).';
            } else {
                $out['verdict'] = 'No redirect is stored for this path and the site does not redirect it.';
            }
        } else {
            $out['note'] = 'The 301 Redirects plugin is not active, so only the answer of the site is shown.';
        }
        $out['notes'] = ['The request comes from the server itself, without cookies and without following redirects; a CDN in front of the site is not always passed, so also check from outside when one is used.', 'A test request counts as a hit in the plugin\'s counter.'];
        return $out;
    }

    // ---------------------------------------------------------------- write

    /**
     * One row from tool arguments, validated on its own. $current is the stored row when an existing one is changed.
     *
     * @return array{entry: array<string, mixed>, warnings: string[]}
     * @throws ToolException
     */
    private static function entry(array $input, ?array $current): array
    {
        $warnings = [];
        $source = array_key_exists('source', $input) && $input['source'] !== null
            ? RedirectRules::source($input['source'], self::protectedPaths())
            : ($current !== null ? (string) $current['url_from'] : RedirectRules::source(null));
        if (array_key_exists('target', $input) && $input['target'] !== null) {
            $target = RedirectRules::target($input['target']);
        } elseif ($current !== null) {
            $target = ['type' => is_numeric($current['url_to']) ? 'post' : 'url', 'value' => (string) $current['url_to']];
        } else {
            $target = RedirectRules::target(null);
        }
        $status = array_key_exists('status', $input) && $input['status'] !== null
            ? RedirectRules::status($input['status'])
            : ($current !== null && in_array((string) $current['status'], RedirectRules::STATUSES, true) ? (string) $current['status'] : '301');
        if (sanitize_text_field($source) !== $source || sanitize_text_field($target['value']) !== $target['value']) {
            throw new ToolException('The source or target contains text WordPress would strip when the plugin saves it (HTML or encoded characters). Use plain addresses.');
        }
        $label = '"/' . $source . '"';
        if ($target['type'] === 'post') {
            $post = get_post((int) $target['value']);
            if (!$post || $post->post_status !== 'publish' || !is_post_type_viewable($post->post_type)) {
                throw new ToolException(sprintf('%s: target post %d %s. Pass the id of a published page or post (list_content), or a full URL.', $label, (int) $target['value'], !$post ? 'does not exist' : 'is not a published, public page or post'));
            }
            $targetUrl = (string) get_permalink($post);
        } else {
            $targetUrl = $target['value'];
            if (RedirectRules::isExternal($targetUrl, self::home())) {
                $warnings[] = $label . ': the target is on another host (' . (string) wp_parse_url($targetUrl, PHP_URL_HOST) . '). Visitors leave this site; make sure that is intended.';
            }
        }
        if (strpos($source, '?') !== false) {
            $warnings[] = $label . ': the source has a query string. The plugin then matches only a request with exactly this query string, and it adds the same query string to the target.';
        }
        if (RedirectRules::isActive($status)) {
            $hidden = self::publishedPostAt($source);
            if ($hidden > 0) {
                $warnings[] = sprintf('%s: a published page or post (id %d) lives at this address. With this redirect nobody can reach it any more; trash or rename that page if that is intended.', $label, $hidden);
            }
            if ($status !== '301') {
                $warnings[] = $label . ': ' . $status . ' is a temporary redirect; search engines keep the old address. Use 301 for a page that moved for good.';
            }
        } else {
            $warnings[] = $label . ': status "inactive" stores the redirect without using it.';
        }
        return [
            'entry' => ['source' => $source, 'target' => $target['value'], 'type' => $target['type'], 'status' => $status, 'target_url' => $targetUrl],
            'warnings' => $warnings,
        ];
    }

    private static function ruleRow(int $id, array $entry, int $hits = 0): array
    {
        return ['id' => $id, 'source' => $entry['source'], 'target' => $entry['target'], 'status' => $entry['status'], 'type' => $entry['type'], 'hits' => $hits, 'target_url' => $entry['target_url']];
    }

    /** The plugin's own save: the array its admin form builds. @return int[] ids */
    private static function pluginSave(array $entries): array
    {
        $payload = [];
        foreach ($entries as $entry) {
            $payload[] = [
                'id' => $entry['id'] ?? false,
                'url_from' => $entry['source'],
                'url_to' => $entry['target'],
                'type' => is_numeric($entry['target']) ? 'post' : 'url',
                'status' => $entry['status'],
            ];
        }
        $ids = call_user_func(['EPS_Redirects', '_save_redirects'], $payload);
        return array_map('intval', is_array($ids) ? $ids : []);
    }

    /** @param array<int, array<string, mixed>> $raw */
    private static function findRaw(array $raw, int $id): ?array
    {
        foreach ($raw as $row) {
            if ((int) $row['id'] === $id) {
                return $row;
            }
        }
        return null;
    }

    /** True when the stored row does what the entry asked (the plugin may turn an internal URL into its post id). */
    private static function stored(?array $rawRow, array $entry): bool
    {
        if ($rawRow === null || RedirectRules::key((string) $rawRow['url_from']) !== RedirectRules::key($entry['source']) || (string) $rawRow['status'] !== $entry['status']) {
            return false;
        }
        if ((string) $rawRow['url_to'] === $entry['target']) {
            return true;
        }
        $home = self::home();
        $is = RedirectRules::requestKey(self::targetUrl((string) $rawRow['url_to']), $home);
        return $is !== null && $is === RedirectRules::requestKey((string) $entry['target_url'], $home);
    }

    public static function save(array $args): array
    {
        self::requireActive();
        StrictFlag::onlyArgs($args, ['id', 'source', 'target', 'status', 'dry_run', 'expected_state_hash']);
        $dryRun = StrictFlag::arg($args, 'dry_run');
        $raw = self::raw();
        self::assertSmallEnough($raw);
        $current = null;
        if (isset($args['id'])) {
            if (!is_int($args['id']) || $args['id'] < 1) {
                throw new ToolException('"id" must be the number of an existing redirect (list_redirects); leave it out to add a new one.');
            }
            $current = self::findRaw($raw, $args['id']);
            if ($current === null) {
                throw new ToolException(sprintf('No redirect with id %d. list_redirects shows the ids.', $args['id']));
            }
        }
        $made = self::entry($args, $current);
        $entry = $made['entry'];
        $before = self::rows($raw);
        $after = $before;
        $max = 0;
        foreach ($before as $row) {
            $max = max($max, (int) $row['id']);
        }
        $newId = $current !== null ? (int) $current['id'] : $max + 1;
        if ($current !== null) {
            foreach ($after as $i => $row) {
                if ((int) $row['id'] === $newId) {
                    $after[$i] = self::ruleRow($newId, $entry, (int) $row['hits']);
                }
            }
        } else {
            $after[] = self::ruleRow($newId, $entry);
        }
        $errors = RedirectRules::changeErrors($before, $after, [$newId], self::home());
        if ($errors !== []) {
            throw new ToolException('Refused, nothing was changed. ' . implode(' ', $errors));
        }
        $hash = RedirectRules::hash($raw);
        $plan = [
            'action' => $current !== null ? 'update' : 'add',
            'redirect' => ['id' => $current !== null ? $newId : null, 'source' => '/' . $entry['source'], 'target_url' => $entry['target_url'], 'target_post_id' => $entry['type'] === 'post' ? (int) $entry['target'] : null, 'status' => ctype_digit($entry['status']) ? (int) $entry['status'] : $entry['status']],
            'warnings' => $made['warnings'],
        ];
        if ($current !== null) {
            $plan['before'] = self::view(self::rows([$current])[0]);
        }
        if ($dryRun) {
            return ['dry_run' => true] + $plan + ['state_hash' => $hash, 'next_step' => 'Nothing was changed. Call again without dry_run and with expected_state_hash to save.'];
        }
        self::assertHash($args['expected_state_hash'] ?? null, $hash);
        self::pushSnapshot($raw, 'save_redirect' . ($current !== null ? ' ' . $newId : ''));
        $ids = self::pluginSave([$entry + ($current !== null ? ['id' => $newId] : [])]);
        $savedId = isset($ids[0]) ? (int) $ids[0] : 0;
        $rawAfter = self::raw();
        $row = $savedId > 0 ? self::findRaw($rawAfter, $savedId) : null;
        if (!self::stored($row, $entry)) {
            throw new ToolException('The plugin did not store the redirect as asked (the database refused the row or changed it). list_redirects shows the current state; restore_redirects {"index": 0} puts the table back.');
        }
        $purge = self::purge(array_filter([$entry['source'], $current !== null ? (string) $current['url_from'] : null]));
        return ['dry_run' => false] + $plan + [
            'saved' => self::view(self::rows([$row])[0]),
            'verified' => true,
            'cache' => $purge,
            'snapshot_index' => 0,
            'undo' => 'restore_redirects {"index": 0, "expected_state_hash": ...} puts the whole table back as it was before this change.',
            'state_hash' => RedirectRules::hash($rawAfter),
            'next_step' => RedirectRules::isActive($entry['status']) ? 'Check it: test_redirect {"path": "/' . $entry['source'] . '"}.' : 'The redirect is stored but inactive.',
        ];
    }

    public static function delete(array $args): array
    {
        self::requireActive();
        StrictFlag::onlyArgs($args, ['id', 'dry_run', 'expected_state_hash']);
        $dryRun = StrictFlag::arg($args, 'dry_run');
        if (!isset($args['id']) || !is_int($args['id']) || $args['id'] < 1) {
            throw new ToolException('"id" must be the number of an existing redirect (list_redirects).');
        }
        $raw = self::raw();
        self::assertSmallEnough($raw);
        $current = self::findRaw($raw, $args['id']);
        if ($current === null) {
            throw new ToolException(sprintf('No redirect with id %d. list_redirects shows the ids.', $args['id']));
        }
        $hash = RedirectRules::hash($raw);
        $view = self::view(self::rows([$current])[0]);
        if ($dryRun) {
            return ['dry_run' => true, 'will_delete' => $view, 'state_hash' => $hash, 'next_step' => 'Nothing was changed. Call again without dry_run and with expected_state_hash to delete.'];
        }
        self::assertHash($args['expected_state_hash'] ?? null, $hash);
        self::pushSnapshot($raw, 'delete_redirect ' . (int) $args['id']);
        global $wpdb;
        $wpdb->delete(self::table(), ['id' => (int) $args['id']]);
        $rawAfter = self::raw();
        if (self::findRaw($rawAfter, (int) $args['id']) !== null) {
            throw new ToolException('The redirect could not be deleted (the database refused it). Nothing changed.');
        }
        return [
            'dry_run' => false,
            'deleted' => $view,
            'verified' => true,
            'cache' => self::purge([(string) $current['url_from']]),
            'snapshot_index' => 0,
            'undo' => 'restore_redirects {"index": 0, "expected_state_hash": ...} brings it back.',
            'state_hash' => RedirectRules::hash($rawAfter),
        ];
    }

    public static function import(array $args): array
    {
        self::requireActive();
        StrictFlag::onlyArgs($args, ['redirects', 'on_existing', 'dry_run', 'expected_state_hash']);
        $dryRun = StrictFlag::arg($args, 'dry_run');
        $list = $args['redirects'] ?? null;
        if (!is_array($list) || $list === [] || array_keys($list) !== range(0, count($list) - 1)) {
            throw new ToolException('"redirects" must be a list of {source, target, status?} objects.');
        }
        if (count($list) > RedirectRules::MAX_IMPORT) {
            throw new ToolException(sprintf('At most %d redirects per call; this call has %d. Split it.', RedirectRules::MAX_IMPORT, count($list)));
        }
        $mode = $args['on_existing'] ?? 'refuse';
        if (!in_array($mode, ['refuse', 'update', 'skip'], true)) {
            throw new ToolException('"on_existing" must be "refuse" (default: stop when a source already has a redirect), "update" (change that redirect) or "skip" (leave it as it is).');
        }
        $raw = self::raw();
        self::assertSmallEnough($raw);
        $before = self::rows($raw);
        $byKey = [];
        $max = 0;
        foreach ($before as $row) {
            $key = RedirectRules::key((string) $row['source']);
            if (!isset($byKey[$key]) || (int) $row['id'] > (int) $byKey[$key]['id']) {
                $byKey[$key] = $row;
            }
            $max = max($max, (int) $row['id']);
        }
        $errors = [];
        $warnings = [];
        $seen = [];
        $entries = [];
        $skipped = [];
        $after = $before;
        $touched = [];
        foreach ($list as $i => $item) {
            $n = $i + 1;
            if (!is_array($item)) {
                $errors[] = 'Row ' . $n . ': must be an object {source, target, status?}.';
                continue;
            }
            $unknown = array_diff(array_map('strval', array_keys($item)), ['source', 'target', 'status']);
            if ($unknown !== []) {
                $errors[] = 'Row ' . $n . ': unknown field "' . implode('", "', $unknown) . '" (allowed: source, target, status).';
                continue;
            }
            try {
                if (!isset($item['source']) || !isset($item['target'])) {
                    throw new ToolException('needs both "source" and "target".');
                }
                $made = self::entry($item, null);
            } catch (ToolException $e) {
                $errors[] = 'Row ' . $n . ': ' . $e->getMessage();
                continue;
            }
            $entry = $made['entry'];
            $key = RedirectRules::key($entry['source']);
            if (isset($seen[$key])) {
                $errors[] = sprintf('Row %d: the source "/%s" is also in row %d.', $n, $entry['source'], $seen[$key]);
                continue;
            }
            $seen[$key] = $n;
            $existing = $byKey[$key] ?? null;
            if ($existing !== null && $mode === 'refuse') {
                $errors[] = sprintf('Row %d: "/%s" already has a redirect (id %d). Pass on_existing: "update" to change it or "skip" to leave it.', $n, $entry['source'], (int) $existing['id']);
                continue;
            }
            if ($existing !== null && $mode === 'skip') {
                $skipped[] = ['row' => $n, 'source' => '/' . $entry['source'], 'existing_id' => (int) $existing['id']];
                continue;
            }
            foreach ($made['warnings'] as $warning) {
                $warnings[] = 'Row ' . $n . ': ' . $warning;
            }
            if ($existing !== null) {
                $entry['id'] = (int) $existing['id'];
                foreach ($after as $j => $row) {
                    if ((int) $row['id'] === $entry['id']) {
                        $after[$j] = self::ruleRow($entry['id'], $entry, (int) $row['hits']);
                    }
                }
                $touched[] = $entry['id'];
            } else {
                $max++;
                $after[] = self::ruleRow($max, $entry);
                $touched[] = $max;
            }
            $entries[] = $entry + ['row' => $n];
        }
        if ($errors === []) {
            $errors = RedirectRules::changeErrors($before, $after, $touched, self::home());
        }
        if ($errors !== []) {
            throw new ToolException('Refused, nothing was imported (all rows must be valid). ' . implode(' ', $errors));
        }
        $hash = RedirectRules::hash($raw);
        $plan = [];
        foreach ($entries as $entry) {
            $plan[] = ['row' => $entry['row'], 'action' => isset($entry['id']) ? 'update' : 'add', 'id' => $entry['id'] ?? null, 'source' => '/' . $entry['source'], 'target_url' => $entry['target_url'], 'status' => ctype_digit($entry['status']) ? (int) $entry['status'] : $entry['status']];
        }
        $report = ['dry_run' => $dryRun, 'plan' => $plan, 'skipped' => $skipped, 'warnings' => $warnings];
        if ($dryRun) {
            return $report + ['state_hash' => $hash, 'next_step' => 'Nothing was changed. Show the plan; call again without dry_run and with expected_state_hash to import.'];
        }
        if ($entries === []) {
            return $report + ['note' => 'Nothing to do: every row was skipped.', 'state_hash' => $hash];
        }
        self::assertHash($args['expected_state_hash'] ?? null, $hash);
        self::pushSnapshot($raw, 'import_redirects (' . count($entries) . ' rows)');
        $ids = self::pluginSave($entries);
        $rawAfter = self::raw();
        $ok = count($ids) === count($entries);
        foreach ($entries as $i => $entry) {
            $ok = $ok && self::stored(isset($ids[$i]) ? self::findRaw($rawAfter, (int) $ids[$i]) : null, $entry);
        }
        if (!$ok) {
            self::applyPlan(RedirectRules::restorePlan($rawAfter, $raw));
            throw new ToolException('The plugin did not store every row as asked, so the table was put back as it was: nothing was imported. list_redirects shows the current state.');
        }
        $sources = [];
        foreach ($entries as $entry) {
            $sources[] = $entry['source'];
        }
        return $report + [
            'imported' => count($entries),
            'ids' => $ids,
            'verified' => true,
            'cache' => self::purge($sources),
            'snapshot_index' => 0,
            'undo' => 'restore_redirects {"index": 0, "expected_state_hash": ...} puts the whole table back as it was before this import.',
            'state_hash' => RedirectRules::hash($rawAfter),
            'next_step' => 'Check a few with test_redirect {"path": ...}.',
        ];
    }

    /** Writes a restore plan to the table. */
    private static function applyPlan(array $plan): void
    {
        global $wpdb;
        $table = self::table();
        foreach ($plan['delete'] as $id) {
            $wpdb->delete($table, ['id' => (int) $id]);
        }
        foreach ($plan['update'] as $row) {
            $wpdb->update($table, ['url_from' => $row['url_from'], 'url_to' => $row['url_to'], 'status' => $row['status'], 'type' => $row['type']], ['id' => (int) $row['id']]);
        }
        foreach ($plan['insert'] as $row) {
            $wpdb->insert($table, ['id' => (int) $row['id'], 'url_from' => $row['url_from'], 'url_to' => $row['url_to'], 'status' => $row['status'], 'type' => $row['type'], 'count' => (int) $row['count']]);
        }
    }

    public static function restore(array $args): array
    {
        self::requireActive();
        StrictFlag::onlyArgs($args, ['index', 'dry_run', 'expected_state_hash']);
        $dryRun = StrictFlag::arg($args, 'dry_run');
        $index = $args['index'] ?? null;
        $stored = get_option(self::SNAPSHOTS, []);
        $stored = is_array($stored) ? array_values($stored) : [];
        if (!is_int($index) || $index < 0) {
            throw new ToolException('"index" must be a snapshot number (0 = newest); list_redirects lists them under "snapshots".');
        }
        $entry = RingBuffer::get($stored, $index);
        if ($entry === null || !is_array($entry['state'] ?? null)) {
            throw new ToolException(sprintf('No snapshot %d; there are %d (0 = newest). list_redirects lists them.', $index, count($stored)));
        }
        $raw = self::raw();
        self::assertSmallEnough($raw);
        $plan = RedirectRules::restorePlan($raw, $entry['state']);
        $hash = RedirectRules::hash($raw);
        $summary = [
            'restoring_index' => $index,
            'snapshot_time' => gmdate('Y-m-d H:i', (int) ($entry['time'] ?? 0)) . ' UTC',
            'will_delete' => count($plan['delete']),
            'will_bring_back' => count($plan['insert']),
            'will_change_back' => count($plan['update']),
            'unchanged' => $plan['unchanged'],
            'delete_ids' => $plan['delete'],
        ];
        if ($dryRun) {
            return ['dry_run' => true] + $summary + ['state_hash' => $hash, 'next_step' => 'Nothing was changed. Call again without dry_run and with expected_state_hash to restore.'];
        }
        self::assertHash($args['expected_state_hash'] ?? null, $hash);
        if ($plan['delete'] === [] && $plan['insert'] === [] && $plan['update'] === []) {
            return ['dry_run' => false] + $summary + ['note' => 'Nothing to do: the table already equals that snapshot.', 'state_hash' => $hash];
        }
        self::pushSnapshot($raw, 'restore_redirects ' . $index);
        self::applyPlan($plan);
        $rawAfter = self::raw();
        $left = RedirectRules::restorePlan($rawAfter, $entry['state']);
        $sources = [];
        foreach (array_merge($raw, $rawAfter) as $row) {
            $sources[] = (string) $row['url_from'];
        }
        return ['dry_run' => false] + $summary + [
            'verified' => $left['delete'] === [] && $left['insert'] === [] && $left['update'] === [],
            'cache' => self::purge($sources),
            'snapshot_index' => 0,
            'undo' => 'The state from before this restore is snapshot 0: restore_redirects {"index": 0, "expected_state_hash": ...}.',
            'state_hash' => RedirectRules::hash($rawAfter),
        ];
    }
}
