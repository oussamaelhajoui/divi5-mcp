<?php
// Hardening: audit_hardening (checklist shape), apply_hardening (dry run, options, switches enforced by Wp\Hardening as
// seen by anonymous visitors) and restore_hardening. The audit's loopback requests reach the web container through
// mu-plugins/fake-admin.php (divi5_mcp_loopback_urls).

function it25_xmlrpc(): ItResp
{
    $xml = '<?xml version="1.0"?><methodCall><methodName>system.listMethods</methodName><params></params></methodCall>';
    return it_http('POST', '/xmlrpc.php', $xml, ['Content-Type: text/xml']);
}

scenario('hardening.audit_apply_restore', function () {
    $keep = [];
    foreach (['default_comment_status', 'default_ping_status', 'default_pingback_flag', 'comment_registration', 'users_can_register', 'default_role', 'divi5_mcp_hardening', 'divi5_mcp_hardening_snapshots'] as $option) {
        $keep[$option] = get_option($option, null);
    }
    update_option('users_can_register', '1');
    update_option('default_comment_status', 'open');
    $post = make_post(['status' => 'publish', 'title' => 'it25 open comments']);
    $page = make_post(['status' => 'publish', 'title' => 'it25 closed']);
    wp_update_post(['ID' => $post, 'comment_status' => 'open', 'ping_status' => 'open']);
    wp_update_post(['ID' => $page, 'comment_status' => 'closed', 'ping_status' => 'closed']);
    it24_fresh();
    $items = ['close_comments_default', 'close_comments_existing', 'comment_registration', 'users_can_register', 'disable_xmlrpc', 'hide_rest_users', 'block_author_enumeration', 'hide_user_sitemap', 'hide_version', 'disable_file_editor', 'disable_comments'];
    try {
        in_list('audit_hardening', tool_names('admin'));
        not_in_list('audit_hardening', tool_names('editor'), 'needs manage_options');

        // audit shape
        $audit = ok_call('admin', 'audit_hardening')->data;
        ok(count($audit['items']) >= 25, 'a full checklist');
        $byId = [];
        foreach ($audit['items'] as $item) {
            eq(['id', 'title', 'status', 'current', 'recommended', 'can_fix', 'how'], array_keys($item), 'item shape of ' . $item['id']);
            in_list($item['status'], ['ok', 'warn', 'fail', 'unknown']);
            $byId[$item['id']] = $item;
        }
        foreach ($items as $id) {
            ok(isset($byId[$id]) && $byId[$id]['can_fix'] === true, $id . ' is fixable');
        }
        eq('warn', $byId['users_can_register']['status']);
        eq('warn', $byId['hide_rest_users']['status'], 'anonymous /wp/v2/users answered 200 by loopback');
        eq(false, $byId['debug_display']['can_fix']);
        lacks(json_encode($audit), '@example.test', 'no e-mail addresses in the audit');

        // anonymous baseline
        eq(200, it_http('GET', '/wp-json/wp/v2/users')->status);
        lacks(it25_xmlrpc()->raw, 'faultCode', 'XML-RPC answers before');
        has(it_http('GET', '/')->raw, 'name="generator"');

        // dry run changes nothing
        $dry = ok_call('admin', 'apply_hardening', ['items' => $items, 'dry_run' => true])->data;
        eq(true, $dry['dry_run']);
        has(implode(' ', $dry['warnings']), 'breaks the WordPress mobile app and Jetpack');
        ok($dry['posts_to_close'] >= 1, 'the dry run counts open posts');
        it24_fresh();
        eq('1', (string) get_option('users_can_register'), 'dry run: registration unchanged');
        eq('open', get_post_field('comment_status', $post));
        eq(200, it_http('GET', '/wp-json/wp/v2/users')->status, 'dry run: no switch on');
        err_call('admin', 'apply_hardening', ['items' => ['enable_registration']], 'Valid ids');

        // apply
        $done = ok_call('admin', 'apply_hardening', ['items' => $items])->data;
        eq(0, $done['snapshot_index']);
        ok($done['posts_closed'] >= 1, 'posts were closed');
        it24_fresh();
        clean_post_cache($post);
        eq('closed', get_option('default_comment_status'));
        eq('0', (string) get_option('users_can_register'));
        eq('1', (string) get_option('comment_registration'));
        eq('closed', get_post_field('comment_status', $post));
        eq('closed', get_post_field('ping_status', $post));
        $autoload = it_wpdb()->get_var(it_wpdb()->prepare('SELECT autoload FROM ' . it_wpdb()->options . ' WHERE option_name = %s', 'divi5_mcp_hardening'));
        in_list($autoload, ['yes', 'on', 'auto-on', 'auto'], 'the switch option is autoloaded');

        // enforced switches, seen by anonymous visitors
        $users = it_http('GET', '/wp-json/wp/v2/users');
        in_list($users->status, [401, 403], '/wp/v2/users is refused for anonymous visitors');
        in_list(it_http('GET', '/?rest_route=/wp/v2/users')->status, [401, 403], 'also through rest_route');
        in_list(it_http('GET', '/wp-json/wp/v2/USERS')->status, [401, 403], 'also in upper case');
        in_list(it_http('GET', '/?rest_route=/WP/v2/Users/1')->status, [401, 403], 'also in mixed case through rest_route');
        in_list(it_http('GET', '/wp-json/wp/v2/comments')->status, [401, 403], 'comments are not listed for anonymous visitors');
        eq(200, it_http('GET', '/wp-json/wp/v2/comments', null, it_auth('admin'))->status, 'comments REST still works when logged in');
        ok(it_http('GET', '/wp-sitemap-users-1.xml')->status !== 200, 'no users sitemap');
        eq(404, it_http('GET', '/comments/feed/')->status, 'no comment feed');
        eq(200, it_http('GET', '/wp-json/wp/v2/users', null, it_auth('admin'))->status, 'application-password REST still works');
        $xr = it25_xmlrpc();
        has($xr->raw, 'faultCode', 'XML-RPC refused');
        $home = it_http('GET', '/');
        lacks($home->raw, 'name="generator"', 'no generator tag');
        lacks(json_encode($home->headers), 'x-pingback');
        eq(404, it_http('GET', '/?author=1')->status, '?author=1 gives 404');
        eq(404, it_http('POST', '/', 'author=1', ['Content-Type: application/x-www-form-urlencoded'])->status, 'author=1 in a POST body gives 404 too');
        $editor = it_http('GET', '/wp-admin/plugin-editor.php', null, [it24_cookie('admin')]);
        has($editor->raw, 'not allowed', 'the file editor is off');
        ok_call('admin', 'site_info');

        // the audit sees it
        $after = [];
        foreach (ok_call('admin', 'audit_hardening')->data['items'] as $item) {
            $after[$item['id']] = $item['status'];
        }
        foreach (['users_can_register', 'disable_xmlrpc', 'hide_rest_users', 'hide_user_sitemap', 'block_author_enumeration', 'hide_version', 'disable_file_editor', 'close_comments_existing', 'disable_comments'] as $id) {
            eq('ok', $after[$id], $id . ' after apply');
        }

        // restore
        err_call('admin', 'restore_hardening', ['index' => 0], 'allow_registration_on');
        $restored = ok_call('admin', 'restore_hardening', ['index' => 0, 'allow_registration_on' => true])->data;
        eq(true, $restored['complete']);
        it24_fresh();
        clean_post_cache($post);
        eq('1', (string) get_option('users_can_register'), 'registration back');
        eq('open', get_option('default_comment_status'));
        eq('open', get_post_field('comment_status', $post), 'post comments reopened');
        eq('closed', get_post_field('comment_status', $page), 'a post that was closed stays closed');
        eq(200, it_http('GET', '/wp-json/wp/v2/users')->status, 'switches off again');
        lacks(it25_xmlrpc()->raw, 'faultCode');
        has(it_http('GET', '/')->raw, 'name="generator"');
        err_call('admin', 'restore_hardening', ['index' => 99], 'No hardening snapshot');

        // a snapshot that would turn registration on with a privileged default role is never restored
        update_option('users_can_register', '1');
        update_option('default_role', 'administrator');
        ok_call('admin', 'apply_hardening', ['items' => ['users_can_register', 'default_role']]);
        err_call('admin', 'restore_hardening', ['index' => 0, 'allow_registration_on' => true], 'never restored');
        it24_fresh();
        eq('0', (string) get_option('users_can_register'));
        eq('subscriber', get_option('default_role'));
    } finally {
        foreach ($keep as $option => $value) {
            if ($value === null) {
                delete_option($option);
            } else {
                update_option($option, $value);
            }
        }
        it24_fresh();
    }
});
