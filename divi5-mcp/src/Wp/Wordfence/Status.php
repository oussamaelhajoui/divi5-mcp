<?php
namespace Divi5Mcp\Wp\Wordfence;

use Divi5Mcp\Mcp\StrictFlag;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Wordfence\IssueRules;
use Divi5Mcp\Wordfence\Redactor;
use Divi5Mcp\Wordfence\StatusRules;

/**
 * get_wordfence_status, list_wordfence_issues, start_wordfence_scan and get_wordfence_scan_status.
 * Reads go through Wordfence's own classes where they exist and never trigger a request to the Wordfence servers.
 * Answers hold numbers and settings only: no licence key, no IP addresses, no user names, no e-mail addresses (alert
 * recipients are masked), no rows of the traffic or login logs.
 */
final class Status
{
    private static function int(string $key): int
    {
        $value = Wordfence::get($key);
        return is_numeric($value) ? (int) $value : 0;
    }

    /** @return array<string, mixed> */
    private static function licence(): array
    {
        $type = 'free';
        $status = 'free';
        $conflict = false;
        try {
            if (class_exists('wfLicense')) {
                $licence = \wfLicense::current();
                $type = (string) $licence->getType();
                $status = (string) $licence->getKeyType();
                $conflict = (bool) $licence->hasConflict();
            }
        } catch (\Throwable $e) {
            $type = Wordfence::premium() ? 'premium' : 'free';
        }
        return [
            'type' => $type,
            'status' => $status,
            'key_installed' => Wordfence::keyInstalled(),
            'in_use_on_another_site' => $conflict,
            'note' => 'The licence key is never shown or set through the MCP.',
        ];
    }

    /** @return array<string, mixed> */
    private static function firewall(): array
    {
        $mode = Wordfence::firewallMode();
        $learningUntil = null;
        if ($mode === 'learning-mode' && Wordfence::firewallConfig('learningModeGracePeriodEnabled')) {
            $learningUntil = Wordfence::when((int) Wordfence::firewallConfig('learningModeGracePeriod'));
        }
        $updated = (int) Wordfence::firewallConfig('rulesLastUpdated', 'transient');
        $disabledRules = Wordfence::firewallConfig('disabledRules');
        $allowlisted = Wordfence::firewallConfig('whitelistedURLParams', 'livewaf');
        $premium = Wordfence::premium();
        return [
            'status' => $mode === null ? 'unknown' : $mode,
            'config_readable' => $mode !== null,
            'learning_mode_ends' => $learningUntil,
            'protection' => defined('WFWAF_AUTO_PREPEND') && constant('WFWAF_AUTO_PREPEND') ? 'extended' : 'basic',
            'rules' => $premium ? 'premium (real time)' : 'community (30 days after premium)',
            'rules_last_updated' => Wordfence::when($updated),
            'rules_age_days' => $updated > 0 ? (int) floor(max(0, time() - $updated) / 86400) : null,
            'rules_switched_off' => is_array($disabledRules) ? count($disabledRules) : 0,
            'allowlisted_urls_and_parameters' => is_array($allowlisted) ? count($allowlisted) : 0,
            'real_time_ip_blocklist' => $premium ? (Wordfence::firewallConfig('disableWAFBlacklistBlocking') ? 'off' : 'on') : 'premium only',
        ];
    }

    /** @return array<string, mixed> */
    private static function bruteForce(): array
    {
        return [
            'enabled' => Wordfence::flag('loginSecurityEnabled'),
            'lock_out_after_failed_logins' => self::int('loginSec_maxFailures'),
            'lock_out_after_lost_password_requests' => self::int('loginSec_maxForgotPasswd'),
            'count_failures_over_minutes' => self::int('loginSec_countFailMins'),
            'lockout_minutes' => self::int('loginSec_lockoutMins'),
            'lock_out_unknown_user_names_at_once' => Wordfence::flag('loginSec_lockInvalidUsers'),
            'user_names_blocked_at_once' => Redactor::count(Wordfence::get('loginSec_userBlacklist')),
            'strong_passwords' => Wordfence::flag('loginSec_strongPasswds_enabled') ? (string) Wordfence::get('loginSec_strongPasswds') : 'off',
            'breached_passwords_refused' => Wordfence::flag('loginSec_breachPasswds_enabled') ? (string) Wordfence::get('loginSec_breachPasswds') : 'off',
            'login_errors_masked' => Wordfence::flag('loginSec_maskLoginErrors'),
            'admin_user_name_registration_blocked' => Wordfence::flag('loginSec_blockAdminReg'),
            'user_names_hidden_from_scans' => Wordfence::flag('loginSec_disableAuthorScan'),
            'application_passwords_disabled' => Wordfence::flag('loginSec_disableApplicationPasswords'),
            'wordfence_network' => Wordfence::flag('other_WFNet'),
        ];
    }

    /** @return array<string, int>|null active blocks by kind (numbers only), null when the table cannot be read */
    private static function activeBlocks(): ?array
    {
        global $wpdb;
        try {
            if (!class_exists('wfBlock')) {
                return null;
            }
            $table = (string) \wfBlock::blocksTable();
            if (preg_match('/^[A-Za-z0-9_]+$/', $table) !== 1) {
                return null;
            }
            $suppress = $wpdb->suppress_errors();
            $rows = $wpdb->get_results("SELECT `type`, COUNT(*) AS c FROM `{$table}` WHERE `expiration` = 0 OR `expiration` > UNIX_TIMESTAMP() GROUP BY `type`", ARRAY_A);
            $wpdb->suppress_errors($suppress);
            if (!is_array($rows)) {
                return null;
            }
            $byType = [];
            foreach ($rows as $row) {
                $byType[(int) $row['type']] = (int) $row['c'];
            }
            return StatusRules::blockCounts($byType);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** @return array<string, mixed> */
    private static function rateLimiting(): array
    {
        $services = [];
        $stored = json_decode((string) Wordfence::get('whitelistedServices'), true);
        foreach (is_array($stored) ? $stored : [] as $name => $on) {
            if ($on) {
                $services[] = Redactor::text((string) $name, '', 40);
            }
        }
        return [
            'enabled' => Wordfence::flag('firewallEnabled'),
            'limits' => [
                'anyone' => StatusRules::rateLimit(Wordfence::get('maxGlobalRequests'), Wordfence::get('maxGlobalRequests_action')),
                'crawler_page_views' => StatusRules::rateLimit(Wordfence::get('maxRequestsCrawlers'), Wordfence::get('maxRequestsCrawlers_action')),
                'crawler_not_found' => StatusRules::rateLimit(Wordfence::get('max404Crawlers'), Wordfence::get('max404Crawlers_action')),
                'human_page_views' => StatusRules::rateLimit(Wordfence::get('maxRequestsHumans'), Wordfence::get('maxRequestsHumans_action')),
                'human_not_found' => StatusRules::rateLimit(Wordfence::get('max404Humans'), Wordfence::get('max404Humans_action')),
            ],
            'limits_note' => 'per_minute null = no limit.',
            'block_seconds' => self::int('blockedTime'),
            'google_crawlers' => (string) Wordfence::get('neverBlockBG'),
            'vulnerability_scanners_blocked_at_once' => Wordfence::flag('autoBlockScanners'),
            'urls_that_block_at_once' => Redactor::count(Wordfence::get('bannedURLs')),
            'allowlisted_ip_addresses' => Redactor::count(Wordfence::get('whitelisted')),
            'allowlisted_services' => $services,
            'visitor_address_detection' => (string) Wordfence::get('howGetIPs') === '' ? 'default' : (string) Wordfence::get('howGetIPs'),
            'trusted_proxies' => Redactor::count(Wordfence::get('howGetIPs_trusted_proxies')),
            'active_blocks' => self::activeBlocks(),
        ];
    }

    /** @return array<string, mixed> on/off only; the owner configures these in wp-admin > Login Security */
    private static function loginSecurity(): array
    {
        $out = ['two_factor_enabled' => null, 'passkeys_enabled' => null, 'captcha_enabled' => null, 'xmlrpc_login_needs_two_factor' => null, 'xmlrpc_login_allowed' => null];
        try {
            if (class_exists('WordfenceLS\\Controller_Settings')) {
                $settings = \WordfenceLS\Controller_Settings::shared();
                $out['two_factor_enabled'] = (bool) $settings->is_2fa_enabled();
                if (method_exists($settings, 'are_passkeys_enabled')) {
                    $out['passkeys_enabled'] = (bool) $settings->are_passkeys_enabled();
                }
                $out['captcha_enabled'] = (bool) $settings->get_bool('enable-auth-captcha');
                $out['xmlrpc_login_needs_two_factor'] = (bool) $settings->get_bool('xmlrpc-enabled');
                $out['xmlrpc_login_allowed'] = (bool) $settings->get_bool('allow-xml-rpc');
            }
        } catch (\Throwable $e) {
            // keep what was read
        }
        return $out + ['note' => 'Read-only. Two-factor login, passkeys, the CAPTCHA and XML-RPC login are set by the owner in wp-admin > Login Security.'];
    }

    /** @return array<string, array<string, int>>|null blocked requests from the plugin's own summary (numbers only) */
    private static function blockedAttacks(): ?array
    {
        try {
            if (!class_exists('wfActivityReport')) {
                return null;
            }
            $report = new \wfActivityReport();
            $out = [];
            foreach (['firewall_and_rules' => 'complex', 'brute_force' => 'bruteforce', 'blocklist_and_manual' => 'blacklist'] as $name => $group) {
                $out[$name] = [
                    'last_24_hours' => (int) $report->getBlockedCount(1, $group),
                    'last_7_days' => (int) $report->getBlockedCount(7, $group),
                    'last_30_days' => (int) $report->getBlockedCount(30, $group),
                ];
            }
            return $out;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** @return array{open: int, ignored: int, by_severity: array<string, int>}|null */
    private static function issueCounts(): ?array
    {
        global $wpdb;
        try {
            $table = self::issuesTable();
            if ($table === null) {
                return null;
            }
            $suppress = $wpdb->suppress_errors();
            $rows = $wpdb->get_results("SELECT `status`, `severity`, COUNT(*) AS c FROM `{$table}` GROUP BY `status`, `severity`", ARRAY_A);
            $wpdb->suppress_errors($suppress);
            if (!is_array($rows)) {
                return null;
            }
            $open = [];
            $ignored = 0;
            foreach ($rows as $row) {
                if ($row['status'] === 'new') {
                    $open[(int) $row['severity']] = ($open[(int) $row['severity']] ?? 0) + (int) $row['c'];
                } else {
                    $ignored += (int) $row['c'];
                }
            }
            return ['open' => array_sum($open), 'ignored' => $ignored, 'by_severity' => IssueRules::countsBySeverity($open)];
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function issuesTable(): ?string
    {
        if (!class_exists('wfIssues')) {
            return null;
        }
        $table = (string) \wfIssues::shared()->getIssuesTable();
        return preg_match('/^[A-Za-z0-9_]+$/', $table) === 1 ? $table : null;
    }

    /** @return array<string, mixed> state of the scanner, shared by the status and scan tools */
    private static function scan(bool $detail): array
    {
        $running = false;
        $failure = null;
        $stages = null;
        $summary = [];
        $next = null;
        $type = (string) Wordfence::get('scanType');
        try {
            $scanner = \wfScanner::shared();
            $running = (bool) $scanner->isRunning();
            $type = (string) $scanner->scanType();
            $nextTime = $scanner->nextScheduledScanTime();
            $next = Wordfence::when($nextTime ? (int) $nextTime : 0);
            $failed = \wfIssues::hasScanFailed();
            $failure = is_string($failed) ? $failed : null;
            if ($detail) {
                $stages = $scanner->stageStatus();
                foreach ((array) $scanner->getAllSummaryItems() as $name => $value) {
                    if (is_numeric($value) && is_string($name) && $name !== 'lastUpdate') {
                        $summary[$name] = $value + 0;
                    }
                }
            }
        } catch (\Throwable $e) {
            // keep what was read
        }
        $counts = self::issueCounts();
        $lastCompleted = Wordfence::get('lastScanCompleted');
        $result = StatusRules::lastResult($lastCompleted, $running, $counts === null ? 0 : $counts['open'], $failure !== null);
        $lastTime = (int) floor((float) Wordfence::get('scanTime'));
        $out = [
            'type' => $type,
            'scheduled_scans' => Wordfence::flag('scheduledScansEnabled'),
            'schedule' => Wordfence::premium() && Wordfence::get('schedMode') === 'manual' ? 'manual (' . (string) Wordfence::get('manualScanType') . ')' : 'automatic (Wordfence picks the times)',
            'next_scheduled_scan' => $next,
            'running' => $running,
            'last_result' => $result,
            'last_scan_finished' => Wordfence::when($lastTime),
            'last_scan_age_days' => $lastTime > 0 ? (int) floor(max(0, time() - $lastTime) / 86400) : null,
        ];
        if ($result === 'failed') {
            $out['failure'] = StatusRules::scanFailure($failure);
            if (is_string($lastCompleted) && $lastCompleted !== '' && $lastCompleted !== 'ok') {
                $out['failure_message'] = Redactor::text($lastCompleted, Wordfence::root());
            }
        }
        if ($detail) {
            $out['running_since'] = $running ? Wordfence::when(self::int('wf_scanRunning')) : null;
            $out['last_activity'] = Wordfence::when(self::int('wf_scanLastStatusTime'));
            $out['start_requested'] = Wordfence::when(self::int('scanStartAttempt'));
            $out['stages'] = is_array($stages) && $stages !== [] ? $stages : new \stdClass();
            $out['counters'] = $summary === [] ? new \stdClass() : $summary;
        }
        return $out + ['issues' => $counts];
    }

    public static function read(array $args): array
    {
        if (Wordfence::version() === null) {
            return ['active' => false, 'note' => Wordfence::missingText()];
        }
        StrictFlag::onlyArgs($args, []);
        $licence = self::licence();
        $firewall = self::firewall();
        $brute = self::bruteForce();
        $scan = self::scan(false);
        $recipients = Redactor::emails(Wordfence::get('alertEmails'));
        $liveAll = false;
        try {
            $liveAll = (bool) \wfConfig::liveTrafficEnabled();
        } catch (\Throwable $e) {
            $liveAll = Wordfence::flag('liveTrafficEnabled');
        }
        $central = false;
        try {
            $central = class_exists('wfCentral') && \wfCentral::isConnected();
        } catch (\Throwable $e) {
            $central = false;
        }
        $issues = $scan['issues'];
        $problems = StatusRules::problems([
            'licence_key_installed' => $licence['key_installed'],
            'licence_status' => $licence['status'],
            'licence_conflict' => $licence['in_use_on_another_site'],
            'firewall_readable' => $firewall['config_readable'],
            'firewall_status' => $firewall['status'],
            'learning_until' => $firewall['learning_mode_ends'],
            'protection' => $firewall['protection'],
            'rules_age_days' => $firewall['rules_age_days'],
            'brute_force_enabled' => $brute['enabled'],
            'application_passwords_disabled' => $brute['application_passwords_disabled'],
            'scheduled_scans' => $scan['scheduled_scans'],
            'last_result' => $scan['last_result'],
            'scan_failure' => $scan['failure'] ?? null,
            'last_scan_age_days' => $scan['last_scan_age_days'],
            'issues_critical' => $issues['by_severity']['critical'] ?? 0,
            'issues_high' => $issues['by_severity']['high'] ?? 0,
            'alert_recipients' => count($recipients),
            'live_traffic_all' => $liveAll,
        ]);
        return [
            'active' => true,
            'version' => Wordfence::version(),
            'tested_with' => Wordfence::TESTED,
            'licence' => $licence,
            'firewall' => $firewall,
            'brute_force_protection' => $brute,
            'rate_limiting_and_blocking' => self::rateLimiting(),
            'live_traffic' => ['mode' => $liveAll ? 'all traffic' : 'security only'],
            'login_security' => self::loginSecurity(),
            'scan' => $scan,
            'blocked_attacks' => self::blockedAttacks(),
            'alerts' => ['recipients_configured' => $recipients !== [], 'recipients' => $recipients, 'note' => 'Addresses are masked; the owner sets them in wp-admin > Wordfence > All Options.'],
            'wordfence_central_connected' => $central,
            'same_as_apply_hardening' => [
                'enforced_by_wordfence' => array_keys(Wordfence::enforcedHardening()),
                'note' => 'Wordfence already does what these apply_hardening switches do (loginSec_disableAuthorScan: hide_rest_users, block_author_enumeration, hide_user_sitemap; other_hideWPVersion: hide_version). Leave those hardening switches off: one of the two is enough.',
            ],
            'problems' => $problems,
            'next_step' => $problems === []
                ? 'No problems found. get_wordfence_settings shows every setting with a recommendation.'
                : 'Explain the problems and their fixes to the user, the critical ones first. Fixes that name the owner are not done through the MCP.',
        ];
    }

    public static function scanStatus(array $args): array
    {
        if (Wordfence::version() === null) {
            return ['active' => false, 'note' => Wordfence::missingText()];
        }
        StrictFlag::onlyArgs($args, []);
        return ['active' => true] + self::scan(true) + [
            'next_step' => 'While running is true, ask again after a minute. When it is done, list_wordfence_issues shows what was found.',
        ];
    }

    public static function startScan(array $args): array
    {
        Wordfence::requireActive();
        StrictFlag::onlyArgs($args, []);
        if (!Wordfence::keyInstalled()) {
            throw new ToolException('Wordfence is not set up yet: no licence is installed, and a scan needs the Wordfence servers. The owner opens wp-admin > Wordfence and finishes the setup (the free licence needs an e-mail address); the MCP never enters a licence key. Nothing was started.');
        }
        if (!class_exists('wfScanEngine') || !class_exists('wfScanner')) {
            throw new ToolException('This Wordfence version has no scan engine this tool knows. Start the scan in wp-admin > Wordfence > Scan.');
        }
        if (\wfScanner::shared()->isRunning()) {
            return ['started' => false, 'already_running' => true, 'note' => 'A scan is already running; nothing was started. Stopping a scan is done in wp-admin > Wordfence > Scan.', 'status' => self::scan(true)];
        }
        try {
            $error = \wfScanEngine::startScan();
        } catch (\Throwable $e) {
            throw new ToolException('Wordfence could not start the scan (' . get_class($e) . '). Try it in wp-admin > Wordfence > Scan, where the plugin shows the reason.');
        }
        if (is_string($error) && $error !== '') {
            throw new ToolException('Wordfence did not start the scan: ' . Redactor::text($error, Wordfence::root()));
        }
        return [
            'started' => true,
            'already_running' => false,
            'note' => 'The scan was requested. Wordfence runs it in the background, in its own requests; a full scan takes from a few minutes to more than an hour. get_wordfence_scan_status shows the progress, and reports within about 15 seconds when the scan could not start.',
            'status' => self::scan(true),
        ];
    }

    public static function issues(array $args): array
    {
        global $wpdb;
        if (Wordfence::version() === null) {
            return ['active' => false, 'note' => Wordfence::missingText()];
        }
        $query = IssueRules::query($args);
        $table = self::issuesTable();
        if ($table === null) {
            throw new ToolException('The Wordfence issues table cannot be read. Open wp-admin > Wordfence > Scan.');
        }
        $where = '`status` IN (' . implode(',', array_fill(0, count($query['statuses']), '%s')) . ')';
        $params = $query['statuses'];
        if ($query['severity'] !== null) {
            $where .= ' AND `severity` BETWEEN %d AND %d';
            $params[] = $query['severity'][0];
            $params[] = $query['severity'][1];
        }
        $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM `{$table}` WHERE {$where}", $params));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT `id`, `time`, `lastUpdated`, `status`, `type`, `severity`, `shortMsg`, `data` FROM `{$table}` WHERE {$where} ORDER BY `severity` DESC, `time` DESC, `id` DESC LIMIT %d, %d",
            array_merge($params, [$query['offset'], $query['per_page']])
        ), ARRAY_A);
        $root = Wordfence::root();
        $date = static function (int $timestamp): ?string {
            return Wordfence::when($timestamp);
        };
        $issues = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $data = is_string($row['data'] ?? null) ? @unserialize($row['data'], ['allowed_classes' => false]) : null;
            $row['data'] = is_array($data) ? $data : [];
            $issues[] = IssueRules::shape($row, $root, $date);
        }
        return [
            'active' => true,
            'status' => $query['status'],
            'severity' => $query['severity_name'],
            'total' => $total,
            'page' => $query['page'],
            'per_page' => $query['per_page'],
            'pages' => (int) ceil($total / $query['per_page']),
            'issues' => $issues,
            'last_scan_finished' => Wordfence::when((int) floor((float) Wordfence::get('scanTime'))),
            'not_supported' => 'Repairing or deleting a file and ignoring an issue are not done through the MCP: changing files on a live site needs the owner, in wp-admin > Wordfence > Scan. File contents are never returned.',
            'next_step' => $total === 0
                ? 'No issues with this filter. If no scan has finished yet (get_wordfence_status), start_wordfence_scan.'
                : 'Explain each issue and its recommended_action, the most severe first. Updates can be made with the plugin and theme tools; file issues are for the owner.',
        ];
    }
}
