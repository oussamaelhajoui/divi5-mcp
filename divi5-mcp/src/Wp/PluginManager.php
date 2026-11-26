<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Admin\FixedLimits;
use Divi5Mcp\Admin\HealthCheck;
use Divi5Mcp\Admin\PluginProtection;
use Divi5Mcp\Admin\Previews;
use Divi5Mcp\Mcp\ToolException;

/**
 * Plugin management through WordPress core: installs only from the WordPress.org directory by slug, never from a
 * URL or zip; file operations only with the "direct" filesystem method (no credentials form can be printed); every
 * upgrader runs with a silent skin inside an output buffer.
 */
final class PluginManager
{
    private static function includes(): void
    {
        foreach (['plugin.php', 'file.php', 'misc.php', 'plugin-install.php', 'update.php', 'class-wp-upgrader.php'] as $file) {
            require_once ABSPATH . 'wp-admin/includes/' . $file;
        }
    }

    public static function selfFile(): string
    {
        return plugin_basename(dirname(__DIR__, 2) . '/divi5-mcp.php');
    }

    /** "locked", "security" or null; see Admin\PluginProtection. Extra slugs come from the divi5_mcp_protected_plugins filter. */
    public static function protection(string $file): ?string
    {
        $extra = function_exists('apply_filters') ? (array) apply_filters('divi5_mcp_protected_plugins', []) : [];
        return PluginProtection::level($file, self::selfFile(), array_unique([(string) get_template(), (string) get_stylesheet()]), array_map('strval', $extra));
    }

    private static function refuseLocked(string $file, string $action): void
    {
        if (self::protection($file) === PluginProtection::LOCKED) {
            FixedLimits::pluginChange($file, $action, [$file => PluginProtection::lockedReason($file, self::selfFile())]);
        }
    }

    private static function slugOf(string $file): string
    {
        return PluginProtection::slugOf($file);
    }

    /** @return array<string, array> */
    private static function all(): array
    {
        self::includes();
        wp_clean_plugins_cache(false);
        return (array) get_plugins();
    }

    /** @return array{file: string, data: array} */
    private static function resolve($plugin): array
    {
        if (!is_string($plugin) || $plugin === '') {
            throw new ToolException('"plugin" must be a plugin slug (folder name) or plugin file such as "hello-dolly/hello.php"; list_plugins shows them.');
        }
        $all = self::all();
        if (isset($all[$plugin])) {
            return ['file' => $plugin, 'data' => $all[$plugin]];
        }
        $matches = [];
        foreach ($all as $file => $data) {
            if (self::slugOf((string) $file) === $plugin) {
                $matches[(string) $file] = $data;
            }
        }
        if (count($matches) === 1) {
            return ['file' => (string) key($matches), 'data' => reset($matches)];
        }
        if (count($matches) > 1) {
            throw new ToolException(sprintf('"%s" matches several plugin files (%s); pass the exact file.', $plugin, implode(', ', array_keys($matches))));
        }
        throw new ToolException(sprintf('No installed plugin "%s". list_plugins shows the installed plugins.', $plugin));
    }

    private static function checkFileMods(): void
    {
        self::includes();
        if (function_exists('wp_is_file_mod_allowed') && !wp_is_file_mod_allowed('divi5_mcp_plugins')) {
            throw new ToolException('File changes are disabled on this site (DISALLOW_FILE_MODS), so plugins cannot be installed, updated or deleted here.');
        }
        $method = get_filesystem_method([], WP_PLUGIN_DIR);
        if ($method !== 'direct') {
            throw new ToolException(sprintf('WordPress cannot write plugin files directly on this server (filesystem method "%s" would ask for FTP credentials), so this is refused. Use wp-admin or the hosting panel instead.', (string) $method));
        }
    }

    private static function updateInfo(string $file): ?object
    {
        $updates = get_site_transient('update_plugins');
        if (is_object($updates) && isset($updates->response[$file]) && is_object($updates->response[$file])) {
            return $updates->response[$file];
        }
        return null;
    }

    public static function listPlugins(array $args): array
    {
        $all = self::all();
        $auto = (array) get_site_option('auto_update_plugins', []);
        $out = [];
        foreach ($all as $file => $data) {
            $file = (string) $file;
            $update = self::updateInfo($file);
            $out[] = [
                'name' => wp_strip_all_tags((string) ($data['Name'] ?? '')),
                'slug' => self::slugOf($file),
                'file' => $file,
                'version' => (string) ($data['Version'] ?? ''),
                'author' => wp_strip_all_tags((string) ($data['Author'] ?? '')),
                'active' => is_plugin_active($file),
                'update_available' => $update !== null && isset($update->new_version) ? (string) $update->new_version : false,
                'auto_update' => in_array($file, $auto, true),
                'protected' => self::protection($file) ?? false,
            ];
        }
        return ['plugins' => $out, 'note' => 'update_available comes from WordPress\'s last update check (no new check is made here).'];
    }

    /** @return array{slug: string, info: array, download: string} */
    private static function planInstall(array $args): array
    {
        foreach (['url', 'zip', 'source', 'package', 'download_link'] as $key) {
            if (array_key_exists($key, $args)) {
                throw new ToolException('Plugins are installed only from the WordPress.org directory by slug, never from a URL or zip.');
            }
        }
        $slug = isset($args['slug']) && is_string($args['slug']) ? $args['slug'] : '';
        if (preg_match('/^[a-z0-9][a-z0-9\-]{0,99}\z/', $slug) !== 1) {
            throw new ToolException('"slug" must be a WordPress.org plugin slug such as "hello-dolly" (lowercase letters, digits and dashes).');
        }
        $all = self::all();
        foreach (array_keys($all) as $file) {
            if (self::slugOf((string) $file) === $slug) {
                throw new ToolException(sprintf('The plugin "%s" is already installed (%s); use activate_plugin or update_plugin.', $slug, (string) $file));
            }
        }
        self::checkFileMods();
        $api = plugins_api('plugin_information', ['slug' => $slug, 'fields' => ['sections' => false, 'active_installs' => true, 'last_updated' => true, 'tested' => true, 'requires' => true, 'requires_php' => true]]);
        if (is_wp_error($api)) {
            throw new ToolException(sprintf('WordPress.org has no plugin "%s" or could not be reached: %s', $slug, $api->get_error_message()));
        }
        $download = isset($api->download_link) ? (string) $api->download_link : '';
        $host = (string) parse_url($download, PHP_URL_HOST);
        if (strtolower((string) parse_url($download, PHP_URL_SCHEME)) !== 'https' || ($host !== 'downloads.wordpress.org' && substr($host, -strlen('.wordpress.org')) !== '.wordpress.org')) {
            throw new ToolException('The download link from WordPress.org is not a wordpress.org https URL; refused.');
        }
        $info = [
            'name' => wp_strip_all_tags((string) ($api->name ?? $slug)),
            'version' => (string) ($api->version ?? ''),
            'author' => wp_strip_all_tags((string) ($api->author ?? '')),
            'active_installs' => (int) ($api->active_installs ?? 0),
            'last_updated' => (string) ($api->last_updated ?? ''),
            'tested' => (string) ($api->tested ?? ''),
            'requires' => (string) ($api->requires ?? ''),
            'requires_php' => (string) ($api->requires_php ?? ''),
        ];
        return ['slug' => $slug, 'info' => $info, 'download' => $download];
    }

    public static function previewInstall(array $args): array
    {
        $plan = self::planInstall($args);
        return Previews::pluginInstall($plan['slug'], $plan['info']);
    }

    public static function install(array $args): array
    {
        $plan = self::planInstall($args);
        $skin = new \WP_Ajax_Upgrader_Skin();
        $upgrader = new \Plugin_Upgrader($skin);
        ob_start();
        try {
            $result = $upgrader->install($plan['download']);
        } finally {
            ob_end_clean();
        }
        self::upgraderErrors($result, $skin, 'install');
        $file = (string) $upgrader->plugin_info();
        return [
            'installed' => $plan['slug'],
            'file' => $file,
            'version' => $plan['info']['version'],
            'active' => false,
            'next_step' => 'The plugin is installed but not active. Use activate_plugin (dangerous, needs confirmation) if the user wants it on.',
        ];
    }

    /** @param mixed $result */
    private static function upgraderErrors($result, \WP_Ajax_Upgrader_Skin $skin, string $what): void
    {
        if (is_wp_error($result)) {
            throw new ToolException(sprintf('The %s failed: %s', $what, $result->get_error_message()));
        }
        $errors = $skin->get_error_messages();
        if ($result !== true || $errors !== '') {
            throw new ToolException(sprintf('The %s failed%s.', $what, $errors !== '' ? ': ' . wp_strip_all_tags($errors) : ' (WordPress gave no reason; the filesystem may not be writable)'));
        }
    }

    /** @return array{file: string, data: array} */
    private static function planActivate(array $args): array
    {
        $plugin = self::resolve($args['plugin'] ?? null);
        if (is_plugin_active($plugin['file'])) {
            throw new ToolException(sprintf('The plugin %s is already active.', $plugin['file']));
        }
        $valid = validate_plugin($plugin['file']);
        if (is_wp_error($valid)) {
            throw new ToolException('This plugin cannot be activated: ' . $valid->get_error_message());
        }
        return $plugin;
    }

    public static function previewActivate(array $args): array
    {
        $p = self::planActivate($args);
        return Previews::pluginActivate((string) $p['data']['Name'], (string) $p['data']['Version'], $p['file']);
    }

    public static function activate(array $args): array
    {
        $p = self::planActivate($args);
        ob_start();
        try {
            $result = activate_plugin($p['file'], '', false, false);
        } finally {
            $output = (string) ob_get_clean();
        }
        if (is_wp_error($result)) {
            if ($result->get_error_code() !== 'unexpected_output' || !is_plugin_active($p['file'])) {
                throw new ToolException('WordPress did not activate the plugin: ' . wp_strip_all_tags($result->get_error_message()));
            }
            // Activated, but it printed output during activation (WordPress reports that as an error).
            $output .= (string) $result->get_error_data();
        }
        $health = self::healthCheck();
        if (!$health['healthy']) {
            deactivate_plugins([$p['file']], true);
            throw new ToolException(sprintf(
                'The plugin %s was activated, but the site then failed (%s), so it was DEACTIVATED again automatically. The site should be back to how it was; tell the user and do not activate this plugin again without fixing the cause.',
                $p['file'],
                implode('; ', $health['failed'])
            ));
        }
        return [
            'activated' => $p['file'],
            'health_check' => $health,
            'unexpected_output' => $output === '' ? null : substr(wp_strip_all_tags($output), 0, 300),
        ];
    }

    /** @return array{file: string, data: array} */
    private static function planDeactivate(array $args): array
    {
        $plugin = self::resolve($args['plugin'] ?? null);
        self::refuseLocked($plugin['file'], 'deactivated');
        if (!is_plugin_active($plugin['file'])) {
            throw new ToolException(sprintf('The plugin %s is not active.', $plugin['file']));
        }
        if (is_plugin_active_for_network($plugin['file'])) {
            throw new ToolException('This plugin is network-activated; change that in the network admin.');
        }
        return $plugin;
    }

    public static function previewDeactivate(array $args): array
    {
        $p = self::planDeactivate($args);
        $preview = Previews::pluginDeactivate((string) $p['data']['Name'], (string) $p['data']['Version'], $p['file']);
        if (self::protection($p['file']) === PluginProtection::SECURITY) {
            array_unshift($preview['warnings'], 'THIS IS A SECURITY OR LOGIN-PROTECTION PLUGIN: switching it off removes that protection from the whole site at once.');
        }
        return $preview;
    }

    public static function deactivate(array $args): array
    {
        $p = self::planDeactivate($args);
        ob_start();
        try {
            deactivate_plugins([$p['file']], false);
        } finally {
            ob_end_clean();
        }
        return ['deactivated' => $p['file'], 'active' => is_plugin_active($p['file'])];
    }

    /** @return array{file: string, data: array, to: string} */
    private static function planUpdate(array $args): array
    {
        $plugin = self::resolve($args['plugin'] ?? null);
        self::refuseLocked($plugin['file'], 'updated');
        self::checkFileMods();
        $update = self::updateInfo($plugin['file']);
        $note = '';
        if ($update === null) {
            // Never wp_update_plugins() in this REST request: premium updaters hooked only in wp-admin/cron would lose their entry.
            $note = ' ' . UpdateCheck::refresh('update_plugins')['note'];
            $update = self::updateInfo($plugin['file']);
        }
        if ($update === null || empty($update->new_version) || empty($update->package)) {
            throw new ToolException(sprintf('No update is available for %s (version %s) from WordPress.org.%s', $plugin['file'], (string) $plugin['data']['Version'], $note));
        }
        return $plugin + ['to' => (string) $update->new_version];
    }

    public static function previewUpdate(array $args): array
    {
        $p = self::planUpdate($args);
        return Previews::pluginUpdate((string) $p['data']['Name'], (string) $p['data']['Version'], $p['to'], $p['file']);
    }

    public static function update(array $args): array
    {
        $p = self::planUpdate($args);
        $wasActive = is_plugin_active($p['file']);
        $skin = new \WP_Ajax_Upgrader_Skin();
        $upgrader = new \Plugin_Upgrader($skin);
        ob_start();
        try {
            $result = $upgrader->upgrade($p['file']);
            if ($wasActive && !is_plugin_active($p['file'])) {
                activate_plugin($p['file'], '', false, true);
            }
        } finally {
            ob_end_clean();
        }
        self::upgraderErrors($result, $skin, 'update');
        $health = $wasActive ? self::healthCheck() : null;
        if ($health !== null && !$health['healthy']) {
            deactivate_plugins([$p['file']], true);
            throw new ToolException(sprintf(
                'The plugin %s was updated to %s, but the site then failed (%s), so it was DEACTIVATED automatically. The old version cannot be restored automatically; tell the user.',
                $p['file'],
                $p['to'],
                implode('; ', $health['failed'])
            ));
        }
        $fresh = self::all();
        return [
            'updated' => $p['file'],
            'version' => isset($fresh[$p['file']]['Version']) ? (string) $fresh[$p['file']]['Version'] : $p['to'],
            'active' => is_plugin_active($p['file']),
            'health_check' => $health,
        ];
    }

    /** @return array{file: string, data: array} */
    private static function planDelete(array $args): array
    {
        $plugin = self::resolve($args['plugin'] ?? null);
        self::refuseLocked($plugin['file'], 'deleted');
        if (is_plugin_active($plugin['file']) || is_plugin_active_for_network($plugin['file'])) {
            throw new ToolException(sprintf('The plugin %s is active; deactivate it first (deactivate_plugin).', $plugin['file']));
        }
        self::checkFileMods();
        return $plugin;
    }

    public static function previewDelete(array $args): array
    {
        $p = self::planDelete($args);
        return Previews::pluginDelete((string) $p['data']['Name'], (string) $p['data']['Version'], $p['file']);
    }

    public static function delete(array $args): array
    {
        $p = self::planDelete($args);
        ob_start();
        try {
            // Safe here: the filesystem method is "direct", so delete_plugins() never asks for credentials (the only
            // path in which it prints admin HTML and exits).
            $result = delete_plugins([$p['file']]);
        } finally {
            ob_end_clean();
        }
        if (is_wp_error($result)) {
            throw new ToolException('WordPress could not delete the plugin: ' . $result->get_error_message());
        }
        if ($result !== true) {
            throw new ToolException('WordPress could not delete the plugin (no reason given).');
        }
        return ['deleted' => $p['file']];
    }

    /** Loads the home page and the MCP route after a plugin change; any 5xx counts as a failure. */
    public static function healthCheck(): array
    {
        $urls = [
            add_query_arg('divi5_mcp_health', (string) time(), home_url('/')),
            rest_url(RestController::REST_NAMESPACE . RestController::ROUTE),
            site_url('wp-login.php'),
        ];
        $urls = (array) apply_filters('divi5_mcp_loopback_urls', $urls);
        $results = [];
        foreach ($urls as $url) {
            $response = wp_remote_get((string) $url, [
                'timeout' => 15,
                'redirection' => 0,
                'sslverify' => (bool) apply_filters('https_local_ssl_verify', false),
                'headers' => ['Cache-Control' => 'no-cache'],
            ]);
            $result = ['url' => (string) $url];
            if (substr((string) parse_url((string) $url, PHP_URL_PATH), -strlen('wp-login.php')) === 'wp-login.php') {
                $result['expect'] = 200;
            }
            if (is_wp_error($response)) {
                $result['error'] = $response->get_error_message();
            } else {
                $result['status'] = (int) wp_remote_retrieve_response_code($response);
            }
            $results[] = $result;
        }
        return HealthCheck::verdict($results) + ['checked' => $results];
    }
}
