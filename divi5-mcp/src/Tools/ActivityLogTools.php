<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\ActivityLog\ActivityLogRules;
use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\ActivityLog\WpActivityLog;
use Divi5Mcp\Wp\Settings;

/**
 * WP Activity Log (group "activity_log"): read recent events without personal data, read and change a closed list of
 * the plugin's settings, audit the logging setup. Nothing here can switch logging off, purge the log or delete events.
 * Every tool works without the plugin: it then says so and how to get it.
 */
final class ActivityLogTools extends AbstractToolProvider
{
    const GROUP = 'activity_log';

    public static function groups(): array
    {
        return [self::GROUP => true];
    }

    /** @return array<int, array{name: string, slug: string, tested: string, summary: string}> */
    public static function supportedPlugins(): array
    {
        return [[
            'name' => 'WP Activity Log',
            'slug' => 'wp-security-audit-log',
            'tested' => '5.7.0',
            'summary' => 'Reads recent events with filters (users as ID and role, never IP or e-mail addresses), audits the logging setup, and changes retention, log level, single events, the login page notice, front-end events and excluded post types or custom fields with a restorable snapshot; it cannot switch logging off, purge the log or delete events.',
        ]];
    }

    public static function guideSections(): array
    {
        if (!Settings::groupEnabled(self::GROUP) || WpActivityLog::version() === null) {
            return [];
        }
        return [[
            'id' => 'activity_log',
            'title' => 'Activity log (WP Activity Log)',
            'order' => 1260,
            'text' => "Reading the site's activity log and checking its setup with WP Activity Log: who changed what and when.\n"
                . "1. get_activity_log answers \"what happened\": newest first, filters since / until (UTC), event_ids, severity, object (post, user, plugin, ...), event_type (created, modified, failed-login, ...), post_id, limit (max 100) and offset (next_offset). Each event has the time, event ID, severity, object, event type, the plugin's own message as plain text and the acting user as ID and role.\n"
                . "2. Privacy: login names only with include_user_logins: true, and only when the user asked who did something. IP addresses, e-mail addresses and user agents are never returned; do not try to get them another way.\n"
                . "3. The log also records what YOU change through the MCP, under the connected WordPress user. only_mcp_user: true shows exactly those events; use it to show the user what was changed in this session. The plugin logs changes to existing posts, settings, plugins and users; a page that create_page has just made appears with its first edit, not with the creation itself.\n"
                . "4. audit_activity_log checks the setup: logging on, retention at least 3 months, login / user / plugin / theme / file events enabled, log size. Each check has a fix.\n"
                . "5. get_activity_log_settings lists the settings with recommendations; set_activity_log_settings {changes, events_enable, events_disable, exclude_add, exclude_remove, dry_run: true} changes them (dry run first, then expected_state_hash). A shorter retention deletes older events at the next clean-up: only with confirm_shorter_retention after the user agreed, never under 3 months. Undo: restore_activity_log_settings {index: 0}.\n"
                . "- Not possible through the MCP, on purpose: switching logging off, purging the log, deleting events, switching off the events for logins, users, plugins, themes and the log's own settings, excluding users, roles, IP addresses or the post types the MCP edits. The owner does those in wp-admin > WP Activity Log.\n",
        ]];
    }

    public static function register(ToolRegistry $registry): void
    {
        $hash = ['type' => 'string', 'description' => 'state_hash from your latest get_activity_log_settings call (required unless dry_run).'];
        $dry = ['type' => 'boolean', 'description' => 'true: report what would change, change nothing.'];
        $confirm = ['type' => 'boolean', 'description' => 'true allows a retention period shorter than the current one (the next clean-up deletes the older events for good), after the user agreed. Never under 3 months.'];
        $ids = ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Event IDs (for example 2002).'];
        $lists = ['type' => 'object', 'description' => '{"post_types": ["..."], "custom_fields": ["..."]}', 'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'string']]];

        $registry->register((new Tool(
            'get_activity_log',
            'Reads recent events from WP Activity Log, newest first: time (UTC), event ID, severity, object, event type, the plugin\'s own message as plain text and the acting user as user ID and role. Filters: since, until, event_ids, severity, object, event_type, post_id; limit up to ' . ActivityLogRules::MAX_LIMIT . ' with offset paging. Login names only with include_user_logins; IP addresses, e-mail addresses and user agents are never returned. The log also records what the MCP itself changes: only_mcp_user limits the events to the connected user.',
            [
                'since' => ['type' => 'string', 'description' => 'Only events from this UTC date or time on: "2026-03-01" or "2026-03-01 14:30".'],
                'until' => ['type' => 'string', 'description' => 'Only events up to this UTC date (whole day) or time.'],
                'event_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Only these event IDs, for example [1002, 1003] for failed logins.'],
                'severity' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => array_keys(ActivityLogRules::SEVERITIES)], 'description' => 'Only these severities.'],
                'object' => ['type' => 'string', 'description' => 'Only this object: post, user, plugin, theme, setting, system-setting, menu, widget, file, comment, category, tag, custom-field, database, activity-log, ...'],
                'event_type' => ['type' => 'string', 'description' => 'Only this event type: created, modified, deleted, published, activated, deactivated, installed, updated, login, logout, failed-login, enabled, disabled, ...'],
                'post_id' => ['type' => 'integer', 'description' => 'Only events about this post or page.'],
                'limit' => ['type' => 'integer', 'description' => '1 to ' . ActivityLogRules::MAX_LIMIT . ' (default ' . ActivityLogRules::DEFAULT_LIMIT . ').'],
                'offset' => ['type' => 'integer', 'description' => 'Paging: next_offset from the previous answer.'],
                'include_user_logins' => ['type' => 'boolean', 'description' => 'true adds the login name of the acting user and names in messages (personal data: only when the user asked who did it). Default false: user ID and role only.'],
                'only_mcp_user' => ['type' => 'boolean', 'description' => 'true: only events of the WordPress user this connection uses, i.e. what the MCP changed.'],
            ],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [WpActivityLog::class, 'events']
        ))->withAuditWhen([WpActivityLog::class, 'auditRead']));

        $registry->register(new Tool(
            'get_activity_log_settings',
            'Reads the WP Activity Log settings the MCP can change, each with current value, what it does and a recommendation: retention, log level (basic | geek | custom), login page notice and its text, front-end events, background events, time zone, milliseconds, user column; the disabled events, the event categories, the excluded post types and custom fields, what is deliberately not settable, state_hash and snapshots. "category" lists the events of one category. Changes nothing.',
            [
                'category' => ['type' => 'string', 'description' => 'A category name from "event_categories" to list its events with ID, description and enabled yes/no.'],
            ],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [WpActivityLog::class, 'readSettings']
        ));

        $registry->register(new Tool(
            'set_activity_log_settings',
            'Changes WP Activity Log settings from a closed list (' . implode(', ', ActivityLogRules::settableKeys()) . '), switches single events on or off and edits the excluded post types and custom fields, with the plugin\'s own setters (the change is itself logged), a snapshot of the previous state and a read-back ("verified"). Refused: switching logging off, purging or deleting events, a retention under 3 months, switching off the events for logins, users, plugins, themes and the log\'s own settings, excluding users, roles, IP addresses or post types the MCP edits. Call with dry_run: true first.',
            [
                'changes' => ['type' => 'object', 'description' => '{setting: value}. retention: "keep_all" or "<n> days|months|years" (at least 3 months); log_level: basic | geek; timezone: wp | utc; user_column: username | first_last_name | display_name; login_page_notification_text: text; the others true/false.'],
                'events_enable' => $ids,
                'events_disable' => $ids,
                'exclude_add' => $lists,
                'exclude_remove' => $lists,
                'confirm_shorter_retention' => $confirm,
                'dry_run' => $dry,
                'expected_state_hash' => $hash,
            ],
            [],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [WpActivityLog::class, 'set']
        ));

        $registry->register(new Tool(
            'restore_activity_log_settings',
            'Puts the WP Activity Log settings, disabled events and excluded objects back to a snapshot taken before an earlier set_activity_log_settings or restore (index 0 = newest; get_activity_log_settings lists them). The current state becomes a new snapshot first. Events that a shorter retention already deleted do not come back; protected events and post types are never switched off or excluded again.',
            [
                'index' => ['type' => 'integer', 'description' => 'Snapshot index (0 = newest).'],
                'confirm_shorter_retention' => $confirm,
                'dry_run' => $dry,
                'expected_state_hash' => $hash,
            ],
            ['index'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [WpActivityLog::class, 'restore']
        ));

        $registry->register(new Tool(
            'audit_activity_log',
            'Checks the WP Activity Log setup and returns one check each with status (ok | info | warning | problem), detail and fix: logging to the database on, retention at least 3 months and whether the table grows without limit, the clean-up job, events for logins, users, plugins, themes and files enabled, excluded post types, log size. Changes nothing.',
            [],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [WpActivityLog::class, 'audit']
        ));
    }
}
