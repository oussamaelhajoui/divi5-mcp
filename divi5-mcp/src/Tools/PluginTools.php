<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\PluginDirectory;
use Divi5Mcp\Wp\PluginManager;

/** Plugin management (group "plugins", off until an administrator switches it on). */
final class PluginTools extends AbstractToolProvider
{
    const GROUP = 'plugins';

    public static function groups(): array
    {
        return [self::GROUP => false];
    }

    public static function register(ToolRegistry $registry): void
    {
        $plugin = ['plugin' => ['type' => 'string', 'description' => 'Plugin slug (folder) or file, e.g. "hello-dolly" or "hello-dolly/hello.php" (list_plugins).']];

        $registry->register((new Tool(
            'list_plugins',
            'Lists installed plugins: name, slug, file, version, active, update available, auto-update and whether it is protected. Call this before any other plugin tool. Themes (Divi): list_themes / update_theme.',
            [],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'activate_plugins',
            [PluginManager::class, 'listPlugins']
        )));

        $registry->register(new Tool(
            'search_plugins',
            'Searches the WordPress.org plugin directory (10 per page): slug, name, short description, author, rating (stars) and number of ratings, active installs, last updated, tested up to, required WordPress/PHP, whether it is installed/active here, and "caution" (not updated for over 12 months, tested below this site\'s WordPress version, under 1,000 installs, or needs a newer PHP/WordPress than this site). Changes nothing. Recommend at most 3 candidates with reasons, let the user choose, then install_plugin.',
            [
                'query' => ['type' => 'string', 'description' => 'What the plugin should do, e.g. "contact form" (1-100 characters).'],
                'page' => ['type' => 'integer', 'description' => 'Result page, 1-20 (default 1).'],
            ],
            ['query'],
            self::GROUP,
            Tool::RISK_READ,
            'install_plugins',
            [PluginDirectory::class, 'search']
        ));

        $registry->register(new Tool(
            'get_plugin_info',
            'Details of one WordPress.org plugin by slug: the same fields as search_plugins plus its description and FAQ as plain text (shortened). Changes nothing. Use it to compare candidates before install_plugin.',
            ['slug' => ['type' => 'string', 'description' => 'WordPress.org slug from search_plugins, e.g. "hello-dolly".']],
            ['slug'],
            self::GROUP,
            Tool::RISK_READ,
            'install_plugins',
            [PluginDirectory::class, 'info']
        ));

        $registry->register((new Tool(
            'install_plugin',
            'Installs a plugin from the WordPress.org directory by slug (never from a URL or zip). It is not activated. Refused when the server would need FTP credentials.',
            ['slug' => ['type' => 'string', 'description' => 'WordPress.org slug, e.g. "hello-dolly".']],
            ['slug'],
            self::GROUP,
            Tool::RISK_DANGEROUS,
            'install_plugins',
            [PluginManager::class, 'install'],
            [PluginManager::class, 'previewInstall']
        )));

        $registry->register((new Tool(
            'activate_plugin',
            'Activates an installed plugin, then loads the home page and the REST route; on a 5xx error it deactivates the plugin again and reports that.',
            $plugin,
            ['plugin'],
            self::GROUP,
            Tool::RISK_DANGEROUS,
            'activate_plugins',
            [PluginManager::class, 'activate'],
            [PluginManager::class, 'previewActivate']
        )));

        $registry->register((new Tool(
            'deactivate_plugin',
            'Deactivates a plugin. This MCP plugin, the Divi Builder plugin and plugins of the active theme cannot be deactivated; deactivating a security or login plugin is allowed but its preview warns about it.',
            $plugin,
            ['plugin'],
            self::GROUP,
            Tool::RISK_DANGEROUS,
            'activate_plugins',
            [PluginManager::class, 'deactivate'],
            [PluginManager::class, 'previewDeactivate']
        )));

        $registry->register((new Tool(
            'update_plugin',
            'Updates a plugin to the newest version from WordPress.org (no rollback). An active plugin stays active and the site is checked afterwards. For a theme (Divi) use update_theme.',
            $plugin,
            ['plugin'],
            self::GROUP,
            Tool::RISK_DANGEROUS,
            'update_plugins',
            [PluginManager::class, 'update'],
            [PluginManager::class, 'previewUpdate']
        )));

        $registry->register((new Tool(
            'delete_plugin',
            'Deletes an INACTIVE plugin from the server, running its uninstall routine (its data may be removed for good). Protected plugins are refused.',
            $plugin,
            ['plugin'],
            self::GROUP,
            Tool::RISK_DANGEROUS,
            'delete_plugins',
            [PluginManager::class, 'delete'],
            [PluginManager::class, 'previewDelete']
        )));
    }
}
