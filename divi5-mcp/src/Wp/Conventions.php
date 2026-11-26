<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Layout\Layout;
use Divi5Mcp\Layout\LayoutException;
use Divi5Mcp\Mcp\ToolException;

/**
 * Learns from an existing Divi page on this site how a new post should be
 * stored: wrapped in divi/placeholder or not, and which builder meta it carries.
 */
final class Conventions
{
    const TRANSIENT_PREFIX = 'divi5_mcp_conv_';
    const TTL = 600;
    const META_VALUE_MAX = 64;
    const META_PREFIXES = ['_et_pb_', '_et_builder_'];
    const META_EXCLUDED = ['css', 'cache', 'old_content', '_ab_', 'first_image', 'truncate', 'post_settings', 'shortcode', 'built_for_post_type'];
    const FORCED_META = ['_et_pb_use_builder' => 'on', '_et_pb_use_divi_5' => 'on'];
    const DIVI_LIKE = '<!-- wp:divi/';
    /** How many candidates are parsed per search step. */
    const CANDIDATES = 5;

    /** @return array{wrap: bool, meta: array<string,string>, source: string} */
    public static function forNewPost(string $postType, ?int $referenceId = null): array
    {
        if (!PageStore::canCreateType($postType)) {
            throw new ToolException(PageStore::typeRefusal($postType, 'created', true));
        }

        if ($referenceId !== null) {
            $reference = get_post($referenceId);
            if (!$reference) {
                throw new ToolException(sprintf('No post with ID %d to use as reference. Use list_content to find valid IDs.', $referenceId));
            }
            if (!current_user_can('edit_post', $reference->ID)) {
                throw new ToolException(sprintf('You may not edit post %d, so it cannot be used as reference. Pick a post the connected WordPress user can edit.', $reference->ID));
            }
        }

        $key = self::TRANSIENT_PREFIX . md5($postType . '|' . ($referenceId === null ? '' : (string) $referenceId));
        $cached = get_transient($key);
        if (is_array($cached) && isset($cached['wrap'], $cached['meta'], $cached['source'])) {
            return $cached;
        }

        if ($referenceId === null) {
            $found = self::findReference($postType);
            $reference = $found > 0 ? get_post($found) : null;
        }

        $result = $reference ? self::learn($reference, $postType) : [
            'wrap' => true,
            'meta' => self::FORCED_META,
            'source' => 'defaults (no Divi page found on this site to learn from)',
        ];

        set_transient($key, $result, self::TTL);
        return $result;
    }

    /** @return array{wrap: bool, meta: array<string,string>, source: string} */
    private static function learn(\WP_Post $reference, string $postType): array
    {
        $wrap = true;
        try {
            $wrap = Layout::fromContent((string) $reference->post_content)->isWrapped();
        } catch (LayoutException $e) {
            // keep the default; the reference's meta is still useful
        }

        $meta = [];
        foreach (get_post_meta($reference->ID) as $name => $values) {
            $name = (string) $name;
            if (!self::isConventionKey($name) || !is_array($values) || count($values) !== 1) {
                continue;
            }
            $value = reset($values);
            if (!is_string($value) || $value === '' || strlen($value) > self::META_VALUE_MAX || is_serialized($value)) {
                continue;
            }
            $meta[$name] = $value;
        }

        $template = get_post_meta($reference->ID, '_wp_page_template', true);
        if (is_string($template) && $template !== '' && $reference->post_type === $postType && self::templateUsable($template, $postType)) {
            $meta['_wp_page_template'] = $template;
        }
        $meta = array_merge($meta, self::FORCED_META);
        ksort($meta);

        return ['wrap' => $wrap, 'meta' => $meta, 'source' => 'post ' . $reference->ID];
    }

    /** A template is only copied when it is "default" or offered by the active theme for this post type. */
    private static function templateUsable(string $template, string $postType): bool
    {
        if ($template === 'default') {
            return true;
        }
        try {
            $templates = wp_get_theme()->get_page_templates(null, $postType);
            return is_array($templates) && isset($templates[$template]);
        } catch (\Throwable $e) {
            return false;
        }
    }

    private static function isConventionKey(string $key): bool
    {
        $prefixed = false;
        foreach (self::META_PREFIXES as $prefix) {
            if (strpos($key, $prefix) === 0) {
                $prefixed = true;
            }
        }
        if (!$prefixed) {
            return false;
        }
        foreach (self::META_EXCLUDED as $part) {
            if (strpos($key, $part) !== false) {
                return false;
            }
        }
        return true;
    }

    /**
     * Picks the post whose conventions are learned, most trustworthy first:
     * 1. newest published Divi 5 post of the type whose content parses completely and is wrapped;
     * 2. the same across all allowed types;
     * 3. newest Divi post of the type, then of any allowed type, that merely parses completely.
     * Returns 0 when there is none.
     */
    private static function findReference(string $postType): int
    {
        global $wpdb;
        $like = '%' . $wpdb->esc_like(self::DIVI_LIKE) . '%';
        $anyAllowed = "p.post_type IN ('" . implode("','", PageStore::EDIT_TYPES) . "')";
        $join = "INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_et_pb_use_divi_5' AND m.meta_value = 'on'";
        $order = 'ORDER BY p.post_modified DESC, p.ID DESC LIMIT ' . self::CANDIDATES;

        $strictSame = $wpdb->get_col($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p {$join} WHERE p.post_type = %s AND p.post_status = 'publish' AND p.post_content LIKE %s {$order}",
            $postType,
            $like
        ));
        $found = self::firstUsable($strictSame, true);
        if ($found > 0) {
            return $found;
        }

        $strictAny = $wpdb->get_col($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p {$join} WHERE {$anyAllowed} AND p.post_status = 'publish' AND p.post_content LIKE %s {$order}",
            $like
        ));
        $found = self::firstUsable($strictAny, true);
        if ($found > 0) {
            return $found;
        }

        $statuses = "p.post_status IN ('publish','draft','private')";
        $looseSame = $wpdb->get_col($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type = %s AND {$statuses} AND p.post_content LIKE %s {$order}",
            $postType,
            $like
        ));
        $found = self::firstUsable($looseSame, false);
        if ($found > 0) {
            return $found;
        }

        $looseAny = $wpdb->get_col($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p WHERE {$anyAllowed} AND {$statuses} AND p.post_content LIKE %s {$order}",
            $like
        ));
        return self::firstUsable($looseAny, false);
    }

    /**
     * First candidate (newest first) whose content parses completely, and is wrapped when $needWrapped.
     *
     * @param mixed $ids
     */
    private static function firstUsable($ids, bool $needWrapped): int
    {
        global $wpdb;
        foreach ((array) $ids as $id) {
            $content = $wpdb->get_var($wpdb->prepare("SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", (int) $id));
            try {
                $layout = Layout::fromContent((string) $content);
            } catch (\Throwable $e) {
                continue;
            }
            if ($layout->isComplete() && (!$needWrapped || $layout->isWrapped())) {
                return (int) $id;
            }
        }
        return 0;
    }
}
