<?php
namespace Divi5Mcp\Wp\OAuth;

/**
 * Connecting without an application password: this site is its own OAuth 2.1 authorization server for its MCP
 * endpoint. Called once from divi5-mcp.php while plugins load (the login filter must be in place before WordPress
 * decides who the current user is). Only hooks are added here; nothing runs until a request needs it.
 */
final class OAuthBoot
{
    public static function register(): void
    {
        BearerAuth::register();
        OAuthRoutes::register();
        // A deleted user's connections end with the account.
        add_action('deleted_user', [OAuthStore::class, 'revokeUser'], 10, 1);
        if (is_admin()) {
            ConsentScreen::register();
        }
    }
}
