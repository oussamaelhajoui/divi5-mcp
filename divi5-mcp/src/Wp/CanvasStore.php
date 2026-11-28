<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Layout\Interactions;
use Divi5Mcp\Layout\Layout;
use Divi5Mcp\Layout\LayoutException;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Presets\PresetShapes;
use Divi5Mcp\ThemeBuilder\TemplateView;

/**
 * Divi's canvases (off-canvas panels, popups, mobile menus) as Divi 5.18 stores them
 * (server/VisualBuilder/OffCanvas/OffCanvasHooks.php, server/Packages/ModuleUtils/CanvasUtils.php):
 * - every canvas except a page's main canvas is a post of type et_pb_canvas; its content is a block layout wrapped in
 *   divi/placeholder, its title is the canvas name;
 * - meta: _divi_canvas_id (the id Divi and Canvas Portal modules use), _divi_canvas_parent_post_id (a local canvas of
 *   that post; absent on a global canvas), _divi_canvas_parent_context (a local canvas of an archive context),
 *   _divi_canvas_append_to_main ("above" / "below" / empty), _divi_canvas_z_index, _divi_canvas_created_at;
 * - the front end only reads published canvases; the Visual Builder reads every status except the trash.
 * The post type keeps no revisions of its own, so this class switches them on for the request that writes.
 */
final class CanvasStore
{
    const TYPE = 'et_pb_canvas';
    const META_ID = '_divi_canvas_id';
    const META_PARENT = '_divi_canvas_parent_post_id';
    const META_CONTEXT = '_divi_canvas_parent_context';
    const META_APPEND = '_divi_canvas_append_to_main';
    const META_Z = '_divi_canvas_z_index';
    const META_CREATED = '_divi_canvas_created_at';
    /** Site-wide canvases (global, or owned by a Theme Builder layout) need the capability of the Theme Builder tools. */
    const SITE_CAP = 'manage_options';
    const STATUSES = ['publish', 'draft'];
    const LISTED_STATUSES = ['publish', 'draft', 'pending', 'private', 'future'];
    const APPEND = ['above', 'below'];
    const MAX_SCAN_POSTS = 50;
    const MAX_VERSIONS = 20;

    public static function available(): bool
    {
        return post_type_exists(self::TYPE);
    }

    /** @throws ToolException when this Divi has no canvases */
    public static function requireAvailable(): void
    {
        if (!self::available()) {
            throw new ToolException('This site\'s Divi does not register canvases (post type "et_pb_canvas"), so there are none to read or write. Canvases need a newer Divi 5.');
        }
    }

    /** Revisions for the canvas post type, for this request only: the restore path of every canvas write. */
    public static function enableRevisions(): void
    {
        if (!post_type_supports(self::TYPE, 'revisions')) {
            add_post_type_support(self::TYPE, 'revisions');
        }
    }

    /**
     * @return \WP_Post a canvas the connected user may read
     * @throws ToolException
     */
    public static function get(int $id, bool $allowTrashed = false): \WP_Post
    {
        self::requireAvailable();
        $post = $id > 0 ? get_post($id) : null;
        if (!$post || (string) $post->post_type !== self::TYPE) {
            throw new ToolException(sprintf('No canvas with canvas_post_id %d. Use list_canvases to find valid ids.', $id));
        }
        if ((string) $post->post_status === 'trash' && !$allowTrashed) {
            throw new ToolException(sprintf('Canvas %d is in the trash. restore_canvas brings it back.', $id));
        }
        $parent = self::parentId($post);
        if ($parent > 0 && !current_user_can('edit_post', $parent)) {
            throw new ToolException(sprintf('Canvas %d belongs to post %d, which the connected WordPress user may not edit.', $id, $parent));
        }
        return $post;
    }

    public static function parentId(\WP_Post $canvas): int
    {
        return (int) get_post_meta($canvas->ID, self::META_PARENT, true);
    }

    /** "local" (of one post), "context" (of an archive context) or "global". */
    public static function scope(\WP_Post $canvas): string
    {
        if (self::parentId($canvas) > 0) {
            return 'local';
        }
        return (string) get_post_meta($canvas->ID, self::META_CONTEXT, true) !== '' ? 'context' : 'global';
    }

    public static function canvasId(\WP_Post $canvas): string
    {
        return (string) get_post_meta($canvas->ID, self::META_ID, true);
    }

    /** "above", "below" or null. */
    public static function appendOf(\WP_Post $canvas): ?string
    {
        $value = get_post_meta($canvas->ID, self::META_APPEND, true);
        return is_string($value) && in_array($value, self::APPEND, true) ? $value : null;
    }

    /** @return array<string, mixed> the facts of a canvas, without its content */
    public static function describe(\WP_Post $canvas): array
    {
        $parent = self::parentId($canvas);
        $parentPost = $parent > 0 ? get_post($parent) : null;
        $z = get_post_meta($canvas->ID, self::META_Z, true);
        $content = (string) $canvas->post_content;
        return [
            'canvas_post_id' => (int) $canvas->ID,
            'canvas_id' => self::canvasId($canvas),
            'name' => (string) $canvas->post_title,
            'scope' => self::scope($canvas),
            'parent_post_id' => $parent > 0 ? $parent : null,
            'parent_title' => $parentPost ? (string) $parentPost->post_title : null,
            'parent_type' => $parentPost ? (string) $parentPost->post_type : null,
            'parent_status' => $parentPost ? (string) $parentPost->post_status : null,
            'parent_context' => self::scope($canvas) === 'context' ? (string) get_post_meta($canvas->ID, self::META_CONTEXT, true) : null,
            'append_to_main' => self::appendOf($canvas),
            'z_index' => is_scalar($z) && (string) $z !== '' ? (string) $z : null,
            'status' => (string) $canvas->post_status,
            'modified' => (string) $canvas->post_modified_gmt . ' UTC',
            'content_hash' => substr(sha1($content), 0, 10),
            'empty' => trim($content) === '',
        ];
    }

    /** Where visitors can see the canvas, in one sentence. */
    public static function visibility(array $facts): string
    {
        if ($facts['status'] !== 'publish') {
            return 'Not on the front end: Divi only shows published canvases (status is "' . $facts['status'] . '"). The Visual Builder still lists it.';
        }
        if ($facts['append_to_main'] !== null) {
            $where = $facts['scope'] === 'global' ? 'every page' : ($facts['scope'] === 'local' ? 'post ' . $facts['parent_post_id'] : 'its archive context');
            return sprintf('Appended %s the main content of %s.', $facts['append_to_main'], $where);
        }
        return 'Shown only where an interaction targets a module inside it or a Canvas Portal module points at it.';
    }

    /** True when a write to the canvas is visible to visitors at once. */
    public static function isLive(array $facts): bool
    {
        if ($facts['status'] !== 'publish' || $facts['append_to_main'] === null) {
            return false;
        }
        return $facts['scope'] !== 'local' || $facts['parent_status'] === 'publish';
    }

    /**
     * @param array{post_id?: int, scope?: string, include_trashed?: bool, per_page?: int, page?: int, search?: string} $filter
     * @return array{items: array, total: int, total_pages: int, page: int, per_page: int}
     */
    public static function query(array $filter): array
    {
        self::requireAvailable();
        $perPage = max(1, min(100, (int) ($filter['per_page'] ?? 20)));
        $page = max(1, (int) ($filter['page'] ?? 1));
        $postId = (int) ($filter['post_id'] ?? 0);
        $scope = (string) ($filter['scope'] ?? '');
        $scope = $scope === '' ? ($postId > 0 ? 'local' : 'all') : $scope;
        if (!in_array($scope, ['all', 'local', 'global'], true)) {
            throw new ToolException('"scope" must be "all", "local" or "global".');
        }
        $notExists = static function (string $key): array {
            return ['key' => $key, 'compare' => 'NOT EXISTS'];
        };
        $global = ['relation' => 'AND', $notExists(self::META_PARENT), $notExists(self::META_CONTEXT)];
        $local = $postId > 0 ? ['key' => self::META_PARENT, 'value' => (string) $postId] : ['key' => self::META_PARENT, 'compare' => 'EXISTS'];
        if ($scope === 'global') {
            $meta = $global;
        } elseif ($scope === 'local') {
            $meta = [$local];
        } else {
            $meta = $postId > 0 ? ['relation' => 'OR', $local, $global] : [];
        }
        $args = [
            'post_type' => self::TYPE,
            'post_status' => !empty($filter['include_trashed']) ? array_merge(self::LISTED_STATUSES, ['trash']) : self::LISTED_STATUSES,
            'posts_per_page' => $perPage,
            'paged' => $page,
            'orderby' => 'modified',
            'order' => 'DESC',
            'ignore_sticky_posts' => true,
        ];
        if ($meta !== []) {
            $args['meta_query'] = $meta;
        }
        $search = trim((string) ($filter['search'] ?? ''));
        if ($search !== '') {
            $args['s'] = $search;
        }
        $result = new \WP_Query($args);
        $items = [];
        $hidden = 0;
        foreach ($result->posts as $post) {
            $parent = self::parentId($post);
            if ($parent > 0 && !current_user_can('edit_post', $parent)) {
                $hidden++;
                continue;
            }
            $facts = self::describe($post);
            $facts['shown'] = self::visibility($facts);
            $items[] = $facts;
        }
        return [
            'items' => $items,
            'total' => max(0, (int) $result->found_posts - $hidden),
            'total_pages' => (int) $result->max_num_pages,
            'page' => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * The owner a new canvas would get, checked.
     *
     * @return array{parent: int, scope: string, owner: \WP_Post|null}
     * @throws ToolException
     */
    public static function owner(int $postId): array
    {
        if ($postId <= 0) {
            self::assertSiteCap('A global canvas can be shown on every page');
            return ['parent' => 0, 'scope' => 'global', 'owner' => null];
        }
        $post = get_post($postId);
        if (!$post) {
            throw new ToolException(sprintf('No post with ID %d. Use list_content to find valid IDs, or leave post_id out for a global canvas.', $postId));
        }
        if (!PageStore::isAllowedType((string) $post->post_type)) {
            throw new ToolException(sprintf('Post %d has type "%s", which cannot own a canvas here. Allowed: "%s".', $postId, (string) $post->post_type, implode('", "', PageStore::EDIT_TYPES)));
        }
        if ((string) $post->post_status === 'trash') {
            throw new ToolException(sprintf('Post %d is in the trash, so it cannot own a canvas.', $postId));
        }
        if (!current_user_can('edit_post', $postId)) {
            throw new ToolException(sprintf('You may not edit post %d, so it cannot get a canvas.', $postId));
        }
        if (in_array((string) $post->post_type, TemplateView::LAYOUT_TYPES, true)) {
            self::assertSiteCap('A canvas of a Theme Builder layout is shown on every page that uses the template');
        }
        return ['parent' => $postId, 'scope' => 'local', 'owner' => $post];
    }

    /** @throws ToolException unless the connected user may change this canvas */
    public static function assertWritable(\WP_Post $canvas, string $action): void
    {
        $scope = self::scope($canvas);
        if ($scope === 'context') {
            throw new ToolException(sprintf('Canvas %d belongs to an archive context ("%s"), which this plugin only reads. It cannot be %s here; use the Visual Builder on that archive.', $canvas->ID, (string) get_post_meta($canvas->ID, self::META_CONTEXT, true), $action));
        }
        if ($scope === 'global') {
            self::assertSiteCap('A global canvas can be shown on every page');
        } else {
            $parent = get_post(self::parentId($canvas));
            if ($parent && in_array((string) $parent->post_type, TemplateView::LAYOUT_TYPES, true)) {
                self::assertSiteCap('A canvas of a Theme Builder layout is shown on every page that uses the template');
            }
        }
        if (!current_user_can($action === 'trashed' ? 'delete_post' : 'edit_post', $canvas->ID)) {
            throw new ToolException(sprintf('The connected WordPress user may not %s canvas %d.', $action === 'trashed' ? 'delete' : 'edit', $canvas->ID));
        }
    }

    private static function assertSiteCap(string $why): void
    {
        if (!current_user_can(self::SITE_CAP)) {
            throw new ToolException(sprintf('%s, so changing it needs the "%s" capability, which the connected WordPress user lacks.', $why, self::SITE_CAP));
        }
    }

    /** The layout of a canvas; ToolException when it cannot be parsed completely and $forEdit. */
    public static function layout(\WP_Post $canvas, bool $forEdit = true): Layout
    {
        try {
            $layout = Layout::fromContent((string) $canvas->post_content);
        } catch (LayoutException $e) {
            throw new ToolException($e->getMessage());
        }
        if ($forEdit && !$layout->isComplete()) {
            throw new ToolException(sprintf('Canvas %d could not be parsed completely (%s), so it cannot be edited safely through this tool. Edit it in the Visual Builder instead.', $canvas->ID, (string) $layout->incompleteReason()));
        }
        return $layout;
    }

    /**
     * Creates a canvas post the way OffCanvasHooks::_save_local_canvas / _save_global_canvas do.
     *
     * @param array{name: string, status: string, parent: int, append: ?string, z_index: ?string} $spec
     * @return int the new post ID
     * @throws ToolException
     */
    public static function insert(array $spec, string $content): int
    {
        self::requireAvailable();
        $type = get_post_type_object(self::TYPE);
        if ($type === null || !current_user_can($type->cap->create_posts)) {
            throw new ToolException('The connected WordPress user may not create canvases.');
        }
        if ($spec['status'] === 'publish' && !current_user_can($type->cap->publish_posts)) {
            throw new ToolException('The connected WordPress user may not publish canvases. Use status "draft" instead.');
        }
        $meta = [
            self::META_ID => PresetShapes::uuid(),
            self::META_CREATED => gmdate('Y-m-d\TH:i:s.000\Z'),
            self::META_APPEND => $spec['append'] === null ? '' : $spec['append'],
            self::META_Z => $spec['z_index'] === null ? '' : $spec['z_index'],
        ];
        if ($spec['parent'] > 0) {
            $meta[self::META_PARENT] = (string) $spec['parent'];
        }
        $id = wp_insert_post(wp_slash([
            'post_type' => self::TYPE,
            'post_title' => $spec['name'],
            'post_status' => $spec['status'],
            'post_content' => $content,
            'meta_input' => $meta,
        ]), true);
        if (is_wp_error($id)) {
            throw new ToolException('WordPress could not create the canvas: ' . $id->get_error_message());
        }
        self::flushDivi($spec['parent'] > 0 ? $spec['parent'] : 'all');
        return (int) $id;
    }

    /** Sets or clears the append position and the z-index of a canvas. */
    public static function writeSettings(int $canvasPostId, ?string $append, bool $setAppend, ?string $zIndex, bool $setZ): void
    {
        if ($setAppend) {
            update_post_meta($canvasPostId, self::META_APPEND, $append === null ? '' : $append);
        }
        if ($setZ) {
            update_post_meta($canvasPostId, self::META_Z, $zIndex === null ? '' : $zIndex);
        }
    }

    /**
     * Drops Divi's cached styles and canvas lists for the owner of a changed canvas, as Divi does after it saves one.
     *
     * @param int|string $owner post ID, or "all" for a global canvas
     */
    public static function flushDivi($owner): void
    {
        try {
            if (class_exists('ET_Core_PageResource') && method_exists('ET_Core_PageResource', 'remove_static_resources')) {
                \ET_Core_PageResource::remove_static_resources($owner, 'all', true, 'dynamic', true);
            }
            $utils = 'ET\\Builder\\FrontEnd\\Assets\\DynamicAssetsUtils';
            if (class_exists($utils) && method_exists($utils, 'clear_canvas_ids_cache')) {
                $utils::clear_canvas_ids_cache($owner);
            }
        } catch (\Throwable $e) {
            // Divi's caches expire on their own
        }
    }

    /** @return int|string the owner flushDivi() expects */
    public static function ownerKey(\WP_Post $canvas)
    {
        $parent = self::parentId($canvas);
        return $parent > 0 ? $parent : 'all';
    }

    /**
     * What opens or shows a canvas: interactions that target a module inside it and Canvas Portal modules that point
     * at it. A local canvas is looked up on its own post, a global one in a bounded scan of stored content; the
     * canvas's own interactions (a close button, for example) are listed too.
     *
     * @return array{targets: array, opened_by: array, portals: array, truncated: bool}
     */
    public static function openers(\WP_Post $canvas, Layout $layout): array
    {
        global $wpdb;
        $targets = Interactions::targets($layout->roots());
        $targetIds = array_values(array_unique(array_values($targets)));
        $canvasId = self::canvasId($canvas);
        $parent = self::parentId($canvas);

        $postIds = [(int) $canvas->ID];
        $truncated = false;
        if ($parent > 0) {
            $postIds[] = $parent;
        } else {
            $like = [];
            foreach (array_slice($targetIds, 0, 20) as $id) {
                $like[] = '%' . $wpdb->esc_like(Interactions::TARGET_PREFIX . $id) . '%';
            }
            if ($canvasId !== '') {
                $like[] = '%' . $wpdb->esc_like($canvasId) . '%';
            }
            if ($like !== []) {
                $where = implode(' OR ', array_fill(0, count($like), 'post_content LIKE %s'));
                $found = (array) $wpdb->get_col($wpdb->prepare(
                    "SELECT ID FROM {$wpdb->posts} WHERE ({$where}) AND post_type NOT IN ('revision','attachment','nav_menu_item') AND post_status NOT IN ('trash','auto-draft') ORDER BY post_modified DESC LIMIT %d",
                    array_merge($like, [self::MAX_SCAN_POSTS + 1])
                ));
                if (count($found) > self::MAX_SCAN_POSTS) {
                    $truncated = true;
                    $found = array_slice($found, 0, self::MAX_SCAN_POSTS);
                }
                $postIds = array_merge($postIds, array_map('intval', $found));
            }
        }

        $openedBy = [];
        $portals = [];
        foreach (array_values(array_unique($postIds)) as $postId) {
            $post = $postId === (int) $canvas->ID ? $canvas : get_post($postId);
            if (!$post || !current_user_can('edit_post', $post->ID)) {
                continue;
            }
            try {
                $roots = $post === $canvas ? $layout->roots() : Layout::fromContent((string) $post->post_content)->roots();
            } catch (\Throwable $e) {
                continue;
            }
            $where = ['post_id' => (int) $post->ID, 'post_type' => (string) $post->post_type, 'title' => (string) $post->post_title, 'inside_canvas' => (string) $post->post_type === self::TYPE];
            foreach (Interactions::openers($roots, $targetIds) as $row) {
                $openedBy[] = $where + $row + ['target_path' => (string) array_search($row['target_id'], $targets, true)];
            }
            if ($canvasId !== '') {
                foreach (Interactions::portals($roots, $canvasId) as $path) {
                    $portals[] = $where + ['path' => $path];
                }
            }
        }
        $targetRows = [];
        foreach ($targets as $path => $id) {
            $targetRows[] = ['path' => (string) $path, 'target_id' => $id, 'module' => (string) $layout->find((string) $path)->name];
        }
        return ['targets' => $targetRows, 'opened_by' => $openedBy, 'portals' => $portals, 'truncated' => $truncated];
    }

    /** @return array<int, array<string, mixed>> the saved revisions of a canvas, newest first */
    public static function versions(\WP_Post $canvas): array
    {
        $items = [];
        $revisions = wp_get_post_revisions($canvas->ID, ['posts_per_page' => self::MAX_VERSIONS, 'check_enabled' => false]);
        foreach (array_slice(array_values((array) $revisions), 0, self::MAX_VERSIONS) as $revision) {
            $content = (string) $revision->post_content;
            $items[] = [
                'revision_id' => (int) $revision->ID,
                'date' => (string) $revision->post_date_gmt . ' UTC',
                'name' => (string) $revision->post_title,
                'content_hash' => substr(sha1($content), 0, 10),
                'is_current' => $content === (string) $canvas->post_content,
            ];
        }
        return $items;
    }
}
