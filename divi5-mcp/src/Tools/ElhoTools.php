<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Elho\PageRules;
use Divi5Mcp\Elho\QuoteRules;
use Divi5Mcp\Elho\SiteRules;
use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\Elho\ElhoAudit;
use Divi5Mcp\Wp\Elho\ElhoPages;
use Divi5Mcp\Wp\Elho\ElhoQuotes;
use Divi5Mcp\Wp\Elho\ElhoSettings;
use Divi5Mcp\Wp\Elho\Plugin;
use Divi5Mcp\Wp\Settings;

/**
 * The settings of the plugin "Elho Modules for Divi 5" that are not module fields. Group "elho": the page settings
 * (SEO, design style, image rules), the site-wide SEO defaults, the uninstall switch, the audit and counts of the
 * quote requests. Group "site_code": the code fields, under the rules of set_site_code. Group "elho_entries" (off by
 * default): the quote requests themselves, which are personal data. Every tool works without the plugin and then says
 * so. No tool changes, deletes, exports or mails a request. Its modules are described in Design\ElhoModules.
 */
final class ElhoTools extends AbstractToolProvider
{
    const GROUP = 'elho';
    const ENTRIES_GROUP = 'elho_entries';
    const CODE_GROUP = SiteCodeTools::GROUP;

    public static function groups(): array
    {
        return [self::GROUP => true, self::ENTRIES_GROUP => false];
    }

    public static function guideSections(): array
    {
        if (!Settings::groupEnabled(self::GROUP) || Plugin::version() === null) {
            return [];
        }
        return [[
            'id' => 'elho',
            'title' => 'Elho Modules for Divi 5 (settings)',
            'order' => 1246,
            'text' => "Settings, page SEO, code fields and quote requests of the plugin. Its modules are in the topic third_party_modules.\n"
                . "- Read first: get_elho_page_settings {post_id} (every page setting, who prints each SEO tag, the preload links the plugin prints, the code fields, state_hash, snapshots), get_elho_settings (site-wide SEO defaults, provider_mode, the uninstall switch) and audit_elho (problems with a fix each).\n"
                . "- SEO has two homes. The SEO plugin (get_seo, set_seo) is the normal one. Elho's own page SEO fields print only when no SEO plugin is found, or when the page (seo_override) or the site (provider_mode) says \"always\"; \"always\" next to an SEO plugin doubles the tags. who_prints in get_elho_page_settings names the system per tag (description, canonical, robots, og:title, og:description, og:image); set_elho_page_settings warns when a value you write is not the one printed. With an SEO plugin active, write SEO with set_seo and leave the Elho fields empty unless the owner wants them as a fallback. audit_seo reports a page where both hold another value (elho_seo).\n"
                . "- Change page settings: set_elho_page_settings {post_id, changes: {setting: value}, dry_run: true}, show the result, then again with expected_state_hash. Settings: " . implode(', ', PageRules::settableKeys()) . ". Images are attachment IDs (list_media). Undo: restore_elho_page_settings {post_id, index: 0}.\n"
                . "- Image rules: the first rule with preload: true is the desktop hero (LCP) image; mobile_image_id is the hero on phones (preloaded up to 980px). Preload only what is visible without scrolling. The answer shows the exact <link rel=\"preload\"> tags. Do not also add set_site_code preload_image for the same page: on the front page the plugin removes other high-priority image preloads.\n"
                . "- Code (head, after <body>, before </body>) runs scripts on the front end: set_elho_code {post_id, head|body_open|footer} for one page, or without post_id for the plugin's site-wide head code; group site_code, the same rules as set_site_code (link, meta, style, script, noscript; no PHP). Prefer set_site_code for new code so it lives in one place; use set_elho_code to read, change or remove what is already in the plugin. Undo: restore_elho_code.\n"
                . "- Site-wide: set_elho_settings {changes} for provider_mode and the SEO defaults; restore_elho_settings to undo. delete_data_on_uninstall decides whether deleting the plugin also deletes the quote requests and page settings: switching it off is a normal change, switching it on is " . SiteRules::UNINSTALL_TOOL . " (dangerous tool: preview, then the code after the user agreed).\n"
                . "- Quote form (module " . QuoteRules::MODULE . "): recipientEmail is where every request with the visitor's details is mailed. Only the owner decides it. update_module, insert_module, replace_page and create_page refuse a new recipient unless you pass confirm_recipient_change: true after the user agreed; the refusal names the old and the new address. Leave the mail subjects, templates and the confirmation switch alone unless asked. After a successful request the form pushes the dataLayer event \"" . QuoteRules::EVENT . "\" (no personal data); a Tag Manager trigger on that custom event measures it.\n"
                . "- Requests: get_elho_quote_requests_summary gives counts only. get_elho_quote_requests (group elho_entries, off by default) lists requests with names, e-mail addresses and personal answers masked; use it only when the user asks, unmask only on their explicit request. Requests cannot be changed, deleted, exported or mailed here.\n",
        ]];
    }

    public static function register(ToolRegistry $registry): void
    {
        $postId = ['type' => 'integer', 'description' => 'ID of the page (list_content).'];
        $dry = ['type' => 'boolean', 'description' => 'true: report what would change, change nothing.'];
        $pageHash = ['type' => 'string', 'description' => 'state_hash from your latest get_elho_page_settings call for this page (required unless dry_run).'];
        $siteHash = ['type' => 'string', 'description' => 'state_hash from your latest get_elho_settings call (required unless dry_run).'];
        $index = ['type' => 'integer', 'description' => 'Snapshot index (0 = newest).'];

        $registry->register(new Tool(
            'get_elho_page_settings',
            'Reads what Elho Modules for Divi 5 stores for one page: SEO fields, design style, image rules and code fields. Says per SEO tag which system prints it on the front end (Elho, the SEO plugin or WordPress), shows the preload links the plugin prints, and returns state_hash and the page\'s snapshots. Pages only; says so when the plugin is not active. Changes nothing.',
            ['post_id' => $postId],
            ['post_id'],
            self::GROUP,
            Tool::RISK_READ,
            'edit_pages',
            [ElhoPages::class, 'read']
        ));

        $registry->register(new Tool(
            'set_elho_page_settings',
            'Changes page settings of Elho Modules for Divi 5 through the plugin\'s own save code, snapshots the previous values and reports per setting what was asked and what was stored. Settable: ' . implode(', ', PageRules::settableKeys()) . '. Warns when an SEO value you write is printed by another system (an active SEO plugin) and shows the preload links after an image change. Refused: an attachment that is not an image, a design style the plugin does not know, and the code fields (use set_elho_code). Call with dry_run: true first.',
            [
                'post_id' => $postId,
                'changes' => ['type' => 'object', 'description' => '{setting: value}. meta_description, og_title, og_description: text ("" clears). canonical: address or "". robots: ' . implode(' | ', PageRules::ROBOTS) . '. seo_override: ' . implode(' | ', PageRules::MODES) . '. og_image, mobile_image_id: attachment ID or 0. design_style: "none" or a profile slug; design_override: true/false. image_rules: [{attachment_id, fetchpriority auto|high|low, loading default|lazy|eager, decoding default|async|sync, preload true|false}].'],
                'dry_run' => $dry,
                'expected_state_hash' => $pageHash,
            ],
            ['post_id', 'changes'],
            self::GROUP,
            Tool::RISK_WRITE,
            'edit_pages',
            [ElhoPages::class, 'set']
        ));

        $registry->register(new Tool(
            'restore_elho_page_settings',
            'Puts the Elho page settings of one page back to a snapshot (index 0 = newest; get_elho_page_settings lists them), through the same write path as set_elho_page_settings. A snapshot is taken before every change of the page\'s settings and before a restore. The code fields are not restored here (restore_elho_code).',
            [
                'post_id' => $postId,
                'index' => $index,
                'dry_run' => $dry,
                'expected_state_hash' => $pageHash,
            ],
            ['post_id', 'index'],
            self::GROUP,
            Tool::RISK_WRITE,
            'edit_pages',
            [ElhoPages::class, 'restore']
        ));

        $registry->register(new Tool(
            'get_elho_settings',
            'Reads the site-wide settings of Elho Modules for Divi 5: SEO defaults, provider_mode, the head code and the uninstall switch. provider_mode decides who prints the SEO tags when an SEO plugin is active; the answer also says what an uninstall would delete, the stored version (read-only), the SEO plugin found, state_hash and the snapshots. Says so when the plugin is not active. Changes nothing.',
            [],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [ElhoSettings::class, 'read']
        ));

        $registry->register(new Tool(
            'set_elho_settings',
            'Changes site-wide settings of Elho Modules for Divi 5 through the plugin\'s own settings check, snapshots the previous values and reports what was asked and what was stored. Settable: ' . implode(', ', SiteRules::settableKeys()) . '. Refused: delete_data_on_uninstall true (use ' . SiteRules::UNINSTALL_TOOL . '), the head code (use ' . SiteRules::CODE_TOOL . '), the stored version, and an Open Graph image that is not an image. Call with dry_run: true first.',
            [
                'changes' => ['type' => 'object', 'description' => '{setting: value}. provider_mode: ' . implode(' | ', PageRules::MODES) . '. robots: ' . implode(' | ', PageRules::ROBOTS) . '. meta_description, og_title, og_description: text. canonical: address or "". og_image: attachment ID or 0. delete_data_on_uninstall: false.'],
                'dry_run' => $dry,
                'expected_state_hash' => $siteHash,
            ],
            ['changes'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [ElhoSettings::class, 'set']
        ));

        $registry->register(new Tool(
            'restore_elho_settings',
            'Puts the site-wide settings of Elho Modules for Divi 5 back to a snapshot (index 0 = newest; get_elho_settings lists them), through the same write path as set_elho_settings. The current values become a new snapshot first. Never switches delete_data_on_uninstall on and never restores the head code (restore_elho_code).',
            [
                'index' => $index,
                'dry_run' => $dry,
                'expected_state_hash' => $siteHash,
            ],
            ['index'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [ElhoSettings::class, 'restore']
        ));

        $registry->register(new Tool(
            SiteRules::UNINSTALL_TOOL,
            'Switches on "delete all plugin data on uninstall" of Elho Modules for Divi 5: from then on, deleting the plugin in wp-admin permanently removes every stored quote request and the Elho page settings. The preview counts what would be lost. Nothing is deleted by this tool itself; set_elho_settings switches it off again.',
            ['expected_state_hash' => ['type' => 'string', 'description' => 'state_hash from your latest get_elho_settings call (required).']],
            ['expected_state_hash'],
            self::GROUP,
            Tool::RISK_DANGEROUS,
            'manage_options',
            [ElhoSettings::class, 'enableUninstall'],
            [ElhoSettings::class, 'previewUninstall']
        ));

        $code = static function (string $where): array {
            return ['type' => 'string', 'description' => 'HTML printed ' . $where . ': link, meta, style, script and noscript elements only (iframe/img only inside noscript), max 20 KB, never PHP. "" removes the code.'];
        };
        $registry->register(new Tool(
            SiteRules::CODE_TOOL,
            'Sets the code fields of Elho Modules for Divi 5, which run on the front end: with post_id the head, body_open and footer code of that page, without post_id the plugin\'s site-wide head code. The content is checked with the rules of set_site_code, stored through the plugin\'s own save code and read back; the previous code is kept as a snapshot. Warns when site code snippets of this server print on the same page. Needs manage_options and unfiltered_html. Call with dry_run: true first.',
            [
                'post_id' => ['type' => 'integer', 'description' => 'ID of the page. Leave out for the site-wide head code.'],
                'head' => $code('in the head'),
                'body_open' => $code('right after <body> (pages only)'),
                'footer' => $code('before </body> (pages only)'),
                'dry_run' => $dry,
                'expected_state_hash' => ['type' => 'string', 'description' => 'state_hash from your latest get_elho_page_settings (with post_id) or get_elho_settings (without) call; required unless dry_run.'],
            ],
            [],
            self::CODE_GROUP,
            Tool::RISK_WRITE,
            'unfiltered_html',
            [ElhoSettings::class, 'setCode']
        ));

        $registry->register(new Tool(
            'restore_elho_code',
            'Puts the Elho code fields back to a snapshot: with post_id the head, body_open and footer code of that page (snapshots of get_elho_page_settings), without post_id the site-wide head code (snapshots of get_elho_settings). The code of the snapshot is checked with the rules of set_site_code again. Needs manage_options and unfiltered_html.',
            [
                'post_id' => ['type' => 'integer', 'description' => 'ID of the page. Leave out for the site-wide head code.'],
                'index' => $index,
                'dry_run' => $dry,
                'expected_state_hash' => ['type' => 'string', 'description' => 'state_hash from your latest get_elho_page_settings (with post_id) or get_elho_settings (without) call; required unless dry_run.'],
            ],
            ['index'],
            self::CODE_GROUP,
            Tool::RISK_WRITE,
            'unfiltered_html',
            [ElhoSettings::class, 'restoreCode']
        ));

        $registry->register(new Tool(
            'audit_elho',
            'Checks the set-up of Elho Modules for Divi 5 and lists what needs attention, each with a fix and the tool to use. Checked: SEO tags printed by two systems, Elho SEO values an SEO plugin overrides, two canonical tags, pages with code fields and code in two places, image rules pointing at a missing image, the uninstall switch, quote forms without a recipient or with different recipients, a form that cannot submit or store, the form\'s dataLayer event without a tag on the front page, and requests older than a year. Also lists the quote forms with their recipient. Changes nothing.',
            [],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [ElhoAudit::class, 'audit']
        ));

        $registry->register(new Tool(
            'get_elho_quote_requests_summary',
            'Counts of the quote requests the quote form of Elho Modules for Divi 5 stored, never their values. Returns the total, the last 7 and 30 days, how many are older than a year, the newest and oldest date and the number per page the request came from. The plugin stores no status. Counts the newest ' . ElhoQuotes::MAX_COUNTED . ' in detail.',
            [],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [ElhoQuotes::class, 'summary']
        ));

        $date = ['type' => 'string', 'description' => 'Date as YYYY-MM-DD (site time).'];
        $registry->register((new Tool(
            'get_elho_quote_requests',
            'Reads stored quote requests of Elho Modules for Divi 5, newest first, at most ' . QuoteRules::MAX_PER_PAGE . ' per call, filtered by date. Requests are PERSONAL DATA: call this only when the user asks for them. By default the name, the e-mail address and every personal answer are masked, and e-mail addresses and phone numbers inside the other answers too; unmask: true returns them in full, only on the user\'s explicit request. Every call is written to the audit log. Requests cannot be changed, deleted, exported or mailed.',
            [
                'from' => $date,
                'to' => $date,
                'page' => ['type' => 'integer', 'description' => 'Page, from 1.'],
                'per_page' => ['type' => 'integer', 'description' => '1 to ' . QuoteRules::MAX_PER_PAGE . ' (default 10).'],
                'unmask' => ['type' => 'boolean', 'description' => 'true: return names, e-mail addresses and answers in full. Only when the user explicitly asks.'],
            ],
            [],
            self::ENTRIES_GROUP,
            Tool::RISK_READ,
            'manage_options',
            [ElhoQuotes::class, 'requests']
        ))->withAuditWhen(static function (array $arguments): bool {
            return true;
        }));
    }
}
