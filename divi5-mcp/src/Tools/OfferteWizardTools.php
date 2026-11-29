<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Offerte\RequestRules;
use Divi5Mcp\Offerte\SettingsRules;
use Divi5Mcp\Wp\Offerte\OfferteAudit;
use Divi5Mcp\Wp\Offerte\OfferteRequests;
use Divi5Mcp\Wp\Offerte\OfferteSettings;
use Divi5Mcp\Wp\Offerte\Wizard;
use Divi5Mcp\Wp\Settings;

/**
 * Offerte Wizard (a quote-request wizard). Group "offerte": settings with snapshots, the tracking preview, the audit,
 * where the wizard is placed and counts of the requests. Group "offerte_entries" (off by default): the requests
 * themselves, which are personal data. Every tool works without the plugin and then says so. No tool changes, deletes
 * or sends a request or a quote, and the API key of the AI service is never read or written.
 */
final class OfferteWizardTools extends AbstractToolProvider
{
    const GROUP = 'offerte';
    const ENTRIES_GROUP = 'offerte_entries';

    public static function groups(): array
    {
        return [self::GROUP => true, self::ENTRIES_GROUP => false];
    }

    /** @return array<int, array{name: string, slug: string, tested: string, summary: string}> */
    public static function supportedPlugins(): array
    {
        return [[
            'name' => SettingsRules::NAME,
            'slug' => SettingsRules::SLUG,
            'tested' => SettingsRules::TESTED,
            'summary' => 'Reads and changes every setting of its settings screen through the plugin\'s own validation, with snapshots to undo; previews the tracking event the wizard sends, audits the set-up, finds the pages the wizard is on and counts the requests (masked requests in a group that is off by default). The AI key and the update address stay with the owner; a new recipient and personal data in the tracking event need confirmation.',
        ]];
    }

    public static function guideSections(): array
    {
        if (!Settings::groupEnabled(self::GROUP) || Wizard::version() === null) {
            return [];
        }
        return [[
            'id' => 'offerte',
            'title' => 'Offerte Wizard (quote requests)',
            'order' => 1245,
            'text' => "Offerte Wizard: placing the quote-request wizard on a Divi page, its settings, tracking and requests.\n"
                . "- What it is: a step-by-step quote request (new build or renovation, walls and ceilings, m2 or a floor plan upload, painting, period, contact details). The owner gets a mail and a request in wp-admin > Offerte-aanvragen; the visitor sees a price range or a \"we will contact you\" message. Its steps and Dutch texts are fixed in the plugin; it draws itself in a shadow DOM, so the design system and page CSS do not style it (its colours and logo are settings).\n"
                . "- Place it: the shortcode [offerte_wizard] in a Divi code module (get_module_starter {module: \"divi/code\"}, then insert_module), in its own row or column. Divi runs shortcodes in the code module without adding paragraphs; a text module works too but wraps text in paragraphs. [offerte_wizard fullpage=\"1\"] opens it full screen over the page: use that on a page made for the wizard, not inside a normal section. Per placement: mode=\"auto|ai|tekst|handmatig\" (floor plan reading) and bouwplan=\"uit\" (no upload). Do not use the bare <offerte-wizard> element unless the owner asks: outside a single page or post its script does not load. One wizard per page. Then find_offerte_wizard (where it is, with which attributes) and get_preview_link.\n"
                . "- Read first: get_offerte_settings (every setting per group with its allowed values, state_hash, snapshots) and audit_offerte (problems with a fix each: no recipient, placeholder business name, a price shown with example prices, AI mode without a key, wizard on no page, tracking without a tag, a container loaded twice, personal data without consent).\n"
                . "- Change: set_offerte_settings {changes: {setting: value}, dry_run: true}, show the result, then again with expected_state_hash. Switches are true/false, prices are numbers. The plugin's own validation stores the values; the answer lists asked against stored. Undo: restore_offerte_settings {index: 0}.\n"
                . "- Owner only: the API key of the AI service and the update address are never read or set here. A new recipient address goes through set_offerte_recipient (dangerous tool: preview, then the code after the user agreed), because every request with the customer's details is mailed there.\n"
                . "- Tracking: tracking off | datalayer (Tag Manager, GTM4WP) | gtag (Site Kit). tracking_payload gforms (customer_* names like a Gravity Forms feed), ga4 (form_id, form_name, request_id, value, currency; use tracking_event \"generate_lead\") or custom with tracking_mapping, one line per parameter: name = source or name = \"fixed text\" (sources are listed by get_offerte_settings). Check a set-up with get_offerte_tracking_preview {changes} BEFORE saving: it runs the plugin's own code on a sample request and shows the exact calls and parameters. Personal data (name, e-mail, phone) in the event needs confirm_personal_data: true and the user's agreement; never combine it with gtag. Let one thing load the container: leave tracking_load_container off when GTM4WP or Site Kit loads it. After a change: audit_offerte, and audit_tracking for the tags on the page.\n"
                . "- Requests: get_offerte_requests_summary gives counts only. get_offerte_requests (group offerte_entries, off by default) lists requests with name, e-mail, phone and address masked; use it only when the user asks, unmask only on their explicit request. Requests and quotes cannot be changed, deleted or sent here.\n",
        ]];
    }

    public static function register(ToolRegistry $registry): void
    {
        $hash = ['type' => 'string', 'description' => 'state_hash from your latest get_offerte_settings call (required unless dry_run).'];
        $dry = ['type' => 'boolean', 'description' => 'true: report what would change, change nothing.'];
        $confirmations = [
            'confirm_personal_data' => ['type' => 'boolean', 'description' => 'true: the user agreed that the tracking event carries personal data (name, e-mail, phone). Only needed, and only allowed, when the dry run asks for it.'],
            'confirm_shorter_retention' => ['type' => 'boolean', 'description' => 'true: the user agreed that a shorter retention_days deletes older floor plan files for good.'],
        ];
        $changes = '{setting: value} with the names of get_offerte_settings. Switches true/false; prices and ceiling_height numbers; max_upload_mb and retention_days whole numbers; the rest text. Example: {"tracking": "datalayer", "tracking_payload": "custom", "tracking_mapping": "form_name = \"Offerte\"\nrequest_id = id\nvalue = value"}.';

        $registry->register(new Tool(
            'get_offerte_settings',
            'Reads every setting of the Offerte Wizard plugin with its value, default and allowed values or range, grouped like its settings screen. Groups: general, prices, end-screen texts, mails, colours and logo, floor plan reading and AI, uploads and retention, tracking, updates; plus the sources the tracking mapping accepts, state_hash and the snapshots. The API key is never returned, only ai_key_configured true/false. Says so when the plugin is not active. Changes nothing.',
            [],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [OfferteSettings::class, 'read']
        ));

        $registry->register(new Tool(
            'set_offerte_settings',
            'Changes Offerte Wizard settings through the plugin\'s own settings validation, snapshots the previous values and reports for each change what was asked and what was stored. Settable: ' . implode(', ', array_diff(SettingsRules::settableKeys(), [SettingsRules::RECIPIENT])) . '. Refused: the API key and update_url (owner only), a recipient other than "" or the WordPress admin address (use ' . SettingsRules::RECIPIENT_TOOL . '), an invalid mapping line, event name or container ID; starting to send personal data needs confirm_personal_data, a shorter retention confirm_shorter_retention. Call with dry_run: true first.',
            [
                'changes' => ['type' => 'object', 'description' => $changes],
                'dry_run' => $dry,
                'expected_state_hash' => $hash,
            ] + $confirmations,
            ['changes'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [OfferteSettings::class, 'set']
        ));

        $registry->register(new Tool(
            'restore_offerte_settings',
            'Puts the Offerte Wizard settings back to a snapshot (index 0 = newest; get_offerte_settings lists them), through the same write path and confirmations as set_offerte_settings. A snapshot is taken before every set_offerte_settings, ' . SettingsRules::RECIPIENT_TOOL . ' and restore. The current values become a new snapshot first. The API key and update_url are never restored; a recipient is only restored when it is empty or the WordPress admin address.',
            [
                'index' => ['type' => 'integer', 'description' => 'Snapshot index (0 = newest).'],
                'dry_run' => $dry,
                'expected_state_hash' => $hash,
            ] + $confirmations,
            ['index'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [OfferteSettings::class, 'restore']
        ));

        $registry->register(new Tool(
            SettingsRules::RECIPIENT_TOOL,
            'Sets the e-mail address Offerte Wizard mails every new quote request to: from then on the customer\'s name, e-mail address, phone number, job address and floor plan go to that address. The preview names the new and the current address. The previous settings are kept as a snapshot.',
            [
                'recipient' => ['type' => 'string', 'description' => 'One e-mail address, given by the site owner.'],
                'expected_state_hash' => ['type' => 'string', 'description' => 'state_hash from your latest get_offerte_settings call (required).'],
            ],
            ['recipient', 'expected_state_hash'],
            self::GROUP,
            Tool::RISK_DANGEROUS,
            'manage_options',
            [OfferteSettings::class, 'setRecipient'],
            [OfferteSettings::class, 'previewRecipient']
        ));

        $registry->register(new Tool(
            'get_offerte_tracking_preview',
            'Shows exactly which event the wizard sends after a successful request, by running the plugin\'s own payload code on a sample request. Returns the calls (data layer push, gtag), the event names, every parameter with its value, the same without a price, which parameters are personal data, and warnings. With "changes" it previews a proposed configuration without saving it, validated like set_offerte_settings. Changes nothing.',
            ['changes' => ['type' => 'object', 'description' => 'Optional proposed settings to preview instead of the stored ones: ' . $changes]],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [OfferteSettings::class, 'preview']
        ));

        $registry->register(new Tool(
            'audit_offerte',
            'Checks the Offerte Wizard set-up and lists what needs attention, each with a fix and the tool to use. Checked: no recipient, the placeholder business name in customer mails, a price shown while the prices are zero or still the examples, AI mode without a key, the wizard on no published page or its script not loading, tracking on without a tag or with another data layer name on the front page, a container loaded twice, personal data sent to Google or without a consent set-up, the clean-up not scheduled, old requests, and a changed or empty update address. Changes nothing.',
            [],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [OfferteAudit::class, 'audit']
        ));

        $registry->register(new Tool(
            'find_offerte_wizard',
            'Finds the pages, posts and Divi layouts that hold the wizard, as the shortcode [offerte_wizard] or the bare <offerte-wizard> element. Returns per place the id, title, type, status, address, the attributes of each placement (fullpage, mode, bouwplan) and whether its script loads there. Also returns the shortcode\'s attributes with their defaults and the ready-made snippets. At most ' . OfferteAudit::MAX_PLACES . ' places. Changes nothing.',
            [],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [OfferteAudit::class, 'find']
        ));

        $registry->register(new Tool(
            'get_offerte_requests_summary',
            'Counts of the quote requests Offerte Wizard stored, never their values. Returns the total, per status (new, quote sent, handled), the last 7 and 30 days, per way the sizes were given (typed, unknown, floor plan), with a price indication, with a floor plan file, and in the trash. Counts the newest ' . RequestRules::MAX_COUNTED . ' in detail.',
            [],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [OfferteRequests::class, 'summary']
        ));

        $date = ['type' => 'string', 'description' => 'Date as YYYY-MM-DD.'];
        $registry->register((new Tool(
            'get_offerte_requests',
            'Reads stored quote requests of Offerte Wizard, newest first, at most ' . RequestRules::MAX_PER_PAGE . ' per call, filtered by status and date. Requests are PERSONAL DATA: call this only when the user asks for them. By default the name, e-mail address, phone number, street, postcode and city are masked, and e-mail addresses and phone numbers inside the remarks too; unmask: true returns them in full, only on the user\'s explicit request. The uploaded floor plan and the stored mail text are never returned. Every call is written to the audit log. Requests cannot be changed, deleted or sent.',
            [
                'status' => ['type' => 'string', 'enum' => array_keys(RequestRules::STATUSES), 'description' => 'nieuw (new), verstuurd (quote sent) or afgehandeld (handled). Leave out for all.'],
                'from' => $date,
                'to' => $date,
                'page' => ['type' => 'integer', 'description' => 'Page, from 1.'],
                'per_page' => ['type' => 'integer', 'description' => '1 to ' . RequestRules::MAX_PER_PAGE . ' (default 10).'],
                'unmask' => ['type' => 'boolean', 'description' => 'true: return names, e-mail addresses, phone numbers and addresses in full. Only when the user explicitly asks.'],
            ],
            [],
            self::ENTRIES_GROUP,
            Tool::RISK_READ,
            'manage_options',
            [OfferteRequests::class, 'requests']
        ))->withAuditWhen(static function (array $arguments): bool {
            return true;
        }));
    }
}
