<?php
namespace Divi5Mcp\Wp\Elho;

use Divi5Mcp\Elho\PageRules;
use Divi5Mcp\Elho\PreloadRules;
use Divi5Mcp\Elho\SeoOwnership;
use Divi5Mcp\Elho\SiteRules;
use Divi5Mcp\Mcp\StrictFlag;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Site\RingBuffer;
use Divi5Mcp\Site\SiteCodeRules;
use Divi5Mcp\Wp\CacheService;
use Divi5Mcp\Wp\Seo\SeoPlugins;
use Divi5Mcp\Wp\SiteCode;
use Divi5Mcp\Wp\Tracking\Support;

/**
 * get_elho_page_settings, set_elho_page_settings, restore_elho_page_settings and the page part of set_elho_code and
 * restore_elho_code. Every value is written through the plugin's own save code (persist_visual_builder_field) and
 * read back; the list of image rules and the removal of an image setting are stored the way the plugin's page editor
 * box stores them. A snapshot of the page's settings is kept on the page before every write.
 */
final class ElhoPages
{
    const SNAPSHOTS = '_divi5_mcp_elho_snapshots';
    const READ_TOOL = 'get_elho_page_settings';

    // ------------------------------------------------------------------------------------------------------ helpers

    /** @throws ToolException */
    public static function page(array $args): \WP_Post
    {
        $id = isset($args['post_id']) && is_int($args['post_id']) ? $args['post_id'] : 0;
        if ($id <= 0) {
            throw new ToolException('"post_id" is required: the ID of a page. Use list_content to find it.');
        }
        $post = get_post($id);
        if (!$post) {
            throw new ToolException(sprintf('Post %d does not exist.', $id));
        }
        if ((string) $post->post_type !== 'page') {
            throw new ToolException(sprintf('Post %d is of type "%s". The plugin keeps these settings for pages only (its box is on the page editor and in Divi\'s Page Settings of a page).', $id, (string) $post->post_type));
        }
        if (!current_user_can('edit_post', $id)) {
            throw new ToolException(sprintf('You may not edit page %d.', $id));
        }
        return $post;
    }

    /**
     * Facts of the attachments a state refers to.
     *
     * @param int[] $ids
     * @return array<int, array{image: bool, url: string, mime: string, srcset: string, sizes: string, title: string}>
     */
    public static function attachments(array $ids): array
    {
        $out = [];
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            if ($id <= 0) {
                continue;
            }
            $image = (bool) wp_attachment_is_image($id);
            $out[$id] = [
                'image' => $image,
                'url' => $image ? (string) wp_get_attachment_image_url($id, 'full') : '',
                'mime' => $image ? (string) get_post_mime_type($id) : '',
                'srcset' => $image ? (string) wp_get_attachment_image_srcset($id, 'full') : '',
                'sizes' => $image ? (string) wp_get_attachment_image_sizes($id, 'full') : '',
                'title' => $image ? (string) get_the_title($id) : '',
            ];
        }
        return $out;
    }

    /** @return array<int, string[]> attachment id => settings, for ids that are not an image in the media library */
    public static function missingAttachments(array $state): array
    {
        $used = PageRules::attachments($state);
        $facts = self::attachments(array_keys($used));
        $out = [];
        foreach ($used as $id => $settings) {
            if (empty($facts[$id]['image'])) {
                $out[(int) $id] = $settings;
            }
        }
        return $out;
    }

    /** @return array<string, mixed> SeoOwnership::tags() plus what is known about the provider detection */
    public static function ownership(int $postId, array $state, array $site): array
    {
        $provider = Plugin::provider();
        $ids = array_filter([(int) $state['og_image'], (int) ($site['og_image'] ?? 0)]);
        $valid = [];
        foreach (self::attachments($ids) as $id => $facts) {
            $valid[$id] = $facts['image'];
        }
        $out = SeoOwnership::tags([
            'page' => $state,
            'defaults' => $site,
            'provider' => $provider,
            'valid_images' => $valid,
            'has_featured_image' => (bool) has_post_thumbnail($postId),
            'search_engines_discouraged' => !get_option('blog_public', 1),
        ]);
        if ($provider['uncertain'] !== []) {
            $out['detection_note'] = implode(' and ', $provider['uncertain']) . ' is active: the plugin counts it as an SEO plugin only on requests where WordPress has its plugin functions loaded. This answer assumes a front-end request without them (no SEO plugin found); on another request the plugin may leave its SEO tags out. An explicit seo_override or provider_mode ("always" or "never") removes the doubt.';
        } elseif ($provider['plugin_says_now'] !== null && $provider['plugin_says_now'] !== $provider['active']) {
            $out['detection_note'] = 'The plugin\'s own check on this request says an SEO plugin is ' . ($provider['plugin_says_now'] ? 'active' : 'not active') . ', which differs from what is expected on the front end. Check the page source.';
        }
        return $out;
    }

    /** The site code snippets of this server that print on a page. @return array<int, array{id: string, location: string}> */
    public static function siteCodeFor(int $postId): array
    {
        $out = [];
        try {
            foreach (SiteCode::stored() as $snippet) {
                if (SiteCodeRules::appliesTo($snippet, $postId)) {
                    $out[] = ['id' => (string) ($snippet['id'] ?? ''), 'location' => (string) ($snippet['location'] ?? 'head')];
                }
            }
        } catch (\Throwable $e) {
            return [];
        }
        return $out;
    }

    /** @return array<int, array> newest first */
    private static function history(int $postId): array
    {
        $stored = get_post_meta($postId, self::SNAPSHOTS, true);
        return is_array($stored) ? array_values($stored) : [];
    }

    private static function pushSnapshot(int $postId, array $state, string $source): void
    {
        $user = wp_get_current_user();
        $entry = ['state' => $state, 'time' => time(), 'user_login' => (string) $user->user_login, 'source' => $source];
        update_post_meta($postId, self::SNAPSHOTS, wp_slash(RingBuffer::push(self::history($postId), $entry)));
    }

    /** @return array<int, array{index: int, time: string, user_login: string, source: string}> */
    private static function snapshotList(int $postId): array
    {
        $out = [];
        foreach (self::history($postId) as $i => $entry) {
            $out[] = [
                'index' => $i,
                'time' => gmdate('Y-m-d H:i', (int) ($entry['time'] ?? 0)) . ' UTC',
                'user_login' => (string) ($entry['user_login'] ?? ''),
                'source' => (string) ($entry['source'] ?? ''),
            ];
        }
        return $out;
    }

    /** @return array<string, mixed> snapshot state @throws ToolException */
    private static function snapshot(int $postId, $index): array
    {
        if (!is_int($index) || $index < 0) {
            throw new ToolException('"index" must be a snapshot number (0 = newest); ' . self::READ_TOOL . ' lists them under "snapshots".');
        }
        $entry = RingBuffer::get(self::history($postId), $index);
        if ($entry === null || !is_array($entry['state'] ?? null)) {
            throw new ToolException(sprintf('No snapshot %d for this page; there are %d (0 = newest). %s lists them.', $index, count(self::history($postId)), self::READ_TOOL));
        }
        return $entry['state'] + PageRules::DEFAULTS;
    }

    /**
     * What the plugin prints for the image rules of a state.
     *
     * @return array<string, mixed>
     */
    public static function prints(array $state): array
    {
        $facts = self::attachments(array_keys(PageRules::attachments($state)));
        $plan = PreloadRules::plan($state['image_rules'], (int) $state['mobile_image_id'], $facts);
        $tags = [];
        foreach ($plan['links'] as $link) {
            $tags[] = PreloadRules::tag($link, 'esc_url', 'esc_attr');
        }
        return [
            'preload_links' => $tags,
            'not_printed' => $plan['not_printed'],
            'image_attributes' => $plan['image_attributes'],
        ];
    }

    // --------------------------------------------------------------------------------------------------------- read

    public static function read(array $args): array
    {
        if (Plugin::version() === null) {
            return Plugin::inactive();
        }
        StrictFlag::onlyArgs($args, ['post_id']);
        $post = self::page($args);
        $id = (int) $post->ID;
        $state = Plugin::pageState($id);
        $site = Plugin::siteState();
        $front = get_option('show_on_front') === 'page' && (int) get_option('page_on_front') === $id;
        $published = (string) $post->post_status === 'publish';
        $facts = self::attachments(array_keys(PageRules::attachments($state)));
        $describe = static function (int $attachment) use ($facts): array {
            return ['attachment_id' => $attachment, 'is_image' => !empty($facts[$attachment]['image']), 'title' => $facts[$attachment]['title'] ?? '', 'url' => $facts[$attachment]['url'] ?? ''];
        };
        $rules = [];
        foreach ($state['image_rules'] as $rule) {
            $rules[] = $rule + ['image' => $describe((int) $rule['attachment_id'])];
        }
        $prints = self::prints($state);
        $style = (string) $state['design_style'];
        $classes = [];
        if ($style !== 'none') {
            $classes = ['elho-page-design-style--' . $style, 'elho-design-style--' . $style];
        }
        if ($state['design_override']) {
            $classes[] = 'elho-page-design-style--override';
        }
        $snippets = self::siteCodeFor($id);
        $code = [];
        $hasCode = false;
        foreach (PageRules::CODE_ARGS as $argument => $key) {
            $code[$argument] = ['bytes' => strlen((string) $state[$key]), 'content' => (string) $state[$key]];
            $hasCode = $hasCode || (string) $state[$key] !== '';
        }
        $seo = [];
        foreach (PageRules::SEO_KEYS as $key) {
            $seo[$key] = $state[$key];
        }
        $notes = [];
        if (strlen((string) $state['meta_description']) > PageRules::DESCRIPTION_LENGTH) {
            $notes[] = 'meta_description is longer than ' . PageRules::DESCRIPTION_LENGTH . ' characters; search engines cut it.';
        }
        if ($front && ($prints['preload_links'] !== [])) {
            $notes[] = 'This is the front page and it has an Elho preload: the plugin removes every other high-priority image preload from the head (also one set with set_site_code preload_image) and gives content images without a rule loading="lazy".';
        } elseif ($front) {
            $notes[] = 'This is the front page: the plugin gives content images without a rule loading="lazy".';
        }
        return [
            'active' => true,
            'version' => Plugin::version(),
            'page' => ['id' => $id, 'title' => (string) $post->post_title, 'status' => (string) $post->post_status, 'url' => $published ? (string) get_permalink($id) : null, 'is_front_page' => $front],
            'seo' => [
                'values' => $seo,
                'og_image' => (int) $state['og_image'] > 0 ? $describe((int) $state['og_image']) : null,
                'who_prints' => self::ownership($id, $state, $site),
                'note' => 'An empty value falls back to the site default (get_elho_settings). The SEO fields of the SEO plugin are separate: get_seo and set_seo.',
            ],
            'design' => ['design_style' => $style, 'design_override' => $state['design_override'], 'body_classes' => $classes],
            'images' => [
                'image_rules' => $rules,
                'mobile_image_id' => (int) $state['mobile_image_id'],
                'mobile_image' => (int) $state['mobile_image_id'] > 0 ? $describe((int) $state['mobile_image_id']) : null,
                'prints' => $prints,
            ],
            'code' => $code + [
                'head_printed' => (string) $state['head_code'] !== '' ? 'the head code of this page' : ((string) $site['head_code'] !== '' ? 'the site-wide head code of the plugin (the page has none of its own)' : 'nothing'),
                'site_code_snippets_on_this_page' => $snippets,
                'warning' => $hasCode && $snippets !== [] ? 'Both this page\'s Elho code fields and site code snippets of this server (list_site_code) print code on this page. Keep each script in one place so it does not load twice.' : null,
                'change_with' => 'set_elho_code (group site_code; the same rules as set_site_code).',
            ],
            'settings' => PageRules::HELP,
            'notes' => $notes,
            'state_hash' => PageRules::hash($state),
            'snapshots' => self::snapshotList($id),
            'next_step' => 'set_elho_page_settings {post_id, changes: {setting: value}, dry_run: true} shows what would change and who prints each tag afterwards.',
        ];
    }

    // -------------------------------------------------------------------------------------------------------- write

    /**
     * Stores the changed settings and reads them back; a setting the plugin stored differently is put back.
     *
     * @param array<string, array{from: mixed, to: mixed}> $diff
     * @return array{stored: array<string, array<string, mixed>>, failed: array<string, string>, state: array<string, mixed>}
     */
    private static function apply(int $postId, array $diff): array
    {
        $write = static function (string $key, $value) use ($postId): void {
            $field = PageRules::FIELDS[$key];
            if ($key === 'image_rules') {
                // The plugin's page editor box stores the whole list in one meta value and removes it when empty.
                $rules = PageRules::rulesForStorage($value);
                if ($rules === []) {
                    delete_post_meta($postId, $field[0]);
                } else {
                    update_post_meta($postId, $field[0], $rules);
                }
                return;
            }
            if (in_array($key, PageRules::IMAGE_KEYS, true) && (int) $value === 0) {
                // The page editor box removes the meta value for "no image"; Divi's Page Settings path would store "0".
                delete_post_meta($postId, $field[0]);
                return;
            }
            Plugin::persist($postId, $field[1], PageRules::persistValue($key, $value));
        };
        foreach ($diff as $key => $change) {
            $write($key, $change['to']);
        }
        $now = Plugin::pageState($postId);
        $stored = [];
        $failed = [];
        foreach ($diff as $key => $change) {
            $ok = $now[$key] === $change['to'];
            $stored[$key] = ['asked' => $change['to'], 'stored' => $now[$key], 'verified' => $ok];
            if (!$ok) {
                $write($key, $change['from']);
                $failed[$key] = $key === 'design_style'
                    ? 'The plugin does not know this design style; the previous value was put back. Its builder panel (Page Settings > Elho) lists the profiles.'
                    : 'The plugin\'s own check stored another value than asked; the previous value was put back.';
            }
        }
        if ($failed !== []) {
            $now = Plugin::pageState($postId);
        }
        return ['stored' => $stored, 'failed' => $failed, 'state' => $now];
    }

    /**
     * The common write path of the page tools.
     *
     * @param array<string, mixed> $changes typed
     */
    private static function write(\WP_Post $post, array $changes, bool $dryRun, $expectedHash, string $source, array $extra = []): array
    {
        $id = (int) $post->ID;
        $before = Plugin::pageState($id);
        $site = Plugin::siteState();
        $diff = PageRules::diff($before, $changes);
        $after = array_merge($before, $changes);
        $missing = [];
        foreach (self::missingAttachments(array_intersect_key($after, $diff) + ['image_rules' => []]) as $attachment => $settings) {
            $missing[] = sprintf('attachment %d (%s)', $attachment, implode(', ', $settings));
        }
        if ($missing !== []) {
            throw new ToolException('Nothing was changed: ' . implode(' and ', $missing) . ' is not an image in the media library; the plugin would drop it without a word. Use list_media to find the ID of the image.');
        }
        $ownership = self::ownership($id, $after, $site);
        $warnings = array_merge(SeoOwnership::writeWarnings(array_keys(array_intersect_key($diff, array_flip(PageRules::SEO_KEYS))), $ownership), isset($diff['seo_override']) ? $ownership['warnings'] : []);
        if (isset($diff['meta_description']) && strlen((string) $diff['meta_description']['to']) > PageRules::DESCRIPTION_LENGTH) {
            $warnings[] = 'meta_description is longer than ' . PageRules::DESCRIPTION_LENGTH . ' characters; search engines cut it.';
        }
        $snippets = self::siteCodeFor($id);
        foreach (PageRules::CODE_ARGS as $argument => $key) {
            if (isset($diff[$key]) && (string) $diff[$key]['to'] !== '' && $snippets !== []) {
                $warnings[] = 'Site code snippets of this server already print on this page (' . implode(', ', array_column($snippets, 'id')) . '): make sure the same script is not in both places.';
                break;
            }
        }
        $hash = PageRules::hash($before);
        $report = [
            'dry_run' => $dryRun,
            'post_id' => $id,
            'will_change' => Support::map($diff),
            'already_set' => array_values(array_diff(array_keys($changes), array_keys($diff))),
            'warnings' => array_values(array_unique($warnings)),
        ] + $extra;
        if (isset($diff['image_rules']) || isset($diff['mobile_image_id'])) {
            $report['will_print'] = self::prints($after);
        }
        if (array_intersect_key($diff, array_flip(PageRules::SEO_KEYS)) !== []) {
            $report['who_prints_after'] = $ownership;
        }
        if ($dryRun) {
            return $report + ['state_hash' => $hash, 'next_step' => 'Nothing was changed. Show this to the user; call again without dry_run and with expected_state_hash to apply.'];
        }
        Support::assertHash($expectedHash, $hash, self::READ_TOOL);
        if ($diff === []) {
            return $report + ['note' => 'Nothing to do: everything is already set like that.', 'state_hash' => $hash];
        }
        self::pushSnapshot($id, $before, $source);
        try {
            $result = self::apply($id, $diff);
        } catch (ToolException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new ToolException(SiteRules::NAME . ' raised ' . get_class($e) . ' while saving. Read the page settings again (' . self::READ_TOOL . ') to see what is stored; snapshot 0 holds the previous values.');
        }
        self::purge($post);
        return $report + [
            'stored' => $result['stored'],
            'verified' => $result['failed'] === [],
            'failed' => Support::map($result['failed']),
            'snapshot_index' => 0,
            'undo' => 'restore_elho_page_settings {"post_id": ' . $id . ', "index": 0, "expected_state_hash": ...} puts the settings back' . (array_intersect_key($diff, array_flip(PageRules::CODE_KEYS)) !== [] ? '; the code fields are put back with restore_elho_code.' : '.'),
            'check_now' => 'Look at the page source (get_preview_link) to see the tags; a page cache may still serve the old head for a moment.',
            'state_hash' => PageRules::hash($result['state']),
        ];
    }

    private static function purge(\WP_Post $post): void
    {
        try {
            if ((string) $post->post_status === 'publish') {
                CacheService::purgePost((int) $post->ID, (string) get_permalink($post->ID));
            }
        } catch (\Throwable $e) {
            // the settings are stored; a cache that cannot be purged expires by itself
        }
    }

    public static function set(array $args): array
    {
        Plugin::requireActive();
        StrictFlag::onlyArgs($args, ['post_id', 'changes', 'dry_run', 'expected_state_hash']);
        $post = self::page($args);
        $changes = PageRules::changes($args['changes'] ?? null, PageRules::settableKeys());
        return self::write($post, $changes, StrictFlag::arg($args, 'dry_run'), $args['expected_state_hash'] ?? null, 'set_elho_page_settings');
    }

    public static function restore(array $args): array
    {
        Plugin::requireActive();
        StrictFlag::onlyArgs($args, ['post_id', 'index', 'dry_run', 'expected_state_hash']);
        $post = self::page($args);
        $id = (int) $post->ID;
        $snapshot = self::snapshot($id, $args['index'] ?? null);
        $state = Plugin::pageState($id);
        $candidate = [];
        $skipped = [];
        foreach (PageRules::settableKeys() as $key) {
            if ($snapshot[$key] !== $state[$key]) {
                $candidate[$key] = $snapshot[$key];
            }
        }
        foreach (PageRules::CODE_ARGS as $argument => $key) {
            if ($snapshot[$key] !== $state[$key]) {
                $skipped[] = $argument . ' code (it differs from the snapshot; put it back with restore_elho_code, group site_code)';
            }
        }
        $extra = ['restoring_index' => (int) $args['index'], 'not_restored' => $skipped];
        $dryRun = StrictFlag::arg($args, 'dry_run');
        if ($candidate === []) {
            return ['dry_run' => $dryRun, 'post_id' => $id, 'will_change' => new \stdClass()] + $extra + ['note' => 'Nothing to do: the settings already equal this snapshot.', 'state_hash' => PageRules::hash($state)];
        }
        try {
            $changes = PageRules::changes($candidate, PageRules::settableKeys());
        } catch (ToolException $e) {
            throw new ToolException('This snapshot cannot be put back as it is: ' . $e->getMessage());
        }
        return self::write($post, $changes, $dryRun, $args['expected_state_hash'] ?? null, 'restore_elho_page_settings ' . (int) $args['index'], $extra);
    }

    // --------------------------------------------------------------------------------------------------------- code

    /**
     * The code arguments of a call, checked with the rules of set_site_code.
     *
     * @param string[] $allowed argument names
     * @return array<string, string> setting => content
     * @throws ToolException
     */
    public static function codeChanges(array $args, array $allowed): array
    {
        $out = [];
        foreach ($allowed as $argument) {
            if (!array_key_exists($argument, $args) || $args[$argument] === null) {
                continue;
            }
            $value = PageRules::value(PageRules::CODE_ARGS[$argument], $args[$argument]);
            if (trim($value) !== '') {
                try {
                    $value = SiteCodeRules::checkContent($value);
                } catch (\InvalidArgumentException $e) {
                    throw new ToolException(str_replace('"content"', '"' . $argument . '"', $e->getMessage()));
                }
            } else {
                $value = '';
            }
            $out[PageRules::CODE_ARGS[$argument]] = $value;
        }
        if ($out === []) {
            throw new ToolException('Pass at least one of: ' . implode(', ', $allowed) . ' (HTML of link, meta, style, script and noscript tags; "" removes the code).');
        }
        return $out;
    }

    /** set_elho_code with post_id. */
    public static function setCode(array $args): array
    {
        $post = self::page($args);
        $changes = self::codeChanges($args, array_keys(PageRules::CODE_ARGS));
        return self::write($post, $changes, StrictFlag::arg($args, 'dry_run'), $args['expected_state_hash'] ?? null, 'set_elho_code', ['prints_on' => 'this page only; the head code of a page replaces the plugin\'s site-wide head code on that page']);
    }

    /** restore_elho_code with post_id. */
    public static function restoreCode(array $args): array
    {
        $post = self::page($args);
        $id = (int) $post->ID;
        $snapshot = self::snapshot($id, $args['index'] ?? null);
        $state = Plugin::pageState($id);
        $candidate = [];
        foreach (PageRules::CODE_KEYS as $key) {
            if ($snapshot[$key] !== $state[$key]) {
                $candidate[$key] = (string) $snapshot[$key];
            }
        }
        $dryRun = StrictFlag::arg($args, 'dry_run');
        $extra = ['restoring_index' => (int) $args['index']];
        if ($candidate === []) {
            return ['dry_run' => $dryRun, 'post_id' => $id, 'will_change' => new \stdClass()] + $extra + ['note' => 'Nothing to do: the code fields already equal this snapshot.', 'state_hash' => PageRules::hash($state)];
        }
        // Code from a snapshot goes through the same check as new code.
        foreach ($candidate as $key => $value) {
            if ($value !== '') {
                try {
                    SiteCodeRules::checkContent($value);
                } catch (\InvalidArgumentException $e) {
                    throw new ToolException('This snapshot cannot be put back: its ' . $key . ' is not accepted by the site code rules (' . $e->getMessage() . ').');
                }
            }
        }
        return self::write($post, $candidate, $dryRun, $args['expected_state_hash'] ?? null, 'restore_elho_code ' . (int) $args['index'], $extra);
    }

    // ---------------------------------------------------------------------------------------------------- audit_seo

    /**
     * The part of audit_seo about this plugin: who prints the SEO tags of the page, and the fields where the plugin
     * and the SEO plugin both hold a value and the values differ. Null when the plugin is not active or holds no SEO
     * value for the page. Never throws.
     *
     * @return array<string, mixed>|null
     */
    public static function seoAudit(\WP_Post $post): ?array
    {
        try {
            if (Plugin::version() === null || (string) $post->post_type !== 'page') {
                return null;
            }
            $id = (int) $post->ID;
            $state = Plugin::pageState($id);
            $site = Plugin::siteState();
            $effective = [];
            $any = (string) $state['seo_override'] !== 'auto' || (string) $state['robots'] !== 'default' || (int) $state['og_image'] > 0 || (int) $site['og_image'] > 0;
            foreach (['meta_description', 'canonical', 'og_title', 'og_description'] as $key) {
                $effective[$key] = (string) $state[$key] !== '' ? (string) $state[$key] : (string) $site[$key];
                $any = $any || $effective[$key] !== '';
            }
            if (!$any) {
                return null;
            }
            $ownership = self::ownership($id, $state, $site);
            $who = [];
            foreach ($ownership['tags'] as $key => $tag) {
                $who[$key] = $tag['printed_by'];
            }
            $differences = [];
            $backend = SeoPlugins::backend();
            if ($backend !== null) {
                $fields = $backend->load($post)['fields'];
                $differences = SeoOwnership::differences($effective, [
                    'meta_description' => (string) ($fields['description'] ?? ''),
                    'canonical' => (string) ($fields['canonical_url'] ?? ''),
                    'og_title' => (string) ($fields['og_title'] ?? ''),
                    'og_description' => (string) ($fields['og_description'] ?? ''),
                ]);
            }
            return [
                'plugin' => SiteRules::NAME,
                'note' => 'This page also has SEO values in ' . SiteRules::NAME . '. who_prints says per tag which system prints it on the front end.',
                'mode' => $ownership['mode'],
                'elho_prints_seo_tags' => $ownership['elho_prints_seo_tags'],
                'who_prints' => $who,
                'different_values' => $differences,
                'warnings' => $ownership['warnings'],
                'fix' => $differences !== [] || $ownership['warnings'] !== []
                    ? 'Keep each value in one place. get_elho_page_settings {post_id} explains every tag; clear an Elho field with set_elho_page_settings, or write the value in the SEO plugin with set_seo.'
                    : 'Nothing to do.',
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }
}
