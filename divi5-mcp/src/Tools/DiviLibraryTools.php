<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Layout\Layout;
use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\PageStore;

/** The Divi library (et_pb_layout posts): list, save a page or module to it, insert from it (group "pages"). */
final class DiviLibraryTools extends AbstractToolProvider
{
    const TYPES = ['section', 'row', 'module', 'layout'];

    public static function groups(): array
    {
        return ['pages' => true];
    }

    public static function available(): bool
    {
        return self::diviAvailable();
    }

    public static function guideSections(): array
    {
        return [[
            'id' => 'divi_library',
            'title' => '',
            'order' => 1215,
            'text' => "- Divi library (list_library, save_to_library, insert_from_library): save a finished section or page as a library item and insert it into other pages; insert_from_library goes through the normal page write path (validation, restore point, expected_content_hash from get_page). The library taxonomies (layout_type, scope) are set best-effort: unverified on a real Divi site.\n\n",
        ]];
    }

    public static function register(ToolRegistry $registry): void
    {
        $registry->register(new Tool(
            'list_library',
            'Lists the Divi library items (post type et_pb_layout) you may edit: id, title, status, type (layout_type: section, row, module, layout), scope, categories, root modules, modified date. Filter with type and search; paged.',
            [
                'type' => ['type' => 'string', 'enum' => self::TYPES, 'description' => 'Only items of this layout_type.'],
                'search' => ['type' => 'string', 'description' => 'Search in title and content.'],
                'per_page' => ['type' => 'integer', 'description' => '1-50, default 20.'],
                'page' => ['type' => 'integer', 'description' => 'Page number, default 1.'],
            ],
            [],
            'pages',
            Tool::RISK_READ,
            'edit_posts',
            [self::class, 'listLibrary']
        ));
        $registry->register(new Tool(
            'save_to_library',
            'Copies the whole layout of a page, or one module (with its children) at "path", into a new published library item. type defaults to section, row or module by the node, or layout for a whole page. Needs the right to edit the page. Library taxonomy handling is unverified on a real Divi site.',
            [
                'post_id' => ['type' => 'integer', 'description' => 'Page or post to copy from.'],
                'path' => ['type' => 'string', 'description' => 'Path of one module (from get_page). Omit for the whole layout.'],
                'title' => ['type' => 'string', 'description' => 'Title of the library item.'],
                'type' => ['type' => 'string', 'enum' => self::TYPES, 'description' => 'Library type.'],
            ],
            ['post_id', 'title'],
            'pages',
            Tool::RISK_WRITE,
            'edit_posts',
            [self::class, 'saveToLibrary']
        ));
        $registry->register(new Tool(
            'insert_from_library',
            'Inserts the root modules of a library item into a page, at parent_path (omit for the top level, only on wrapped Divi pages) and index (-1 = last). Same rules as insert_module: expected_content_hash from get_page is required; the page is validated and gets a restore point.',
            [
                'library_id' => ['type' => 'integer', 'description' => 'Library item ID from list_library.'],
                'post_id' => ['type' => 'integer', 'description' => 'Target page.'],
                'parent_path' => ['type' => 'string', 'description' => 'Path of the parent module; omit for the top level.'],
                'index' => ['type' => 'integer', 'description' => 'Position among the parent\'s children, -1 = last.'],
                'expected_content_hash' => ['type' => 'string', 'description' => 'content_hash from your latest get_page.'],
            ],
            ['library_id', 'post_id', 'expected_content_hash'],
            'pages',
            Tool::RISK_WRITE,
            'edit_posts',
            [self::class, 'insertFromLibrary']
        ));
    }

    /** @return string[] term names of a taxonomy for a post, [] when the taxonomy does not exist */
    private static function terms(int $id, string $taxonomy): array
    {
        if (!taxonomy_exists($taxonomy)) {
            return [];
        }
        $names = wp_get_object_terms($id, $taxonomy, ['fields' => 'slugs']);
        return is_wp_error($names) ? [] : array_values(array_map('strval', $names));
    }

    public static function listLibrary(array $args): array
    {
        $per = max(1, min(50, ContentTools::intArg($args, 'per_page', 20)));
        $page = max(1, ContentTools::intArg($args, 'page', 1));
        $query = [
            'post_type' => 'et_pb_layout',
            'post_status' => ['publish', 'draft', 'private', 'pending', 'future'],
            'posts_per_page' => $per,
            'paged' => $page,
            'orderby' => 'modified',
            'order' => 'DESC',
            // Only what this user may edit: "readable" would show other authors' drafts and private items to a contributor.
            'perm' => 'editable',
        ];
        $notes = [];
        $search = ContentTools::strArg($args, 'search');
        if ($search !== null && $search !== '') {
            $query['s'] = $search;
        }
        $type = ContentTools::strArg($args, 'type');
        if ($type !== null && $type !== '') {
            if (!in_array($type, self::TYPES, true)) {
                throw new ToolException('"type" must be one of ' . implode(', ', self::TYPES) . '.');
            }
            if (taxonomy_exists('layout_type')) {
                $query['tax_query'] = [['taxonomy' => 'layout_type', 'field' => 'slug', 'terms' => [$type]]];
            } else {
                $notes[] = 'The layout_type taxonomy does not exist on this site, so "type" was ignored.';
            }
        }
        $q = new \WP_Query($query);
        $items = [];
        $hidden = 0;
        foreach ($q->posts as $post) {
            if (!current_user_can('edit_post', (int) $post->ID)) {
                $hidden++;
                continue;
            }
            $roots = [];
            try {
                foreach (Layout::fromContent((string) $post->post_content)->roots() as $node) {
                    $roots[] = (string) $node->name;
                }
            } catch (\Throwable $e) {
                $roots = [];
            }
            $items[] = [
                'id' => (int) $post->ID,
                'title' => (string) $post->post_title,
                'status' => (string) $post->post_status,
                'type' => self::terms((int) $post->ID, 'layout_type'),
                'scope' => self::terms((int) $post->ID, 'scope'),
                'categories' => self::terms((int) $post->ID, 'layout_category'),
                'roots' => $roots,
                'modified' => (string) $post->post_modified_gmt,
            ];
        }
        if ($hidden > 0) {
            $notes[] = 'Items you may not edit are not listed.';
        }
        return ['items' => $items, 'total' => (int) $q->found_posts, 'page' => $page, 'per_page' => $per, 'notes' => $notes];
    }

    public static function saveToLibrary(array $args): array
    {
        return ContentTools::guard(function () use ($args) {
            $title = ContentTools::strArg($args, 'title');
            $title = $title === null ? '' : sanitize_text_field($title);
            if ($title === '') {
                throw new ToolException('"title" is required.');
            }
            $loaded = PageStore::load(ContentTools::intArg($args, 'post_id', 0));
            $layout = $loaded['layout'];
            $path = ContentTools::strArg($args, 'path');
            if ($path !== null && $path !== '') {
                $node = $layout->find($path);
                $nodes = [$node];
                $default = $node->name === 'divi/section' ? 'section' : ($node->name === 'divi/row' ? 'row' : 'module');
            } else {
                $nodes = $layout->roots();
                $default = 'layout';
            }
            if ($nodes === []) {
                throw new ToolException('The page has no modules to save.');
            }
            $type = ContentTools::strArg($args, 'type');
            $type = $type === null || $type === '' ? $default : $type;
            if (!in_array($type, self::TYPES, true)) {
                throw new ToolException('"type" must be one of ' . implode(', ', self::TYPES) . '.');
            }
            $copy = Layout::fromContent('');
            $copy->replaceRoots($nodes, ContentTools::conventionWrap('et_pb_layout'));
            $report = PageStore::create(
                ['post_type' => 'et_pb_layout', 'post_title' => $title, 'post_status' => 'publish'],
                $copy,
                ['_et_pb_use_builder' => 'on']
            );
            $id = isset($report['post_id']) ? (int) $report['post_id'] : (isset($report['id']) ? (int) $report['id'] : 0);
            $notes = [];
            if ($id > 0) {
                try {
                    if (taxonomy_exists('layout_type')) {
                        wp_set_object_terms($id, [$type], 'layout_type');
                    } else {
                        $notes[] = 'The layout_type taxonomy does not exist on this site; the type was not stored.';
                    }
                    if (taxonomy_exists('scope')) {
                        wp_set_object_terms($id, ['non_global'], 'scope');
                    }
                } catch (\Throwable $e) {
                    $notes[] = 'The library taxonomies could not be set (' . $e->getMessage() . ').';
                }
                $notes[] = 'Library taxonomy handling (layout_type, scope) is unverified on a real Divi site.';
            }
            $report['library_id'] = $id;
            $report['library_type'] = $type;
            $report['notes'] = $notes;
            return $report;
        });
    }

    public static function insertFromLibrary(array $args, $raw = null): array
    {
        return ContentTools::guard(function () use ($args) {
            $libId = ContentTools::intArg($args, 'library_id', 0);
            $lib = $libId > 0 ? get_post($libId) : null;
            if (!$lib || $lib->post_type !== 'et_pb_layout') {
                throw new ToolException(sprintf('No library item with ID %d. Use list_library.', $libId));
            }
            // Published items may be used by anyone who can edit pages; drafts and private items only by those who may edit them.
            if (!current_user_can('read_post', $lib->ID) || ($lib->post_status !== 'publish' && !current_user_can('edit_post', $lib->ID))) {
                throw new ToolException(sprintf('You may not read library item %d.', $lib->ID));
            }
            $source = Layout::fromContent((string) $lib->post_content);
            if (!$source->isComplete()) {
                throw new ToolException(sprintf('Library item %d could not be parsed completely, so it cannot be inserted.', $lib->ID));
            }
            $nodes = $source->roots();
            if ($nodes === []) {
                throw new ToolException(sprintf('Library item %d is empty.', $lib->ID));
            }

            $loaded = PageStore::load(ContentTools::intArg($args, 'post_id', 0));
            $post = $loaded['post'];
            $layout = $loaded['layout'];
            $before = ContentTools::parseContent((string) $post->post_content);
            ContentTools::assertExpected($args, $layout, null, false);

            $parent = ContentTools::strArg($args, 'parent_path');
            $parent = $parent === '' ? null : $parent;
            if ($parent === null) {
                $reason = null;
                if (ContentTools::hasNonDiviTopLevel($layout)) {
                    $reason = 'it has content at the top level that is not a Divi layout';
                } elseif (!$layout->isWrapped() && ContentTools::conventionWrap((string) $post->post_type)) {
                    $reason = 'it is not wrapped in divi/placeholder, which this site\'s Divi pages are';
                }
                if ($reason !== null) {
                    throw new ToolException(sprintf('Cannot insert at the top level of post %d: %s. Use replace_page with the complete layout instead.', $post->ID, $reason));
                }
            }
            $index = ContentTools::intArg($args, 'index', -1);
            $paths = [];
            foreach ($nodes as $i => $node) {
                $paths[] = $layout->insert($parent, $index < 0 ? -1 : $index + $i, $node);
            }
            $report = PageStore::save($post, $layout, $before);
            $report['inserted_paths'] = $paths;
            $report['library_id'] = (int) $lib->ID;
            $report['next_step'] = ContentTools::NEXT_STEP;
            SeoTools::attachCheck($report, $layout, (int) $post->ID);
            return $report;
        });
    }
}
