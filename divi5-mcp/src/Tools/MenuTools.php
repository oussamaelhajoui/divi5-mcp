<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Site\MenuTree;
use Divi5Mcp\Wp\MenuStore;

/** Classic WordPress menus (group "site_settings"). */
final class MenuTools extends AbstractToolProvider
{
    public static function groups(): array
    {
        return ['site_settings' => true];
    }

    public static function register(ToolRegistry $registry): void
    {
        $menuId = ['type' => 'integer', 'description' => 'Menu ID from list_menus.'];
        $index = ['type' => 'integer', 'description' => 'Snapshot index from list_menus history, 0 = newest.'];

        $registry->register(new Tool(
            'list_menus',
            'Lists the WordPress menus (id, name, item count, assigned locations), the menu locations the active theme registers, and the snapshot history used by restore_menu. Divi\'s menu module shows a WordPress menu by its ID; the header itself is built in the Theme Builder. Call it first.',
            [],
            [],
            'site_settings',
            Tool::RISK_READ,
            'edit_theme_options',
            [self::class, 'listMenus']
        ));
        $registry->register(new Tool(
            'get_menu',
            'Reads a menu as a tree: per item id, title, type (page, post, custom, category, other), object_id, url, parent, position, target, classes, description, attr_title, xfn and children.',
            ['menu_id' => $menuId],
            ['menu_id'],
            'site_settings',
            Tool::RISK_READ,
            'edit_theme_options',
            [self::class, 'getMenu']
        ));
        $registry->register(new Tool(
            'save_menu',
            'Creates a menu (no menu_id; "name" required) or replaces the items of an existing one with the given tree: items {type: page|post|custom|category, object_id (page/post/category), url + title (custom: http(s), "/relative", "#anchor", mailto:, tel:), optional title, target "_blank", classes, description, attr_title (tooltip), xfn (link relationship words), children: [...]} (up to 5 levels, 200 items; URLs may not contain backslashes, spaces or control characters). Existing items that match (same type and object or URL) are updated in place and keep every field you do not pass (title, target, classes, description, attr_title, xfn), missing ones are created, extra ones deleted; all are published. Pages and posts must exist and be published. "locations" (slugs from list_menus) assigns the menu to exactly those locations; omit to leave them. "name" renames. The previous menu is snapshotted (last 10): restore_menu.',
            [
                'menu_id' => ['type' => 'integer', 'description' => 'Existing menu to change; omit to create a new one.'],
                'name' => ['type' => 'string', 'description' => 'Menu name (required for a new menu).'],
                'items' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'The complete item tree. Omit to leave the items alone.'],
                'locations' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Location slugs this menu is assigned to.'],
            ],
            [],
            'site_settings',
            Tool::RISK_WRITE,
            'edit_theme_options',
            [self::class, 'saveMenu']
        ));
        $registry->register(new Tool(
            'delete_menu',
            'Deletes a menu (snapshotted first; restore_menu {index: 0} recreates it with a new ID).',
            ['menu_id' => $menuId],
            ['menu_id'],
            'site_settings',
            Tool::RISK_WRITE,
            'edit_theme_options',
            [self::class, 'deleteMenu']
        ));
        $registry->register(new Tool(
            'restore_menu',
            'Puts a menu back as a snapshot holds it (name, items, locations); recreates it when it was deleted; undoes a creation by removing the menu. Itself snapshotted.',
            ['index' => $index],
            ['index'],
            'site_settings',
            Tool::RISK_WRITE,
            'edit_theme_options',
            [self::class, 'restoreMenu']
        ));
    }

    public static function listMenus(array $args): array
    {
        $menus = [];
        foreach (wp_get_nav_menus() as $m) {
            $menus[] = ['id' => (int) $m->term_id, 'name' => (string) $m->name, 'items' => (int) $m->count, 'locations' => MenuStore::locationsOf((int) $m->term_id)];
        }
        $registered = [];
        foreach (get_registered_nav_menus() as $slug => $label) {
            $registered[(string) $slug] = (string) $label;
        }
        return [
            'menus' => $menus,
            'registered_locations' => $registered === [] ? new \stdClass() : $registered,
            'history' => array_map(static function (array $e): array {
                return ['time' => $e['time'] ?? '', 'user' => $e['user'] ?? '', 'action' => $e['action'] ?? '', 'menu_id' => $e['menu_id'] ?? 0, 'name' => $e['name'] ?? ''];
            }, MenuStore::history()),
            'note' => 'Divi\'s menu module shows a WordPress menu by its ID; the header itself is built in the Theme Builder. Block themes use navigation posts instead of these classic menus (unverified).',
        ];
    }

    public static function getMenu(array $args): array
    {
        $id = isset($args['menu_id']) && is_numeric($args['menu_id']) ? (int) $args['menu_id'] : 0;
        $menu = MenuStore::menu($id);
        return ['menu_id' => $id, 'name' => (string) $menu->name, 'locations' => MenuStore::locationsOf($id), 'items' => MenuStore::tree($id)];
    }

    public static function saveMenu(array $args): array
    {
        $id = isset($args['menu_id']) && is_numeric($args['menu_id']) ? (int) $args['menu_id'] : null;
        $name = isset($args['name']) && is_string($args['name']) ? sanitize_text_field($args['name']) : null;
        $tree = null;
        if (array_key_exists('items', $args)) {
            try {
                $tree = MenuTree::fromSpec($args['items']);
            } catch (\InvalidArgumentException $e) {
                throw new ToolException($e->getMessage());
            }
        }
        $locations = array_key_exists('locations', $args) ? MenuStore::checkLocations($args['locations']) : null;
        if ($id === null && $tree === null) {
            $tree = [];
        }
        return MenuStore::save($id, $name, $tree, $locations);
    }

    public static function deleteMenu(array $args): array
    {
        return MenuStore::delete(isset($args['menu_id']) && is_numeric($args['menu_id']) ? (int) $args['menu_id'] : 0);
    }

    public static function restoreMenu(array $args): array
    {
        return MenuStore::restore(isset($args['index']) && is_numeric($args['index']) ? (int) $args['index'] : -1);
    }
}
