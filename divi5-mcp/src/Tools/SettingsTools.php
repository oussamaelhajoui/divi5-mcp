<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Admin\Previews;
use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\SiteSettings;

/** Site settings from an allow-list (group "settings", off until an administrator switches it on). */
final class SettingsTools extends AbstractToolProvider
{
    const GROUP = 'settings';

    public static function groups(): array
    {
        return [self::GROUP => false];
    }

    public static function register(ToolRegistry $registry): void
    {
        $registry->register(new Tool(
            'get_settings',
            'Returns the site settings the MCP may change (title, tagline, time zone, formats, language, reading, comments, search-engine visibility, permalinks, site address "home", front page) and the list of settings snapshots for restore_settings. Call this before update_settings.',
            [],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [self::class, 'getSettings']
        ));

        $registry->register((new Tool(
            'update_settings',
            'Changes allow-listed site settings; pass only the options to change. Other options (siteurl, admin_email, users_can_register, default_role, roles, anything else) are refused. The old values become settings snapshot 0 (restore_settings). "home" must be an https URL: a wrong value makes the site unreachable. Call get_settings first.',
            [
                'blogname' => ['type' => 'string', 'description' => 'Site title.'],
                'blogdescription' => ['type' => 'string', 'description' => 'Tagline.'],
                'timezone_string' => ['type' => 'string', 'description' => 'Time zone name, e.g. Europe/Amsterdam.'],
                'date_format' => ['type' => 'string', 'description' => 'PHP date format, e.g. j F Y.'],
                'time_format' => ['type' => 'string', 'description' => 'PHP time format, e.g. H:i.'],
                'start_of_week' => ['type' => 'integer', 'description' => '0 = Sunday ... 6 = Saturday.'],
                'WPLANG' => ['type' => 'string', 'description' => 'Installed language code such as nl_NL; "" = English.'],
                'posts_per_page' => ['type' => 'integer', 'description' => 'Posts per blog page, 1-100.'],
                'default_comment_status' => ['type' => 'string', 'enum' => ['open', 'closed']],
                'comment_moderation' => ['type' => 'boolean', 'description' => 'Hold every comment for approval.'],
                'blog_public' => ['type' => 'boolean', 'description' => 'false asks search engines not to index the site.'],
                'permalink_structure' => ['type' => 'string', 'description' => 'e.g. /%postname%/ ; "" = plain links. Every URL changes.'],
                'home' => ['type' => 'string', 'description' => 'Site address (https URL). Redirects every visitor; a wrong value makes the site unreachable.'],
                'show_on_front' => ['type' => 'string', 'enum' => ['posts', 'page']],
                'page_on_front' => ['type' => 'integer', 'description' => 'ID of the published page used as front page (0 = none).'],
                'page_for_posts' => ['type' => 'integer', 'description' => 'ID of the published page used for posts (0 = none).'],
            ],
            [],
            self::GROUP,
            Tool::RISK_DANGEROUS,
            'manage_options',
            [self::class, 'updateSettings'],
            [self::class, 'previewUpdate']
        )));

        $registry->register((new Tool(
            'restore_settings',
            'Puts back the setting values of a snapshot (0 = newest; get_settings lists them). The current values become a new snapshot first.',
            ['index' => ['type' => 'integer', 'description' => 'Snapshot index from get_settings.']],
            ['index'],
            self::GROUP,
            Tool::RISK_DANGEROUS,
            'manage_options',
            [self::class, 'restoreSettings'],
            [self::class, 'previewRestore']
        )));
    }

    public static function guideSections(): array
    {
        return [[
            'id' => 'site_admin',
            'title' => 'Site administration (plugins, users, settings)',
            'order' => 9500,
            'text' => 'The groups plugins, users and settings are off until an administrator enables them in Settings > Divi 5 MCP. Their changing tools are dangerous and use a two-step confirmation: the first call returns a preview and a confirmation_code and changes nothing. Show the preview to the user and wait for their go-ahead in the chat; then repeat the call with exactly the same arguments plus the code (single use, 10 minutes). The code is a second step against accidental changes. At most 20 dangerous calls per hour. Fixed limits: protected accounts (your own account, the user with the site\'s administration e-mail, and accounts chosen under Protected accounts in Settings > Divi 5 MCP; list_users shows protected: true) are never deleted, demoted or edited; every other user, administrators included, may be changed or deleted, and the preview says so in capitals for administrators; this plugin, Divi and the active theme are protected; a site-manager role (administrator, or any role that can manage users, plugins, settings or code) shows THIS GRANTS FULL CONTROL OF THE SITE in its preview: show that to the user; a new administrator always gets WordPress\'s set-password e-mail; passwords are never shown or set. The confirmation protects against accidents and simple manipulation, not against a compromised agent: an AI on an administrator account can still place scripts in page content. Recommend a dedicated account for the AI and a regular look at the audit log.',
        ]];
    }

    public static function getSettings(array $args): array
    {
        return ['settings' => SiteSettings::current(), 'snapshots' => SiteSettings::snapshotList()];
    }

    public static function previewUpdate(array $args): array
    {
        return Previews::settingsChange(SiteSettings::plan($args));
    }

    public static function updateSettings(array $args): array
    {
        return SiteSettings::apply(SiteSettings::plan($args), 'update_settings');
    }

    private static function index(array $args): int
    {
        if (!isset($args['index']) || !is_int($args['index']) || $args['index'] < 0) {
            throw new ToolException('"index" must be a snapshot number from get_settings (0 = newest).');
        }
        return $args['index'];
    }

    public static function previewRestore(array $args): array
    {
        $index = self::index($args);
        $plan = SiteSettings::restorePlan($index);
        return Previews::settingsRestore(
            $index,
            gmdate('Y-m-d H:i', (int) ($plan['entry']['time'] ?? 0)) . ' UTC',
            (string) ($plan['entry']['user_login'] ?? ''),
            $plan['changes']
        );
    }

    public static function restoreSettings(array $args): array
    {
        return SiteSettings::restore(self::index($args));
    }
}
