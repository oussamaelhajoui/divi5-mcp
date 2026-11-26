<?php
namespace Divi5Mcp\Wp;

/**
 * Refreshes WordPress's update information (the update_themes and update_plugins site transients) without losing the
 * entries that premium themes and plugins inject only in wp-admin or cron context (the Elegant Themes updater of Divi,
 * for example, hooks pre_set_site_transient_update_themes only there).
 *
 * The MCP request (REST) never deletes or rewrites either transient: an update check made there would run without
 * those hooks and drop their entries. Instead it sends ONE anonymous loopback request to admin-ajax.php (is_admin()
 * is true there) carrying a one-time token; this plugin defines DOING_CRON for that request before the theme loads,
 * so the theme and plugins load their update code as they do for WordPress's own update-check cron. That request calls
 * wp_update_plugins() and wp_update_themes(), which decide by their own timing whether to ask the update servers.
 * When the loopback fails, nothing is refreshed and the tools report what WordPress last knew.
 */
final class UpdateCheck
{
    const PARAM = 'divi5_mcp_update_check';
    const ACTION = 'divi5_mcp_update_check';
    const OPTION = 'divi5_mcp_update_check_token';

    /** Called from the main plugin file, before the theme loads, when the parameter is in the URL. Never throws. */
    public static function boot(): void
    {
        try {
            if (!self::valid()) {
                return;
            }
            if (!defined('DOING_CRON')) {
                define('DOING_CRON', true);
            }
            add_action('wp_ajax_nopriv_' . self::ACTION, [self::class, 'run']);
            add_action('wp_ajax_' . self::ACTION, [self::class, 'run']);
        } catch (\Throwable $e) {
            // never break a request
        }
    }

    private static function valid(): bool
    {
        $token = isset($_GET[self::PARAM]) && is_string($_GET[self::PARAM]) ? (string) $_GET[self::PARAM] : '';
        if (preg_match('/^[0-9a-f]{32}$/', $token) !== 1) {
            return false;
        }
        $stored = get_option(self::OPTION, null);
        return is_array($stored) && isset($stored['hash'], $stored['expires']) && (int) $stored['expires'] >= time()
            && hash_equals((string) $stored['hash'], hash('sha256', $token));
    }

    /** The loopback request: WordPress's own checks, with the admin and cron update hooks of theme and plugins loaded. */
    public static function run(): void
    {
        if (!self::valid()) {
            wp_send_json(['ok' => false], 403);
        }
        delete_option(self::OPTION); // single use
        foreach (['update.php', 'theme.php', 'plugin.php'] as $file) {
            require_once ABSPATH . 'wp-admin/includes/' . $file;
        }
        wp_update_plugins();
        wp_update_themes();
        wp_send_json(['ok' => true, 'themes_checked' => self::lastChecked('update_themes'), 'plugins_checked' => self::lastChecked('update_plugins')]);
    }

    public static function lastChecked(string $transient): int
    {
        $t = get_site_transient($transient);
        return is_object($t) && isset($t->last_checked) ? (int) $t->last_checked : 0;
    }

    /**
     * Runs the loopback and drops this process's cached copies of the two transients, so the caller reads what the
     * loopback stored. Deletes nothing in the database.
     *
     * @return array{refreshed: bool, note: string}
     */
    public static function refresh(string $transient): array
    {
        $token = bin2hex(random_bytes(16));
        update_option(self::OPTION, ['hash' => hash('sha256', $token), 'expires' => time() + 60], false);
        $r = Loopback::request('GET', add_query_arg([self::PARAM => $token, 'action' => self::ACTION], admin_url('admin-ajax.php')), 30);
        delete_option(self::OPTION);
        $answer = json_decode((string) ($r['body'] ?? ''), true);
        foreach (['update_themes', 'update_plugins'] as $t) {
            wp_cache_delete('_site_transient_' . $t, 'options');
            wp_cache_delete((function_exists('get_current_network_id') ? get_current_network_id() : 1) . ':_site_transient_' . $t, 'site-options');
        }
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
        $last = self::lastChecked($transient);
        $when = $last > 0 ? gmdate('Y-m-d H:i', $last) . ' UTC' : 'never';
        if (is_array($answer) && !empty($answer['ok'])) {
            return ['refreshed' => true, 'note' => sprintf('WordPress\'s update check ran in the background as its cron does (it asks the update servers only when its own interval has passed); last check: %s.', $when)];
        }
        return ['refreshed' => false, 'note' => sprintf('The background update check could not run (loopback request: %s), so this is what WordPress knew from its last check (%s). Nothing was cleared; wp-admin > Dashboard > Updates checks again.', isset($r['error']) ? (string) $r['error'] : 'HTTP ' . (int) ($r['status'] ?? 0), $when)];
    }
}
