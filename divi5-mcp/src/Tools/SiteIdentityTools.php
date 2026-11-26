<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Site\IconRules;
use Divi5Mcp\Wp\SiteIdentity;

/** Site title, tagline, site icon (favicon), logo and front page (group "site_settings"). */
final class SiteIdentityTools extends AbstractToolProvider
{
    public static function groups(): array
    {
        return ['site_settings' => true];
    }

    public static function guideSections(): array
    {
        return [[
            'id' => 'site_settings',
            'title' => '',
            'order' => 1210,
            'text' => "- Site identity and menus (tools get_site_identity, set_site_identity, set_front_page, restore_site_identity, list_menus, get_menu, save_menu, delete_menu, restore_menu): the site icon (favicon) must be a square raster image of at least 512x512 (not SVG); the logo may be an SVG from the media library. Import the image first (import_media), then pass its attachment_id. Divi may use its own logo option (divi_logo_url), and a header built in the Theme Builder uses the logo module there: check get_site_identity logo_in_use_note.\n"
                . "- Menus: save_menu replaces a menu's items with the tree you give (items {type: page|post|custom|category, object_id|url, title, children}); every write can be undone with restore_menu / restore_site_identity (last 10). Divi's menu module shows a WordPress menu by its ID; the header itself is built in the Theme Builder.\n\n",
        ]];
    }

    public static function register(ToolRegistry $registry): void
    {
        $registry->register(new Tool(
            'get_site_identity',
            'Reads the site title, tagline, site icon (favicon) and custom logo attachments with URLs, whether the theme supports a custom logo, the Divi logo option (URL only) with a note on which logo the active theme really uses, the front page settings, the permalink structure (read-only) and the snapshot history used by restore_site_identity (index 0 = newest). Call it before set_site_identity or set_front_page.',
            [],
            [],
            'site_settings',
            Tool::RISK_READ,
            'manage_options',
            [self::class, 'getSiteIdentity']
        ));
        $registry->register(new Tool(
            'set_site_identity',
            'Changes the site title, tagline, site icon, logo or Divi logo URL; fields you leave out stay as they are. site_icon_id: image attachment that is square and at least 512x512 pixels (WordPress requirement), SVG is not allowed, 0 removes it. logo_id: image attachment (SVG allowed when it is in the library), 0 removes it. divi_logo_url: a URL on this site, only when the Divi logo option exists or the theme has no custom-logo support. The previous values are snapshotted (last 10): use restore_site_identity. Import images first with import_media.',
            [
                'title' => ['type' => 'string', 'description' => 'Site title.'],
                'tagline' => ['type' => 'string', 'description' => 'Tagline (may be empty).'],
                'site_icon_id' => ['type' => 'integer', 'description' => 'Attachment ID of the site icon (favicon); 0 removes it.'],
                'logo_id' => ['type' => 'integer', 'description' => 'Attachment ID of the custom logo; 0 removes it.'],
                'divi_logo_url' => ['type' => 'string', 'description' => 'Same-site URL for the Divi theme logo option.'],
            ],
            [],
            'site_settings',
            Tool::RISK_WRITE,
            'manage_options',
            [self::class, 'setSiteIdentity']
        ));
        $registry->register(new Tool(
            'set_front_page',
            'Sets what the home page shows: mode "posts" (latest posts) or "page" (a static page: front_page_id, optionally posts_page_id for the blog page; 0 clears it). Pages must be published pages you may edit. The previous values are snapshotted; restore with restore_site_identity.',
            [
                'mode' => ['type' => 'string', 'enum' => ['posts', 'page'], 'description' => '"posts" or "page".'],
                'front_page_id' => ['type' => 'integer', 'description' => 'Page ID of the static front page (mode page).'],
                'posts_page_id' => ['type' => 'integer', 'description' => 'Page ID that lists the posts; 0 for none.'],
            ],
            ['mode'],
            'site_settings',
            Tool::RISK_WRITE,
            'manage_options',
            [self::class, 'setFrontPage']
        ));
        $registry->register(new Tool(
            'restore_site_identity',
            'Puts back the values a snapshot holds (the fields that write changed). index 0 is the newest entry in get_site_identity history. The restore is itself snapshotted, so it can be undone.',
            ['index' => ['type' => 'integer', 'description' => 'Snapshot index, 0 = newest.']],
            ['index'],
            'site_settings',
            Tool::RISK_WRITE,
            'manage_options',
            [self::class, 'restoreSiteIdentity']
        ));
    }

    public static function getSiteIdentity(array $args): array
    {
        return SiteIdentity::read();
    }

    public static function setSiteIdentity(array $args): array
    {
        $changes = [];
        if (array_key_exists('title', $args)) {
            $t = is_string($args['title']) ? sanitize_text_field($args['title']) : '';
            if ($t === '') {
                throw new ToolException('"title" must be a non-empty string.');
            }
            $changes['title'] = $t;
        }
        if (array_key_exists('tagline', $args)) {
            $changes['tagline'] = is_string($args['tagline']) ? sanitize_text_field($args['tagline']) : '';
        }
        if (array_key_exists('site_icon_id', $args)) {
            $id = is_numeric($args['site_icon_id']) ? (int) $args['site_icon_id'] : -1;
            if ($id < 0) {
                throw new ToolException('"site_icon_id" must be an attachment ID (0 removes the icon).');
            }
            if ($id > 0) {
                $a = SiteIdentity::attachment($id);
                if ($a === null) {
                    throw new ToolException(sprintf('Attachment %d does not exist. Use list_media or import_media first.', $id));
                }
                $problem = IconRules::iconProblem($a['mime'], $a['width'], $a['height']);
                if ($problem !== null) {
                    throw new ToolException($problem);
                }
            }
            $changes['site_icon'] = $id;
        }
        if (array_key_exists('logo_id', $args)) {
            $id = is_numeric($args['logo_id']) ? (int) $args['logo_id'] : -1;
            if ($id < 0) {
                throw new ToolException('"logo_id" must be an attachment ID (0 removes the logo).');
            }
            if ($id > 0) {
                $a = SiteIdentity::attachment($id);
                if ($a === null) {
                    throw new ToolException(sprintf('Attachment %d does not exist. Use list_media or import_media first.', $id));
                }
                $problem = IconRules::logoProblem($a['mime']);
                if ($problem !== null) {
                    throw new ToolException($problem);
                }
            }
            $changes['custom_logo'] = $id;
        }
        if (array_key_exists('divi_logo_url', $args)) {
            if (!function_exists('et_update_option')) {
                throw new ToolException('The Divi logo option cannot be set: Divi\'s et_update_option() is not available on this site.');
            }
            if (SiteIdentity::diviLogo() === '' && get_theme_support('custom-logo')) {
                throw new ToolException('The theme supports a custom logo and no Divi logo is set, so use "logo_id" instead of "divi_logo_url".');
            }
            $url = IconRules::sameSiteUrl(is_string($args['divi_logo_url']) ? $args['divi_logo_url'] : '', home_url('/'));
            if ($url === null) {
                throw new ToolException('"divi_logo_url" must be a URL on this site (for example the url that import_media returned).');
            }
            $changes['divi_logo'] = esc_url_raw($url);
        }
        if ($changes === []) {
            throw new ToolException('Pass at least one of title, tagline, site_icon_id, logo_id, divi_logo_url.');
        }
        SiteIdentity::apply('set_site_identity', $changes);
        $out = SiteIdentity::read();
        $out['changed'] = array_keys($changes);
        return $out;
    }

    public static function setFrontPage(array $args): array
    {
        $mode = isset($args['mode']) && is_string($args['mode']) ? $args['mode'] : '';
        if (!in_array($mode, ['posts', 'page'], true)) {
            throw new ToolException('"mode" must be "posts" or "page".');
        }
        $changes = ['show_on_front' => $mode];
        $front = null;
        if ($mode === 'page') {
            if (!isset($args['front_page_id'])) {
                throw new ToolException('mode "page" needs "front_page_id" (a published page).');
            }
            $front = SiteIdentity::pageId($args['front_page_id'], 'front_page_id');
            if ($front === 0) {
                throw new ToolException('mode "page" needs a real "front_page_id"; use mode "posts" for no static page.');
            }
            $changes['page_on_front'] = $front;
        }
        if (isset($args['posts_page_id'])) {
            $posts = SiteIdentity::pageId($args['posts_page_id'], 'posts_page_id');
            if ($posts > 0 && $posts === ($front !== null ? $front : (int) SiteIdentity::value('page_on_front'))) {
                throw new ToolException('"posts_page_id" and "front_page_id" must be different pages.');
            }
            $changes['page_for_posts'] = $posts;
        }
        SiteIdentity::apply('set_front_page', $changes);
        $out = SiteIdentity::read();
        $out['changed'] = array_keys($changes);
        return $out;
    }

    public static function restoreSiteIdentity(array $args): array
    {
        $index = isset($args['index']) && is_numeric($args['index']) ? (int) $args['index'] : -1;
        $warnings = [];
        $values = SiteIdentity::restore($index, $warnings);
        $out = SiteIdentity::read();
        $out['restored'] = array_keys($values);
        $out['warnings'] = $warnings;
        return $out;
    }
}
