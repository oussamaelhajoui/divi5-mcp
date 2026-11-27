<?php
namespace Divi5Mcp\ActivityLog;

use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Site\PrivateText;

/**
 * Pure rules for WP Activity Log (wp-security-audit-log 5.7.x): the filters of get_activity_log, the privacy rules for
 * events (no IP addresses, e-mail addresses or user agents; login names only on request), the closed list of settings
 * the MCP may change, what stays with the owner so an AI cannot erase its own trail (logging as a whole, purging,
 * deleting events, the events and post types that record what the MCP itself does), and the audit checks.
 * No WordPress functions.
 */
final class ActivityLogRules
{
    const WP_ADMIN = 'wp-admin > WP Activity Log';
    const MAX_LIMIT = 100;
    const DEFAULT_LIMIT = 25;
    const MAX_OFFSET = 100000;
    const MIN_RETENTION_DAYS = 90;
    const KEEP_ALL = 'keep_all';
    const USER_REMOVED = '[user]';
    const REMOVED = '[removed]';

    /** name => the plugin's severity code */
    const SEVERITIES = ['critical' => 500, 'high' => 400, 'medium' => 300, 'low' => 250, 'info' => 200];

    /** Names the plugin stores as "user" for events without a person. */
    const PSEUDO_USERS = ['System', 'Plugins', 'Plugin', 'Website Visitor', 'Unregistered user', 'Unknown User', 'WooCommerce System', 'Deleted', 'WordPress'];

    /**
     * Account names that are ordinary words and name no person. They are not searched for in message texts (a page
     * titled "Admin page" must stay readable); where the plugin puts a user name itself, it is removed all the same.
     */
    const GENERIC_LOGINS = ['admin', 'administrator', 'user', 'editor', 'author', 'webmaster', 'root', 'test', 'demo', 'info', 'support', 'wordpress', 'system', 'guest'];

    /**
     * Events that can never be switched off through the MCP: logins, user and role changes, plugin and theme installs
     * and edits, and everything the activity log records about its own settings.
     */
    const PROTECTED_EVENTS = [
        1000, 1002, 1003,
        4000, 4001, 4002, 4003, 4004, 4005, 4006, 4007,
        5000, 5001, 5002, 5003, 5004, 5005, 5006, 5007, 5031,
        2046, 2051,
        6000, 6006, 6034, 6038, 6039, 6043, 6046, 6047, 6048, 6049, 6050, 6051, 6052, 6053, 6054, 6055, 6056, 6057, 6058, 6060, 6062,
        6310, 6311, 6312, 6313, 6314, 6315, 6316, 6317, 6318, 6319, 6320, 6321, 6322, 6323, 6324, 6325, 6326, 6327, 6328,
    ];

    /** The event groups audit_activity_log checks: id => [label, event ids]. */
    const KEY_EVENTS = [
        'login_events' => ['logins and failed logins', [1000, 1002, 1003]],
        'user_events' => ['new users, role and password changes, deleted users', [4000, 4001, 4002, 4003, 4007]],
        'plugin_events' => ['plugins installed, activated, deactivated, uninstalled, updated', [5000, 5001, 5002, 5003, 5004]],
        'theme_events' => ['themes installed, activated, updated', [5005, 5006, 5031]],
        'file_events' => ['files uploaded or deleted in the media library, files changed with the plugin or theme editor', [2010, 2011, 2046, 2051]],
    ];

    /** Post types whose changes must stay in the log: the MCP edits them. Plus every type that starts with "et_". */
    const PROTECTED_POST_TYPES = ['post', 'page', 'attachment', 'nav_menu_item', 'wp_navigation', 'wp_template', 'wp_template_part', 'wp_global_styles', 'custom_css', 'wp_block'];

    /** Custom-field prefixes that must stay in the log (Divi, SEO plugins, WordPress core). */
    const PROTECTED_FIELD_PREFIXES = ['_et_', 'et_', '_wp_', '_thumbnail_id', '_aioseo', '_yoast_wpseo', 'rank_math', '_divi5_mcp'];

    /**
     * key => [type, what it does, recommendation]. Types: retention, level, bool, text, timezone, user_column.
     */
    const SETTINGS = [
        'retention' => ['retention', 'How long events are kept: "keep_all" or "<number> days|months|years". Older events are deleted by the plugin\'s daily clean-up.', 'A period of 6 months or longer (never under 3 months); "keep_all" lets the table grow without limit.'],
        'log_level' => ['level', 'basic: the common events; geek: every event the plugin knows. Reads "custom" when single events were switched by hand. Setting it replaces the list of disabled events.', 'geek on a site where changes must be traceable; basic keeps the log smaller.'],
        'login_page_notification' => ['bool', 'Shows a notice on the WordPress login page that activity is logged.', 'true when users must be told that their actions are logged (privacy policy); the text is login_page_notification_text.'],
        'login_page_notification_text' => ['text', 'The text of the login page notice (plain text, a, br, code, em, strong and p tags; at most 500 characters).', 'One short sentence that names what is logged and why.'],
        'frontend_register' => ['bool', 'Logs user registrations made on the public site.', 'true only when visitors can register.'],
        'frontend_login' => ['bool', 'Logs logins through front-end login forms (shop or membership pages).', 'true when the site has such a form.'],
        'frontend_woocommerce' => ['bool', 'Logs visitor orders and stock changes of WooCommerce.', 'true on a shop.'],
        'background_events' => ['bool', 'Logs changes made by WordPress itself in the background (automatic updates, cron).', 'false: mostly noise; true while looking for an unexplained change.'],
        'timezone' => ['timezone', 'Time zone of the times in the log viewer: wp (the site\'s time zone) or utc.', 'wp.'],
        'show_milliseconds' => ['bool', 'Shows milliseconds in the log viewer.', 'true: it shows the order of events in one request.'],
        'user_column' => ['user_column', 'What the log viewer shows as user: username, first_last_name or display_name.', 'username: unambiguous.'],
    ];

    const TIMEZONES = ['wp', 'utc'];
    const USER_COLUMNS = ['username', 'first_last_name', 'display_name'];
    const LISTS = ['post_types', 'custom_fields'];

    /** What the MCP never does, with the reason. */
    const NOT_SETTABLE = [
        'logging_on_off' => 'Switching the logging to the database off, hiding the plugin, deactivating it through these tools: not offered. An AI must not be able to stop the record of its own changes. ' . self::WP_ADMIN . ' > Settings.',
        'purge_and_delete' => 'Purging the log, deleting events and resetting the plugin: not offered, for the same reason.',
        'short_retention' => 'A retention period under 3 months is refused; a shorter period than the current one needs confirm_shorter_retention, because the next clean-up deletes the older events for good.',
        'protected_events' => 'These events cannot be switched off here (logins, user changes, plugins and themes, file editors, the activity log\'s own settings): ' . '1000, 1002, 1003, 4000-4007, 5000-5007, 5031, 2046, 2051, 6000-6062, 6310-6328.',
        'excluded_users_roles_ips' => 'Excluding users, roles or IP addresses from the log: not offered (it would hide a person or this connection). ' . self::WP_ADMIN . ' > Settings > Exclude Objects.',
        'protected_post_types' => 'Post types the MCP edits cannot be excluded from the log: ' . 'post, page, attachment, nav_menu_item, wp_navigation, wp_template, wp_template_part, wp_global_styles, custom_css, wp_block and every type starting with et_ (Divi). Custom fields starting with _et_, et_, _wp_, _thumbnail_id, _aioseo, _yoast_wpseo, rank_math or _divi5_mcp cannot be excluded either.',
        'viewers_and_access' => 'Who may see the log or change the plugin settings, the proxy/IP header and "delete data on uninstall": the owner, in wp-admin.',
        'log_viewer_columns' => 'The log viewer columns are chosen per user under Screen Options in wp-admin; the plugin has no site setting for them (5.x).',
        'file_change_scans' => 'File integrity scans are not part of WP Activity Log: they belong to the separate plugin Melapress File Monitor.',
        'notifications_and_integrations' => 'E-mail/SMS notifications, external databases, archiving, mirroring and reports are WP Activity Log Premium and stay in wp-admin.',
    ];

    // ---------------------------------------------------------------------------------------------- reading events

    /**
     * Validates the arguments of get_activity_log.
     *
     * @param array<string, mixed> $args
     * @return array{since: ?int, until: ?int, event_ids: int[], severities: int[], object: ?string, event_type: ?string,
     *     post_id: ?int, limit: int, offset: int}
     * @throws ToolException
     */
    public static function filters(array $args): array
    {
        $out = ['since' => null, 'until' => null, 'event_ids' => [], 'severities' => [], 'object' => null, 'event_type' => null, 'post_id' => null, 'limit' => self::DEFAULT_LIMIT, 'offset' => 0];
        foreach (['since', 'until'] as $key) {
            if (isset($args[$key]) && $args[$key] !== '') {
                $out[$key] = self::time($args[$key], $key, $key === 'until');
            }
        }
        if ($out['since'] !== null && $out['until'] !== null && $out['since'] > $out['until']) {
            throw new ToolException('"since" is later than "until".');
        }
        if (isset($args['event_ids'])) {
            $out['event_ids'] = self::eventIds($args['event_ids'], 'event_ids');
        }
        if (isset($args['severity']) && $args['severity'] !== '' && $args['severity'] !== []) {
            $list = is_array($args['severity']) ? $args['severity'] : [$args['severity']];
            foreach ($list as $name) {
                $name = is_string($name) ? strtolower(trim($name)) : '';
                $name = $name === 'informational' ? 'info' : $name;
                if (!isset(self::SEVERITIES[$name])) {
                    throw new ToolException('"severity" must be one or more of: ' . implode(', ', array_keys(self::SEVERITIES)) . '.');
                }
                $out['severities'][] = self::SEVERITIES[$name];
            }
            $out['severities'] = array_values(array_unique($out['severities']));
        }
        foreach (['object', 'event_type'] as $key) {
            if (isset($args[$key]) && $args[$key] !== '') {
                if (!is_string($args[$key]) || !preg_match('/^[a-z0-9][a-z0-9_\-]{0,49}$/', $args[$key])) {
                    throw new ToolException(sprintf('"%s" must be a lower-case word such as %s (the answer of get_activity_log lists the values in use).', $key, $key === 'object' ? '"post", "user", "plugin"' : '"created", "modified", "failed-login"'));
                }
                $out[$key] = $args[$key];
            }
        }
        if (isset($args['post_id'])) {
            if (!is_int($args['post_id']) || $args['post_id'] < 1) {
                throw new ToolException('"post_id" must be a positive whole number.');
            }
            $out['post_id'] = $args['post_id'];
        }
        if (isset($args['limit'])) {
            if (!is_int($args['limit']) || $args['limit'] < 1 || $args['limit'] > self::MAX_LIMIT) {
                throw new ToolException('"limit" must be a whole number from 1 to ' . self::MAX_LIMIT . '.');
            }
            $out['limit'] = $args['limit'];
        }
        if (isset($args['offset'])) {
            if (!is_int($args['offset']) || $args['offset'] < 0 || $args['offset'] > self::MAX_OFFSET) {
                throw new ToolException('"offset" must be a whole number from 0 to ' . self::MAX_OFFSET . ' (use next_offset from the previous answer).');
            }
            $out['offset'] = $args['offset'];
        }
        return $out;
    }

    /**
     * "2026-03-01", "2026-03-01 14:30", "2026-03-01T14:30:00Z" or a Unix timestamp, read as UTC.
     *
     * @param mixed $value
     * @throws ToolException
     */
    public static function time($value, string $name, bool $endOfDay = false): int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if (is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2}))?(?:\.\d+)?(?:Z|\+00:?00)?)?$/', trim($value), $m)) {
            if (checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                $hasTime = isset($m[4]) && $m[4] !== '';
                $h = $hasTime ? (int) $m[4] : ($endOfDay ? 23 : 0);
                $i = $hasTime ? (int) $m[5] : ($endOfDay ? 59 : 0);
                $s = $hasTime ? (isset($m[6]) && $m[6] !== '' ? (int) $m[6] : 0) : ($endOfDay ? 59 : 0);
                if ($h < 24 && $i < 60 && $s < 60) {
                    return (int) gmmktime($h, $i, $s, (int) $m[2], (int) $m[3], (int) $m[1]);
                }
            }
        }
        throw new ToolException(sprintf('"%s" must be a UTC date or date and time: "2026-03-01", "2026-03-01 14:30" or "2026-03-01T14:30:00Z".', $name));
    }

    /**
     * @param mixed $list
     * @return int[]
     * @throws ToolException
     */
    public static function eventIds($list, string $name): array
    {
        if (!is_array($list) || count($list) > 100) {
            throw new ToolException(sprintf('"%s" must be a list of at most 100 event IDs (numbers such as 1000 or 2002).', $name));
        }
        $out = [];
        foreach ($list as $id) {
            if (is_string($id) && preg_match('/^[0-9]{1,6}$/', $id)) {
                $id = (int) $id;
            }
            if (!is_int($id) || $id < 1 || $id > 999999) {
                throw new ToolException(sprintf('"%s" must hold event IDs (numbers such as 1000 or 2002).', $name));
            }
            $out[] = $id;
        }
        $out = array_values(array_unique($out));
        sort($out);
        return $out;
    }

    /** @param mixed $code */
    public static function severityName($code): string
    {
        $name = array_search((int) $code, self::SEVERITIES, true);
        return $name === false ? 'unknown' : (string) $name;
    }

    /** Whether a stored "username" is one of the plugin's stand-ins for "no person". */
    public static function isPseudoUser(string $name): bool
    {
        foreach (self::PSEUDO_USERS as $pseudo) {
            if (strcasecmp($pseudo, trim($name)) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * The event data handed to the plugin's message builder, with private values replaced: IP addresses, user agents,
     * e-mail addresses, sessions and tokens always; names of people unless $includeLogins.
     *
     * @param mixed $meta
     * @return mixed
     */
    public static function cleanMeta($meta, bool $includeLogins)
    {
        if (is_object($meta)) {
            $meta = get_object_vars($meta);
        }
        if (!is_array($meta)) {
            return is_string($meta) ? PrivateText::scrub($meta) : $meta;
        }
        $out = [];
        foreach ($meta as $key => $value) {
            $name = is_string($key) ? $key : '';
            if ($name !== '' && preg_match('/^ip|(?:^|_|client|remote|user|login)ip(?:_?address(?:es)?|s)?$|agent|e-?mail|session|token|password|passwd|nonce|cookie|secret|api_?key/i', $name)) {
                $out[$key] = self::REMOVED;
                continue;
            }
            if (!$includeLogins && $name !== '' && self::isPersonKey($name)) {
                $out[$key] = is_string($value) && self::isPseudoUser($value) ? $value : self::USER_REMOVED;
                continue;
            }
            $out[$key] = self::cleanMeta($value, $includeLogins);
        }
        return $out;
    }

    /** Whether an event-data key holds the name of a person (roles and user IDs do not). */
    public static function isPersonKey(string $key): bool
    {
        if (preg_match('/role|userid|user_id|capabilit/i', $key)) {
            return false;
        }
        return (bool) preg_match('/user|login|first_?name|last_?name|display_?name|nick_?name|author|owner|customer|recipient/i', $key);
    }

    /**
     * The plugin's HTML message as safe plain text.
     *
     * @param string[] $names login names to remove as well (the acting user) unless $includeLogins
     */
    public static function cleanMessage(string $html, bool $includeLogins, array $names = []): string
    {
        $text = PrivateText::scrub(PrivateText::plain($html, 700));
        if (!$includeLogins) {
            foreach ($names as $name) {
                if (is_string($name) && strlen($name) >= 3 && !self::isPseudoUser($name) && !in_array(strtolower($name), self::GENERIC_LOGINS, true)) {
                    $text = (string) preg_replace('/(?<![A-Za-z0-9_\-.@])' . preg_quote($name, '/') . '(?![A-Za-z0-9_\-@])/iu', self::USER_REMOVED, $text);
                }
            }
        }
        return $text;
    }

    /** "administrator,editor" or a serialized-looking list => ["administrator", "editor"]. */
    public static function roles($stored): array
    {
        if (is_array($stored)) {
            $list = $stored;
        } else {
            $list = preg_split('/[,\s]+/', trim((string) $stored, " \t\n\r[]\"'")) ?: [];
        }
        $out = [];
        foreach ($list as $role) {
            $role = is_string($role) ? trim($role, " \"'") : '';
            if ($role !== '' && preg_match('/^[A-Za-z0-9_\- ]{1,60}$/', $role)) {
                $out[] = $role;
            }
        }
        return array_values(array_unique($out));
    }

    // ------------------------------------------------------------------------------------------------- settings

    /** @return string[] */
    public static function settableKeys(): array
    {
        return array_keys(self::SETTINGS);
    }

    /**
     * @param mixed $changes
     * @return array<string, mixed>
     * @throws ToolException
     */
    public static function validateChanges($changes): array
    {
        if ($changes === null) {
            return [];
        }
        if (is_object($changes)) {
            $changes = get_object_vars($changes);
        }
        if (!is_array($changes)) {
            throw new ToolException('"changes" must be an object {setting: value}. Settable: ' . implode(', ', self::settableKeys()) . '.');
        }
        $out = [];
        foreach ($changes as $key => $value) {
            $key = (string) $key;
            if (!isset(self::SETTINGS[$key])) {
                $lower = strtolower($key);
                if (preg_match('/db_logging|logging_disabled|disable_logging|logging$|incognito|purge|delete|truncate|reset|uninstall/', $lower)) {
                    throw new ToolException('Refused, nothing was changed: ' . self::NOT_SETTABLE['logging_on_off'] . ' ' . self::NOT_SETTABLE['purge_and_delete']);
                }
                if (preg_match('/excluded?_?(users?|roles?|ips?)|ip_?addr/', $lower)) {
                    throw new ToolException('Refused, nothing was changed: ' . self::NOT_SETTABLE['excluded_users_roles_ips']);
                }
                if (preg_match('/viewer|restrict|only_me|proxy/', $lower)) {
                    throw new ToolException('Refused, nothing was changed: ' . self::NOT_SETTABLE['viewers_and_access']);
                }
                if (strpos($lower, 'column') !== false && $lower !== 'user_column') {
                    throw new ToolException('Refused, nothing was changed: ' . self::NOT_SETTABLE['log_viewer_columns']);
                }
                throw new ToolException(sprintf('Unknown setting "%s". Settable: %s; events with events_enable / events_disable; excluded objects with exclude_add / exclude_remove. Nothing was changed.', $key, implode(', ', self::settableKeys())));
            }
            $out[$key] = self::validateValue($key, $value);
        }
        return $out;
    }

    /**
     * @param mixed $value
     * @return mixed
     * @throws ToolException
     */
    public static function validateValue(string $key, $value)
    {
        switch (self::SETTINGS[$key][0]) {
            case 'bool':
                if (is_bool($value)) {
                    return $value;
                }
                if ($value === 'true' || $value === 'false') {
                    return $value === 'true';
                }
                throw new ToolException(sprintf('%s must be true or false.', $key));
            case 'retention':
                return self::retention($value);
            case 'level':
                if ($value !== 'basic' && $value !== 'geek') {
                    throw new ToolException('log_level must be "basic" or "geek" ("custom" is only a reading: it means single events were switched with events_enable / events_disable).');
                }
                return $value;
            case 'timezone':
                if (!is_string($value) || !in_array($value, self::TIMEZONES, true)) {
                    throw new ToolException('timezone must be "wp" or "utc".');
                }
                return $value;
            case 'user_column':
                if (!is_string($value) || !in_array($value, self::USER_COLUMNS, true)) {
                    throw new ToolException('user_column must be one of: ' . implode(', ', self::USER_COLUMNS) . '.');
                }
                return $value;
            default: // text
                if (!is_string($value) || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)) {
                    throw new ToolException(sprintf('%s must be text.', $key));
                }
                $text = trim($value);
                if ($text === '' || strlen($text) > 500) {
                    throw new ToolException(sprintf('%s must be 1 to 500 characters.', $key));
                }
                if (preg_match('/<\s*(script|style|iframe|object|embed|form|input|img|svg)\b|\bon[a-z]+\s*=|javascript:/i', $text)) {
                    throw new ToolException(sprintf('%s may only hold text and the tags a, br, code, em, strong and p; no scripts, images or event attributes.', $key));
                }
                return $text;
        }
    }

    /**
     * "keep_all" or "<n> days|months|years" (at least 3 months), normalized.
     *
     * @param mixed $value
     * @throws ToolException
     */
    public static function retention($value): string
    {
        if ($value === self::KEEP_ALL) {
            return self::KEEP_ALL;
        }
        if (!is_string($value) || !preg_match('/^([1-9][0-9]{0,3}) (day|month|year)s?$/', trim(strtolower($value)), $m)) {
            throw new ToolException('retention must be "keep_all" or a period such as "6 months", "1 years" or "180 days".');
        }
        $period = (int) $m[1] . ' ' . $m[2] . 's';
        if (self::retentionDays($period) < self::MIN_RETENTION_DAYS) {
            throw new ToolException('Refused: a retention period under 3 months (90 days) leaves too little history to trace a problem, and the clean-up deletes older events for good. Use "3 months" or longer.');
        }
        if (self::retentionDays($period) > 3650) {
            throw new ToolException('retention longer than 10 years: use "keep_all" instead.');
        }
        return $period;
    }

    /** Approximate length in days; keep_all (and anything unreadable) counts as unlimited. */
    public static function retentionDays(string $retention): int
    {
        if (!preg_match('/^(\d+) (day|month|year)s?$/', trim(strtolower($retention)), $m)) {
            return PHP_INT_MAX;
        }
        $n = (int) $m[1];
        return $m[2] === 'day' ? $n : ($m[2] === 'month' ? $n * 30 : $n * 365);
    }

    /** The unit of a period ("months"), for the plugin's pruning-unit option. */
    public static function retentionUnit(string $retention): string
    {
        return preg_match('/ (day|month|year)s?$/', $retention, $m) ? $m[1] . 's' : 'months';
    }

    /** Stored options => "keep_all" or "6 months". */
    public static function readRetention(bool $enabled, $date): string
    {
        if (!$enabled) {
            return self::KEEP_ALL;
        }
        $date = is_string($date) ? trim(strtolower($date)) : '';
        if (preg_match('/^(\d+) (day|month|year)s?$/', $date, $m)) {
            return (int) $m[1] . ' ' . $m[2] . 's';
        }
        return '3 months'; // the plugin's own fallback for an unreadable period
    }

    /**
     * basic, geek or custom, like the plugin's "Enable/Disable Events" page decides it.
     *
     * @param int[] $disabled
     * @param int[] $alwaysDisabled
     * @param int[] $defaultDisabled
     * @param int[] $geekEvents
     */
    public static function logLevel(array $disabled, array $alwaysDisabled, array $defaultDisabled, array $geekEvents): string
    {
        $disabled = array_filter(array_map('intval', $disabled));
        if (array_diff($disabled, $alwaysDisabled, $defaultDisabled) === []) {
            return 'geek';
        }
        if (array_diff($disabled, $alwaysDisabled, $defaultDisabled, $geekEvents) === []) {
            return 'basic';
        }
        return 'custom';
    }

    /**
     * Event IDs that may not be disabled: the protected ones in the list.
     *
     * @param int[] $ids
     * @return int[]
     */
    public static function protectedAmong(array $ids): array
    {
        return array_values(array_intersect(array_map('intval', $ids), self::PROTECTED_EVENTS));
    }

    /**
     * The new list of disabled events.
     *
     * @param int[] $current
     * @param int[] $disable
     * @param int[] $enable
     * @return int[]
     */
    public static function editEvents(array $current, array $disable, array $enable): array
    {
        $out = array_values(array_unique(array_diff(array_merge(array_map('intval', $current), $disable), $enable)));
        sort($out);
        return $out;
    }

    /**
     * Validates {post_types: [...], custom_fields: [...]} for exclude_add / exclude_remove.
     *
     * @param mixed $edits
     * @return array<string, string[]>
     * @throws ToolException
     */
    public static function validateListEdits($edits, string $argument, bool $adding): array
    {
        if ($edits === null) {
            return [];
        }
        if (is_object($edits)) {
            $edits = get_object_vars($edits);
        }
        if (!is_array($edits)) {
            throw new ToolException(sprintf('"%s" must be an object {"post_types": [...], "custom_fields": [...]}.', $argument));
        }
        $out = [];
        foreach ($edits as $list => $items) {
            $list = (string) $list;
            if (!in_array($list, self::LISTS, true)) {
                if (preg_match('/user|role|ip/i', $list)) {
                    throw new ToolException('Refused, nothing was changed: ' . self::NOT_SETTABLE['excluded_users_roles_ips']);
                }
                throw new ToolException(sprintf('Unknown list "%s" in %s. Lists: %s.', $list, $argument, implode(', ', self::LISTS)));
            }
            if (!is_array($items) || count($items) > 50) {
                throw new ToolException(sprintf('%s.%s must be a list of at most 50 names.', $argument, $list));
            }
            $clean = [];
            foreach ($items as $item) {
                if (!is_string($item)) {
                    throw new ToolException(sprintf('%s.%s must hold names (text).', $argument, $list));
                }
                $item = trim($item);
                if ($list === 'post_types') {
                    if (!preg_match('/^[a-z0-9_\-]{1,20}$/', $item)) {
                        throw new ToolException(sprintf('%s.post_types: "%s" is not a post type name (lower-case letters, digits, _ and -, at most 20).', $argument, substr($item, 0, 40)));
                    }
                    if ($adding && self::isProtectedPostType($item)) {
                        throw new ToolException('Refused, nothing was changed: "' . $item . '" cannot be excluded. ' . self::NOT_SETTABLE['protected_post_types']);
                    }
                } else {
                    if (!preg_match('/^[A-Za-z0-9_\-:.]{1,255}$/', $item)) {
                        throw new ToolException(sprintf('%s.custom_fields: "%s" is not a custom field name (letters, digits, _ - : . only).', $argument, substr($item, 0, 40)));
                    }
                    if ($adding && self::isProtectedField($item)) {
                        throw new ToolException('Refused, nothing was changed: the custom field "' . $item . '" cannot be excluded. ' . self::NOT_SETTABLE['protected_post_types']);
                    }
                }
                $clean[] = $item;
            }
            $out[$list] = array_values(array_unique($clean));
        }
        return $out;
    }

    public static function isProtectedPostType(string $type): bool
    {
        return in_array($type, self::PROTECTED_POST_TYPES, true) || strpos($type, 'et_') === 0;
    }

    public static function isProtectedField(string $field): bool
    {
        foreach (self::PROTECTED_FIELD_PREFIXES as $prefix) {
            if (stripos($field, $prefix) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param string[] $current
     * @param string[] $add
     * @param string[] $remove
     * @return string[]
     */
    public static function editList(array $current, array $add, array $remove): array
    {
        $out = array_values(array_unique(array_diff(array_merge($current, $add), $remove)));
        sort($out);
        return $out;
    }

    /** A stored comma list or array => sorted list of names. */
    public static function readList($stored): array
    {
        $items = is_array($stored) ? $stored : explode(',', (string) $stored);
        $out = [];
        foreach ($items as $item) {
            $item = is_string($item) ? trim($item) : '';
            if ($item !== '') {
                $out[] = $item;
            }
        }
        $out = array_values(array_unique($out));
        sort($out);
        return $out;
    }

    /**
     * @param array<string, mixed> $current
     * @param array<string, mixed> $wanted
     * @return array<string, array{from: mixed, to: mixed}>
     */
    public static function diff(array $current, array $wanted): array
    {
        $out = [];
        foreach ($wanted as $key => $value) {
            if (!array_key_exists($key, $current) || $current[$key] !== $value) {
                $out[$key] = ['from' => $current[$key] ?? null, 'to' => $value];
            }
        }
        return $out;
    }

    /** @param array{values: array, disabled_events: int[], lists: array} $state */
    public static function hash(array $state): string
    {
        $values = $state['values'] ?? [];
        ksort($values);
        $lists = $state['lists'] ?? [];
        ksort($lists);
        return substr(sha1((string) json_encode([$values, array_values($state['disabled_events'] ?? []), $lists])), 0, 16);
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, array<string, mixed>>
     */
    public static function describe(array $values): array
    {
        $out = [];
        foreach (self::SETTINGS as $key => $def) {
            $out[$key] = ['value' => $values[$key] ?? null, 'what' => $def[1], 'recommended' => $def[2], 'settable' => true];
        }
        return $out;
    }

    // --------------------------------------------------------------------------------------------------- audit

    /**
     * The checks of audit_activity_log.
     *
     * @param array{logging_enabled: bool, table_exists: bool, retention: string, disabled_events: int[], known_events: int[],
     *     excluded_post_types: string[], rows: ?int, size_mb: ?float, newest_event_age_hours: ?float,
     *     cleanup_scheduled: ?bool, file_monitor: bool} $facts
     * @return array<int, array{id: string, status: string, detail: string, fix: string}>
     */
    public static function audit(array $facts): array
    {
        $out = [];
        $add = function (string $id, string $status, string $detail, string $fix = '') use (&$out): void {
            $out[] = ['id' => $id, 'status' => $status, 'detail' => $detail, 'fix' => $fix];
        };
        if (!$facts['table_exists']) {
            $add('logging', $facts['logging_enabled'] ? 'warning' : 'problem', 'The events table does not exist yet: nothing has been logged so far. The plugin creates the table with the first event it logs.' . ($facts['logging_enabled'] ? '' : ' Logging to the database is also switched off.'), 'Change something on the site (save a page) and run the audit again. If the table is still missing: the owner checks ' . self::WP_ADMIN . ' > Settings, and that the database user may create tables.');
        } elseif (!$facts['logging_enabled']) {
            $add('logging', 'problem', 'Logging to the database is switched off: changes are not recorded.', 'The owner switches it on again in ' . self::WP_ADMIN . ' > Settings. These tools cannot change that switch in either direction.');
        } else {
            $age = $facts['newest_event_age_hours'];
            $add('logging', 'ok', 'Logging to the database is on' . ($age === null ? '; the log is still empty.' : sprintf('; the newest event is %s old.', $age < 1 ? 'less than an hour' : (int) round($age) . ' hour(s)')));
        }

        $retention = $facts['retention'];
        $days = self::retentionDays($retention);
        if ($retention === self::KEEP_ALL) {
            $add('retention', 'warning', 'Events are kept forever: the log table grows without limit.', 'set_activity_log_settings {"changes": {"retention": "12 months"}, "confirm_shorter_retention": true} (any period from 3 months), after the user agreed: the clean-up then deletes older events.');
        } elseif ($days < self::MIN_RETENTION_DAYS) {
            $add('retention', 'problem', 'Events are kept for only ' . $retention . ': too short to trace a problem that is found late.', 'set_activity_log_settings {"changes": {"retention": "6 months"}} (longer periods need no confirmation).');
        } else {
            $add('retention', 'ok', 'Events are kept for ' . $retention . '.');
        }
        if ($retention !== self::KEEP_ALL && $facts['cleanup_scheduled'] === false) {
            $add('cleanup_job', 'warning', 'A retention period is set but the plugin\'s daily clean-up job (wsal_cleanup) is not scheduled, so old events are not removed.', 'Check that WP-Cron runs (or a real cron job calls wp-cron.php); deactivating and activating the plugin schedules the job again.');
        }

        $known = $facts['known_events'];
        foreach (self::KEY_EVENTS as $id => $def) {
            $off = array_values(array_intersect($def[1], $facts['disabled_events']));
            $missing = $known === [] ? [] : array_values(array_diff($def[1], $known));
            if ($off !== []) {
                $add($id, 'problem', 'Not logged: ' . $def[0] . ' (disabled events: ' . implode(', ', $off) . ').', 'set_activity_log_settings {"events_enable": [' . implode(', ', $off) . ']}.');
            } elseif ($missing !== [] && count($missing) === count($def[1])) {
                $add($id, 'warning', 'This plugin version does not know the events for ' . $def[0] . ' (' . implode(', ', $missing) . ').', 'Update WP Activity Log.');
            } else {
                $add($id, 'ok', 'Logged: ' . $def[0] . '.');
            }
        }
        $add('file_integrity', 'info', $facts['file_monitor']
            ? 'Changes to files on disk are watched by Melapress File Monitor, which reports into this log.'
            : 'WP Activity Log itself does not watch files on disk (only uploads and the plugin/theme editors). File integrity scans need the separate free plugin Melapress File Monitor.', $facts['file_monitor'] ? '' : 'Optional: install "website-file-changes-monitor" (search_plugins / install_plugin) when file changes must be logged.');

        $hidden = array_values(array_filter($facts['excluded_post_types'], [self::class, 'isProtectedPostType']));
        if ($hidden !== []) {
            $add('excluded_post_types', 'problem', 'Changes to these post types are not logged: ' . implode(', ', $hidden) . '.', 'set_activity_log_settings {"exclude_remove": {"post_types": ["' . implode('", "', $hidden) . '"]}}.');
        } elseif ($facts['excluded_post_types'] !== []) {
            $add('excluded_post_types', 'info', 'Excluded from the log: ' . implode(', ', $facts['excluded_post_types']) . '.');
        }

        if ($facts['rows'] !== null) {
            $size = $facts['size_mb'] === null ? '' : sprintf(', about %s MB with its metadata', number_format((float) $facts['size_mb'], 1, '.', ''));
            $big = $facts['rows'] > 500000 || ($facts['size_mb'] !== null && $facts['size_mb'] > 1000);
            if ($big) {
                $add('log_size', 'warning', sprintf('The log holds %d events%s.', $facts['rows'], $size), $retention === self::KEEP_ALL ? 'Set a retention period (see "retention").' : 'Consider a shorter retention period (never under 3 months) or log level basic.');
            } else {
                $add('log_size', 'ok', sprintf('The log holds %d events%s.', $facts['rows'], $size));
            }
        }
        return $out;
    }
}
