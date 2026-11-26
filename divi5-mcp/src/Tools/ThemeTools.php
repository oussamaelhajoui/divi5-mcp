<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\ThemeManager;

/** Theme updates, in the same group as the plugin tools ("plugins", off until an administrator switches it on). */
final class ThemeTools extends AbstractToolProvider
{
    public static function groups(): array
    {
        return [PluginTools::GROUP => false];
    }

    public static function register(ToolRegistry $registry): void
    {
        $registry->register(new Tool(
            'list_themes',
            'Lists installed themes: stylesheet (folder), name, version, parent, active, parent of the active child theme, auto-update, and an available update (new version, whether a download package is offered and why not). Lets WordPress run its own update check first (in the background, by its own timing, with the theme\'s admin update hooks loaded, so premium themes such as Divi keep their update entry); the update information is never cleared. Call before update_theme.',
            [],
            [],
            PluginTools::GROUP,
            Tool::RISK_READ,
            'update_themes',
            [ThemeManager::class, 'listThemes']
        ));
        $registry->register(new Tool(
            'update_theme',
            'Updates one installed theme to the version WordPress\'s update check offers, with WordPress\'s own theme upgrader (as wp-admin does; premium themes such as Divi through their licence). Advise a backup first. Updating a parent theme keeps the child theme. Failed installs are rolled back by WordPress; afterwards all caches (with Divi\'s static CSS) are purged and the site is checked (home page, login page, REST route); site_broken: true says what failed and what the owner can do. Refused with the reason when no update or no download package (missing licence key) is offered.',
            ['stylesheet' => ['type' => 'string', 'description' => 'Theme folder name from list_themes, e.g. "Divi".']],
            ['stylesheet'],
            PluginTools::GROUP,
            Tool::RISK_DANGEROUS,
            'update_themes',
            [ThemeManager::class, 'update'],
            [ThemeManager::class, 'previewUpdate']
        ));
    }
}
