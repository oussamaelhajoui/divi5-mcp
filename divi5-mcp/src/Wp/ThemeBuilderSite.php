<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\ThemeBuilder\ConditionContext;

/** The WordPress side of ConditionContext: post types, posts, terms, users and roles of this site. */
final class ThemeBuilderSite implements ConditionContext
{
    /** Only public post types count: Divi offers conditions for those alone. */
    public function postTypeExists(string $postType): bool
    {
        $object = post_type_exists($postType) ? get_post_type_object($postType) : null;
        return $object !== null && !empty($object->public);
    }

    public function postTypeHierarchical(string $postType): bool
    {
        return is_post_type_hierarchical($postType);
    }

    public function postTypeHasArchive(string $postType): bool
    {
        if ($postType === 'post') {
            return true;
        }
        $object = get_post_type_object($postType);
        return $object !== null && !empty($object->has_archive);
    }

    public function postTitle(string $postType, int $id): ?string
    {
        $post = $id > 0 ? get_post($id) : null;
        if (!$post || (string) $post->post_type !== $postType || in_array((string) $post->post_status, ['trash', 'auto-draft'], true)) {
            return null;
        }
        return (string) $post->post_title;
    }

    public function taxonomyExists(string $taxonomy): bool
    {
        return taxonomy_exists($taxonomy);
    }

    public function termName(string $taxonomy, int $id): ?string
    {
        if (!taxonomy_exists($taxonomy)) {
            return null;
        }
        $term = get_term($id, $taxonomy);
        return $term instanceof \WP_Term ? (string) $term->name : null;
    }

    public function userName(int $id): ?string
    {
        $user = $id > 0 ? get_userdata($id) : false;
        return $user ? (string) $user->display_name : null;
    }

    public function roleExists(string $role): bool
    {
        try {
            return wp_roles()->is_role($role);
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function wooActive(): bool
    {
        return class_exists('WooCommerce');
    }
}
