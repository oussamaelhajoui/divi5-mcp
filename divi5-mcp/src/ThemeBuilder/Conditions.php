<?php
namespace Divi5Mcp\ThemeBuilder;

/**
 * The Theme Builder assignment conditions (stored in _et_use_on / _et_exclude_from), as read from the Divi source
 * (theme-builder.php, template-setting-validations.php): parsing, validation, plain-language explanation, priority.
 * Pure: everything site-specific comes through a ConditionContext.
 */
final class Conditions
{
    const SLUG = '/^[A-Za-z0-9_\-]+\z/';
    const ID = '/^[1-9][0-9]{0,18}\z/';

    /**
     * The vocabulary: pattern, kind, priority (higher wins in Divi), meaning, example.
     * Priorities are from Divi 5.18 (theme-builder.php); the woocommerce priorities were not read (null).
     */
    const VOCABULARY = [
        ['pattern' => 'homepage', 'kind' => 'homepage', 'priority' => 110, 'meaning' => 'The front page of the site.', 'example' => 'homepage'],
        ['pattern' => 'singular:post_type:{post_type}:id:{post_id}', 'kind' => 'post_id', 'priority' => 100, 'meaning' => 'One specific page or post (also when it is the front page).', 'example' => 'singular:post_type:page:id:42'],
        ['pattern' => 'singular:post_type:{post_type}:children:id:{post_id}', 'kind' => 'post_children', 'priority' => 90, 'meaning' => 'Every descendant (child, grandchild, ...) of one page; hierarchical post types only. The parent itself is NOT included.', 'example' => 'singular:post_type:page:children:id:42'],
        ['pattern' => 'singular:taxonomy:{taxonomy}:term:id:{term_id}', 'kind' => 'post_with_term', 'priority' => 80, 'meaning' => 'Single posts that have this term (for example every post in one category).', 'example' => 'singular:taxonomy:category:term:id:5'],
        ['pattern' => 'archive:taxonomy:{taxonomy}:term:id:{term_id}', 'kind' => 'term_archive', 'priority' => 75, 'meaning' => 'The archive page of one term (for example the archive of one category).', 'example' => 'archive:taxonomy:category:term:id:5'],
        ['pattern' => 'singular:post_type:{post_type}:all', 'kind' => 'post_type_all', 'priority' => 70, 'meaning' => 'Every single item of a post type (all pages, all posts); for pages also a static front page.', 'example' => 'singular:post_type:page:all'],
        ['pattern' => 'archive:taxonomy:{taxonomy}:all', 'kind' => 'taxonomy_archive_all', 'priority' => 70, 'meaning' => 'Every term archive of a taxonomy (all category archives).', 'example' => 'archive:taxonomy:category:all'],
        ['pattern' => 'archive:post_type:{post_type}', 'kind' => 'post_type_archive', 'priority' => 60, 'meaning' => 'The archive of a post type; archive:post_type:post is the blog (posts page).', 'example' => 'archive:post_type:post'],
        ['pattern' => 'archive:user:id:{user_id}', 'kind' => 'author_id', 'priority' => 55, 'meaning' => 'The author archive of one user.', 'example' => 'archive:user:id:1'],
        ['pattern' => 'archive:user:role:{role}', 'kind' => 'author_role', 'priority' => 53, 'meaning' => 'Author archives of users with this role.', 'example' => 'archive:user:role:editor'],
        ['pattern' => 'archive:user:all', 'kind' => 'author_all', 'priority' => 50, 'meaning' => 'Every author archive.', 'example' => 'archive:user:all'],
        ['pattern' => 'archive:date:all', 'kind' => 'date_archive', 'priority' => 40, 'meaning' => 'Date archives (year, month, day).', 'example' => 'archive:date:all'],
        ['pattern' => 'archive:all', 'kind' => 'archive_all', 'priority' => 30, 'meaning' => 'Every archive: post type, term, author and date archives.', 'example' => 'archive:all'],
        ['pattern' => 'search', 'kind' => 'search', 'priority' => 1, 'meaning' => 'Search result pages.', 'example' => 'search'],
        ['pattern' => '404', 'kind' => '404', 'priority' => 1, 'meaning' => 'The 404 (not found) page.', 'example' => '404'],
        ['pattern' => 'woocommerce:shop', 'kind' => 'woocommerce', 'priority' => null, 'meaning' => 'WooCommerce shop page (only when WooCommerce is active).', 'example' => 'woocommerce:shop'],
        ['pattern' => 'woocommerce:cart', 'kind' => 'woocommerce', 'priority' => null, 'meaning' => 'WooCommerce cart page (only when WooCommerce is active).', 'example' => 'woocommerce:cart'],
        ['pattern' => 'woocommerce:checkout', 'kind' => 'woocommerce', 'priority' => null, 'meaning' => 'WooCommerce checkout page (only when WooCommerce is active).', 'example' => 'woocommerce:checkout'],
        ['pattern' => 'woocommerce:my_account', 'kind' => 'woocommerce', 'priority' => null, 'meaning' => 'WooCommerce account page (only when WooCommerce is active).', 'example' => 'woocommerce:my_account'],
    ];

    const PRIORITY_RULE = 'How Divi picks a template for a request: disabled templates are skipped; a template whose exclude_from matches is skipped; of the rest, the template whose best matching use_on condition has the highest priority wins (homepage 110 > one specific page/post 100 > children of a page 90 > posts with a term 80 > one term archive 75 > all of a post type / all archives of a taxonomy 70 > post type archive (blog) 60 > one author 55 > author role 53 > all authors 50 > date archives 40 > all archives 30 > search / 404 1). Only when no template matches does the default template (site-wide) apply. When two enabled templates have the same condition, Divi\'s tie-break decides (order of its settings list and object IDs; which one wins in that case is NOT verified), so avoid duplicates.';

    /**
     * @return array{condition: string, kind: string, priority: ?int, post_type: ?string, taxonomy: ?string, object_id: ?int, role: ?string}|null
     */
    public static function parse(string $condition): ?array
    {
        $p = explode(':', $condition);
        $n = count($p);
        $out = ['condition' => $condition, 'kind' => '', 'priority' => null, 'post_type' => null, 'taxonomy' => null, 'object_id' => null, 'role' => null];

        if ($n === 1) {
            if (in_array($condition, ['homepage', 'search', '404'], true)) {
                $out['kind'] = $condition;
            }
        } elseif ($p[0] === 'woocommerce' && $n === 2) {
            if (in_array($p[1], ['shop', 'cart', 'checkout', 'my_account'], true)) {
                $out['kind'] = 'woocommerce';
            }
        } elseif ($p[0] === 'singular' && $n >= 4 && $p[1] === 'post_type' && self::slug($p[2])) {
            $out['post_type'] = $p[2];
            if ($n === 4 && $p[3] === 'all') {
                $out['kind'] = 'post_type_all';
            } elseif ($n === 5 && $p[3] === 'id' && self::id($p[4])) {
                $out['kind'] = 'post_id';
                $out['object_id'] = (int) $p[4];
            } elseif ($n === 6 && $p[3] === 'children' && $p[4] === 'id' && self::id($p[5])) {
                $out['kind'] = 'post_children';
                $out['object_id'] = (int) $p[5];
            }
        } elseif ($p[0] === 'singular' && $n === 6 && $p[1] === 'taxonomy' && self::slug($p[2]) && $p[3] === 'term' && $p[4] === 'id' && self::id($p[5])) {
            $out['kind'] = 'post_with_term';
            $out['taxonomy'] = $p[2];
            $out['object_id'] = (int) $p[5];
        } elseif ($p[0] === 'archive') {
            if ($n === 2 && $p[1] === 'all') {
                $out['kind'] = 'archive_all';
            } elseif ($n === 3 && $p[1] === 'post_type' && self::slug($p[2])) {
                $out['kind'] = 'post_type_archive';
                $out['post_type'] = $p[2];
            } elseif ($n === 4 && $p[1] === 'taxonomy' && self::slug($p[2]) && $p[3] === 'all') {
                $out['kind'] = 'taxonomy_archive_all';
                $out['taxonomy'] = $p[2];
            } elseif ($n === 6 && $p[1] === 'taxonomy' && self::slug($p[2]) && $p[3] === 'term' && $p[4] === 'id' && self::id($p[5])) {
                $out['kind'] = 'term_archive';
                $out['taxonomy'] = $p[2];
                $out['object_id'] = (int) $p[5];
            } elseif ($n === 3 && $p[1] === 'user' && $p[2] === 'all') {
                $out['kind'] = 'author_all';
            } elseif ($n === 4 && $p[1] === 'user' && $p[2] === 'id' && self::id($p[3])) {
                $out['kind'] = 'author_id';
                $out['object_id'] = (int) $p[3];
            } elseif ($n === 4 && $p[1] === 'user' && $p[2] === 'role' && self::slug($p[3])) {
                $out['kind'] = 'author_role';
                $out['role'] = $p[3];
            } elseif ($n === 3 && $p[1] === 'date' && $p[2] === 'all') {
                $out['kind'] = 'date_archive';
            }
        }

        if ($out['kind'] === '') {
            return null;
        }
        $out['priority'] = self::priorityOfKind($out['kind']);
        return $out;
    }

    public static function priorityOfKind(string $kind): ?int
    {
        foreach (self::VOCABULARY as $entry) {
            if ($entry['kind'] === $kind) {
                return $entry['priority'];
            }
        }
        return null;
    }

    /** The valid forms, for error messages. */
    public static function forms(): string
    {
        $patterns = [];
        foreach (self::VOCABULARY as $entry) {
            if ($entry['kind'] !== 'woocommerce') {
                $patterns[] = $entry['pattern'];
            }
        }
        return implode(', ', $patterns) . ', woocommerce:shop|cart|checkout|my_account';
    }

    /**
     * Null when the condition is valid on this site; otherwise what is wrong and what is valid.
     * Without a context only the form is checked.
     */
    public static function validate(string $condition, ?ConditionContext $ctx): ?string
    {
        $c = self::parse($condition);
        if ($c === null) {
            return sprintf('Unknown condition "%s". Valid forms: %s. Call describe_conditions for the full list with examples.', $condition, self::forms());
        }
        if ($ctx === null) {
            return null;
        }
        $pt = $c['post_type'];
        $tax = $c['taxonomy'];
        $id = (int) $c['object_id'];
        switch ($c['kind']) {
            case 'post_type_all':
            case 'post_id':
            case 'post_children':
            case 'post_type_archive':
                if (!$ctx->postTypeExists((string) $pt)) {
                    return sprintf('Condition "%s": post type "%s" is not registered on this site as a public post type (see describe_conditions, this_site.post_types).', $condition, $pt);
                }
                if ($c['kind'] === 'post_type_archive' && !$ctx->postTypeHasArchive((string) $pt)) {
                    return sprintf('Condition "%s": post type "%s" has no archive (only "post" and post types registered with an archive have one).', $condition, $pt);
                }
                if ($c['kind'] === 'post_children' && !$ctx->postTypeHierarchical((string) $pt)) {
                    return sprintf('Condition "%s": post type "%s" is not hierarchical, so it has no children.', $condition, $pt);
                }
                if (($c['kind'] === 'post_id' || $c['kind'] === 'post_children') && $ctx->postTitle((string) $pt, $id) === null) {
                    return sprintf('Condition "%s": there is no %s with ID %d (or it is in the trash). Use list_content to find the right ID.', $condition, $pt, $id);
                }
                return null;
            case 'post_with_term':
            case 'term_archive':
            case 'taxonomy_archive_all':
                if (!$ctx->taxonomyExists((string) $tax)) {
                    return sprintf('Condition "%s": taxonomy "%s" is not registered on this site.', $condition, $tax);
                }
                if ($c['kind'] !== 'taxonomy_archive_all' && $ctx->termName((string) $tax, $id) === null) {
                    return sprintf('Condition "%s": there is no term with ID %d in taxonomy "%s".', $condition, $id, $tax);
                }
                return null;
            case 'author_id':
                return $ctx->userName($id) === null ? sprintf('Condition "%s": there is no user with ID %d.', $condition, $id) : null;
            case 'author_role':
                return $ctx->roleExists((string) $c['role']) ? null : sprintf('Condition "%s": role "%s" does not exist on this site.', $condition, $c['role']);
            case 'woocommerce':
                return $ctx->wooActive() ? null : sprintf('Condition "%s" needs WooCommerce, which is not active on this site.', $condition);
        }
        return null;
    }

    /** One sentence in plain language. Unknown conditions are explained as such (they never match in Divi). */
    public static function explain(string $condition, ?ConditionContext $ctx = null): string
    {
        $c = self::parse($condition);
        if ($c === null) {
            return 'Unknown condition: Divi never matches it.';
        }
        $id = (int) $c['object_id'];
        $pt = (string) $c['post_type'];
        $tax = (string) $c['taxonomy'];
        $postName = function () use ($ctx, $pt, $id) {
            $title = $ctx ? $ctx->postTitle($pt, $id) : null;
            return $pt . ' ' . ($title !== null ? '"' . $title . '" ' : '') . '(ID ' . $id . ($ctx && $title === null ? ', not found' : '') . ')';
        };
        $termName = function () use ($ctx, $tax, $id) {
            $name = $ctx ? $ctx->termName($tax, $id) : null;
            return $tax . ' term ' . ($name !== null ? '"' . $name . '" ' : '') . '(ID ' . $id . ($ctx && $name === null ? ', not found' : '') . ')';
        };
        switch ($c['kind']) {
            case 'homepage':
                return 'The front page.';
            case 'post_id':
                return 'Only the ' . $postName() . '.';
            case 'post_children':
                return 'All descendants of the ' . $postName() . ' (not the ' . $pt . ' itself).';
            case 'post_with_term':
                return 'Single posts with the ' . $termName() . '.';
            case 'term_archive':
                return 'The archive page of the ' . $termName() . '.';
            case 'post_type_all':
                return 'Every single ' . $pt . ($pt === 'page' ? ' (including a static front page)' : '') . '.';
            case 'taxonomy_archive_all':
                return 'Every ' . $tax . ' archive.';
            case 'post_type_archive':
                return $pt === 'post' ? 'The blog (posts page).' : 'The archive of post type ' . $pt . '.';
            case 'author_id':
                $name = $ctx ? $ctx->userName($id) : null;
                return 'The author archive of user ' . ($name !== null ? '"' . $name . '" ' : '') . '(ID ' . $id . ').';
            case 'author_role':
                return 'Author archives of users with role ' . $c['role'] . '.';
            case 'author_all':
                return 'Every author archive.';
            case 'date_archive':
                return 'Date archives.';
            case 'archive_all':
                return 'Every archive (post type, term, author and date archives).';
            case 'search':
                return 'Search results.';
            case '404':
                return 'The 404 page.';
            case 'woocommerce':
                return 'WooCommerce ' . str_replace('_', ' ', substr($condition, 12)) . ' page.';
        }
        return $condition;
    }

    /** True when $wide matches every request $narrow matches and more (used for overlap notes, not conflicts). */
    public static function covers(string $wide, string $narrow): bool
    {
        $w = self::parse($wide);
        $n = self::parse($narrow);
        if ($w === null || $n === null || $wide === $narrow) {
            return false;
        }
        switch ($w['kind']) {
            case 'archive_all':
                return in_array($n['kind'], ['post_type_archive', 'taxonomy_archive_all', 'term_archive', 'author_all', 'author_id', 'author_role', 'date_archive'], true);
            case 'post_type_all':
                return in_array($n['kind'], ['post_id', 'post_children'], true) && $n['post_type'] === $w['post_type'];
            case 'taxonomy_archive_all':
                return $n['kind'] === 'term_archive' && $n['taxonomy'] === $w['taxonomy'];
            case 'author_all':
                return in_array($n['kind'], ['author_id', 'author_role'], true);
        }
        return false;
    }

    private static function slug(string $s): bool
    {
        return preg_match(self::SLUG, $s) === 1;
    }

    private static function id(string $s): bool
    {
        return preg_match(self::ID, $s) === 1;
    }
}
