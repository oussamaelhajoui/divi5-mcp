<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\SelfUpdate;

/** update_self / rollback_self (group "self_update", on by default; switch it off in Settings > Divi 5 MCP). */
final class SelfUpdateTools extends AbstractToolProvider
{
    const GROUP = 'self_update';

    public static function groups(): array
    {
        return [self::GROUP => true];
    }

    public static function register(ToolRegistry $registry): void
    {
        $registry->register((new Tool(
            'update_self',
            'Installs a new version of THIS plugin (Divi 5 MCP) from a zip the user gives you. Steps: get_upload_link {"purpose": "plugin_update"}, upload the .zip with the returned command (max 20 MB), then call update_self {"upload_id": ...}. The zip must contain only the folder divi5-mcp/ with divi5-mcp.php of this plugin and allowed file types; the preview shows current -> new version, file count, SHA-256 and the top-level entries, and the code is bound to that exact zip. Use it only when the user explicitly asks to update this plugin with their zip. After the swap the site is checked; on a failure the old version is put back (rolled_back: true). After a successful update, tell the user to reconnect the MCP client: the tools list is cached. A downgrade needs allow_downgrade: true.',
            [
                'upload_id' => ['type' => 'string', 'description' => 'The upload_id returned by the upload of the zip.'],
                'allow_downgrade' => ['type' => 'boolean', 'description' => 'Allow installing an older version (default false).'],
            ],
            ['upload_id'],
            self::GROUP,
            Tool::RISK_DANGEROUS,
            'update_plugins',
            [SelfUpdate::class, 'update'],
            [SelfUpdate::class, 'preview']
        ))->withConfirmationBinding([SelfUpdate::class, 'binding']));

        $registry->register((new Tool(
            'rollback_self',
            'Puts back the previous version of THIS plugin that update_self kept (the current version becomes the kept one). The site is checked afterwards; on a failure the current version stays. Use it only when the user asks, for example after an update caused problems. Afterwards tell the user to reconnect the MCP client: the tools list is cached.',
            [],
            [],
            self::GROUP,
            Tool::RISK_DANGEROUS,
            'update_plugins',
            [SelfUpdate::class, 'rollback'],
            [SelfUpdate::class, 'previewRollback']
        ))->withConfirmationBinding([SelfUpdate::class, 'rollbackBinding']));
    }
}
