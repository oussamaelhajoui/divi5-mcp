<?php
/**
 * Plugin Name: Divi 5 MCP
 * Description: Lets your AI assistant (Claude, ChatGPT, Codex, Cursor) build, design and manage this Divi 5 site through the Model Context Protocol. Connect it under Settings > Divi 5 MCP.
 * Plugin URI: https://github.com/oussamaelhajoui/divi5-mcp
 * Version: 0.14.5
 * Author: oussamaelhajoui
 * Author URI: https://oussamaelhajoui.nl
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * License: MIT with Commons Clause (see LICENSE.txt)
 */

if (!defined('ABSPATH')) {
    exit;
}

define('DIVI5_MCP_VERSION', '0.14.5');

spl_autoload_register(function ($class) {
    $prefix = 'Divi5Mcp\\';
    if (strpos($class, $prefix) !== 0) {
        return;
    }
    $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

// Hardening switches (apply_hardening): one autoloaded option read; nothing else while they are all off.
\Divi5Mcp\Wp\Hardening::boot();

// Preview links: costs nothing unless the query variable is in the URL.
if (isset($_GET['divi5_mcp_preview'])) {
    add_action('init', ['Divi5Mcp\\Wp\\PreviewLink', 'boot'], 1);
}

// The background update check of list_themes/update_theme/update_plugin: must run before the theme loads (UpdateCheck).
if (isset($_GET['divi5_mcp_update_check'])) {
    \Divi5Mcp\Wp\UpdateCheck::boot();
}

// Cache purging after writes, structured data output and other front-end features.
add_action('plugins_loaded', ['Divi5Mcp\\Wp\\FeatureBoot', 'boot'], 20);

// Update notices and one-click (or automatic) updates through WordPress's own updater: filters only, no request of their own.
\Divi5Mcp\Wp\Updater::register();

// Connecting without an application password (OAuth): hooks only. The login filter must exist before the user is determined.
\Divi5Mcp\Wp\OAuth\OAuthBoot::register();

register_activation_hook(__FILE__, ['Divi5Mcp\\Wp\\AuditLog', 'install']);

if (is_admin()) {
    \Divi5Mcp\Wp\AdminPage::boot();
}

add_action('rest_api_init', function () {
    (new \Divi5Mcp\Wp\RestController())->register();
});
