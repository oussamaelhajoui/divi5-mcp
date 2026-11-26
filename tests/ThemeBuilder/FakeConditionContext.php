<?php
namespace Divi5Mcp\Tests\ThemeBuilder;

use Divi5Mcp\ThemeBuilder\ConditionContext;

/** A small site: pages (hierarchical), posts, one category, one user, the core roles, no WooCommerce. */
final class FakeConditionContext implements ConditionContext
{
    public $posts = ['page' => [2591 => 'Binnenkort', 10 => 'About'], 'post' => [20 => 'Hello']];
    public $terms = ['category' => [5 => 'News'], 'post_tag' => []];
    public $woo = false;

    public function postTypeExists(string $postType): bool
    {
        return isset($this->posts[$postType]);
    }

    public function postTypeHierarchical(string $postType): bool
    {
        return $postType === 'page';
    }

    public function postTypeHasArchive(string $postType): bool
    {
        return $postType === 'post';
    }

    public function postTitle(string $postType, int $id): ?string
    {
        return isset($this->posts[$postType][$id]) ? $this->posts[$postType][$id] : null;
    }

    public function taxonomyExists(string $taxonomy): bool
    {
        return isset($this->terms[$taxonomy]);
    }

    public function termName(string $taxonomy, int $id): ?string
    {
        return isset($this->terms[$taxonomy][$id]) ? $this->terms[$taxonomy][$id] : null;
    }

    public function userName(int $id): ?string
    {
        return $id === 1 ? 'Admin' : null;
    }

    public function roleExists(string $role): bool
    {
        return in_array($role, ['administrator', 'editor', 'author'], true);
    }

    public function wooActive(): bool
    {
        return $this->woo;
    }
}
