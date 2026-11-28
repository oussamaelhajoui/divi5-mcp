<?php
// The whole OAuth flow against the stack: discovery, registration, consent as an administrator, tokens, MCP calls with
// the bearer token, refresh, revoke. Helpers: 90-oauth-discovery.php.

/** The nonce of one of the settings page's forms, found by the form's action value. */
function it91_nonce(string $html, string $action): string
{
    $at = strpos($html, 'name="action" value="' . $action . '"');
    ok($at !== false, 'the settings page has the form ' . $action);
    preg_match('/name="_wpnonce" value="([0-9a-f]+)"/', substr($html, (int) $at), $m);
    return (string) ($m[1] ?? '');
}

function it91_settings_page(string $login = 'admin'): ItResp
{
    return it_http('GET', '/wp-admin/options-general.php?page=divi5-mcp', null, [it90_cookie($login)]);
}

function it91_admin_post(string $login, array $fields): ItResp
{
    return it_http('POST', '/wp-admin/admin-post.php', http_build_query($fields, '', '&'), ['Content-Type: application/x-www-form-urlencoded', it90_cookie($login)]);
}

scenario('oauth.full_flow', function () {
    it90_reset();
    // 1. Discovery, as a client does it: 401 -> resource metadata -> authorization server metadata.
    $r = it90_rpc(null, 'tools/list');
    eq(401, $r->status);
    eq(1, preg_match('/resource_metadata="([^"]+)"/', (string) $r->headers['www-authenticate'], $m));
    $resource = it_http('GET', (string) parse_url($m[1], PHP_URL_PATH))->json;
    eq(IT90_MCP_URL, $resource['resource']);
    $issuer = $resource['authorization_servers'][0];
    $server = it_http('GET', '/.well-known/oauth-authorization-server' . parse_url($issuer, PHP_URL_PATH))->json;
    eq($issuer, $server['issuer']);
    $path = function (string $url): string {
        return (string) parse_url($url, PHP_URL_PATH);
    };

    // 2. Registration.
    $r = it_http('POST', $path($server['registration_endpoint']), it_json(['client_name' => 'Flow App', 'redirect_uris' => [IT90_CALLBACK],
        'token_endpoint_auth_method' => 'none', 'grant_types' => ['authorization_code', 'refresh_token'], 'response_types' => ['code']]), ['Content-Type: application/json']);
    eq(201, $r->status, $r->raw);
    $clientId = $r->json['client_id'];

    // 3. Authorization: the endpoint forwards to wp-admin; without a login that is the WordPress login page, and back.
    [$verifier, $challenge] = it90_pkce();
    $query = it90_query($clientId, $challenge, ['state' => 'flow state/1', 'scope' => 'mcp offline_access']);
    $r = it_http('GET', $path($server['authorization_endpoint']) . '?' . $query);
    eq(302, $r->status);
    $screenUrl = (string) $r->headers['location'];
    $screenPath = substr($screenUrl, strlen('http://' . IT_HOST));
    $r = it_http('GET', $screenPath);
    eq(302, $r->status, 'not logged in: redirected');
    has((string) $r->headers['location'], '/wp-login.php?redirect_to=');
    has(rawurldecode((string) $r->headers['location']), 'action=divi5_mcp_authorize', 'the login comes back to the consent screen');
    lacks($r->raw, 'Flow App', 'nothing about the request is shown before the login');

    $screen = it_http('GET', $screenPath, null, [it90_cookie('admin')]);
    eq(200, $screen->status);
    has($screen->raw, 'Flow App');
    has($screen->raw, 'app.oauth-it.example', 'the host the app returns to');
    has($screen->raw, 'admin', 'the user the app will act as');
    has($screen->raw, "with all of that user's rights");
    has($screen->raw, 'tool groups that are switched on');
    has($screen->raw, 'cannot verify it', 'the name is marked as unverified');
    has($screen->raw, 'value="allow"');
    has($screen->raw, 'value="deny"');
    eq('DENY', $screen->headers['x-frame-options'] ?? null, 'the screen may not be framed');
    has((string) ($screen->headers['content-security-policy'] ?? ''), "frame-ancestors 'none'");
    has((string) ($screen->headers['cache-control'] ?? ''), 'no-store');
    lacks($screen->raw, '<script', 'the screen runs no script');
    eq(0, count(it90_rows('tokens')), 'showing the screen stores nothing');

    $form = it90_form($screen);
    eq('flow state/1', $form['state']);
    $done = it90_answer('admin', $form, 'allow');
    eq(302, $done->status, substr($done->raw, 0, 300));
    ok(strpos((string) $done->headers['location'], IT90_CALLBACK . '?code=') === 0, 'back to the registered redirect URI: ' . $done->headers['location']);
    $back = it90_back($done);
    eq('flow state/1', $back['state'], 'state comes back unchanged');
    eq(IT90_ISSUER, $back['iss'], 'the issuer is named (RFC 9207)');
    eq(1, preg_match('/^d5c_[A-Za-z0-9_-]{43}$/', $back['code']));
    has((string) ($done->headers['cache-control'] ?? ''), 'no-store');

    // The code is stored as a hash, for a minute.
    $codes = it90_rows('tokens', "kind = 'code'");
    eq(1, count($codes));
    eq(hash('sha256', $back['code']), $codes[0]['hash']);
    ok((int) $codes[0]['expires_at'] <= time() + 60 && (int) $codes[0]['expires_at'] > time() + 40, 'valid for about a minute');
    lacks(it_show(it90_rows('tokens')), $back['code'], 'the code itself is not stored');

    // 4. Token.
    $r = it90_token(['grant_type' => 'authorization_code', 'code' => $back['code'], 'redirect_uri' => IT90_CALLBACK, 'client_id' => $clientId,
        'code_verifier' => $verifier, 'resource' => IT90_MCP_URL]);
    eq(200, $r->status, $r->raw);
    $t = $r->json;
    eq('Bearer', $t['token_type']);
    eq(3600, $t['expires_in']);
    eq('mcp offline_access', $t['scope']);
    eq(1, preg_match('/^d5a_[A-Za-z0-9_-]{43}$/', $t['access_token']));
    eq(1, preg_match('/^d5r_[A-Za-z0-9_-]{43}$/', $t['refresh_token']));
    has((string) ($r->headers['cache-control'] ?? ''), 'no-store');
    eq('no-cache', $r->headers['pragma'] ?? null);
    $stored = it_show(it90_rows('tokens')) . it_show(it90_rows('grants')) . it_show(it90_rows('clients'));
    foreach ([$t['access_token'], $t['refresh_token'], substr($t['access_token'], 4), substr($t['refresh_token'], 4)] as $secret) {
        lacks($stored, $secret, 'tokens are stored as hashes only');
    }
    eq(1, count(it90_rows('tokens', "kind = 'access' AND hash = '" . hash('sha256', $t['access_token']) . "'")));
    $grants = it90_rows('grants');
    eq(1, count($grants));
    eq((int) It::$creds['admin']['id'], (int) $grants[0]['user_id']);
    eq(IT90_MCP_URL, $grants[0]['resource']);

    // 5. MCP with the bearer token: the same tools as with the application password of the same user.
    $r = it90_rpc($t['access_token'], 'initialize', ['protocolVersion' => '2025-11-25', 'capabilities' => new stdClass(), 'clientInfo' => ['name' => 'it', 'version' => '1']]);
    eq(200, $r->status, $r->raw);
    eq('divi5-mcp', $r->json['result']['serverInfo']['name']);
    $r = it90_rpc($t['access_token'], 'tools/list');
    eq(200, $r->status);
    $names = array_column($r->json['result']['tools'], 'name');
    sort($names);
    $basic = tool_names('admin');
    sort($basic);
    eq($basic, $names, 'bearer and application password see the same tools');
    $info = it90_call($t['access_token'], 'site_info');
    eq(false, $info['error'], $info['text']);

    // 6. The settings page lists the connection.
    $page = it91_settings_page();
    eq(200, $page->status);
    has($page->raw, 'Connected apps');
    has($page->raw, 'Flow App');
    lacks($page->raw, substr($t['access_token'], 4));
    wp_cache_flush();
    ok((int) it90_rows('grants')[0]['last_used'] > 0, 'last used is recorded');

    // 7. Refresh: new tokens, the old refresh token is used up, the old access token lives out its hour.
    $r = it90_token(['grant_type' => 'refresh_token', 'refresh_token' => $t['refresh_token'], 'client_id' => $clientId, 'resource' => IT90_MCP_URL]);
    eq(200, $r->status, $r->raw);
    $t2 = $r->json;
    ok($t2['access_token'] !== $t['access_token'] && $t2['refresh_token'] !== $t['refresh_token'], 'both tokens are new');
    eq(200, it90_rpc($t2['access_token'], 'tools/list')->status);
    eq(1, count(it90_rows('grants')), 'still one connection');

    // 8. Revoke in wp-admin: needs the nonce and an administrator.
    $grantId = (string) it90_rows('grants')[0]['id'];
    $nonce = it91_nonce($page->raw, 'divi5_mcp_oauth_revoke');
    eq(403, it91_admin_post('admin', ['action' => 'divi5_mcp_oauth_revoke', 'grant' => $grantId])->status, 'no nonce');
    eq(403, it91_admin_post('admin', ['action' => 'divi5_mcp_oauth_revoke', 'grant' => $grantId, '_wpnonce' => 'abcdef1234'])->status, 'wrong nonce');
    eq(403, it91_admin_post('editor', ['action' => 'divi5_mcp_oauth_revoke', 'grant' => $grantId, '_wpnonce' => $nonce])->status, 'an editor');
    eq(1, count(it90_rows('grants')), 'still connected');
    $r = it91_admin_post('admin', ['action' => 'divi5_mcp_oauth_revoke', 'grant' => $grantId, '_wpnonce' => $nonce]);
    eq(302, $r->status);
    has((string) $r->headers['location'], 'page=divi5-mcp');
    eq(0, count(it90_rows('grants')));
    eq(0, count(it90_rows('tokens', 'grant_id > 0')), 'its tokens are gone');

    // 9. 401 again, for both access tokens and the refresh token.
    foreach ([$t['access_token'], $t2['access_token']] as $dead) {
        $r = it90_rpc($dead, 'tools/list');
        eq(401, $r->status);
        has((string) $r->headers['www-authenticate'], 'error="invalid_token"');
        has((string) $r->headers['www-authenticate'], 'resource_metadata="');
    }
    $r = it90_token(['grant_type' => 'refresh_token', 'refresh_token' => $t2['refresh_token'], 'client_id' => $clientId]);
    eq(400, $r->status);
    eq('invalid_grant', $r->json['error']);
    lacks(it91_settings_page()->raw, 'Flow App');
    // Application passwords were never affected.
    eq(200, rpc('admin', 'tools/list')->status);
});

scenario('oauth.guard_confirmation_and_audit_log', function () {
    it90_reset();
    $c = it90_connect('admin', ['client_name' => 'Audit App']);
    $token = $c['access'];
    wp_cache_flush();
    $groupsBefore = get_option('divi5_mcp_groups', null);
    try {
        // A group that is switched off is switched off for a connected app too.
        $stored = is_array($groupsBefore) ? $groupsBefore : [];
        update_option('divi5_mcp_groups', array_merge($stored, ['settings' => false]));
        $names = array_column(it90_rpc($token, 'tools/list')->json['result']['tools'], 'name');
        not_in_list('update_settings', $names);
        $out = it90_call($token, 'update_settings', ['blogdescription' => 'x']);
        eq(true, $out['error'], 'refused by the guard');

        // A dangerous tool asks for the two-step confirmation, exactly as with an application password.
        update_option('divi5_mcp_groups', array_merge($stored, ['settings' => true]));
        wp_cache_flush();
        $before = (string) get_option('blogdescription');
        $first = it90_call($token, 'update_settings', ['blogdescription' => 'Changed by a connected app']);
        eq(false, $first['error'], $first['text']);
        eq(true, $first['data']['requires_confirmation'] ?? null);
        wp_cache_flush();
        eq($before, (string) get_option('blogdescription'), 'nothing changed before the confirmation');
        $second = it90_call($token, 'update_settings', ['blogdescription' => 'Changed by a connected app', 'confirmation_code' => $first['data']['confirmation_code']]);
        eq(false, $second['error'], $second['text']);
        wp_cache_flush();
        eq('Changed by a connected app', (string) get_option('blogdescription'));
        update_option('blogdescription', $before);

        // The audit log names the app for bearer calls and keeps its shape for application-password calls.
        $viaApp = make_post(['title' => 'OAuth audit app']);
        $viaBasic = make_post(['title' => 'OAuth audit basic']);
        eq(false, it90_call($token, 'trash_content', ['post_id' => $viaApp])['error']);
        ok_call('admin', 'trash_content', ['post_id' => $viaBasic]);
        $rows = ok_call('admin', 'get_audit_log', ['tool' => 'trash_content', 'per_page' => 5])->data['rows'];
        $byPost = [];
        foreach ($rows as $row) {
            $byPost[(int) ($row['arguments']['post_id'] ?? 0)] = $row;
        }
        eq('Audit App', $byPost[$viaApp]['app'] ?? null, 'the connected app is named');
        eq('admin', $byPost[$viaApp]['user_login']);
        ok(!array_key_exists('app', $byPost[$viaBasic]), 'rows of application-password calls have no app key');
        eq(array_diff(array_keys($byPost[$viaApp]), ['app']), array_keys($byPost[$viaBasic]), 'otherwise the same shape');
        $confirmRows = ok_call('admin', 'get_audit_log', ['tool' => 'update_settings', 'per_page' => 5])->data['rows'];
        eq('Audit App', $confirmRows[0]['app'] ?? null);
        lacks(it_show($confirmRows), $token);
        has(it91_settings_page()->raw, 'admin (app: Audit App)', 'wp-admin shows the app next to the user');
        wp_delete_post($viaApp, true);
        wp_delete_post($viaBasic, true);
    } finally {
        if ($groupsBefore === null) {
            delete_option('divi5_mcp_groups');
        } else {
            update_option('divi5_mcp_groups', $groupsBefore);
        }
        wp_cache_flush();
    }
    it90_reset();
});

scenario('oauth.native_app_and_revocation_endpoint', function () {
    it90_reset();
    // A native app registers a loopback redirect URI and listens on a port it chooses at run time.
    $client = it90_client(['client_name' => 'Native App', 'redirect_uris' => ['http://localhost/callback', 'http://127.0.0.1/callback']]);
    [$verifier, $challenge] = it90_pkce();
    $screen = it90_screen('admin', it90_query($client['client_id'], $challenge, ['redirect_uri' => 'http://localhost:53124/callback', 'resource' => null]));
    eq(200, $screen->status, substr($screen->raw, 0, 300));
    has($screen->raw, 'localhost:53124');
    has($screen->raw, 'An app on the computer you are using right now');
    $done = it90_answer('admin', it90_form($screen), 'allow');
    ok(strpos((string) $done->headers['location'], 'http://localhost:53124/callback?code=') === 0, (string) $done->headers['location']);
    $code = it90_back($done)['code'];
    // The token request must name the redirect URI exactly as the authorization request did.
    $r = it90_token(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => 'http://localhost:53124/callback', 'client_id' => $client['client_id'], 'code_verifier' => $verifier]);
    eq(200, $r->status, 'a client that sends no resource parameter (older protocol revisions) still connects: ' . $r->raw);
    eq('mcp', $r->json['scope']);
    eq(200, it90_rpc($r->json['access_token'], 'tools/list')->status);
    // The port is free, the rest is not.
    foreach (['http://localhost:53124/other', 'http://[::1]:53124/callback', 'http://localhost.evil.example:53124/callback', 'https://localhost:53124/callback'] as $uri) {
        $s = it90_screen('admin', it90_query($client['client_id'], $challenge, ['redirect_uri' => $uri]));
        eq(400, $s->status, $uri);
        ok(!isset($s->headers['location']), 'no redirect to ' . $uri);
    }

    // RFC 7009: the client itself ends the connection; unknown tokens get the same answer.
    $x = it_http('POST', IT90_OAUTH . '/revoke', http_build_query(['token' => 'd5r_' . str_repeat('A', 43)]), ['Content-Type: application/x-www-form-urlencoded']);
    eq(200, $x->status);
    eq(1, count(it90_rows('grants')));
    $x = it_http('POST', IT90_OAUTH . '/revoke', http_build_query(['token' => $r->json['refresh_token']]), ['Content-Type: application/x-www-form-urlencoded']);
    eq(200, $x->status);
    eq(0, count(it90_rows('grants')));
    eq(401, it90_rpc($r->json['access_token'], 'tools/list')->status);
    it90_reset();
});
