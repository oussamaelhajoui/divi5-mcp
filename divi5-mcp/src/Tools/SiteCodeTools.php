<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\SiteCodeService;

/** Site code snippets in the head, after body open and before body close (group "site_code", on by default). */
final class SiteCodeTools extends AbstractToolProvider
{
    const GROUP = 'site_code';

    public static function groups(): array
    {
        return [self::GROUP => true];
    }

    /**
     * One topic for the site tools of 0.11.0 (site code, root text files, error log): the core guide lists every topic
     * on one line and its byte budget is nearly full, so they share a line.
     */
    public static function guideSections(): array
    {
        // Only the parts whose tool group is switched on (a topic must not send the model to tools it cannot call).
        $parts = [];
        if (\Divi5Mcp\Wp\Settings::groupEnabled(self::GROUP)) {
            $parts['Site code'] = "Site code (group site_code): head, body-open and footer code without theme files. Never write PHP or functions.php for a preload, meta tag, verification tag or tracking script: use set_site_code.\n"
                . "- list_site_code shows the snippets, their hash and the snapshots. set_site_code {content|preload_image|preconnect|viewport_zoom, label, location head|body_open|footer, scope \"site\" or [post ids], enabled, priority, dry_run, expected_hash} creates or (with id) changes one snippet; fields left out stay.\n"
                . "- Prefer the typed shortcuts: preload_image {post_id} (preloads the page's hero image with fetchpriority high and srcset; scoped to that page; run again after changing the hero), preconnect {origin} (e.g. https://fonts.gstatic.com), viewport_zoom: true (replaces Divi's non-zoomable viewport meta; fixes the Lighthouse accessibility audit).\n"
                . "- content is HTML of link, meta, style, script and noscript tags only, max 20 KB; PHP is refused. Snippets run on the front end only.\n"
                . "- Every write snapshots the set first and purges the cache site-wide; restore_site_code {index: 0} undoes the last change. Use dry_run first for site-wide scripts and check the page source afterwards.\n";
        }
        if (\Divi5Mcp\Wp\Settings::groupEnabled('seo')) {
            $parts['text files'] = SiteFileTools::guideText();
        }
        if (\Divi5Mcp\Wp\Settings::groupEnabled('inspect')) {
            $parts['error log'] = ErrorLogTools::guideText();
        }
        if ($parts === []) {
            return [];
        }
        return [[
            'id' => 'site_tools',
            'title' => 'Site tools',
            'order' => 1250,
            'text' => ucfirst(strtolower(implode(', ', array_keys($parts)))) . ".\n" . implode('', $parts),
        ]];
    }

    public static function register(ToolRegistry $registry): void
    {
        $registry->register(new Tool(
            'list_site_code',
            'Lists the site code snippets (head, body_open, footer) with content, scope, enabled and priority, the set hash for expected_hash, the snapshots for restore_site_code and whether Divi prints its own viewport meta. Needs manage_options and unfiltered_html.',
            [],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'unfiltered_html',
            [SiteCodeService::class, 'listCode']
        ));
        $registry->register(new Tool(
            'set_site_code',
            'Creates or changes one front-end snippet printed in the head, right after <body> or before </body>, site-wide or on chosen posts. Use this instead of editing functions.php or theme files. Pass exactly one of: content (HTML of link/meta/style/script/noscript tags, max 20 KB, never PHP), preload_image {post_id} (preload of the page\'s hero image), preconnect {origin, crossorigin?}, viewport_zoom: true (replaces Divi\'s user-scalable=0 viewport meta with a zoomable one). Pass id to change an existing snippet (fields left out stay). The set is snapshotted first (restore_site_code) and the cache is purged site-wide. Use dry_run: true to check first. Needs manage_options and unfiltered_html.',
            [
                'id' => ['type' => 'string', 'description' => 'Snippet id (lowercase, digits, - and _). Existing id: change it. New id or left out: create (the id is derived from the label or the shortcut).'],
                'label' => ['type' => 'string', 'description' => 'Short description, max 80 characters.'],
                'location' => ['type' => 'string', 'enum' => ['head', 'body_open', 'footer'], 'description' => 'Default head. Typed shortcuts are always head.'],
                'scope' => ['type' => ['string', 'array'], 'items' => ['type' => 'integer'], 'description' => '"site" (default) or a list of post ids.'],
                'content' => ['type' => 'string', 'description' => 'HTML: link, meta, style, script and noscript elements only (iframe/img only inside noscript). No PHP.'],
                'preload_image' => ['type' => 'object', 'properties' => ['post_id' => ['type' => 'integer']], 'description' => 'Preload the first section background or first image of this page (fetchpriority high, imagesrcset/imagesizes when WordPress has sizes). Scope defaults to that page.'],
                'preconnect' => ['type' => 'object', 'properties' => ['origin' => ['type' => 'string'], 'crossorigin' => ['type' => 'boolean']], 'description' => 'Origin only, e.g. https://fonts.gstatic.com; crossorigin default true.'],
                'viewport_zoom' => ['type' => 'boolean', 'description' => 'true: a zoomable viewport meta instead of Divi\'s.'],
                'enabled' => ['type' => 'boolean', 'description' => 'Default true for a new snippet.'],
                'priority' => ['type' => 'integer', 'description' => '-100..100, lower prints first. Default 10.'],
                'dry_run' => ['type' => 'boolean', 'description' => 'true: validate and show the result; store nothing.'],
                'expected_hash' => ['type' => 'string', 'description' => 'Optional: the hash from list_site_code; refused when the set changed meanwhile.'],
            ],
            [],
            self::GROUP,
            Tool::RISK_WRITE,
            'unfiltered_html',
            [SiteCodeService::class, 'set']
        ));
        $registry->register(new Tool(
            'remove_site_code',
            'Removes one site code snippet by id. The set is snapshotted first (restore_site_code {index: 0} brings it back). dry_run: true shows what would be removed.',
            [
                'id' => ['type' => 'string'],
                'dry_run' => ['type' => 'boolean'],
                'expected_hash' => ['type' => 'string'],
            ],
            ['id'],
            self::GROUP,
            Tool::RISK_WRITE,
            'unfiltered_html',
            [SiteCodeService::class, 'remove']
        ));
        $registry->register(new Tool(
            'restore_site_code',
            'Puts back a snapshot of the whole snippet set (index 0 = the state before the last change; list_site_code lists 20). The current set becomes a new snapshot first. dry_run: true shows the snippets it would restore.',
            [
                'index' => ['type' => 'integer'],
                'dry_run' => ['type' => 'boolean'],
            ],
            ['index'],
            self::GROUP,
            Tool::RISK_WRITE,
            'unfiltered_html',
            [SiteCodeService::class, 'restore']
        ));
    }
}
