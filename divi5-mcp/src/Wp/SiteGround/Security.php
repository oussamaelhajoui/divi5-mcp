<?php
namespace Divi5Mcp\Wp\SiteGround;

use Divi5Mcp\Wp\CacheService;
use Divi5Mcp\Wp\Loopback;

use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\SiteGround\SecurityRules;

/**
 * get_security_settings, set_security_settings and restore_security_settings for SiteGround Security Optimizer.
 * The .htaccess based switches (system folders, XML-RPC) go through the plugin's own services, the rest through its
 * Options_Service, like its REST handlers and WP-CLI commands do. Login settings that can lock the owner out are never
 * written. The activity summary gives counts only (no IP addresses, no user names).
 */
final class Security
{
    const SNAPSHOTS = 'divi5_mcp_sg_security_snapshots';
    const OPTIONS_CLASS = 'SG_Security\\Options_Service\\Options_Service';

    private static function requireActive(): void
    {
        if (SiteGround::securityVersion() === null) {
            throw SiteGround::missing('SiteGround Security Optimizer (sg-security)', 'sg-security');
        }
    }

    /** @return array<string, mixed> every setting; login URL and IP list only as on/off and a count */
    public static function state(): array
    {
        $values = [];
        foreach (SecurityRules::SETTINGS as $key => $def) {
            if ($key === 'custom_login_url') {
                $values[$key] = get_option(SecurityRules::PREFIX . 'login_type', 'default') === 'custom' ? 'on' : 'off';
            } elseif ($key === 'login_access') {
                $ips = get_option('sg_login_access', []);
                $values[$key] = is_array($ips) ? count($ips) . ' IP address(es)' : '0 IP address(es)';
            } else {
                $values[$key] = SecurityRules::readValue($key, get_option(SecurityRules::PREFIX . $key, 0));
            }
        }
        return $values;
    }

    /** Hardening switches SiteGround Security enforces right now (for audit_hardening); [] when it is not active. */
    public static function enforcedHardening(): array
    {
        try {
            return SiteGround::securityVersion() === null ? [] : SecurityRules::enforcedHardening(self::state());
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** Counts from the plugin's activity log for the last 7 days; null when the log table is not there. */
    public static function activitySummary(): ?array
    {
        global $wpdb;
        try {
            $events = $wpdb->prefix . 'sgs_log_events';
            $visitors = $wpdb->prefix . 'sgs_log_visitors';
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($events))) !== $events) {
                return null;
            }
            $since = time() - 7 * 86400;
            $failedLabels = array_values(array_unique(['Failed Login Attempt', (string) __('Failed Login Attempt', 'sg-security')]));
            $in = implode(',', array_fill(0, count($failedLabels), '%s'));
            $failed = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM `{$events}` WHERE `type` = 'user' AND `action` = 'login' AND `ts` >= %d AND `activity` IN ($in)", array_merge([$since], $failedLabels)));
            $logins = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM `{$events}` WHERE `type` = 'user' AND `action` = 'login' AND `ts` >= %d", $since));
            $blocked = null;
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($visitors))) === $visitors) {
                $blocked = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$visitors}` WHERE `block` = 1");
            }
            $tracked = get_option(SecurityRules::PREFIX . 'unsuccessful_login', []);
            return [
                'period' => 'last 7 days',
                'failed_logins' => $failed,
                'successful_logins' => max(0, $logins - $failed),
                'blocked_logins_since_last_weekly_report' => (int) get_option(SecurityRules::PREFIX . 'total_blocked_logins', 0),
                'blocked_visits_since_last_weekly_report' => (int) get_option(SecurityRules::PREFIX . 'total_blocked_visits', 0),
                'blocked_visitors_or_users_now' => $blocked,
                'ip_addresses_with_failed_login_attempts' => is_array($tracked) ? count($tracked) : 0,
                'note' => 'Counts only. The full log (with addresses) is in ' . SecurityRules::WP_ADMIN . ' > Activity Log.',
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }

    public static function read(array $args): array
    {
        $version = SiteGround::securityVersion();
        if ($version === null) {
            return [
                'active' => false,
                'note' => SiteGround::missing('SiteGround Security Optimizer (sg-security)', 'sg-security')->getMessage(),
            ];
        }
        $values = self::state();
        $overlap = [];
        foreach (SecurityRules::HARDENING_OVERLAP as $key => $hardening) {
            $overlap[$key] = $hardening;
        }
        return [
            'active' => true,
            'version' => $version,
            'settings' => SecurityRules::describe($values),
            'do_in_wp_admin' => array_values(array_unique(SecurityRules::DO_IN_WP_ADMIN)),
            'overlap_with_apply_hardening' => $overlap,
            'overlap_note' => 'These SiteGround switches do the same as this plugin\'s hardening switches: prefer the SiteGround switch and leave the apply_hardening one off (audit_hardening reports them as ok when SiteGround enforces them and the live check agrees).',
            'activity' => self::activitySummary(),
            'state_hash' => SecurityRules::hash($values),
            'snapshots' => SiteGround::snapshotList(self::SNAPSHOTS),
            'next_step' => 'Explain the recommendations; set_security_settings {changes, dry_run: true} first. Two-factor login, a custom login URL and IP restrictions are for the owner to set in wp-admin.',
        ];
    }

    /** Returns null on success, else the reason. */
    private static function apply(string $key, int $value): ?string
    {
        $options = self::OPTIONS_CLASS;
        if (!class_exists($options)) {
            return 'the plugin\'s Options_Service class is missing';
        }
        switch ($key) {
            case 'lock_system_folders':
                if (!class_exists('SG_Security\\Htaccess_Service\\Directory_Service')) {
                    return 'the plugin\'s Directory_Service class is missing';
                }
                (new \SG_Security\Htaccess_Service\Directory_Service())->toggle_rules($value);
                break;
            case 'disable_xml_rpc':
                if (!class_exists('SG_Security\\Htaccess_Service\\Xmlrpc_Service')) {
                    return 'the plugin\'s Xmlrpc_Service class is missing';
                }
                (new \SG_Security\Htaccess_Service\Xmlrpc_Service())->toggle_rules($value);
                break;
            case 'login_attempts':
                // Same as the plugin's REST handler: the new limit, and the failed-attempt counters start again.
                update_option(SecurityRules::PREFIX . 'login_attempts', $value);
                delete_option(SecurityRules::PREFIX . 'unsuccessful_login');
                return null;
        }
        $options::change_option($key, $value);
        return null;
    }

    /** setting => HtaccessCopy label of the file its rule lives in */
    const HTACCESS_LABEL = ['lock_system_folders' => 'wp-content', 'disable_xml_rpc' => 'root'];

    /** The .htaccess file a switch writes, and the marker its rule starts with. */
    private static function htaccessMarker(string $key): ?array
    {
        if ($key === 'lock_system_folders') {
            return [trailingslashit(WP_CONTENT_DIR) . '.htaccess', '# SGS Directory Hardening'];
        }
        if ($key === 'disable_xml_rpc') {
            return [ABSPATH . '.htaccess', '# SGS XMLRPC Disable Service'];
        }
        return null;
    }

    /**
     * Why the .htaccess rule of a switch is not in the wanted state (or not working), or null. Only the two
     * .htaccess switches have one; the others have nothing to check beyond the option.
     */
    private static function effectProblem(string $key, int $value): ?string
    {
        $marker = self::htaccessMarker($key);
        if ($marker === null) {
            return null;
        }
        clearstatcache();
        $text = is_readable($marker[0]) ? (string) file_get_contents($marker[0]) : '';
        if ((strpos($text, $marker[1]) !== false) !== ($value === 1)) {
            $writable = is_file($marker[0]) ? is_writable($marker[0]) : is_writable(dirname($marker[0]));
            return $writable
                ? 'the rule ' . ($value === 1 ? 'did not appear in' : 'was not removed from') . ' ' . basename(dirname($marker[0])) . '/.htaccess although the plugin was asked to change it'
                : $marker[0] . ' is missing or not writable, so the plugin could not change the rule';
        }
        if ($key === 'disable_xml_rpc' && $value === 1) {
            // The marker proves the file, not the server: a server that ignores .htaccess still answers.
            $probe = Loopback::request('GET', site_url('xmlrpc.php'), 5);
            if (isset($probe['status']) && in_array((int) $probe['status'], [200, 405], true)) {
                return 'the rule is in .htaccess but xmlrpc.php still answers an anonymous request (HTTP ' . (int) $probe['status'] . '): the web server ignores .htaccess rules here';
            }
        }
        return null;
    }

    /** Puts a switch back after a change that did not take effect. Best effort, never throws. */
    private static function revert(string $key, int $previous): void
    {
        try {
            if ($key === 'lock_system_folders' && class_exists('SG_Security\\Htaccess_Service\\Directory_Service')) {
                (new \SG_Security\Htaccess_Service\Directory_Service())->toggle_rules($previous);
            } elseif ($key === 'disable_xml_rpc' && class_exists('SG_Security\\Htaccess_Service\\Xmlrpc_Service')) {
                (new \SG_Security\Htaccess_Service\Xmlrpc_Service())->toggle_rules($previous);
            }
            $options = self::OPTIONS_CLASS;
            if (class_exists($options)) {
                $options::change_option($key, $previous);
            } else {
                update_option(SecurityRules::PREFIX . $key, $previous);
            }
        } catch (\Throwable $e) {
            update_option(SecurityRules::PREFIX . $key, $previous);
        }
    }

    /** @param array<string, int> $changes */
    private static function write(array $changes, bool $dryRun, $expectedHash, string $source, array $extra = [], ?array $htaccessRestore = null): array
    {
        $before = self::state();
        $diff = SecurityRules::diff($before, $changes);
        $warnings = [];
        $lockout = [];
        foreach (array_keys($diff) as $key) {
            if (SecurityRules::SETTINGS[$key][7]) {
                $lockout[] = $key;
                $specific = SecurityRules::lockoutWarning($key, (int) $changes[$key]);
                $warnings[] = $specific !== null ? $specific : $key . ': ' . SecurityRules::SETTINGS[$key][5] . ' Tell the owner before it is switched on.';
            } elseif (SecurityRules::SETTINGS[$key][6] !== 'safe' && $changes[$key] === 1) {
                $warnings[] = $key . ': ' . SecurityRules::SETTINGS[$key][5];
            }
        }
        $report = [
            'dry_run' => $dryRun,
            'will_change' => $diff === [] ? new \stdClass() : $diff,
            'already_set' => array_values(array_diff(array_keys($changes), array_keys($diff))),
            'warnings' => $warnings,
        ] + ($lockout === [] ? [] : ['lockout_risk' => true, 'lockout_risk_settings' => $lockout]) + $extra;
        if ($dryRun) {
            return $report + ['state_hash' => SecurityRules::hash($before), 'next_step' => 'Nothing was changed. Show this to the user; call again without dry_run and with expected_state_hash to apply.'];
        }
        SiteGround::assertHash($expectedHash, SecurityRules::hash($before), 'get_security_settings');
        if ($diff === []) {
            $same = $htaccessRestore !== null ? ['htaccess_restore' => HtaccessCopy::apply($htaccessRestore['saved'], $htaccessRestore['plan'])] : [];
            return $same + $report + ['note' => 'Nothing to do: everything is already set like that.', 'state_hash' => SecurityRules::hash($before)];
        }
        $labels = [];
        foreach (array_keys($diff) as $key) {
            if (isset(self::HTACCESS_LABEL[$key])) {
                $labels[] = self::HTACCESS_LABEL[$key];
            }
        }
        $htaccessCopy = $labels === [] ? [] : HtaccessCopy::capture($labels);
        SiteGround::pushSnapshot(self::SNAPSHOTS, $htaccessCopy === [] ? $before : $before + ['htaccess' => $htaccessCopy], $source);
        $failed = [];
        foreach ($diff as $key => $change) {
            try {
                $error = self::apply($key, $change['to']);
            } catch (\Throwable $e) {
                $error = 'the plugin raised ' . get_class($e);
            }
            if (isset(self::HTACCESS_LABEL[$key])) {
                // The option alone proves nothing for the .htaccess switches: the rule must be in the file and work.
                try {
                    $problem = self::effectProblem($key, $change['to']);
                } catch (\Throwable $e) {
                    $problem = 'the effect could not be checked (' . get_class($e) . ')';
                }
                if ($error !== null || $problem !== null) {
                    self::revert($key, (int) $change['from']);
                    $error = ($problem !== null ? $problem : (string) $error) . '. The setting was put back to ' . (int) $change['from'] . '.';
                }
            }
            if ($error !== null) {
                $failed[$key] = $error;
            }
        }
        $purge = CacheService::purge(['everything' => true]);
        $after = self::state();
        $verified = [];
        foreach ($diff as $key => $change) {
            $verified[$key] = !isset($failed[$key]) && ($after[$key] ?? null) === $change['to'];
        }
        $more = [];
        if ($htaccessCopy !== []) {
            $ht = HtaccessCopy::afterChange(self::SNAPSHOTS, $htaccessCopy);
            $more['htaccess_blocks_removed_by_plugin'] = $ht['blocks_removed'] === [] ? new \stdClass() : $ht['blocks_removed'];
            $more['htaccess_copy'] = $ht['notes'] === [] ? 'A copy of the .htaccess file(s) from before the change is in snapshot 0; restore_security_settings {index: 0, restore_htaccess: true} writes it back when the file is unchanged since.' : implode(' ', $ht['notes']);
        }
        if ($htaccessRestore !== null) {
            $more['htaccess_restore'] = HtaccessCopy::apply($htaccessRestore['saved'], $htaccessRestore['plan']);
        }
        return array_merge($report, $more, [
            'verified' => $verified,
            'failed' => $failed === [] ? new \stdClass() : $failed,
            'purge' => ['purged' => $purge['purged'], 'requested' => $purge['requested'], 'skipped' => $purge['skipped']],
            'takes_effect' => 'From the next page load (the plugin reads its switches when WordPress starts).',
            'snapshot_index' => 0,
            'undo' => 'restore_security_settings {"index": 0, "expected_state_hash": ...} puts these settings back.',
            'state_hash' => SecurityRules::hash($after),
        ]);
    }

    public static function set(array $args): array
    {
        self::requireActive();
        SiteGround::onlyArgs($args, ['changes', 'dry_run', 'expected_state_hash']);
        $dryRun = SiteGround::boolArg($args, 'dry_run');
        $changes = SecurityRules::validateChanges($args['changes'] ?? null);
        return self::write($changes, $dryRun, $args['expected_state_hash'] ?? null, 'set_security_settings');
    }

    public static function restore(array $args): array
    {
        self::requireActive();
        SiteGround::onlyArgs($args, ['index', 'dry_run', 'expected_state_hash', 'restore_htaccess']);
        $dryRun = SiteGround::boolArg($args, 'dry_run');
        $restoreHtaccess = SiteGround::boolArg($args, 'restore_htaccess');
        $snapshot = SiteGround::snapshot(self::SNAPSHOTS, $args['index'] ?? null, 'get_security_settings');
        $changes = [];
        foreach (SecurityRules::settableKeys() as $key) {
            if (array_key_exists($key, $snapshot) && is_int($snapshot[$key])) {
                $changes[$key] = $snapshot[$key];
            }
        }
        $extra = ['restoring_index' => (int) $args['index']];
        $htRestore = null;
        if (is_array($snapshot['htaccess'] ?? null)) {
            $extra['htaccess_copy_in_snapshot'] = true;
            if ($restoreHtaccess) {
                $plan = HtaccessCopy::plan($snapshot['htaccess']);
                $extra['htaccess_restore'] = $plan;
                $htRestore = ['saved' => $snapshot['htaccess'], 'plan' => $plan];
            } else {
                $extra['htaccess_note'] = 'This snapshot holds a copy of .htaccess from before the change; pass restore_htaccess: true to write it back (only when the file is unchanged since).';
            }
        } elseif ($restoreHtaccess) {
            $extra['htaccess_restore'] = 'This snapshot holds no .htaccess copy (only changes to lock_system_folders or disable_xml_rpc store one), so nothing was written.';
        }
        return self::write($changes, $dryRun, $args['expected_state_hash'] ?? null, 'restore_security_settings ' . (int) $args['index'], $extra, $dryRun ? null : $htRestore);
    }
}
