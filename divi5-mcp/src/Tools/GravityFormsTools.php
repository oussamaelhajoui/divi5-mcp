<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Forms\AnalyticsRules;
use Divi5Mcp\Forms\FormShape;
use Divi5Mcp\Forms\PluginSettingsRules;
use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\Forms\Analytics;
use Divi5Mcp\Wp\Forms\EntryService;
use Divi5Mcp\Wp\Forms\FormService;
use Divi5Mcp\Wp\Forms\PluginSettings;

/**
 * Gravity Forms and its Google Analytics Add-On. Group "forms": forms, notifications, confirmations, plugin settings,
 * analytics feeds, counts and the audit. Group "form_entries" (off by default): the submitted values, which are
 * personal data. Built against Gravity Forms' documented PHP API (GFAPI); every tool works without the plugin and then
 * says so. No tool deletes a form, or changes or deletes an entry.
 */
final class GravityFormsTools extends AbstractToolProvider
{
    const GROUP = 'forms';
    const ENTRIES_GROUP = 'form_entries';

    public static function groups(): array
    {
        return [self::GROUP => true, self::ENTRIES_GROUP => false];
    }

    /** @return array<int, array{name: string, slug: string, tested: string, verified: bool, summary: string}> */
    public static function supportedPlugins(): array
    {
        return [
            [
                'name' => 'Gravity Forms',
                'slug' => 'gravityforms',
                'tested' => '3.2.3.1',
                'verified' => false,
                'summary' => 'List, read, create and change forms (fields, settings, notifications, confirmations) with snapshots, switch forms on and off, read entry counts and (in a group that is off by default) masked entries, change plugin settings from a closed list, and audit the forms. Written against the documented GFAPI and tested with a stand-in; not yet run against the real plugin.',
            ],
            [
                'name' => 'Gravity Forms Google Analytics Add-On',
                'slug' => AnalyticsRules::SLUG,
                'tested' => '2.4.1',
                'verified' => false,
                'summary' => 'Show whether the add-on is connected and in which mode, list the feeds per form and create or change a feed (name, event parameters, conditional logic) with a snapshot. Connecting Google stays with the site owner. Not yet run against the real add-on.',
            ],
        ];
    }

    public static function guideSections(): array
    {
        return [[
            'id' => 'forms',
            'title' => 'Forms (Gravity Forms)',
            'order' => 1240,
            'text' => "Forms: when to use the Divi contact form module and when Gravity Forms, and how to work with Gravity Forms forms.\n"
                . "- Which one: a short contact form (name, e-mail, message) that only e-mails the owner -> the Divi contact form module (get_design_example {kind: \"contact_form\"}; it stores nothing and is styled by the design system). Use Gravity Forms when it is active (list_forms says so) and the form needs stored entries, several pages, conditional logic, file uploads, a consent field, several notifications or Google Analytics events. Never build both for the same purpose on one page.\n"
                . "- Read first: list_forms, then get_form {form_id} (fields with their ids, settings, notifications, confirmations, form_hash). audit_forms lists what needs attention with the tool that fixes it.\n"
                . "- Create: create_form {form: {settings: {title}, fields: [{type, label, ...}]}} (dry_run first). Field ids are given in order from 1; conditional_logic refers to those ids. A new form gets a notification to the site admin and a default confirmation message. Then embed it: the answer gives the shortcode; put it in a Divi code module (get_module_starter {module: \"divi/code\"}) with insert_module and look at get_preview_link. The form is drawn by Gravity Forms, not by the design system.\n"
                . "- Change: update_form {form_id, expected_form_hash, form: {settings: {...}, fields: [...]}}. \"fields\" is the COMPLETE list in order: {\"id\": 3} keeps field 3 untouched, {\"id\": 3, \"label\": \"New\"} changes it, an item without id is a new field. Ids and types of existing fields never change: entries depend on them. A field that is left out is removed; with entries that is refused, and delete_form_fields (dangerous: it deletes those entry values) is the deliberate way. Every change keeps a snapshot: restore_form {form_id, index: 0}.\n"
                . "- E-mail: set_form_notification adds or changes one notification; to is {type: \"admin\"}, {type: \"field\", field_id} (an e-mail field) or {type: \"email\", address}. An address that no notification on the site uses yet is refused there: set_form_notification_new_recipient asks the user to confirm, because form data would go to a new place. set_form_confirmation changes what the visitor sees after submitting.\n"
                . "- Numbers: get_form_entries_summary gives counts per status and per day, never values. get_form_entries (group form_entries, off by default) returns submissions with personal values masked; use it only when the user asks for entries, and unmask only on their explicit request. Entries cannot be changed or deleted here.\n"
                . "- Google Analytics add-on: get_form_analytics (connection, feeds), set_form_analytics_feed (name, parameters; every feed sends the event gforms_submission). Connecting Google, licence keys and reCAPTCHA / Turnstile keys are the owner's job in wp-admin and are never shown.\n"
                . "- This support was built from the Gravity Forms documentation and tested with a stand-in: after the first real change, read the form back (get_form) and check it in wp-admin > Forms.\n",
        ]];
    }

    public static function register(ToolRegistry $registry): void
    {
        $formId = ['type' => 'integer', 'description' => 'Form ID (list_forms).'];
        $formHash = ['type' => 'string', 'description' => 'form_hash from your latest get_form call for this form (required unless dry_run).'];
        $dry = ['type' => 'boolean', 'description' => 'true: report what would change, change nothing.'];
        $logic = '{action: "show" | "hide", match: "all" | "any", rules: [{field_id, operator: ' . implode(' | ', FormShape::OPERATORS) . ', value}]}';
        $fieldDoc = 'Field: {type, label, required, description, placeholder, default_value, css_class, admin_label, error_message, visibility, conditional_logic: ' . $logic . '}. '
            . 'Types: ' . implode(', ', FormShape::TYPES) . '. Per type: select / radio / checkbox: choices [{text, value, selected}] or texts; text / textarea: max_length; number: min, max, number_format; email: confirm; phone: phone_format; '
            . 'date: date_type, date_format; time: time_format; name: name_parts [first, middle, last, suffix]; address: address_type, default_country; fileupload: allowed_extensions, max_file_size_mb, multiple, max_files; html: content; '
            . 'page (starts a new page): next_button, previous_button; consent: checkbox_label; captcha only when reCAPTCHA or Turnstile is configured. Unknown keys are refused with the list of valid ones.';
        $settingsDoc = 'settings: {title, description, label_placement, description_placement, sub_label_placement, css_class, required_indicator, validation_summary, animation, button_text, honeypot, honeypot_action: abort | spam, '
            . 'limit_entries: {enabled, count, period: "" | day | week | month | year, message}, schedule: {enabled, start: "YYYY-MM-DD HH:MM", end, pending_message, expired_message}, require_login: {enabled, message}, '
            . 'save_and_continue: {enabled, link_text}, progress: steps | percentage | none, page_names: [...]}.';

        $registry->register(new Tool(
            'list_forms',
            'Lists the Gravity Forms forms: id, title, active, number of entries and fields, active notifications, confirmations, feeds, and the pages, posts and Theme Builder layouts each form is embedded in (shortcode or block; at most 5). Forms in the trash are not listed. Says so when Gravity Forms is not active.',
            [],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'edit_posts',
            [FormService::class, 'listForms']
        ));

        $registry->register(new Tool(
            'get_form',
            'Reads one Gravity Forms form in a compact shape: settings (title, layout, honeypot, entry limit, schedule, login, save and continue), fields (id, type, label, required, choices, conditional logic, validation, placeholder, description, CSS class), pages, confirmations, notifications (name, event, recipient: admin, form field or address, subject, message, from, reply-to, conditional logic), where it is embedded, the shortcode and block to embed it, its snapshots and form_hash for the write tools. Field types these tools cannot change are listed with supported: false. No entry values.',
            ['form_id' => $formId],
            ['form_id'],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [FormService::class, 'getForm']
        ));

        $registry->register(new Tool(
            'create_form',
            'Creates a Gravity Forms form from the compact shape of get_form: form {settings: {title, ...}, fields: [...], notifications: [...], confirmations: [...]}. Field ids are given in list order from 1 (or pass "id"). Without notifications the form gets one to the site admin address; without confirmations a default thank-you message. A notification to an address no form on this site mails yet is refused (add it afterwards with set_form_notification_new_recipient). Returns the new id, the stored form, the shortcode and block markup and how to place it in a Divi 5 page. ' . $fieldDoc . ' ' . $settingsDoc . ' Call with dry_run: true first.',
            [
                'form' => ['type' => 'object', 'description' => '{settings: {title, ...}, fields: [{type, label, ...}], notifications?: [see set_form_notification], confirmations?: [see set_form_confirmation; the first one becomes the default]}'],
                'dry_run' => $dry,
            ],
            ['form'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [FormService::class, 'createForm']
        ));

        $registry->register(new Tool(
            'update_form',
            'Changes the settings and fields of a Gravity Forms form. form.settings changes only the settings given. form.fields, when given, is the complete field list in order: {"id": N} keeps a field as it is, {"id": N, ...} changes it, an item without id is a new field (it gets the next free id), a field left out is removed. Ids and types of existing fields never change, and input ids of existing checkbox choices stay, because entries depend on them. Removing a field that stores values is refused while the form has entries (use delete_form_fields). The previous form is kept as a snapshot (restore_form). Notifications and confirmations have their own tools. ' . $fieldDoc . ' ' . $settingsDoc . ' Call with dry_run: true first.',
            [
                'form_id' => $formId,
                'form' => ['type' => 'object', 'description' => '{settings?: {...}, fields?: [...]}'],
                'expected_form_hash' => $formHash,
                'dry_run' => $dry,
            ],
            ['form_id', 'form'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [FormService::class, 'updateForm']
        ));

        $registry->register(new Tool(
            'restore_form',
            'Puts a Gravity Forms form (fields, settings, notifications, confirmations) back to a snapshot taken before an earlier update_form, set_form_notification, set_form_confirmation, delete_form_fields or restore_form (index 0 = newest; get_form lists them). The current form becomes a new snapshot first. Whether the form is active does not change. Refused when it would remove fields that have entry values. Entry values deleted by delete_form_fields do not come back.',
            [
                'form_id' => $formId,
                'index' => ['type' => 'integer', 'description' => 'Snapshot index of this form (0 = newest).'],
                'expected_form_hash' => $formHash,
                'dry_run' => $dry,
            ],
            ['form_id', 'index'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [FormService::class, 'restoreForm']
        ));

        $registry->register(new Tool(
            'delete_form_fields',
            'Removes fields from a Gravity Forms form TOGETHER WITH the values every entry holds for them. Only for fields the user really wants gone; update_form refuses to do this by accident. Needs delete_field_data: true. The form definition is snapshotted (restore_form brings the empty fields back), the entry values are deleted for good.',
            [
                'form_id' => $formId,
                'field_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Ids of the fields to delete (get_form).'],
                'delete_field_data' => ['type' => 'boolean', 'description' => 'Must be true: the entry values of these fields are deleted.'],
                'expected_form_hash' => ['type' => 'string', 'description' => 'form_hash from your latest get_form call for this form (required).'],
            ],
            ['form_id', 'field_ids', 'delete_field_data', 'expected_form_hash'],
            self::GROUP,
            Tool::RISK_DANGEROUS,
            'manage_options',
            [FormService::class, 'deleteFields'],
            [FormService::class, 'previewDeleteFields']
        ));

        $notification = ['type' => 'object', 'description' => '{id (leave out to add one), name, active, event: form_submission | form_saved | form_save_email_requested, to: {type: "admin"} | {type: "field", field_id} | {type: "email", address}, bcc, subject, message (merge tags such as {all_fields}, {form_title}, {Name:1}), from, from_name, reply_to (an address or one merge tag), conditional_logic: ' . $logic . '}. For an existing notification pass only what changes.'];
        $registry->register(new Tool(
            'set_form_notification',
            'Adds or changes ONE e-mail notification of a Gravity Forms form. The recipient is the site admin address ({type: "admin"}), an e-mail field of the form ({type: "field", field_id}: the visitor gets the mail) or an address ({type: "email", address}). An address that no notification on this site uses yet is refused here: use set_form_notification_new_recipient, which asks the user to confirm. An active notification sends an e-mail on every submission. The previous form is kept as a snapshot (restore_form). Notifications are not deleted: switch one off with active: false. Call with dry_run: true first.',
            ['form_id' => $formId, 'notification' => $notification, 'expected_form_hash' => $formHash, 'dry_run' => $dry],
            ['form_id', 'notification'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [FormService::class, 'setNotification']
        ));

        $registry->register(new Tool(
            FormService::NEW_RECIPIENT_TOOL,
            'Like set_form_notification, for a recipient address (to or bcc) that no notification on this site uses yet: from then on the form\'s submissions, with the personal data in them, are e-mailed to that new address. The preview names the address, the form and its personal fields.',
            ['form_id' => $formId, 'notification' => $notification, 'expected_form_hash' => ['type' => 'string', 'description' => 'form_hash from your latest get_form call for this form (required).']],
            ['form_id', 'notification', 'expected_form_hash'],
            self::GROUP,
            Tool::RISK_DANGEROUS,
            'manage_options',
            [FormService::class, 'setNotificationNewRecipient'],
            [FormService::class, 'previewNewRecipient']
        ));

        $registry->register(new Tool(
            'set_form_confirmation',
            'Adds or changes ONE confirmation of a Gravity Forms form: what the visitor sees after submitting. type message (message, merge tags allowed), page (page_id) or redirect (url, optional query_string). Pass the id of the default confirmation to change what everyone sees; a new confirmation needs conditional_logic and is used instead of the default when its rules match. Warns when a redirect leaves the site. The previous form is kept as a snapshot (restore_form). Call with dry_run: true first.',
            [
                'form_id' => $formId,
                'confirmation' => ['type' => 'object', 'description' => '{id (leave out to add one), name, type: message | page | redirect, message, page_id, url, query_string, conditional_logic: ' . $logic . '}. For an existing confirmation pass only what changes.'],
                'expected_form_hash' => $formHash,
                'dry_run' => $dry,
            ],
            ['form_id', 'confirmation'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [FormService::class, 'setConfirmation']
        ));

        $registry->register(new Tool(
            'set_form_active',
            'Switches a Gravity Forms form on or off. An inactive form shows nothing where it is embedded and accepts no submissions; its entries stay. The answer lists the pages that embed it. Forms cannot be trashed or deleted through the MCP.',
            ['form_id' => $formId, 'active' => ['type' => 'boolean', 'description' => 'true: active, false: inactive.']],
            ['form_id', 'active'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [FormService::class, 'setActive']
        ));

        $date = ['type' => 'string', 'description' => 'Date as YYYY-MM-DD.'];
        $registry->register(new Tool(
            'get_form_entries_summary',
            'Counts of Gravity Forms entries, never their values: per form the totals per status (active, spam, trash), the same within a date range (default the last 30 days, at most ' . EntryService::MAX_DAYS . '), with form_id also the active entries per day, and form views with the conversion rate when Gravity Forms stores views.',
            ['form_id' => ['type' => 'integer', 'description' => 'One form (adds the count per day). Leave out for every form.'], 'from' => $date, 'to' => $date],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [EntryService::class, 'summary']
        ));

        $registry->register((new Tool(
            'get_form_entries',
            'Reads submitted entries of one Gravity Forms form, newest first, at most ' . EntryService::MAX_PER_PAGE . ' per call, filtered by status and date. Entries are PERSONAL DATA: call this only when the user asks for entries. By default values of e-mail, phone, name and address fields (and of text fields labelled as such) are masked, e-mail addresses and phone numbers inside other texts too, and uploaded files are only counted; unmask: true returns them in full, only on the user\'s explicit request. The IP address, user agent, user id and payment data of an entry are never returned. Every call is written to the audit log. Entries cannot be changed or deleted.',
            [
                'form_id' => $formId,
                'status' => ['type' => 'string', 'enum' => EntryService::STATUSES, 'description' => 'Default active.'],
                'from' => $date,
                'to' => $date,
                'page' => ['type' => 'integer', 'description' => 'Page, from 1.'],
                'per_page' => ['type' => 'integer', 'description' => '1 to ' . EntryService::MAX_PER_PAGE . ' (default 10).'],
                'unmask' => ['type' => 'boolean', 'description' => 'true: return names, e-mail addresses, phone numbers, addresses and file addresses in full. Only when the user explicitly asks.'],
            ],
            ['form_id'],
            self::ENTRIES_GROUP,
            Tool::RISK_READ,
            'manage_options',
            [EntryService::class, 'entries']
        ))->withAuditWhen(static function (array $arguments): bool {
            return true;
        }));

        $stateHash = ['type' => 'string', 'description' => 'state_hash from your latest get_gravityforms_settings call (required unless dry_run).'];
        $registry->register(new Tool(
            'get_gravityforms_settings',
            'Reads the Gravity Forms plugin settings this tool knows (' . implode(', ', PluginSettingsRules::keys()) . ') with what each does, whether reCAPTCHA, Turnstile and the licence key are configured (true/false only, never the keys), state_hash and the snapshots. Changes nothing.',
            [],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [PluginSettings::class, 'read']
        ));

        $registry->register(new Tool(
            'set_gravityforms_settings',
            'Changes Gravity Forms plugin settings from a closed list (' . implode(', ', PluginSettingsRules::keys()) . '), stored like the Forms > Settings screen stores them, and reads each back ("verified"). The licence key and the reCAPTCHA / Turnstile keys cannot be set: the owner enters them in wp-admin. The previous values are kept (restore_gravityforms_settings). Call with dry_run: true first.',
            [
                'changes' => ['type' => 'object', 'description' => '{setting: value}: true/false for switches; currency: a code such as "EUR"; default_theme: "gravity-theme" or "orbital".'],
                'dry_run' => $dry,
                'expected_state_hash' => $stateHash,
            ],
            ['changes'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [PluginSettings::class, 'set']
        ));

        $registry->register(new Tool(
            'restore_gravityforms_settings',
            'Puts the Gravity Forms plugin settings this tool can change back to a snapshot (index 0 = newest; get_gravityforms_settings lists them). The current values become a new snapshot first.',
            ['index' => ['type' => 'integer', 'description' => 'Snapshot index (0 = newest).'], 'dry_run' => $dry, 'expected_state_hash' => $stateHash],
            ['index'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [PluginSettings::class, 'restore']
        ));

        $feedHash = ['type' => 'string', 'description' => 'state_hash of this form from your latest get_form_analytics call (required unless dry_run).'];
        $registry->register(new Tool(
            'get_form_analytics',
            'Reads the Gravity Forms Google Analytics Add-On: whether it is active, the connection mode (Google Analytics, Measurement Protocol, Tag Manager), whether it looks connected (true/false), the measurement ID or container ID, and per form the feeds (name, event name, parameters, conditional logic, active) with a state_hash and snapshots. Never returns tokens or the API secret. Connecting Google and changing the measurement ID are owner-only, in wp-admin.',
            ['form_id' => ['type' => 'integer', 'description' => 'One form. Leave out for every form.']],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [Analytics::class, 'read']
        ));

        $registry->register(new Tool(
            'set_form_analytics_feed',
            'Creates or changes ONE Google Analytics feed of a Gravity Forms form: name, up to ' . AnalyticsRules::MAX_PARAMETERS . ' event parameters (a name by GA4 rules: letters, digits, underscores, at most 40 characters, starting with a letter, no reserved prefix; a value as text with merge tags, or the value of a form field), conditional logic and active. Every feed sends the event "' . AnalyticsRules::DEFAULT_EVENT . '"; the add-on stores no event name per feed, so another event_name is refused with the reason. The feeds of the form are snapshotted first (restore_form_analytics_feeds). Feeds are not deleted: switch one off with active: false. Call with dry_run: true first.',
            [
                'form_id' => $formId,
                'feed' => ['type' => 'object', 'description' => '{feed_id (leave out to add one), name, parameters: [{name, value: "text or {merge_tag}"} | {name, field_id}], conditional_logic: ' . $logic . ', active}. For an existing feed pass only what changes; "parameters" replaces the whole list.'],
                'expected_state_hash' => $feedHash,
                'dry_run' => $dry,
            ],
            ['form_id', 'feed'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [Analytics::class, 'setFeed']
        ));

        $registry->register(new Tool(
            'restore_form_analytics_feeds',
            'Puts the Google Analytics feeds of one form back to a snapshot taken before an earlier set_form_analytics_feed or restore (index 0 = newest; get_form_analytics lists them). Feeds made after the snapshot are switched off, not deleted. The current feeds become a new snapshot first.',
            ['form_id' => $formId, 'index' => ['type' => 'integer', 'description' => 'Snapshot index of this form (0 = newest).'], 'expected_state_hash' => $feedHash, 'dry_run' => $dry],
            ['form_id', 'index'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [Analytics::class, 'restore']
        ));

        $registry->register(new Tool(
            'audit_forms',
            'Checks the Gravity Forms forms and lists per form what needs attention, each with a fix and the tool to use: no active notification, a notification to an address on another domain than the site, no spam protection (honeypot, CAPTCHA, Akismet) on a public form, an active form that is embedded nowhere, personal data collected without a required consent field, and no analytics feed while the Google Analytics Add-On is active. Changes nothing.',
            ['form_id' => ['type' => 'integer', 'description' => 'One form. Leave out for every form.']],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [FormService::class, 'audit']
        ));
    }
}
