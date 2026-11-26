<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\CacheService;

/** Cache tools (group "cache"): which cache layers exist and purging them for a page or the whole site. */
final class CacheTools extends AbstractToolProvider
{
    public static function groups(): array
    {
        return ['cache' => true];
    }

    public static function guideSections(): array
    {
        return [[
            'id' => 'cache',
            'title' => 'Cache',
            'order' => 1210,
            'text' => "- get_cache_status lists the cache layers found (SiteGround Speed Optimizer, Divi static CSS, object cache drop-in). purge_cache {post_id | url | everything} purges them and reports per layer: purged (verified), requested (SiteGround: the call returns nothing, so it cannot be verified), skipped (for example SiteGround caching is off) or unavailable.\n"
                . "- Page writes through this plugin purge the saved page's URL automatically once the site wiring is active. After site-wide changes (design system, menus, logo) call purge_cache {everything: true} (needs manage_options).\n"
                . "- Preview links ask SiteGround to bypass its cache by a query parameter; this is unverified on the host's NGINX layer, so check a preview after a change.\n"
                . "- SiteGround Speed Optimizer settings, in this order: 1) measure_performance (mobile) and note the scores. 2) get_speed_settings, then apply_speed_profile {\"profile\": \"safe\", \"dry_run\": true}; show the plan; apply it with expected_state_hash (pass the hero image class in lazy_load_exclude_classes when the first image is an <img>). 3) The tool purges the cache. 4) Look at the home page and a Divi page logged out at 1440 and 390 px wide: layout, fonts, images; open the menu and the mobile menu, click sliders, tabs and accordions, send a form. 5) measure_performance again and compare. 6) Only then the \"balanced\" settings, ONE at a time with set_speed_settings (optimize_css, then optimize_javascript, then optimize_javascript_async with jQuery in async_javascript_exclude), checking the site after each. Never switch on combine_css or combine_javascript unless the user insists (known to break Divi). Settings that need SiteGround hosting are refused elsewhere.\n"
                . "- Backing out: restore_speed_settings {\"index\": 0, \"expected_state_hash\": ...} undoes the last change (get_speed_settings lists the snapshots); for one setting, set_speed_settings it back to false. If a page looks broken after a minify/defer switch, switch that one off first, purge, check again.\n",
        ]];
    }

    public static function register(ToolRegistry $registry): void
    {
        $registry->register(new Tool(
            'get_cache_status',
            'Reports which known cache layers are present on this site: SiteGround Speed Optimizer (functions found and which of its features are on or off), Divi static CSS clearing, and a persistent object-cache drop-in. Names and booleans only, never option values. Use it before purge_cache to know what a purge can reach.',
            [],
            [],
            'cache',
            Tool::RISK_READ,
            'edit_posts',
            [CacheService::class, 'status']
        ));
        $registry->register(new Tool(
            'purge_cache',
            'Purges cache layers (SiteGround Speed Optimizer, Divi static CSS, WordPress post cache). Pass exactly one of post_id, url (same site only) or everything: true (whole site, needs manage_options). The answer lists every layer with status purged, requested, skipped, unavailable or failed. Use after page edits that are not visible yet, or after site-wide changes.',
            [
                'post_id' => ['type' => 'integer', 'description' => 'Page or post whose URL to purge.'],
                'url' => ['type' => 'string', 'description' => 'A full http(s) URL on this site.'],
                'everything' => ['type' => 'boolean', 'description' => 'true = purge the whole site cache (manage_options).'],
            ],
            [],
            'cache',
            Tool::RISK_WRITE,
            'edit_posts',
            [CacheService::class, 'purge']
        ));
    }
}
