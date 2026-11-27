<?php
namespace Divi5Mcp\Wp\ActivityLog;

use Divi5Mcp\ActivityLog\ActivityLogRules;
use Divi5Mcp\Mcp\StrictFlag;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Site\PrivateText;
use Divi5Mcp\Wp\SiteGround\SiteGround;

/**
 * get_activity_log, get/set/restore_activity_log_settings and audit_activity_log for WP Activity Log
 * (wp-security-audit-log). Events are read from the plugin's own table through its connection and turned into text
 * by its own message builder, after private values were taken out of the event data. Settings are written with the
 * plugin's own setters (Settings_Helper, Plugin_Settings_Helper), which also log the change in the activity log
 * itself. Nothing here can switch logging off, purge the log or delete events.
 */
final class WpActivityLog
{
    const SNAPSHOTS = 'divi5_mcp_activity_log_snapshots';
    const SETTINGS = 'WSAL\\Helpers\\Settings_Helper';
    const PLUGIN_SETTINGS = 'WSAL\\Helpers\\Plugin_Settings_Helper';
    const OCCURRENCES = 'WSAL\\Entities\\Occurrences_Entity';
    const METADATA = 'WSAL\\Entities\\Metadata_Entity';
    const ALERTS = 'WSAL\\Controllers\\Alert_Manager';
    const FRONTEND = ['frontend_register' => 'register', 'frontend_login' => 'login', 'frontend_woocommerce' => 'woocommerce'];
    const MCP_NOTE = 'This log also records what the MCP itself changes (pages, settings, plugins), under the WordPress user the connection uses. only_mcp_user: true limits the events to that user.';

    /** Version of the active WP Activity Log, or null. */
    public static function version(): ?string
    {
        return defined('WSAL_VERSION') && class_exists(self::SETTINGS) && class_exists(self::PLUGIN_SETTINGS) && class_exists(self::OCCURRENCES) && class_exists(self::ALERTS)
            ? (string) constant('WSAL_VERSION') : null;
    }

    public static function missing(): ToolException
    {
        return SiteGround::missing('WP Activity Log (wp-security-audit-log)', 'wp-security-audit-log');
    }

    private static function requireActive(): void
    {
        if (self::version() === null) {
            throw self::missing();
        }
    }

    /** @return mixed */
    private static function option(string $name, $default = null)
    {
        return call_user_func([self::SETTINGS, 'get_option_value'], $name, $default);
    }

    private static function flag(string $name, bool $default = false): bool
    {
        return (bool) call_user_func([self::SETTINGS, 'get_boolean_option_value'], $name, $default);
    }

    /** @return array<int, array> event id => the plugin's definition */
    private static function alerts(): array
    {
        try {
            $alerts = call_user_func([self::ALERTS, 'get_alerts']);
            return is_array($alerts) ? $alerts : [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** @return int[] */
    private static function ints($list): array
    {
        $list = is_array($list) ? $list : explode(',', (string) $list);
        $out = [];
        foreach ($list as $item) {
            if (is_numeric($item) && (int) $item > 0) {
                $out[] = (int) $item;
            }
        }
        $out = array_values(array_unique($out));
        sort($out);
        return $out;
    }

    /** @return array{always: int[], default: int[], geek: int[]} the plugin's own event lists */
    private static function eventLists(): array
    {
        return [
            'always' => self::ints(call_user_func([self::SETTINGS, 'get_default_always_disabled_alerts'])),
            'default' => self::ints(call_user_func([self::SETTINGS, 'get_default_disabled_alerts'])),
            'geek' => self::ints(call_user_func([self::PLUGIN_SETTINGS, 'get_geek_alerts'])),
        ];
    }

    /** @return array{values: array<string, mixed>, disabled_events: int[], lists: array<string, string[]>} */
    public static function state(): array
    {
        $lists = self::eventLists();
        $disabled = self::ints(array_merge(self::ints(self::option('disabled-alerts', [])), $lists['always']));
        $frontend = self::option('wsal_frontend-events', []);
        $frontend = is_array($frontend) ? $frontend : [];
        $timezone = self::option('timezone', 'wp');
        $column = self::option('type_username', 'display_name');
        $values = [
            'retention' => ActivityLogRules::readRetention(self::flag('pruning-date-e'), self::option('pruning-date')),
            'log_level' => ActivityLogRules::logLevel($disabled, $lists['always'], $lists['default'], $lists['geek']),
            'login_page_notification' => self::flag('login_page_notification'),
            'login_page_notification_text' => (string) (is_scalar($text = self::option('login_page_notification_text', '')) ? $text : ''),
        ];
        foreach (self::FRONTEND as $key => $name) {
            $values[$key] = !empty($frontend[$name]);
        }
        $values += [
            'background_events' => self::flag('wp-backend'),
            'timezone' => in_array($timezone, ActivityLogRules::TIMEZONES, true) ? $timezone : 'wp',
            'show_milliseconds' => self::flag('show_milliseconds', true),
            'user_column' => in_array($column, ActivityLogRules::USER_COLUMNS, true) ? $column : 'display_name',
        ];
        return [
            'values' => $values,
            'disabled_events' => $disabled,
            'lists' => [
                'post_types' => ActivityLogRules::readList(self::option('custom-post-types', '')),
                'custom_fields' => ActivityLogRules::readList(self::option('excluded-post-meta', '')),
            ],
        ];
    }

    private static function snapshotList(): array
    {
        $out = [];
        foreach (SiteGround::history(self::SNAPSHOTS) as $i => $entry) {
            $out[] = ['index' => $i, 'time' => gmdate('Y-m-d H:i', (int) ($entry['time'] ?? 0)) . ' UTC', 'source' => (string) ($entry['source'] ?? '')];
        }
        return $out;
    }

    // ---------------------------------------------------------------------------------------------- reading events

    /** Reads with login names are written to the MCP's audit log. */
    public static function auditRead(array $args): bool
    {
        return !empty($args['include_user_logins']);
    }

    public static function events(array $args): array
    {
        if (self::version() === null) {
            return ['active' => false, 'note' => self::missing()->getMessage()];
        }
        StrictFlag::onlyArgs($args, ['since', 'until', 'event_ids', 'severity', 'object', 'event_type', 'post_id', 'limit', 'offset', 'include_user_logins', 'only_mcp_user']);
        $filters = ActivityLogRules::filters($args);
        $includeLogins = StrictFlag::arg($args, 'include_user_logins');
        $onlyMcp = StrictFlag::arg($args, 'only_mcp_user');

        $db = call_user_func([self::OCCURRENCES, 'get_connection']);
        $table = (string) call_user_func([self::OCCURRENCES, 'get_table_name']);
        $where = ['1 = %d'];
        $params = [1];
        if (is_multisite()) {
            $where[] = 'site_id = %d';
            $params[] = get_current_blog_id();
        }
        if ($filters['since'] !== null) {
            $where[] = 'created_on >= %d';
            $params[] = $filters['since'];
        }
        if ($filters['until'] !== null) {
            $where[] = 'created_on < %d';
            $params[] = $filters['until'] + 1;
        }
        if ($filters['event_ids'] !== []) {
            $where[] = 'alert_id IN (' . implode(',', array_fill(0, count($filters['event_ids']), '%d')) . ')';
            $params = array_merge($params, $filters['event_ids']);
        }
        if ($filters['severities'] !== []) {
            $where[] = 'severity IN (' . implode(',', array_fill(0, count($filters['severities']), '%s')) . ')';
            $params = array_merge($params, array_map('strval', $filters['severities']));
        }
        foreach (['object', 'event_type'] as $column) {
            if ($filters[$column] !== null) {
                $where[] = $column . ' = %s';
                $params[] = $filters[$column];
            }
        }
        if ($filters['post_id'] !== null) {
            $where[] = 'post_id = %d';
            $params[] = $filters['post_id'];
        }
        $me = wp_get_current_user();
        if ($onlyMcp) {
            $where[] = '(user_id = %d OR username = %s)';
            $params[] = (int) $me->ID;
            $params[] = (string) $me->user_login;
        }
        $params[] = $filters['limit'] + 1;
        $params[] = $filters['offset'];
        $privacy = $includeLogins
            ? 'Login names are included on request. IP addresses, e-mail addresses and user agents are never returned.'
            : 'Users are given as user ID and role only (include_user_logins: true adds the login name). IP addresses, e-mail addresses and user agents are never returned.';
        if ($db->get_var($db->prepare('SHOW TABLES LIKE %s', $db->esc_like($table))) !== $table) {
            // The plugin creates its table with the first event it logs.
            return [
                'active' => true,
                'events' => [],
                'count' => 0,
                'offset' => $filters['offset'],
                'next_offset' => null,
                'order' => 'newest first; times are UTC',
                'privacy' => $privacy,
                'note' => self::MCP_NOTE,
                'mcp_user_id' => (int) $me->ID,
                'hint' => 'Nothing has been logged yet: the plugin creates its events table with the first event. audit_activity_log checks whether logging works.',
            ];
        }
        $sql = $db->prepare("SELECT * FROM `{$table}` WHERE " . implode(' AND ', $where) . ' ORDER BY created_on DESC, id DESC LIMIT %d OFFSET %d', $params);
        $db->suppress_errors(true);
        $rows = $db->get_results($sql, ARRAY_A);
        $error = (string) $db->last_error;
        $db->suppress_errors(false);
        if (!is_array($rows) || $error !== '') {
            throw new ToolException('The activity log table could not be read' . ($error !== '' ? ' (database error)' : '') . '. audit_activity_log checks whether logging works.');
        }
        $more = count($rows) > $filters['limit'];
        $rows = array_slice($rows, 0, $filters['limit']);

        $withMeta = $rows;
        try {
            if ($withMeta !== []) {
                call_user_func_array([self::OCCURRENCES, 'get_multi_meta_array'], [&$withMeta]);
            }
        } catch (\Throwable $e) {
            $withMeta = [];
        }
        $alerts = self::alerts();
        $events = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $meta = is_array($withMeta[$id]['meta_values'] ?? null) ? $withMeta[$id]['meta_values'] : [];
            $events[] = self::eventRow($row, $meta, $alerts, $includeLogins);
        }
        $out = [
            'active' => true,
            'events' => $events,
            'count' => count($events),
            'offset' => $filters['offset'],
            'next_offset' => $more ? $filters['offset'] + $filters['limit'] : null,
            'order' => 'newest first; times are UTC',
            'privacy' => $privacy,
            'note' => self::MCP_NOTE,
            'mcp_user_id' => (int) $me->ID,
        ];
        if ($events === [] && $filters['offset'] === 0) {
            $out['hint'] = 'No events match. Without filters an empty answer means nothing was logged yet; audit_activity_log checks whether logging works.';
        }
        return $out;
    }

    /** One event for the answer. */
    private static function eventRow(array $row, array $meta, array $alerts, bool $includeLogins): array
    {
        $eventId = (int) $row['alert_id'];
        $username = is_string($row['username'] ?? null) ? trim($row['username']) : '';
        $pseudo = $username !== '' && ActivityLogRules::isPseudoUser($username);
        $userId = isset($row['user_id']) && is_numeric($row['user_id']) && (int) $row['user_id'] > 0 ? (int) $row['user_id'] : null;
        if ($userId === null && $username !== '' && !$pseudo) {
            $found = get_user_by('login', $username);
            $userId = $found ? (int) $found->ID : null;
        }
        $user = ['id' => $userId, 'roles' => ActivityLogRules::roles($row['user_roles'] ?? '')];
        if ($pseudo) {
            $user['actor'] = $username;
        } elseif ($includeLogins && $username !== '') {
            $user['login'] = PrivateText::scrub($username);
        }

        $definition = is_array($alerts[$eventId] ?? null) ? $alerts[$eventId] : [];
        $html = '';
        try {
            $item = $row;
            $item['meta_values'] = ActivityLogRules::cleanMeta($meta, $includeLogins);
            $html = (string) call_user_func([self::OCCURRENCES, 'get_alert_message'], $item, 'dashboard-widget');
        } catch (\Throwable $e) {
            $html = '';
        }
        $names = $username !== '' ? [$username] : [];
        $event = [
            'id' => (int) $row['id'],
            'time' => gmdate('Y-m-d H:i:s', (int) $row['created_on']) . ' UTC',
            'event_id' => $eventId,
            'severity' => ActivityLogRules::severityName($row['severity'] ?? 0),
            'object' => (string) ($row['object'] ?? ''),
            'event_type' => (string) ($row['event_type'] ?? ''),
            'user' => $user,
            'description' => PrivateText::plain((string) ($definition['desc'] ?? ''), 200),
            'message' => ActivityLogRules::cleanMessage($html, $includeLogins, $names),
        ];
        if (!empty($row['post_id']) && (int) $row['post_id'] > 0) {
            $event['post_id'] = (int) $row['post_id'];
            $event['post_type'] = (string) ($row['post_type'] ?? '');
        }
        return $event;
    }

    // ------------------------------------------------------------------------------------------------- settings

    public static function readSettings(array $args): array
    {
        $version = self::version();
        if ($version === null) {
            return ['active' => false, 'note' => self::missing()->getMessage()];
        }
        StrictFlag::onlyArgs($args, ['category']);
        $state = self::state();
        $alerts = self::alerts();
        $categories = [];
        $listed = null;
        $wanted = isset($args['category']) && is_string($args['category']) ? trim($args['category']) : '';
        foreach ($alerts as $id => $alert) {
            $category = html_entity_decode((string) ($alert['category'] ?? ''), ENT_QUOTES, 'UTF-8');
            $sub = html_entity_decode((string) ($alert['subcategory'] ?? ''), ENT_QUOTES, 'UTF-8');
            $name = $category . ' > ' . $sub;
            if (!isset($categories[$name])) {
                $categories[$name] = ['category' => $name, 'events' => 0, 'disabled' => 0];
            }
            $categories[$name]['events']++;
            $off = in_array((int) $id, $state['disabled_events'], true);
            if ($off) {
                $categories[$name]['disabled']++;
            }
            if ($wanted !== '' && (strcasecmp($wanted, $name) === 0 || strcasecmp($wanted, $category) === 0 || strcasecmp($wanted, $sub) === 0)) {
                $listed[] = [
                    'id' => (int) $id,
                    'description' => PrivateText::plain((string) ($alert['desc'] ?? ''), 200),
                    'enabled' => !$off,
                    'can_be_disabled_here' => !in_array((int) $id, ActivityLogRules::PROTECTED_EVENTS, true),
                ];
            }
        }
        if ($wanted !== '' && $listed === null) {
            throw new ToolException('Unknown category "' . substr($wanted, 0, 80) . '". Use a name from "event_categories" (the part before or after " > ", or the whole).');
        }
        $disabledKnown = [];
        foreach ($state['disabled_events'] as $id) {
            if (isset($alerts[$id])) {
                $disabledKnown[] = ['id' => $id, 'description' => PrivateText::plain((string) ($alerts[$id]['desc'] ?? ''), 200)];
            }
        }
        $out = [
            'active' => true,
            'version' => $version,
            'settings' => ActivityLogRules::describe($state['values']),
            'events' => [
                'total' => count($alerts),
                'disabled_count' => count($disabledKnown),
                'disabled' => array_slice($disabledKnown, 0, 150),
                'how' => 'events_enable / events_disable in set_activity_log_settings take event IDs. get_activity_log_settings {"category": "..."} lists the events of one category.',
            ],
            'event_categories' => array_values($categories),
            'excluded_objects' => [
                'post_types' => $state['lists']['post_types'],
                'custom_fields' => $state['lists']['custom_fields'],
                'how' => 'exclude_add / exclude_remove {"post_types": [...], "custom_fields": [...]}. Excluded objects are not logged at all.',
            ],
            'not_settable' => ActivityLogRules::NOT_SETTABLE,
            'state_hash' => ActivityLogRules::hash($state),
            'snapshots' => self::snapshotList(),
            'next_step' => 'audit_activity_log tells what to improve. Changes: set_activity_log_settings with dry_run: true first. Every change is itself written to the activity log.',
        ];
        if ($listed !== null) {
            $out['category_events'] = $listed;
        }
        return $out;
    }

    /** Applies one scalar setting with the plugin's own setter. */
    private static function apply(string $key, $value): void
    {
        $settings = self::SETTINGS;
        $plugin = self::PLUGIN_SETTINGS;
        switch ($key) {
            case 'retention':
                if ($value === ActivityLogRules::KEEP_ALL) {
                    $settings::set_pruning_date_settings(false, false, '');
                } else {
                    $settings::set_pruning_date_settings(true, $value, ActivityLogRules::retentionUnit($value));
                }
                return;
            case 'login_page_notification':
                $plugin::set_login_page_notification($value);
                return;
            case 'login_page_notification_text':
                $plugin::set_login_page_notification_text($value);
                return;
            case 'frontend_register':
            case 'frontend_login':
            case 'frontend_woocommerce':
                $current = self::option('wsal_frontend-events', []);
                $current = (is_array($current) ? $current : []) + ['register' => false, 'login' => false, 'woocommerce' => false, 'gravityforms' => false];
                $new = $current;
                $new[self::FRONTEND[$key]] = (bool) $value;
                call_user_func([self::ALERTS, 'report_enabled_disabled_event'], $current, $new, true);
                $settings::set_frontend_events($new);
                return;
            case 'background_events':
                $settings::set_boolean_option_value('wp-backend', (bool) $value);
                return;
            case 'timezone':
                $plugin::set_timezone($value);
                return;
            case 'show_milliseconds':
                $plugin::set_show_milliseconds((bool) $value);
                return;
            case 'user_column':
                $plugin::set_type_username($value);
                return;
        }
    }

    /**
     * The common write path.
     *
     * @param array<string, mixed> $changes validated scalar settings without log_level
     * @param string|null $level basic | geek to store as the log level, or null
     * @param int[]|null $disabled the complete new list of disabled events, or null to leave them
     * @param array<string, string[]> $lists exclude list => complete new content
     */
    private static function write(array $changes, ?string $level, ?array $disabled, array $lists, bool $confirmShorter, bool $dryRun, $expectedHash, string $source, array $extra = []): array
    {
        $before = self::state();
        $hash = ActivityLogRules::hash($before);
        $diff = ActivityLogRules::diff($before['values'], $changes);
        $warnings = [];
        if (isset($diff['retention'])) {
            $from = ActivityLogRules::retentionDays((string) $diff['retention']['from']);
            $to = ActivityLogRules::retentionDays((string) $diff['retention']['to']);
            if ($to < $from) {
                if (!$confirmShorter) {
                    throw new ToolException('Refused, nothing was changed: retention "' . $diff['retention']['to'] . '" is shorter than the current "' . $diff['retention']['from'] . '". The plugin\'s next clean-up then deletes every older event for good. Ask the user; with their agreement repeat with confirm_shorter_retention: true.');
                }
                $warnings[] = 'retention: events older than ' . $diff['retention']['to'] . ' are deleted by the plugin\'s next clean-up and cannot be brought back (restore_activity_log_settings restores the setting, not the events).';
            }
        }
        $eventChange = null;
        if ($disabled !== null && $disabled !== $before['disabled_events']) {
            $eventChange = [
                'newly_disabled' => array_values(array_diff($disabled, $before['disabled_events'])),
                'newly_enabled' => array_values(array_diff($before['disabled_events'], $disabled)),
            ];
        }
        $eventLists = self::eventLists();
        $levelAfter = $disabled === null ? $before['values']['log_level'] : ActivityLogRules::logLevel($disabled, $eventLists['always'], $eventLists['default'], $eventLists['geek']);
        if ($levelAfter !== $before['values']['log_level']) {
            $diff['log_level'] = ['from' => $before['values']['log_level'], 'to' => $levelAfter];
        }
        if ($level !== null && $eventChange !== null) {
            $warnings[] = 'log_level: the list of disabled events is replaced by the plugin\'s list for "' . $level . '"; events switched by hand before are in the snapshot.';
        }
        $listChange = [];
        foreach ($lists as $list => $items) {
            if ($items !== ($before['lists'][$list] ?? [])) {
                $listChange[$list] = ['from' => $before['lists'][$list] ?? [], 'to' => $items];
            }
        }
        if ($listChange !== []) {
            $warnings[] = 'Excluded post types and custom fields are not logged at all from now on.';
        }
        $report = [
            'dry_run' => $dryRun,
            'will_change' => $diff === [] ? new \stdClass() : $diff,
            'events' => $eventChange === null ? new \stdClass() : $eventChange,
            'excluded_objects' => $listChange === [] ? new \stdClass() : $listChange,
            'already_set' => array_values(array_diff(array_keys($changes), array_keys($diff))),
            'warnings' => $warnings,
        ] + $extra;
        if ($dryRun) {
            return $report + ['state_hash' => $hash, 'next_step' => 'Nothing was changed. Show this to the user; call again without dry_run and with expected_state_hash to apply.'];
        }
        SiteGround::assertHash($expectedHash, $hash, 'get_activity_log_settings');
        if ($diff === [] && $eventChange === null && $listChange === []) {
            return $report + ['note' => 'Nothing to do: everything is already set like that.', 'state_hash' => $hash];
        }

        SiteGround::pushSnapshot(self::SNAPSHOTS, $before, $source);
        $failed = [];
        foreach ($diff as $key => $change) {
            if ($key === 'log_level') {
                continue;
            }
            try {
                self::apply($key, $change['to']);
            } catch (\Throwable $e) {
                $failed[$key] = 'the plugin raised ' . get_class($e);
            }
        }
        if ($eventChange !== null) {
            try {
                // Same steps as the plugin's "Enable/Disable Events" page: report the difference, then store the list.
                // A log level switch is not reported per event (the plugin's own level form does not either).
                $skip = $level === null ? [] : $eventLists['geek'];
                call_user_func([self::ALERTS, 'report_enabled_disabled_event'], array_values(array_diff($eventChange['newly_enabled'], $skip)), array_values(array_diff($disabled, $skip)));
                call_user_func([self::SETTINGS, 'set_disabled_alerts'], $disabled);
            } catch (\Throwable $e) {
                $failed['events'] = 'the plugin raised ' . get_class($e);
            }
        }
        if ($level !== null) {
            call_user_func([self::SETTINGS, 'set_option_value'], 'details-level', $level);
        }
        foreach ($listChange as $list => $change) {
            try {
                if ($list === 'post_types') {
                    call_user_func([self::PLUGIN_SETTINGS, 'set_excluded_post_types'], $change['to']);
                } else {
                    call_user_func([self::SETTINGS, 'set_excluded_post_meta_fields'], $change['to']);
                }
            } catch (\Throwable $e) {
                $failed[$list] = 'the plugin raised ' . get_class($e);
            }
        }
        wp_cache_flush();
        $after = self::state();
        $verified = [];
        foreach ($diff as $key => $change) {
            $verified[$key] = !isset($failed[$key]) && ($after['values'][$key] ?? null) === $change['to'];
        }
        if ($eventChange !== null) {
            $verified['events'] = !isset($failed['events']) && $after['disabled_events'] === $disabled;
        }
        foreach ($listChange as $list => $change) {
            $verified[$list] = !isset($failed[$list]) && $after['lists'][$list] === $change['to'];
        }
        return $report + [
            'verified' => $verified,
            'failed' => $failed === [] ? new \stdClass() : $failed,
            'logged' => 'WP Activity Log recorded these changes as events of its own (get_activity_log {"object": "activity-log"} or only_mcp_user: true).',
            'snapshot_index' => 0,
            'undo' => 'restore_activity_log_settings {"index": 0, "expected_state_hash": ...} puts the settings back (not events a shorter retention already deleted).',
            'state_hash' => ActivityLogRules::hash($after),
        ];
    }

    public static function set(array $args): array
    {
        self::requireActive();
        StrictFlag::onlyArgs($args, ['changes', 'events_enable', 'events_disable', 'exclude_add', 'exclude_remove', 'confirm_shorter_retention', 'dry_run', 'expected_state_hash']);
        $dryRun = StrictFlag::arg($args, 'dry_run');
        $confirm = StrictFlag::arg($args, 'confirm_shorter_retention');
        $changes = ActivityLogRules::validateChanges($args['changes'] ?? null);
        $enable = isset($args['events_enable']) ? ActivityLogRules::eventIds($args['events_enable'], 'events_enable') : [];
        $disable = isset($args['events_disable']) ? ActivityLogRules::eventIds($args['events_disable'], 'events_disable') : [];
        $add = ActivityLogRules::validateListEdits($args['exclude_add'] ?? null, 'exclude_add', true);
        $remove = ActivityLogRules::validateListEdits($args['exclude_remove'] ?? null, 'exclude_remove', false);
        if ($changes === [] && $enable === [] && $disable === [] && $add === [] && $remove === []) {
            throw new ToolException('Nothing to change: pass "changes" {setting: value}, "events_enable" / "events_disable" [event IDs] and/or "exclude_add" / "exclude_remove" {post_types, custom_fields}. get_activity_log_settings lists them.');
        }
        if (array_intersect($enable, $disable) !== []) {
            throw new ToolException('The same event ID is in events_enable and events_disable: ' . implode(', ', array_intersect($enable, $disable)) . '.');
        }
        $protected = ActivityLogRules::protectedAmong($disable);
        if ($protected !== []) {
            throw new ToolException('Refused, nothing was changed: event(s) ' . implode(', ', $protected) . ' cannot be switched off through the MCP. ' . ActivityLogRules::NOT_SETTABLE['protected_events']);
        }
        $alerts = self::alerts();
        $unknown = array_values(array_diff(array_merge($enable, $disable), array_map('intval', array_keys($alerts))));
        if ($unknown !== []) {
            throw new ToolException('Unknown event ID(s): ' . implode(', ', $unknown) . '. get_activity_log_settings {"category": "..."} lists the events with their IDs. Nothing was changed.');
        }
        foreach ($add['post_types'] ?? [] as $type) {
            if (!post_type_exists($type)) {
                throw new ToolException('Post type "' . $type . '" does not exist on this site. Nothing was changed.');
            }
        }
        $state = self::state();
        $level = null;
        $disabled = null;
        if (isset($changes['log_level'])) {
            $level = $changes['log_level'];
            unset($changes['log_level']);
            $lists = self::eventLists();
            // The plugin's own lists for the two levels (Plugin_Settings_Helper::set_basic_mode / set_geek_mode).
            $disabled = self::ints(array_merge($lists['always'], $lists['default'], $level === 'basic' ? $lists['geek'] : []));
        }
        if ($enable !== [] || $disable !== []) {
            $disabled = ActivityLogRules::editEvents($disabled ?? $state['disabled_events'], $disable, $enable);
        }
        $lists = [];
        foreach (ActivityLogRules::LISTS as $list) {
            if (isset($add[$list]) || isset($remove[$list])) {
                $lists[$list] = ActivityLogRules::editList($state['lists'][$list], $add[$list] ?? [], $remove[$list] ?? []);
            }
        }
        return self::write($changes, $level, $disabled, $lists, $confirm, $dryRun, $args['expected_state_hash'] ?? null, 'set_activity_log_settings');
    }

    public static function restore(array $args): array
    {
        self::requireActive();
        StrictFlag::onlyArgs($args, ['index', 'confirm_shorter_retention', 'dry_run', 'expected_state_hash']);
        $dryRun = StrictFlag::arg($args, 'dry_run');
        $confirm = StrictFlag::arg($args, 'confirm_shorter_retention');
        $snapshot = SiteGround::snapshot(self::SNAPSHOTS, $args['index'] ?? null, 'get_activity_log_settings');
        $state = self::state();
        $skipped = [];
        $changes = [];
        foreach (ActivityLogRules::settableKeys() as $key) {
            if ($key === 'log_level' || !array_key_exists($key, (array) ($snapshot['values'] ?? []))) {
                continue;
            }
            $value = $snapshot['values'][$key];
            if ($key === 'login_page_notification_text' && $value === '') {
                $changes[$key] = ''; // no text was stored then
                continue;
            }
            try {
                $changes[$key] = ActivityLogRules::validateValue($key, $value);
            } catch (ToolException $e) {
                $skipped[] = $key . ' (the saved value "' . (is_scalar($value) ? substr((string) $value, 0, 40) : '?') . '" is not allowed through the MCP; left as it is now)';
            }
        }
        $disabled = null;
        if (is_array($snapshot['disabled_events'] ?? null)) {
            $disabled = self::ints($snapshot['disabled_events']);
            $newlyOff = array_diff($disabled, $state['disabled_events']);
            $keep = ActivityLogRules::protectedAmong($newlyOff);
            if ($keep !== []) {
                $disabled = array_values(array_diff($disabled, $keep));
                $skipped[] = 'events ' . implode(', ', $keep) . ' (were disabled in the snapshot; protected events are not switched off through the MCP)';
            }
        }
        $lists = [];
        foreach (ActivityLogRules::LISTS as $list) {
            if (!is_array($snapshot['lists'][$list] ?? null)) {
                continue;
            }
            $saved = ActivityLogRules::readList($snapshot['lists'][$list]);
            $kept = [];
            foreach ($saved as $item) {
                $isProtected = $list === 'post_types' ? ActivityLogRules::isProtectedPostType($item) : ActivityLogRules::isProtectedField($item);
                if ($isProtected && !in_array($item, $state['lists'][$list], true)) {
                    $skipped[] = $list . ': ' . $item . ' (was excluded in the snapshot; it is not excluded again through the MCP)';
                    continue;
                }
                $kept[] = $item;
            }
            $lists[$list] = $kept;
        }
        return self::write($changes, null, $disabled, $lists, $confirm, $dryRun, $args['expected_state_hash'] ?? null, 'restore_activity_log_settings ' . (int) $args['index'], ['restoring_index' => (int) $args['index'], 'not_restored' => $skipped]);
    }

    // --------------------------------------------------------------------------------------------------- audit

    public static function audit(array $args): array
    {
        $version = self::version();
        if ($version === null) {
            return ['active' => false, 'note' => self::missing()->getMessage()];
        }
        $state = self::state();
        $db = call_user_func([self::OCCURRENCES, 'get_connection']);
        $table = (string) call_user_func([self::OCCURRENCES, 'get_table_name']);
        $metaTable = class_exists(self::METADATA) ? (string) call_user_func([self::METADATA, 'get_table_name']) : '';
        $exists = false;
        $rows = null;
        $size = null;
        $age = null;
        try {
            $db->suppress_errors(true);
            $exists = $db->get_var($db->prepare('SHOW TABLES LIKE %s', $db->esc_like($table))) === $table;
            if ($exists) {
                $rows = (int) $db->get_var("SELECT COUNT(*) FROM `{$table}`");
                $newest = $db->get_var("SELECT MAX(created_on) FROM `{$table}`");
                $age = is_numeric($newest) && (float) $newest > 0 ? max(0.0, (time() - (float) $newest) / 3600) : null;
                $bytes = $db->get_var($db->prepare('SELECT SUM(data_length + index_length) FROM information_schema.TABLES WHERE table_schema = DATABASE() AND table_name IN (%s, %s)', $table, $metaTable));
                $size = is_numeric($bytes) ? round(((float) $bytes) / 1048576, 1) : null;
            }
        } catch (\Throwable $e) {
            $exists = $exists && $rows !== null;
        } finally {
            $db->suppress_errors(false);
        }
        $checks = ActivityLogRules::audit([
            'logging_enabled' => !self::flag('db_logging_disabled'),
            'table_exists' => $exists,
            'retention' => $state['values']['retention'],
            'disabled_events' => $state['disabled_events'],
            'known_events' => array_map('intval', array_keys(self::alerts())),
            'excluded_post_types' => $state['lists']['post_types'],
            'rows' => $rows,
            'size_mb' => $size,
            'newest_event_age_hours' => $age,
            'cleanup_scheduled' => wp_next_scheduled('wsal_cleanup_hook') !== false,
            'file_monitor' => defined('WFCM_PLUGIN_FILE') || defined('MFM_BASE_URL'),
        ]);
        $counts = ['ok' => 0, 'info' => 0, 'warning' => 0, 'problem' => 0];
        foreach ($checks as $check) {
            $counts[$check['status']]++;
        }
        return [
            'active' => true,
            'version' => $version,
            'summary' => $counts,
            'checks' => $checks,
            'log_level' => $state['values']['log_level'],
            'note' => self::MCP_NOTE,
            'not_offered' => 'Switching logging off, purging the log and deleting events are never done through the MCP.',
        ];
    }
}
