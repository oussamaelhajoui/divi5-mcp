<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Redirects\RedirectRules;
use Divi5Mcp\Wp\RedirectService;

/**
 * Redirects of the "301 Redirects" plugin (eps-301-redirects): list with problems, add, change, delete, import,
 * restore, its 404 log and a live test. Every tool works without the plugin: it then says so and how to get it.
 */
final class RedirectTools extends AbstractToolProvider
{
    const GROUP = 'redirects';

    public static function groups(): array
    {
        return [self::GROUP => true];
    }

    /** @return array<int, array{name: string, slug: string, tested: string, summary: string}> */
    public static function supportedPlugins(): array
    {
        return [[
            'name' => '301 Redirects',
            'slug' => 'eps-301-redirects',
            'tested' => '2.85',
            'summary' => 'List redirects with problems (loops, chains, duplicates, dead targets, hidden pages), add, change, delete and import them with validation and table snapshots, read the 404 log without visitor data, suggest redirects from it and test whether a redirect really fires.',
        ]];
    }

    public static function register(ToolRegistry $registry): void
    {
        $hash = ['type' => 'string', 'description' => 'state_hash from your latest list_redirects call (required unless dry_run).'];
        $dry = ['type' => 'boolean', 'description' => 'true: report what would change, change nothing.'];
        $source = ['type' => 'string', 'description' => 'Old address as a path on this site: "/old-page" (no scheme or host; trailing slash and letter case do not matter). Refused: "/", wp-admin, wp-login.php, wp-json and the REST/MCP endpoint, wp-content, wp-includes.'];
        $target = ['type' => ['string', 'integer'], 'description' => 'Where to send visitors: an absolute http(s) URL ("https://example.com/new-page/") or the id of a published page or post (follows later slug changes).'];
        $status = ['type' => ['string', 'integer'], 'description' => '301 (default, moved for good), 302 or 307 (temporary), or "inactive" (stored, not used).'];

        $registry->register(new Tool(
            'list_redirects',
            'Lists the redirects of the 301 Redirects plugin: id, source path, target (URL, or post id with its permalink), status code, active, hit counter, and per row "problems": same_as_target, loop, chain (with the final target), duplicate_source, target_missing, target_404 (internal targets only, at most ' . RedirectService::TARGET_CHECKS . ' requests per call), hides_published_page, protected_source. Paged, with a text filter; also state_hash and the table snapshots. Changes nothing.',
            [
                'search' => ['type' => 'string', 'description' => 'Only rows whose source or target contains this text.'],
                'page' => ['type' => 'integer', 'description' => 'Page number, default 1.'],
                'per_page' => ['type' => 'integer', 'description' => 'Rows per page, 1-200, default 50.'],
                'check_targets' => ['type' => 'boolean', 'description' => 'Default true: request internal URL targets that are not a published page to find 404s. false skips those requests.'],
            ],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [RedirectService::class, 'listRedirects']
        ));

        $registry->register(new Tool(
            'save_redirect',
            'Adds one redirect (no id) or changes one (id; fields left out keep their value) in the 301 Redirects plugin, through the plugin\'s own save function. Refused: protected sources, a source that already has a redirect, a loop, and a chain (the answer gives the direct target to use). Warns when the target is on another host or the source is a live published page. The whole table is snapshotted first (restore_redirects), the old address is purged from the cache and the row is read back. Call with dry_run: true first.',
            [
                'id' => ['type' => 'integer', 'description' => 'Redirect to change (list_redirects). Leave out to add a new one.'],
                'source' => $source,
                'target' => $target,
                'status' => $status,
                'dry_run' => $dry,
                'expected_state_hash' => $hash,
            ],
            [],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [RedirectService::class, 'save']
        ));

        $registry->register(new Tool(
            'delete_redirect',
            'Deletes one redirect of the 301 Redirects plugin by id. The whole table is snapshotted first, so restore_redirects {index: 0} brings it back. Call with dry_run: true first.',
            [
                'id' => ['type' => 'integer', 'description' => 'Redirect to delete (list_redirects).'],
                'dry_run' => $dry,
                'expected_state_hash' => $hash,
            ],
            ['id'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [RedirectService::class, 'delete']
        ));

        $registry->register(new Tool(
            'import_redirects',
            'Adds up to ' . RedirectRules::MAX_IMPORT . ' redirects to the 301 Redirects plugin in one call. All rows are validated together with the same rules as save_redirect (also against each other: no duplicates, loops or chains); one bad row refuses the whole call and nothing is stored. One table snapshot is taken first. Call with dry_run: true first.',
            [
                'redirects' => ['type' => 'array', 'description' => 'List of {source, target, status?}; same values as save_redirect.', 'items' => ['type' => 'object', 'properties' => ['source' => $source, 'target' => $target, 'status' => $status], 'required' => ['source', 'target']]],
                'on_existing' => ['type' => 'string', 'enum' => ['refuse', 'update', 'skip'], 'description' => 'A source that already has a redirect: "refuse" (default) stops the whole import, "update" changes that redirect, "skip" leaves it.'],
                'dry_run' => $dry,
                'expected_state_hash' => $hash,
            ],
            ['redirects'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [RedirectService::class, 'import']
        ));

        $registry->register(new Tool(
            'restore_redirects',
            'Puts the whole redirect table of the 301 Redirects plugin back to a snapshot taken before an earlier save_redirect, delete_redirect, import_redirects or restore (index 0 = newest; list_redirects lists them; the last ' . RedirectRules::SNAPSHOT_LIMIT . ' are kept). Hit counters of rows that still exist are kept. The current state becomes a new snapshot first.',
            [
                'index' => ['type' => 'integer', 'description' => 'Snapshot index (0 = newest).'],
                'dry_run' => $dry,
                'expected_state_hash' => $hash,
            ],
            ['index'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [RedirectService::class, 'restore']
        ));

        $registry->register(new Tool(
            'get_redirect_404_log',
            'Reads the 404 log of the 301 Redirects plugin grouped by requested path: path, count and last seen. The free plugin keeps only the latest 50 requests and stores no referrer. Query strings, user agents and anything about the visitor are never returned.',
            [
                'limit' => ['type' => 'integer', 'description' => 'Paths to return, 1-200, default 50 (most requested first).'],
            ],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [RedirectService::class, 'log404']
        ));

        $registry->register(new Tool(
            'suggest_redirects',
            'Proposes redirects from real data only: paths in the 301 Redirects 404 log whose last part is (nearly) the slug of exactly one published page that lives at another address. Returns source, target post, confidence and the reason; saves nothing. Limited to the latest ' . RedirectService::PAGE_SCAN . ' published items.',
            [],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [RedirectService::class, 'suggest']
        ));

        $registry->register(new Tool(
            'test_redirect',
            'Requests a path of this site from the server itself, without following redirects, and returns the HTTP status and Location header, plus whether that equals the stored redirect for the path (verdict OK, NOT WORKING, DIFFERENT). Use it after save_redirect; it also shows a page cache that still serves the old answer. Works without the redirect plugin too. The request counts as a hit.',
            [
                'path' => ['type' => 'string', 'description' => 'Path on this site, for example "/old-page" (a query string is allowed).'],
            ],
            ['path'],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [RedirectService::class, 'test']
        ));
    }

    public static function guideSections(): array
    {
        if (RedirectService::version() === null) {
            return [];
        }
        return [[
            'id' => 'redirects',
            'title' => 'Redirects',
            'order' => 1240,
            'text' => "Old addresses with the 301 Redirects plugin.\n"
                . "- When: a published page gets another slug or parent, is trashed, or two pages are merged. Add the redirect in the same task, from the old path to the page that replaces it; no replacement means no redirect (a 404 is honest).\n"
                . "- First list_redirects: it shows every rule with problems (loop, chain, duplicate_source, target_404, target_missing, hides_published_page) and gives the state_hash every write needs.\n"
                . "- save_redirect {source: \"/old-path\", target: post id or full URL, dry_run: true}, show the plan and warnings, then again with expected_state_hash. Prefer a post id as target: it follows later slug changes. 301 is the default; 302/307 only for something temporary. Several at once: import_redirects (all-or-nothing).\n"
                . "- A page that moved twice: point every old address straight at the final one (a chain is refused; the answer names the direct target).\n"
                . "- The plugin compares the whole request, query string included: /old?utm_source=x does not match the rule for /old. Letter case and a trailing slash do not matter. No wildcards in the free plugin.\n"
                . "- Refused sources: /, wp-admin, wp-login.php, wp-json and the MCP endpoint, wp-content, wp-includes.\n"
                . "- After saving: test_redirect {path} must answer \"OK\". \"NOT WORKING\" usually means a cached page: purge_cache, test again.\n"
                . "- Undo: restore_redirects {index: 0} puts the whole table back as it was before the last change.\n"
                . "- get_redirect_404_log shows which missing addresses visitors ask for; suggest_redirects matches them with published pages. Show suggestions to the user before saving them.\n",
        ]];
    }
}
