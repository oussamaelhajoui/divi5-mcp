<?php
namespace Divi5Mcp\Admin;

/**
 * How strongly a plugin is protected. Pure.
 * - "locked": never deactivated, deleted or updated through the MCP (this plugin, Divi, plugins of the active theme).
 * - "security": security and login plugins; they can be deactivated or deleted with the normal confirmation, and the preview warns.
 */
final class PluginProtection
{
    const LOCKED = 'locked';
    const SECURITY = 'security';

    const SECURITY_SLUGS = [
        'wordfence', 'sg-security', 'wp-2fa', 'two-factor', 'better-wp-security', 'ithemes-security-pro',
        'solid-security', 'all-in-one-wp-security-and-firewall', 'all-in-one-wp-security',
        'limit-login-attempts-reloaded', 'really-simple-ssl', 'really-simple-ssl-pro',
    ];

    public static function slugOf(string $file): string
    {
        return strpos($file, '/') !== false ? substr($file, 0, (int) strpos($file, '/')) : basename($file, '.php');
    }

    /**
     * @param string[] $themeSlugs template and stylesheet of the active theme
     * @param string[] $extraSlugs from the divi5_mcp_protected_plugins filter
     */
    public static function level(string $file, string $selfFile, array $themeSlugs, array $extraSlugs = []): ?string
    {
        $slug = self::slugOf($file);
        if ($file === $selfFile || $slug === self::slugOf($selfFile) || $slug === 'divi-builder' || in_array($slug, $themeSlugs, true)) {
            return self::LOCKED;
        }
        if (in_array($slug, self::SECURITY_SLUGS, true) || in_array($slug, $extraSlugs, true) || in_array($file, $extraSlugs, true)) {
            return self::SECURITY;
        }
        return null;
    }

    public static function lockedReason(string $file, string $selfFile): string
    {
        $slug = self::slugOf($file);
        if ($file === $selfFile || $slug === self::slugOf($selfFile)) {
            return 'This MCP plugin';
        }
        if ($slug === 'divi-builder') {
            return 'The Divi Builder plugin';
        }
        return 'A plugin belonging to the active theme';
    }
}
