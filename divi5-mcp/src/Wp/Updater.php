<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Admin\PluginDetails;
use Divi5Mcp\Admin\ReleaseInfo;
use Divi5Mcp\Admin\SupportedPlugins;
use Divi5Mcp\Tools\Providers;

/**
 * Updates through WordPress's own updater: the plugin fetches a small release file, WordPress then shows
 * "update available" under Plugins (one click, or automatic once the owner enables auto-updates for this plugin
 * there). The download is compared with the SHA-256 in the release file before anything is installed.
 *
 * The release file lives at UPDATE_URL. Define DIVI5_MCP_UPDATE_URL in wp-config.php to use another location, or
 * define it as an empty string to switch update checks off.
 */
final class Updater
{
    const UPDATE_URL = 'https://github.com/oussamaelhajoui/divi5-mcp/releases/latest/download/divi5-mcp.json';
    const TRANSIENT = 'divi5_mcp_release';
    const SLUG = 'divi5-mcp';
    const ACTION = 'divi5_mcp_check_update';

    public static function register(): void
    {
        // Every WordPress update check (twice a day, "Check again", the button on the settings page) re-reads the
        // release file...
        add_filter('pre_set_site_transient_update_plugins', [self::class, 'injectFresh']);
        // ...and in wp-admin the latest known release (at most an hour old) is also applied when the list is read,
        // so a new version does not wait for the next check.
        add_filter('site_transient_update_plugins', [self::class, 'injectOnRead']);
        add_filter('plugins_api', [self::class, 'details'], 10, 3);
        add_filter('upgrader_pre_download', [self::class, 'verifiedDownload'], 10, 4);
        add_action('admin_post_' . self::ACTION, [self::class, 'checkNow']);
        add_filter('plugin_action_links_' . self::basename(), [self::class, 'rowLinks']);
    }

    public static function basename(): string
    {
        return plugin_basename(dirname(__DIR__, 2) . '/divi5-mcp.php');
    }

    /** '' when update checks are switched off or the configured location is not allowed. */
    public static function url(): string
    {
        $url = defined('DIVI5_MCP_UPDATE_URL') ? (string) constant('DIVI5_MCP_UPDATE_URL') : self::UPDATE_URL;
        return ReleaseInfo::urlAllowed($url) ? $url : '';
    }

    /** @var bool The release file is fetched at most once per request, however often WordPress asks. */
    private static $fetched = false;

    /**
     * The latest release according to the release file, cached for an hour (15 minutes after a failure). $force
     * fetches it again. When a fetch fails, the last release that was read stays in use: a short outage of the
     * release location never hides an update that was already known.
     *
     * @return array{version:string,download_url:string,sha256:string,changelog:string}|null
     */
    public static function remote(bool $force = false): ?array
    {
        $url = self::url();
        if ($url === '') {
            return null;
        }
        $cached = get_transient(self::TRANSIENT);
        $known = is_array($cached) && ($cached['url'] ?? '') === $url && array_key_exists('info', $cached);
        $previous = $known && is_array($cached['info']) ? $cached['info'] : null;
        if ($known && (!$force || self::$fetched)) {
            return $previous;
        }
        self::$fetched = true;
        $response = wp_remote_get($url, ['timeout' => 8, 'headers' => ['Accept' => 'application/json']]);
        $info = (!is_wp_error($response) && (int) wp_remote_retrieve_response_code($response) === 200)
            ? ReleaseInfo::parse((string) wp_remote_retrieve_body($response))
            : null;
        if ($info === null) {
            set_transient(self::TRANSIENT, ['url' => $url, 'info' => $previous], 15 * MINUTE_IN_SECONDS);
            return $previous;
        }
        set_transient(self::TRANSIENT, ['url' => $url, 'info' => $info], HOUR_IN_SECONDS);
        return $info;
    }

    /** @param mixed $transient */
    public static function injectFresh($transient)
    {
        return self::inject($transient, true);
    }

    /** @param mixed $transient */
    public static function injectOnRead($transient)
    {
        return is_admin() ? self::inject($transient) : $transient;
    }

    /** @param mixed $transient */
    public static function inject($transient, bool $force = false)
    {
        if (!is_object($transient)) {
            return $transient;
        }
        try {
            $info = self::remote($force);
        } catch (\Throwable $e) {
            return $transient;
        }
        if ($info === null) {
            return $transient;
        }
        $file = self::basename();
        $item = (object) [
            'id' => $file,
            'slug' => self::SLUG,
            'plugin' => $file,
            'new_version' => $info['version'],
            'url' => PluginDetails::HOMEPAGE,
            'package' => $info['download_url'],
            'requires_php' => '7.4',
            'icons' => self::icons(),
        ];
        if (ReleaseInfo::isNewer(DIVI5_MCP_VERSION, $info)) {
            $transient->response[$file] = $item;
            unset($transient->no_update[$file]);
        } else {
            $transient->no_update[$file] = $item;
            unset($transient->response[$file]);
        }
        return $transient;
    }

    /**
     * The "View details" window of an available update.
     *
     * @param mixed $result
     * @param mixed $action
     * @param mixed $args
     * @return mixed
     */
    public static function details($result, $action, $args)
    {
        if ($action !== 'plugin_information' || !is_object($args) || ($args->slug ?? '') !== self::SLUG) {
            return $result;
        }
        try {
            $info = self::remote();
        } catch (\Throwable $e) {
            $info = null;
        }
        try {
            $supported = PluginDetails::supportedPlugins(Providers::collectSupportedPlugins(Providers::all()));
        } catch (\Throwable $e) {
            $supported = '<p>The list of supported plugins could not be built.</p>';
        }
        $readme = @file_get_contents(dirname(__DIR__, 2) . '/readme.md');
        $shots = [];
        foreach (self::SCREENSHOTS as $file => $caption) {
            $shots[] = ['url' => self::asset('screenshots/' . $file), 'caption' => $caption];
        }
        $details = [
            'name' => 'Divi 5 MCP',
            'slug' => self::SLUG,
            'version' => $info !== null && ReleaseInfo::isNewer(DIVI5_MCP_VERSION, $info) ? $info['version'] : DIVI5_MCP_VERSION,
            'author' => '<a href="' . esc_url(PluginDetails::AUTHOR_URL) . '">' . esc_html(PluginDetails::AUTHOR) . '</a>',
            'homepage' => PluginDetails::HOMEPAGE,
            'requires' => '6.5',
            'requires_php' => '7.4',
            'banners' => ['low' => self::asset('banner-772x250.png'), 'high' => self::asset('banner-1544x500.png')],
            'sections' => [
                'description' => PluginDetails::description(),
                'installation' => PluginDetails::installation(rest_url(RestController::REST_NAMESPACE . RestController::ROUTE)),
                'screenshots' => PluginDetails::screenshots($shots),
                'supported_plugins' => $supported,
                'changelog' => PluginDetails::changelog(is_string($readme) ? $readme : '', $info !== null ? ['version' => $info['version'], 'changelog' => $info['changelog']] : null),
            ],
        ];
        if ($info !== null) {
            $details['download_link'] = $info['download_url'];
        }
        return (object) $details;
    }

    /** Screenshots shipped with the plugin, shown in the details window: file => caption. */
    const SCREENSHOTS = [
        'connect.jpg' => 'Connect an app: pick Claude, ChatGPT, Claude Code, Codex or Cursor and copy the address.',
        'tool-groups.jpg' => 'Tool groups: switch on only what the AI may use; dangerous groups are listed last.',
        'plugins.jpg' => 'Supported plugins, with for each one whether it is active on this site.',
        'activity.jpg' => 'Activity: every write the AI made, with the user, the tool and the outcome.',
    ];

    /** The address of a file in the plugin's assets folder. */
    public static function asset(string $path): string
    {
        return plugins_url('assets/' . $path, dirname(__DIR__, 2) . '/divi5-mcp.php');
    }

    /** @return array<string, string> the icons WordPress shows next to the plugin on the Updates screen */
    private static function icons(): array
    {
        return ['1x' => self::asset('icon-128x128.png'), '2x' => self::asset('icon-256x256.png'), 'default' => self::asset('icon-256x256.png')];
    }

    /**
     * Downloads this plugin's update itself and compares its SHA-256 with the release file. On any doubt (no release
     * file, another package than the release file names, a different checksum) nothing is installed.
     *
     * @param mixed $reply
     * @param mixed $package
     * @param mixed $upgrader
     * @param mixed $hookExtra
     * @return mixed
     */
    public static function verifiedDownload($reply, $package, $upgrader = null, $hookExtra = [])
    {
        if ($reply !== false || !is_string($package)) {
            return $reply;
        }
        $info = self::remote();
        $ours = is_array($hookExtra) && ($hookExtra['plugin'] ?? '') === self::basename();
        if (!$ours && ($info === null || $package !== $info['download_url'])) {
            return $reply; // another plugin's download
        }
        if ($info === null || $package !== $info['download_url']) {
            return new \WP_Error('divi5_mcp_release', 'The Divi 5 MCP release information changed or could not be read. Check for updates again; nothing was installed.');
        }
        if (!function_exists('download_url')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        $file = download_url($package, 300);
        if (is_wp_error($file)) {
            return $file;
        }
        if (!hash_equals($info['sha256'], (string) hash_file('sha256', $file))) {
            @unlink($file);
            return new \WP_Error('divi5_mcp_checksum', 'The downloaded Divi 5 MCP update does not match the checksum of the release. Nothing was installed.');
        }
        return $file;
    }

    /** The "Check now" button on the settings page. */
    public static function checkNow(): void
    {
        if (!current_user_can('update_plugins')) {
            wp_die(esc_html__('You are not allowed to do this.'), '', ['response' => 403]);
        }
        check_admin_referer(self::ACTION);
        delete_transient(self::TRANSIENT);
        delete_site_transient('update_plugins');
        $info = self::remote(true);
        wp_update_plugins();
        $state = $info === null ? 'failed' : (ReleaseInfo::isNewer(DIVI5_MCP_VERSION, $info) ? 'available' : 'current');
        wp_safe_redirect(add_query_arg(['page' => AdminPage::SLUG, 'divi5_mcp_update' => $state], admin_url('options-general.php')));
        exit;
    }

    /** The "Version and updates" block at the top of the settings page. */
    public static function render(): void
    {
        echo '<h2>Version and updates</h2>';
        echo '<p>Installed version: <strong>' . esc_html(DIVI5_MCP_VERSION) . '</strong>. ';
        if (self::url() === '') {
            echo 'Update checks are switched off (<code>DIVI5_MCP_UPDATE_URL</code> in wp-config.php). Install a new version by uploading its zip under Plugins.</p>';
            return;
        }
        try {
            $info = self::remote();
        } catch (\Throwable $e) {
            $info = null;
        }
        $canUpdate = current_user_can('update_plugins');
        if ($info === null) {
            echo 'The release information could not be read; try again later.</p>';
        } elseif (ReleaseInfo::isNewer(DIVI5_MCP_VERSION, $info)) {
            echo 'Latest version: <strong>' . esc_html($info['version']) . '</strong>.</p>';
            if ($info['changelog'] !== '') {
                echo '<p>' . nl2br(esc_html($info['changelog'])) . '</p>';
            }
            if ($canUpdate) {
                $file = self::basename();
                $href = wp_nonce_url(self_admin_url('update.php?action=upgrade-plugin&plugin=' . rawurlencode($file)), 'upgrade-plugin_' . $file);
                echo '<p><a class="button button-primary" href="' . esc_url($href) . '">Update to ' . esc_html($info['version']) . ' now</a></p>';
            }
        } else {
            echo 'This is the latest version.</p>';
        }
        if ($canUpdate) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin:8px 0">';
            echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">';
            wp_nonce_field(self::ACTION);
            submit_button('Check for updates now', 'secondary', 'submit', false);
            echo '</form>';
        }
        echo '<p class="description">New versions also appear under <a href="' . esc_url(admin_url('plugins.php')) . '">Plugins</a>, like any other plugin update. To install them automatically, choose "Enable auto-updates" for Divi 5 MCP there. Every download is compared with the checksum of the release before it is installed. Reconnect the AI client after an update: it caches the list of tools.</p>';
    }

    /** The table of supported third-party plugins; $onThisSite adds whether each one is active here. Never throws. */
    public static function supportedPluginsHtml(bool $onThisSite): string
    {
        try {
            $rows = Providers::collectSupportedPlugins(Providers::all());
            $active = null;
            if ($onThisSite) {
                $files = (array) get_option('active_plugins', []);
                if (is_multisite()) {
                    $files = array_merge($files, array_keys((array) get_site_option('active_sitewide_plugins', [])));
                }
                $active = SupportedPlugins::activeSlugs($files);
            }
            return SupportedPlugins::html($rows, $active);
        } catch (\Throwable $e) {
            return '<p>The list of supported plugins could not be built.</p>';
        }
    }

    /**
     * "Check for updates" next to Deactivate in the Plugins list.
     *
     * @param mixed $links
     * @return mixed
     */
    public static function rowLinks($links)
    {
        if (!is_array($links) || self::url() === '' || !current_user_can('update_plugins')) {
            return $links;
        }
        $href = wp_nonce_url(admin_url('admin-post.php?action=' . self::ACTION), self::ACTION);
        $links[] = '<a href="' . esc_url($href) . '">Check for updates</a>';
        return $links;
    }

    public static function notice(): void
    {
        $state = isset($_GET['divi5_mcp_update']) && is_string($_GET['divi5_mcp_update']) ? sanitize_key(wp_unslash($_GET['divi5_mcp_update'])) : '';
        if ($state === 'available') {
            echo '<div class="notice notice-info"><p>A new version of Divi 5 MCP is available. Install it under Plugins.</p></div>';
        } elseif ($state === 'current') {
            echo '<div class="notice notice-success"><p>Divi 5 MCP is up to date.</p></div>';
        } elseif ($state === 'failed') {
            echo '<div class="notice notice-error"><p>The release information could not be read. Try again later.</p></div>';
        }
    }
}
