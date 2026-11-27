<?php
// The REAL WP Activity Log (wp-security-audit-log) from wordpress.org, in phase "activitylog" (phases/activitylog.sh
// installs it). Events are produced by real actions over HTTP (a page made through the MCP, a setting changed through
// the WordPress REST API, failed logins on wp-login.php) and read back through get_activity_log.

function it42(string $name, callable $body): void
{
    scenario($name, $body, ['phase' => 'activitylog']);
}

/** A WP Activity Log option, read fresh from the database (the plugin stores them as "wsal_<name>"). */
function it42_option(string $name, $default = null)
{
    wp_cache_flush();
    return get_option('wsal_' . $name, $default);
}

/** @return int[] the stored list of disabled events */
function it42_disabled(): array
{
    $stored = it42_option('disabled-alerts', []);
    $stored = is_array($stored) ? $stored : explode(',', (string) $stored);
    return array_values(array_map('intval', array_filter($stored)));
}

/** Number of stored events; 0 while the plugin has not created its table yet (it does so with the first event). */
function it42_rows(): int
{
    $db = it_wpdb();
    $table = $db->base_prefix . 'wsal_occurrences';
    if ($db->get_var($db->prepare('SHOW TABLES LIKE %s', $db->esc_like($table))) !== $table) {
        return 0;
    }
    return (int) $db->get_var("SELECT COUNT(*) FROM `{$table}`");
}

function it42_checks(array $audit): array
{
    $out = [];
    foreach ($audit['checks'] as $check) {
        $out[$check['id']] = $check;
    }
    return $out;
}

function it42_failed_login(string $login): void
{
    $resp = it_http('POST', '/wp-login.php', 'log=' . rawurlencode($login) . '&pwd=definitely-wrong&wp-submit=Log+In', [
        'Content-Type: application/x-www-form-urlencoded',
        'User-Agent: Mozilla/5.0 (IT42 Browser; Linux x86_64) Gecko/20100101 Firefox/120.0',
    ]);
    ok($resp->status === 200, 'the login page answers a wrong password with 200, got ' . $resp->status);
}

// Phase main: WP Activity Log is not installed; the tools are listed, say so and how to get it, never fatal.
scenario('activitylog_absent.tools_explain', function () {
    $names = tool_names('admin');
    foreach (['get_activity_log', 'get_activity_log_settings', 'set_activity_log_settings', 'restore_activity_log_settings', 'audit_activity_log'] as $tool) {
        in_list($tool, $names);
        not_in_list($tool, tool_names('editor'), 'needs manage_options');
    }
    foreach (['get_activity_log', 'get_activity_log_settings', 'audit_activity_log'] as $tool) {
        $read = ok_call('admin', $tool)->data;
        eq(false, $read['active'], $tool);
        has($read['note'], 'install_plugin {"slug": "wp-security-audit-log"}');
    }
    err_call('admin', 'set_activity_log_settings', ['changes' => ['timezone' => 'utc'], 'dry_run' => true], 'is not active on this site');
    err_call('admin', 'restore_activity_log_settings', ['index' => 0], 'is not active on this site');
    $guide = ok_call('admin', 'get_authoring_guide')->text;
    ok(strpos($guide, "\n- activity_log: ") === false, 'the activity_log topic is only listed while the plugin is active');
});

it42('activitylog.read_settings_fresh_install', function () {
    @unlink(WP_CONTENT_DIR . '/debug.log'); // lines from installing and activating the plugin are not ours
    in_list('get_activity_log', tool_names('admin'));
    not_in_list('get_activity_log', tool_names('editor'), 'needs manage_options');
    $s = ok_call('admin', 'get_activity_log_settings')->data;
    eq(true, $s['active']);
    ok(preg_match('/^\d+\.\d+/', $s['version']) === 1, 'version: ' . $s['version']);
    eq(['retention', 'log_level', 'login_page_notification', 'login_page_notification_text', 'frontend_register', 'frontend_login', 'frontend_woocommerce', 'background_events', 'timezone', 'show_milliseconds', 'user_column'], array_keys($s['settings']));
    foreach ($s['settings'] as $key => $entry) {
        foreach (['value', 'what', 'recommended', 'settable'] as $field) {
            ok(array_key_exists($field, $entry), $key . ' has ' . $field);
        }
    }
    ok($s['settings']['retention']['value'] === 'keep_all' || preg_match('/^\d+ (days|months|years)$/', $s['settings']['retention']['value']) === 1, 'retention: ' . it_show($s['settings']['retention']['value']));
    in_list($s['settings']['log_level']['value'], ['basic', 'geek', 'custom']);
    in_list($s['settings']['timezone']['value'], ['wp', 'utc']);
    eq(false, $s['settings']['login_page_notification']['value']);
    ok($s['events']['total'] > 200, 'the plugin knows several hundred events, got ' . $s['events']['total']);
    ok(count($s['event_categories']) > 8, 'event categories are listed');
    eq([], $s['excluded_objects']['post_types']);
    foreach (['logging_on_off', 'purge_and_delete', 'short_retention', 'protected_events', 'excluded_users_roles_ips', 'protected_post_types', 'log_viewer_columns', 'file_change_scans'] as $key) {
        ok(isset($s['not_settable'][$key]), 'not_settable explains ' . $key);
    }
    eq(16, strlen($s['state_hash']));
    ok(!isset($s['category_events']), 'events are only listed on request');

    // One category in detail.
    $category = $s['event_categories'][0]['category'];
    $detail = ok_call('admin', 'get_activity_log_settings', ['category' => $category])->data;
    eq($s['event_categories'][0]['events'], count($detail['category_events']));
    foreach (['id', 'description', 'enabled', 'can_be_disabled_here'] as $field) {
        ok(array_key_exists($field, $detail['category_events'][0]), 'category event has ' . $field);
    }
    err_call('admin', 'get_activity_log_settings', ['category' => 'No Such Category'], 'Unknown category');

    // Nothing was logged yet when the plugin has just been installed: an empty answer and a calm audit, no error.
    if (it42_rows() === 0) {
        $empty = ok_call('admin', 'get_activity_log')->data;
        eq(true, $empty['active']);
        eq([], $empty['events']);
        ok($empty['hint'] !== '', 'an empty log has a hint');
        $audit = it42_checks(ok_call('admin', 'audit_activity_log')->data);
        in_list($audit['logging']['status'], ['ok', 'warning'], 'an empty log is not a problem: ' . $audit['logging']['detail']);
    }

    $guide = ok_call('admin', 'get_authoring_guide')->text;
    has($guide, "\n- activity_log: ");
    $topic = ok_call('admin', 'get_authoring_guide', ['topic' => 'activity_log'])->text;
    has($topic, 'only_mcp_user');
    has($topic, 'Not possible through the MCP, on purpose');
});

it42('activitylog.events_from_real_actions_and_privacy', function () {
    $adminId = (int) It::$creds['admin']['id'];
    $login = 'it42-jansen';
    $userId = it24_user($login, 'editor');
    $since = gmdate('Y-m-d H:i:s', time() - 2);
    $oldEmail = (string) get_option('admin_email');
    $reference = builder_page(); // create_page learns the page conventions from an existing Divi page
    try {
        // 1. A page made and edited through the MCP by the administrator and one by the editor.
        $adminPage = ok_call('admin', 'create_page', ['title' => 'IT42 admin page', 'layout' => layout_of(['<p>it42 admin</p>'])])->data;
        $editorPage = ok_call($login, 'create_page', ['title' => 'IT42 editor page', 'layout' => layout_of(['<p>it42 editor</p>'])])->data;
        $adminPostId = (int) $adminPage['post_id'];
        $editorPostId = (int) $editorPage['post_id'];
        // WP Activity Log 5.7 only reacts to updates of an existing post (its sensor needs the state from before the
        // save), so a page made with one insert is not logged; the first edit is.
        eq(0, ok_call('admin', 'get_activity_log', ['since' => $since, 'post_id' => $adminPostId])->data['count'], 'create_page alone is not logged by the plugin');
        // (An edit within the same second as the previous save is skipped by the plugin too: it compares post_modified.)
        foreach ([$adminPostId, $editorPostId] as $postId) {
            it_wpdb()->update(it_wpdb()->posts, ['post_modified' => gmdate('Y-m-d H:i:s', time() - 3600), 'post_modified_gmt' => gmdate('Y-m-d H:i:s', time() - 3600)], ['ID' => $postId]);
            clean_post_cache($postId);
        }
        ok_call('admin', 'replace_page', ['post_id' => $adminPostId, 'layout' => layout_of(['<p>it42 admin, edited</p>']), 'expected_content_hash' => $adminPage['content_hash']]);
        ok_call($login, 'replace_page', ['post_id' => $editorPostId, 'layout' => layout_of(['<p>it42 editor, edited</p>']), 'expected_content_hash' => $editorPage['content_hash']]);
        // 2. A site setting changed through the WordPress REST API: the administrator e-mail address.
        $rest = it_http('POST', '/wp-json/wp/v2/settings', it_json(['email' => 'it42-new-owner@example.test']), array_merge(['Content-Type: application/json'], it_auth('admin')));
        eq(200, $rest->status, 'REST settings update');
        // 3. Failed logins: an existing user and a name that does not exist.
        it42_failed_login($login);
        it42_failed_login('it42-ghost');

        // Default answer: events are there, people are IDs and roles.
        $out = ok_call('admin', 'get_activity_log', ['since' => $since, 'limit' => 100]);
        $d = $out->data;
        eq(true, $d['active']);
        ok($d['count'] >= 4, 'at least four events were logged, got ' . $d['count'] . ': ' . it_show(array_column($d['events'], 'event_id')));
        has($d['note'], 'also records what the MCP itself changes');
        has($d['privacy'], 'never returned');
        eq($adminId, $d['mcp_user_id']);
        $byEvent = [];
        foreach ($d['events'] as $event) {
            foreach (['id', 'time', 'event_id', 'severity', 'object', 'event_type', 'user', 'description', 'message'] as $field) {
                ok(array_key_exists($field, $event), 'event has ' . $field);
            }
            ok(preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} UTC$/', $event['time']) === 1, 'time: ' . $event['time']);
            in_list($event['severity'], ['critical', 'high', 'medium', 'low', 'info']);
            ok(strpos($event['message'], '<') === false, 'no HTML in the message: ' . $event['message']);
            ok(!array_key_exists('login', $event['user']), 'no login name by default');
            eq(['id', 'roles'], array_slice(array_keys($event['user']), 0, 2));
            $byEvent[$event['event_id']][] = $event;
        }
        // the pages
        $adminPosts = ok_call('admin', 'get_activity_log', ['since' => $since, 'post_id' => $adminPostId])->data['events'];
        ok(count($adminPosts) >= 1, 'the page edited through the MCP is in the log');
        foreach ($adminPosts as $event) {
            eq($adminPostId, $event['post_id']);
            eq('page', $event['post_type']);
            eq('post', $event['object']);
            eq($adminId, $event['user']['id']);
            eq(['administrator'], $event['user']['roles']);
        }
        has(implode(' | ', array_column($adminPosts, 'message')), 'IT42 admin page');
        $editorPosts = ok_call('admin', 'get_activity_log', ['since' => $since, 'post_id' => $editorPostId])->data['events'];
        ok(count($editorPosts) >= 1, 'the editor\'s page is in the log');
        eq($userId, $editorPosts[0]['user']['id']);
        eq(['editor'], $editorPosts[0]['user']['roles']);
        // the setting
        ok(isset($byEvent[6003]), 'the changed administrator e-mail address was logged (event 6003): ' . it_show(array_keys($byEvent)));
        eq($adminId, $byEvent[6003][0]['user']['id']);
        // the failed logins
        ok(isset($byEvent[1002]), 'failed login of an existing user (event 1002)');
        eq($userId, $byEvent[1002][0]['user']['id']);
        eq('failed-login', $byEvent[1002][0]['event_type']);
        eq('user', $byEvent[1002][0]['object']);
        ok(isset($byEvent[1003]), 'failed login with an unknown name (event 1003)');
        eq(null, $byEvent[1003][0]['user']['id']);

        // Privacy by default: no login names, no e-mail addresses, no IP addresses, no user agents anywhere.
        foreach ([$login, 'it42-ghost', 'example.test', 'it42-new-owner', 'IT42 Browser', 'Mozilla', 'Firefox'] as $private) {
            lacks($out->text, $private, 'default answer must not contain ' . $private);
        }
        ok(preg_match('/\b\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}\b/', $out->text) === 0, 'no IPv4 address in the answer');
        // Fixture check: the plugin did store those values, so the answer above really left them out.
        $db = it_wpdb();
        $row = $db->get_row("SELECT client_ip, user_agent, username FROM {$db->base_prefix}wsal_occurrences WHERE alert_id = 1002 ORDER BY id DESC LIMIT 1", ARRAY_A);
        eq($login, $row['username'], 'the plugin stored the login name');
        ok((string) $row['client_ip'] !== '', 'the plugin stored an IP address');
        has((string) $row['user_agent'], 'IT42 Browser', 'the plugin stored the user agent');
        $metaEmail = (int) $db->get_var("SELECT COUNT(*) FROM {$db->base_prefix}wsal_metadata WHERE value LIKE '%it42-new-owner@example.test%'");
        ok($metaEmail >= 1, 'the plugin stored the new e-mail address in the event data');

        // include_user_logins: login names are added, the rest stays out.
        $with = ok_call('admin', 'get_activity_log', ['since' => $since, 'limit' => 100, 'include_user_logins' => true]);
        $logins = [];
        foreach ($with->data['events'] as $event) {
            if (isset($event['user']['login'])) {
                $logins[$event['user']['login']] = true;
            }
        }
        ok(isset($logins[$login]), 'the editor\'s login is given on request: ' . it_show(array_keys($logins)));
        ok(isset($logins['admin']), 'the administrator\'s login is given on request');
        has($with->data['privacy'], 'Login names are included on request');
        foreach (['example.test', 'it42-new-owner', 'IT42 Browser', 'Mozilla', 'Firefox', (string) $row['client_ip']] as $private) {
            lacks($with->text, $private, 'the answer with logins must not contain ' . $private);
        }
        err_call('admin', 'get_activity_log', ['include_user_logins' => 'yes'], 'must be true or false');
        // A read with login names is itself written to the MCP's audit log; a plain read is not.
        $audit = ok_call('admin', 'get_audit_log', ['tool' => 'get_activity_log', 'per_page' => 50])->data;
        $rows = $audit['rows'] ?? $audit['entries'] ?? $audit['items'] ?? [];
        ok(count($rows) >= 1, 'the read with login names is in the MCP audit log: ' . it_show(array_keys($audit)));

        // only_mcp_user: what this connection's user did.
        $mine = ok_call('admin', 'get_activity_log', ['since' => $since, 'limit' => 100, 'only_mcp_user' => true])->data;
        ok($mine['count'] >= 2, 'the administrator\'s own events');
        foreach ($mine['events'] as $event) {
            eq($adminId, $event['user']['id'], 'only the connected user: event ' . $event['event_id']);
        }
        in_list($adminPostId, array_values(array_filter(array_map(function ($event) {
            return $event['post_id'] ?? null;
        }, $mine['events']))), 'the MCP\'s own page is among them');
        not_in_list(1002, array_column($mine['events'], 'event_id'), 'the editor\'s failed login is not');

        // Filters and paging.
        $failed = ok_call('admin', 'get_activity_log', ['since' => $since, 'event_ids' => [1002, 1003]])->data;
        eq([], array_values(array_diff(array_column($failed['events'], 'event_id'), [1002, 1003])));
        ok($failed['count'] >= 2, 'both failed logins');
        $byType = ok_call('admin', 'get_activity_log', ['since' => $since, 'event_type' => 'failed-login', 'object' => 'user'])->data;
        in_list(1002, array_column($byType['events'], 'event_id'));
        eq(['failed-login'], array_values(array_unique(array_column($byType['events'], 'event_type'))));
        eq(['user'], array_values(array_unique(array_column($byType['events'], 'object'))));
        $severity = $byEvent[1002][0]['severity'];
        $bySeverity = ok_call('admin', 'get_activity_log', ['since' => $since, 'severity' => [$severity], 'limit' => 100])->data;
        eq([$severity], array_values(array_unique(array_column($bySeverity['events'], 'severity'))));
        in_list(1002, array_column($bySeverity['events'], 'event_id'));
        $page1 = ok_call('admin', 'get_activity_log', ['since' => $since, 'limit' => 1])->data;
        eq(1, $page1['count']);
        eq(1, $page1['next_offset']);
        $page2 = ok_call('admin', 'get_activity_log', ['since' => $since, 'limit' => 1, 'offset' => 1])->data;
        eq(1, $page2['count']);
        ok($page1['events'][0]['id'] !== $page2['events'][0]['id'], 'the second page holds another event');
        ok($page1['events'][0]['id'] > $page2['events'][0]['id'], 'newest first');
        $none = ok_call('admin', 'get_activity_log', ['until' => '2001-01-01'])->data;
        eq(0, $none['count']);
        eq(null, $none['next_offset']);
        has($none['hint'], 'No events match');
        err_call('admin', 'get_activity_log', ['limit' => 101], '1 to 100');
        err_call('admin', 'get_activity_log', ['object' => "post' OR 1=1 -- "], 'lower-case word');
        err_call('admin', 'get_activity_log', ['since' => 'yesterday'], 'UTC date');
        err_call('admin', 'get_activity_log', ['ip' => '127.0.0.1'], 'Unknown argument "ip"');
        err_call('editor', 'get_activity_log', []);
    } finally {
        wp_cache_flush(); // the address was changed over HTTP: this process still holds the old one
        update_option('admin_email', $oldEmail);
        require_once ABSPATH . 'wp-admin/includes/user.php';
        wp_delete_user($userId);
        unset(It::$creds[$login]);
        foreach ([$adminPostId ?? 0, $editorPostId ?? 0, $reference] as $postId) {
            if ($postId > 0) {
                wp_delete_post($postId, true);
            }
        }
    }
});

it42('activitylog.settings_guards_set_restore', function () {
    $adminId = (int) It::$creds['admin']['id'];
    delete_option('divi5_mcp_activity_log_snapshots');
    $start = ok_call('admin', 'get_activity_log_settings')->data;
    $startHash = $start['state_hash'];
    $since = gmdate('Y-m-d H:i:s', time() - 2);
    $rowsBefore = it42_rows();
    try {
        // Never offered, whatever the name.
        foreach (['db_logging_disabled' => true, 'disable_logging' => true, 'purge_log' => true, 'delete_events' => true, 'incognito' => true] as $key => $value) {
            err_call('admin', 'set_activity_log_settings', ['changes' => [$key => $value], 'expected_state_hash' => $startHash], 'An AI must not be able to stop the record');
        }
        err_call('admin', 'set_activity_log_settings', ['changes' => ['excluded_users' => ['admin']], 'dry_run' => true], 'Excluding users, roles or IP addresses');
        err_call('admin', 'set_activity_log_settings', ['exclude_add' => ['users' => ['admin']], 'dry_run' => true], 'Excluding users, roles or IP addresses');
        err_call('admin', 'set_activity_log_settings', ['exclude_add' => ['ip_addresses' => ['127.0.0.1']], 'dry_run' => true], 'Excluding users, roles or IP addresses');
        err_call('admin', 'set_activity_log_settings', ['changes' => ['retention' => '2 months'], 'dry_run' => true], 'under 3 months');
        err_call('admin', 'set_activity_log_settings', ['changes' => ['retention' => '1 days'], 'confirm_shorter_retention' => true, 'expected_state_hash' => $startHash], 'under 3 months');
        err_call('admin', 'set_activity_log_settings', ['events_disable' => [1000], 'dry_run' => true], 'cannot be switched off through the MCP');
        err_call('admin', 'set_activity_log_settings', ['events_disable' => [2002, 4002, 5001, 6327], 'expected_state_hash' => $startHash], 'event(s) 4002, 5001, 6327');
        err_call('admin', 'set_activity_log_settings', ['events_disable' => [999999], 'dry_run' => true], 'Unknown event ID(s): 999999');
        err_call('admin', 'set_activity_log_settings', ['events_disable' => [2002], 'events_enable' => [2002], 'dry_run' => true], 'events_enable and events_disable');
        foreach (['page', 'post', 'attachment', 'et_pb_layout'] as $type) {
            err_call('admin', 'set_activity_log_settings', ['exclude_add' => ['post_types' => [$type]], 'dry_run' => true], 'cannot be excluded');
        }
        err_call('admin', 'set_activity_log_settings', ['exclude_add' => ['post_types' => ['it42_no_such_type']], 'dry_run' => true], 'does not exist on this site');
        err_call('admin', 'set_activity_log_settings', ['exclude_add' => ['custom_fields' => ['_et_pb_use_builder']], 'dry_run' => true], 'cannot be excluded');
        err_call('admin', 'set_activity_log_settings', ['changes' => ['login_page_notification_text' => '<script>alert(1)</script>'], 'dry_run' => true], 'no scripts');
        err_call('admin', 'set_activity_log_settings', ['changes' => ['log_level' => 'custom'], 'dry_run' => true], '"basic" or "geek"');
        err_call('admin', 'set_activity_log_settings', ['changes' => ['timezone' => 'utc']], 'expected_state_hash');
        err_call('admin', 'set_activity_log_settings', ['changes' => ['timezone' => 'utc'], 'expected_state_hash' => 'stale00000000000'], 'changed since you read them');
        err_call('admin', 'set_activity_log_settings', ['changes' => ['timezone' => 'utc'], 'dry_run' => 'yes'], 'must be true or false');
        err_call('admin', 'set_activity_log_settings', ['changes' => ['timezone' => 'utc'], 'purge' => true, 'dry_run' => true], 'Unknown argument "purge"');
        err_call('admin', 'set_activity_log_settings', [], 'Nothing to change');
        err_call('editor', 'set_activity_log_settings', ['changes' => ['timezone' => 'utc'], 'dry_run' => true]);
        eq($startHash, ok_call('admin', 'get_activity_log_settings')->data['state_hash'], 'refused calls changed nothing');
        ok(it42_option('db_logging_disabled', 'absent') === 'absent', 'logging was not switched off');

        // Retention: keep everything first (never shorter than what is set), then a period needs the confirmation.
        $keep = ok_call('admin', 'set_activity_log_settings', ['changes' => ['retention' => 'keep_all'], 'expected_state_hash' => $startHash])->data;
        $hash = $keep['state_hash'];
        $refused = err_call('admin', 'set_activity_log_settings', ['changes' => ['retention' => '6 months'], 'expected_state_hash' => $hash], 'confirm_shorter_retention');
        has($refused->text, 'deletes every older event for good');
        err_call('admin', 'set_activity_log_settings', ['changes' => ['retention' => '6 months'], 'dry_run' => true], 'confirm_shorter_retention');
        $dry = ok_call('admin', 'set_activity_log_settings', ['changes' => ['retention' => '6 months'], 'confirm_shorter_retention' => true, 'dry_run' => true])->data;
        eq(true, $dry['dry_run']);
        eq(['from' => 'keep_all', 'to' => '6 months'], $dry['will_change']['retention']);
        has(implode(' ', $dry['warnings']), 'cannot be brought back');
        eq($hash, ok_call('admin', 'get_activity_log_settings')->data['state_hash'], 'the dry run changed nothing');
        $six = ok_call('admin', 'set_activity_log_settings', ['changes' => ['retention' => '6 months'], 'confirm_shorter_retention' => true, 'expected_state_hash' => $hash])->data;
        eq(true, $six['verified']['retention']);
        eq('6 months', it42_option('pruning-date'));
        eq('months', it42_option('pruning-unit'));
        eq('yes', it42_option('pruning-date-e'), 'stored like the plugin\'s own settings page stores it');
        // Longer needs no confirmation; shorter again does.
        $year = ok_call('admin', 'set_activity_log_settings', ['changes' => ['retention' => '1 years'], 'expected_state_hash' => $six['state_hash']])->data;
        eq(true, $year['verified']['retention']);
        eq('1 years', it42_option('pruning-date'));
        err_call('admin', 'set_activity_log_settings', ['changes' => ['retention' => '3 months'], 'expected_state_hash' => $year['state_hash']], 'confirm_shorter_retention');
        $hash = $year['state_hash'];

        // Log level and single events.
        $geek = ok_call('admin', 'set_activity_log_settings', ['changes' => ['log_level' => 'geek'], 'expected_state_hash' => $hash])->data;
        $now = ok_call('admin', 'get_activity_log_settings')->data;
        eq('geek', $now['settings']['log_level']['value']);
        $basic = ok_call('admin', 'set_activity_log_settings', ['changes' => ['log_level' => 'basic'], 'expected_state_hash' => $now['state_hash']])->data;
        eq(true, $basic['verified']['log_level']);
        eq(true, $basic['verified']['events']);
        ok(count($basic['events']['newly_disabled']) > 10, 'basic switches the detailed events off');
        eq([], \Divi5Mcp\ActivityLog\ActivityLogRules::protectedAmong($basic['events']['newly_disabled']), 'the basic level disables no protected event');
        eq('basic', it42_option('details-level'));
        $now = ok_call('admin', 'get_activity_log_settings')->data;
        eq('basic', $now['settings']['log_level']['value']);
        in_list(1004, it42_disabled(), 'a detailed event is in the stored list');
        // one event off and on again
        $target = null;
        foreach ($now['event_categories'] as $category) {
            foreach (ok_call('admin', 'get_activity_log_settings', ['category' => $category['category']])->data['category_events'] as $event) {
                if ($event['enabled'] && $event['can_be_disabled_here']) {
                    $target = (int) $event['id'];
                    break 2;
                }
            }
        }
        ok($target !== null, 'fixture: an enabled event that may be switched off');
        $off = ok_call('admin', 'set_activity_log_settings', ['events_disable' => [$target], 'expected_state_hash' => $now['state_hash']])->data;
        eq([$target], $off['events']['newly_disabled']);
        eq(true, $off['verified']['events']);
        in_list($target, it42_disabled());
        $custom = ok_call('admin', 'get_activity_log_settings')->data;
        eq('custom', $custom['settings']['log_level']['value'], 'a hand-picked event makes the level "custom"');
        in_list($target, array_column($custom['events']['disabled'], 'id'));
        $on = ok_call('admin', 'set_activity_log_settings', ['events_enable' => [$target], 'expected_state_hash' => $custom['state_hash']])->data;
        eq([$target], $on['events']['newly_enabled']);
        not_in_list($target, it42_disabled());
        $hash = $on['state_hash'];

        // The other settings in one call.
        $fieldType = post_type_exists('wp_font_face') ? 'wp_font_face' : null;
        $args = [
            'changes' => [
                'login_page_notification' => true,
                'login_page_notification_text' => 'Activity on this site is <strong>logged</strong>.',
                'frontend_login' => true,
                'background_events' => true,
                'timezone' => 'utc',
                'show_milliseconds' => false,
                'user_column' => 'username',
            ],
            'exclude_add' => ['custom_fields' => ['it42_views', 'it42_rating']] + ($fieldType ? ['post_types' => [$fieldType]] : []),
            'expected_state_hash' => $hash,
        ];
        $many = ok_call('admin', 'set_activity_log_settings', $args)->data;
        foreach (array_keys($args['changes']) as $key) {
            eq(true, $many['verified'][$key] ?? null, $key . ' verified');
        }
        eq(true, $many['verified']['custom_fields']);
        eq([], (array) $many['failed'], 'nothing failed: ' . it_show($many['failed']));
        eq('yes', it42_option('login_page_notification'));
        eq('Activity on this site is <strong>logged</strong>.', it42_option('login_page_notification_text'));
        eq('utc', it42_option('timezone'));
        eq('no', it42_option('show_milliseconds'));
        eq('username', it42_option('type_username'));
        eq('yes', it42_option('wp-backend'));
        ok(!empty(it42_option('frontend-events')['login']), 'front-end login events are on');
        $storedFields = array_values(array_filter(array_map('trim', explode(',', (string) it42_option('excluded-post-meta')))));
        sort($storedFields);
        eq(['it42_rating', 'it42_views'], $storedFields);
        if ($fieldType) {
            eq(true, $many['verified']['post_types']);
            eq($fieldType, it42_option('custom-post-types'));
        }
        // the login page shows the notice
        $loginPage = it_http('GET', '/wp-login.php');
        has($loginPage->raw, 'Activity on this site is <strong>logged</strong>.');
        $read = ok_call('admin', 'get_activity_log_settings')->data;
        eq(['it42_rating', 'it42_views'], $read['excluded_objects']['custom_fields']);
        eq('utc', $read['settings']['timezone']['value']);
        eq(true, $read['settings']['frontend_login']['value']);
        $removed = ok_call('admin', 'set_activity_log_settings', ['exclude_remove' => ['custom_fields' => ['it42_rating']], 'expected_state_hash' => $read['state_hash']])->data;
        eq(true, $removed['verified']['custom_fields']);
        eq(['it42_views'], ok_call('admin', 'get_activity_log_settings')->data['excluded_objects']['custom_fields']);

        // The activity log recorded the MCP's own setting changes, under the connected user.
        $own = ok_call('admin', 'get_activity_log', ['since' => $since, 'only_mcp_user' => true, 'event_ids' => [6052], 'limit' => 50])->data;
        ok($own['count'] >= 3, 'the retention changes are in the log (event 6052), got ' . $own['count']);
        eq($adminId, $own['events'][0]['user']['id']);
        $rowsAfter = it42_rows();
        ok($rowsAfter > $rowsBefore, 'no event was deleted, new ones were added (' . $rowsBefore . ' -> ' . $rowsAfter . ')');

        // Restore the very first snapshot: everything is back as it was.
        $list = ok_call('admin', 'get_activity_log_settings')->data;
        $oldest = count($list['snapshots']) - 1;
        ok($oldest >= 6, 'every change took a snapshot, got ' . count($list['snapshots']));
        eq('set_activity_log_settings', $list['snapshots'][$oldest]['source']);
        err_call('admin', 'restore_activity_log_settings', ['index' => 99, 'dry_run' => true], 'No snapshot 99');
        $plan = ok_call('admin', 'restore_activity_log_settings', ['index' => $oldest, 'confirm_shorter_retention' => true, 'dry_run' => true])->data;
        eq(true, $plan['dry_run']);
        eq($list['state_hash'], ok_call('admin', 'get_activity_log_settings')->data['state_hash'], 'the restore dry run changed nothing');
        $back = ok_call('admin', 'restore_activity_log_settings', ['index' => $oldest, 'confirm_shorter_retention' => true, 'expected_state_hash' => $list['state_hash']])->data;
        eq([], $back['not_restored']);
        foreach ($back['verified'] as $key => $verified) {
            eq(true, $verified, $key . ' restored');
        }
        $end = ok_call('admin', 'get_activity_log_settings')->data;
        eq($start['settings'], $end['settings']);
        eq($start['excluded_objects'], $end['excluded_objects']);
        eq($start['events']['disabled'], $end['events']['disabled']);
        eq($startHash, $end['state_hash'], 'the state is the one from before the changes');
    } finally {
        delete_option('divi5_mcp_activity_log_snapshots');
    }
});

it42('activitylog.audit_and_fixes', function () {
    delete_option('divi5_mcp_activity_log_snapshots');
    $storedDisabled = it42_option('disabled-alerts', null);
    try {
        $audit = ok_call('admin', 'audit_activity_log')->data;
        eq(true, $audit['active']);
        $checks = it42_checks($audit);
        foreach (['logging', 'retention', 'login_events', 'user_events', 'plugin_events', 'theme_events', 'file_events', 'file_integrity', 'log_size'] as $id) {
            ok(isset($checks[$id]), 'check ' . $id . ' is present');
            in_list($checks[$id]['status'], ['ok', 'info', 'warning', 'problem']);
        }
        eq('ok', $checks['logging']['status'], $checks['logging']['detail']);
        foreach (['login_events', 'user_events', 'plugin_events', 'theme_events', 'file_events'] as $id) {
            eq('ok', $checks[$id]['status'], $id . ': ' . $checks[$id]['detail']);
        }
        eq('ok', $checks['log_size']['status']);
        has($checks['log_size']['detail'], 'events');
        eq('info', $checks['file_integrity']['status']);
        eq(array_sum($audit['summary']), count($audit['checks']));
        has($audit['not_offered'], 'never done through the MCP');

        // Retention: what the audit says follows the setting, and its fix works.
        $state = ok_call('admin', 'get_activity_log_settings')->data;
        if ($state['settings']['retention']['value'] !== 'keep_all') {
            $state = ok_call('admin', 'set_activity_log_settings', ['changes' => ['retention' => 'keep_all'], 'expected_state_hash' => $state['state_hash']])->data;
        }
        $forever = it42_checks(ok_call('admin', 'audit_activity_log')->data);
        eq('warning', $forever['retention']['status']);
        has($forever['retention']['detail'], 'grows without limit');
        has($forever['retention']['fix'], 'confirm_shorter_retention');
        $set = ok_call('admin', 'set_activity_log_settings', ['changes' => ['retention' => '12 months'], 'confirm_shorter_retention' => true, 'expected_state_hash' => $state['state_hash']])->data;
        eq('ok', it42_checks(ok_call('admin', 'audit_activity_log')->data)['retention']['status']);

        // The owner switched key events off in wp-admin: the audit names them and its fix switches them on again.
        $disabled = array_values(array_unique(array_merge(it42_disabled(), [1002, 5001, 2046])));
        update_option('wsal_disabled-alerts', $disabled);
        wp_cache_flush();
        $broken = it42_checks(ok_call('admin', 'audit_activity_log')->data);
        eq('problem', $broken['login_events']['status']);
        has($broken['login_events']['fix'], '"events_enable": [1002]');
        eq('problem', $broken['plugin_events']['status']);
        eq('problem', $broken['file_events']['status']);
        eq('ok', $broken['user_events']['status']);
        $hash = ok_call('admin', 'get_activity_log_settings')->data['state_hash'];
        $fixed = ok_call('admin', 'set_activity_log_settings', ['events_enable' => [1002, 5001, 2046], 'expected_state_hash' => $hash])->data;
        eq(true, $fixed['verified']['events']);
        $healthy = it42_checks(ok_call('admin', 'audit_activity_log')->data);
        foreach (['login_events', 'plugin_events', 'file_events'] as $id) {
            eq('ok', $healthy[$id]['status'], $id);
        }
        // Restoring the snapshot from before that fix must not switch the protected events off again.
        $list = ok_call('admin', 'get_activity_log_settings')->data;
        $back = ok_call('admin', 'restore_activity_log_settings', ['index' => 0, 'expected_state_hash' => $list['state_hash']])->data;
        has(implode(' ', $back['not_restored']), 'protected events are not switched off');
        foreach ([1002, 5001, 2046] as $id) {
            not_in_list($id, it42_disabled(), 'event ' . $id . ' stays enabled');
        }

        // Logging switched off by the owner: reported as a problem; the MCP has no way to change the switch.
        update_option('wsal_db_logging_disabled', 'yes');
        wp_cache_flush();
        $off = it42_checks(ok_call('admin', 'audit_activity_log')->data);
        eq('problem', $off['logging']['status']);
        has($off['logging']['fix'], 'owner');
        err_call('admin', 'set_activity_log_settings', ['changes' => ['db_logging_disabled' => false], 'dry_run' => true], 'An AI must not be able to stop the record');
        delete_option('wsal_db_logging_disabled');
        wp_cache_flush();
        eq('ok', it42_checks(ok_call('admin', 'audit_activity_log')->data)['logging']['status']);

        // Back to the retention from before this scenario.
        $list = ok_call('admin', 'get_activity_log_settings')->data;
        $oldest = count($list['snapshots']) - 1;
        ok_call('admin', 'restore_activity_log_settings', ['index' => $oldest, 'confirm_shorter_retention' => true, 'expected_state_hash' => $list['state_hash']]);
    } finally {
        delete_option('wsal_db_logging_disabled');
        if ($storedDisabled === null) {
            delete_option('wsal_disabled-alerts');
        } else {
            update_option('wsal_disabled-alerts', $storedDisabled);
        }
        delete_option('divi5_mcp_activity_log_snapshots');
        wp_cache_flush();
    }
});

// Whatever ran in this phase: no PHP notice, warning or deprecation may come from divi5-mcp (the plugin's own are not ours).
scenario('debuglog.activitylog_nothing_from_divi5_mcp', function () {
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
}, ['phase' => 'activitylog']);
