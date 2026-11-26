<?php
namespace Divi5Mcp\Wp\Seo;

use Divi5Mcp\Seo\SettingsCatalog;
use Divi5Mcp\Seo\YoastSettingsCatalog;

/**
 * Yoast SEO settings. Read with WPSEO_Options::get_all(), written one key at a time with WPSEO_Options::set(),
 * which saves the option the key belongs to through Yoast's own validation (the same validation its Settings screen
 * runs). A value Yoast rejects simply does not show up in the read-back.
 */
final class YoastSettings implements SettingsDriver
{
    /** Settings whose change alters URLs or rewrite rules: Yoast empties the rewrite rules after these. */
    const REWRITE_KEYS = ['stripcategorybase', 'enable_xml_sitemap', 'enable_llms_txt', 'enable_schema_aggregation_endpoint', 'disable-author', 'disable-date', 'disable-post_format', 'disable-attachment'];

    /** @return array<string, mixed> every Yoast option value by key */
    private static function all(): array
    {
        \WPSEO_Options::clear_cache();
        $all = \WPSEO_Options::get_all();
        return is_array($all) ? $all : [];
    }

    public function catalog(): array
    {
        $postTypes = [];
        foreach (get_post_types(['public' => true], 'objects') as $pt) {
            $postTypes[(string) $pt->name] = [
                'label' => (string) $pt->label,
                'archive' => !$pt->_builtin && (bool) $pt->has_archive,
                'taxonomies' => array_values(array_map('strval', get_object_taxonomies($pt->name, 'names'))),
            ];
        }
        $taxonomies = [];
        foreach (get_taxonomies(['public' => true], 'objects') as $tax) {
            $taxonomies[(string) $tax->name] = ['label' => (string) $tax->label];
        }
        // Only what the installed Yoast version really has: a key it does not know would be dropped by its validation.
        return array_intersect_key(YoastSettingsCatalog::build($postTypes, $taxonomies), self::all());
    }

    public function groups(): array
    {
        return YoastSettingsCatalog::GROUPS;
    }

    public function notSettable(): array
    {
        return YoastSettingsCatalog::notSettable();
    }

    public function notes(): array
    {
        $notes = ['Redirects are a Yoast SEO Premium feature: list_seo_redirects, save_seo_redirect and delete_seo_redirect do not work with Yoast SEO.'];
        if (defined('WPSEO_PREMIUM_FILE') || defined('WPSEO_PREMIUM_VERSION')) {
            $notes[] = 'Yoast SEO Premium is active. Its settings and features could not be tested with this plugin and are not changed; only the settings of the free plugin are listed.';
        }
        return $notes;
    }

    public function read(array $catalog): array
    {
        $all = self::all();
        $out = [];
        foreach ($catalog as $key => $def) {
            $raw = array_key_exists($key, $all) ? $all[$key] : null;
            switch ((string) $def['type']) {
                case SettingsCatalog::BOOL:
                    $out[$key] = $raw === true || $raw === 'on' || $raw === 1 || $raw === '1';
                    break;
                case SettingsCatalog::INT:
                case SettingsCatalog::ID:
                    $out[$key] = is_numeric($raw) ? (int) $raw : 0;
                    break;
                case SettingsCatalog::URL_LIST:
                    $out[$key] = is_array($raw) ? array_values(array_filter(array_map('strval', $raw), 'strlen')) : [];
                    break;
                case SettingsCatalog::ID_LIST:
                    $out[$key] = is_array($raw) ? array_values(array_filter(array_map('intval', $raw))) : [];
                    break;
                default:
                    $out[$key] = is_scalar($raw) ? (string) $raw : '';
            }
        }
        return $out;
    }

    public function refuse(string $key, array $def, $value): ?string
    {
        $kind = isset($def['kind']) ? (string) $def['kind'] : '';
        foreach ($kind === '' ? [] : (array) $value as $id) {
            $id = (int) $id;
            if ($id === 0) {
                continue;
            }
            if ($kind === 'image' && !wp_attachment_is_image($id)) {
                return sprintf('%d is not an image in the media library (list_media, import_media)', $id);
            }
            if ($kind === 'page' && !(get_post($id) instanceof \WP_Post && get_post_status($id) === 'publish')) {
                return sprintf('%d is not a published page or post (list_content)', $id);
            }
            if ($kind === 'user' && !get_userdata($id)) {
                return sprintf('%d is not a user of this site', $id);
            }
        }
        return null;
    }

    public function write(string $key, array $def, $value): void
    {
        if (isset($def['pair'])) {
            // Yoast keeps the image URL next to its ID, and a cache of the logo's size that it refills itself.
            $url = (int) $value > 0 ? wp_get_attachment_url((int) $value) : '';
            \WPSEO_Options::set((string) $def['pair'], is_string($url) ? $url : '');
            if (isset($def['logo'])) {
                \WPSEO_Options::set((string) $def['logo'], false);
            }
        }
        \WPSEO_Options::set($key, $value);
    }

    public function finish(array $keys): void
    {
        \WPSEO_Options::clear_cache();
        if (array_intersect($keys, self::REWRITE_KEYS) !== [] && method_exists('WPSEO_Utils', 'clear_rewrites')) {
            \WPSEO_Utils::clear_rewrites();
        }
    }
}
