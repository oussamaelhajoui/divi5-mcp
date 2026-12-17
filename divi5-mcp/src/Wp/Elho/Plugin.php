<?php
namespace Divi5Mcp\Wp\Elho;

use Divi5Mcp\Elho\PageRules;
use Divi5Mcp\Elho\SeoOwnership;
use Divi5Mcp\Elho\SiteRules;
use Divi5Mcp\Mcp\ToolException;

/**
 * The only place that calls into the plugin "Elho Modules for Divi 5" (namespace OEDH\Divi5Header): its page settings
 * save code, its SEO defaults, its settings sanitisers and its request table. Everything else in this folder goes
 * through here, so a missing class or method of another plugin version gives a clear answer instead of a fatal.
 */
final class Plugin
{
    const PAGES = 'OEDH\\Divi5Header\\Extensions\\PagePerformanceExtensions';
    const SETTINGS = 'OEDH\\Divi5Header\\Modules\\Admin\\SettingsPage';
    const VERSION_CONSTANT = 'OEDH_DIVI5_HEADER_VERSION';
    const TABLE = 'elho_quote_submissions';
    const SUBMIT_ACTION = 'wp_ajax_nopriv_oedh_submit_quote';
    const DIVI_INTERFACE = 'ET\\Builder\\Framework\\DependencyManagement\\Interfaces\\DependencyInterface';

    /** The plugin's version, or null when it is not active (or too old to have the page settings these tools use). */
    public static function version(): ?string
    {
        if (!defined(self::VERSION_CONSTANT) || !class_exists(self::PAGES)) {
            return null;
        }
        foreach (['persist_visual_builder_field', 'seo_defaults', 'seo_provider_active'] as $method) {
            if (!method_exists(self::PAGES, $method)) {
                return null;
            }
        }
        return (string) constant(self::VERSION_CONSTANT);
    }

    public static function missingNote(): string
    {
        return SiteRules::NAME . ' is not active on this site, so there is nothing to read or change. It is not on wordpress.org: the owner uploads its zip in wp-admin > Plugins > Add New Plugin > Upload Plugin and activates it.';
    }

    /** @throws ToolException */
    public static function requireActive(): void
    {
        if (self::version() === null) {
            throw new ToolException(self::missingNote());
        }
    }

    /** @return array{active: false, note: string} */
    public static function inactive(): array
    {
        return ['active' => false, 'note' => self::missingNote()];
    }

    // --------------------------------------------------------------------------------------------- page settings

    /**
     * Saves one page setting through the plugin's own save code (persist_visual_builder_field: its sanitiser, then
     * its storage rule). The value is slashed first, because WordPress strips slashes when it stores post meta.
     *
     * @throws ToolException when the plugin does not know the field
     */
    public static function persist(int $postId, string $field, string $value): void
    {
        $known = call_user_func([self::PAGES, 'persist_visual_builder_field'], $postId, $field, wp_slash($value));
        if ($known !== true) {
            throw new ToolException(sprintf('This version of %s does not know the page setting "%s".', SiteRules::NAME, $field));
        }
    }

    /** @return array<string, mixed> the stored post meta of the plugin for a page, by meta key */
    public static function pageMeta(int $postId): array
    {
        $out = [];
        foreach (PageRules::FIELDS as $field) {
            $out[$field[0]] = metadata_exists('post', $postId, $field[0]) ? get_post_meta($postId, $field[0], true) : '';
        }
        return $out;
    }

    /** @return array<string, mixed> typed state of a page */
    public static function pageState(int $postId): array
    {
        return PageRules::state(self::pageMeta($postId));
    }

    // ------------------------------------------------------------------------------------------- site settings

    /** @return array<string, mixed> typed site state */
    public static function siteState(): array
    {
        return SiteRules::state(get_option(SiteRules::OPTION_DEFAULTS, []), get_option(SiteRules::OPTION_DELETE, 'no'));
    }

    /**
     * What the plugin would store for a posted defaults form, without storing it.
     *
     * @param array<string, mixed> $form
     * @return array<string, mixed>
     * @throws ToolException
     */
    public static function sanitizeDefaults(array $form): array
    {
        if (!class_exists(self::SETTINGS) || !method_exists(self::SETTINGS, 'sanitize_seo_defaults')) {
            throw new ToolException('This version of ' . SiteRules::NAME . ' has no SEO defaults these tools can write.');
        }
        $clean = call_user_func([self::SETTINGS, 'sanitize_seo_defaults'], $form);
        if (!is_array($clean)) {
            throw new ToolException(SiteRules::NAME . ' returned no settings from its own check; nothing was stored.');
        }
        return $clean;
    }

    /**
     * Saves the defaults the way the settings screen does: through the plugin's sanitize callback.
     *
     * @param array<string, mixed> $form
     */
    public static function storeDefaults(array $form): void
    {
        if (has_filter('sanitize_option_' . SiteRules::OPTION_DEFAULTS)) {
            update_option(SiteRules::OPTION_DEFAULTS, $form); // WordPress runs the registered callback itself
            return;
        }
        update_option(SiteRules::OPTION_DEFAULTS, self::sanitizeDefaults($form));
    }

    public static function storeDeletePreference(bool $on): void
    {
        $value = $on ? 'yes' : 'no';
        if (class_exists(self::SETTINGS) && method_exists(self::SETTINGS, 'sanitize_delete_preference')) {
            $value = (string) call_user_func([self::SETTINGS, 'sanitize_delete_preference'], $value);
        }
        update_option(SiteRules::OPTION_DELETE, $value === 'yes' ? 'yes' : 'no');
    }

    public static function networkDelete(): bool
    {
        return is_multisite() && get_site_option(SiteRules::OPTION_DELETE, 'no') === 'yes';
    }

    // ----------------------------------------------------------------------------------------------- SEO provider

    /**
     * The SEO plugin the plugin finds on a front-end request, with what its own check says on this request.
     *
     * @return array{active: bool, id: ?string, name: ?string, uncertain: string[], plugin_says_now: ?bool}
     */
    public static function provider(): array
    {
        $loaded = [
            'yoast' => defined('WPSEO_VERSION') || defined('WPSEO_PREMIUM_FILE') || class_exists('WPSEO_Frontend', false),
            'rankmath' => defined('RANK_MATH_VERSION') || class_exists('RankMath\\Frontend\\Frontend', false),
            'seopress' => defined('SEOPRESS_VERSION'),
            'tsf' => class_exists('The_SEO_Framework\\Load', false),
        ];
        $plugins = array_map('strval', (array) get_option('active_plugins', []));
        if (is_multisite()) {
            $plugins = array_merge($plugins, array_map('strval', array_keys((array) get_site_option('active_sitewide_plugins', []))));
        }
        $provider = SeoOwnership::provider($loaded, $plugins);
        $now = null;
        try {
            $now = (bool) call_user_func([self::PAGES, 'seo_provider_active']);
        } catch (\Throwable $e) {
            $now = null;
        }
        return $provider + ['plugin_says_now' => $now];
    }

    // --------------------------------------------------------------------------------------------- quote requests

    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::TABLE;
    }

    public static function tableExists(): bool
    {
        global $wpdb;
        $table = self::table();
        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table;
    }

    /** Whether the plugin registered the handler its quote form posts to (it does so only with Divi 5 loaded). */
    public static function quoteHooks(): bool
    {
        return has_action(self::SUBMIT_ACTION) !== false;
    }

    public static function diviRuntime(): bool
    {
        return interface_exists(self::DIVI_INTERFACE, false);
    }
}
