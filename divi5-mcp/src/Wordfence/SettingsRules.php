<?php
namespace Divi5Mcp\Wordfence;

use Divi5Mcp\Mcp\ToolException;

/**
 * Pure rules for the Wordfence options set_wordfence_settings may change (Wordfence 9.1.x, stored in its wfConfig
 * table): scan type and checks, scan scheduling, which events send alerts, dashboard and menu display, live traffic.
 * None of them can lock anyone out. Everything that blocks or lets people in is in ProtectionRules. No WordPress
 * functions.
 */
final class SettingsRules
{
    const BOOL = 'bool';
    const CHOICE = 'choice';
    const INT = 'int';

    /** May be switched on through the MCP, never off (switching it off hides problems or stops protection). */
    const ON_ONLY = 'on_only';
    /** Only has an effect, and can only be changed, with a Wordfence Premium licence. */
    const PREMIUM = 'premium';
    /** A scan check: only used when scanType is "custom"; the other scan types use fixed sets. */
    const CUSTOM_SCAN = 'custom_scan';

    const ALL_OPTIONS = 'wp-admin > Wordfence > All Options';

    /**
     * key => [group, type, spec (choices, or [min, max]), what, recommended (null = no advice), reason, flags]
     */
    const SETTINGS = [
        // scan
        'scanType' => ['scan', self::CHOICE, ['limited', 'standard', 'highsensitivity', 'custom'], 'Which checks a scan runs: limited (light, finds less), standard, highsensitivity (also images and files outside WordPress; more false alarms) or custom (the checks below).', 'standard', 'Standard is what Wordfence recommends for every site.', []],
        'scansEnabled_checkGSB' => ['scan', self::BOOL, null, 'Checks whether the site is on a domain blocklist.', 1, 'Premium check; keep it on.', [self::CUSTOM_SCAN, self::PREMIUM]],
        'spamvertizeCheck' => ['scan', self::BOOL, null, 'Checks whether the site address appears in spam.', 1, 'Premium check; keep it on.', [self::CUSTOM_SCAN, self::PREMIUM]],
        'checkSpamIP' => ['scan', self::BOOL, null, 'Checks whether the server address is listed as a spam source.', 1, 'Premium check; keep it on.', [self::CUSTOM_SCAN, self::PREMIUM]],
        'scansEnabled_checkHowGetIPs' => ['scan', self::BOOL, null, 'Checks that Wordfence detects visitor addresses correctly.', 1, 'Wrong detection makes blocking useless or blocks everyone.', [self::CUSTOM_SCAN]],
        'scansEnabled_checkReadableConfig' => ['scan', self::BOOL, null, 'Looks for config, backup and log files anyone can download.', 1, 'Such files leak passwords.', [self::CUSTOM_SCAN]],
        'scansEnabled_suspectedFiles' => ['scan', self::BOOL, null, 'Looks for quarantined files anyone can download.', 1, 'Part of the standard scan.', [self::CUSTOM_SCAN]],
        'scansEnabled_core' => ['scan', self::BOOL, null, 'Compares WordPress core files with the official ones.', 1, 'Finds changed core files.', [self::CUSTOM_SCAN]],
        'scansEnabled_themes' => ['scan', self::BOOL, null, 'Compares theme files with the wordpress.org versions.', 0, 'Off in the standard scan: themes that are not on wordpress.org (Divi) cannot be compared, and edited themes give false alarms.', [self::CUSTOM_SCAN]],
        'scansEnabled_plugins' => ['scan', self::BOOL, null, 'Compares plugin files with the wordpress.org versions.', 0, 'Off in the standard scan: paid plugins cannot be compared.', [self::CUSTOM_SCAN]],
        'scansEnabled_coreUnknown' => ['scan', self::BOOL, null, 'Looks for unknown files in wp-admin and wp-includes.', 1, 'Malware often hides there.', [self::CUSTOM_SCAN]],
        'scansEnabled_malware' => ['scan', self::BOOL, null, 'Looks for known malware files.', 1, 'The core of the scan.', [self::CUSTOM_SCAN]],
        'scansEnabled_fileContents' => ['scan', self::BOOL, null, 'Looks inside files for backdoors, trojans and suspicious code.', 1, 'The core of the scan.', [self::CUSTOM_SCAN]],
        'scansEnabled_fileContentsGSB' => ['scan', self::BOOL, null, 'Looks inside files for known malware addresses.', 1, 'Part of the standard scan.', [self::CUSTOM_SCAN]],
        'scansEnabled_posts' => ['scan', self::BOOL, null, 'Looks in posts and pages for known malware addresses.', 1, 'Part of the standard scan.', [self::CUSTOM_SCAN]],
        'scansEnabled_comments' => ['scan', self::BOOL, null, 'Looks in comments for known malware addresses.', 1, 'Part of the standard scan.', [self::CUSTOM_SCAN]],
        'scansEnabled_suspiciousOptions' => ['scan', self::BOOL, null, 'Looks in the site options for known malware addresses.', 1, 'Part of the standard scan.', [self::CUSTOM_SCAN]],
        'scansEnabled_oldVersions' => ['scan', self::BOOL, null, 'Reports outdated, abandoned and vulnerable plugins, themes and WordPress versions.', 1, 'Old versions are the most common way in.', [self::CUSTOM_SCAN]],
        'scansEnabled_suspiciousAdminUsers' => ['scan', self::BOOL, null, 'Reports administrator accounts made outside WordPress.', 1, 'A typical sign of a break-in.', [self::CUSTOM_SCAN]],
        'scansEnabled_passwds' => ['scan', self::BOOL, null, 'Tests the passwords of users for very common ones.', 1, 'Part of the standard scan.', [self::CUSTOM_SCAN]],
        'scansEnabled_diskSpace' => ['scan', self::BOOL, null, 'Warns when the disk is almost full.', 1, 'A full disk takes the site down.', [self::CUSTOM_SCAN]],
        'scansEnabled_wafStatus' => ['scan', self::BOOL, null, 'Warns when the firewall was switched off unexpectedly.', 1, 'Part of the standard scan.', [self::CUSTOM_SCAN]],
        'other_scanOutside' => ['scan', self::BOOL, null, 'Also scans files outside the WordPress folder.', 0, 'Off in the standard scan; slower, and other software in the account gives false alarms.', [self::CUSTOM_SCAN]],
        'scansEnabled_scanImages' => ['scan', self::BOOL, null, 'Also scans images, PDFs and other binary files as if they were code.', 0, 'Off in the standard scan; much slower.', [self::CUSTOM_SCAN]],
        'lowResourceScansEnabled' => ['scan', self::BOOL, null, 'Spreads the scan out to lower the server load (the scan takes longer).', 0, 'Only on weak or shared hosting where scans time out.', [self::CUSTOM_SCAN]],
        // schedule
        'scheduledScansEnabled' => ['schedule', self::BOOL, null, 'Runs scans automatically.', 1, 'Without it nothing is found until somebody starts a scan.', [self::ON_ONLY]],
        'schedMode' => ['schedule', self::CHOICE, ['auto', 'manual'], 'auto: Wordfence picks the scan times. manual: the times below.', 'auto', 'Free licences always use auto.', [self::PREMIUM]],
        'manualScanType' => ['schedule', self::CHOICE, ['onceDaily', 'twiceDaily', 'everyOtherDay', 'weekdays', 'weekends', 'oddDaysWE'], 'How often scans run with schedMode manual. A custom hour grid is set in wp-admin.', 'onceDaily', 'Once a day is enough for most sites.', [self::PREMIUM]],
        'schedStartHour' => ['schedule', self::INT, [0, 23], 'Hour of the day (site time zone) scans start with schedMode manual.', null, 'Pick a quiet hour.', [self::PREMIUM]],
        // alerts
        'alertOn_update' => ['alerts', self::BOOL, null, 'E-mails the owner when Wordfence updates itself.', 0, 'Informational only.', []],
        'alertOn_wordfenceDeactivated' => ['alerts', self::BOOL, null, 'E-mails the owner when Wordfence is deactivated.', 1, 'Somebody switching the protection off must not go unnoticed.', [self::ON_ONLY]],
        'alertOn_wafDeactivated' => ['alerts', self::BOOL, null, 'E-mails the owner when the firewall is switched off.', 1, 'Somebody switching the protection off must not go unnoticed.', [self::ON_ONLY]],
        'alertOn_scanIssues' => ['alerts', self::BOOL, null, 'E-mails the owner the scan results from the severity below.', 1, 'Otherwise nobody sees what a scan found.', []],
        'alertOn_severityLevel' => ['alerts', self::CHOICE, [25, 50, 75, 100], 'Lowest severity that is e-mailed: 25 low, 50 medium, 75 high, 100 critical.', 25, 'Low reports everything; raise it to 50 or 75 when the mails are too many.', []],
        'alertOn_throttle' => ['alerts', self::BOOL, null, 'E-mails when a visitor is slowed down by rate limiting.', 0, 'Too many mails on a busy site.', []],
        'alertOn_block' => ['alerts', self::BOOL, null, 'E-mails when an address is blocked.', 1, 'Wordfence default; switch off when the mails are too many.', []],
        'alertOn_loginLockout' => ['alerts', self::BOOL, null, 'E-mails when somebody is locked out after failed logins.', 1, 'Shows password guessing, and tells the owner when a real user is locked out.', []],
        'alertOn_breachLogin' => ['alerts', self::BOOL, null, 'E-mails when a login is refused because the password is in a known data breach.', 1, 'That user must change the password.', []],
        'alertOn_lostPasswdForm' => ['alerts', self::BOOL, null, 'E-mails when the lost-password form is used for a valid user.', 1, 'An unexpected reset request is a warning sign.', []],
        'alertOn_adminLogin' => ['alerts', self::BOOL, null, 'E-mails when an administrator logs in.', 1, 'An unexpected administrator login is the clearest sign of a stolen password.', []],
        'alertOn_firstAdminLoginOnly' => ['alerts', self::BOOL, null, 'Only e-mails administrator logins from a new device or location.', 0, 'Switch on when the mail for every login is too much.', []],
        'alertOn_nonAdminLogin' => ['alerts', self::BOOL, null, 'E-mails when a user who is not an administrator logs in.', 0, 'Too many mails on a site with members or customers.', []],
        'alertOn_firstNonAdminLoginOnly' => ['alerts', self::BOOL, null, 'Only e-mails those logins from a new device or location.', 0, 'Only matters when alertOn_nonAdminLogin is on.', []],
        'wafAlertOnAttacks' => ['alerts', self::BOOL, null, 'E-mails when the number of blocked attacks rises sharply.', 1, 'A sudden rise means the site is being targeted.', []],
        'wafAlertThreshold' => ['alerts', self::INT, [1, 100000], 'Number of blocked attacks in the counting window that triggers that e-mail.', 100, 'Wordfence default.', []],
        'wafAlertInterval' => ['alerts', self::INT, [600, 86400], 'Counting window for that e-mail, in seconds (at least 600).', 600, 'Wordfence default.', []],
        'alert_maxHourly' => ['alerts', self::INT, [0, 1000], 'Most alert e-mails per hour (0 = no limit).', 5, 'Keeps an attack from flooding the mailbox.', []],
        'email_summary_enabled' => ['alerts', self::BOOL, null, 'Sends the owner a summary e-mail (attacks blocked, updates needed).', 1, 'A regular reminder to look at the site.', []],
        'email_summary_interval' => ['alerts', self::CHOICE, ['daily', 'weekly', 'monthly'], 'How often the summary e-mail is sent.', 'weekly', 'Wordfence default.', []],
        // display
        'notification_updatesNeeded' => ['display', self::BOOL, null, 'Shows "updates needed" on the Wordfence dashboard.', 1, 'Keeps pending updates visible.', []],
        'notification_scanStatus' => ['display', self::BOOL, null, 'Shows the scan status on the Wordfence dashboard.', 1, 'Keeps scan problems visible.', []],
        'notification_securityAlerts' => ['display', self::BOOL, null, 'Shows Wordfence security alerts on its dashboard.', 1, 'Can only be switched off with Premium.', [self::PREMIUM]],
        'notification_promotions' => ['display', self::BOOL, null, 'Shows Wordfence promotions on its dashboard.', null, 'Can only be switched off with Premium.', [self::PREMIUM]],
        'notification_blogHighlights' => ['display', self::BOOL, null, 'Shows Wordfence blog highlights on its dashboard.', null, 'Can only be switched off with Premium.', [self::PREMIUM]],
        'notification_productUpdates' => ['display', self::BOOL, null, 'Shows Wordfence product news on its dashboard.', null, 'Can only be switched off with Premium.', [self::PREMIUM]],
        'showAdminBarMenu' => ['display', self::BOOL, null, 'Shows the Wordfence item in the admin bar.', null, 'A matter of taste.', []],
        'displayTopLevelOptions' => ['display', self::BOOL, null, 'Shows "All Options" in the Wordfence menu.', null, 'A matter of taste.', []],
        'displayTopLevelBlocking' => ['display', self::BOOL, null, 'Shows "Blocking" in the Wordfence menu.', null, 'A matter of taste.', []],
        'displayTopLevelLiveTraffic' => ['display', self::BOOL, null, 'Shows "Live Traffic" in the Wordfence menu.', null, 'A matter of taste.', []],
        'displayTopLevelAuditLog' => ['display', self::BOOL, null, 'Shows "Audit Log" in the Wordfence menu.', null, 'A matter of taste.', []],
        'displayAutomaticBlocks' => ['display', self::BOOL, null, 'Shows automatic blocks in the blocks list in wp-admin.', 1, 'Lets the owner see who is blocked and why.', []],
        'email_summary_dashboard_widget_enabled' => ['display', self::BOOL, null, 'Shows the Wordfence activity widget on the WordPress dashboard.', null, 'A matter of taste.', []],
        'security_news_wp_enabled' => ['display', self::BOOL, null, 'Shows Wordfence security news on the WordPress dashboard.', null, 'A matter of taste.', []],
        'security_news_wf_enabled' => ['display', self::BOOL, null, 'Shows Wordfence security news on the Wordfence dashboard.', null, 'A matter of taste.', []],
        'security_news_wp_layout' => ['display', self::CHOICE, ['rich', 'compact'], 'Layout of the news on the WordPress dashboard.', null, 'A matter of taste.', []],
        'security_news_wf_layout' => ['display', self::CHOICE, ['rich', 'compact'], 'Layout of the news on the Wordfence dashboard.', null, 'A matter of taste.', []],
        // live traffic
        'liveTrafficEnabled' => ['live_traffic', self::BOOL, null, 'false: only logins and blocked requests are recorded ("security only"). true: every visit is recorded.', 0, 'Recording every visit stores visitor addresses and slows busy sites; Wordfence itself recommends security only.', []],
        'liveTraf_ignorePublishers' => ['live_traffic', self::BOOL, null, 'Does not record visits of logged-in users who can publish.', 1, 'Less noise and less personal data.', []],
        'liveTraf_maxRows' => ['live_traffic', self::INT, [100, 50000], 'Most rows kept in the traffic log.', 2000, 'Wordfence default; a bigger log makes the database grow.', []],
        'liveTraf_maxAge' => ['live_traffic', self::INT, [1, 30], 'Days the traffic log is kept.', 30, 'Lower it when the privacy policy asks for shorter storage.', []],
        // general
        'autoUpdate' => ['general', self::BOOL, null, 'Updates Wordfence automatically.', 1, 'A security plugin should not run an old version.', [self::ON_ONLY]],
    ];

    /** Order of the groups in get_wordfence_settings. */
    const GROUPS = ['scan', 'schedule', 'alerts', 'display', 'live_traffic', 'general'];

    /** @return string[] */
    public static function keys(): array
    {
        return array_keys(self::SETTINGS);
    }

    public static function has(string $key, string $flag): bool
    {
        return isset(self::SETTINGS[$key]) && in_array($flag, self::SETTINGS[$key][6], true);
    }

    /**
     * The stored value (Wordfence keeps everything as text) in this tool's form: 0/1, a number or a word.
     *
     * @param mixed $raw
     * @return int|string|null null when the option does not exist
     */
    public static function normalise(string $key, $raw)
    {
        if ($raw === null) {
            return null;
        }
        $def = self::SETTINGS[$key];
        if ($def[1] === self::BOOL) {
            return $raw === true || $raw === 1 || $raw === '1' ? 1 : 0;
        }
        if ($raw === false) {
            return null;
        }
        if ($def[1] === self::INT || is_int($def[2][0])) {
            return is_numeric($raw) ? (int) $raw : null;
        }
        return is_scalar($raw) ? (string) $raw : null;
    }

    /** The value as Wordfence's own save routine expects it. @param int|string $value @return bool|int|string */
    public static function forPlugin(string $key, $value)
    {
        return self::SETTINGS[$key][1] === self::BOOL ? $value === 1 : $value;
    }

    /**
     * @param mixed $value
     * @return int|string
     * @throws ToolException
     */
    public static function parseValue(string $key, $value)
    {
        $def = self::SETTINGS[$key];
        if ($def[1] === self::BOOL) {
            if ($value === true || $value === 1 || $value === '1') {
                return 1;
            }
            if ($value === false || $value === 0 || $value === '0') {
                return 0;
            }
            throw new ToolException(sprintf('"%s" must be true or false (or 1/0).', $key));
        }
        if ($def[1] === self::INT) {
            if (!is_int($value) || $value < $def[2][0] || $value > $def[2][1]) {
                throw new ToolException(sprintf('"%s" must be a whole number from %d to %d.', $key, $def[2][0], $def[2][1]));
            }
            return $value;
        }
        if (!in_array($value, $def[2], true)) {
            throw new ToolException(sprintf('"%s" must be one of: %s.', $key, implode(', ', array_map('json_encode', $def[2]))));
        }
        return $value;
    }

    /**
     * @param mixed $changes
     * @param array<string, int|string|null> $current values of every setting (null = not in this Wordfence version)
     * @return array<string, int|string>
     * @throws ToolException
     */
    public static function validateChanges($changes, array $current, bool $premium): array
    {
        if (is_object($changes)) {
            $changes = get_object_vars($changes);
        }
        if (!is_array($changes) || $changes === [] || array_values($changes) === $changes) {
            throw new ToolException('"changes" must be a non-empty object {setting: value}. get_wordfence_settings lists the settings and their values.');
        }
        $refused = [];
        foreach (array_keys($changes) as $key) {
            $reason = ProtectionRules::refusal((string) $key, 'set_wordfence_settings');
            if ($reason !== null) {
                $refused[] = $reason;
            }
        }
        if ($refused !== []) {
            throw new ToolException('Refused, nothing was changed. ' . implode(' ', array_unique($refused)));
        }
        $out = [];
        foreach ($changes as $key => $value) {
            $key = (string) $key;
            if (!isset(self::SETTINGS[$key])) {
                throw new ToolException(sprintf('Unknown Wordfence setting "%s". get_wordfence_settings lists the settings this tool can change; anything else is changed by the owner in %s.', $key, self::ALL_OPTIONS));
            }
            if (!array_key_exists($key, $current) || $current[$key] === null) {
                throw new ToolException(sprintf('"%s" does not exist in the installed Wordfence version.', $key));
            }
            $parsed = self::parseValue($key, $value);
            if (self::has($key, self::PREMIUM) && !$premium) {
                throw new ToolException(sprintf('"%s" needs a Wordfence Premium licence; this site has the free one, where the setting has no effect.', $key));
            }
            if (self::has($key, self::ON_ONLY) && $parsed === 0) {
                throw new ToolException(sprintf('"%s" cannot be switched off through the MCP (%s). The owner can do it in %s.', $key, self::SETTINGS[$key][5], self::ALL_OPTIONS));
            }
            $out[$key] = $parsed;
        }
        $scanType = $out['scanType'] ?? ($current['scanType'] ?? null);
        $checks = array_values(array_filter(array_keys($out), static function ($key) {
            return self::has($key, self::CUSTOM_SCAN);
        }));
        if ($checks !== [] && $scanType !== 'custom') {
            throw new ToolException(sprintf(
                'The scan checks (%s) are only used when scanType is "custom"; it is "%s", which runs a fixed set. Add "scanType": "custom" to the changes, or change only scanType.',
                implode(', ', $checks),
                (string) $scanType
            ));
        }
        return $out;
    }

    /**
     * What a snapshot would put back: every stored value that differs and still exists. Rules for new changes
     * (on-only, custom scan) do not apply to putting back what was there; Premium settings are skipped without Premium.
     *
     * @param array<string, mixed> $snapshot
     * @param array<string, int|string|null> $current
     * @return array{changes: array<string, int|string>, skipped: array<string, string>}
     */
    public static function fromSnapshot(array $snapshot, array $current, bool $premium): array
    {
        $changes = [];
        $skipped = [];
        foreach (self::SETTINGS as $key => $def) {
            if (!array_key_exists($key, $snapshot) || $snapshot[$key] === null) {
                continue;
            }
            if (!array_key_exists($key, $current) || $current[$key] === null) {
                $skipped[$key] = 'not in the installed Wordfence version';
                continue;
            }
            try {
                $value = self::parseValue($key, $snapshot[$key]);
            } catch (ToolException $e) {
                $skipped[$key] = 'the stored value is not valid any more';
                continue;
            }
            if ($value === $current[$key]) {
                continue;
            }
            if (self::has($key, self::PREMIUM) && !$premium) {
                $skipped[$key] = 'needs a Premium licence';
                continue;
            }
            $changes[$key] = $value;
        }
        return ['changes' => $changes, 'skipped' => $skipped];
    }

    /**
     * @param array<string, int|string|null> $current
     * @param array<string, int|string> $wanted
     * @return array<string, array{from: int|string|null, to: int|string}>
     */
    public static function diff(array $current, array $wanted): array
    {
        $out = [];
        foreach ($wanted as $key => $value) {
            if (($current[$key] ?? null) !== $value) {
                $out[$key] = ['from' => $current[$key] ?? null, 'to' => $value];
            }
        }
        return $out;
    }

    /**
     * What to tell the user about a change before it is made.
     *
     * @param array<string, array{from: mixed, to: mixed}> $diff
     * @return string[]
     */
    public static function warnings(array $diff): array
    {
        $out = [];
        foreach ($diff as $key => $change) {
            $def = self::SETTINGS[$key];
            if ($key === 'scanType' && in_array($change['to'], ['limited', 'custom'], true)) {
                $out[] = $change['to'] === 'limited'
                    ? 'scanType limited: the scan skips the core file comparison, the content checks and the password check, so it finds less than the standard scan.'
                    : 'scanType custom: the scan runs exactly the checks that are switched on; get_wordfence_settings shows them. Checks that are off find nothing.';
            } elseif (in_array(self::CUSTOM_SCAN, $def[6], true) && $change['to'] === 0 && $def[4] === 1) {
                $out[] = $key . ' off: the scan no longer does this (' . $def[3] . ') ' . $def[5];
            } elseif ($def[0] === 'alerts' && $def[1] === self::BOOL && $change['to'] === 0 && $def[4] === 1) {
                $out[] = $key . ' off: the owner no longer gets this e-mail. ' . $def[5];
            } elseif ($key === 'liveTrafficEnabled' && $change['to'] === 1) {
                $out[] = 'liveTrafficEnabled on: every visit is recorded with the visitor\'s address. That costs speed on busy sites and belongs in the privacy policy.';
            } elseif ($def[0] === 'alerts' && $def[1] === self::BOOL && $change['to'] === 1 && $def[4] === 0) {
                $out[] = $key . ' on: more e-mail for the owner. ' . $def[5];
            }
        }
        return $out;
    }

    /** @param array<string, mixed> $values */
    public static function hash(array $values): string
    {
        ksort($values);
        return substr(sha1((string) json_encode($values)), 0, 16);
    }

    /**
     * Grouped description for get_wordfence_settings. Without a group: every setting with its value and the
     * recommended value only (the full text of all of them is too long for one answer). With a group: that group, with
     * what each setting does, the allowed values and the reason for the recommendation.
     *
     * @param array<string, int|string|null> $values stored values
     * @param array<string, mixed> $effectiveScan what the active scan type really runs (key => bool)
     * @return array<string, array<string, array<string, mixed>>>
     */
    public static function describe(array $values, array $effectiveScan, bool $premium, ?string $group = null): array
    {
        $out = $group === null ? array_fill_keys(self::GROUPS, []) : [$group => []];
        foreach (self::SETTINGS as $key => $def) {
            if (!array_key_exists($key, $values) || $values[$key] === null || ($group !== null && $def[0] !== $group)) {
                continue;
            }
            $entry = ['value' => $values[$key]];
            if (in_array(self::CUSTOM_SCAN, $def[6], true) && array_key_exists($key, $effectiveScan)) {
                $entry['used_by_current_scan_type'] = (bool) $effectiveScan[$key];
            }
            if ($group === null) {
                $entry['recommended'] = $def[4];
                if (in_array(self::PREMIUM, $def[6], true) && !$premium) {
                    $entry['settable'] = false;
                }
                $out[$def[0]][$key] = $entry;
                continue;
            }
            $entry['what'] = $def[3];
            if ($def[1] === self::CHOICE) {
                $entry['allowed'] = $def[2];
            } elseif ($def[1] === self::INT) {
                $entry['allowed'] = ['min' => $def[2][0], 'max' => $def[2][1]];
            }
            $entry['recommended'] = ['value' => $def[4], 'reason' => $def[5]];
            $needsPremium = in_array(self::PREMIUM, $def[6], true) && !$premium;
            $entry['settable'] = !$needsPremium;
            if ($needsPremium) {
                $entry['note'] = 'Needs a Wordfence Premium licence.';
            } elseif (in_array(self::ON_ONLY, $def[6], true)) {
                $entry['note'] = 'Can be switched on through the MCP, not off.';
            } elseif (in_array(self::CUSTOM_SCAN, $def[6], true)) {
                $entry['note'] = 'Only used with scanType "custom".';
            }
            $out[$def[0]][$key] = $entry;
        }
        return $out;
    }
}
