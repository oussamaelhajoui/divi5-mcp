<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Perf\LayoutHints;
use Divi5Mcp\Wp\PageStore;
use Divi5Mcp\Wp\PerformanceService;
use Divi5Mcp\Wp\Settings;

/** Performance tools (group "performance"): a PageSpeed Insights measurement and an offline layout check. */
final class PerformanceTools extends AbstractToolProvider
{
    public static function groups(): array
    {
        return ['performance' => true];
    }

    public static function guideSections(): array
    {
        if (!Settings::groupEnabled('performance')) {
            return [];
        }
        return [[
            'id' => 'performance',
            'title' => 'Performance',
            'order' => 1220,
            'text' => "PageSpeed, Lighthouse, Divi speed, style flash.\n"
                . "- measure_performance {post_id|url, strategy} runs Google PageSpeed Insights on a PUBLISHED page (the URL is sent to Google; drafts cannot be measured) and returns score, LCP, CLS, TBT, FCP, Speed Index and the top opportunities, each with can_fix_with_mcp and a hint. Without an API key (set_performance_settings) the shared quota is small.\n"
                . "- get_performance_hints {post_id} is an offline check of the layout (images without size, fonts, video, animations, module count, the likely hero image) and works on drafts. Typical order: build, get_performance_hints, publish, measure_performance, fix, purge_cache, measure again.\n"
                . "- get_lighthouse_report {post_id|url, strategy, categories?, section} runs one full Lighthouse report (cached 10 minutes) and returns the sections you ask for: summary (scores, lab and field vitals), opportunities (render-blocking, unused CSS/JS, LCP element and phases, CLS culprits, long tasks, third parties), console, network, accessibility, seo, diagnostics. Ask for summary first, then other sections from the cache. Every failed audit has fix_hint naming the tool to use. Pass refresh: true after a fix.\n"
                . "- Lighthouse loads the page once without interaction. For LIVE console errors and the network during clicks, scrolling, menus and forms, also use your own browser tooling (Playwright or the browser pane): open the page logged out, read the console and network while interacting, and compare with the report's console and network sections.\n"
                . "- Flash of default styles (blue Divi buttons/default colours first, then the design; high CLS): run diagnose_style_flash {post_id}. It names the cause: Divi Critical CSS deferring the stylesheet, module/global colour CSS arriving after the first module, or an optimizer combining/deferring CSS. Fix with set_divi_performance_settings (dry_run first; usually critical_css \"off\" or critical_threshold_height \"High\", or inline_stylesheet \"on\") or the optimizer setting (set_speed_settings), then purge_cache. Verify with a throttled reload (Slow 4G, cache disabled) in your own browser and get_lighthouse_report {section: \"opportunities\", refresh: true}; restore_divi_performance_settings undoes.\n",
        ]];
    }

    public static function register(ToolRegistry $registry): void
    {
        $registry->register(new Tool(
            'measure_performance',
            'Measures a PUBLISHED page of this site with Google PageSpeed Insights (Lighthouse lab data): score 0-100, LCP, CLS, TBT, FCP, Speed Index, and the top opportunities and diagnostics with savings, each with can_fix_with_mcp (true when a tool of this plugin can fix it) and a hint. This sends the page URL to Google (googleapis.com); nothing else leaves the site. Drafts cannot be measured: publish first, or use get_performance_hints. Takes up to a minute. Without an API key (set_performance_settings) the quota shared by everyone applies and 429 is possible. Pass exactly one of post_id or url (same site).',
            [
                'post_id' => ['type' => 'integer', 'description' => 'Published page or post.'],
                'url' => ['type' => 'string', 'description' => 'Published URL on this site.'],
                'strategy' => ['type' => 'string', 'enum' => ['mobile', 'desktop'], 'description' => 'Default mobile.'],
            ],
            [],
            'performance',
            Tool::RISK_READ,
            'edit_posts',
            [PerformanceService::class, 'measure']
        ));
        $registry->register(new Tool(
            'get_lighthouse_report',
            'Runs Google PageSpeed Insights (full Lighthouse) on a PUBLISHED page once and returns compact sections (every response is capped at 20 KB: rows that do not fit are left out and "truncated" says how many and how to get them with section, offset/limit or network_top): summary (category scores for performance, accessibility, best-practices, seo; lab and field core web vitals), opportunities (savings, render-blocking resources, unused CSS/JS, LCP element and its phases, CLS culprits with the shifting elements, long tasks, third parties), console (every browser console error with source and URL), network (requests with type, status, size, start/end, priority; failed first, top N, totals per type), accessibility and seo (failed audits with the offending elements), diagnostics. Each failed audit has fix_hint (the MCP tool that fixes it). The report is cached 10 minutes per URL, strategy and categories: ask for more sections without a new measurement; refresh: true measures again. Sends the page URL to Google; needs a public site. Pass exactly one of post_id or url.',
            [
                'post_id' => ['type' => 'integer', 'description' => 'Published page or post.'],
                'url' => ['type' => 'string', 'description' => 'Published URL on this site.'],
                'strategy' => ['type' => 'string', 'enum' => ['mobile', 'desktop'], 'description' => 'Default mobile.'],
                'categories' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['performance', 'accessibility', 'best-practices', 'seo']], 'description' => 'Default all four.'],
                'section' => ['type' => ['string', 'array'], 'items' => ['type' => 'string', 'enum' => ['summary', 'opportunities', 'console', 'network', 'accessibility', 'seo', 'diagnostics']], 'description' => 'One section or a list. Default summary.'],
                'network_sort' => ['type' => 'string', 'enum' => ['size', 'start'], 'description' => 'network section: sort by transfer size (default) or start time.'],
                'network_top' => ['type' => 'integer', 'description' => 'network section: number of requests listed (default 25, max 60).'],
                'offset' => ['type' => 'integer', 'description' => 'Skip this many rows of the main list of each section (savings, errors, top requests, failed audits, diagnostics); truncated.next_pages gives the value.'],
                'limit' => ['type' => 'integer', 'description' => 'At most this many rows of the main list of each section (max 60).'],
                'refresh' => ['type' => 'boolean', 'description' => 'true: ignore the 10-minute cache and measure again.'],
            ],
            [],
            'performance',
            Tool::RISK_READ,
            'edit_posts',
            [PerformanceService::class, 'lighthouse']
        ));
        $registry->register(new Tool(
            'set_performance_settings',
            'Stores or removes the Google API key used by measure_performance and get_lighthouse_report (option, not autoloaded). The owner can also store it in wp-admin > Settings > Divi 5 MCP without pasting it in a chat. The key is never shown again: the answer only says has_key. Pass psi_api_key "" to remove it. Needs manage_options.',
            ['psi_api_key' => ['type' => 'string', 'description' => 'Google API key with the PageSpeed Insights API enabled, or "" to remove.']],
            ['psi_api_key'],
            'performance',
            Tool::RISK_WRITE,
            'manage_options',
            [PerformanceService::class, 'setSettings']
        ));
        $registry->register(new Tool(
            'get_performance_hints',
            'Offline performance check of a page layout, no request to anyone and also for drafts: number of modules, images and the ones without declared width and height, distinct font families, videos and background videos, animations, and the likely above-the-fold (hero) image, with hints and fixes. Use before publishing; use measure_performance afterwards for real numbers.',
            ['post_id' => ['type' => 'integer', 'description' => 'ID of the page or post.']],
            ['post_id'],
            'performance',
            Tool::RISK_READ,
            'edit_posts',
            [self::class, 'hints']
        ));
    }

    public static function hints(array $args): array
    {
        $id = ContentTools::intArg($args, 'post_id', 0);
        $loaded = ContentTools::guard(function () use ($id) {
            return PageStore::load($id, false);
        });
        $out = LayoutHints::analyze($loaded['layout']->roots());
        $out = ['post_id' => (int) $loaded['post']->ID, 'status' => (string) $loaded['post']->post_status] + $out;
        if (!$loaded['layout']->isComplete()) {
            $out['warning'] = 'This page could not be parsed completely (' . (string) $loaded['layout']->incompleteReason() . '), so the hints may miss content.';
        }
        return $out;
    }
}
