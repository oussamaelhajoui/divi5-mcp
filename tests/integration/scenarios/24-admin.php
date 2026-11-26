<?php
// Admin tools: two-tier confirmation codes, audit log, fixed limits, hourly limit, settings/users/plugins groups and
// the wp-admin page. The groups plugins, users and settings ship switched off; the
// scenarios switch them on through the option divi5_mcp_groups and restore it afterwards. mu-plugins/fake-admin.php
// swallows mail, points the plugin health check at the web container itself, and raises the hourly limit of dangerous
// calls (option it_dangerous_per_hour, default 1000) so the scenarios do not run into it.

function it24_fresh(): void
{
    wp_cache_flush();
}

/** Switches groups on (others keep their stored value); returns the previous raw option for it24_restore(). */
function it24_enable(array $groups)
{
    it24_fresh();
    $before = get_option('divi5_mcp_groups', null);
    $stored = is_array($before) ? $before : [];
    foreach ($groups as $group) {
        $stored[$group] = true;
    }
    update_option('divi5_mcp_groups', $stored);
    return $before;
}

function it24_restore($before): void
{
    if ($before === null) {
        delete_option('divi5_mcp_groups');
    } else {
        update_option('divi5_mcp_groups', $before);
    }
    it24_fresh();
}

/** First call must be a preview with a code; the second call with the same arguments plus the code confirms. */
function it24_confirm(string $user, string $tool, array $args): array
{
    $first = ok_call($user, $tool, $args);
    ok(($first->data['requires_confirmation'] ?? null) === true, $tool . ': the first call asks for confirmation');
    $summary = (string) ($first->data['preview']['summary'] ?? '');
    ok(strpos($summary, 'PREVIEW (nothing has changed yet): ') === 0, $tool . ': preview line');
    ok(!array_key_exists('confirmation', $first->data), $tool . ': a single confirmation tier');
    has($first->data['next_step'], 'wait for their go-ahead');
    $code = (string) ($first->data['confirmation_code'] ?? '');
    ok(preg_match('/^[0-9a-f]{32}$/', $code) === 1, $tool . ': a 32-hex code');
    $second = call($user, $tool, $args + ['confirmation_code' => $code]);
    return [$first, $second];
}

/** A throw-away user with an application password, usable with call(). */
function it24_user(string $login, string $role): int
{
    $id = wp_insert_user(['user_login' => $login, 'user_pass' => wp_generate_password(24, true, true), 'user_email' => $login . '@example.test', 'role' => $role]);
    if (is_wp_error($id)) {
        it_fail('fixture user ' . $login . ': ' . $id->get_error_message());
    }
    $made = WP_Application_Passwords::create_new_application_password($id, ['name' => 'it24']);
    It::$creds[$login] = ['id' => (int) $id, 'pass' => $made[0]];
    return (int) $id;
}

function it24_drop_user(string $login): void
{
    require_once ABSPATH . 'wp-admin/includes/user.php';
    it24_fresh();
    $user = get_user_by('login', $login);
    if ($user) {
        wp_delete_user($user->ID, (int) It::$creds['admin']['id']);
    }
    unset(It::$creds[$login]);
}

function it24_log_rows(): array
{
    $db = it_wpdb();
    return (array) $db->get_results("SELECT * FROM {$db->prefix}divi5_mcp_log ORDER BY id ASC", ARRAY_A);
}

function it24_cookie(string $login): string
{
    it24_fresh();
    $user = get_user_by('login', $login);
    $expires = time() + 3600;
    $token = WP_Session_Tokens::get_instance($user->ID)->create($expires);
    return 'Cookie: ' . AUTH_COOKIE . '=' . rawurlencode(wp_generate_auth_cookie($user->ID, $expires, 'auth', $token))
        . '; ' . LOGGED_IN_COOKIE . '=' . rawurlencode(wp_generate_auth_cookie($user->ID, $expires, 'logged_in', $token));
}

scenario('admin.groups_off_by_default', function () {
    $names = tool_names('admin');
    foreach (['list_plugins', 'install_plugin', 'activate_plugin', 'list_users', 'create_user', 'delete_user', 'get_settings', 'update_settings', 'restore_settings'] as $tool) {
        not_in_list($tool, $names, $tool . ' is hidden while its group is off');
    }
    in_list('get_audit_log', $names);
    not_in_list('get_audit_log', tool_names('editor'), 'the audit log needs manage_options');
    $groups = ok_call('admin', 'site_info')->data['tool_groups'];
    foreach (['plugins', 'users', 'settings'] as $group) {
        ok(array_key_exists($group, $groups) && $groups[$group] === false, 'group ' . $group . ' exists and is off');
    }
    err_call('admin', 'update_settings', ['blogname' => 'x'], 'switched off');
});

scenario('admin.settings_confirmation_flow', function () {
    $before = it24_enable(['settings']);
    $title = get_option('blogname');
    it24_user('it24_admin2', 'administrator');
    try {
        $update = null;
        foreach (rpc('admin', 'tools/list')->json['result']['tools'] as $tool) {
            if ($tool['name'] === 'update_settings') {
                $update = $tool;
            }
        }
        ok($update !== null, 'update_settings is listed once the group is on');
        eq('string', $update['inputSchema']['properties']['confirmation_code']['type']);
        has($update['description'], 'wait for their go-ahead in the chat');
        lacks($update['description'], 'site owner');

        // the first call previews and changes nothing
        $first = ok_call('admin', 'update_settings', ['blogname' => 'IT24 Title']);
        ok(!array_key_exists('confirmation', $first->data), 'a single tier');
        has($first->data['preview']['summary'], 'blogname');
        it24_fresh();
        eq($title, get_option('blogname'), 'the preview changed nothing');

        $code = $first->data['confirmation_code'];
        $done = ok_call('admin', 'update_settings', ['blogname' => 'IT24 Title', 'confirmation_code' => $code]);
        eq('IT24 Title', $done->data['current']['blogname']);
        it24_fresh();
        eq('IT24 Title', get_option('blogname'));

        err_call('admin', 'update_settings', ['blogname' => 'IT24 Title', 'confirmation_code' => $code], 'already used');
        $p = ok_call('admin', 'update_settings', ['blogname' => 'IT24 A']);
        err_call('admin', 'update_settings', ['blogname' => 'IT24 B', 'confirmation_code' => $p->data['confirmation_code']], 'arguments differ');
        err_call('admin', 'update_settings', ['blogname' => 'IT24 A', 'confirmation_code' => $p->data['confirmation_code']], 'already used');
        $p = ok_call('admin', 'update_settings', ['blogname' => 'IT24 C']);
        err_call('it24_admin2', 'update_settings', ['blogname' => 'IT24 C', 'confirmation_code' => $p->data['confirmation_code']], 'another user');
        it24_fresh();
        eq('IT24 Title', get_option('blogname'), 'no refused attempt changed anything');

        $db = it_wpdb();
        $raw = (int) $db->get_var($db->prepare("SELECT COUNT(*) FROM {$db->options} WHERE option_value LIKE %s OR option_name LIKE %s", '%' . $db->esc_like($code) . '%', '%' . $db->esc_like($code) . '%'));
        eq(0, $raw, 'the plain agent code is not stored');
    } finally {
        update_option('blogname', $title);
        it24_drop_user('it24_admin2');
        it24_restore($before);
    }
});

scenario('admin.site_address', function () {
    $before = it24_enable(['settings']);
    it24_fresh();
    $home = get_option('home');
    $args = ['home' => 'https://it24-home.example.test'];
    try {
        $first = ok_call('admin', 'update_settings', $args);
        ok(preg_match('/^[0-9a-f]{32}$/', (string) ($first->data['confirmation_code'] ?? '')) === 1, 'the site address uses the normal two-step code');
        has(implode(' ', $first->data['preview']['warnings']), 'ALL visitors');
        err_call('admin', 'update_settings', $args + ['confirmation_code' => 'WRONG005'], 'not valid');
        it24_fresh();
        eq($home, get_option('home'), 'nothing changed');
        // a fresh request; the right code works, also for the restore (which touches home too)
        list(, $done) = it24_confirm('admin', 'update_settings', $args);
        ok(!$done->isError, 'home changed: ' . $done->text);
        has($done->data['warning'], 'redirected');
        it24_fresh();
        eq('https://it24-home.example.test', get_option('home'));
        list(, $restored) = it24_confirm('admin', 'restore_settings', ['index' => 0]);
        ok(!$restored->isError, 'restore: ' . $restored->text);
        it24_fresh();
        eq($home, get_option('home'), 'home restored');
    } finally {
        it24_fresh();
        if (get_option('home') !== $home) {
            update_option('home', $home);
        }
        it24_restore($before);
    }
});

scenario('admin.audit_log_redaction', function () {
    $before = it24_enable(['settings']);
    $profile = get_option('divi5_mcp_site_profile', null);
    try {
        $secret = 'SECRET-VALUE-' . wp_generate_password(12, false);
        err_call('admin', 'update_settings', ['blogname' => 'x', 'api_key' => $secret, 'password' => $secret], 'Allowed options');
        ok_call('admin', 'set_site_profile', ['location' => 'Teststad']);
        $rows = it24_log_rows();
        ok(count($rows) > 0, 'rows were written');
        lacks(json_encode($rows), $secret, 'a secret-looking argument value never reaches the table');
        $refused = null;
        $write = null;
        foreach ($rows as $row) {
            if ($row['tool'] === 'update_settings' && strpos($row['arguments'], 'api_key') !== false) {
                $refused = $row;
            }
            if ($row['tool'] === 'set_site_profile') {
                $write = $row;
            }
            ok(is_array(json_decode($row['arguments'], true)), 'stored arguments are valid JSON');
        }
        ok($refused !== null, 'the refused dangerous attempt is logged');
        eq('refused', $refused['outcome']);
        eq('dangerous', $refused['risk']);
        has($refused['arguments'], '[redacted]');
        eq('admin', $refused['user_login']);
        ok(preg_match('/^[0-9a-f]{64}$/', $refused['ip_hash']) === 1, 'the IP is stored as a hash');
        ok($write !== null && $write['risk'] === 'write' && $write['outcome'] === 'ok', 'a write is logged and its started row completed');

        // a row that stayed "started" is reported as did_not_finish
        $db = it_wpdb();
        $db->insert($db->prefix . 'divi5_mcp_log', ['created_at' => gmdate('Y-m-d H:i:s', time() - 900), 'user_id' => 1, 'user_login' => 'admin', 'tool' => 'it24_crash', 'tool_group' => 'site', 'risk' => 'dangerous', 'arguments' => '{}', 'outcome' => 'started']);
        $crash = ok_call('admin', 'get_audit_log', ['tool' => 'it24_crash'])->data['rows'];
        eq('did_not_finish', $crash[0]['outcome']);
        eq(1, ok_call('admin', 'get_audit_log', ['outcome' => 'did_not_finish', 'tool' => 'it24_crash'])->data['total']);

        $log = ok_call('admin', 'get_audit_log', ['tool' => 'update_settings', 'per_page' => 100])->data;
        in_list('refused', array_column($log['rows'], 'outcome'));
        lacks(json_encode($log), $secret);
        lacks(json_encode($log), 'ip_hash', 'get_audit_log does not return the IP hash');
        err_call('admin', 'get_audit_log', ['per_page' => 500], 'between 1 and 100');
        err_call('editor', 'get_audit_log', [], 'manage_options');
    } finally {
        if ($profile === null) {
            delete_option('divi5_mcp_site_profile');
        } else {
            update_option('divi5_mcp_site_profile', $profile, false);
        }
        it24_restore($before);
    }
});

scenario('admin.settings_rules', function () {
    $before = it24_enable(['settings']);
    try {
        $settings = ok_call('admin', 'get_settings')->data;
        eq(['blogname', 'blogdescription', 'timezone_string', 'date_format', 'time_format', 'start_of_week', 'WPLANG', 'posts_per_page', 'default_comment_status', 'comment_moderation', 'blog_public', 'permalink_structure', 'home', 'show_on_front', 'page_on_front', 'page_for_posts'], array_keys($settings['settings']));
        foreach (['siteurl', 'admin_email', 'users_can_register', 'default_role'] as $option) {
            err_call('admin', 'update_settings', [$option => 'x'], 'Allowed options');
        }
        err_call('admin', 'update_settings', ['timezone_string' => 'Mars/Base'], 'time zone');
        err_call('admin', 'update_settings', ['posts_per_page' => 0], '1 to 100');
        err_call('admin', 'update_settings', ['home' => 'http://example.test'], 'https');
        err_call('admin', 'update_settings', ['WPLANG' => 'xx_XX'], 'not installed');
        err_call('admin', 'update_settings', ['blogname' => get_option('blogname')], 'already set');
        err_call('admin', 'update_settings', ['show_on_front' => 'page', 'page_on_front' => 0], 'needs page_on_front');
        $page = make_post(['status' => 'publish', 'title' => 'it24 front']);
        err_call('admin', 'update_settings', ['show_on_front' => 'page', 'page_on_front' => $page, 'page_for_posts' => $page], 'different pages');
        err_call('admin', 'update_settings', ['page_on_front' => make_post(['status' => 'draft'])], 'published page');
        $public = ok_call('admin', 'update_settings', ['blog_public' => false])->data;
        has(implode(' ', $public['preview']['warnings']), 'NOT to index');
        ok(isset($public['confirmation_code']), 'a two-step code');
        err_call('admin', 'restore_settings', ['index' => 99], 'No settings snapshot');
    } finally {
        it24_restore($before);
    }
});

scenario('admin.users', function () {
    $before = it24_enable(['users']);
    add_role('it24_manager', 'IT24 manager', ['read' => true, 'list_users' => true, 'create_users' => true, 'edit_users' => true, 'promote_users' => true, 'delete_users' => true]);
    add_role('it24_lister', 'IT24 lister', ['read' => true, 'list_users' => true]);
    $boss = it24_user('it24_boss', 'administrator');
    it24_user('it24_manager1', 'it24_manager');
    it24_user('it24_lister1', 'it24_lister');
    $writer = it24_user('it24_writer', 'author');
    $adminId = (int) It::$creds['admin']['id'];
    try {
        // list: no e-mail by default; include_email needs edit_users and is logged
        $plain = ok_call('admin', 'list_users', ['per_page' => 100]);
        eq(false, $plain->data['emails_shown']);
        lacks($plain->text, '@example.test', 'no e-mail by default');
        $list = ok_call('admin', 'list_users', ['per_page' => 100, 'include_email' => true]);
        ok($list->data['emails_shown'] === true && isset($list->data['users'][0]['email']), 'e-mail on request');
        $logged = ok_call('admin', 'get_audit_log', ['tool' => 'list_users'])->data;
        ok($logged['total'] >= 1 && $logged['rows'][0]['risk'] === 'read', 'the e-mail read is in the audit log');
        err_call('it24_lister1', 'list_users', ['include_email' => true], 'edit_users');
        $low = ok_call('it24_lister1', 'list_users', ['per_page' => 100]);
        lacks($low->text, '@example.test');
        foreach ([$list->text, $low->text] as $text) {
            lacks($text, 'user_pass');
            lacks($text, '$P$');
            lacks($text, '$wp$');
        }

        // create with WordPress's own mail, no password in the answer
        update_option('it_admin_mails', 0);
        list($p, $created) = it24_confirm('admin', 'create_user', ['login' => 'it24_newbie', 'email' => 'it24_newbie@example.test', 'role' => 'contributor', 'send_notification' => true]);
        has($p->data['preview']['summary'], 'which can: ');
        has($p->data['preview']['summary'], 'edit_posts');
        ok(!$created->isError, 'create_user: ' . $created->text);
        $newId = (int) $created->data['user_id'];
        It::$creds['it24_newbie'] = ['id' => $newId, 'pass' => 'none'];
        lacks($created->text, '$P$');
        has($created->data['password'], 'not shown');
        it24_fresh();
        eq(['contributor'], array_values(get_userdata($newId)->roles));
        ok((int) get_option('it_admin_mails') >= 1, 'the set-password mail was sent');
        err_call('admin', 'create_user', ['login' => 'it24_x', 'email' => 'x@example.test', 'role' => 'author', 'password' => 'pw'], 'at least 12');

        // update: names and role; e-mail and password refused
        list($np, $named) = it24_confirm('admin', 'update_user', ['user_id' => $newId, 'display_name' => 'Nieuwe Naam']);
        ok(!$named->isError, 'rename: ' . $named->text);
        list($rp, $upd) = it24_confirm('admin', 'update_user', ['user_id' => $newId, 'role' => 'author']);
        ok(!$upd->isError, 'role change: ' . $upd->text);
        it24_fresh();
        eq(['author'], array_values(get_userdata($newId)->roles));
        eq('Nieuwe Naam', get_userdata($newId)->display_name);
        err_call('admin', 'update_user', ['user_id' => $newId, 'user_email' => 'a@b.test'], 'never changed');
        err_call('admin', 'update_user', ['user_id' => $newId, 'user_pass' => 'pw'], 'never changed');

        // the own account and the admin_email user are protected accounts
        err_call('admin', 'update_user', ['user_id' => $adminId, 'role' => 'author'], 'connected account');
        err_call('admin', 'delete_user', ['user_id' => $adminId, 'reassign_to' => $newId], 'protected account');
        err_call('it24_manager1', 'delete_user', ['user_id' => $adminId, 'reassign_to' => $newId], 'protected account');
        err_call('it24_manager1', 'update_user', ['user_id' => $adminId, 'role' => 'author'], 'protected account');
        // a user manager cannot touch an administrator, who has capabilities it lacks
        err_call('it24_manager1', 'delete_user', ['user_id' => $boss, 'reassign_to' => $newId], 'capabilities you do not have');

        // role escalation by a user manager without those capabilities
        err_call('it24_manager1', 'create_user', ['login' => 'it24_esc', 'email' => 'esc@example.test', 'role' => 'author'], 'capabilities you do not have');
        err_call('it24_manager1', 'create_user', ['login' => 'it24_esc', 'email' => 'esc@example.test', 'role' => 'administrator'], 'capabilities you do not have');
        err_call('it24_manager1', 'update_user', ['user_id' => $newId, 'role' => 'administrator'], 'capabilities you do not have');

        // delete with reassignment: content moves, nothing deleted
        $post = make_post(['author' => $writer, 'title' => 'it24 owned']);
        err_call('admin', 'delete_user', ['user_id' => $writer], 'reassign_to');
        list($dp, $deleted) = it24_confirm('admin', 'delete_user', ['user_id' => $writer, 'reassign_to' => $newId]);
        ok(($dp->data['preview']['content_to_reassign']['page'] ?? 0) >= 1, 'the preview counts the content');
        ok(!$deleted->isError, 'delete_user: ' . $deleted->text);
        unset(It::$creds['it24_writer']);
        it24_fresh();
        ok(get_userdata($writer) === false, 'the user is gone');
        eq((string) $newId, field_of($post, 'post_author'), 'the content was reassigned');
    } finally {
        foreach (['it24_boss', 'it24_manager1', 'it24_lister1', 'it24_writer', 'it24_newbie', 'it24_x', 'it24_esc'] as $login) {
            if (!isset(It::$creds[$login])) {
                It::$creds[$login] = ['id' => 0, 'pass' => ''];
            }
            it24_drop_user($login);
        }
        remove_role('it24_manager');
        remove_role('it24_lister');
        delete_option('it_admin_mails');
        it24_restore($before);
    }
});

scenario('admin.administrators', function () {
    $before = it24_enable(['users']);
    $boss = it24_user('it24_boss2', 'administrator');
    $sub = it24_user('it24_sub', 'subscriber');
    $owner = it24_user('it24_owner', 'administrator'); // gets the site's admin_email below
    $listed = it24_user('it24_listed', 'administrator');
    $adminId = (int) It::$creds['admin']['id'];
    $adminEmail = get_option('admin_email');
    $protectedBefore = get_option('divi5_mcp_protected_users', null);
    try {
        update_option('admin_email', 'it24_owner@example.test');
        update_option('divi5_mcp_protected_users', [$listed]);
        it24_fresh();

        // protected accounts are marked and refused
        $listing = [];
        foreach (ok_call('admin', 'list_users', ['per_page' => 100])->data['users'] as $row) {
            $listing[$row['id']] = $row['protected'];
        }
        ok($listing[$adminId] === true && $listing[$owner] === true && $listing[$listed] === true, 'protected accounts are marked');
        ok($listing[$boss] === false && $listing[$sub] === false, 'other users are not');
        $info = ok_call('admin', 'site_info')->data;
        eq(true, $info['user']['protected']);
        in_list($listed, array_column($info['protected_users'], 'id'));
        lacks(json_encode($info['protected_users']), '@example.test', 'no e-mail in site_info');
        foreach ([$adminId, $owner, $listed] as $id) {
            err_call('admin', 'delete_user', ['user_id' => $id, 'reassign_to' => $sub], 'protected account');
            err_call('admin', 'update_user', ['user_id' => $id, 'role' => 'subscriber'], 'protected account');
            err_call('admin', 'update_user', ['user_id' => $id, 'display_name' => 'X'], 'protected account');
        }

        // create an administrator: capitals in the preview, nothing without the code, no password, mail forced
        update_option('it_admin_mails', 0);
        $args = ['login' => 'it24_newadmin', 'email' => 'it24_newadmin@example.test', 'role' => 'administrator'];
        err_call('admin', 'create_user', $args + ['password' => 'x'], 'at least 12');
        err_call('admin', 'create_user', $args + ['user_pass' => 'x'], 'generate_password');
        $first = ok_call('admin', 'create_user', $args);
        has($first->data['preview']['summary'], 'THIS GRANTS FULL CONTROL OF THE SITE');
        in_list('manage_options', $first->data['preview']['role_capabilities'], 'the preview lists the capabilities');
        has($first->data['preview']['details']['notification'], 'always');
        it24_fresh();
        ok(get_user_by('login', 'it24_newadmin') === false, 'without the code no user exists');
        $created = call('admin', 'create_user', $args + ['confirmation_code' => $first->data['confirmation_code']]);
        ok(!$created->isError, 'create administrator: ' . $created->text);
        It::$creds['it24_newadmin'] = ['id' => (int) $created->data['user_id'], 'pass' => 'none'];
        eq(true, $created->data['privileged']);
        has($created->data['notification'], 'always true');
        eq(true, $created->data['notified'], 'creating an administrator is e-mailed to the site administrator');
        lacks($created->text, '$P$');
        it24_fresh();
        eq(['administrator'], array_values(get_userdata((int) $created->data['user_id'])->roles), 'the administrator exists');
        ok((int) get_option('it_admin_mails') >= 1, 'the set-password mail was sent although send_notification was not given');
        $rows = ok_call('admin', 'get_audit_log', ['tool' => 'create_user', 'outcome' => 'ok'])->data['rows'];
        eq('dangerous', $rows[0]['risk'] ?? null, 'audited as dangerous');

        // promote a subscriber to administrator
        list($pp, $promoted) = it24_confirm('admin', 'update_user', ['user_id' => $sub, 'role' => 'administrator']);
        has($pp->data['preview']['summary'], 'THIS GRANTS FULL CONTROL OF THE SITE');
        ok(!$promoted->isError, 'promote: ' . $promoted->text);
        it24_fresh();
        eq(['administrator'], array_values(get_userdata($sub)->roles), 'the subscriber is an administrator now');

        // another (unprotected) administrator can be demoted and deleted
        list($dp, $demoted) = it24_confirm('admin', 'update_user', ['user_id' => $boss, 'role' => 'editor']);
        has($dp->data['preview']['summary'], 'THIS REMOVES ADMINISTRATOR RIGHTS');
        ok(!$demoted->isError, 'demote: ' . $demoted->text);
        it24_fresh();
        eq(['editor'], array_values(get_userdata($boss)->roles), 'the administrator was demoted');
        $post = make_post(['author' => $sub, 'title' => 'it24 admin owned']);
        err_call('admin', 'delete_user', ['user_id' => $sub], 'reassign_to');
        err_call('admin', 'delete_user', ['user_id' => $sub, 'reassign_to' => $sub], 'another user');
        list($xp, $deleted) = it24_confirm('admin', 'delete_user', ['user_id' => $sub, 'reassign_to' => $boss]);
        has($xp->data['preview']['summary'], 'THIS DELETES AN ADMINISTRATOR ACCOUNT');
        ok(!$deleted->isError, 'delete administrator: ' . $deleted->text);
        unset(It::$creds['it24_sub']);
        it24_fresh();
        ok(get_userdata($sub) === false, 'the administrator is gone');
        eq((string) $boss, field_of($post, 'post_author'), 'the content was reassigned');
        // a user without content needs no reassign_to
        list(, $noContent) = it24_confirm('admin', 'delete_user', ['user_id' => (int) $created->data['user_id']]);
        ok(!$noContent->isError, 'delete without content: ' . $noContent->text);
        unset(It::$creds['it24_newadmin']);
    } finally {
        update_option('admin_email', $adminEmail);
        if ($protectedBefore === null) {
            delete_option('divi5_mcp_protected_users');
        } else {
            update_option('divi5_mcp_protected_users', $protectedBefore);
        }
        foreach (['it24_boss2', 'it24_sub', 'it24_newadmin', 'it24_owner', 'it24_listed'] as $login) {
            if (!isset(It::$creds[$login])) {
                It::$creds[$login] = ['id' => 0, 'pass' => ''];
            }
            it24_drop_user($login);
        }
        delete_option('it_admin_mails');
        it24_restore($before);
    }
});
scenario('admin.passwords', function () {
    $before = it24_enable(['users']);
    $target = it24_user('it24_pw', 'author');
    $adminId = (int) It::$creds['admin']['id'];
    $given = 'Blauwe-Fiets-' . wp_generate_password(8, false) . '-Zon';
    try {
        err_call('admin', 'set_user_password', ['user_id' => $target], 'generate');
        err_call('admin', 'set_user_password', ['user_id' => $target, 'password' => 'Password1234'], 'common pattern');
        err_call('admin', 'set_user_password', ['user_id' => $adminId, 'generate' => true], 'protected account');
        err_call('admin', 'set_user_password', ['user_id' => $target, 'password' => $given, 'generate' => true], 'not both');

        // a given password: masked in the preview and the audit log, sessions end, app passwords revoked on request
        WP_Session_Tokens::get_instance($target)->create(time() + 3600);
        list($p, $done) = it24_confirm('admin', 'set_user_password', ['user_id' => $target, 'password' => $given, 'revoke_application_passwords' => true]);
        lacks($p->text, $given, 'the password is not in the preview');
        has($p->data['preview']['summary'], 'hidden');
        ok(!$done->isError, 'set password: ' . $done->text);
        lacks($done->text, $given, 'the given password is not echoed');
        eq(1, $done->data['application_passwords_revoked']);
        eq(true, $done->data['notified'], 'the site administrator was e-mailed');
        eq(true, $done->data['user_notified'], 'the user got the password-changed notice');
        it24_fresh();
        ok(wp_check_password($given, get_userdata($target)->user_pass, $target), 'the new password works');
        eq([], WP_Session_Tokens::get_instance($target)->get_all(), 'all sessions ended');
        eq([], WP_Application_Passwords::get_user_application_passwords($target), 'application passwords revoked');
        $rows = it24_log_rows();
        lacks(json_encode($rows), $given, 'the password never reaches the audit log');
        $db = it_wpdb();
        eq(0, (int) $db->get_var($db->prepare("SELECT COUNT(*) FROM {$db->options} WHERE option_value LIKE %s", '%' . $db->esc_like($given) . '%')), 'nor any option');

        // generate: shown once in the confirmed result only
        list($gp, $gen) = it24_confirm('admin', 'set_user_password', ['user_id' => $target, 'generate' => true]);
        ok(!$gen->isError, 'generate: ' . $gen->text);
        $made = (string) $gen->data['password'];
        eq(24, strlen($made));
        has($gen->data['password_note'], 'show it to the user once');
        lacks($gp->text, $made);
        it24_fresh();
        ok(wp_check_password($made, get_userdata($target)->user_pass, $target), 'the generated password works');
        lacks(json_encode(it24_log_rows()), $made, 'the generated password is not logged');

        // create_user with a generated password
        list(, $created) = it24_confirm('admin', 'create_user', ['login' => 'it24_pwnew', 'email' => 'it24_pwnew@example.test', 'role' => 'subscriber', 'generate_password' => true]);
        ok(!$created->isError, 'create with password: ' . $created->text);
        It::$creds['it24_pwnew'] = ['id' => (int) $created->data['user_id'], 'pass' => 'none'];
        it24_fresh();
        ok(wp_check_password((string) $created->data['password'], get_userdata((int) $created->data['user_id'])->user_pass), 'the generated password of the new user works');
    } finally {
        foreach (['it24_pw', 'it24_pwnew'] as $login) {
            if (!isset(It::$creds[$login])) {
                It::$creds[$login] = ['id' => 0, 'pass' => ''];
            }
            it24_drop_user($login);
        }
        it24_restore($before);
    }
});
scenario('admin.plugins', function () {
    $before = it24_enable(['plugins']);
    $dir = WP_PLUGIN_DIR;
    $fixtures = [
        'it24-dummy/it24-dummy.php' => "<?php\n/**\n * Plugin Name: IT24 Dummy\n * Version: 1.0.0\n * Author: IT\n */\n",
        // "Fatal" for every request after activation (a 500 from init) without writing a PHP error to the debug log.
        'it24-broken/it24-broken.php' => "<?php\n/**\n * Plugin Name: IT24 Broken\n * Version: 1.0.0\n */\nadd_action('init', function () { status_header(500); echo 'it24 broken'; exit; }, 0);\n",
        // Stands in for a security plugin (protected: its deactivation preview warns).
        'limit-login-attempts-reloaded/limit-login-attempts-reloaded.php' => "<?php\n/**\n * Plugin Name: IT24 Fake Login Limiter\n * Version: 1.0.0\n */\n",
    ];
    foreach ($fixtures as $file => $code) {
        @mkdir($dir . '/' . dirname($file));
        file_put_contents($dir . '/' . $file, $code);
    }
    try {
        $byFile = [];
        foreach (ok_call('admin', 'list_plugins')->data['plugins'] as $plugin) {
            $byFile[$plugin['file']] = $plugin;
        }
        ok(isset($byFile['it24-dummy/it24-dummy.php']) && $byFile['it24-dummy/it24-dummy.php']['active'] === false, 'the dummy plugin is listed, inactive');
        eq('locked', $byFile['divi5-mcp/divi5-mcp.php']['protected']);
        eq('security', $byFile['limit-login-attempts-reloaded/limit-login-attempts-reloaded.php']['protected']);
        eq(false, $byFile['it24-dummy/it24-dummy.php']['protected']);

        err_call('admin', 'deactivate_plugin', ['plugin' => 'divi5-mcp'], 'fixed limit');
        err_call('admin', 'delete_plugin', ['plugin' => 'divi5-mcp/divi5-mcp.php'], 'fixed limit');
        err_call('admin', 'update_plugin', ['plugin' => 'divi5-mcp'], 'fixed limit');
        err_call('admin', 'install_plugin', ['slug' => 'x', 'url' => 'https://evil.test/x.zip'], 'never from a URL');
        err_call('admin', 'install_plugin', ['slug' => '../x'], 'slug');
        err_call('admin', 'install_plugin', ['slug' => 'it24-dummy'], 'already installed');
        err_call('editor', 'list_plugins', [], 'activate_plugins');

        // activate / deactivate / delete the dummy
        list($ap, $act) = it24_confirm('admin', 'activate_plugin', ['plugin' => 'it24-dummy']);
        has(implode(' ', $ap->data['preview']['warnings']), 'wp-content/plugins/it24-dummy');
        ok(!$act->isError, 'activate: ' . $act->text);
        ok($act->data['health_check']['healthy'] === true, 'health check passed');
        eq(3, count($act->data['health_check']['checked']), 'home, REST route and wp-login.php were loaded');
        it24_fresh();
        in_list('it24-dummy/it24-dummy.php', (array) get_option('active_plugins'));
        err_call('admin', 'delete_plugin', ['plugin' => 'it24-dummy'], 'deactivate it first');
        list($dap, $deact) = it24_confirm('admin', 'deactivate_plugin', ['plugin' => 'it24-dummy']);
        ok(!$deact->isError, 'deactivate: ' . $deact->text);
        it24_fresh();
        not_in_list('it24-dummy/it24-dummy.php', (array) get_option('active_plugins'));
        list($dp, $del) = it24_confirm('admin', 'delete_plugin', ['plugin' => 'it24-dummy']);
        has($dp->data['preview']['cannot_be_undone'], 'permanently');
        ok(!$del->isError, 'delete: ' . $del->text);
        clearstatcache();
        ok(!file_exists($dir . '/it24-dummy/it24-dummy.php'), 'the files are gone');

        // a security plugin: deactivating it warns in the preview
        list(, $secOn) = it24_confirm('admin', 'activate_plugin', ['plugin' => 'limit-login-attempts-reloaded']);
        ok(!$secOn->isError, 'activate the security stand-in: ' . $secOn->text);
        list($sp, $secOff) = it24_confirm('admin', 'deactivate_plugin', ['plugin' => 'limit-login-attempts-reloaded']);
        has(implode(' ', $sp->data['preview']['warnings']), 'SECURITY OR LOGIN-PROTECTION PLUGIN');
        ok(!$secOff->isError, 'deactivate the security stand-in: ' . $secOff->text);

        // a plugin that breaks the site is switched off again
        list(, $broken) = it24_confirm('admin', 'activate_plugin', ['plugin' => 'it24-broken']);
        ok($broken->isError, 'activating a breaking plugin is reported as an error');
        has($broken->text, 'DEACTIVATED again automatically');
        has($broken->text, '500');
        it24_fresh();
        not_in_list('it24-broken/it24-broken.php', (array) get_option('active_plugins'));
        eq(200, it_http('GET', '/wp-json/')->status, 'the site works again');

        // a real install from WordPress.org, when the network allows it
        $online = @file_get_contents('https://api.wordpress.org/plugins/info/1.2/?action=plugin_information&request%5Bslug%5D=hello-dolly', false, stream_context_create(['http' => ['timeout' => 10]]));
        if ($online === false) {
            echo "    [it] NOTE: WordPress.org not reachable; the real install_plugin check was skipped.\n";
            return;
        }
        list($ip, $inst) = it24_confirm('admin', 'install_plugin', ['slug' => 'hello-dolly']);
        has($ip->data['preview']['summary'], 'NOT activated');
        ok(isset($ip->data['preview']['details']['active_installs']), 'the preview shows active installs');
        ok(!$inst->isError, 'install: ' . $inst->text);
        clearstatcache();
        ok(is_dir($dir . '/hello-dolly'), 'hello-dolly is on disk');
        it24_fresh();
        not_in_list($inst->data['file'], (array) get_option('active_plugins'), 'installed, not activated');
        err_call('admin', 'update_plugin', ['plugin' => 'hello-dolly'], 'No update');
        list(, $rm) = it24_confirm('admin', 'delete_plugin', ['plugin' => 'hello-dolly']);
        ok(!$rm->isError, 'delete hello-dolly: ' . $rm->text);
    } finally {
        it24_fresh();
        $active = (array) get_option('active_plugins');
        $kept = array_values(array_diff($active, array_merge(array_keys($fixtures), ['hello-dolly/hello.php'])));
        if ($kept !== $active) {
            update_option('active_plugins', $kept);
        }
        foreach (array_keys($fixtures) as $file) {
            @unlink($dir . '/' . $file);
            @rmdir($dir . '/' . dirname($file));
        }
        it24_restore($before);
    }
});

scenario('admin.hourly_limit', function () {
    $before = it24_enable(['settings']);
    it24_user('it24_rl', 'administrator');
    update_option('it_dangerous_per_hour', 20);
    $profile = get_option('divi5_mcp_site_profile', null);
    try {
        for ($i = 1; $i <= 20; $i++) {
            $r = call('it24_rl', 'update_settings', ['blogname' => 'IT24 limit ' . $i]);
            ok(!$r->isError, 'dangerous call ' . $i . ' is allowed: ' . $r->text);
        }
        for ($i = 21; $i <= 24; $i++) {
            err_call('it24_rl', 'update_settings', ['blogname' => 'IT24 limit ' . $i], 'more than 20 calls');
        }
        ok_call('it24_rl', 'set_site_profile', ['location' => 'Teststad']);
        $limited = ok_call('admin', 'get_audit_log', ['user' => 'it24_rl', 'outcome' => 'rate_limited'])->data;
        eq(1, $limited['total'], 'calls over the limit are logged at most once a minute');
    } finally {
        delete_option('it_dangerous_per_hour');
        if ($profile === null) {
            delete_option('divi5_mcp_site_profile');
        } else {
            update_option('divi5_mcp_site_profile', $profile, false);
        }
        it24_drop_user('it24_rl');
        it24_restore($before);
    }
});

scenario('admin.log_cap', function () {
    $before = it24_enable(['settings']);
    it24_user('it24_cap', 'administrator');
    update_option('it_log_cap', 3);
    $profile = get_option('divi5_mcp_site_profile', null);
    try {
        for ($i = 1; $i <= 6; $i++) {
            ok_call('it24_cap', 'set_site_profile', ['location' => 'Plaats ' . $i]); // the calls still run
        }
        ok_call('it24_cap', 'update_settings', ['blogname' => 'IT24 cap']);
        $rows = ok_call('admin', 'get_audit_log', ['user' => 'it24_cap', 'per_page' => 100])->data['rows'];
        $outcomes = array_count_values(array_column($rows, 'outcome'));
        eq(3, $outcomes['ok'] ?? 0, 'three rows up to the cap');
        eq(1, $outcomes['log_limit'] ?? 0, 'one limit notice');
        eq(1, $outcomes['preview'] ?? 0, 'dangerous calls are always logged');
        eq(5, count($rows));
        it24_fresh();
        eq('Plaats 6', get_option('divi5_mcp_site_profile')['location'] ?? null, 'calls beyond the cap still ran');
    } finally {
        delete_option('it_log_cap');
        if ($profile === null) {
            delete_option('divi5_mcp_site_profile');
        } else {
            update_option('divi5_mcp_site_profile', $profile, false);
        }
        it24_drop_user('it24_cap');
        it24_restore($before);
    }
});

scenario('admin.settings_page', function () {
    $page = '/wp-admin/options-general.php?page=divi5-mcp';
    $groupsBefore = it24_enable(['settings']);
    try {
        // a pending confirmation is not shown in wp-admin (there are no owner-only codes)
        $code = ok_call('admin', 'update_settings', ['home' => 'https://it24-page.example.test'])->data['confirmation_code'];
        $r = it_http('GET', $page, null, [it24_cookie('admin')]);
        eq(200, $r->status, 'the page renders for an administrator');
        lacks($r->raw, 'Pending confirmations');
        lacks($r->raw, $code, 'no code in wp-admin');
    } finally {
        it24_restore($groupsBefore);
    }
    has($r->raw, 'http://' . IT_HOST . IT_MCP, 'the endpoint URL');
    has($r->raw, 'claude mcp add');
    has($r->raw, 'BASE64_OF_USERNAME:APPLICATION_PASSWORD');
    has($r->raw, 'run any code a plugin can run');
    has($r->raw, 'Protected accounts');
    has($r->raw, 'not against a fully compromised agent');
    lacks($r->raw, 'name="lockdown"', 'the application-password lock-down setting is gone');
    foreach (It::$creds as $login => $cred) {
        if (strlen((string) $cred['pass']) > 10) {
            lacks($r->raw, (string) $cred['pass'], 'no application password of ' . $login);
        }
    }
    has($r->raw, 'Audit log');
    eq(403, it_http('GET', $page, null, [it24_cookie('editor')])->status, 'refused for an editor');

    $cookie = it24_cookie('admin');
    it24_fresh();
    $before = get_option('divi5_mcp_groups', null);
    $on = [];
    foreach (ok_call('admin', 'site_info')->data['tool_groups'] as $group => $enabled) {
        if ($enabled) {
            $on[$group] = '1';
        }
    }
    $post = function (array $fields) use ($cookie) {
        return it_http('POST', '/wp-admin/admin-post.php', http_build_query($fields), [$cookie, 'Content-Type: application/x-www-form-urlencoded']);
    };
    try {
        $fresh = it_http('GET', $page, null, [$cookie]);
        // The page holds several forms (update check, groups, PageSpeed key): take the nonce of the groups form.
        ok(preg_match('/value="divi5_mcp_save_groups">.*?name="_wpnonce" value="([0-9a-f]+)"/s', $fresh->raw, $m) === 1, 'the groups form carries a nonce');
        $nonce = $m[1];

        $ok = $post(['action' => 'divi5_mcp_save_groups', '_wpnonce' => $nonce, 'groups' => $on + ['plugins' => '1'], 'understood' => ['plugins' => '1']]);
        eq(302, $ok->status, 'saved and redirected');
        it24_fresh();
        ok(!empty(get_option('divi5_mcp_groups')['plugins']), 'plugins switched on through the form');
        in_list('list_plugins', tool_names('admin'));

        $half = $post(['action' => 'divi5_mcp_save_groups', '_wpnonce' => $nonce, 'groups' => $on + ['plugins' => '1', 'users' => '1']]);
        eq(302, $half->status);
        has((string) ($half->headers['location'] ?? ''), 'divi5_mcp_refused=users');
        it24_fresh();
        ok(empty(get_option('divi5_mcp_groups')['users']), 'a dangerous group needs "I understand"');

        eq(403, $post(['action' => 'divi5_mcp_save_groups', 'groups' => ['site' => '1']])->status, 'no nonce: refused');
        eq(403, $post(['action' => 'divi5_mcp_save_groups', '_wpnonce' => 'deadbeef00', 'groups' => ['site' => '1']])->status, 'a wrong nonce: refused');
        it24_fresh();
        ok(!empty(get_option('divi5_mcp_groups')['pages']), 'the refused posts changed nothing');
    } finally {
        it24_restore($before);
    }
});
