<?php
namespace Divi5Mcp\Wp;

/**
 * Hooks that must run on normal requests, not only during MCP calls: the SiteGround preview bypass, the automatic
 * purge after this plugin's own page writes and (once configured) the LocalBusiness schema output.
 * Costs nothing when nothing is configured; never fatal.
 *
 * Wiring: in divi5-mcp.php call \Divi5Mcp\Wp\FeatureBoot::boot() on plugins_loaded (after the autoloader).
 */
final class FeatureBoot
{
    public static function boot(): void
    {
        try {
            ThirdPartyModules::boot();
            add_filter('sgo_bypass_query_params', [PreviewLink::class, 'bypassParams']);
            add_action('save_post', [CacheService::class, 'onSavePost'], 99, 2);
            add_action('post_updated', [CacheService::class, 'onPostUpdated'], 99, 3);
            if (CacheService::isMcpRequest()) {
                add_action('updated_option', [CacheService::class, 'onOptionChange'], 99, 1);
                add_action('added_option', [CacheService::class, 'onOptionChange'], 99, 1);
            }
            if (!is_admin()) {
                SiteFiles::maybeServe();
                SiteCode::boot();
            }
            if (class_exists(LocalBusinessOutput::class)) {
                LocalBusinessOutput::register();
            }
            StructuredDataOutput::register();
            TranslationCapture::boot();
        } catch (\Throwable $e) {
            // never break a request
        }
    }
}
