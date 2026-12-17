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
            'Installs a new version of THIS plugin (Divi 5 MCP). Without arguments it installs the newest published release, the same update wp-admin > Plugins offers: the site downloads the release zip itself and checks it against the checksum of the release; when the site is current it says so and changes nothing. This is the normal way when the user asks to update the plugin: no zip and no path are needed. With upload_id it installs a zip the user gives you instead: get_upload_link {"purpose": "plugin_update"}, upload the .zip with the returned command (max 20 MB), then update_self {"upload_id": ...}; that zip must contain only the folder divi5-mcp/ with divi5-mcp.php of this plugin and allowed file types. The preview shows current -> new version, the changelog of a release, file count, SHA-256 and the top-level entries, and the code is bound to that exact zip. Use it only when the user asks to update this plugin. After the swap the site is checked; on a failure the old version is put back (rolled_back: true). After a successful update, tell the user to reconnect the MCP client: the tools list is cached. A downgrade needs allow_downgrade: true.',
            [
                'upload_id' => ['type' => 'string', 'description' => 'Leave out to install the newest published release. Only for a zip of the user: the upload_id returned by the upload of that zip.'],
                'allow_downgrade' => ['type' => 'boolean', 'description' => 'Only with upload_id: allow installing an older version (default false).'],
            ],
            [],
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
