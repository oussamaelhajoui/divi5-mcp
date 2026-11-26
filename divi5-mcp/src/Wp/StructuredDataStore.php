<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Layout\Layout;
use Divi5Mcp\Layout\TextExtractor;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Seo\PageType;
use Divi5Mcp\Seo\Snapshots;
use Divi5Mcp\Seo\StructuredData;

/**
 * Per-page structured data, stored in post meta (one entry per type; FAQ "from_page" entries are rebuilt from the
 * page's accordions at output time, so the schema always matches the visible questions). History of 10 in post meta.
 * Output: StructuredDataOutput. Survives restore_version (the meta is not part of a revision).
 */
final class StructuredDataStore
{
    const META = '_divi5_mcp_structured_data';
    const HISTORY = '_divi5_mcp_structured_data_history';
    const MAX_CUSTOM = 5;

    /** @return array{post: \WP_Post, layout: Layout} */
    private static function load(int $postId): array
    {
        $loaded = PageStore::load($postId, false);
        if (!in_array((string) $loaded['post']->post_type, ['page', 'post'], true)) {
            throw new ToolException(sprintf('Post %d is of type "%s". Structured data applies to pages and posts only.', $postId, (string) $loaded['post']->post_type));
        }
        return $loaded;
    }

    /** @return array<int, array<string, mixed>> */
    public static function entries(int $postId): array
    {
        $raw = get_post_meta($postId, self::META, true);
        $list = is_array($raw) && isset($raw['entries']) && is_array($raw['entries']) ? $raw['entries'] : [];
        return array_values(array_filter($list, static function ($e) {
            return is_array($e) && isset($e['type']) && (isset($e['node']) || !empty($e['from_page']));
        }));
    }

    /** @return array<string, string> */
    public static function context(\WP_Post $post): array
    {
        $link = get_permalink($post);
        $author = get_userdata((int) $post->post_author);
        return [
            'page_url' => is_string($link) ? $link : '',
            'page_title' => (string) get_the_title($post),
            'provider_id' => LocalBusinessStore::isConfigured() ? rtrim(home_url('/'), '/') . '/#localbusiness' : '',
            'date_published' => (string) get_post_time('c', true, $post),
            'date_modified' => (string) get_post_modified_time('c', true, $post),
            'author' => $author ? (string) $author->display_name : '',
        ];
    }

    /**
     * The nodes of a page as they are output now (from_page FAQ rebuilt from the current content).
     *
     * @param array<int, array<string, mixed>> $entries
     * @return array<int, array<string, mixed>>
     */
    public static function nodes(\WP_Post $post, array $entries, ?Layout $layout = null): array
    {
        $out = [];
        foreach ($entries as $e) {
            if (!empty($e['from_page'])) {
                try {
                    $layout = $layout ?? Layout::fromContent((string) $post->post_content);
                    $qa = StructuredData::faqFromLayout($layout->roots());
                    if (count($qa) > 0) {
                        $out[] = StructuredData::build('faq', ['questions' => $qa], self::context($post));
                    }
                } catch (\Throwable $ex) {
                    continue;
                }
                continue;
            }
            if (isset($e['node']) && is_array($e['node'])) {
                $node = $e['node'];
                if (isset($node['@graph'])) {
                    foreach ($node['@graph'] as $n) {
                        if (is_array($n)) {
                            $out[] = $n;
                        }
                    }
                } else {
                    $out[] = $node;
                }
            }
        }
        // Whoever prints the nodes (this plugin or the SEO plugin's graph encoder), no string can carry markup.
        return array_map([StructuredData::class, 'safeTree'], $out);
    }

    public static function get(array $args): array
    {
        $loaded = self::load(self::postId($args));
        $post = $loaded['post'];
        $entries = self::entries((int) $post->ID);
        $nodes = self::nodes($post, $entries, $loaded['layout']);
        $faq = StructuredData::faqFromLayout($loaded['layout']->roots());
        return [
            'post_id' => (int) $post->ID,
            'entries' => array_map(static function ($e) {
                return ['type' => $e['type'], 'schema_type' => $e['schema_type'] ?? '', 'from_page' => !empty($e['from_page']), 'updated' => $e['updated'] ?? ''];
            }, $entries),
            'output' => $nodes,
            'faq_items_on_page' => count($faq),
            'output_note' => function_exists('aioseo')
                ? 'All in One SEO is active: the nodes are added to its schema graph, types it already prints for this page are left out, and provider/publisher point at its organization node.'
                : ((defined('WPSEO_VERSION') || class_exists('RankMath', false) || defined('SEOPRESS_VERSION'))
                    ? 'Printed once in the head as <script type="application/ld+json">. Another SEO plugin (Yoast, Rank Math or SEOPress) is active and prints its own schema: this plugin cannot see it, so do not add a type it already prints (check the page source).'
                    : 'Printed once in the head as <script type="application/ld+json">.'),
            'checks' => StructuredData::audit($entries, count($faq), PageType::resolve(null, (string) $post->post_type, (string) $post->post_name, (string) $post->post_title), LocalBusinessStore::isConfigured()),
            'history' => Snapshots::summary(self::history((int) $post->ID)),
        ];
    }

    /**
     * @return array{entry: array<string, mixed>, node: array<string, mixed>|null, notes: string[]}
     */
    private static function entryFrom(array $args, \WP_Post $post, Layout $layout): array
    {
        $type = isset($args['type']) && is_string($args['type']) ? $args['type'] : '';
        if (!in_array($type, StructuredData::TYPES, true)) {
            throw new ToolException('"type" must be one of: ' . implode(', ', StructuredData::TYPES) . '. BreadcrumbList is left to the SEO plugin.');
        }
        $notes = [];
        $fromPage = array_key_exists('from_page', $args) && $args['from_page'] === true;
        if ($fromPage && $type !== 'faq') {
            throw new ToolException('from_page works for type "faq" only (questions from the accordion and toggle modules).');
        }
        if (array_key_exists('from_page', $args) && !is_bool($args['from_page'])) {
            throw new ToolException('"from_page" must be true or false.');
        }
        $ctx = self::context($post);
        if ($fromPage) {
            $qa = StructuredData::faqFromLayout($layout->roots());
            if (count($qa) === 0) {
                throw new ToolException('The page has no accordion or toggle module with a title and content, so there are no questions to take. Add an accordion (get_module_starter divi/accordion) or pass questions.');
            }
            $node = StructuredData::build('faq', ['questions' => $qa], $ctx);
            $notes[] = sprintf('%d questions from the page; the schema follows the accordion automatically when the page changes.', count($qa));
            return ['entry' => ['type' => 'faq', 'schema_type' => 'FAQPage', 'from_page' => true], 'node' => $node, 'notes' => $notes];
        }
        try {
            $node = StructuredData::build($type, $args, $ctx);
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
        if ($type === 'faq') {
            $pageText = implode(' ', TextExtractor::texts($layout->roots()));
            $missing = [];
            foreach ($node['mainEntity'] as $q) {
                if (!StructuredData::onPage($q['name'], $pageText) || !StructuredData::onPage($q['acceptedAnswer']['text'], $pageText)) {
                    $missing[] = mb_substr($q['name'], 0, 80, 'UTF-8');
                }
            }
            if (count($missing) > 0) {
                throw new ToolException('Google requires FAQ structured data to match visible content. These questions or their answers are not on the page: "' . implode('", "', $missing) . '". Put them on the page (an accordion) and use from_page: true.');
            }
        }
        $problems = StructuredData::problems($node);
        if (count($problems) > 0) {
            throw new ToolException('Invalid structured data: ' . implode('; ', $problems) . '.');
        }
        $schemaType = StructuredData::typeOf($node);
        $key = $type === 'custom' ? 'custom:' . $schemaType : $type;
        return ['entry' => ['type' => $type, 'key' => $key, 'schema_type' => $schemaType, 'node' => $node], 'node' => $node, 'notes' => $notes];
    }

    public static function validate(array $args): array
    {
        $loaded = self::load(self::postId($args));
        try {
            $r = self::entryFrom($args, $loaded['post'], $loaded['layout']);
        } catch (ToolException $e) {
            return ['valid' => false, 'problems' => [$e->getMessage()]];
        }
        return ['valid' => true, 'problems' => [], 'node' => $r['node'], 'json_bytes' => strlen(StructuredData::encode($r['node'])), 'notes' => $r['notes']];
    }

    public static function set(array $args): array
    {
        $loaded = self::load(self::postId($args));
        $post = $loaded['post'];
        $r = self::entryFrom($args, $post, $loaded['layout']);
        $entries = self::entries((int) $post->ID);
        $key = isset($r['entry']['key']) ? $r['entry']['key'] : $r['entry']['type'];
        $kept = [];
        $customs = 0;
        $replaced = false;
        foreach ($entries as $e) {
            $k = isset($e['key']) ? $e['key'] : $e['type'];
            if ($k === $key) {
                $replaced = true;
                continue;
            }
            if ($e['type'] === 'custom') {
                $customs++;
            }
            $kept[] = $e;
        }
        if ($r['entry']['type'] === 'custom' && $customs >= self::MAX_CUSTOM) {
            throw new ToolException(sprintf('At most %d custom structured data objects per page; remove one first.', self::MAX_CUSTOM));
        }
        $entry = $r['entry'] + ['updated' => gmdate('Y-m-d\TH:i:s\Z')];
        if (isset($args['dry_run']) && $args['dry_run'] === true) {
            return ['dry_run' => true, 'would' => $replaced ? 'replace' : 'add', 'node' => $r['node'], 'notes' => $r['notes']];
        }
        self::snapshot((int) $post->ID, $entries);
        $kept[] = $entry;
        self::write((int) $post->ID, $kept);
        $stored = self::entries((int) $post->ID);
        return [
            'post_id' => (int) $post->ID,
            'saved' => $replaced ? 'replaced' : 'added',
            'verified' => count($stored) === count($kept),
            'node' => $r['node'],
            'notes' => array_merge($r['notes'], ['Undo: restore_structured_data {post_id, index: 0}. Check the page: get_structured_data shows what is output.']),
        ];
    }

    public static function remove(array $args): array
    {
        $loaded = self::load(self::postId($args));
        $id = (int) $loaded['post']->ID;
        $type = isset($args['type']) && is_string($args['type']) && $args['type'] !== '' ? $args['type'] : '';
        $entries = self::entries($id);
        $kept = array_values(array_filter($entries, static function ($e) use ($type) {
            return $type !== '' && $e['type'] !== $type && (isset($e['key']) ? $e['key'] : $e['type']) !== $type;
        }));
        if (count($kept) === count($entries)) {
            throw new ToolException($type === '' ? 'This page has no structured data of its own.' : sprintf('This page has no structured data of type "%s". get_structured_data lists them.', $type));
        }
        self::snapshot($id, $entries);
        self::write($id, $kept);
        return ['post_id' => $id, 'removed' => count($entries) - count($kept), 'left' => array_column($kept, 'type'), 'notes' => ['Undo: restore_structured_data {post_id, index: 0}.']];
    }

    public static function restore(array $args): array
    {
        $loaded = self::load(self::postId($args));
        $id = (int) $loaded['post']->ID;
        $index = isset($args['index']) && is_numeric($args['index']) ? (int) $args['index'] : 0;
        try {
            $entry = Snapshots::entry(self::history($id), $index);
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
        $entries = isset($entry['data']['entries']) && is_array($entry['data']['entries']) ? $entry['data']['entries'] : [];
        self::snapshot($id, self::entries($id));
        self::write($id, $entries);
        return ['post_id' => $id, 'restored_index' => $index, 'restored_from' => $entry['time'], 'entries' => array_column(self::entries($id), 'type')];
    }

    /** @param array<int, array<string, mixed>> $entries */
    private static function write(int $postId, array $entries): void
    {
        if (count($entries) === 0) {
            delete_post_meta($postId, self::META);
        } else {
            update_post_meta($postId, self::META, wp_slash(['entries' => array_values($entries)]));
        }
        clean_post_cache($postId);
        try {
            $link = get_permalink($postId);
            CacheService::purgePost($postId, is_string($link) ? $link : '');
        } catch (\Throwable $e) {
            // best effort
        }
    }

    /** @return array<int, array{time: string, user: string, data: array<string, mixed>}> */
    private static function history(int $postId): array
    {
        return Snapshots::normalize(get_post_meta($postId, self::HISTORY, true));
    }

    /** @param array<int, array<string, mixed>> $entries */
    private static function snapshot(int $postId, array $entries): void
    {
        $user = wp_get_current_user();
        update_post_meta($postId, self::HISTORY, wp_slash(Snapshots::push(self::history($postId), ['entries' => $entries], gmdate('Y-m-d\TH:i:s\Z'), $user && $user->exists() ? (string) $user->user_login : '')));
    }

    private static function postId(array $args): int
    {
        $id = isset($args['post_id']) && is_numeric($args['post_id']) ? (int) $args['post_id'] : 0;
        if ($id <= 0) {
            throw new ToolException('"post_id" is required: the ID of a page or post. Use list_content to find it.');
        }
        return $id;
    }
}
