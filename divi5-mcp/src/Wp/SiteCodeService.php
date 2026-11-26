<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Perf\LayoutHints;
use Divi5Mcp\Site\RingBuffer;
use Divi5Mcp\Site\SiteCodeRules;

/** list/set/remove/restore_site_code: the snippet set in one autoloaded option, a snapshot of 20 before every write. */
final class SiteCodeService
{
    const SNAPSHOTS = 'divi5_mcp_site_code_snapshots';
    const KEEP = 20;
    const SET_ARGS = ['id', 'label', 'location', 'scope', 'content', 'enabled', 'priority', 'preload_image', 'preconnect', 'viewport_zoom', 'dry_run', 'expected_hash'];

    /** @throws ToolException */
    private static function needAdmin(): void
    {
        if (!current_user_can('manage_options') || !current_user_can('unfiltered_html')) {
            throw new ToolException('Site code needs both the manage_options and the unfiltered_html capability.');
        }
    }

    /** @param array<string, mixed> $snippet */
    private static function view(array $snippet, bool $withContent = true): array
    {
        $out = [
            'id' => (string) ($snippet['id'] ?? ''),
            'label' => (string) ($snippet['label'] ?? ''),
            'type' => (string) ($snippet['type'] ?? 'html'),
            'location' => (string) ($snippet['location'] ?? 'head'),
            'scope' => $snippet['scope'] ?? 'site',
            'enabled' => !empty($snippet['enabled']),
            'priority' => (int) ($snippet['priority'] ?? 10),
            'bytes' => strlen((string) ($snippet['content'] ?? '')),
        ];
        if (isset($snippet['source'])) {
            $out['source'] = $snippet['source'];
        }
        if ($withContent) {
            $out['content'] = (string) ($snippet['content'] ?? '');
        }
        $out['updated'] = isset($snippet['updated']) ? gmdate('Y-m-d H:i', (int) $snippet['updated']) . ' UTC' : '';
        return $out;
    }

    public static function listCode(array $args): array
    {
        self::needAdmin();
        $set = SiteCode::stored();
        return [
            'snippets' => array_map([self::class, 'view'], $set),
            'active' => SiteCodeRules::activeCount($set),
            'total_bytes' => SiteCodeRules::totalBytes($set),
            'limits' => ['snippet_bytes' => SiteCodeRules::MAX_SNIPPET_BYTES, 'total_bytes' => SiteCodeRules::MAX_TOTAL_BYTES, 'snippets' => SiteCodeRules::MAX_SNIPPETS],
            'hash' => SiteCodeRules::hash($set),
            'snapshots' => self::snapshotList(),
            'divi_viewport_meta_action' => has_action('wp_head', SiteCode::DIVI_VIEWPORT_CALLBACK) !== false,
            'note' => 'Snippets print on the front end only (never wp-admin, feeds, REST or the Divi builder). Pass "hash" as expected_hash to set_site_code/remove_site_code to refuse when someone changed the set meanwhile.',
        ];
    }

    /** @throws ToolException */
    private static function checkHash(array $args, array $set): void
    {
        if (isset($args['expected_hash']) && $args['expected_hash'] !== '' && $args['expected_hash'] !== null) {
            if (!is_string($args['expected_hash']) || $args['expected_hash'] !== SiteCodeRules::hash($set)) {
                throw new ToolException('The site code changed since you read it (expected_hash does not match). Call list_site_code again and redo the change on the current set.');
            }
        }
    }

    private static function dryRun(array $args): bool
    {
        return isset($args['dry_run']) && filter_var($args['dry_run'], FILTER_VALIDATE_BOOLEAN);
    }

    public static function set(array $args): array
    {
        self::needAdmin();
        foreach (array_keys($args) as $key) {
            if (!in_array($key, self::SET_ARGS, true)) {
                throw new ToolException(sprintf('Unknown argument "%s". Allowed: %s.', (string) $key, implode(', ', self::SET_ARGS)));
            }
        }
        $set = SiteCode::stored();
        self::checkHash($args, $set);

        $kinds = [];
        foreach (['content', 'preload_image', 'preconnect', 'viewport_zoom'] as $k) {
            if (array_key_exists($k, $args) && $args[$k] !== null && $args[$k] !== false) {
                $kinds[] = $k;
            }
        }
        if (count($kinds) > 1) {
            throw new ToolException('Pass only one of content, preload_image, preconnect or viewport_zoom.');
        }
        $kind = $kinds[0] ?? null;

        $id = isset($args['id']) && is_string($args['id']) && $args['id'] !== '' ? $args['id'] : null;
        $existing = null;
        if ($id !== null) {
            try {
                SiteCodeRules::validId($id);
            } catch (\InvalidArgumentException $e) {
                throw new ToolException($e->getMessage());
            }
            foreach ($set as $s) {
                if (($s['id'] ?? null) === $id) {
                    $existing = $s;
                }
            }
        }
        if ($existing === null && $kind === null) {
            throw new ToolException($id !== null
                ? sprintf('No snippet "%s" exists; to create it pass content, preload_image {post_id}, preconnect {origin} or viewport_zoom: true. list_site_code shows the ids.', $id)
                : 'Pass content (HTML: link/meta/style/script/noscript), or a typed shortcut: preload_image {post_id}, preconnect {origin} or viewport_zoom: true. To change an existing snippet pass its id.');
        }

        $snippet = $existing ?? ['enabled' => true, 'priority' => 10, 'scope' => 'site', 'location' => 'head', 'type' => 'html'];
        $extra = [];
        if ($kind !== null) {
            $built = self::build($kind, $args[$kind]);
            $extra = $built['report'];
            $snippet = array_merge($snippet, $built['snippet']);
            if ($existing === null) {
                $snippet['location'] = $built['snippet']['location'] ?? 'head';
            }
        }
        if ($id === null) {
            $base = $built['id'] ?? SiteCodeRules::slug(isset($args['label']) && is_string($args['label']) ? $args['label'] : 'snippet');
            $id = $base;
            $taken = array_map(static function ($s) {
                return (string) ($s['id'] ?? '');
            }, $set);
            for ($n = 2; in_array($id, $taken, true); $n++) {
                $id = substr($base, 0, 60) . '-' . $n;
            }
        }
        $snippet['id'] = $id;

        if (array_key_exists('label', $args) && $args['label'] !== null) {
            if (!is_string($args['label']) || strlen(trim($args['label'])) > SiteCodeRules::MAX_LABEL) {
                throw new ToolException('"label" must be text of at most ' . SiteCodeRules::MAX_LABEL . ' characters.');
            }
            $snippet['label'] = sanitize_text_field($args['label']);
        }
        if (!isset($snippet['label']) || $snippet['label'] === '') {
            $snippet['label'] = $id;
        }
        if (array_key_exists('location', $args) && $args['location'] !== null) {
            if (!in_array($args['location'], SiteCodeRules::LOCATIONS, true)) {
                throw new ToolException('"location" must be one of: ' . implode(', ', SiteCodeRules::LOCATIONS) . '.');
            }
            $snippet['location'] = $args['location'];
        }
        if (($snippet['type'] ?? 'html') !== 'html' && $snippet['location'] !== 'head') {
            throw new ToolException('A ' . $snippet['type'] . ' snippet belongs in the head; leave "location" out or set it to "head".');
        }
        if (array_key_exists('scope', $args) && $args['scope'] !== null) {
            try {
                $snippet['scope'] = SiteCodeRules::scope($args['scope']);
            } catch (\InvalidArgumentException $e) {
                throw new ToolException($e->getMessage());
            }
        }
        if (array_key_exists('enabled', $args) && $args['enabled'] !== null) {
            $flag = filter_var($args['enabled'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($flag === null) {
                throw new ToolException('"enabled" must be true or false.');
            }
            $snippet['enabled'] = $flag;
        }
        if (array_key_exists('priority', $args) && $args['priority'] !== null) {
            if (!is_int($args['priority']) || $args['priority'] < -100 || $args['priority'] > 100) {
                throw new ToolException('"priority" must be a whole number from -100 to 100 (lower prints first; default 10).');
            }
            $snippet['priority'] = $args['priority'];
        }
        $snippet['updated'] = time();

        try {
            $result = SiteCodeRules::upsert($set, $snippet);
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
        $out = [
            'dry_run' => self::dryRun($args),
            'action' => $result['created'] ? 'created' : 'updated',
            'snippet' => self::view($snippet),
        ] + $extra;
        if ($out['dry_run']) {
            return $out + ['note' => 'Nothing was stored. Call again without dry_run to save it.'];
        }
        self::save($result['snippets'], 'set_site_code ' . $id);
        return $out + [
            'hash' => SiteCodeRules::hash($result['snippets']),
            'snapshot_index' => 0,
            'undo' => 'restore_site_code {index: 0} puts back the set as it was before this call.',
            'cache' => 'A site-wide cache purge was requested. Check the front end (view source) to see the snippet.',
        ];
    }

    /**
     * @param mixed $value
     * @return array{snippet: array<string, mixed>, report: array<string, mixed>, id: string}
     * @throws ToolException
     */
    private static function build(string $kind, $value): array
    {
        if ($kind === 'content') {
            if (!is_string($value)) {
                throw new ToolException('"content" must be HTML text.');
            }
            try {
                return ['snippet' => ['type' => 'html', 'content' => SiteCodeRules::checkContent($value)], 'report' => [], 'id' => null];
            } catch (\InvalidArgumentException $e) {
                throw new ToolException($e->getMessage());
            }
        }
        if ($kind === 'preconnect') {
            $value = $value instanceof \stdClass ? (array) $value : $value;
            if (!is_array($value) || !isset($value['origin']) || !is_string($value['origin'])) {
                throw new ToolException('"preconnect" must be an object {origin, crossorigin?}, for example {"origin": "https://fonts.gstatic.com"}.');
            }
            try {
                $origin = SiteCodeRules::origin($value['origin']);
            } catch (\InvalidArgumentException $e) {
                throw new ToolException($e->getMessage());
            }
            $cross = !array_key_exists('crossorigin', $value) || filter_var($value['crossorigin'], FILTER_VALIDATE_BOOLEAN);
            $host = (string) parse_url($origin, PHP_URL_HOST);
            return ['snippet' => ['type' => 'preconnect', 'location' => 'head', 'priority' => 2, 'content' => SiteCodeRules::preconnectTag($origin, $cross), 'source' => ['origin' => $origin]], 'report' => [], 'id' => SiteCodeRules::slug('preconnect ' . $host)];
        }
        if ($kind === 'viewport_zoom') {
            if (filter_var($value, FILTER_VALIDATE_BOOLEAN) !== true) {
                throw new ToolException('"viewport_zoom" must be true. To switch it off, set enabled: false on that snippet or remove it.');
            }
            $divi = has_action('wp_head', SiteCode::DIVI_VIEWPORT_CALLBACK) !== false;
            return [
                'snippet' => ['type' => 'viewport_zoom', 'location' => 'head', 'priority' => 0, 'content' => SiteCodeRules::VIEWPORT_META],
                'report' => ['divi_viewport_meta_action' => $divi, 'viewport_note' => $divi
                    ? "Divi's " . SiteCode::DIVI_VIEWPORT_CALLBACK . ' (maximum-scale=1.0, user-scalable=0) is removed on the front end and this zoomable meta is printed instead.'
                    : "Divi's " . SiteCode::DIVI_VIEWPORT_CALLBACK . ' wp_head action was not found (Divi not active or a child theme removed it), so nothing is replaced and no second viewport meta is printed.'],
                'id' => 'viewport-zoom',
            ];
        }
        // preload_image
        $value = $value instanceof \stdClass ? (array) $value : $value;
        if (!is_array($value) || !isset($value['post_id']) || !is_numeric($value['post_id'])) {
            throw new ToolException('"preload_image" must be an object {post_id}: the page whose first (hero) image gets a preload.');
        }
        $postId = (int) $value['post_id'];
        $loaded = PageStore::load($postId, false);
        $hints = LayoutHints::analyze($loaded['layout']->roots());
        $first = $hints['likely_above_the_fold_image'];
        $src = is_array($first) && isset($first['src']) ? (string) $first['src'] : '';
        $kindFound = is_array($first) ? (string) $first['kind'] : '';
        if ($src === '') {
            $thumb = get_the_post_thumbnail_url($postId, 'full');
            if (is_string($thumb) && $thumb !== '') {
                $src = $thumb;
                $kindFound = 'featured image';
            }
        }
        if ($src === '') {
            throw new ToolException(sprintf('Post %d has no image in its layout (no section background or image module) and no featured image, so there is nothing to preload.', $postId));
        }
        if (preg_match('#^(https?:)?//#i', $src) !== 1 && strpos($src, '/') === 0) {
            $src = home_url($src);
        }
        if (preg_match('#^https?://#i', $src) !== 1) {
            throw new ToolException('The first image of the page has no usable URL ("' . substr($src, 0, 100) . '").');
        }
        $info = self::imageInfo($src);
        $tag = SiteCodeRules::preloadImageTag($src, $info['srcset'], $info['sizes'], $info['mime']);
        return [
            'snippet' => ['type' => 'preload_image', 'location' => 'head', 'priority' => 1, 'scope' => [$postId], 'content' => $tag, 'source' => ['post_id' => $postId, 'image' => $src, 'kind' => $kindFound]],
            'report' => ['lcp_candidate' => ['src' => $src, 'kind' => $kindFound, 'attachment_id' => $info['attachment_id'], 'mime' => $info['mime'], 'srcset' => $info['srcset'] !== '', 'webp' => $info['webp']],
                'preload_note' => 'The preload is generated now from the current layout: run preload_image again after changing the hero image. Lazy loading must not apply to this image (check the cache plugin).'],
            'id' => 'preload-image-' . $postId,
        ];
    }

    /** @return array{attachment_id: int, srcset: string, sizes: string, mime: string, webp: string} */
    private static function imageInfo(string $src): array
    {
        $out = ['attachment_id' => 0, 'srcset' => '', 'sizes' => '', 'mime' => '', 'webp' => 'not found'];
        try {
            $clean = (string) preg_replace('/\?.*$/', '', $src);
            $id = (int) attachment_url_to_postid($clean);
            if ($id === 0) {
                $id = (int) attachment_url_to_postid((string) preg_replace('/-\d+x\d+(\.[a-z0-9]+)$/i', '$1', $clean));
            }
            $ext = strtolower((string) pathinfo((string) parse_url($clean, PHP_URL_PATH), PATHINFO_EXTENSION));
            $out['mime'] = $ext === 'webp' ? 'image/webp' : ($ext === 'avif' ? 'image/avif' : '');
            if ($id > 0) {
                $out['attachment_id'] = $id;
                $mime = (string) get_post_mime_type($id);
                $out['mime'] = $out['mime'] !== '' ? $out['mime'] : $mime;
                $meta = wp_get_attachment_metadata($id);
                if (is_array($meta) && !empty($meta['sizes'])) {
                    $srcset = wp_get_attachment_image_srcset($id, 'full', $meta);
                    $sizes = wp_get_attachment_image_sizes($id, 'full', $meta);
                    if (is_string($srcset) && $srcset !== '' && strpos($srcset, $clean) !== false) {
                        $out['srcset'] = $srcset;
                        $out['sizes'] = is_string($sizes) ? $sizes : '';
                    }
                }
                $file = get_attached_file($id);
                if ($out['mime'] === 'image/webp') {
                    $out['webp'] = 'the image itself is WebP';
                } elseif (is_string($file) && $file !== '' && (is_file($file . '.webp') || is_file((string) preg_replace('/\.[a-z0-9]+$/i', '.webp', $file)))) {
                    $sg = 1 === (int) get_option(CacheService::SG_OPTIONS['webp']);
                    $out['webp'] = $sg
                        ? 'a WebP copy exists and SiteGround serves it at the same URL to browsers that accept WebP; the preload keeps the original URL so it matches the image request'
                        : 'a WebP copy exists on disk but no rewrite serving it was detected; the preload uses the URL the page uses';
                }
            }
        } catch (\Throwable $e) {
            // keep the plain preload
        }
        return $out;
    }

    public static function remove(array $args): array
    {
        self::needAdmin();
        $id = isset($args['id']) && is_string($args['id']) ? $args['id'] : '';
        $set = SiteCode::stored();
        self::checkHash($args, $set);
        $keep = [];
        $found = null;
        foreach ($set as $s) {
            if (($s['id'] ?? null) === $id) {
                $found = $s;
            } else {
                $keep[] = $s;
            }
        }
        if ($found === null) {
            throw new ToolException(sprintf('No snippet "%s". list_site_code shows the ids.', $id));
        }
        if (self::dryRun($args)) {
            return ['dry_run' => true, 'would_remove' => self::view($found), 'note' => 'Nothing was changed.'];
        }
        self::save($keep, 'remove_site_code ' . $id);
        return ['dry_run' => false, 'removed' => self::view($found, false), 'hash' => SiteCodeRules::hash($keep), 'snapshot_index' => 0, 'undo' => 'restore_site_code {index: 0} brings it back.'];
    }

    public static function restore(array $args): array
    {
        self::needAdmin();
        $index = $args['index'] ?? null;
        if (!is_int($index) || $index < 0) {
            throw new ToolException('"index" must be a snapshot number (0 = newest); list_site_code lists them under "snapshots".');
        }
        $entry = RingBuffer::get(self::history(), $index);
        if ($entry === null) {
            throw new ToolException(sprintf('No site code snapshot %d; there are %d (0 = newest).', $index, count(self::history())));
        }
        $target = array_values(array_filter((array) ($entry['snippets'] ?? []), 'is_array'));
        if (self::dryRun($args)) {
            return ['dry_run' => true, 'would_restore' => array_map(static function ($s) {
                return self::view($s, false);
            }, $target), 'note' => 'Nothing was changed.'];
        }
        self::save($target, 'restore_site_code ' . $index);
        return ['dry_run' => false, 'restored_index' => $index, 'snippets' => array_map(static function ($s) {
            return self::view($s, false);
        }, $target), 'hash' => SiteCodeRules::hash($target), 'undo' => 'The set before this restore is snapshot 0 now.'];
    }

    /** @param array<int, array<string, mixed>> $snippets */
    private static function save(array $snippets, string $source): void
    {
        $user = wp_get_current_user();
        $snapshot = ['snippets' => SiteCode::stored(), 'time' => time(), 'user_login' => (string) $user->user_login, 'source' => $source];
        update_option(self::SNAPSHOTS, RingBuffer::push(self::history(), $snapshot, self::KEEP), false);
        update_option(SiteCode::OPTION, array_values($snippets), true);
        CacheService::markSiteWide();
    }

    /** @return array<int, array<string, mixed>> */
    private static function history(): array
    {
        $stored = get_option(self::SNAPSHOTS, []);
        return is_array($stored) ? array_values($stored) : [];
    }

    public static function snapshotList(): array
    {
        $out = [];
        foreach (self::history() as $i => $entry) {
            $out[] = [
                'index' => $i,
                'time' => gmdate('Y-m-d H:i', (int) ($entry['time'] ?? 0)) . ' UTC',
                'user_login' => (string) ($entry['user_login'] ?? ''),
                'source' => (string) ($entry['source'] ?? ''),
                'snippets' => count((array) ($entry['snippets'] ?? [])),
            ];
        }
        return $out;
    }

    /** For site_info. */
    public static function activeCount(): int
    {
        try {
            return SiteCodeRules::activeCount(SiteCode::stored());
        } catch (\Throwable $e) {
            return 0;
        }
    }
}
