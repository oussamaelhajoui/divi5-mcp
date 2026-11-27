<?php
namespace Divi5Mcp\Wordfence;

/**
 * Pure rules for get_wordfence_status and get_wordfence_scan_status: the list of problems with their fixes, and the
 * plain-language meaning of the plugin's scan states. No WordPress functions.
 */
final class StatusRules
{
    const RULES_MAX_AGE_DAYS = 35;
    const SCAN_MAX_AGE_DAYS = 8;

    /** wfIssues::SCAN_FAILED_* => what it means. */
    const SCAN_FAILURES = [
        'general' => 'The scan stopped with an error.',
        'timeout' => 'The scan stopped answering (no progress for more than 5 minutes): the server ended the process.',
        'duration' => 'The scan reached its time limit.',
        'versionchange' => 'Wordfence was updated while the scan ran.',
        'forkfailed' => 'The scan could not continue in a new request.',
        'callbackfailed' => 'The site could not call itself to start the scan (loopback requests are blocked).',
        'starttimeout' => 'The scan was requested but did not start within 15 seconds (loopback requests are blocked, or the Wordfence servers cannot reach the site).',
        'sslunavailable' => 'The server cannot make secure connections to the Wordfence servers.',
        'apifailed' => 'The Wordfence servers could not be reached.',
        'apiinvalid' => 'The Wordfence servers gave an answer that could not be read.',
        'apierror' => 'The Wordfence servers refused the request (often a licence problem).',
    ];

    /** wfBlock::TYPE_* => name in the answers. */
    const BLOCK_TYPES = [
        1 => 'manual_ip',
        2 => 'wordfence_network',
        3 => 'country',
        4 => 'pattern',
        5 => 'rate_limit_block',
        6 => 'rate_limit_throttle',
        7 => 'login_lockout',
        8 => 'automatic_temporary',
        9 => 'automatic_permanent',
    ];

    /** @param mixed $reason */
    public static function scanFailure($reason): ?string
    {
        if (!is_string($reason) || $reason === '') {
            return null;
        }
        return self::SCAN_FAILURES[$reason] ?? 'The scan failed (' . Redactor::text($reason, '', 40) . ').';
    }

    /**
     * never | running | ok | issues_found | failed
     *
     * @param mixed $lastCompleted the plugin's lastScanCompleted value ("ok" or an error text)
     */
    public static function lastResult($lastCompleted, bool $running, int $openIssues, bool $failed): string
    {
        if ($running) {
            return 'running';
        }
        if ($failed) {
            return 'failed';
        }
        if (!is_string($lastCompleted) || $lastCompleted === '') {
            return 'never';
        }
        if ($lastCompleted !== 'ok') {
            return 'failed';
        }
        return $openIssues > 0 ? 'issues_found' : 'ok';
    }

    /**
     * One rate limit as stored by Wordfence.
     *
     * @param mixed $limit "DISABLED" or a number per minute
     * @param mixed $action throttle | block
     * @return array{per_minute: ?int, action: ?string}
     */
    public static function rateLimit($limit, $action): array
    {
        $unlimited = !is_numeric($limit);
        return [
            'per_minute' => $unlimited ? null : (int) $limit,
            'action' => $unlimited ? null : (in_array($action, ['throttle', 'block'], true) ? $action : 'throttle'),
        ];
    }

    /**
     * @param array<int|string, int> $byType wfBlock type => count
     * @return array<string, int>
     */
    public static function blockCounts(array $byType): array
    {
        $out = array_fill_keys(array_values(self::BLOCK_TYPES), 0);
        foreach ($byType as $type => $count) {
            $name = self::BLOCK_TYPES[(int) $type] ?? 'other';
            $out[$name] = ($out[$name] ?? 0) + (int) $count;
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $f facts gathered by Wp\Wordfence\Status
     * @return array<int, array{id: string, severity: string, problem: string, fix: string}>
     */
    public static function problems(array $f): array
    {
        $out = [];
        $add = static function (string $id, string $severity, string $problem, string $fix) use (&$out): void {
            $out[] = ['id' => $id, 'severity' => $severity, 'problem' => $problem, 'fix' => $fix];
        };
        if (empty($f['licence_key_installed'])) {
            $add('no_licence', 'critical', 'Wordfence is not set up yet: no licence is installed, so scans cannot run and the firewall rules are not updated.', 'The owner opens wp-admin > Wordfence and finishes the setup ("Get your Wordfence license"; the free licence needs an e-mail address). The MCP never enters a licence key.');
        } elseif (($f['licence_status'] ?? '') === 'paid-expired') {
            $add('licence_expired', 'warning', 'The Wordfence Premium licence has expired; Premium features are off.', 'The owner renews it at wordfence.com or installs a free licence in wp-admin > Wordfence.');
        } elseif (($f['licence_status'] ?? '') === 'paid-deleted') {
            $add('licence_deleted', 'warning', 'The Wordfence licence was removed from the Wordfence account; Premium features are off.', 'The owner installs a valid licence in wp-admin > Wordfence.');
        }
        if (!empty($f['licence_conflict'])) {
            $add('licence_conflict', 'warning', 'The Wordfence licence is in use on another site.', 'The owner gives each site its own licence at wordfence.com.');
        }
        if (empty($f['firewall_readable'])) {
            $add('firewall_config', 'critical', 'Wordfence cannot read its firewall configuration, so the firewall is not working.', 'The owner opens wp-admin > Wordfence > Firewall and follows the notice there (usually the permissions of wp-content/wflogs).');
        } elseif (($f['firewall_status'] ?? '') === 'disabled') {
            $add('firewall_disabled', 'critical', 'The Wordfence firewall is switched off.', 'tighten_wordfence_protection {"changes": {"wafStatus": "enabled"}} switches it on (dangerous tool: show the preview first), or the owner does it in wp-admin > Wordfence > Firewall.');
        } elseif (($f['firewall_status'] ?? '') === 'learning-mode') {
            $until = is_string($f['learning_until'] ?? null) ? ' It switches to enabled by itself on ' . $f['learning_until'] . '.' : ' No end date is set, so it stays that way.';
            $add('firewall_learning', is_string($f['learning_until'] ?? null) ? 'info' : 'warning', 'The firewall is in learning mode: it records what the site does and blocks nothing.' . $until, 'Normal in the first week after installing. After that: tighten_wordfence_protection {"changes": {"wafStatus": "enabled"}} (dangerous tool), or the owner in wp-admin > Wordfence > Firewall.');
        }
        if (!empty($f['firewall_readable']) && ($f['protection'] ?? '') === 'basic') {
            $add('basic_protection', 'info', 'The firewall runs with basic protection: it starts with WordPress, so it cannot stop attacks on files that are called directly.', 'The owner clicks "Optimize the Wordfence Firewall" in wp-admin > Wordfence > Firewall. It changes .htaccess or .user.ini, so it is not done through the MCP.');
        }
        if (isset($f['rules_age_days']) && is_int($f['rules_age_days']) && $f['rules_age_days'] > self::RULES_MAX_AGE_DAYS) {
            $add('rules_old', 'warning', sprintf('The firewall rules were last updated %d days ago.', $f['rules_age_days']), 'Rules update by themselves (free licence: every 30 days). If they do not, the server cannot reach the Wordfence servers or the licence is missing; the owner checks wp-admin > Wordfence > Tools > Diagnostics.');
        }
        if (empty($f['brute_force_enabled'])) {
            $add('brute_force_off', 'warning', 'Brute force protection is off: password guessing is not stopped.', 'tighten_wordfence_protection {"changes": {"loginSecurityEnabled": true}} (dangerous tool), or the owner in wp-admin > Wordfence > All Options.');
        }
        if (!empty($f['application_passwords_disabled'])) {
            $add('application_passwords_off', 'warning', 'Wordfence switches WordPress application passwords off (its default). Tools that log in with an application password, this MCP included, cannot connect.', 'Only the owner decides this: wp-admin > Wordfence > All Options > Brute Force Protection > "Disable WordPress application passwords".');
        }
        if (empty($f['scheduled_scans'])) {
            $add('scheduled_scans_off', 'warning', 'Scheduled scans are off: nothing is checked until somebody starts a scan.', 'set_wordfence_settings {"changes": {"scheduledScansEnabled": true}}.');
        }
        $result = (string) ($f['last_result'] ?? 'never');
        if ($result === 'failed') {
            $add('scan_failed', 'warning', 'The last scan failed.' . (is_string($f['scan_failure'] ?? null) ? ' ' . $f['scan_failure'] : ''), 'get_wordfence_scan_status shows the details; start_wordfence_scan tries again.');
        } elseif ($result === 'never' && !empty($f['licence_key_installed'])) {
            $add('never_scanned', 'warning', 'No scan has finished yet.', 'start_wordfence_scan, then get_wordfence_scan_status.');
        } elseif (isset($f['last_scan_age_days']) && is_int($f['last_scan_age_days']) && $f['last_scan_age_days'] > self::SCAN_MAX_AGE_DAYS && $result !== 'running') {
            $add('scan_old', 'warning', sprintf('The last scan finished %d days ago.', $f['last_scan_age_days']), 'start_wordfence_scan; if scheduled scans are on and still do not run, WordPress cron is not working on this site.');
        }
        $critical = (int) ($f['issues_critical'] ?? 0);
        $high = (int) ($f['issues_high'] ?? 0);
        if ($critical + $high > 0) {
            $add('open_issues', $critical > 0 ? 'critical' : 'warning', sprintf('The last scan left %d critical and %d high issues open.', $critical, $high), 'list_wordfence_issues shows them with the recommended action. Repairing or deleting files is done by the owner in wp-admin > Wordfence > Scan.');
        }
        if ((int) ($f['alert_recipients'] ?? 0) === 0) {
            $add('no_alert_recipients', 'warning', 'No e-mail address is set for alerts, so nobody hears about attacks or scan results.', 'The owner enters it in wp-admin > Wordfence > All Options > "Where to email alerts".');
        }
        if (!empty($f['live_traffic_all'])) {
            $add('live_traffic_all', 'info', 'Live traffic records every visit, with visitor addresses.', 'set_wordfence_settings {"changes": {"liveTrafficEnabled": false}} records security events only, which Wordfence recommends.');
        }
        return $out;
    }
}
