<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Mcp\ToolException;

/**
 * Theme updates the way wp-admin does them: the update_themes transient (never deleted here; refreshed only through
 * UpdateCheck, which runs WordPress's own check in a request where the theme's admin/cron update hooks are loaded, so
 * premium themes that inject their update through it, such as Divi with the Elegant Themes updater, keep it), WordPress's own
 * Theme_Upgrader with a silent skin, and WordPress's temporary backup that restores the old theme when an install fails
 * (WordPress 6.3+). Never reads or returns licence keys; only whether a download package is offered.
 */
final class ThemeManager
{
    const DIVI_HINT = 'For Divi: the Elegant Themes username and API key in Divi > Theme Options > Updates must be filled in and the membership active.';

    private static function includes(): void
    {
        foreach (['file.php', 'misc.php', 'theme.php', 'update.php', 'class-wp-upgrader.php'] as $file) {
            require_once ABSPATH . 'wp-admin/includes/' . $file;
        }
    }

    /**
     * Lets WordPress check for updates by its own timing, in a request with the theme's admin/cron update hooks loaded
     * (UpdateCheck). Never deletes the transient.
     *
     * @return array{refreshed: bool, note: string}
     */
    private static function refresh(): array
    {
        try {
            return UpdateCheck::refresh('update_themes');
        } catch (\Throwable $e) {
            return ['refreshed' => false, 'note' => 'The background update check failed; this is what WordPress knew from its last check. Nothing was cleared.'];
        }
    }

    /** @return array<string, mixed>|null */
    private static function updateInfo(string $stylesheet): ?array
    {
        $updates = get_site_transient('update_themes');
        if (is_object($updates) && isset($updates->response) && is_array($updates->response) && isset($updates->response[$stylesheet])) {
            $u = $updates->response[$stylesheet];
            return is_array($u) ? $u : (is_object($u) ? get_object_vars($u) : null);
        }
        return null;
    }

    private static function fileModsBlocked(): ?string
    {
        self::includes();
        if (function_exists('wp_is_file_mod_allowed') && !wp_is_file_mod_allowed('divi5_mcp_themes')) {
            return 'File changes are disabled on this site (DISALLOW_FILE_MODS in wp-config.php), so themes cannot be updated here; the host or the owner has to update them.';
        }
        $method = get_filesystem_method([], get_theme_root());
        if ($method !== 'direct') {
            return sprintf('WordPress cannot write theme files directly on this server (filesystem method "%s" would ask for FTP credentials). Update the theme in wp-admin or through the hosting panel.', (string) $method);
        }
        return null;
    }

    public static function isDivi(\WP_Theme $theme): bool
    {
        return strtolower($theme->get_stylesheet()) === 'divi' || strtolower((string) $theme->get('Name')) === 'divi';
    }

    public static function listThemes(array $args): array
    {
        self::includes();
        $check = self::refresh();
        $active = wp_get_theme();
        $auto = (array) get_site_option('auto_update_themes', []);
        $out = [];
        foreach (wp_get_themes() as $stylesheet => $theme) {
            $stylesheet = (string) $stylesheet;
            $u = self::updateInfo($stylesheet);
            $row = [
                'stylesheet' => $stylesheet,
                'name' => wp_strip_all_tags((string) $theme->get('Name')),
                'version' => (string) $theme->get('Version'),
                'parent' => $theme->parent() ? $theme->get_template() : null,
                'active' => $stylesheet === $active->get_stylesheet(),
                'parent_of_active_theme' => $stylesheet !== $active->get_stylesheet() && $stylesheet === $active->get_template(),
                'auto_update' => in_array($stylesheet, $auto, true),
                'update' => null,
            ];
            if ($u !== null && !empty($u['new_version'])) {
                $row['update'] = ['new_version' => (string) $u['new_version'], 'package_offered' => !empty($u['package'])];
                if (empty($u['package'])) {
                    $row['update']['why_no_package'] = 'An update is listed without a download package: the licence or API key is missing or expired.' . (self::isDivi($theme) ? ' ' . self::DIVI_HINT : '');
                }
            }
            $out[] = $row;
        }
        $blocked = self::fileModsBlocked();
        return [
            'themes' => $out,
            'file_changes_allowed' => $blocked === null,
            'file_changes_note' => $blocked,
            'update_check' => $check['note'],
            'note' => 'update_theme {stylesheet} updates one theme; take a backup first. A theme whose vendor offers updates only in wp-admin shows them here once WordPress\'s check in wp-admin or its cron has seen them.',
        ];
    }

    /** @return array{theme: \WP_Theme, stylesheet: string, to: string, child: string|null} */
    private static function planUpdate(array $args): array
    {
        $stylesheet = isset($args['stylesheet']) && is_string($args['stylesheet']) ? trim($args['stylesheet']) : '';
        if ($stylesheet === '' || preg_match('/^[A-Za-z0-9._-]+$/', $stylesheet) !== 1) {
            throw new ToolException('"stylesheet" must be the folder name of an installed theme, e.g. "Divi" (list_themes).');
        }
        self::includes();
        $theme = wp_get_theme($stylesheet);
        if (!$theme->exists()) {
            throw new ToolException(sprintf('No installed theme "%s". list_themes shows the installed themes.', $stylesheet));
        }
        $blocked = self::fileModsBlocked();
        if ($blocked !== null) {
            throw new ToolException($blocked);
        }
        $u = self::updateInfo($stylesheet);
        $check = null;
        if ($u === null || empty($u['package'])) {
            $check = self::refresh();
            $u = self::updateInfo($stylesheet);
        }
        if ($u === null || empty($u['new_version'])) {
            throw new ToolException(sprintf('No update is available for the theme %s (version %s): WordPress\'s update information lists none. %s%s', $stylesheet, (string) $theme->get('Version'), $check !== null ? $check['note'] : '', self::isDivi($theme) ? ' If Divi should have one: ' . self::DIVI_HINT : ''));
        }
        if (empty($u['package'])) {
            throw new ToolException(sprintf('An update of %s to %s is listed, but without a download package: the licence or API key is missing or expired. %s Then call update_theme again (or update in wp-admin).', $stylesheet, (string) $u['new_version'], self::isDivi($theme) ? self::DIVI_HINT : 'Check the theme vendor\'s licence settings in wp-admin.'));
        }
        $active = wp_get_theme();
        $child = $active->get_stylesheet() !== $stylesheet && $active->get_template() === $stylesheet ? $active->get_stylesheet() : null;
        return ['theme' => $theme, 'stylesheet' => $stylesheet, 'to' => (string) $u['new_version'], 'child' => $child];
    }

    public static function previewUpdate(array $args): array
    {
        $p = self::planUpdate($args);
        $warnings = [
            'TAKE A BACKUP FIRST (files and database): a new theme version can change how every page looks or break the site.',
            'If installing fails, WordPress puts the old version back by itself. If the site breaks AFTER a successful install, there is no automatic downgrade.',
        ];
        if ($p['child'] !== null) {
            $warnings[] = sprintf('This is the parent theme of the active child theme "%s": the child theme, its files and the customizer settings are kept; only the parent\'s files are replaced.', $p['child']);
        }
        return [
            'summary' => sprintf('Update the theme "%s" (%s) from %s to %s.', wp_strip_all_tags((string) $p['theme']->get('Name')), $p['stylesheet'], (string) $p['theme']->get('Version'), $p['to']),
            'warnings' => $warnings,
            'cannot_be_undone' => 'The files of the current version are replaced; this tool cannot go back to the old version.',
        ];
    }

    public static function update(array $args): array
    {
        $p = self::planUpdate($args);
        $from = (string) $p['theme']->get('Version');
        $skin = new \WP_Ajax_Upgrader_Skin();
        $upgrader = new \Theme_Upgrader($skin);
        ob_start();
        try {
            $result = $upgrader->upgrade($p['stylesheet']);
        } finally {
            ob_end_clean();
        }
        if (is_wp_error($result)) {
            throw new ToolException(sprintf('The theme update failed: %s. WordPress keeps the old version when an install fails.', $result->get_error_message()));
        }
        $errors = $skin->get_error_messages();
        if ($result !== true || $errors !== '') {
            throw new ToolException(sprintf('The theme update failed%s. WordPress keeps the old version when an install fails.', $errors !== '' ? ': ' . wp_strip_all_tags($errors) : ' (WordPress gave no reason)'));
        }
        wp_clean_themes_cache();
        $fresh = wp_get_theme($p['stylesheet']);
        $caches = null;
        try {
            if (current_user_can('manage_options')) {
                $caches = CacheService::purge(['everything' => true]); // includes Divi's own static CSS clear
            } else {
                CacheService::markSiteWide();
            }
        } catch (\Throwable $e) {
            $caches = null;
        }
        $health = PluginManager::healthCheck();
        $out = [
            'updated' => $p['stylesheet'],
            'from' => $from,
            'version' => (string) $fresh->get('Version'),
            'caches' => $caches === null ? 'site-wide purge requested at the end of this request' : ['purged' => $caches['purged'], 'requested' => $caches['requested'], 'unavailable' => $caches['unavailable']],
            'health_check' => $health,
            'site_broken' => !$health['healthy'],
            'notified' => Notifier::event(sprintf('theme %s updated from %s to %s', $p['stylesheet'], $from, (string) $fresh->get('Version'))),
        ];
        if (!$health['healthy']) {
            $out['what_failed'] = $health['failed'];
            $out['owner_action'] = 'The update installed, but the site does not answer normally now. Tell the owner at once. Options: restore the backup taken before the update (hosting panel), or put the previous theme version back by uploading its zip in wp-admin > Appearance > Themes > Add New. This tool does not downgrade on its own.';
        }
        return $out;
    }
}
