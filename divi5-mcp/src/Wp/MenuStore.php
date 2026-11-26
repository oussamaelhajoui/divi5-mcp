<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Site\MenuTree;
use Divi5Mcp\Site\RingBuffer;

/** Classic nav menus: read, replace, delete and the snapshot history (option, 10 entries). */
final class MenuStore
{
    const HISTORY = 'divi5_mcp_menu_history';

    /** @return \WP_Term */
    public static function menu(int $id)
    {
        $menu = $id > 0 ? wp_get_nav_menu_object($id) : false;
        if (!$menu || is_wp_error($menu)) {
            throw new ToolException(sprintf('No menu with ID %d. list_menus shows the valid IDs.', $id));
        }
        return $menu;
    }

    /** @return array<int, array<string, mixed>> flat items of a menu (every status), in menu order */
    public static function flat(int $menuId): array
    {
        $posts = get_posts([
            'post_type' => 'nav_menu_item',
            'post_status' => 'any',
            'nopaging' => true,
            'orderby' => 'menu_order ID',
            'order' => 'ASC',
            'suppress_filters' => true,
            'tax_query' => [['taxonomy' => 'nav_menu', 'field' => 'term_id', 'terms' => [$menuId]]],
        ]);
        $out = [];
        foreach ($posts as $post) {
            $item = wp_setup_nav_menu_item($post);
            $db = (string) $item->type;
            $object = (string) $item->object;
            $type = 'other';
            if ($db === 'post_type' && in_array($object, ['page', 'post'], true)) {
                $type = $object;
            } elseif ($db === 'taxonomy' && $object === 'category') {
                $type = 'category';
            } elseif ($db === 'custom') {
                $type = 'custom';
            }
            $out[] = [
                'id' => (int) $post->ID,
                'parent' => (int) $item->menu_item_parent,
                'position' => (int) $item->menu_order,
                'type' => $type,
                'db_type' => $db,
                'object' => $object,
                'object_id' => $db === 'custom' ? 0 : (int) $item->object_id,
                'url' => $db === 'post_type' || $db === 'taxonomy' ? '' : (string) $item->url,
                'title' => (string) $post->post_title,
                'label' => (string) $item->title,
                'target' => (string) $item->target,
                'classes' => array_values(array_filter((array) $item->classes, 'strlen')),
                // Raw stored values (wp_setup_nav_menu_item trims the description for display).
                'description' => (string) $post->post_content,
                'attr_title' => (string) $post->post_excerpt,
                'xfn' => (string) get_post_meta($post->ID, '_menu_item_xfn', true),
                'status' => (string) $post->post_status,
            ];
        }
        return $out;
    }

    /** @return array<int, array<string, mixed>> tree for get_menu */
    public static function tree(int $menuId): array
    {
        $shape = static function (array $nodes) use (&$shape): array {
            $out = [];
            foreach ($nodes as $n) {
                $permalink = '';
                if ($n['db_type'] === 'post_type') {
                    $permalink = (string) get_permalink($n['object_id']);
                } elseif ($n['db_type'] === 'taxonomy') {
                    $link = get_term_link((int) $n['object_id'], $n['object']);
                    $permalink = is_string($link) ? $link : '';
                }
                $out[] = [
                    'id' => $n['id'],
                    'title' => $n['label'],
                    'type' => $n['type'],
                    'object' => $n['object'],
                    'object_id' => $n['object_id'],
                    'url' => $n['url'] !== '' ? $n['url'] : $permalink,
                    'parent' => $n['parent'],
                    'position' => $n['position'],
                    'target' => $n['target'],
                    'classes' => $n['classes'],
                    'description' => $n['description'],
                    'attr_title' => $n['attr_title'],
                    'xfn' => $n['xfn'],
                    'status' => $n['status'],
                    'children' => $shape($n['children']),
                ];
            }
            return $out;
        };
        return $shape(MenuTree::buildTree(self::flat($menuId)));
    }

    /** @return array<int, array<string, mixed>> nodes as stored in a snapshot (no ids) */
    private static function plain(array $tree): array
    {
        $out = [];
        foreach ($tree as $n) {
            $out[] = [
                'type' => $n['type'], 'db_type' => $n['db_type'], 'object' => $n['object'], 'object_id' => $n['object_id'],
                'url' => $n['url'], 'title' => $n['title'], 'target' => $n['target'], 'classes' => $n['classes'],
                'description' => $n['description'], 'attr_title' => $n['attr_title'], 'xfn' => $n['xfn'],
                'children' => self::plain($n['children']),
            ];
        }
        return $out;
    }

    /** @return array<string, int> location => menu id */
    public static function locations(): array
    {
        $l = get_nav_menu_locations();
        return is_array($l) ? array_map('intval', $l) : [];
    }

    /** @return string[] */
    public static function locationsOf(int $menuId): array
    {
        return array_keys(array_filter(self::locations(), static function (int $id) use ($menuId): bool {
            return $id === $menuId;
        }));
    }

    /** @param mixed $slugs @return string[] */
    public static function checkLocations($slugs): array
    {
        $registered = array_keys(get_registered_nav_menus());
        if (!is_array($slugs)) {
            throw new ToolException('"locations" must be a list of location slugs. Registered: ' . ($registered === [] ? '(none: the active theme registers no menu locations)' : implode(', ', $registered)) . '.');
        }
        $out = [];
        foreach ($slugs as $slug) {
            if (!is_string($slug) || !in_array($slug, $registered, true)) {
                throw new ToolException('Unknown menu location "' . (is_scalar($slug) ? (string) $slug : '?') . '". Registered by the active theme: ' . ($registered === [] ? '(none)' : implode(', ', $registered)) . '.');
            }
            $out[$slug] = $slug;
        }
        return array_values($out);
    }

    /**
     * @param array<int, array<string, mixed>> $tree
     * @param string[] $warnings
     * @return array<int, array<string, mixed>> the tree, with missing targets refused (strict) or dropped (lenient)
     */
    public static function validate(array $tree, bool $lenient, array &$warnings): array
    {
        $out = [];
        foreach ($tree as $n) {
            $problem = null;
            if ($n['db_type'] === 'custom' && sanitize_text_field((string) ($n['title'] ?? '')) === '') {
                $problem = 'a custom link needs a title with visible text (HTML tags are removed)';
            } elseif ($n['db_type'] === 'custom' && MenuTree::urlProblem((string) ($n['url'] ?? '')) !== null) {
                $problem = 'the link URL is not allowed (' . MenuTree::urlProblem((string) ($n['url'] ?? '')) . ')';
            } elseif ($n['db_type'] === 'post_type') {
                $post = get_post((int) $n['object_id']);
                if (!$post || $post->post_type !== $n['object']) {
                    $problem = sprintf('%s %d does not exist', $n['object'], $n['object_id']);
                } elseif ($post->post_status !== 'publish') {
                    $problem = sprintf('%s %d is not published (status %s)', $n['object'], $n['object_id'], $post->post_status);
                }
            } elseif ($n['db_type'] === 'taxonomy') {
                $term = get_term((int) $n['object_id'], (string) $n['object']);
                if (!$term || is_wp_error($term)) {
                    $problem = sprintf('%s %d does not exist', $n['object'], $n['object_id']);
                }
            }
            if ($problem !== null) {
                if (!$lenient) {
                    throw new ToolException('Menu item refused: ' . $problem . '. Only published pages/posts and existing categories can be linked.');
                }
                $warnings[] = 'Skipped an item while restoring: ' . $problem . '.';
                continue;
            }
            $n['children'] = self::validate($n['children'], $lenient, $warnings);
            $out[] = $n;
        }
        return $out;
    }

    /** @param array<int, array<string, mixed>> $tree @param string[] $warnings @return array{created: int, updated: int, deleted: int} */
    public static function replaceItems(int $menuId, array $tree, array &$warnings): array
    {
        $flat = self::flat($menuId);
        $existing = [];
        $byId = [];
        foreach ($flat as $f) {
            $existing[] = ['id' => $f['id'], 'key' => MenuTree::key($f)];
            $byId[(int) $f['id']] = $f;
        }
        $plan = MenuTree::plan($existing, $tree);
        $position = 0;
        $created = 0;
        $updated = 0;
        $walk = function (array $nodes, int $parentId, string $prefix) use (&$walk, &$position, &$created, &$updated, $menuId, $plan, $byId): void {
            foreach (array_values($nodes) as $i => $n) {
                $path = $prefix . $i;
                $id = isset($plan['matches'][$path]) ? (int) $plan['matches'][$path] : 0;
                // wp_update_nav_menu_item resets every field it is not given, so a field the caller did not pass is
                // filled with the stored value (update in place) or left empty (new item).
                $old = $id > 0 && isset($byId[$id]) ? $byId[$id] : [];
                $pick = static function (string $key, $default) use ($n, $old) {
                    if (isset($n[$key])) {
                        return $n[$key];
                    }
                    return isset($old[$key]) ? $old[$key] : $default;
                };
                $target = (string) $pick('target', '');
                $classes = $pick('classes', []);
                $classes = array_values(array_filter(array_map('sanitize_html_class', is_array($classes) ? $classes : [])));
                $xfn = array_values(array_filter(array_map('sanitize_html_class', explode(' ', (string) $pick('xfn', '')))));
                $data = [
                    'menu-item-type' => $n['db_type'],
                    'menu-item-object' => $n['object'],
                    'menu-item-object-id' => (int) $n['object_id'],
                    'menu-item-parent-id' => $parentId,
                    'menu-item-position' => ++$position,
                    'menu-item-title' => sanitize_text_field((string) $pick('title', '')),
                    'menu-item-url' => $n['db_type'] === 'custom' ? $n['url'] : '',
                    'menu-item-target' => $target === '_blank' ? '_blank' : '',
                    'menu-item-classes' => implode(' ', $classes),
                    'menu-item-description' => sanitize_textarea_field((string) $pick('description', '')),
                    'menu-item-attr-title' => sanitize_text_field((string) $pick('attr_title', '')),
                    'menu-item-xfn' => implode(' ', $xfn),
                    'menu-item-status' => 'publish',
                ];
                $saved = wp_update_nav_menu_item($menuId, $id, $data);
                if (is_wp_error($saved)) {
                    throw new ToolException('WordPress could not save a menu item: ' . $saved->get_error_message() . ' The previous menu can be put back with restore_menu.');
                }
                $id > 0 ? $updated++ : $created++;
                $walk($n['children'], (int) $saved, $path . '.');
            }
        };
        $walk($tree, 0, '');
        $deleted = 0;
        foreach ($plan['delete'] as $id) {
            if (wp_delete_post((int) $id, true)) {
                $deleted++;
            }
        }
        return ['created' => $created, 'updated' => $updated, 'deleted' => $deleted];
    }

    /** @param string[] $slugs @param array<string, int> $prior */
    private static function assign(int $menuId, array $slugs, array $prior = []): void
    {
        $locations = self::locations();
        foreach ($prior as $slug => $id) {
            if ((int) $id > 0 && wp_get_nav_menu_object((int) $id)) {
                $locations[$slug] = (int) $id;
            } else {
                unset($locations[$slug]);
            }
        }
        foreach ($slugs as $slug) {
            $locations[$slug] = $menuId;
        }
        set_theme_mod('nav_menu_locations', $locations);
    }

    /** @param array<int, array<string, mixed>> $items @param array<string, int> $prior */
    private static function record(string $action, int $menuId, string $name, array $items, array $prior, bool $created): void
    {
        $user = wp_get_current_user();
        $entry = [
            'time' => gmdate('c'),
            'user' => $user && $user->exists() ? (string) $user->user_login : '',
            'action' => $action,
            'menu_id' => $menuId,
            'name' => $name,
            'created' => $created,
            'items' => $items,
            'locations' => $prior,
        ];
        $h = get_option(self::HISTORY, []);
        update_option(self::HISTORY, RingBuffer::push(is_array($h) ? $h : [], $entry), false);
    }

    /** For writes outside this class (for example the TranslatePress switcher items): snapshot first, restore_menu undoes. */
    public static function snapshotBeforeWrite(string $action, int $menuId): void
    {
        self::snapshot($action, $menuId, []);
    }

    /** Snapshot of the menu as it is now. @param string[] $touch extra location slugs the write will touch */
    private static function snapshot(string $action, int $menuId, array $touch): void
    {
        $menu = self::menu($menuId);
        $slugs = array_values(array_unique(array_merge(self::locationsOf($menuId), $touch)));
        $current = self::locations();
        $prior = [];
        foreach ($slugs as $s) {
            $prior[$s] = isset($current[$s]) ? $current[$s] : 0;
        }
        self::record($action, $menuId, (string) $menu->name, self::plain(MenuTree::buildTree(self::flat($menuId))), $prior, false);
    }

    /**
     * @param array<int, array<string, mixed>>|null $tree
     * @param string[]|null $locations
     * @return array<string, mixed>
     */
    public static function save(?int $menuId, ?string $name, ?array $tree, ?array $locations): array
    {
        $warnings = [];
        if ($tree !== null) {
            $tree = self::validate($tree, false, $warnings);
        }
        $created = false;
        if ($menuId === null) {
            if ($name === null || $name === '') {
                throw new ToolException('"name" is required when no menu_id is given (a new menu is created).');
            }
            $new = wp_create_nav_menu($name);
            if (is_wp_error($new)) {
                throw new ToolException('The menu could not be created: ' . $new->get_error_message());
            }
            $menuId = (int) $new;
            $created = true;
            $current = self::locations();
            $prior = [];
            foreach ($locations ?? [] as $s) {
                $prior[$s] = isset($current[$s]) ? $current[$s] : 0;
            }
            self::record('create', $menuId, $name, [], $prior, true);
        } else {
            self::menu($menuId);
            self::snapshot('save_menu', $menuId, $locations ?? []);
            if ($name !== null && $name !== '') {
                $r = wp_update_nav_menu_object($menuId, ['menu-name' => $name]);
                if (is_wp_error($r)) {
                    throw new ToolException('The menu could not be renamed: ' . $r->get_error_message());
                }
            }
        }
        $counts = ['created' => 0, 'updated' => 0, 'deleted' => 0];
        if ($tree !== null) {
            $counts = self::replaceItems($menuId, $tree, $warnings);
        }
        if ($locations !== null) {
            $mine = self::locationsOf($menuId);
            $locs = self::locations();
            foreach ($mine as $s) {
                if (!in_array($s, $locations, true)) {
                    unset($locs[$s]);
                }
            }
            set_theme_mod('nav_menu_locations', $locs);
            self::assign($menuId, $locations);
        }
        $menu = self::menu($menuId);
        return [
            'menu_id' => $menuId,
            'name' => (string) $menu->name,
            'created_menu' => $created,
            'items' => $counts,
            'locations' => self::locationsOf($menuId),
            'tree' => self::tree($menuId),
            'warnings' => $warnings,
        ];
    }

    /** @return array<string, mixed> */
    public static function delete(int $menuId): array
    {
        self::menu($menuId);
        self::snapshot('delete_menu', $menuId, []);
        $r = wp_delete_nav_menu($menuId);
        if (!$r || is_wp_error($r)) {
            throw new ToolException('The menu could not be deleted.');
        }
        return ['deleted_menu_id' => $menuId, 'undo' => 'restore_menu {index: 0} recreates it (with a new ID).'];
    }

    /** @return array<int, array<string, mixed>> */
    public static function history(): array
    {
        $h = get_option(self::HISTORY, []);
        return is_array($h) ? array_values($h) : [];
    }

    /** @return array<string, mixed> */
    public static function restore(int $index): array
    {
        $entry = RingBuffer::get(self::history(), $index);
        if ($entry === null) {
            throw new ToolException(sprintf('No menu snapshot with index %d. list_menus shows the history (0 = newest, at most %d).', $index, RingBuffer::LIMIT));
        }
        $oldId = (int) $entry['menu_id'];
        $exists = $oldId > 0 && wp_get_nav_menu_object($oldId);
        $warnings = [];
        if (!empty($entry['created'])) {
            // Undo of a creation: the menu goes away.
            if ($exists) {
                self::snapshot('restore_menu', $oldId, array_keys((array) $entry['locations']));
                wp_delete_nav_menu($oldId);
            }
            self::assign(0, [], (array) $entry['locations']);
            return ['menu_id' => null, 'note' => 'The menu that was created by that write was removed again.', 'warnings' => $warnings];
        }
        if ($exists) {
            self::snapshot('restore_menu', $oldId, array_keys((array) $entry['locations']));
            $menuId = $oldId;
            $r = wp_update_nav_menu_object($menuId, ['menu-name' => (string) $entry['name']]);
            if (is_wp_error($r)) {
                $warnings[] = 'The name could not be restored: ' . $r->get_error_message();
            }
        } else {
            $new = wp_create_nav_menu((string) $entry['name']);
            if (is_wp_error($new)) {
                throw new ToolException('The menu could not be recreated: ' . $new->get_error_message());
            }
            $menuId = (int) $new;
        }
        $tree = self::validate(is_array($entry['items']) ? $entry['items'] : [], true, $warnings);
        $counts = self::replaceItems($menuId, $tree, $warnings);
        $prior = (array) $entry['locations'];
        $mine = [];
        foreach ($prior as $slug => $id) {
            if ((int) $id === $oldId) {
                $mine[] = (string) $slug;
                unset($prior[$slug]);
            }
        }
        self::assign($menuId, array_values(array_intersect($mine, array_keys(get_registered_nav_menus()))), $prior);
        return [
            'menu_id' => $menuId,
            'recreated' => !$exists,
            'name' => (string) self::menu($menuId)->name,
            'items' => $counts,
            'locations' => self::locationsOf($menuId),
            'tree' => self::tree($menuId),
            'warnings' => $warnings,
        ];
    }
}
