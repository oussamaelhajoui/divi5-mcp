<?php
// The REAL WP Mail SMTP (wp-mail-smtp) from wordpress.org, in phase "wpmailsmtp" (phases/wpmailsmtp.sh installs it).
// E-mail never leaves the container: mu-plugins/it-mail-activitylog.php answers wp_mail() itself (option
// it_mail_capture). The same mu-plugin defines the WPMS_* constants when the option it_wpms_constants is "on".

function it41(string $name, callable $body): void
{
    scenario($name, $body, ['phase' => 'wpmailsmtp']);
}

/** The plugin's stored option, read fresh from the database. */
function it41_option(): array
{
    wp_cache_flush();
    $stored = get_option('wp_mail_smtp', []);
    return is_array($stored) ? $stored : [];
}

function it41_store(array $option): void
{
    update_option('wp_mail_smtp', $option, 'no');
    wp_cache_flush();
}

/** Stores an SMTP password the way the plugin does (encrypted with its own key). */
function it41_with_password(array $option, string $password): array
{
    $option['smtp']['pass'] = \WPMailSMTP\Helpers\Crypto::encrypt($password);
    return $option;
}

/** The stored SMTP password, decrypted with the plugin's own code. */
function it41_password(): string
{
    $option = it41_option();
    $stored = isset($option['smtp']['pass']) ? (string) $option['smtp']['pass'] : '';
    return $stored === '' ? '' : (string) \WPMailSMTP\Helpers\Crypto::decrypt($stored);
}

function it41_problem_ids(array $read): array
{
    return array_column($read['problems'], 'id');
}

// Phase main: WP Mail SMTP is not installed; the tools are listed, say so and how to get it, never fatal.
scenario('wpmailsmtp_absent.tools_explain', function () {
    $names = tool_names('admin');
    foreach (['get_mail_settings', 'set_mail_settings', 'restore_mail_settings', 'send_test_email'] as $tool) {
        in_list($tool, $names);
        not_in_list($tool, tool_names('editor'), 'needs manage_options');
    }
    $read = ok_call('admin', 'get_mail_settings')->data;
    eq(false, $read['active']);
    has($read['note'], 'install_plugin {"slug": "wp-mail-smtp"}');
    err_call('admin', 'set_mail_settings', ['changes' => ['from_name' => 'X'], 'dry_run' => true], 'is not active on this site');
    err_call('admin', 'restore_mail_settings', ['index' => 0], 'is not active on this site');
    $test = err_call('admin', 'send_test_email', ['recipient' => 'admin_email'], 'is not active on this site');
    ok(strpos($test->text, 'confirmation_code') === false, 'no confirmation code is issued without the plugin');
    $guide = ok_call('admin', 'get_authoring_guide')->text;
    ok(strpos($guide, "\n- mail: ") === false, 'the mail topic is only listed while WP Mail SMTP is active');
});

it41('wpmailsmtp.read_fresh_install', function () {
    @unlink(WP_CONTENT_DIR . '/debug.log'); // lines from installing and activating the plugin are not ours
    in_list('get_mail_settings', tool_names('admin'));
    not_in_list('get_mail_settings', tool_names('editor'), 'needs manage_options');
    $out = ok_call('admin', 'get_mail_settings');
    $s = $out->data;
    eq(true, $s['active']);
    ok(preg_match('/^\d+\.\d+/', $s['version']) === 1, 'version: ' . $s['version']);
    eq(false, $s['pro']);
    eq('mail', $s['mailer']['slug']);
    eq(true, $s['mailer']['completely_configured'], 'the plugin says the default mailer needs nothing');
    eq('admin@example.test', $s['from']['email'], 'activation stores the admin address as from address');
    eq('example.test', $s['from']['domain']);
    eq(false, $s['from']['domain_matches_site'], 'the stack runs on localhost');
    eq(true, $s['from']['force_email']);
    eq(false, $s['from']['force_name']);
    eq(true, $s['from']['return_path']);
    eq(['configured' => false], $s['smtp']['password']);
    eq(false, $s['smtp']['used']);
    eq('none', $s['smtp']['encryption']);
    eq(true, $s['smtp']['authentication']);
    eq(false, $s['constants']['enabled']);
    eq([], $s['constants']['locked_settings']);
    eq(false, $s['do_not_send']);
    eq(null, $s['domain_check'], 'no DNS check stored on a fresh install');
    eq(null, $s['last_error']);
    eq(['available' => false, 'enabled' => false], ['available' => $s['email_log']['available'], 'enabled' => $s['email_log']['enabled']]);
    ok(array_key_exists('sent_total', $s['counts']) && array_key_exists('error_events_per_day', $s['counts']), 'counts are present');
    $ids = it41_problem_ids($s);
    in_list('default_php_mailer', $ids);
    in_list('from_domain_differs', $ids);
    not_in_list('no_dns_check_result', $ids, 'the default mailer has no sending service to check');
    foreach ($s['problems'] as $problem) {
        ok($problem['fix'] !== '', $problem['id'] . ' has a fix');
    }
    eq(array_keys($s['settings']), ['from_email', 'from_name', 'from_email_force', 'from_name_force', 'return_path', 'smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_auto_tls', 'smtp_auth', 'smtp_user']);
    foreach ($s['settings'] as $key => $entry) {
        foreach (['value', 'what', 'recommended', 'settable'] as $field) {
            ok(array_key_exists($field, $entry), $key . ' has ' . $field);
        }
        eq(true, $entry['settable'], $key);
    }
    has($s['not_settable']['mailer'], 'left to the owner');
    eq(16, strlen($s['state_hash']));
    eq([], $s['snapshots']);

    $guide = ok_call('admin', 'get_authoring_guide')->text;
    has($guide, "\n- mail: ");
    $topic = ok_call('admin', 'get_authoring_guide', ['topic' => 'mail'])->text;
    has($topic, 'send_test_email');
    has($topic, 'Secrets stay with the owner');
});

it41('wpmailsmtp.set_dry_run_guards_apply_restore', function () {
    $initial = it41_option();
    delete_option('divi5_mcp_mail_snapshots');
    try {
        $start = ok_call('admin', 'get_mail_settings')->data;
        $hash = $start['state_hash'];

        // dry run: a plan, nothing written
        $dry = ok_call('admin', 'set_mail_settings', ['changes' => ['from_name' => 'IT41 Sender', 'smtp_port' => 587], 'dry_run' => true])->data;
        eq(true, $dry['dry_run']);
        eq('IT41 Sender', $dry['will_change']['from_name']['to']);
        eq(587, $dry['will_change']['smtp_port']['to']);
        eq($hash, $dry['state_hash']);
        eq($initial, it41_option(), 'the dry run wrote nothing');

        // guards
        err_call('admin', 'set_mail_settings', ['changes' => ['from_name' => 'X']], 'expected_state_hash');
        err_call('admin', 'set_mail_settings', ['changes' => ['from_name' => 'X'], 'expected_state_hash' => 'stale00000000000'], 'changed since you read them');
        err_call('admin', 'set_mail_settings', ['changes' => ['colour' => 'red'], 'dry_run' => true], 'Unknown setting "colour"');
        err_call('admin', 'set_mail_settings', ['changes' => ['mailer' => 'smtp'], 'expected_state_hash' => $hash], 'Switching the mailer');
        foreach (['smtp_pass', 'pass', 'password', 'api_key', 'client_secret', 'license_key'] as $secret) {
            $refused = err_call('admin', 'set_mail_settings', ['changes' => [$secret => 'It41-Should-Not-Be-Stored'], 'expected_state_hash' => $hash], 'is a secret');
            has($refused->text, 'WP Mail SMTP > Settings');
            lacks($refused->text, 'It41-Should-Not-Be-Stored');
        }
        err_call('admin', 'set_mail_settings', ['changes' => ['from_email_force' => 'yes'], 'dry_run' => true], 'true or false');
        err_call('admin', 'set_mail_settings', ['changes' => ['from_email' => 'Jan <jan@example.test>'], 'dry_run' => true], 'one valid e-mail address');
        err_call('admin', 'set_mail_settings', ['changes' => ['from_name' => "A\r\nBcc: x@example.test"], 'dry_run' => true], 'line breaks');
        err_call('admin', 'set_mail_settings', ['changes' => ['smtp_host' => 'https://smtp.example.test'], 'dry_run' => true], 'server name');
        err_call('admin', 'set_mail_settings', ['changes' => ['smtp_port' => 0], 'dry_run' => true], '1 to 65535');
        err_call('admin', 'set_mail_settings', ['changes' => ['smtp_encryption' => 'starttls'], 'dry_run' => true], 'none, ssl, tls');
        err_call('admin', 'set_mail_settings', ['changes' => ['from_name' => 'X'], 'dry_run' => 'yes'], 'must be true or false');
        err_call('admin', 'set_mail_settings', ['changes' => ['from_name' => 'X'], 'turbo' => true, 'dry_run' => true], 'Unknown argument "turbo"');
        err_call('editor', 'set_mail_settings', ['changes' => ['from_name' => 'X'], 'dry_run' => true]);
        eq($initial, it41_option(), 'refused calls wrote nothing');
        lacks((string) json_encode(it41_option()), 'It41-Should-Not-Be-Stored');

        // apply
        $changes = ['from_name' => 'IT41  Sender', 'from_email' => 'it41@example.test', 'from_name_force' => true, 'return_path' => false, 'smtp_host' => 'SMTP.example.test', 'smtp_port' => 587, 'smtp_encryption' => 'tls', 'smtp_auto_tls' => false, 'smtp_user' => 'it41-user'];
        $set = ok_call('admin', 'set_mail_settings', ['changes' => $changes, 'expected_state_hash' => $hash])->data;
        eq(false, $set['dry_run']);
        foreach (array_keys($changes) as $key) {
            eq(true, $set['verified'][$key] ?? null, $key . ' verified');
        }
        eq(0, $set['snapshot_index']);
        has(implode(' ', $set['warnings']), 'the active mailer is "mail"');
        has(implode(' ', $set['warnings']), 'another domain than the site');
        has(implode(' ', $set['warnings']), 'the owner enters it under');
        $stored = it41_option();
        eq('IT41 Sender', $stored['mail']['from_name'], 'whitespace is normalized like the plugin stores it');
        eq('it41@example.test', $stored['mail']['from_email']);
        eq(true, $stored['mail']['from_name_force']);
        eq(false, $stored['mail']['return_path']);
        eq('smtp.example.test', $stored['smtp']['host']);
        eq(587, $stored['smtp']['port']);
        eq('tls', $stored['smtp']['encryption']);
        eq(false, $stored['smtp']['autotls']);
        eq('it41-user', $stored['smtp']['user']);
        eq('mail', $stored['mail']['mailer'], 'the mailer is untouched');
        eq($initial['mail']['from_email_force'], $stored['mail']['from_email_force'], 'settings that were not asked for are untouched');

        $after = ok_call('admin', 'get_mail_settings')->data;
        eq($set['state_hash'], $after['state_hash']);
        eq('it41@example.test', $after['from']['email']);
        eq('smtp.example.test', $after['smtp']['host']);
        eq('it41-user', $after['smtp']['user']);
        eq(1, count($after['snapshots']));
        eq('set_mail_settings', $after['snapshots'][0]['source']);
        lacks((string) json_encode($after['snapshots']), 'admin', 'the snapshot list names no user');

        $again = ok_call('admin', 'set_mail_settings', ['changes' => ['smtp_port' => 587], 'expected_state_hash' => $after['state_hash']])->data;
        has($again['note'], 'Nothing to do');
        eq(['smtp_port'], $again['already_set']);

        // restore: dry run first, then for real
        err_call('admin', 'restore_mail_settings', ['index' => 5, 'dry_run' => true], 'No snapshot 5');
        err_call('admin', 'restore_mail_settings', ['index' => '0', 'dry_run' => true], 'snapshot number');
        $plan = ok_call('admin', 'restore_mail_settings', ['index' => 0, 'dry_run' => true])->data;
        eq(true, $plan['dry_run']);
        eq($start['from']['email'], $plan['will_change']['from_email']['to']);
        eq($stored, it41_option(), 'the restore dry run wrote nothing');
        err_call('admin', 'restore_mail_settings', ['index' => 0], 'expected_state_hash');
        $back = ok_call('admin', 'restore_mail_settings', ['index' => 0, 'expected_state_hash' => $after['state_hash']])->data;
        eq([], $back['not_restored']);
        foreach ($back['verified'] as $key => $verified) {
            eq(true, $verified, $key . ' restored');
        }
        $restored = ok_call('admin', 'get_mail_settings')->data;
        eq($hash, $restored['state_hash'], 'the state is the one from before the change');
        eq($start['from'], $restored['from']);
        eq($start['smtp'], $restored['smtp']);
        eq(2, count($restored['snapshots']), 'the restore took a snapshot of its own');
    } finally {
        it41_store($initial);
        delete_option('divi5_mcp_mail_snapshots');
    }
});

it41('wpmailsmtp.stored_password_locks_host_and_encryption', function () {
    $initial = it41_option();
    delete_option('divi5_mcp_mail_snapshots');
    $password = 'It41-Smtp-Passw0rd!';
    try {
        // Without a password the host can be set (first set-up: the owner adds the password afterwards).
        $hash = ok_call('admin', 'get_mail_settings')->data['state_hash'];
        $first = ok_call('admin', 'set_mail_settings', ['changes' => ['smtp_host' => 'smtp.example.test', 'smtp_encryption' => 'tls', 'smtp_port' => 587], 'expected_state_hash' => $hash])->data;
        eq(true, $first['verified']['smtp_host']);

        $option = it41_option();
        $option['mail']['mailer'] = 'smtp';
        it41_store(it41_with_password($option, $password));
        eq($password, it41_password(), 'fixture: the plugin can decrypt the stored password');

        $read = ok_call('admin', 'get_mail_settings');
        lacks($read->text, $password);
        eq(['configured' => true], $read->data['smtp']['password']);
        eq(true, $read->data['mailer']['completely_configured']);
        eq(false, $read->data['settings']['smtp_host']['settable']);
        has($read->data['settings']['smtp_host']['locked'], 'stored password');
        $hash = $read->data['state_hash'];

        $refused = err_call('admin', 'set_mail_settings', ['changes' => ['smtp_host' => 'smtp.elsewhere.test'], 'expected_state_hash' => $hash], 'password would be sent to the new server');
        lacks($refused->text, $password);
        err_call('admin', 'set_mail_settings', ['changes' => ['smtp_host' => 'smtp.elsewhere.test'], 'dry_run' => true], 'password would be sent to the new server');
        err_call('admin', 'set_mail_settings', ['changes' => ['smtp_encryption' => 'none'], 'expected_state_hash' => $hash], 'plain text');
        eq('smtp.example.test', it41_option()['smtp']['host']);
        eq('tls', it41_option()['smtp']['encryption']);

        // Other fields may change, and the password survives the plugin's save untouched.
        $port = ok_call('admin', 'set_mail_settings', ['changes' => ['smtp_port' => 2525, 'smtp_user' => 'it41-user', 'from_name' => 'IT41 Shop'], 'expected_state_hash' => $hash]);
        lacks($port->text, $password);
        eq(true, $port->data['verified']['smtp_port']);
        eq(2525, it41_option()['smtp']['port']);
        eq($password, it41_password(), 'the stored password still decrypts to the same value');
        eq('smtp', it41_option()['mail']['mailer']);

        // A restore to the state before the host was set leaves the host alone and says so.
        $list = ok_call('admin', 'get_mail_settings')->data;
        eq(2, count($list['snapshots']));
        $back = ok_call('admin', 'restore_mail_settings', ['index' => 1, 'expected_state_hash' => $list['state_hash']]);
        lacks($back->text, $password);
        has(implode(' ', $back->data['not_restored']), 'smtp_host');
        ok(!isset($back->data['will_change']['smtp_host']), 'the host is not part of the restore');
        eq('smtp.example.test', it41_option()['smtp']['host'], 'the host stayed');
        eq($password, it41_password());
    } finally {
        it41_store($initial);
        delete_option('divi5_mcp_mail_snapshots');
    }
});

it41('wpmailsmtp.secrets_never_in_any_answer', function () {
    $initial = it41_option();
    delete_option('divi5_mcp_mail_snapshots');
    $secrets = [
        'pass' => 'It41-Smtp-Passw0rd!',
        'api_key' => 'SG.it41-fake-api-key-0000000000',
        'client_id' => 'it41-client-id-123456.apps.example',
        'client_secret' => 'GOCSPX-it41-client-secret',
        'access_token' => 'ya29.it41-access-token-abcdef',
        'refresh_token' => '1//it41-refresh-token-abcdef',
        'license' => 'it41-license-key-abcdef0123456789',
        'webhook' => 'https://hooks.example.test/it41-webhook-secret-path',
    ];
    try {
        $option = $initial;
        $option['mail']['mailer'] = 'smtp';
        $option['mail']['from_email'] = 'it41-sender@example.test';
        $option['smtp'] = ['host' => 'smtp.example.test', 'port' => 587, 'encryption' => 'tls', 'autotls' => true, 'auth' => true, 'user' => 'it41-user'];
        $option['sendgrid'] = ['api_key' => $secrets['api_key'], 'domain' => 'mail.example.test'];
        $option['gmail'] = ['client_id' => $secrets['client_id'], 'client_secret' => $secrets['client_secret'], 'access_token' => ['access_token' => $secrets['access_token'], 'expires_in' => 3599], 'refresh_token' => $secrets['refresh_token']];
        $option['license'] = ['key' => $secrets['license']];
        $option['alert_slack_webhook'] = ['enabled' => true, 'connections' => [['webhook_url' => $secrets['webhook']]]];
        $option = it41_with_password($option, $secrets['pass']);
        it41_store($option);
        $encrypted = (string) it41_option()['smtp']['pass'];
        ok($encrypted !== '' && $encrypted !== $secrets['pass'], 'fixture: the password is stored encrypted');
        // What the plugin keeps after a failed send and after its DNS check, with secrets and addresses in the texts.
        update_option('wp_mail_smtp_email_sending_debug', ['primary' => [
            'occurred_at' => time() - 60,
            'context' => 'regular',
            'status' => 'failed',
            'mailer' => 'smtp',
            'error_code' => '535',
            'error_message' => '<b>SMTP Error:</b> Could not authenticate. Password ' . $secrets['pass'] . ' rejected for boss@example.test',
            'mailer_debug_info' => 'debug ' . $secrets['api_key'],
            'smtp_debug_info' => 'AUTH LOGIN SXQ0MS1TbXRwLVBhc3N3MHJkIQ==',
        ]], false);
        update_option('wp_mail_smtp_domain_check_state', ['primary' => [
            'state' => 'issues',
            'had_issues' => true,
            'mailer' => 'smtp',
            'from_email' => 'it41-sender@example.test',
            'checked_at' => time() - 120,
            'results' => ['success' => true, 'checks' => [
                ['type' => 'SPF', 'state' => 'error', 'message' => 'No <b>SPF</b> record found for <a href="https://example.test">example.test</a>; report sent to dns-admin@example.test'],
                ['type' => 'DKIM', 'state' => 'success', 'message' => 'DKIM is fine.'],
            ]],
        ]], false);
        // The plugin's own counter of sent e-mails (weekly buckets); only counts are read.
        update_option('wp_mail_smtp_email_sending_sent_stat', ['total' => 12, 'weeks' => ['2026-W47' => 5, '2026-W48' => 7, 'not-a-week' => 3], 'last_sent' => time() - 3600], false);
        wp_cache_flush();

        $answers = [];
        $read = ok_call('admin', 'get_mail_settings');
        $answers['get_mail_settings'] = $read->text;
        $s = $read->data;
        eq('smtp', $s['mailer']['slug']);
        eq(true, $s['mailer']['fields']['pass']['configured']);
        ok(!array_key_exists('value', $s['mailer']['fields']['pass']), 'the password field has no value');
        eq('it41-user', $s['mailer']['fields']['user']['value'], 'the user name is not a secret');
        eq(['configured' => true], $s['smtp']['password']);
        eq('issues', $s['domain_check']['state']);
        eq('SPF', $s['domain_check']['checks'][0]['type']);
        has($s['domain_check']['checks'][0]['message'], 'No SPF record found');
        lacks($s['domain_check']['checks'][0]['message'], '<');
        has($s['last_error']['message'], 'Could not authenticate');
        has($s['last_error']['message'], '[secret removed]');
        eq('535', $s['last_error']['error_code']);
        eq('regular e-mail', $s['last_error']['during']);
        in_list('last_send_failed', it41_problem_ids($s));
        eq(12, $s['counts']['sent_total']);
        eq(['2026-W47' => 5, '2026-W48' => 7], $s['counts']['sent_per_week']);
        ok(preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2} UTC$/', (string) $s['counts']['last_sent']) === 1, 'last_sent is a time');
        in_list('dns_check_issues', it41_problem_ids($s));

        $hash = $s['state_hash'];
        $answers['set dry run'] = ok_call('admin', 'set_mail_settings', ['changes' => ['smtp_port' => 465, 'smtp_encryption' => 'ssl'], 'dry_run' => true])->text;
        $set = ok_call('admin', 'set_mail_settings', ['changes' => ['smtp_port' => 465, 'smtp_encryption' => 'ssl', 'from_name' => 'IT41 Secrets'], 'expected_state_hash' => $hash]);
        $answers['set'] = $set->text;
        $answers['refused secret'] = err_call('admin', 'set_mail_settings', ['changes' => ['smtp_pass' => $secrets['pass']], 'dry_run' => true], 'is a secret')->text;
        $answers['refused host'] = err_call('admin', 'set_mail_settings', ['changes' => ['smtp_host' => 'smtp.elsewhere.test'], 'dry_run' => true])->text;
        $answers['restore dry run'] = ok_call('admin', 'restore_mail_settings', ['index' => 0, 'dry_run' => true])->text;
        $answers['restore'] = ok_call('admin', 'restore_mail_settings', ['index' => 0, 'expected_state_hash' => $set->data['state_hash']])->text;
        [$preview, $sent] = it24_confirm('admin', 'send_test_email', ['recipient' => 'admin_email']);
        $answers['test preview'] = $preview->text;
        $answers['test'] = $sent->text;
        update_option('it_mail_capture', 'fail');
        [$preview, $failed] = it24_confirm('admin', 'send_test_email', ['recipient' => 'admin_email']);
        update_option('it_mail_capture', 'on');
        $answers['failed test'] = $failed->text;
        $answers['read again'] = ok_call('admin', 'get_mail_settings')->text;
        $answers['mcp audit log'] = ok_call('admin', 'get_audit_log', ['per_page' => 50])->text;
        $answers['guide'] = ok_call('admin', 'get_authoring_guide', ['topic' => 'mail'])->text;

        $forbidden = $secrets + ['encrypted password' => $encrypted, 'smtp debug' => 'SXQ0MS1TbXRw', 'error address' => 'boss@example.test', 'dns address' => 'dns-admin@example.test', 'admin address' => 'admin@example.test'];
        foreach ($answers as $name => $text) {
            foreach ($forbidden as $what => $value) {
                lacks($text, $value, $name . ' must not contain the ' . $what);
            }
        }
        // The plugin still holds every secret exactly as before.
        $now = it41_option();
        eq($secrets['pass'], it41_password(), 'SMTP password unchanged');
        eq($option['sendgrid'], $now['sendgrid']);
        eq($option['gmail'], $now['gmail']);
        eq($option['license'], $now['license']);
        eq($option['alert_slack_webhook'], $now['alert_slack_webhook']);
        eq('smtp', $now['mail']['mailer']);
    } finally {
        update_option('it_mail_capture', 'on');
        delete_option('wp_mail_smtp_email_sending_debug');
        delete_option('wp_mail_smtp_domain_check_state');
        delete_option('wp_mail_smtp_email_sending_sent_stat');
        delete_option('it_mail_captured');
        it41_store($initial);
        delete_option('divi5_mcp_mail_snapshots');
    }
});

it41('wpmailsmtp.constants_lock_settings', function () {
    $initial = it41_option();
    delete_option('divi5_mcp_mail_snapshots');
    $constPassword = 'It41-Const-Passw0rd-XYZ'; // defined by the test mu-plugin
    try {
        $option = $initial;
        $option['mail']['mailer'] = 'smtp';
        $option['smtp'] = ['host' => 'smtp.example.test', 'port' => 587, 'encryption' => 'tls', 'autotls' => true, 'auth' => true, 'user' => 'it41-user'];
        it41_store($option);
        update_option('it_wpms_constants', 'on');
        wp_cache_flush();

        $read = ok_call('admin', 'get_mail_settings');
        $s = $read->data;
        lacks($read->text, $constPassword);
        eq(true, $s['constants']['enabled']);
        eq(['from_email', 'smtp_port'], $s['constants']['locked_settings']);
        eq(['smtp.pass'], $s['constants']['secrets_from_constants']);
        eq('locked@example.test', $s['from']['email'], 'the constant wins over the stored address');
        eq(2525, $s['smtp']['port']);
        eq(['configured' => true], $s['smtp']['password'], 'a password from a constant counts as configured');
        eq(false, $s['settings']['from_email']['settable']);
        has($s['settings']['from_email']['locked'], 'wp-config.php');
        eq(false, $s['settings']['smtp_port']['settable']);
        eq(true, $s['settings']['from_name']['settable']);
        $hash = $s['state_hash'];

        // Locked settings are refused, alone or together with others, and nothing is written.
        $before = it41_option();
        err_call('admin', 'set_mail_settings', ['changes' => ['from_email' => 'other@example.test'], 'expected_state_hash' => $hash], 'set by a constant in wp-config.php');
        err_call('admin', 'set_mail_settings', ['changes' => ['from_name' => 'IT41', 'smtp_port' => 587], 'dry_run' => true], 'smtp_port is set by a constant');
        eq($before, it41_option(), 'refused calls wrote nothing');

        // A setting without a constant can still be changed.
        $set = ok_call('admin', 'set_mail_settings', ['changes' => ['from_name' => 'IT41 Constants'], 'expected_state_hash' => $hash]);
        lacks($set->text, $constPassword);
        eq(true, $set->data['verified']['from_name']);
        eq('IT41 Constants', it41_option()['mail']['from_name']);
        lacks((string) json_encode(it41_option()), $constPassword, 'the constant password is not copied into the database');

        // Restoring that snapshot skips what a constant holds now.
        $list = ok_call('admin', 'get_mail_settings')->data;
        $back = ok_call('admin', 'restore_mail_settings', ['index' => 0, 'expected_state_hash' => $list['state_hash']])->data;
        has(implode(' ', $back['not_restored']), 'from_email (set by a constant');
        has(implode(' ', $back['not_restored']), 'smtp_port (set by a constant');
        eq(true, $back['verified']['from_name']);

        // The test e-mail still works with constants on; the address is masked.
        [$preview, $sent] = it24_confirm('admin', 'send_test_email', ['recipient' => 'admin_email']);
        ok(!$sent->isError, 'send_test_email: ' . $sent->text);
        eq(true, $sent->data['sent']);
        lacks($preview->text . $sent->text, $constPassword);
    } finally {
        delete_option('it_wpms_constants');
        delete_option('it_mail_captured');
        it41_store($initial);
        delete_option('divi5_mcp_mail_snapshots');
    }
});

it41('wpmailsmtp.send_test_email_captured', function () {
    $initial = it41_option();
    $db = it_wpdb();
    $adminId = (int) It::$creds['admin']['id'];
    update_option('it_mail_capture', 'on');
    delete_option('it_mail_captured');
    try {
        // The recipient is a closed choice: nothing else gets a confirmation code.
        foreach ([[], ['recipient' => 'someone@elsewhere.test'], ['recipient' => 'admin'], ['recipient' => ['admin_email']]] as $args) {
            $refused = err_call('admin', 'send_test_email', $args, 'must be "admin_email"');
            ok(strpos($refused->text, 'confirmation_code') === false, 'no code for ' . json_encode($args));
        }
        err_call('admin', 'send_test_email', ['recipient' => 'admin_email', 'to' => 'someone@elsewhere.test'], 'Unknown argument "to"');
        err_call('editor', 'send_test_email', ['recipient' => 'current_user']);
        eq(false, get_option('it_mail_captured', false), 'nothing was sent by refused calls or previews');

        // admin_email
        [$preview, $sent] = it24_confirm('admin', 'send_test_email', ['recipient' => 'admin_email']);
        eq('a***@example.test', $preview->data['preview']['recipient']);
        has($preview->data['preview']['summary'], 'a***@example.test (admin_email)');
        lacks($preview->text, 'admin@example.test');
        eq(false, get_option('it_mail_captured', false), 'the preview sent nothing');
        ok(!$sent->isError, 'send_test_email: ' . $sent->text);
        eq(true, $sent->data['sent']);
        eq('a***@example.test', $sent->data['recipient']);
        eq('admin_email', $sent->data['recipient_source']);
        eq('mail', $sent->data['mailer']);
        lacks($sent->text, 'admin@example.test');
        wp_cache_flush();
        $captured = get_option('it_mail_captured', []);
        eq(1, count($captured), 'exactly one e-mail was handed to wp_mail()');
        eq('admin@example.test', is_array($captured[0]['to']) ? $captured[0]['to'][0] : $captured[0]['to']);
        has($captured[0]['subject'], 'WP Mail SMTP');
        has($captured[0]['subject'], 'test email', 'it is the plugin\'s own test e-mail');

        // current_user: the address of the connected WordPress user
        $db->update($db->users, ['user_email' => 'it41-me@example.test'], ['ID' => $adminId]);
        clean_user_cache($adminId);
        wp_cache_flush();
        delete_option('it_mail_captured');
        [$preview, $sent] = it24_confirm('admin', 'send_test_email', ['recipient' => 'current_user']);
        eq('i***@example.test', $sent->data['recipient']);
        eq('current_user', $sent->data['recipient_source']);
        lacks($preview->text . $sent->text, 'it41-me@example.test');
        wp_cache_flush();
        $captured = get_option('it_mail_captured', []);
        eq(1, count($captured));
        eq('it41-me@example.test', is_array($captured[0]['to']) ? $captured[0]['to'][0] : $captured[0]['to']);

        // A failing mailer: the error comes back without the addresses and the IP in it.
        update_option('it_mail_capture', 'fail');
        [$preview, $failed] = it24_confirm('admin', 'send_test_email', ['recipient' => 'admin_email']);
        ok(!$failed->isError, 'a failed send is an answer, not a tool error: ' . $failed->text);
        eq(false, $failed->data['sent'], 'a failing mailer is reported');
        has($failed->data['error'], 'Could not authenticate');
        lacks($failed->text, 'boss@example.test');
        lacks($failed->text, 'admin@example.test');
        has($failed->data['next_step'], 'get_mail_settings');
        update_option('it_mail_capture', 'on');

        // "Do Not Send" on: refused before a code is issued.
        $blocked = $initial;
        $blocked['general']['do_not_send'] = true;
        it41_store($blocked);
        $refused = err_call('admin', 'send_test_email', ['recipient' => 'admin_email'], 'Do Not Send');
        ok(strpos($refused->text, 'confirmation_code') === false, 'no code while Do Not Send is on');
        in_list('do_not_send', it41_problem_ids(ok_call('admin', 'get_mail_settings')->data));
    } finally {
        update_option('it_mail_capture', 'on');
        $db->update($db->users, ['user_email' => 'admin@example.test'], ['ID' => $adminId]);
        clean_user_cache($adminId);
        delete_option('it_mail_captured');
        it41_store($initial);
    }
});

// Whatever ran in this phase: no PHP notice, warning or deprecation may come from divi5-mcp (WP Mail SMTP's own are not ours).
scenario('debuglog.wpmailsmtp_nothing_from_divi5_mcp', function () {
    $log = WP_CONTENT_DIR . '/debug.log';
    $lines = is_file($log) ? array_values(array_filter(explode("\n", (string) file_get_contents($log)))) : [];
    $ours = array_values(array_filter($lines, function ($line) {
        return stripos($line, 'divi5-mcp') !== false || stripos($line, 'Divi5Mcp') !== false;
    }));
    eq([], $ours, 'debug.log lines that mention divi5-mcp');
    if ($lines) {
        echo '         (info) ' . count($lines) . " debug.log line(s) from other code, for example:\n";
        foreach (array_slice($lines, 0, 3) as $line) {
            echo '           ' . substr($line, 0, 220) . "\n";
        }
    }
}, ['phase' => 'wpmailsmtp']);
