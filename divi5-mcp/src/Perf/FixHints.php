<?php
namespace Divi5Mcp\Perf;

/**
 * The one map from Lighthouse audit ids to the MCP tools that address them (fix_hint in get_lighthouse_report). Pure.
 */
final class FixHints
{
    const MAP = [
        // performance: loading
        'largest-contentful-paint-element' => 'Preload the hero image: set_site_code {preload_image: {post_id}}; use an optimised WebP (import_media, max_width 1600) and no entrance animation on the first section.',
        'prioritize-lcp-image' => 'set_site_code {preload_image: {post_id}} adds <link rel="preload" fetchpriority="high"> for the hero image.',
        'lcp-lazy-loaded' => 'The LCP image is lazy-loaded: exclude it from lazy loading (get_speed_settings / set_speed_settings on SiteGround, or the cache plugin) and preload it with set_site_code {preload_image}.',
        'render-blocking-resources' => 'Check which CSS blocks rendering; do not defer Divi\'s CSS blindly (style flash): run diagnose_style_flash, then get_divi_performance_settings / set_speed_settings. preconnect third-party origins with set_site_code {preconnect}.',
        'render-blocking-insight' => 'Check which CSS blocks rendering; run diagnose_style_flash before deferring anything; set_site_code {preconnect} for third-party origins.',
        'unused-css-rules' => 'Divi Dynamic CSS (set_divi_performance_settings {dynamic_css: "on"}) removes most unused Divi CSS; the rest is theme/plugin CSS.',
        'unused-javascript' => 'Divi Dynamic JavaScript Libraries (set_divi_performance_settings {dynamic_js_libraries: "on"}); remove unused third-party scripts (list_site_code).',
        'unminified-css' => 'Enable CSS minification in the cache plugin (set_speed_settings on SiteGround).',
        'unminified-javascript' => 'Enable JavaScript minification in the cache plugin (set_speed_settings on SiteGround).',
        'uses-optimized-images' => 'Re-import the images as WebP (import_media, max_width 1600) and swap them in with update_module.',
        'modern-image-formats' => 'import_media converts to WebP; replace the listed images with update_module.',
        'image-delivery-insight' => 'Serve smaller WebP images: import_media (max_width) and update_module.',
        'uses-responsive-images' => 'Import images at their display size (import_media max_width) instead of full-size photos.',
        'offscreen-images' => 'Lazy loading is a cache plugin setting (set_speed_settings on SiteGround).',
        'efficient-animated-content' => 'Replace animated GIFs by WebP or a video module without autoplay.',
        'uses-text-compression' => 'Server compression (gzip/brotli): set_speed_settings on SiteGround, otherwise the host.',
        'document-latency-insight' => 'Server response and compression: page caching (get_cache_status, set_speed_settings), purge_cache after changes.',
        'server-response-time' => 'Page caching: get_cache_status, set_speed_settings (SiteGround dynamic cache), purge_cache.',
        'uses-long-cache-ttl' => 'Browser caching is a server/cache plugin setting (set_speed_settings on SiteGround).',
        'cache-insight' => 'Browser caching is a server/cache plugin setting (set_speed_settings on SiteGround).',
        'font-display' => 'Divi "Improve Google Fonts Loading" (set_divi_performance_settings {google_fonts_inline: "on"}); preconnect fonts.gstatic.com with set_site_code {preconnect}.',
        'font-display-insight' => 'Divi "Improve Google Fonts Loading" (set_divi_performance_settings {google_fonts_inline: "on"}).',
        'uses-rel-preconnect' => 'set_site_code {preconnect: {origin}} for the listed origins.',
        'redirects' => 'Remove redirect chains in the SEO/redirect plugin; link to final URLs in menus (save_menu).',
        'total-byte-weight' => 'Fewer and smaller images (import_media), no autoplay background video; get_performance_hints lists them.',
        'dom-size' => 'Fewer sections, rows and modules; get_performance_hints counts them.',
        'dom-size-insight' => 'Fewer sections, rows and modules; get_performance_hints counts them.',
        'third-party-summary' => 'Third-party scripts (analytics, chat, embeds): remove or delay them (list_site_code / remove_site_code when added there).',
        'third-parties-insight' => 'Third-party scripts: remove or delay them (list_site_code / remove_site_code when added there).',
        'bootup-time' => 'JavaScript of theme and plugins: Divi Dynamic JavaScript Libraries and defer jQuery (set_divi_performance_settings).',
        'mainthread-work-breakdown' => 'JavaScript of theme and plugins: Divi Dynamic JavaScript Libraries (set_divi_performance_settings); fewer animations.',
        'long-tasks' => 'Long JavaScript tasks: fewer third-party scripts and animations; Divi Dynamic JavaScript Libraries.',
        'legacy-javascript' => 'Mostly plugin/theme code; not changed by this plugin.',
        'duplicated-javascript' => 'Two plugins load the same library; check list_site_code and the plugin list.',
        // layout shift
        'layout-shifts' => 'Shifting elements: give images fixed width/height (update_module), check for a flash of default styles (diagnose_style_flash, then set_divi_performance_settings {critical_css: "off"}).',
        'layout-shift-elements' => 'Give images fixed width/height (update_module); check diagnose_style_flash for late-loading Divi CSS.',
        'cls-culprits-insight' => 'Give images fixed width/height (update_module); check diagnose_style_flash for late-loading Divi CSS.',
        'unsized-images' => 'Give image modules a width and height (update_module).',
        'non-composited-animations' => 'Remove or simplify Divi animations on the first screen (update_module).',
        // accessibility
        'image-alt' => 'Give every image a descriptive alt text: update_media {alt} for the attachment, or the image module\'s alt with update_module.',
        'link-name' => 'Links without text (icon links, empty buttons): add a text or aria label with update_module.',
        'button-name' => 'Buttons without an accessible name: give them a text (update_module).',
        'color-contrast' => 'Raise the contrast of text and background (design system colours: set_design_system; or update_module).',
        'heading-order' => 'Use headings in order (H1, then H2, then H3): change the heading level with update_module.',
        'meta-viewport' => 'Divi blocks zooming: set_site_code {viewport_zoom: true}.',
        'html-has-lang' => 'Set the site language in WordPress (update_settings) or TranslatePress.',
        'document-title' => 'Set an SEO title: set_seo {title}.',
        'label' => 'Form fields without a label: set labels in the form module (update_module).',
        'target-size' => 'Tap targets too small or too close: larger buttons/links and more spacing (update_module).',
        'list' => 'Lists must contain only list items; rebuild the list in a text or icon-list module.',
        'frame-title' => 'Give embedded iframes a title (code/video module).',
        // best practices
        'errors-in-console' => 'Browser console errors: see the console section (source and URL); a broken snippet can be fixed with set_site_code/remove_site_code; check get_error_log for PHP errors.',
        'image-aspect-ratio' => 'Images shown in the wrong aspect ratio: crop them before import (import_media) or fix width/height (update_module).',
        'image-size-responsive' => 'Images too small for their display size: import larger versions (import_media).',
        'is-on-https' => 'Mixed content or no HTTPS: a host setting; replace http:// URLs in modules with update_module.',
        'inspector-issues' => 'See the console section and your browser\'s Issues panel.',
        // seo
        'meta-description' => 'Add a meta description: set_seo {description}.',
        'is-crawlable' => 'The page is noindex or blocked: set_seo {noindex: false}; check robots.txt with list_site_files.',
        'robots-txt' => 'robots.txt is invalid: list_site_files checks it; fix it in the SEO plugin.',
        'link-text' => 'Use descriptive link texts instead of "click here" (update_module).',
        'crawlable-anchors' => 'Links without a real href: fix the link URLs (update_module).',
        'hreflang' => 'hreflang links come from TranslatePress; check get_translation_settings.',
        'canonical' => 'Canonical URL issue: check get_seo and the SEO plugin settings.',
        'structured-data' => 'Structured data: check the SEO plugin and the local business profile.',
    ];

    public static function hint(string $auditId): string
    {
        return self::MAP[$auditId] ?? 'Not something the MCP tools change directly; see the audit description on developer.chrome.com/docs/lighthouse.';
    }

    public static function fixable(string $auditId): bool
    {
        return isset(self::MAP[$auditId]) && strpos(self::MAP[$auditId], 'not changed by this plugin') === false && strpos(self::MAP[$auditId], 'host setting') === false;
    }
}
