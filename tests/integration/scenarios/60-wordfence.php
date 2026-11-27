<?php
// Wordfence Security. Phase main: the plugin is absent and every tool says so. Phase "wordfence" (phases/wordfence.sh):
// the REAL plugin from wordpress.org, without a licence and cut off from the Wordfence servers by
// mu-plugins/it-wordfence.php; its firewall runs with basic protection. The runner process has the plugin loaded too,
// so fixtures are made with the plugin's own classes (wfConfig, wfIssues, wfBlock).

use Divi5Mcp\Wordfence\ProtectionRules;
use Divi5Mcp\Wordfence\SettingsRules;

function itwf(string $name, callable $body): void
{
    scenario($name, $body, ['phase' => 'wordfence']);
}

/** A Wordfence option straight from its table (the runner's own cache is stale after a change over HTTP). */
function itwf_raw(string $key)
{
    return wfConfig::get($key, false, false);
}

/**
 * What only the owner can do (loosening, or putting defaults back): the plugin's own save routine, as its options
 * screen calls it. In a new process, because this one still holds the firewall configuration from before a change
 * made over HTTP, and with the plugin's constant that lets a command-line process write the firewall's files (it
 * never does otherwise).
 */
function itwf_owner_save(array $changes): void
{
    $code = 'define("WFWAF_ALWAYS_ALLOW_FILE_WRITING", true); wfConfig::save(json_decode(base64_decode("' . base64_encode((string) json_encode($changes)) . '"), true));';
    eq('', wp_cli("eval '" . $code . "'"), 'the owner-side save ran without output');
}

/** Every value in $secrets must be absent from the text. */
function itwf_lacks_all(string $text, array $secrets, string $context): void
{
    foreach ($secrets as $secret) {
        lacks($text, (string) $secret, $context);
    }
}

/** setting => value of get_wordfence_settings, both parts. */
function itwf_values(array $read): array
{
    $out = [];
    foreach ($read['settings'] as $group) {
        foreach ($group as $key => $entry) {
            $out[$key] = $entry['value'];
        }
    }
    foreach ($read['protection']['can_be_tightened'] as $key => $entry) {
        $out[$key] = $entry['value'];
    }
    return $out;
}

const ITWF_TOOLS = ['get_wordfence_status', 'list_wordfence_issues', 'get_wordfence_scan_status', 'start_wordfence_scan', 'get_wordfence_settings', 'set_wordfence_settings', 'restore_wordfence_settings', 'tighten_wordfence_protection'];

scenario('wordfence_absent.tools_explain', function () {
    $names = tool_names('admin');
    foreach (ITWF_TOOLS as $tool) {
        in_list($tool, $names, 'listed for an administrator without Wordfence');
        not_in_list($tool, tool_names('editor'), 'needs manage_options');
    }
    foreach (['get_wordfence_status', 'list_wordfence_issues', 'get_wordfence_scan_status', 'get_wordfence_settings'] as $tool) {
        $out = ok_call('admin', $tool)->data;
        eq(false, $out['active'], $tool);
        has($out['note'], 'Wordfence Security is not active on this site', $tool);
        has($out['note'], 'Do not activate it with activate_plugin', $tool);
    }
    err_call('admin', 'start_wordfence_scan', [], 'is not active on this site');
    err_call('admin', 'set_wordfence_settings', ['changes' => ['alertOn_update' => true], 'dry_run' => true], 'is not active on this site');
    err_call('admin', 'restore_wordfence_settings', ['index' => 0], 'is not active on this site');
    err_call('admin', 'tighten_wordfence_protection', ['changes' => ['wafStatus' => 'enabled']], 'is not active on this site');
    eq(false, get_option('divi5_mcp_wordfence_snapshots', false), 'nothing was stored');

    $guide = ok_call('admin', 'get_authoring_guide', ['topic' => 'wordfence'])->text;
    has($guide, 'tighten_wordfence_protection');
    has($guide, 'Leave to the owner, always: two-factor login');
    $schema = [];
    foreach (rpc('admin', 'tools/list')->json['result']['tools'] as $tool) {
        $schema[$tool['name']] = $tool;
    }
    has($schema['tighten_wordfence_protection']['description'], 'DANGEROUS TOOL');
    ok(isset($schema['tighten_wordfence_protection']['inputSchema']['properties']['confirmation_code']), 'the tightening tool is a two-step tool');
    ok(!isset($schema['set_wordfence_settings']['inputSchema']['properties']['confirmation_code']), 'ordinary settings are not');
});

itwf('wordfence.application_passwords_default', function () {
    @unlink(WP_CONTENT_DIR . '/debug.log'); // lines from installing and activating Wordfence are not ours
    eq(true, wfConfig::$defaultConfig['checkboxes']['loginSec_disableApplicationPasswords']['value'], 'Wordfence switches application passwords off by default');
    eq('0', (string) itwf_raw('loginSec_disableApplicationPasswords'), 'the phase file did the owner\'s step');
    eq(false, ok_call('admin', 'get_wordfence_status')->data['brute_force_protection']['application_passwords_disabled']);
    wfConfig::set('loginSec_disableApplicationPasswords', 1);
    try {
        eq(401, rpc('admin', 'tools/list')->status, 'with the Wordfence default this MCP connection is refused');
    } finally {
        wfConfig::set('loginSec_disableApplicationPasswords', 0);
    }
    eq(200, rpc('admin', 'tools/list')->status, 'and it works again after the owner switched the option off');
    // The MCP offers no way to touch that option, in either direction.
    $hash = ok_call('admin', 'get_wordfence_settings')->data['state_hash'];
    err_call('admin', 'set_wordfence_settings', ['changes' => ['loginSec_disableApplicationPasswords' => true], 'expected_state_hash' => $hash], 'cuts this MCP connection');
    err_call('admin', 'tighten_wordfence_protection', ['changes' => ['loginSec_disableApplicationPasswords' => true]], 'cuts this MCP connection');
    eq('0', (string) itwf_raw('loginSec_disableApplicationPasswords'));
});

itwf('wordfence.status_fresh_install', function () {
    foreach (ITWF_TOOLS as $tool) {
        not_in_list($tool, tool_names('editor'), 'needs manage_options');
    }
    $out = ok_call('admin', 'get_wordfence_status');
    $s = $out->data;
    eq(true, $s['active']);
    eq(wp_cli('plugin get wordfence --field=version'), $s['version']);
    eq($s['tested_with'], $s['version'], 'the version in the test is the version the rules were written for');
    eq(['type' => 'free', 'status' => 'free', 'key_installed' => false, 'in_use_on_another_site' => false], array_slice($s['licence'], 0, 4, true));
    eq('learning-mode', $s['firewall']['status'], 'a fresh install starts in learning mode');
    eq(true, $s['firewall']['config_readable']);
    eq('basic', $s['firewall']['protection'], 'the stack does not optimize the firewall');
    ok(is_string($s['firewall']['learning_mode_ends']) && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d UTC$/', $s['firewall']['learning_mode_ends']) === 1, 'learning mode has an end date: ' . json_encode($s['firewall']['learning_mode_ends']));
    eq('premium only', $s['firewall']['real_time_ip_blocklist']);
    eq(0, $s['firewall']['rules_switched_off']);
    $b = $s['brute_force_protection'];
    eq(true, $b['enabled']);
    eq(20, $b['lock_out_after_failed_logins']);
    eq(240, $b['lockout_minutes']);
    eq('pubs', $b['strong_passwords']);
    eq('admins', $b['breached_passwords_refused']);
    eq(0, $b['user_names_blocked_at_once']);
    $r = $s['rate_limiting_and_blocking'];
    eq(true, $r['enabled']);
    eq(['per_minute' => null, 'action' => null], $r['limits']['anyone']);
    eq(0, $r['allowlisted_ip_addresses']);
    eq(0, $r['active_blocks']['manual_ip']);
    eq(0, $r['active_blocks']['login_lockout']);
    eq('security only', $s['live_traffic']['mode']);
    foreach (['two_factor_enabled', 'captcha_enabled', 'xmlrpc_login_needs_two_factor', 'xmlrpc_login_allowed'] as $flag) {
        ok(is_bool($s['login_security'][$flag]), 'login_security.' . $flag . ' is on/off only: ' . json_encode($s['login_security'][$flag]));
    }
    eq(false, $s['login_security']['captcha_enabled']);
    eq('standard', $s['scan']['type']);
    eq(true, $s['scan']['scheduled_scans']);
    eq(false, $s['scan']['running']);
    eq('never', $s['scan']['last_result']);
    eq(null, $s['scan']['last_scan_finished']);
    eq(['open' => 0, 'ignored' => 0, 'by_severity' => ['critical' => 0, 'high' => 0, 'medium' => 0, 'low' => 0]], $s['scan']['issues']);
    foreach ($s['blocked_attacks'] as $name => $counts) {
        eq(['last_24_hours' => 0, 'last_7_days' => 0, 'last_30_days' => 0], $counts, 'blocked_attacks.' . $name);
    }
    eq(false, $s['wordfence_central_connected']);
    // Wordfence hides user names by default: the tool says which hardening switches that covers, and it is true
    eq(['hide_rest_users', 'block_author_enumeration', 'hide_user_sitemap'], $s['same_as_apply_hardening']['enforced_by_wordfence']);
    eq(['hide_rest_users' => true, 'block_author_enumeration' => true, 'hide_user_sitemap' => true], \Divi5Mcp\Wp\Wordfence\Wordfence::enforcedHardening());
    eq(401, it_http('GET', '/wp-json/wp/v2/users')->status, 'Wordfence refuses the user list to logged-out visitors');
    eq(404, it_http('GET', '/?author=1')->status, 'and the author redirect');
    eq(404, it_http('GET', '/wp-sitemap-users-1.xml')->status, 'and the users sitemap');
    has(it_http('GET', '/')->raw, '<meta name="generator" content="WordPress', 'the version is still shown: other_hideWPVersion is off by default');
    $ids = array_column($s['problems'], 'id');
    foreach (['no_licence', 'firewall_learning', 'basic_protection'] as $id) {
        in_list($id, $ids, 'problems');
    }
    not_in_list('application_passwords_off', $ids);
    not_in_list('never_scanned', $ids, 'without a licence the missing scan is not a second problem');
    foreach ($s['problems'] as $problem) {
        in_list($problem['severity'], ['critical', 'warning', 'info']);
        ok($problem['fix'] !== '' && $problem['problem'] !== '', 'problem ' . $problem['id'] . ' has a text and a fix');
    }
    lacks($out->text, '@example.test', 'no e-mail address of a user');
    eq($s['alerts']['recipients_configured'], $s['alerts']['recipients'] !== []);

    $scan = ok_call('admin', 'get_wordfence_scan_status')->data;
    eq(true, $scan['active']);
    eq(false, $scan['running']);
    eq('never', $scan['last_result']);
    ok(is_array($scan['stages']) && isset($scan['stages']['malware']), 'the scan stages of the plugin are listed: ' . json_encode($scan['stages']));
    eq('premium', $scan['stages']['spam'], 'premium stages are marked as such on a free licence');

    $issues = ok_call('admin', 'list_wordfence_issues')->data;
    eq(0, $issues['total']);
    eq([], $issues['issues']);
    has($issues['not_supported'], 'needs the owner');
});

itwf('wordfence.settings_read_set_restore', function () {
    $start = ok_call('admin', 'get_wordfence_settings')->data;
    eq(true, $start['active']);
    eq('free', $start['licence']);
    eq(SettingsRules::GROUPS, array_keys($start['settings']));
    $listed = [];
    foreach ($start['settings'] as $group => $settings) {
        foreach ($settings as $key => $entry) {
            $listed[] = $key;
            ok(array_key_exists('value', $entry) && array_key_exists('recommended', $entry) && !array_key_exists('what', $entry), $group . '.' . $key . ': the short form has the value and the recommended value');
        }
    }
    eq(SettingsRules::keys(), $listed, 'every setting of the catalogue exists in the installed Wordfence');
    ok(strlen(json_encode($start)) < 12000, 'the short form stays small: ' . strlen(json_encode($start)) . ' bytes');
    // one group in full
    foreach (SettingsRules::GROUPS as $group) {
        $detail = ok_call('admin', 'get_wordfence_settings', ['group' => $group])->data;
        eq([$group], array_keys($detail['settings']));
        ok(!isset($detail['protection']), 'a settings group comes without the protection part');
        eq($start['state_hash'], $detail['state_hash']);
        eq(array_keys($start['settings'][$group]), array_keys($detail['settings'][$group]));
        foreach ($detail['settings'][$group] as $key => $entry) {
            foreach (['value', 'what', 'recommended', 'settable'] as $field) {
                ok(array_key_exists($field, $entry), $group . '.' . $key . ' has ' . $field);
            }
            ok(isset($entry['recommended']['reason']) && array_key_exists('value', $entry['recommended']), $group . '.' . $key . ' says why');
        }
    }
    $protection = ok_call('admin', 'get_wordfence_settings', ['group' => 'protection'])->data;
    ok(!isset($protection['settings']), 'the protection group comes without the ordinary settings');
    foreach ($protection['protection']['can_be_tightened'] as $key => $entry) {
        eq(['area', 'value', 'what', 'stricter_values', 'side_effect'], array_keys($entry), $key);
    }
    foreach (array_keys(ProtectionRules::OWNER_ONLY) as $key) {
        eq(['area', 'what', 'why'], array_keys($protection['protection']['owner_only'][$key]), $key . ' is explained, without a value');
    }
    err_call('admin', 'get_wordfence_settings', ['group' => 'everything'], '"group" must be one of');
    eq(ProtectionRules::tightenKeys(), array_keys($start['protection']['can_be_tightened']));
    foreach ($start['protection']['can_be_tightened'] as $key => $entry) {
        ok($entry['value'] !== null, 'the current value of ' . $key . ' can be read');
    }
    eq('learning-mode', $start['protection']['can_be_tightened']['wafStatus']['value']);
    eq(['enabled'], $start['protection']['can_be_tightened']['wafStatus']['stricter_values']);
    eq(20, $start['protection']['can_be_tightened']['loginSec_maxFailures']['value']);
    eq('DISABLED', $start['protection']['can_be_tightened']['maxGlobalRequests']['value']);
    eq(array_keys(ProtectionRules::OWNER_ONLY), $start['protection']['owner_only'], 'the owner-only settings are named, without values');
    // the plugin's own defaults, read through the tool
    eq('standard', $start['settings']['scan']['scanType']['value']);
    eq(1, $start['settings']['scan']['scansEnabled_malware']['value']);
    eq(true, $start['settings']['scan']['scansEnabled_malware']['used_by_current_scan_type']);
    eq(false, $start['settings']['scan']['scansEnabled_themes']['used_by_current_scan_type']);
    eq(false, $start['settings']['schedule']['schedMode']['settable'], 'manual scheduling is Premium');
    eq(5, $start['settings']['alerts']['alert_maxHourly']['value']);
    eq(25, $start['settings']['alerts']['alertOn_severityLevel']['value']);
    eq('weekly', $start['settings']['alerts']['email_summary_interval']['value']);
    eq(0, $start['settings']['live_traffic']['liveTrafficEnabled']['value']);
    eq(16, strlen($start['state_hash']));
    eq([], $start['snapshots']);
    $initial = itwf_values($start);
    $hash = $start['state_hash'];

    $changes = ['alertOn_update' => true, 'alert_maxHourly' => 7, 'alertOn_severityLevel' => 75, 'email_summary_interval' => 'daily', 'liveTraf_maxAge' => 14, 'scanType' => 'custom', 'scansEnabled_themes' => true, 'scansEnabled_passwds' => false, 'showAdminBarMenu' => false];

    // dry run: a plan, nothing written
    $dry = ok_call('admin', 'set_wordfence_settings', ['changes' => $changes, 'dry_run' => true])->data;
    eq(true, $dry['dry_run']);
    eq(array_keys($changes), array_keys($dry['will_change']));
    eq(['from' => 5, 'to' => 7], $dry['will_change']['alert_maxHourly']);
    has(implode(' ', $dry['warnings']), 'scanType custom');
    has(implode(' ', $dry['warnings']), 'scansEnabled_passwds off');
    eq($hash, $dry['state_hash']);
    eq('5', (string) itwf_raw('alert_maxHourly'), 'the dry run wrote nothing');
    eq(false, get_option('divi5_mcp_wordfence_snapshots', false), 'and stored no snapshot');

    // guards
    err_call('admin', 'set_wordfence_settings', ['changes' => $changes], 'expected_state_hash');
    err_call('admin', 'set_wordfence_settings', ['changes' => $changes, 'expected_state_hash' => 'stale00000000000'], 'changed since you read them');
    err_call('admin', 'set_wordfence_settings', ['changes' => $changes, 'dry_run' => 'yes'], 'must be true or false');
    err_call('admin', 'set_wordfence_settings', ['changes' => $changes, 'force' => true, 'dry_run' => true], 'Unknown argument "force"');
    err_call('admin', 'set_wordfence_settings', ['changes' => ['scansEnabled_themes' => true], 'expected_state_hash' => $hash], 'only used when scanType is "custom"');
    err_call('admin', 'set_wordfence_settings', ['changes' => ['schedMode' => 'manual'], 'expected_state_hash' => $hash], 'needs a Wordfence Premium licence');
    err_call('admin', 'set_wordfence_settings', ['changes' => ['notification_promotions' => false], 'expected_state_hash' => $hash], 'needs a Wordfence Premium licence');
    err_call('admin', 'set_wordfence_settings', ['changes' => ['scheduledScansEnabled' => false], 'expected_state_hash' => $hash], 'cannot be switched off through the MCP');
    err_call('admin', 'set_wordfence_settings', ['changes' => ['alertOn_wafDeactivated' => false], 'expected_state_hash' => $hash], 'cannot be switched off through the MCP');
    err_call('admin', 'set_wordfence_settings', ['changes' => ['wafAlertInterval' => 60], 'expected_state_hash' => $hash], 'whole number from 600');
    err_call('admin', 'set_wordfence_settings', ['changes' => ['scanType' => 'quick'], 'expected_state_hash' => $hash], 'must be one of');
    err_call('admin', 'set_wordfence_settings', ['changes' => ['made_up' => 1], 'expected_state_hash' => $hash], 'Unknown Wordfence setting');
    err_call('editor', 'set_wordfence_settings', ['changes' => $changes, 'dry_run' => true]);
    eq($hash, ok_call('admin', 'get_wordfence_settings')->data['state_hash'], 'refused calls changed nothing');

    // apply, through the plugin's own save routine
    $set = ok_call('admin', 'set_wordfence_settings', ['changes' => $changes, 'expected_state_hash' => $hash])->data;
    eq([], array_keys((array) $set['failed']), 'nothing failed: ' . json_encode($set['failed']));
    foreach (array_keys($changes) as $key) {
        eq(true, $set['verified'][$key], $key . ' verified');
    }
    eq(0, $set['snapshot_index']);
    eq('1', (string) itwf_raw('alertOn_update'));
    eq('7', (string) itwf_raw('alert_maxHourly'));
    eq('75', (string) itwf_raw('alertOn_severityLevel'));
    eq('daily', (string) itwf_raw('email_summary_interval'));
    eq('14', (string) itwf_raw('liveTraf_maxAge'));
    eq('custom', (string) itwf_raw('scanType'));
    eq('1', (string) itwf_raw('scansEnabled_themes'));
    eq('0', (string) itwf_raw('scansEnabled_passwds'));
    eq('0', (string) itwf_raw('showAdminBarMenu'));
    $after = ok_call('admin', 'get_wordfence_settings')->data;
    eq($set['state_hash'], $after['state_hash'], 'state_hash of the answer is the current one');
    eq(true, $after['settings']['scan']['scansEnabled_themes']['used_by_current_scan_type'], 'the plugin itself now runs the theme check');
    eq(false, $after['settings']['scan']['scansEnabled_passwds']['used_by_current_scan_type']);
    eq(1, count($after['snapshots']));
    eq('set_wordfence_settings', $after['snapshots'][0]['source']);
    ok(!array_key_exists('user_login', $after['snapshots'][0]), 'snapshots name no user');
    eq('custom', ok_call('admin', 'get_wordfence_status')->data['scan']['type']);
    // a second change on top: only scan checks, now that the type is custom
    $second = ok_call('admin', 'set_wordfence_settings', ['changes' => ['scansEnabled_plugins' => true, 'alertOn_update' => true], 'expected_state_hash' => $after['state_hash']])->data;
    eq(['alertOn_update'], $second['already_set']);
    eq(true, $second['verified']['scansEnabled_plugins']);
    $same = ok_call('admin', 'set_wordfence_settings', ['changes' => ['alertOn_update' => true], 'expected_state_hash' => $second['state_hash']])->data;
    has($same['note'], 'Nothing to do');

    // restore the oldest snapshot: everything back to the start
    err_call('admin', 'restore_wordfence_settings', ['index' => 9, 'dry_run' => true], 'No snapshot 9');
    err_call('admin', 'restore_wordfence_settings', ['index' => '0', 'dry_run' => true], 'must be a snapshot number');
    err_call('admin', 'restore_wordfence_settings', ['index' => 1], 'expected_state_hash');
    $plan = ok_call('admin', 'restore_wordfence_settings', ['index' => 1, 'dry_run' => true])->data;
    eq(true, $plan['dry_run']);
    eq(count($changes) + 1, count($plan['will_change']), 'the restore undoes both changes: ' . json_encode(array_keys($plan['will_change'])));
    eq(['from' => 7, 'to' => 5], $plan['will_change']['alert_maxHourly']);
    $restored = ok_call('admin', 'restore_wordfence_settings', ['index' => 1, 'expected_state_hash' => $second['state_hash']])->data;
    eq([], array_keys((array) $restored['failed']), 'restore: nothing failed: ' . json_encode($restored['failed']));
    eq(1, $restored['restoring_index']);
    $end = ok_call('admin', 'get_wordfence_settings')->data;
    eq($hash, $end['state_hash'], 'the settings are exactly as at the start');
    eq($initial, itwf_values($end));
    eq(3, count($end['snapshots']), 'the restore made a snapshot of its own');
    eq('restore_wordfence_settings 1', $end['snapshots'][0]['source']);
    eq('standard', (string) itwf_raw('scanType'));
    eq('5', (string) itwf_raw('alert_maxHourly'));
    eq('0', (string) itwf_raw('scansEnabled_plugins'));
    eq('1', (string) itwf_raw('showAdminBarMenu'));
});

itwf('wordfence.premium_only_settings_with_a_premium_flag', function () {
    // The stack has no Premium licence; the plugin's own "isPaid" flag is set to exercise the schedule settings.
    wfConfig::set('isPaid', 1);
    try {
        $read = ok_call('admin', 'get_wordfence_settings')->data;
        eq('premium', $read['licence']);
        ok(!isset($read['settings']['schedule']['schedMode']['settable']), 'no "not settable" mark with Premium');
        eq(true, ok_call('admin', 'get_wordfence_settings', ['group' => 'schedule'])->data['settings']['schedule']['schedMode']['settable']);
        err_call('admin', 'set_wordfence_settings', ['changes' => ['manualScanType' => 'custom'], 'expected_state_hash' => $read['state_hash']], 'must be one of');
        $hour = ((int) itwf_raw('schedStartHour') + 5) % 24;
        $set = ok_call('admin', 'set_wordfence_settings', ['changes' => ['schedMode' => 'manual', 'manualScanType' => 'twiceDaily', 'schedStartHour' => $hour], 'expected_state_hash' => $read['state_hash']])->data;
        eq(['schedMode' => true, 'manualScanType' => true, 'schedStartHour' => true], $set['verified']);
        eq('manual', (string) itwf_raw('schedMode'));
        eq('twiceDaily', (string) itwf_raw('manualScanType'));
        eq((string) $hour, (string) itwf_raw('schedStartHour'));
        eq('manual (twiceDaily)', ok_call('admin', 'get_wordfence_status')->data['scan']['schedule']);
        $back = ok_call('admin', 'restore_wordfence_settings', ['index' => 0, 'expected_state_hash' => $set['state_hash']])->data;
        eq([], array_keys((array) $back['failed']));
        eq('auto', (string) itwf_raw('schedMode'));
        // without the flag a snapshot with Premium values skips them instead of failing
        wfConfig::set('isPaid', 0);
        $skip = ok_call('admin', 'restore_wordfence_settings', ['index' => 0, 'dry_run' => true])->data;
        eq(['schedMode', 'manualScanType', 'schedStartHour'], array_keys((array) $skip['skipped']));
        eq([], array_keys((array) $skip['will_change']));
    } finally {
        wfConfig::set('isPaid', 0);
        wfConfig::save(['schedMode' => 'auto', 'manualScanType' => 'onceDaily']);
    }
    eq('automatic (Wordfence picks the times)', ok_call('admin', 'get_wordfence_status')->data['scan']['schedule']);
});

itwf('wordfence.not_offered_settings_are_refused', function () {
    $before = ok_call('admin', 'get_wordfence_settings')->data;
    $hash = $before['state_hash'];
    $rawBefore = [];
    foreach (array_keys(ProtectionRules::OWNER_ONLY) as $key) {
        $rawBefore[$key] = itwf_raw($key);
    }
    $firewallBefore = wfConfig::get('waf_status', false, false);

    // every owner-only setting and every other name for one: refused by the settings tool, with a real (not dry) call
    $names = array_merge(array_keys(ProtectionRules::OWNER_ONLY), array_keys(ProtectionRules::ALIASES), ['whitelistedServices.sucuri', 'require-2fa.administrator', 'recaptcha-secret']);
    foreach ($names as $name) {
        $name = (string) $name;
        $out = err_call('admin', 'set_wordfence_settings', ['changes' => [$name => true], 'expected_state_hash' => $hash], 'is not changed through the MCP');
        has($out->text, 'Refused, nothing was changed', $name);
        has($out->text, 'The owner does it in wp-admin > Wordfence', $name);
    }
    // values that would do real harm, for the ones that matter most
    foreach ([
        ['whitelisted' => '0.0.0.0/0'],
        ['alertEmails' => 'attacker@elsewhere.test'],
        ['apiKey' => str_repeat('ab', 64)],
        ['howGetIPs' => 'HTTP_X_FORWARDED_FOR'],
        ['loginSec_userBlacklist' => 'admin'],
        ['bannedURLs' => '/wp-json/*'],
        ['scan_exclude' => 'wp-content/*'],
        ['wafRules' => ['1' => false]],
        ['blockedTime' => 31536000],
        ['maxGlobalRequests_action' => 'block'],
        ['alertOn_update' => true, 'cbl_countries' => 'NL'],
    ] as $harmful) {
        err_call('admin', 'set_wordfence_settings', ['changes' => $harmful, 'expected_state_hash' => $hash], 'is not changed through the MCP');
    }
    // blocking settings are not ordinary settings: the settings tool sends them to the dangerous tool
    foreach (ProtectionRules::tightenKeys() as $key) {
        err_call('admin', 'set_wordfence_settings', ['changes' => [$key => true], 'expected_state_hash' => $hash], 'tighten_wordfence_protection');
    }
    // the dangerous tool refuses the same names before it issues a code (a sample; all of them in the unit tests)
    foreach (['loginSec_requireAdminTwoFactor', 'loginSec_disableApplicationPasswords', 'loginSec_lockInvalidUsers', 'whitelisted', 'bannedURLs', 'howGetIPs', 'alertEmails', 'apiKey', 'two_factor', 'block_ip', 'allowlist_ip', 'country_blocking', 'captcha', 'repair', 'delete_file', 'ignore_issue'] as $name) {
        $out = err_call('admin', 'tighten_wordfence_protection', ['changes' => [$name => true]], 'is not changed through the MCP');
        lacks($out->text, 'confirmation_code', $name . ': no code is issued');
    }
    // and every loosening, for each setting it can tighten
    $loosen = [
        'wafStatus' => 'disabled', 'loginSecurityEnabled' => false, 'loginSec_maxFailures' => 500, 'loginSec_maxForgotPasswd' => 500, 'loginSec_countFailMins' => 5,
        'loginSec_lockoutMins' => 5, 'loginSec_strongPasswds_enabled' => false, 'loginSec_breachPasswds_enabled' => false, 'loginSec_maskLoginErrors' => false,
        'loginSec_blockAdminReg' => false, 'loginSec_disableAuthorScan' => false, 'loginSec_disableOEmbedAuthor' => false, 'other_WFNet' => false,
        'firewallEnabled' => false, 'autoBlockScanners' => false, 'maxGlobalRequests' => 'DISABLED', 'maxRequestsCrawlers' => 'DISABLED', 'max404Crawlers' => 'DISABLED',
        'maxRequestsHumans' => 'DISABLED', 'max404Humans' => 'DISABLED', 'disableCodeExecutionUploads' => false, 'other_hideWPVersion' => false,
    ];
    foreach ($loosen as $key => $value) {
        $out = err_call('admin', 'tighten_wordfence_protection', ['changes' => [$key => $value]], 'would loosen protection or switch it off');
        lacks($out->text, 'confirmation_code', $key . ': no code is issued');
    }
    err_call('admin', 'tighten_wordfence_protection', ['changes' => ['loginSec_maxFailures' => 3]], 'must be one of');
    err_call('admin', 'tighten_wordfence_protection', ['changes' => ['maxGlobalRequests' => 30]], 'must be one of');
    err_call('admin', 'tighten_wordfence_protection', ['changes' => ['loginSec_lockoutMins' => 86400]], 'must be one of');
    err_call('admin', 'tighten_wordfence_protection', ['changes' => ['wafStatus' => 'enabled'], 'dry_run' => true], 'Unknown argument "dry_run"');
    err_call('admin', 'tighten_wordfence_protection', ['changes' => ['alertOn_update' => true]], 'set_wordfence_settings');
    err_call('editor', 'tighten_wordfence_protection', ['changes' => ['wafStatus' => 'enabled']]);

    // nothing moved
    $after = ok_call('admin', 'get_wordfence_settings')->data;
    eq($hash, $after['state_hash']);
    eq(itwf_values($before), itwf_values($after), 'no setting changed, the blocking ones included');
    foreach ($rawBefore as $key => $value) {
        eq($value, itwf_raw($key), 'owner-only option ' . $key . ' is untouched');
    }
    eq($firewallBefore, wfConfig::get('waf_status', false, false));
    eq(count($before['snapshots']), count($after['snapshots']), 'refused calls store no snapshot');
    eq([], $after['protection']['tightened_through_the_mcp']);
});

itwf('wordfence.tighten_needs_two_steps_and_cannot_be_undone', function () {
    $args = ['changes' => ['wafStatus' => 'enabled', 'loginSec_maxFailures' => 10, 'loginSec_lockoutMins' => 720, 'maxGlobalRequests' => 240, 'loginSecurityEnabled' => true]];
    try {
        // the first call is a preview only: nothing changes, in the plugin's table or in the firewall
        $only = ok_call('admin', 'tighten_wordfence_protection', $args)->data;
        eq(true, $only['requires_confirmation']);
        eq('20', (string) itwf_raw('loginSec_maxFailures'));
        eq('DISABLED', (string) itwf_raw('maxGlobalRequests'));
        eq('learning-mode', ok_call('admin', 'get_wordfence_status')->data['firewall']['status']);
        eq([], ok_call('admin', 'get_wordfence_settings')->data['protection']['tightened_through_the_mcp']);
        err_call('admin', 'tighten_wordfence_protection', $args + ['confirmation_code' => str_repeat('0', 32)], 'unknown, expired or already used');
        eq('20', (string) itwf_raw('loginSec_maxFailures'), 'a wrong code changes nothing');

        [$first, $second] = it24_confirm('admin', 'tighten_wordfence_protection', $args);
        $preview = $first->data['preview'];
        has($preview['summary'], 'cannot be undone through the MCP');
        eq(['wafStatus', 'loginSec_maxFailures', 'loginSec_lockoutMins', 'maxGlobalRequests'], array_keys($preview['will_change']));
        eq(['from' => 'learning-mode', 'to' => 'enabled'], $preview['will_change']['wafStatus']);
        eq(['from' => 'DISABLED', 'to' => 240], $preview['will_change']['maxGlobalRequests']);
        eq(['loginSecurityEnabled'], $preview['already_set']);
        eq(4, count($preview['side_effects']));
        has($preview['undo'], 'Only the owner can loosen these again');

        ok(!$second->isError, 'the confirmed call succeeds: ' . $second->text);
        $done = $second->data;
        eq(['wafStatus' => true, 'loginSec_maxFailures' => true, 'loginSec_lockoutMins' => true, 'maxGlobalRequests' => true], $done['verified']);
        eq([], array_keys((array) $done['failed']), json_encode($done['failed']));
        eq(['from' => 20, 'to' => 10], $done['changed']['loginSec_maxFailures']);
        // the plugin's own stores
        eq('10', (string) itwf_raw('loginSec_maxFailures'));
        eq('720', (string) itwf_raw('loginSec_lockoutMins'));
        eq('240', (string) itwf_raw('maxGlobalRequests'));
        eq('enabled', (string) wfConfig::get('waf_status', false, false), 'the plugin synced the firewall mode to its table');
        $status = ok_call('admin', 'get_wordfence_status')->data;
        eq('enabled', $status['firewall']['status'], 'the firewall itself reports enabled');
        eq(null, $status['firewall']['learning_mode_ends']);
        eq(10, $status['brute_force_protection']['lock_out_after_failed_logins']);
        eq(['per_minute' => 240, 'action' => 'throttle'], $status['rate_limiting_and_blocking']['limits']['anyone']);
        not_in_list('firewall_learning', array_column($status['problems'], 'id'));
        eq(200, it_http('GET', '/')->status, 'the front page still answers with the firewall enabled');

        $read = ok_call('admin', 'get_wordfence_settings')->data;
        eq('enabled', $read['protection']['can_be_tightened']['wafStatus']['value']);
        eq([], $read['protection']['can_be_tightened']['wafStatus']['stricter_values']);
        eq([120], $read['protection']['can_be_tightened']['maxGlobalRequests']['stricter_values']);
        eq(1, count($read['protection']['tightened_through_the_mcp']));
        eq(['from' => 'learning-mode', 'to' => 'enabled'], $read['protection']['tightened_through_the_mcp'][0]['changed']['wafStatus']);

        // no way back through the MCP
        err_call('admin', 'tighten_wordfence_protection', ['changes' => ['wafStatus' => 'learning-mode']], 'would loosen protection or switch it off');
        err_call('admin', 'tighten_wordfence_protection', ['changes' => ['loginSec_maxFailures' => 20]], 'would loosen protection or switch it off');
        err_call('admin', 'tighten_wordfence_protection', ['changes' => ['maxGlobalRequests' => 480]], 'would loosen protection or switch it off');
        err_call('admin', 'tighten_wordfence_protection', $args, 'Nothing to do');
        $plan = ok_call('admin', 'restore_wordfence_settings', ['index' => 0, 'dry_run' => true])->data;
        ok(!isset($plan['will_change']['wafStatus']) && !isset($plan['will_change']['loginSec_maxFailures']), 'restore_wordfence_settings does not touch the blocking settings');
        // a used code does not work twice, and a code for other arguments does not fit
        $again = ok_call('admin', 'tighten_wordfence_protection', ['changes' => ['maxGlobalRequests' => 120]]);
        err_call('admin', 'tighten_wordfence_protection', ['changes' => ['maxGlobalRequests' => 120, 'max404Humans' => 60], 'confirmation_code' => $again->data['confirmation_code']], 'arguments differ');
        eq('240', (string) itwf_raw('maxGlobalRequests'));
    } finally {
        // What only the owner can do: back to the values of a fresh install.
        itwf_owner_save(['wafStatus' => 'learning-mode', 'loginSec_maxFailures' => 20, 'loginSec_lockoutMins' => 240, 'maxGlobalRequests' => 'DISABLED']);
        delete_option('divi5_mcp_wordfence_tightened');
    }
    eq('20', (string) itwf_raw('loginSec_maxFailures'));
    eq('DISABLED', (string) itwf_raw('maxGlobalRequests'));
    eq('learning-mode', ok_call('admin', 'get_wordfence_status')->data['firewall']['status']);
});

itwf('wordfence.tighten_every_setting_against_the_real_plugin', function () {
    $fresh = [
        'wafStatus' => 'learning-mode', 'loginSecurityEnabled' => true, 'loginSec_maxFailures' => 20, 'loginSec_maxForgotPasswd' => 20, 'loginSec_countFailMins' => 240,
        'loginSec_lockoutMins' => 240, 'loginSec_strongPasswds_enabled' => true, 'loginSec_strongPasswds' => 'pubs', 'loginSec_breachPasswds_enabled' => true,
        'loginSec_breachPasswds' => 'admins', 'loginSec_maskLoginErrors' => true, 'loginSec_blockAdminReg' => true, 'loginSec_disableAuthorScan' => true,
        'loginSec_disableOEmbedAuthor' => false, 'other_WFNet' => true, 'firewallEnabled' => true, 'autoBlockScanners' => true, 'maxGlobalRequests' => 'DISABLED',
        'maxRequestsCrawlers' => 'DISABLED', 'max404Crawlers' => 'DISABLED', 'maxRequestsHumans' => 'DISABLED', 'max404Humans' => 'DISABLED',
        'disableCodeExecutionUploads' => false, 'other_hideWPVersion' => false,
    ];
    eq(ProtectionRules::tightenKeys(), array_keys($fresh), 'the scenario covers every setting the tool can tighten');
    $start = ok_call('admin', 'get_wordfence_settings')->data['protection']['can_be_tightened'];
    foreach ($fresh as $key => $value) {
        eq(is_bool($value) ? (int) $value : $value, $start[$key]['value'], $key . ' has the value of a fresh install');
    }
    $loose = [
        'wafStatus' => 'disabled', 'loginSecurityEnabled' => false, 'loginSec_maxFailures' => 500, 'loginSec_maxForgotPasswd' => 500, 'loginSec_countFailMins' => 5,
        'loginSec_lockoutMins' => 5, 'loginSec_strongPasswds_enabled' => false, 'loginSec_strongPasswds' => 'pubs', 'loginSec_breachPasswds_enabled' => false,
        'loginSec_breachPasswds' => 'admins', 'loginSec_maskLoginErrors' => false, 'loginSec_blockAdminReg' => false, 'loginSec_disableAuthorScan' => false,
        'loginSec_disableOEmbedAuthor' => false, 'other_WFNet' => false, 'firewallEnabled' => false, 'autoBlockScanners' => false, 'maxGlobalRequests' => 'DISABLED',
        'maxRequestsCrawlers' => 'DISABLED', 'max404Crawlers' => 'DISABLED', 'maxRequestsHumans' => 'DISABLED', 'max404Humans' => 'DISABLED',
        'disableCodeExecutionUploads' => false, 'other_hideWPVersion' => false,
    ];
    $strict = [
        'wafStatus' => 'enabled', 'loginSecurityEnabled' => true, 'loginSec_maxFailures' => 5, 'loginSec_maxForgotPasswd' => 5, 'loginSec_countFailMins' => 1440,
        'loginSec_lockoutMins' => 1440, 'loginSec_strongPasswds_enabled' => true, 'loginSec_strongPasswds' => 'all', 'loginSec_breachPasswds_enabled' => true,
        'loginSec_breachPasswds' => 'pubs', 'loginSec_maskLoginErrors' => true, 'loginSec_blockAdminReg' => true, 'loginSec_disableAuthorScan' => true,
        'loginSec_disableOEmbedAuthor' => true, 'other_WFNet' => true, 'firewallEnabled' => true, 'autoBlockScanners' => true, 'maxGlobalRequests' => 120,
        'maxRequestsCrawlers' => 120, 'max404Crawlers' => 60, 'maxRequestsHumans' => 120, 'max404Humans' => 60,
        'disableCodeExecutionUploads' => true, 'other_hideWPVersion' => true,
    ];
    $uploadsHtaccess = wp_upload_dir()['basedir'] . '/.htaccess';
    $htaccessBefore = is_file($uploadsHtaccess) ? (string) file_get_contents($uploadsHtaccess) : null;
    $readme = is_file(ABSPATH . 'readme.html');
    // The owner made everything as loose as Wordfence allows.
    itwf_owner_save($loose);
    try {
        $loosened = ok_call('admin', 'get_wordfence_status')->data;
        eq('disabled', $loosened['firewall']['status']);
        eq(false, $loosened['brute_force_protection']['enabled']);
        eq(false, $loosened['rate_limiting_and_blocking']['enabled']);
        foreach (['firewall_disabled', 'brute_force_off'] as $id) {
            in_list($id, array_column($loosened['problems'], 'id'));
        }
        eq([], $loosened['same_as_apply_hardening']['enforced_by_wordfence']);
        eq(200, it_http('GET', '/wp-json/wp/v2/users')->status, 'with the Wordfence switch off the user list is public again');

        // one call tightens all of it to the strictest value the MCP offers
        [$first, $second] = it24_confirm('admin', 'tighten_wordfence_protection', ['changes' => $strict]);
        eq(array_keys($strict), array_keys($first->data['preview']['will_change']));
        eq(count($strict), count($first->data['preview']['side_effects']));
        ok(!$second->isError, 'the confirmed call succeeds: ' . $second->text);
        eq([], array_keys((array) $second->data['failed']), 'nothing failed: ' . json_encode($second->data['failed']));
        foreach (array_keys($strict) as $key) {
            eq(true, $second->data['verified'][$key], $key . ' verified');
        }
        $after = ok_call('admin', 'get_wordfence_settings')->data['protection']['can_be_tightened'];
        foreach ($strict as $key => $value) {
            eq(is_bool($value) ? 1 : $value, $after[$key]['value'], $key . ' reads back as the strict value');
            eq([], $after[$key]['stricter_values'], $key . ' cannot be tightened further through the MCP');
        }
        // the plugin acted on it
        $status = ok_call('admin', 'get_wordfence_status')->data;
        eq('enabled', $status['firewall']['status']);
        eq(true, $status['brute_force_protection']['enabled']);
        eq(5, $status['brute_force_protection']['lock_out_after_failed_logins']);
        eq(1440, $status['brute_force_protection']['lockout_minutes']);
        eq('all', $status['brute_force_protection']['strong_passwords']);
        eq('pubs', $status['brute_force_protection']['breached_passwords_refused']);
        eq(['per_minute' => 60, 'action' => 'throttle'], $status['rate_limiting_and_blocking']['limits']['human_not_found']);
        eq(['hide_rest_users', 'block_author_enumeration', 'hide_user_sitemap', 'hide_version'], $status['same_as_apply_hardening']['enforced_by_wordfence']);
        eq(401, it_http('GET', '/wp-json/wp/v2/users')->status, 'the user list is closed to logged-out visitors again');
        $home = it_http('GET', '/');
        eq(200, $home->status);
        lacks($home->raw, '<meta name="generator" content="WordPress', 'the WordPress version is hidden');
        clearstatcache();
        has((string) file_get_contents($uploadsHtaccess), 'Wordfence code execution protection', 'the plugin wrote its rule to the uploads folder');
        if ($readme) {
            ok(!is_file(ABSPATH . 'readme.html'), 'the plugin renamed readme.html');
        }
    } finally {
        itwf_owner_save($fresh);
        delete_option('divi5_mcp_wordfence_tightened');
    }
    $end = ok_call('admin', 'get_wordfence_settings')->data['protection']['can_be_tightened'];
    foreach ($fresh as $key => $value) {
        eq(is_bool($value) ? (int) $value : $value, $end[$key]['value'], $key . ' is back at the value of a fresh install');
    }
    clearstatcache();
    eq($htaccessBefore, is_file($uploadsHtaccess) ? (string) file_get_contents($uploadsHtaccess) : null, 'the uploads .htaccess is as before');
    eq($readme, is_file(ABSPATH . 'readme.html'), 'readme.html is back');
});

itwf('wordfence.secrets_and_personal_data_never_returned', function () {
    global $wpdb;
    $key = str_repeat('c0ffee11', 16);
    $secrets = [
        $key, 'owner.secret', 'it-wf-mail.test', 'second.person', '198.51.100.77', '2001:db8::77', '203.0.113.99', '192.0.2.55', '198.51.100.88', '198.51.100.89',
        'itblockeduser', 'itfaileduser', 'it-secret-ban', 'itwf-captcha-secret', 'itwf-captcha-site', 'itwf block reason', 'it-bypass-token',
    ];
    $keep = [];
    foreach (['apiKey', 'alertEmails', 'whitelisted', 'bannedURLs', 'loginSec_userBlacklist', 'liveTraf_ignoreIPs', 'liveTraf_ignoreUA', 'howGetIPs_trusted_proxies', 'cbl_bypassRedirURL', 'lastScanCompleted'] as $name) {
        $keep[$name] = itwf_raw($name);
    }
    $blocks = wfBlock::blocksTable();
    $log = wfDB::networkTable('wfBlockedIPLog');
    $logins = wfDB::networkTable('wfLogins');
    $captcha = \WordfenceLS\Controller_Settings::shared();
    try {
        // through the plugin's own config class
        wfConfig::set('apiKey', $key);
        wfConfig::set('alertEmails', 'owner.secret@it-wf-mail.test,second.person@it-wf-mail.test');
        wfConfig::set('whitelisted', '198.51.100.77,2001:db8::77');
        wfConfig::set('bannedURLs', '/it-secret-ban,/it-secret-ban-2/*');
        wfConfig::set('loginSec_userBlacklist', "itblockeduser\nroot\ntest");
        wfConfig::set('liveTraf_ignoreIPs', '203.0.113.99');
        wfConfig::set('liveTraf_ignoreUA', 'itblockeduser-agent');
        wfConfig::set('howGetIPs_trusted_proxies', "192.0.2.55\n192.0.2.56");
        wfConfig::set('cbl_bypassRedirURL', '/it-bypass-token');
        wfConfig::set('lastScanCompleted', 'There was an error starting the scan at https://noc1.wordfence.com/v2.27/?k=' . $key . ' from 198.51.100.77 for owner.secret@it-wf-mail.test');
        $captcha->set('recaptcha-secret', 'itwf-captcha-secret', true);
        $captcha->set('recaptcha-site-key', 'itwf-captcha-site', true);
        // blocks, through the plugin's own model
        wfBlock::createIP('itwf block reason', '198.51.100.88', wfBlock::DURATION_FOREVER, time(), time(), 3, wfBlock::TYPE_IP_MANUAL);
        wfBlock::createLockout('itwf block reason for itfaileduser', '198.51.100.89', 3600, time(), time(), 1);
        // rows of the plugin's own logs (it writes them while handling attacks and logins)
        $day = (int) floor(time() / 86400);
        $wpdb->query($wpdb->prepare("INSERT INTO `{$log}` (IP, countryCode, blockCount, unixday, blockType) VALUES (UNHEX(%s), 'NL', 4, %d, 'brute'), (UNHEX(%s), 'NL', 2, %d, 'waf')", bin2hex(wfUtils::inet_pton('198.51.100.88')), $day, bin2hex(wfUtils::inet_pton('198.51.100.89')), $day));
        $wpdb->query($wpdb->prepare("INSERT INTO `{$logins}` (hitID, ctime, fail, action, username, userID, IP, UA) VALUES (0, %f, 1, 'loginFailInvalidUsername', 'itfaileduser', 0, UNHEX(%s), 'it')", microtime(true), bin2hex(wfUtils::inet_pton('198.51.100.89'))));

        $status = ok_call('admin', 'get_wordfence_status');
        $s = $status->data;
        // what the tool does say about them: yes/no, counts and masked addresses
        eq(true, $s['licence']['key_installed']);
        eq(true, $s['alerts']['recipients_configured']);
        eq(['o***@i***.test', 's***@i***.test'], $s['alerts']['recipients']);
        eq(2, $s['rate_limiting_and_blocking']['allowlisted_ip_addresses']);
        eq(2, $s['rate_limiting_and_blocking']['urls_that_block_at_once']);
        eq(2, $s['rate_limiting_and_blocking']['trusted_proxies']);
        eq(3, $s['brute_force_protection']['user_names_blocked_at_once']);
        eq(1, $s['rate_limiting_and_blocking']['active_blocks']['manual_ip']);
        eq(1, $s['rate_limiting_and_blocking']['active_blocks']['login_lockout']);
        eq(4, $s['blocked_attacks']['brute_force']['last_24_hours']);
        eq(2, $s['blocked_attacks']['firewall_and_rules']['last_7_days']);
        eq('failed', $s['scan']['last_result']);
        has($s['scan']['failure_message'], 'There was an error starting the scan at https://noc1.wordfence.com/v2.27/?[removed]');
        in_list('scan_failed', array_column($s['problems'], 'id'));
        not_in_list('no_licence', array_column($s['problems'], 'id'));
        not_in_list('no_alert_recipients', array_column($s['problems'], 'id'));

        $settings = ok_call('admin', 'get_wordfence_settings');
        $answers = [
            'get_wordfence_status' => $status->text,
            'get_wordfence_settings' => $settings->text,
            'get_wordfence_settings (protection)' => ok_call('admin', 'get_wordfence_settings', ['group' => 'protection'])->text,
            'get_wordfence_settings (alerts)' => ok_call('admin', 'get_wordfence_settings', ['group' => 'alerts'])->text,
            'get_wordfence_scan_status' => ok_call('admin', 'get_wordfence_scan_status')->text,
            'list_wordfence_issues' => ok_call('admin', 'list_wordfence_issues', ['status' => 'ignored'])->text,
            'set_wordfence_settings (dry run)' => ok_call('admin', 'set_wordfence_settings', ['changes' => ['alertOn_update' => true], 'dry_run' => true])->text,
            'set_wordfence_settings (refused)' => err_call('admin', 'set_wordfence_settings', ['changes' => ['alertEmails' => 'x@elsewhere.test'], 'dry_run' => true])->text,
            'tighten_wordfence_protection (preview)' => ok_call('admin', 'tighten_wordfence_protection', ['changes' => ['loginSec_maxFailures' => 10]])->text,
            'tighten_wordfence_protection (refused)' => err_call('admin', 'tighten_wordfence_protection', ['changes' => ['whitelisted' => '198.51.100.77']])->text,
        ];
        foreach ($answers as $tool => $text) {
            itwf_lacks_all($text, $secrets, $tool);
            lacks($text, '@example.test', $tool . ': no user e-mail address');
        }
    } finally {
        foreach ($keep as $name => $value) {
            wfConfig::set($name, $value === false ? '' : $value);
        }
        $captcha->set('recaptcha-secret', '', true);
        $captcha->set('recaptcha-site-key', '', true);
        $wpdb->query("DELETE FROM `{$blocks}` WHERE reason LIKE 'itwf block reason%'");
        $wpdb->query("DELETE FROM `{$log}` WHERE countryCode = 'NL' AND blockType IN ('brute', 'waf')");
        $wpdb->query("DELETE FROM `{$logins}` WHERE username = 'itfaileduser'");
    }
    eq(false, ok_call('admin', 'get_wordfence_status')->data['licence']['key_installed'], 'the fixtures are gone');
});

itwf('wordfence.issues_list_is_redacted_and_paged', function () {
    $issues = new wfIssues();
    $before = (int) $issues->getIssueCount();
    try {
        $issues->addIssue('file', wfIssues::SEVERITY_CRITICAL, 'itwf-file-p', 'itwf-file-c', 'File appears to be malicious or unsafe: ' . ABSPATH . 'wp-content/uploads/itwf/shell.php', 'itwf long text with <?php eval($_POST["itwf-payload"]); ?> and details', ['file' => 'wp-content/uploads/itwf/shell.php', 'realFile' => ABSPATH . 'wp-content/uploads/itwf/shell.php', 'canDelete' => true, 'canFix' => false, 'badURL' => 'http://itwf-evil.test/x']);
        $issues->addIssue('easyPassword', wfIssues::SEVERITY_CRITICAL, 'itwf-pass-p', 'itwf-pass-c', 'User "itwf.weakuser" with "administrator" access has an easy password.', 'itwf long text', ['ID' => 1, 'user_login' => 'itwf.weakuser', 'user_email' => 'itwf.weakuser@it-wf-mail.test', 'first_name' => 'Itwf', 'last_name' => 'Weakuser']);
        $issues->addIssue('suspiciousAdminUsers', wfIssues::SEVERITY_HIGH, 'itwf-admin-p', 'itwf-admin-c', 'An admin user with the username itwf_intruder was created outside of WordPress.', 'itwf long text', ['userID' => 99]);
        $issues->addIssue('wfPluginUpgrade', wfIssues::SEVERITY_MEDIUM, 'itwf-plugin-p', 'itwf-plugin-c', 'The Plugin "Itwf Example" needs an upgrade (1.0.0 -> 1.2.0).', 'itwf long text', ['Name' => 'Itwf Example', 'slug' => 'itwf-example']);
        $issues->addIssue('checkHowGetIPs', wfIssues::SEVERITY_HIGH, 'itwf-ips-p', 'itwf-ips-c', 'Unable to accurately detect IPs: test request came from 198.51.100.66 (reported to itwf.admin@it-wf-mail.test)', 'itwf long text', []);
        $issues->addIssue('knownfile', wfIssues::SEVERITY_LOW, 'itwf-known-p', 'itwf-known-c', 'Modified plugin file: wp-content/plugins/itwf-example/readme.txt', 'itwf long text', ['file' => 'wp-content/plugins/itwf-example/readme.txt', 'canFix' => true, 'canDelete' => false]);
        eq($before + 6, (int) $issues->getIssueCount(), 'the plugin stored the six fixtures');
        $ignoredId = null;
        foreach ($issues->getIssues(0, 100)['new'] as $row) {
            if ($row['type'] === 'knownfile') {
                $ignoredId = (int) $row['id'];
            }
        }
        $issues->updateIssue($ignoredId, 'ignoreC');

        $out = ok_call('admin', 'list_wordfence_issues');
        $d = $out->data;
        eq($before + 5, $d['total']);
        eq('open', $d['status']);
        $byType = [];
        foreach ($d['issues'] as $issue) {
            $byType[$issue['type']] = $issue;
            eq(['id', 'type', 'what', 'severity', 'status', 'description', 'path', 'first_seen', 'last_seen', 'recommended_action', 'wordfence_offers'], array_keys($issue));
        }
        eq(['critical', 'critical', 'high', 'high', 'medium'], array_slice(array_column($d['issues'], 'severity'), 0, 5), 'most severe first');
        eq('wp-content/uploads/itwf/shell.php', $byType['file']['path'], 'relative to the WordPress folder');
        eq('File appears to be malicious or unsafe: wp-content/uploads/itwf/shell.php', $byType['file']['description']);
        eq(['repair' => false, 'delete_file' => true], $byType['file']['wordfence_offers']);
        ok(preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d UTC$/', (string) $byType['file']['first_seen']) === 1, 'first_seen is a date');
        eq(null, $byType['easyPassword']['path']);
        has($byType['easyPassword']['description'], 'shown only in wp-admin > Wordfence > Scan');
        has($byType['suspiciousAdminUsers']['recommended_action'], 'owner');
        eq('The Plugin "Itwf Example" needs an upgrade (1.0.0 -> 1.2.0).', $byType['wfPluginUpgrade']['description']);
        has($byType['wfPluginUpgrade']['recommended_action'], 'update_plugin');
        eq('Unable to accurately detect IPs: test request came from [ip] (reported to i***@i***.test)', $byType['checkHowGetIPs']['description']);
        itwf_lacks_all($out->text, ['itwf.weakuser', 'Weakuser', 'itwf_intruder', 'it-wf-mail.test', '198.51.100.66', 'itwf-payload', 'eval(', 'itwf long text', 'itwf-evil.test', rtrim(ABSPATH, '/') . '/wp-content'], 'list_wordfence_issues');

        // filters and paging
        $critical = ok_call('admin', 'list_wordfence_issues', ['severity' => 'critical'])->data;
        eq(2, $critical['total']);
        $page2 = ok_call('admin', 'list_wordfence_issues', ['per_page' => 2, 'page' => 2])->data;
        eq(2, count($page2['issues']));
        eq((int) ceil(($before + 5) / 2), $page2['pages']);
        eq(['high', 'high'], array_column($page2['issues'], 'severity'));
        eq([], ok_call('admin', 'list_wordfence_issues', ['per_page' => 2, 'page' => 99])->data['issues']);
        $ignored = ok_call('admin', 'list_wordfence_issues', ['status' => 'ignored'])->data;
        eq(1, $ignored['total']);
        eq('ignored', $ignored['issues'][0]['status']);
        eq('wp-content/plugins/itwf-example/readme.txt', $ignored['issues'][0]['path']);
        eq(['repair' => true, 'delete_file' => false], $ignored['issues'][0]['wordfence_offers']);
        err_call('admin', 'list_wordfence_issues', ['per_page' => 500], 'from 1 to 50');
        err_call('admin', 'list_wordfence_issues', ['status' => 'all'], '"status" must be');
        err_call('admin', 'list_wordfence_issues', ['repair' => 7], 'Unknown argument "repair"');
        err_call('editor', 'list_wordfence_issues', []);

        $status = ok_call('admin', 'get_wordfence_status')->data;
        eq(['open' => $before + 5, 'ignored' => 1, 'by_severity' => ['critical' => 2, 'high' => 2, 'medium' => 1, 'low' => 0]], $status['scan']['issues']);
        in_list('open_issues', array_column($status['problems'], 'id'));
        // the issues are still there: nothing was repaired, deleted or ignored by listing them
        eq($before + 5, (int) $issues->getIssueCount());
    } finally {
        global $wpdb;
        $table = $issues->getIssuesTable();
        $wpdb->query("DELETE FROM `{$table}` WHERE longMsg LIKE 'itwf long text%'");
    }
    eq(0, ok_call('admin', 'list_wordfence_issues')->data['total'] - $before, 'the fixtures are gone');
});

itwf('wordfence.scan_start', function () {
    $key = str_repeat('5ca11ab1', 16);
    $keep = ['apiKey' => itwf_raw('apiKey'), 'lastScanCompleted' => itwf_raw('lastScanCompleted'), 'lastScanFailureType' => itwf_raw('lastScanFailureType')];
    try {
        // no licence: refused, nothing started
        err_call('admin', 'start_wordfence_scan', [], 'no licence is installed');
        err_call('admin', 'start_wordfence_scan', ['scan_type' => 'quick'], 'Unknown argument "scan_type"');
        err_call('editor', 'start_wordfence_scan', []);
        eq(false, (bool) itwf_raw('wf_scanRunning'));
        eq(false, (bool) itwf_raw('scanStartAttempt'));

        // a licence key, as the plugin stores it (a made-up one: the Wordfence servers are never called in this phase)
        wfConfig::set('apiKey', $key);

        // a scan is running: nothing is started
        wfConfig::set('wf_scanRunning', time());
        $busy = ok_call('admin', 'start_wordfence_scan');
        eq(false, $busy->data['started']);
        eq(true, $busy->data['already_running']);
        eq(true, $busy->data['status']['running']);
        eq('running', $busy->data['status']['last_result']);
        eq(true, ok_call('admin', 'get_wordfence_scan_status')->data['running']);
        eq(true, ok_call('admin', 'get_wordfence_status')->data['scan']['running']);
        eq(false, (bool) itwf_raw('scanStartAttempt'), 'no second start was requested');
        wfConfig::set('wf_scanRunning', '');

        // a real start: the plugin tests its own admin-ajax address and starts its scan request
        $runsBefore = (int) itwf_raw('totalScansRun');
        $start = ok_call('admin', 'start_wordfence_scan');
        eq(true, $start->data['started']);
        eq(false, $start->data['already_running']);
        eq($runsBefore + 1, (int) itwf_raw('totalScansRun'), 'the plugin counted a scan start');
        eq('1', (string) itwf_raw('scanAjaxTestSuccessful'), 'the plugin reached its own admin-ajax.php, so it started the scan locally');
        lacks($start->text, $key);
        // The scan process then asks the Wordfence servers, which this phase blocks: the scan ends as failed, and the
        // status tool says why. A scan that runs to the end needs a real licence and the network: not exercised here.
        $state = null;
        for ($i = 0; $i < 30; $i++) {
            $state = ok_call('admin', 'get_wordfence_scan_status');
            if ($state->data['last_result'] === 'failed' && $state->data['running'] === false) {
                break;
            }
            sleep(1);
        }
        eq('failed', $state->data['last_result'], 'the scan process ran and reported its failure: ' . $state->text);
        eq('The Wordfence servers could not be reached.', $state->data['failure']);
        has($state->data['failure_message'], 'There was an error connecting to the Wordfence scanning servers');
        ok(preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d UTC$/', (string) $state->data['last_activity']) === 1 || $state->data['last_activity'] === null, 'last_activity is a date or null');
        lacks($state->text, $key);
        eq('apifailed', (string) itwf_raw('lastScanFailureType'), 'the plugin recorded the failure itself');
        $status = ok_call('admin', 'get_wordfence_status');
        in_list('scan_failed', array_column($status->data['problems'], 'id'));
        lacks($status->text, $key);
    } finally {
        wfUtils::clearScanLock();
        wfConfig::remove('scanStartAttempt');
        foreach ($keep as $name => $value) {
            wfConfig::set($name, $value === false ? '' : $value);
        }
    }
    eq('never', ok_call('admin', 'get_wordfence_scan_status')->data['last_result'], 'back to the state of a fresh install');
});

// Wordfence writes its own lines to the debug log; nothing in it may come from divi5-mcp.
itwf('wordfence.debuglog_nothing_from_divi5_mcp', function () {
    $log = WP_CONTENT_DIR . '/debug.log';
    $lines = is_file($log) ? array_values(array_filter(explode("\n", (string) file_get_contents($log)))) : [];
    $ours = array_values(array_filter($lines, function ($line) {
        return stripos($line, 'divi5-mcp') !== false || stripos($line, 'divi5mcp') !== false || stripos($line, 'Divi5Mcp') !== false;
    }));
    eq([], $ours, 'debug.log lines that mention divi5-mcp');
    if ($lines) {
        echo '         (info) ' . count($lines) . " debug.log line(s) from other code, for example:\n";
        foreach (array_slice($lines, 0, 5) as $line) {
            echo '           ' . substr($line, 0, 220) . "\n";
        }
    }
});
