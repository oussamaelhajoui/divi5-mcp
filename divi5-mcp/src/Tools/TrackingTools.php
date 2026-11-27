<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Tracking\GtmRules;
use Divi5Mcp\Tracking\ReportRules;
use Divi5Mcp\Tracking\SiteKitRules;
use Divi5Mcp\Wp\Settings;
use Divi5Mcp\Wp\Tracking\Gtm4wp;
use Divi5Mcp\Wp\Tracking\SiteKit;
use Divi5Mcp\Wp\Tracking\SiteKitReports;
use Divi5Mcp\Wp\Tracking\TrackingAudit;

/**
 * Google tagging (group "tracking"): Site Kit by Google and GTM4WP. Status, an audit of the rendered front page,
 * settings with snapshots, and Search Console / Analytics reports through Site Kit. Every tool works without the
 * plugins: it then says so.
 */
final class TrackingTools extends AbstractToolProvider
{
    const GROUP = 'tracking';

    public static function groups(): array
    {
        return [self::GROUP => true];
    }

    /** @return array<int, array{name: string, slug: string, tested: string, summary: string}> */
    public static function supportedPlugins(): array
    {
        return [
            ['name' => 'Site Kit by Google', 'slug' => 'google-site-kit', 'tested' => '1.192.0', 'summary' => 'Shows which Google modules are connected and their IDs, finds double or missing tags on the front page, switches snippet placement, excluded users, consent mode and conversion tracking, and reads Search Console and Analytics reports through Site Kit; accounts, properties and tokens stay with the owner.'],
            ['name' => 'GTM4WP (Google Tag Manager for WordPress)', 'slug' => 'duracelltomi-google-tag-manager', 'tested' => '2.1.1', 'summary' => 'Reads and changes every setting of its settings screens (containers, placement, data layer, events, integrations, consent mode) through the plugin\'s own settings code, with snapshots to undo; environment parameters and the Google Data Manager stay with the owner.'],
        ];
    }

    public static function guideSections(): array
    {
        if (!Settings::groupEnabled(self::GROUP)) {
            return [];
        }
        return [[
            'id' => 'tracking',
            'title' => 'Tracking',
            'order' => 1260,
            'text' => "Google tags: Site Kit, GTM4WP, audit.\n"
                . "- Start with get_tracking_status: which of Site Kit by Google and GTM4WP are active, the connected modules with their IDs (GA4 measurement ID, Tag Manager container, Search Console property), who places which snippet, consent mode, and the tag IDs inside site code snippets.\n"
                . "- audit_tracking reads the front page as a logged-out visitor and lists findings (what, where it comes from, fix, tool): the same container or measurement ID loaded twice (Site Kit + GTM4WP + a hand-placed snippet), GA4 placed directly next to a container (may double count; cannot be proven from the site), no tag at all, noscript iframe missing or not after <body>, consent mode off while a consent plugin is active, logged-in users tracked, more than one data layer name. Run it after every change, after purge_cache.\n"
                . "- One tag, one place: when a Tag Manager container is used, let exactly one of GTM4WP, Site Kit or a site code snippet load it, and send GA4 either through the container or directly, not both.\n"
                . "- Site Kit: get_site_kit_settings, then set_site_kit_settings {changes, dry_run, expected_state_hash}. Settable: " . implode(', ', array_keys(SiteKitRules::SETTABLE)) . ". Connecting Google, choosing an account, property or container and connecting modules are owner-only (listed under not_settable with the wp-admin place). restore_site_kit_settings {index: 0} undoes.\n"
                . "- GTM4WP (2.x): get_gtm_settings lists every setting of the installed version by its option key; set_gtm_settings {changes: {key: value}, containers: [{id: \"GTM-XXXXXXX\"}], dry_run, expected_state_hash}. Placement: " . implode(', ', GtmRules::PLACEMENTS) . " (body_open_auto puts the noscript iframe right after <body>; Divi supports it). Only use a container ID the owner gave you: another container receives all the site's data. Environment parameters (gtm_auth, gtm_preview) and the Google Data Manager are owner-only. restore_gtm_settings {index: 0} undoes.\n"
                . "- Reports: get_search_console_report {days|start_date+end_date, dimensions, limit} and get_analytics_report {days, metrics, dimensions, limit} ask Site Kit, at most " . ReportRules::MAX_DAYS . " days and " . ReportRules::MAX_ROWS . " rows, aggregated numbers only. They work when the WordPress user of this connection signed in to Google in Site Kit or has a role the owner shared the dashboard with; otherwise the answer says so.\n"
                . "- No plugin: a container or gtag snippet goes in with set_site_code (head; the noscript part at body_open). Third-party requests and their cost: get_lighthouse_report {section: \"opportunities\"}.\n"
                . "- Secrets (tokens, client secrets, API keys, verification tokens, the Google account) are never returned or accepted.\n",
        ]];
    }

    public static function register(ToolRegistry $registry): void
    {
        $dry = ['type' => 'boolean', 'description' => 'true: report what would change, change nothing.'];
        $index = ['type' => 'integer', 'description' => 'Snapshot index (0 = newest).'];
        $skHash = ['type' => 'string', 'description' => 'state_hash from your latest get_site_kit_settings call (required unless dry_run).'];
        $gtmHash = ['type' => 'string', 'description' => 'state_hash from your latest get_gtm_settings call (required unless dry_run).'];
        $range = [
            'days' => ['type' => 'integer', 'description' => 'Number of days back from yesterday, 1-' . ReportRules::MAX_DAYS . ' (default 28). Or pass start_date and end_date.'],
            'start_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD.'],
            'end_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD; the range is at most ' . ReportRules::MAX_DAYS . ' days.'],
            'limit' => ['type' => 'integer', 'description' => 'Rows, 1-' . ReportRules::MAX_ROWS . ' (default 10).'],
        ];

        $registry->register(new Tool(
            'get_tracking_status',
            'Reads the Google tagging set-up: whether Site Kit by Google and GTM4WP are active and their versions; for Site Kit whether setup is complete, each module (Search Console, Analytics 4, Tag Manager, AdSense, Ads, PageSpeed Insights, Sign in with Google, Reader Revenue Manager) with active/connected and its non-secret settings (measurement, property and container IDs, whether Site Kit places the snippet, excluded users), consent mode and conversion tracking; for GTM4WP the containers, placement, data layer name, consent mode and the switches that are on per module; plus tag IDs in site code snippets and active consent plugins. Never returns tokens, secrets or the Google account. Changes nothing.',
            [],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [TrackingAudit::class, 'status']
        ));
        $registry->register(new Tool(
            'audit_tracking',
            'Finds real tagging problems by fetching the front page as a logged-out visitor and comparing it with the Site Kit, GTM4WP and site code settings: the same Tag Manager container or GA4 measurement ID loaded twice, GA4 placed directly next to a container (warning: cannot be proven), no tag at all, noscript iframe missing or not after <body>, consent mode off while a consent plugin is active, logged-in users tracked, more than one data layer name. Each finding has what, where it comes from, fix and the tool to use. Checks the front page only; tags fired inside a container are not visible. Changes nothing.',
            [],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [TrackingAudit::class, 'audit']
        ));

        $registry->register(new Tool(
            'get_site_kit_settings',
            'Reads the Site Kit settings these tools may change (' . implode(', ', array_keys(SiteKitRules::SETTABLE)) . ') with their current value and what each does, the owner-only things with the wp-admin place for each (not_settable), state_hash and the snapshots. Changes nothing.',
            [],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [SiteKit::class, 'read']
        ));
        $registry->register(new Tool(
            'set_site_kit_settings',
            'Changes Site Kit settings from a closed list: snippet placement per module, excluded user groups, consent mode and its regions, conversion tracking, the admin bar menu and the usage-data opt-in. Writes through Site Kit\'s own storage (its sanitizers apply), snapshots the previous values, purges the cache and reads every value back ("verified"). Linking or changing a Google account, property, container or Search Console site, connecting or disconnecting a module and resetting Site Kit are refused: the owner does those in wp-admin. Call with dry_run: true first.',
            [
                'changes' => ['type' => 'object', 'description' => '{setting: value}: true/false for switches; analytics_tracking_disabled and adsense_auto_ads_disabled: a list out of "loggedinUsers", "contentCreators"; consent_mode_regions: a list of codes such as "NL" or "US-CA".'],
                'dry_run' => $dry,
                'expected_state_hash' => $skHash,
            ],
            ['changes'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [SiteKit::class, 'set']
        ));
        $registry->register(new Tool(
            'restore_site_kit_settings',
            'Puts the Site Kit settings these tools can change back to a snapshot taken before an earlier set_site_kit_settings or restore (index 0 = newest; get_site_kit_settings lists them). The current values become a new snapshot first.',
            ['index' => $index, 'dry_run' => $dry, 'expected_state_hash' => $skHash],
            ['index'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [SiteKit::class, 'restore']
        ));

        $registry->register(new Tool(
            'get_gtm_settings',
            'Reads GTM4WP (Google Tag Manager for WordPress 2.x): the containers (ID, custom domain and path, environment_configured true/false; the environment parameters themselves are never shown), every setting of its settings screens by option key with value, type, label and choices, grouped per module (container, page variables, events, integrations, consent mode, blacklist), the owner-only settings, state_hash and the snapshots. Changes nothing.',
            [],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [Gtm4wp::class, 'read']
        ));
        $registry->register(new Tool(
            'set_gtm_settings',
            'Changes GTM4WP settings: any setting get_gtm_settings lists (switches true/false, placement ' . implode(' | ', GtmRules::PLACEMENTS) . ', data layer name, roles to exclude, consent mode defaults, blacklist/whitelist lists) and the container list. Saves through the plugin\'s own settings code (its validation decides; a refused value is listed under failed), snapshots the previous values, purges the cache and reads every value back. A changed container ID is allowed but warned about: another container then receives the site\'s data. Environment parameters (gtm_auth, gtm_preview) and the Google Data Manager are owner-only. Call with dry_run: true first.',
            [
                'changes' => ['type' => 'object', 'description' => '{option key: value} as listed by get_gtm_settings, e.g. {"gtm-code-placement": "body_open_auto", "integrate-consent-mode": true}.'],
                'containers' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'The complete new container list: [{"id": "GTM-XXXXXXX", "domain"?: host of a server-side container, "path"?: custom loader path, "omit_id"?: true}]. A container that keeps its ID keeps its environment parameters. [] removes every container.'],
                'dry_run' => $dry,
                'expected_state_hash' => $gtmHash,
            ],
            [],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [Gtm4wp::class, 'set']
        ));
        $registry->register(new Tool(
            'restore_gtm_settings',
            'Puts the GTM4WP settings and container list back to a snapshot taken before an earlier set_gtm_settings or restore (index 0 = newest; get_gtm_settings lists them), through the same write path. The current values become a new snapshot first. Environment parameters are not part of a snapshot.',
            ['index' => $index, 'dry_run' => $dry, 'expected_state_hash' => $gtmHash],
            ['index'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [Gtm4wp::class, 'restore']
        ));

        $registry->register(new Tool(
            'get_search_console_report',
            'Google Search numbers of this site through Site Kit: clicks, impressions, CTR and average position for the top rows by ' . implode(', ', ReportRules::SEARCH_DIMENSIONS) . ' (at most 2 dimensions, ' . ReportRules::MAX_ROWS . ' rows, ' . ReportRules::MAX_DAYS . ' days). Site Kit fetches the data with the Google authorisation it holds for the WordPress user of this connection (or the module owner\'s when the dashboard is shared with that user\'s role); if that user has neither, the answer says so. Aggregated numbers only.',
            $range + [
                'dimensions' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ReportRules::SEARCH_DIMENSIONS], 'description' => 'Default ["query"].'],
                'page_url' => ['type' => 'string', 'description' => 'Optional: only this page of the site (full URL).'],
            ],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [SiteKitReports::class, 'searchConsole']
        ));
        $registry->register(new Tool(
            'get_analytics_report',
            'Google Analytics 4 numbers of the connected property through Site Kit: the chosen metrics (' . implode(', ', ReportRules::ANALYTICS_METRICS) . ') in total and per row of up to 2 dimensions (' . implode(', ', ReportRules::ANALYTICS_DIMENSIONS) . '), at most ' . ReportRules::MAX_ROWS . ' rows and ' . ReportRules::MAX_DAYS . ' days. Uses the Google authorisation Site Kit holds for the WordPress user of this connection, or the module owner\'s when the dashboard is shared; otherwise the answer says so. Aggregated numbers only, no user-level data.',
            $range + [
                'metrics' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ReportRules::ANALYTICS_METRICS], 'description' => 'Default ["totalUsers", "sessions", "screenPageViews"]; at most 5. Rows are sorted by the first metric.'],
                'dimensions' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ReportRules::ANALYTICS_DIMENSIONS], 'description' => 'Default none (totals only).'],
            ],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [SiteKitReports::class, 'analytics']
        ));
    }
}
