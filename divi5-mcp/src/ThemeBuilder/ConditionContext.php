<?php
namespace Divi5Mcp\ThemeBuilder;

/** What Conditions needs to know about the site to validate and explain a condition (implemented in Wp\ThemeBuilderStore). */
interface ConditionContext
{
    public function postTypeExists(string $postType): bool;

    public function postTypeHierarchical(string $postType): bool;

    /** True for "post" (the blog) and for post types registered with an archive. */
    public function postTypeHasArchive(string $postType): bool;

    /** Title of a non-trashed post of that type, null when there is none. */
    public function postTitle(string $postType, int $id): ?string;

    public function taxonomyExists(string $taxonomy): bool;

    /** Name of the term in that taxonomy, null when there is none. */
    public function termName(string $taxonomy, int $id): ?string;

    /** Display name of the user, null when there is none. */
    public function userName(int $id): ?string;

    public function roleExists(string $role): bool;

    public function wooActive(): bool;
}
