<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Seo\LocalBusinessSchema;

/**
 * Prints the LocalBusiness node: appended to the All in One SEO graph through aioseo_schema_output, or as its own
 * JSON-LD script when All in One SEO is absent. Does nothing until a profile exists. Never throws.
 */
final class LocalBusinessOutput
{
    /** @var bool the node was added through the AIOSEO filter in this request */
    private static $viaFilter = false;

    public static function register(): void
    {
        add_filter('aioseo_schema_output', [self::class, 'filterGraph'], 20);
        add_action('wp_head', [self::class, 'printStandalone'], 30);
    }

    /** Conservative: the paid All in One SEO Local Business add-on appears active. */
    public static function addonActive(): bool
    {
        try {
            return class_exists('AIOSEO\\Plugin\\Addon\\LocalBusiness\\LocalBusiness', false)
                || (function_exists('aioseo') && is_object(aioseo()) && isset(aioseo()->addons) && is_object(aioseo()->addons) && method_exists(aioseo()->addons, 'getLoadedAddon') && aioseo()->addons->getLoadedAddon('localBusiness') !== null);
        } catch (\Throwable $e) {
            return false;
        }
    }

    private static function applies(): bool
    {
        try {
            if (self::addonActive()) {
                return false;
            }
            // The profile option is not autoloaded: on pages other than the front page it is only read when the small autoloaded scope option says "all" (or is missing, for profiles saved before it existed).
            $frontPage = is_front_page();
            if (!$frontPage) {
                $scope = get_option(LocalBusinessStore::SCOPE_OPTION, null);
                if ($scope !== null && $scope !== 'all') {
                    return false;
                }
            }
            $get = get_option(LocalBusinessStore::OPTION, []);
            if (!is_array($get) || empty($get['name']) || empty($get['type'])) {
                return false;
            }
            $pages = isset($get['pages']) ? $get['pages'] : 'front';
            return $pages === 'all' || $frontPage;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * @param mixed $graph
     * @return mixed
     */
    public static function filterGraph($graph)
    {
        try {
            if (!is_array($graph) || !self::applies()) {
                return $graph;
            }
            $node = LocalBusinessSchema::build(LocalBusinessStore::context(LocalBusinessStore::get(), $graph));
            $out = [];
            foreach ($graph as $existing) {
                if (!is_array($existing) || !isset($existing['@id']) || $existing['@id'] !== $node['@id']) {
                    $out[] = $existing;
                }
            }
            $out[] = $node;
            self::$viaFilter = true;
            return $out;
        } catch (\Throwable $e) {
            return $graph;
        }
    }

    public static function printStandalone(): void
    {
        try {
            if (self::$viaFilter || function_exists('aioseo') || !self::applies()) {
                return;
            }
            $node = ['@context' => 'https://schema.org'] + LocalBusinessSchema::build(LocalBusinessStore::context(LocalBusinessStore::get()));
            $json = wp_json_encode($node, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
            if (is_string($json)) {
                echo '<script type="application/ld+json" class="divi5-mcp-schema">' . $json . "</script>\n";
            }
        } catch (\Throwable $e) {
            // never break a page
        }
    }
}
