<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wordfence\IssueRules;
use Divi5Mcp\Wordfence\ProtectionRules;
use Divi5Mcp\Wordfence\SettingsRules;
use Divi5Mcp\Wp\Wordfence\Settings;
use Divi5Mcp\Wp\Wordfence\Status;
use Divi5Mcp\Wp\Wordfence\Wordfence;

/**
 * Wordfence Security (group "wordfence"): status, scan issues, scan start, ordinary settings with snapshots, and a
 * dangerous tool that can only make blocking stricter. Every tool works without Wordfence: it then says so.
 */
final class WordfenceTools extends AbstractToolProvider
{
    const GROUP = 'wordfence';

    public static function groups(): array
    {
        return [self::GROUP => true];
    }

    /** @return array<int, array{name: string, slug: string, tested: string, summary: string}> */
    public static function supportedPlugins(): array
    {
        return [[
            'name' => 'Wordfence Security',
            'slug' => 'wordfence',
            'tested' => Wordfence::TESTED,
            'summary' => 'Reports the firewall, brute-force, rate-limiting and scan status with problems and fixes, lists scan issues, starts a scan, changes scan, alert, display and live-traffic settings with snapshots, and can make blocking stricter (never looser) after a two-step confirmation; two-factor login, blocks, allowlists and the licence stay with the owner.',
        ]];
    }

    public static function register(ToolRegistry $registry): void
    {
        $hash = ['type' => 'string', 'description' => 'state_hash from your latest get_wordfence_settings call (required unless dry_run).'];
        $dry = ['type' => 'boolean', 'description' => 'true: report what would change, change nothing.'];

        $registry->register(new Tool(
            'get_wordfence_status',
            'Reads Wordfence Security: version, licence type (never the key), firewall (enabled, learning mode or disabled; basic or extended protection; age of the rules), brute force protection, rate limiting and blocking (limits and counts only), live traffic mode, login security (on/off only), scan schedule and last result, open scan issues by severity, blocked attacks (numbers), whether alerts and Wordfence Central are set up, and "problems" with their fixes. No IP addresses, user names or log rows; alert addresses are masked. Changes nothing.',
            [],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [Status::class, 'read']
        ));

        $registry->register(new Tool(
            'list_wordfence_issues',
            'Lists the issues of the last Wordfence scan: id, type, severity, short description, path relative to the WordPress folder, first and last seen, and the recommended action. No file contents and no user names. Repairing, deleting and ignoring are not offered: the owner does that in wp-admin.',
            [
                'status' => ['type' => 'string', 'enum' => array_keys(IssueRules::STATUSES), 'description' => 'open (default) or ignored.'],
                'severity' => ['type' => 'string', 'enum' => array_keys(IssueRules::SEVERITIES), 'description' => 'Only this severity.'],
                'page' => ['type' => 'integer', 'description' => 'Page, from 1.'],
                'per_page' => ['type' => 'integer', 'description' => 'Issues per page (default ' . IssueRules::PER_PAGE . ', at most ' . IssueRules::MAX_PER_PAGE . ').'],
            ],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [Status::class, 'issues']
        ));

        $registry->register(new Tool(
            'get_wordfence_scan_status',
            'Reads the Wordfence scanner: running or not, the stage statuses, counters, last result with the reason when it failed, issue counts and the next scheduled scan. Changes nothing.',
            [],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [Status::class, 'scanStatus']
        ));

        $registry->register(new Tool(
            'start_wordfence_scan',
            'Starts Wordfence\'s own scan with the configured scan type when none is running, and returns the scan status. The scan runs in the background; follow it with get_wordfence_scan_status. Needs a Wordfence licence installed by the owner; it does not stop a running scan.',
            [],
            [],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [Status::class, 'startScan']
        ));

        $registry->register(new Tool(
            'get_wordfence_settings',
            'Reads the Wordfence settings the MCP can change (scan type and checks, scan schedule, which events send alerts, dashboard and menu display, live traffic) with their value and recommended value; under "protection" the blocking settings that can only be tightened and the names of the ones only the owner changes; state_hash and the snapshots. With "group": what each setting of that group does, its allowed values and the reason for the recommendation. Changes nothing. Call it before set_wordfence_settings.',
            [
                'group' => ['type' => 'string', 'enum' => array_merge(SettingsRules::GROUPS, [Settings::PROTECTION]), 'description' => 'One group in full detail. Leave out for the short form of everything.'],
            ],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [Settings::class, 'read']
        ));

        $registry->register(new Tool(
            'set_wordfence_settings',
            'Changes Wordfence settings from a closed list (scan type and checks, scan schedule, alert events, dashboard display, live traffic; get_wordfence_settings lists them) through the plugin\'s own save routine, snapshots the previous values and reads every value back ("verified"). Refuses everything that blocks or lets people in (firewall mode, brute force, rate limits, blocks, allowlists, two-factor login, alert addresses, the licence key). Call with dry_run: true first.',
            [
                'changes' => ['type' => 'object', 'description' => '{setting: value}: true/false for switches, a word or number for the others (get_wordfence_settings with "group" shows the allowed values). Scan checks need scanType "custom".'],
                'dry_run' => $dry,
                'expected_state_hash' => $hash,
            ],
            ['changes'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [Settings::class, 'set']
        ));

        $registry->register(new Tool(
            'restore_wordfence_settings',
            'Puts the Wordfence settings set_wordfence_settings can change back to a snapshot (index 0 = newest; get_wordfence_settings lists them). The current values become a new snapshot first. It does not undo tighten_wordfence_protection.',
            [
                'index' => ['type' => 'integer', 'description' => 'Snapshot index (0 = newest).'],
                'dry_run' => $dry,
                'expected_state_hash' => $hash,
            ],
            ['index'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [Settings::class, 'restore']
        ));

        $registry->register(new Tool(
            'tighten_wordfence_protection',
            'Makes Wordfence stricter, never looser: firewall mode to enabled, brute force protection on with a lower failure limit (not below 5) or a longer lockout (not above one day), stronger password rules, rate limits (not below 120 page views or 60 not-found pages per minute), blocking PHP in uploads. It can lock real users out and cannot be undone through the MCP: only the owner loosens it in wp-admin. Settable: ' . implode(', ', ProtectionRules::tightenKeys()) . '.',
            [
                'changes' => ['type' => 'object', 'description' => '{setting: value}; get_wordfence_settings {"group": "protection"} shows the current value, the stricter values and the side effect of each.'],
            ],
            ['changes'],
            self::GROUP,
            Tool::RISK_DANGEROUS,
            'manage_options',
            [Settings::class, 'tighten'],
            [Settings::class, 'previewTighten']
        ));
    }

    public static function guideSections(): array
    {
        return [[
            'id' => 'wordfence',
            'title' => 'Wordfence',
            'order' => 9650,
            'text' => 'Wordfence Security: status, scan issues and settings. Start with get_wordfence_status and explain its "problems", the critical ones first; each has a fix that says whether a tool or the owner does it. '
                . 'Scan: list_wordfence_issues shows what the last scan found, with a recommended action per issue; start_wordfence_scan starts a new one (it needs the licence the owner installs) and get_wordfence_scan_status follows it. Updates named in issues can be made with the plugin and theme tools. Repairing, deleting or ignoring an issue is never done through the MCP: file changes on a live site are for the owner in wp-admin > Wordfence > Scan. '
                . 'Settings: get_wordfence_settings gives every value next to the recommended one; add "group" (scan, schedule, alerts, display, live_traffic, general, protection) for what the settings of that group do and why. Then set_wordfence_settings with dry_run: true, show the warnings, then apply with expected_state_hash; restore_wordfence_settings {"index": 0} undoes it. It covers the scan type and checks (checks only count with scanType "custom"; "standard" is the recommendation), the scan schedule, which events send alert e-mails, dashboard display and live traffic. '
                . 'Blocking: tighten_wordfence_protection can only make Wordfence stricter (firewall enabled, brute force limits, rate limits). It is a dangerous tool: show the preview with its side effects, wait for the user, and say clearly that only the owner can loosen it again. Never try to loosen or switch off protection. '
                . 'Leave to the owner, always: two-factor login, passkeys, the login CAPTCHA and XML-RPC login (wp-admin > Login Security); blocking or allowlisting IP addresses, countries, patterns and services; how Wordfence detects visitor addresses; the alert e-mail addresses; the licence key; Wordfence Central; optimizing the firewall (it edits .htaccess or .user.ini). '
                . 'Wordfence switches WordPress application passwords off by default, which cuts this MCP connection: never activate Wordfence with activate_plugin; the owner activates it and unticks "Disable WordPress application passwords" first. '
                . 'The answers hold numbers only: no IP addresses, no user names, no traffic log. For those, send the owner to wp-admin > Wordfence. When Wordfence hides the WordPress version or user names, leave the matching apply_hardening switches off.',
        ]];
    }
}
