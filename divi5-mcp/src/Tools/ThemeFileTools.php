<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\ChildThemeFiles;

/** functions.php and style.css of the active child theme (group "theme_files", OFF by default). */
final class ThemeFileTools extends AbstractToolProvider
{
    const GROUP = 'theme_files';

    public static function groups(): array
    {
        return [self::GROUP => false];
    }

    public static function guideSections(): array
    {
        if (!\Divi5Mcp\Wp\Settings::groupEnabled(self::GROUP)) {
            return [];
        }
        return [[
            'id' => 'theme_files',
            'title' => 'Child theme files',
            'order' => 1260,
            'text' => "Editing functions.php and style.css of the active child theme (group theme_files, off unless the owner switched it on). Prefer set_site_code for head/footer tags and set_page_css or the design system for styles; use functions.php only for real PHP hooks.\n"
                . "- get_child_theme_file {file} returns content and sha256. update_child_theme_file {file, content | append | replace {search, replace}, expected_sha256} is a dangerous tool: show the diff and the warning to the user and wait for their go-ahead.\n"
                . "- functions.php is syntax-checked before writing; after writing the home page, wp-login.php and the plugin health route are loaded, and a fatal error puts the previous file back automatically (rolled_back: true with the reason). Never add a closing ?> at the end.\n"
                . "- style.css must keep its header (Theme Name, Template). list_child_theme_file_versions and restore_child_theme_file {file, index} (dangerous too: show its diff) undo a change. Without an active child theme these tools refuse: never edit the parent theme.\n",
        ]];
    }

    public static function register(ToolRegistry $registry): void
    {
        $registry->register(new Tool(
            'get_child_theme_file',
            'Reads functions.php or style.css of the ACTIVE CHILD theme: content, bytes and sha256 (pass it as expected_sha256 to update_child_theme_file). Refuses when no child theme is active (parent theme files are never edited; use set_site_code instead).',
            ['file' => ['type' => 'string', 'enum' => ['functions.php', 'style.css']]],
            ['file'],
            self::GROUP,
            Tool::RISK_READ,
            'edit_themes',
            [ChildThemeFiles::class, 'get']
        ));
        $registry->register((new Tool(
            'update_child_theme_file',
            'Writes functions.php or style.css of the active child theme. Pass exactly one of content (whole file), append (added at the end) or replace {search, replace} (search must occur once), plus expected_sha256 from get_child_theme_file. functions.php is arbitrary PHP that runs on every request: it is syntax-checked first (refused with the line number), written atomically, then the home page, wp-login.php and the plugin health route are loaded; on a 5xx, a fatal error or no answer the previous file is restored automatically (rolled_back: true). style.css must keep its Theme Name and Template header; the cache is purged site-wide. The previous file is kept as a version (restore_child_theme_file). The preview shows a unified diff.',
            [
                'file' => ['type' => 'string', 'enum' => ['functions.php', 'style.css']],
                'content' => ['type' => 'string', 'description' => 'The whole new file.'],
                'append' => ['type' => 'string', 'description' => 'Text added at the end of the file (functions.php: PHP code without <?php).'],
                'replace' => ['type' => 'object', 'properties' => ['search' => ['type' => 'string'], 'replace' => ['type' => 'string']], 'description' => '{search: exact text that occurs once, replace: new text}.'],
                'expected_sha256' => ['type' => 'string', 'description' => 'sha256 from get_child_theme_file ("" when the file does not exist yet).'],
            ],
            ['file', 'expected_sha256'],
            self::GROUP,
            Tool::RISK_DANGEROUS,
            'edit_themes',
            [ChildThemeFiles::class, 'update'],
            [ChildThemeFiles::class, 'preview']
        ))->withConfirmationBinding([ChildThemeFiles::class, 'binding']));
        $registry->register(new Tool(
            'list_child_theme_file_versions',
            'Lists the kept versions (the file before each write, 20 per file, stored outside the theme folder) of functions.php and style.css of the active child theme.',
            ['file' => ['type' => 'string', 'enum' => ['functions.php', 'style.css'], 'description' => 'Optional: only this file.']],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'edit_themes',
            [ChildThemeFiles::class, 'listVersions']
        ));
        // Dangerous for both files: a restore of functions.php writes arbitrary PHP, and one tool has one risk level.
        $registry->register((new Tool(
            'restore_child_theme_file',
            'Puts a kept version of functions.php or style.css back (index 0 = the file before the last write). The preview shows the unified diff from the current file to the version. The current file becomes a new version first; functions.php gets the same syntax check, health check and automatic rollback as update_child_theme_file.',
            [
                'file' => ['type' => 'string', 'enum' => ['functions.php', 'style.css']],
                'index' => ['type' => 'integer'],
            ],
            ['file', 'index'],
            self::GROUP,
            Tool::RISK_DANGEROUS,
            'edit_themes',
            [ChildThemeFiles::class, 'restore'],
            [ChildThemeFiles::class, 'restorePreview']
        ))->withConfirmationBinding([ChildThemeFiles::class, 'restoreBinding']));
    }
}
