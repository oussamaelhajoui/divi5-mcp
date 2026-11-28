<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Wp\DiviSupport;
use Divi5Mcp\Wp\MediaProbe;
use Divi5Mcp\Wp\SiteProfile;
use Divi5Mcp\Wp\Settings;

final class SiteTools extends AbstractToolProvider
{
    public static function groups(): array
    {
        return ['site' => true];
    }

    public static function register(ToolRegistry $registry): void
    {
        $registry->register(new Tool(
            'site_info',
            'Returns WordPress, PHP, theme and Divi 5 details for this site, the connected user and which tool groups are enabled. Call this first.',
            [],
            [],
            'site',
            Tool::RISK_READ,
            'edit_posts',
            [self::class, 'siteInfo']
        ));

        $registry->register(new Tool(
            'get_site_profile',
            'Returns the brand, main keyword and service area of this site (brand_slug, and defaults_used when the brand falls back to the site name). Used to name media files and to guide SEO copy.',
            [],
            [],
            'site',
            Tool::RISK_READ,
            'edit_posts',
            [self::class, 'getSiteProfile']
        ));

        $registry->register(new Tool(
            'set_site_profile',
            'The brand, main keyword and service area of this site. Used to name media files and to guide SEO copy. Pass at least one field (text fields at most 80 characters); fields you leave out stay as they are.',
            [
                'brand' => ['type' => 'string', 'description' => 'Brand or company name.'],
                'primary_keyword' => ['type' => 'string', 'description' => 'The main search keyword of the site.'],
                'location' => ['type' => 'string', 'description' => 'City, region or service area.'],
                'brand_in_filenames' => ['type' => 'boolean', 'description' => 'Append the brand to imported media file names. Default false (use the brand only for logo and brand images).'],
            ],
            [],
            'site',
            Tool::RISK_WRITE,
            'manage_options',
            [self::class, 'setSiteProfile']
        ));
    }

    public static function getSiteProfile(array $args): array
    {
        return SiteProfile::resolved();
    }

    public static function setSiteProfile(array $args): array
    {
        $values = [];
        foreach (SiteProfile::FIELDS as $field) {
            if (!array_key_exists($field, $args) || $args[$field] === null) {
                continue;
            }
            if (!is_string($args[$field])) {
                throw new ToolException(sprintf('"%s" must be text.', $field));
            }
            $clean = sanitize_text_field($args[$field]);
            if (strlen($clean) > SiteProfile::MAX_LENGTH) {
                throw new ToolException(sprintf('"%s" is too long (%d characters); the maximum is %d.', $field, strlen($clean), SiteProfile::MAX_LENGTH));
            }
            $values[$field] = $clean;
        }
        if (array_key_exists(SiteProfile::FLAG, $args) && $args[SiteProfile::FLAG] !== null) {
            $flag = filter_var($args[SiteProfile::FLAG], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($flag === null) {
                throw new ToolException('"brand_in_filenames" must be true or false.');
            }
            $values[SiteProfile::FLAG] = $flag;
        }
        if (count($values) === 0) {
            throw new ToolException('Nothing to change: pass at least one of brand, primary_keyword, location or brand_in_filenames.');
        }
        return SiteProfile::save($values);
    }

    /** Revisions WordPress keeps for pages: -1 = unlimited, 0 = none; null when unknown. */
    public static function revisionsToKeep(): ?int
    {
        try {
            return (int) wp_revisions_to_keep(new \WP_Post((object) ['ID' => 0, 'post_type' => 'page']));
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** @return array<int, array{name: string, version: string, slug: string}> active plugins, no settings */
    public static function activePlugins(): array
    {
        try {
            if (!function_exists('get_plugins')) {
                require_once ABSPATH . 'wp-admin/includes/plugin.php';
            }
            $all = get_plugins();
            $active = (array) get_option('active_plugins', []);
            $out = [];
            foreach ($active as $file) {
                $file = (string) $file;
                if (!isset($all[$file])) {
                    continue;
                }
                $slug = strpos($file, '/') !== false ? substr($file, 0, strpos($file, '/')) : basename($file, '.php');
                $out[] = ['name' => (string) $all[$file]['Name'], 'version' => (string) $all[$file]['Version'], 'slug' => $slug];
            }
            return $out;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** Protected accounts (never changed or deleted through the MCP), by ID and login. */
    private static function protectedUsers(): array
    {
        try {
            return \Divi5Mcp\Wp\UserManager::protectedList();
        } catch (\Throwable $e) {
            return [];
        }
    }

    public static function siteInfo(array $args): array
    {
        $theme = wp_get_theme();
        $parent = $theme->parent();
        $user = wp_get_current_user();

        return [
            'plugin_version' => DIVI5_MCP_VERSION,
            'site_url' => home_url('/'),
            'wordpress_version' => get_bloginfo('version'),
            'php_version' => PHP_VERSION,
            'php' => [
                'display_errors' => (string) ini_get('display_errors'),
                'error_reporting' => (int) error_reporting(),
            ],
            'theme' => [
                'name' => $theme->get('Name'),
                'version' => $theme->get('Version'),
                'template' => $theme->get_template(),
                'parent_version' => $parent ? $parent->get('Version') : null,
            ],
            'divi' => [
                'divi5_module_api_present' => class_exists('ET\\Builder\\Packages\\ModuleLibrary\\ModuleRegistration'),
                'global_data_api_present' => class_exists('ET\\Builder\\Packages\\GlobalData\\GlobalData'),
                'et_builder_version' => defined('ET_BUILDER_VERSION') ? ET_BUILDER_VERSION : null,
                'et_core_version' => defined('ET_CORE_VERSION') ? ET_CORE_VERSION : null,
            ],
            'user' => [
                'login' => $user->user_login,
                'roles' => array_values((array) $user->roles),
                'protected' => true,
            ],
            'protected_users' => self::protectedUsers(),
            'breakpoints' => \Divi5Mcp\Wp\DiviBreakpoints::report(),
            'page_tools' => DiviSupport::status(),
            'media' => MediaProbe::info(),
            'revisions_to_keep' => self::revisionsToKeep(),
            'active_plugins' => self::activePlugins(),
            'siteground' => \Divi5Mcp\Wp\SiteGround\SiteGround::detect(),
            'site_code' => ['active_snippets' => \Divi5Mcp\Wp\SiteCodeService::activeCount()],
            'tool_groups' => Settings::groups(),
            'theme_updates' => Settings::groupEnabled('plugins')
                ? 'The plugins group is on: list_themes and update_theme update themes (Divi too) the way wp-admin does.'
                : 'Theme and plugin updates need the "plugins" tool group, which the owner switches on in Settings > Divi 5 MCP.',
        ];
    }
}
