<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Layout\Components;
use Divi5Mcp\Layout\Layout;

/**
 * Divi Components on this site: library items (et_pb_layout) whose taxonomy "scope" holds the term "global"
 * (Divi 5.18.2, Packages/GlobalLayout/GlobalLayout.php, is_global_layout_template). Reads only.
 */
final class ComponentStore
{
    const POST_TYPE = 'et_pb_layout';
    const MINIMUM_DIVI = '5.15';
    const USAGE_TYPES = ['page', 'post', 'et_pb_layout', 'et_header_layout', 'et_body_layout', 'et_footer_layout'];
    const USAGE_CANDIDATES = 300;

    /** Why components cannot be used here, null when they can. */
    public static function unavailable(): ?string
    {
        $version = defined('ET_BUILDER_VERSION') ? (string) constant('ET_BUILDER_VERSION') : '';
        if ($version === '') {
            return 'Divi is not active on this site, so there are no components.';
        }
        if (!version_compare($version, self::MINIMUM_DIVI, '>=')) {
            return sprintf('Components with fields and slots need Divi %s or newer; this site runs Divi %s.', self::MINIMUM_DIVI, $version);
        }
        return null;
    }

    public static function isComponent(int $postId): bool
    {
        $post = $postId > 0 ? get_post($postId) : null;
        if (!$post || (string) $post->post_type !== self::POST_TYPE) {
            return false;
        }
        if (taxonomy_exists('scope')) {
            $slugs = wp_get_object_terms($postId, 'scope', ['fields' => 'slugs']);
            if (!is_wp_error($slugs) && in_array('global', array_map('strval', (array) $slugs), true)) {
                return true;
            }
        }
        // Divi's fallback for imported Divi 4 global modules whose taxonomy term is missing.
        return (string) get_post_meta($postId, '_et_pb_module_type', true) !== '' && !empty(get_post_meta($postId, '_et_pb_excluded_global_options', true));
    }

    /**
     * @return array{posts: \WP_Post[], total: int}
     */
    public static function query(int $perPage, int $page, ?string $search): array
    {
        if (!taxonomy_exists('scope')) {
            return ['posts' => [], 'total' => 0];
        }
        $args = [
            'post_type' => self::POST_TYPE,
            'post_status' => ['publish', 'draft', 'private', 'pending', 'future'],
            'posts_per_page' => $perPage,
            'paged' => $page,
            'orderby' => 'title',
            'order' => 'ASC',
            'perm' => 'editable',
            'tax_query' => [['taxonomy' => 'scope', 'field' => 'slug', 'terms' => ['global']]],
        ];
        if ($search !== null && $search !== '') {
            $args['s'] = $search;
        }
        $query = new \WP_Query($args);
        return ['posts' => $query->posts, 'total' => (int) $query->found_posts];
    }

    /** The first term of a library taxonomy, '' when there is none. */
    public static function term(int $postId, string $taxonomy): string
    {
        if (!taxonomy_exists($taxonomy)) {
            return '';
        }
        $slugs = wp_get_object_terms($postId, $taxonomy, ['fields' => 'slugs']);
        return is_wp_error($slugs) || count((array) $slugs) === 0 ? '' : (string) array_values((array) $slugs)[0];
    }

    /**
     * Posts that hold an instance of a component.
     *
     * @return array{posts: array<int, array{post_id: int, title: string, post_type: string, status: string, paths: string[]}>, truncated: bool}
     */
    public static function usage(int $componentId): array
    {
        global $wpdb;
        $types = "'" . implode("','", array_map('esc_sql', self::USAGE_TYPES)) . "'";
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT ID, post_title, post_type, post_status, post_content FROM {$wpdb->posts}
             WHERE post_type IN ({$types}) AND post_status NOT IN ('trash', 'auto-draft', 'inherit')
             AND post_content LIKE %s AND post_content LIKE %s ORDER BY ID ASC LIMIT %d",
            '%' . $wpdb->esc_like('wp:' . Components::REF) . '%',
            '%' . $wpdb->esc_like((string) $componentId) . '%',
            self::USAGE_CANDIDATES + 1
        ));
        $rows = is_array($rows) ? $rows : [];
        $truncated = count($rows) > self::USAGE_CANDIDATES;
        $posts = [];
        foreach (array_slice($rows, 0, self::USAGE_CANDIDATES) as $row) {
            $paths = [];
            try {
                foreach (Components::instances(Layout::fromContent((string) $row->post_content)->roots()) as $instance) {
                    if ($instance['component_id'] === $componentId) {
                        $paths[] = $instance['path'];
                    }
                }
            } catch (\Throwable $e) {
                continue;
            }
            if (count($paths) > 0) {
                $posts[] = ['post_id' => (int) $row->ID, 'title' => (string) $row->post_title, 'post_type' => (string) $row->post_type, 'status' => (string) $row->post_status, 'paths' => $paths];
            }
        }
        return ['posts' => $posts, 'truncated' => $truncated];
    }

    /**
     * Whether component $fromId contains (directly or through other components) component $targetId.
     */
    public static function reaches(int $fromId, int $targetId): bool
    {
        $pending = [$fromId];
        $seen = [];
        while (count($pending) > 0) {
            $id = (int) array_pop($pending);
            if ($id === $targetId) {
                return true;
            }
            if (isset($seen[$id]) || count($seen) > 200) {
                continue;
            }
            $seen[$id] = true;
            $content = get_post_field('post_content', $id);
            if (!is_string($content) || $content === '') {
                continue;
            }
            try {
                foreach (Components::describeTemplate(Layout::fromContent($content)->roots())['uses_components'] as $next) {
                    $pending[] = (int) $next;
                }
                foreach (Components::instances(Layout::fromContent($content)->roots()) as $instance) {
                    $pending[] = (int) $instance['component_id'];
                }
            } catch (\Throwable $e) {
                continue;
            }
        }
        return false;
    }
}
