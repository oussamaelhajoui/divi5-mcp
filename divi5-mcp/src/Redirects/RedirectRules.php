<?php
namespace Divi5Mcp\Redirects;

use Divi5Mcp\Mcp\ToolException;

/**
 * Rules for the "301 Redirects" plugin (eps-301-redirects), pure: no WordPress calls.
 *
 * How the plugin matches (read from its source, 2.85): on every front-end and REST request it lowercases and URL-decodes
 * the whole request URI (path AND query string), strips trailing slashes and compares that with "<home path>/<url_from>"
 * lowercased and without trailing slashes. Of several rows with the same source the newest (highest id) wins. A row is
 * active when its status is 301, 302 or 307. The target is a URL, or a post id that is turned into its permalink; the
 * request's query string is appended to the target.
 *
 * A row here is ['id' => int, 'source' => url_from as stored, 'target' => url_to as stored, 'status' => string,
 * 'type' => 'url'|'post', 'hits' => int, 'target_url' => the URL the visitor is sent to ('' when unknown)].
 */
final class RedirectRules
{
    const STATUSES = ['301', '302', '307', 'inactive'];
    const ACTIVE = ['301', '302', '307'];
    const MAX_IMPORT = 100;
    const MAX_ROWS = 5000;
    const MAX_LENGTH = 1000;
    const MAX_HOPS = 10;
    const SNAPSHOT_LIMIT = 5;

    /** First path segments a redirect may never start at: they would lock people out or cut off this connection. */
    const PROTECTED_SEGMENTS = ['wp-admin', 'wp-login.php', 'wp-json', 'wp-content', 'wp-includes', 'xmlrpc.php', 'wp-cron.php', 'index.php'];

    /**
     * The source as the plugin stores it: a path relative to the site address, without leading or trailing slash.
     *
     * @param mixed $input
     * @param string[] $protectedPaths extra protected paths relative to the site address (REST prefix, MCP endpoint)
     * @throws ToolException
     */
    public static function source($input, array $protectedPaths = []): string
    {
        if (!is_string($input) || trim($input) === '') {
            throw new ToolException('"source" must be a path on this site, for example "/old-page".');
        }
        $value = trim($input);
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $value) === 1 || strpos($value, '//') === 0) {
            throw new ToolException('"source" must be a path on this site without scheme and host, for example "/old-page" (not "https://example.com/old-page").');
        }
        if (strpos($value, '\\') !== false) {
            throw new ToolException('"source" may not contain a backslash; use forward slashes.');
        }
        if (strpos($value, '#') !== false) {
            throw new ToolException('"source" may not contain "#": the part after # never reaches the server.');
        }
        $value = rawurldecode($value);
        if (preg_match('//u', $value) !== 1) {
            throw new ToolException('"source" is not valid UTF-8.');
        }
        if (preg_match('/[\x00-\x20\x7f<>"\'`]/', $value) === 1 || preg_match('/%[0-9a-f]{2}/i', $value) === 1 || strpos($value, '&') !== false && html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8') !== $value) {
            throw new ToolException('"source" contains characters the plugin cannot match (spaces, control characters, quotes, < >, double URL-encoding or HTML entities). Pass the path as it appears in the address bar.');
        }
        $query = '';
        $pos = strpos($value, '?');
        if ($pos !== false) {
            $query = substr($value, $pos + 1);
            $value = substr($value, 0, $pos);
        }
        $segments = [];
        foreach (explode('/', $value) as $segment) {
            if ($segment === '') {
                continue;
            }
            if ($segment === '.' || $segment === '..') {
                throw new ToolException('"source" may not contain "." or ".." path segments.');
            }
            $segments[] = $segment;
        }
        $path = implode('/', $segments);
        if ($path === '') {
            throw new ToolException('The front page ("/") cannot be redirected with this tool: it would take the whole site\'s start page away. Change the front page with set_front_page instead.');
        }
        $stored = $query !== '' ? $path . '?' . $query : $path;
        if (strlen($stored) > self::MAX_LENGTH) {
            throw new ToolException('"source" is too long (maximum ' . self::MAX_LENGTH . ' bytes).');
        }
        $why = self::protectedReason($stored, $protectedPaths);
        if ($why !== null) {
            throw new ToolException($why);
        }
        return $stored;
    }

    /**
     * Why a source may not be redirected, or null.
     *
     * @param string[] $protectedPaths
     */
    public static function protectedReason(string $stored, array $protectedPaths = []): ?string
    {
        $key = self::key($stored);
        $pos = strpos($key, '?');
        $path = $pos === false ? $key : substr($key, 0, $pos);
        $query = $pos === false ? '' : substr($key, $pos + 1);
        if ($path === '') {
            return 'The front page ("/") cannot be redirected with this tool.';
        }
        $first = explode('/', $path)[0];
        if (in_array($first, self::PROTECTED_SEGMENTS, true)) {
            return sprintf('"/%s" is refused: paths under /%s belong to WordPress itself (login, admin, REST API, uploads); a redirect there can lock everyone out or cut off this connection.', $stored, $first);
        }
        if (preg_match('/(^|&)rest_route=/', $query) === 1) {
            return 'A source with "rest_route=" is refused: it is the REST API, which this connection uses.';
        }
        foreach ($protectedPaths as $protected) {
            $protected = self::key((string) $protected);
            if ($protected !== '' && ($path === $protected || strpos($path, $protected . '/') === 0)) {
                return sprintf('"/%s" is refused: it is (part of) the REST API or the MCP endpoint (/%s), which this connection uses.', $stored, $protected);
            }
        }
        return null;
    }

    /** What the plugin compares a request with: the stored source decoded, lowercased, without outer slashes. */
    public static function key(string $stored): string
    {
        $value = urldecode(html_entity_decode($stored, ENT_QUOTES | ENT_HTML401, 'UTF-8'));
        return strtolower(rtrim(ltrim(trim($value), '/'), '/'));
    }

    /**
     * The key a request for $url is matched with, or null when the URL is not on this site (other host, or outside the
     * site address path).
     */
    public static function requestKey(string $url, string $home): ?string
    {
        $u = parse_url(trim($url));
        $h = parse_url(trim($home));
        if (!is_array($u) || !is_array($h) || !isset($u['host'], $h['host'])) {
            return null;
        }
        if (strtolower($u['host']) !== strtolower($h['host']) || (int) ($u['port'] ?? 0) !== (int) ($h['port'] ?? 0)) {
            return null;
        }
        $homePath = rtrim((string) ($h['path'] ?? ''), '/');
        $path = (string) ($u['path'] ?? '/');
        if ($homePath !== '') {
            if (stripos($path . '/', $homePath . '/') !== 0) {
                return null;
            }
            $path = (string) substr($path, strlen($homePath));
        }
        $request = $path . (isset($u['query']) && $u['query'] !== '' ? '?' . $u['query'] : '');
        return strtolower(rtrim(ltrim(urldecode($request), '/'), '/'));
    }

    /** True when $url is on another host than the site. */
    public static function isExternal(string $url, string $home): bool
    {
        $u = parse_url(trim($url));
        $h = parse_url(trim($home));
        return !is_array($u) || !is_array($h) || !isset($u['host'], $h['host']) || strtolower($u['host']) !== strtolower($h['host']);
    }

    /**
     * The target: a post id, or an absolute http(s) URL as the plugin stores it (URL-decoded once, like its own form).
     *
     * @param mixed $input
     * @return array{type: string, value: string} type "post" (value = id) or "url"
     * @throws ToolException
     */
    public static function target($input): array
    {
        if (is_int($input) || (is_string($input) && preg_match('/^\s*[0-9]+\s*$/', $input) === 1)) {
            $id = (int) trim((string) $input);
            if ($id < 1) {
                throw new ToolException('"target" as a post id must be a positive number.');
            }
            return ['type' => 'post', 'value' => (string) $id];
        }
        if (!is_string($input) || trim($input) === '') {
            throw new ToolException('"target" must be an absolute http(s) URL ("https://example.com/new-page/") or the id of a published page or post.');
        }
        $value = urldecode(trim($input));
        if (preg_match('//u', $value) !== 1 || preg_match('/[\x00-\x20\x7f<>"\'`\\\\]/', $value) === 1) {
            throw new ToolException('"target" contains characters that cannot be stored (spaces, "+", control characters, quotes, < >, backslashes). The plugin URL-decodes targets, so a "+" or "%20" becomes a space; use a target without them.');
        }
        if (urldecode(html_entity_decode($value, ENT_QUOTES | ENT_HTML401, 'UTF-8')) !== $value) {
            throw new ToolException('"target" contains "%" sequences or HTML entities that the plugin would decode again when it redirects, so visitors would land on another address. Use a target without them.');
        }
        $parts = parse_url($value);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || !in_array(strtolower($parts['scheme']), ['http', 'https'], true) || isset($parts['user']) || isset($parts['pass'])) {
            throw new ToolException('"target" must be an absolute http or https URL without credentials ("https://example.com/new-page/"), or the id of a published page or post. A relative path is not accepted.');
        }
        if (strlen($value) > self::MAX_LENGTH) {
            throw new ToolException('"target" is too long (maximum ' . self::MAX_LENGTH . ' bytes).');
        }
        return ['type' => 'url', 'value' => $value];
    }

    /**
     * @param mixed $input
     * @throws ToolException
     */
    public static function status($input): string
    {
        if ($input === null) {
            return '301';
        }
        $value = is_int($input) ? (string) $input : (is_string($input) ? strtolower(trim($input)) : '');
        if ($value === 'off') {
            $value = 'inactive';
        }
        if (!in_array($value, self::STATUSES, true)) {
            throw new ToolException('"status" must be 301 (moved permanently, the default), 302 or 307 (temporary), or "inactive" (stored but switched off). The plugin supports no other codes.');
        }
        return $value;
    }

    public static function isActive(string $status): bool
    {
        return in_array($status, self::ACTIVE, true);
    }

    /**
     * The row that answers each source key: of the active rows with the same key the highest id.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, array<string, mixed>>
     */
    public static function effective(array $rows): array
    {
        $map = [];
        foreach ($rows as $row) {
            if (!self::isActive((string) $row['status'])) {
                continue;
            }
            $key = self::key((string) $row['source']);
            if (!isset($map[$key]) || (int) $row['id'] > (int) $map[$key]['id']) {
                $map[$key] = $row;
            }
        }
        return $map;
    }

    /**
     * Follows a row's target through the other redirects.
     *
     * @param array<string, array<string, mixed>> $effective
     * @return array{hops: int, loop: bool, final: string, path: string[]} hops = further redirects after this row
     */
    public static function follow(array $row, array $effective, string $home): array
    {
        $seen = [self::key((string) $row['source']) => true];
        $path = ['/' . ltrim((string) $row['source'], '/')];
        $target = (string) ($row['target_url'] ?? '');
        $hops = 0;
        while ($hops < self::MAX_HOPS) {
            $key = $target === '' ? null : self::requestKey($target, $home);
            if ($key === null) {
                break;
            }
            if (isset($seen[$key])) {
                $path[] = $target;
                return ['hops' => $hops, 'loop' => true, 'final' => $target, 'path' => $path];
            }
            if (!isset($effective[$key])) {
                break;
            }
            $seen[$key] = true;
            $path[] = $target;
            $target = (string) ($effective[$key]['target_url'] ?? '');
            $hops++;
        }
        $path[] = $target;
        return ['hops' => $hops, 'loop' => false, 'final' => $target, 'path' => $path];
    }

    /**
     * Problems that can be seen in the table alone, per row id: same_as_target, loop, chain, duplicate_source.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<int, array<string, mixed>>>
     */
    public static function problems(array $rows, string $home): array
    {
        $effective = self::effective($rows);
        $byKey = [];
        foreach ($rows as $row) {
            $byKey[self::key((string) $row['source'])][] = (int) $row['id'];
        }
        $out = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $key = self::key((string) $row['source']);
            $found = [];
            if (count($byKey[$key]) > 1) {
                $others = array_values(array_diff($byKey[$key], [$id]));
                $winner = isset($effective[$key]) ? (int) $effective[$key]['id'] : null;
                $found[] = [
                    'code' => 'duplicate_source',
                    'detail' => 'The same source is also in redirect ' . implode(', ', $others) . '. ' . ($winner === null ? 'None of them is active.' : ($winner === $id ? 'This one is used (newest active).' : 'Redirect ' . $winner . ' is used, this one never fires.')),
                    'other_ids' => $others,
                ];
            }
            if (self::isActive((string) $row['status'])) {
                $targetKey = (string) ($row['target_url'] ?? '') === '' ? null : self::requestKey((string) $row['target_url'], $home);
                if ($targetKey !== null && $targetKey === $key) {
                    $found[] = ['code' => 'same_as_target', 'detail' => 'Source and target are the same address: the browser stops with "too many redirects".'];
                } else {
                    $walk = self::follow($row, $effective, $home);
                    if ($walk['loop']) {
                        $found[] = ['code' => 'loop', 'detail' => 'Redirect loop: ' . implode(' -> ', $walk['path']) . '.', 'path' => $walk['path']];
                    } elseif ($walk['hops'] > 0) {
                        $found[] = [
                            'code' => 'chain',
                            'detail' => 'Chain of ' . ($walk['hops'] + 1) . ' redirects: ' . implode(' -> ', $walk['path']) . '. Point this redirect straight at the final target.',
                            'final_target' => $walk['final'],
                            'path' => $walk['path'],
                        ];
                    }
                }
            }
            $out[$id] = $found;
        }
        return $out;
    }

    /**
     * Checks a table as it would be after a change against the table before it. Refused: a touched row that is a
     * duplicate, points at itself, loops or chains; and any other row that would start to loop or chain.
     *
     * @param array<int, array<string, mixed>> $before
     * @param array<int, array<string, mixed>> $after
     * @param int[] $touched ids (in $after) of the new and changed rows
     * @return string[] reasons; empty when the change is fine
     */
    public static function changeErrors(array $before, array $after, array $touched, string $home): array
    {
        $old = self::problems($before, $home);
        $new = self::problems($after, $home);
        $errors = [];
        foreach ($after as $row) {
            $id = (int) $row['id'];
            $label = '"/' . ltrim((string) $row['source'], '/') . '"';
            $isTouched = in_array($id, $touched, true);
            foreach ($new[$id] as $problem) {
                $code = (string) $problem['code'];
                if ($isTouched && $code === 'duplicate_source') {
                    $errors[] = sprintf('%s: a redirect for this source already exists (id %s). Change that one (pass its id) or delete it first.', $label, implode(', ', $problem['other_ids']));
                } elseif ($isTouched && $code === 'same_as_target') {
                    $errors[] = $label . ': source and target are the same address.';
                } elseif ($code === 'loop' && ($isTouched || !self::has($old[$id] ?? [], 'loop'))) {
                    $errors[] = $label . ($isTouched ? ': this would create a redirect loop (' : ' (existing redirect ' . $id . ') would start to loop (') . implode(' -> ', $problem['path']) . ').';
                } elseif ($code === 'chain' && $isTouched) {
                    $errors[] = sprintf('%s: the target is itself redirected (%s). Use the final target instead: "%s".', $label, implode(' -> ', $problem['path']), $problem['final_target']);
                } elseif ($code === 'chain' && !self::has($old[$id] ?? [], 'chain')) {
                    $errors[] = sprintf('Existing redirect %d (%s) points at an address this change redirects, which would make a chain (%s). First point redirect %d straight at "%s" (save_redirect {"id": %d, "target": ...}), then retry; import_redirects can do both in one call.', $id, $label, implode(' -> ', $problem['path']), $id, $problem['final_target'], $id);
                }
            }
        }
        return array_values(array_unique($errors));
    }

    /** @param array<int, array<string, mixed>> $problems */
    private static function has(array $problems, string $code): bool
    {
        foreach ($problems as $problem) {
            if (($problem['code'] ?? '') === $code) {
                return true;
            }
        }
        return false;
    }

    /**
     * Hash of what the redirects do (not their hit counters), so an outdated view cannot overwrite newer rows.
     *
     * @param array<int, array<string, mixed>> $raw rows as in the table: id, url_from, url_to, status, type
     */
    public static function hash(array $raw): string
    {
        $lines = [];
        foreach ($raw as $row) {
            $lines[(int) $row['id']] = [(int) $row['id'], (string) $row['url_from'], (string) $row['url_to'], (string) $row['status'], (string) $row['type']];
        }
        ksort($lines);
        return substr(hash('sha256', (string) json_encode(array_values($lines))), 0, 16);
    }

    /**
     * What must happen to put the table back to a snapshot. Rows are raw table rows (id, url_from, url_to, status, type,
     * count). A row that still exists keeps its current hit counter; a row that comes back gets the counter it had.
     *
     * @param array<int, array<string, mixed>> $current
     * @param array<int, array<string, mixed>> $snapshot
     * @return array{delete: int[], insert: array<int, array<string, mixed>>, update: array<int, array<string, mixed>>, unchanged: int}
     */
    public static function restorePlan(array $current, array $snapshot): array
    {
        $now = [];
        foreach ($current as $row) {
            $now[(int) $row['id']] = $row;
        }
        $plan = ['delete' => [], 'insert' => [], 'update' => [], 'unchanged' => 0];
        $kept = [];
        foreach ($snapshot as $row) {
            $id = is_array($row) ? (int) ($row['id'] ?? 0) : 0;
            if ($id < 1 || isset($kept[$id])) {
                continue;
            }
            $kept[$id] = true;
            $clean = [
                'id' => $id,
                'url_from' => (string) ($row['url_from'] ?? ''),
                'url_to' => (string) ($row['url_to'] ?? ''),
                'status' => (string) ($row['status'] ?? '301'),
                'type' => (string) ($row['type'] ?? 'url'),
                'count' => (int) ($row['count'] ?? 0),
            ];
            if (!isset($now[$id])) {
                $plan['insert'][] = $clean;
                continue;
            }
            $same = true;
            foreach (['url_from', 'url_to', 'status', 'type'] as $field) {
                if ((string) ($now[$id][$field] ?? '') !== $clean[$field]) {
                    $same = false;
                }
            }
            if ($same) {
                $plan['unchanged']++;
            } else {
                unset($clean['count']);
                $plan['update'][] = $clean;
            }
        }
        foreach (array_keys($now) as $id) {
            if (!isset($kept[$id])) {
                $plan['delete'][] = (int) $id;
            }
        }
        sort($plan['delete']);
        return $plan;
    }

    /**
     * The plugin's 404 log grouped by requested path. Query strings are dropped (they can hold personal data) and user
     * agents are never returned.
     *
     * @param mixed $log the option value: list of ['timestamp' => int, 'url' => string, 'user_agent' => string]
     * @return array<int, array{path: string, count: int, last_seen: int, had_query: bool}> most requested first
     */
    public static function log404($log): array
    {
        $groups = [];
        foreach (is_array($log) ? $log : [] as $entry) {
            if (!is_array($entry) || !isset($entry['url']) || !is_string($entry['url'])) {
                continue;
            }
            $url = $entry['url'];
            $pos = strpos($url, '?');
            $path = $pos === false ? $url : substr($url, 0, $pos);
            $path = '/' . ltrim((string) preg_replace('/[\x00-\x1f\x7f]+/', '', $path), '/');
            if (strlen($path) > 300) {
                $path = substr($path, 0, 300);
            }
            $time = isset($entry['timestamp']) && is_numeric($entry['timestamp']) ? (int) $entry['timestamp'] : 0;
            if (!isset($groups[$path])) {
                $groups[$path] = ['path' => $path, 'count' => 0, 'last_seen' => 0, 'had_query' => false];
            }
            $groups[$path]['count']++;
            $groups[$path]['last_seen'] = max($groups[$path]['last_seen'], $time);
            $groups[$path]['had_query'] = $groups[$path]['had_query'] || $pos !== false;
        }
        $out = array_values($groups);
        usort($out, static function (array $a, array $b): int {
            return $b['count'] <=> $a['count'] ?: ($b['last_seen'] <=> $a['last_seen'] ?: strcmp($a['path'], $b['path']));
        });
        return $out;
    }

    /**
     * Redirect suggestions from real data only: a logged 404 path whose last segment is (nearly) the slug of a
     * published page that now lives at another address.
     *
     * @param array<int, array{path: string, count: int}> $log404 from log404()
     * @param array<int, array{id: int, slug: string, path: string}> $pages published content: slug and path relative to the site address
     * @param string[] $existingKeys source keys that already have a redirect
     * @param string[] $protectedPaths
     * @return array<int, array<string, mixed>>
     */
    public static function suggestions(array $log404, array $pages, array $existingKeys, array $protectedPaths = []): array
    {
        $bySlug = [];
        $livePaths = [];
        foreach ($pages as $page) {
            $slug = strtolower((string) $page['slug']);
            if ($slug !== '') {
                $bySlug[$slug][] = $page;
            }
            $livePaths[self::key((string) $page['path'])] = true;
        }
        $out = [];
        foreach ($log404 as $entry) {
            $key = self::key((string) $entry['path']);
            if ($key === '' || isset($livePaths[$key]) || in_array($key, $existingKeys, true) || self::protectedReason($key, $protectedPaths) !== null) {
                continue;
            }
            $segments = explode('/', $key);
            $last = (string) end($segments);
            if (preg_match('/\.(?:php|js|css|map|png|jpe?g|gif|webp|avif|svg|ico|txt|xml|json|woff2?|ttf|zip|env|sql|bak)$/', $last) === 1) {
                continue;
            }
            $match = null;
            $reason = '';
            if (isset($bySlug[$last]) && count($bySlug[$last]) === 1) {
                $match = $bySlug[$last][0];
                $reason = 'A published page has exactly this slug at another address (it was moved).';
            } elseif (strlen($last) >= 6 && strlen($last) <= 200) {
                $best = [];
                foreach ($bySlug as $slug => $list) {
                    $slug = (string) $slug;
                    if (abs(strlen($slug) - strlen($last)) > 2 || strlen($slug) > 200) {
                        continue;
                    }
                    if (levenshtein($slug, $last) <= 2) {
                        foreach ($list as $page) {
                            $best[] = $page;
                        }
                    }
                }
                if (count($best) === 1) {
                    $match = $best[0];
                    $reason = 'The requested path differs by at most two characters from the slug "' . $match['slug'] . '" of a published page (a typo or a small rename).';
                }
            }
            if ($match === null) {
                continue;
            }
            $out[] = [
                'source' => '/' . $key,
                'requests_in_log' => (int) $entry['count'],
                'target_post_id' => (int) $match['id'],
                'target_path' => '/' . ltrim((string) $match['path'], '/'),
                'confidence' => strpos($reason, 'exactly') !== false ? 'high' : 'medium',
                'reason' => $reason,
            ];
        }
        return $out;
    }
}
