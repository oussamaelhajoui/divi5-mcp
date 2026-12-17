<?php
// What the OAuth flow must refuse: replayed codes and tokens, wrong PKCE verifiers, wrong redirect URIs, forged or
// non-administrator approvals, and bearer tokens anywhere but on the MCP endpoint. Helpers: 90-oauth-discovery.php.

function it92_redeem(array $c, array $over = []): ItResp
{
    return it90_token($over + ['grant_type' => 'authorization_code', 'code' => $c['code'], 'redirect_uri' => $c['redirect_uri'],
        'client_id' => $c['client_id'], 'code_verifier' => $c['verifier']]);
}

function it92_invalid_grant(ItResp $r, string $why): void
{
    eq(400, $r->status, $why . ': ' . $r->raw);
    eq('invalid_grant', $r->json['error'] ?? null, $why);
    ok(!isset($r->json['access_token']), $why);
}

scenario('oauth.code_wrong_verifier_and_bindings', function () {
    it90_reset();
    // A wrong verifier fails. Someone who saw the code but has no verifier cannot use it up either: the client it
    // was issued to still redeems it.
    $c = it90_code();
    it92_invalid_grant(it92_redeem($c, ['code_verifier' => it90_pkce()[0]]), 'wrong verifier');
    it92_invalid_grant(it92_redeem($c, ['redirect_uri' => 'https://app.oauth-it.example/other']), 'wrong redirect URI');
    it92_invalid_grant(it92_redeem($c, ['client_id' => it90_client(['client_name' => 'Onlooker'])['client_id']]), 'wrong client');
    eq(0, count(it90_rows('grants')), 'no connection came out of it');
    eq('0', (string) it90_rows('tokens', "kind = 'code'")[0]['used_at'], 'the failed attempts did not use the code up');
    $mine = it92_redeem($c);
    eq(200, $mine->status, 'the rightful client still gets its tokens: ' . $mine->raw);
    // Nor can the onlooker end that connection by presenting the code again without the verifier.
    it92_invalid_grant(it92_redeem($c, ['code_verifier' => it90_pkce()[0]]), 'replay without the verifier');
    it92_invalid_grant(it92_redeem($c, ['code_verifier' => '']), 'replay with no verifier');
    eq(1, count(it90_rows('grants')), 'the connection stands');
    eq(200, it90_rpc($mine->json['access_token'], 'tools/list')->status);
    it90_reset();

    $cases = [
        'no verifier' => ['code_verifier' => ''],
        'the challenge instead of the verifier' => ['code_verifier' => rtrim(strtr(base64_encode(hash('sha256', 'x', true)), '+/', '-_'), '=')],
        'another redirect URI' => ['redirect_uri' => 'https://app.oauth-it.example/other'],
        'no redirect URI' => ['redirect_uri' => ''],
        'another client' => null,
        'an unknown client' => ['client_id' => 'divi5-' . str_repeat('00', 16)],
    ];
    foreach ($cases as $why => $over) {
        $c = it90_code();
        if ($over === null) {
            $over = ['client_id' => it90_client(['client_name' => 'Other'])['client_id']];
        }
        it92_invalid_grant(it92_redeem($c, $over), $why);
        eq(0, count(it90_rows('grants')), $why);
    }
    // Every refusal reads the same: nothing tells an attacker which part was wrong.
    $messages = [];
    $c = it90_code();
    $messages[] = it92_redeem($c, ['code_verifier' => it90_pkce()[0]])->json['error_description'];
    $messages[] = it92_redeem(['code' => 'd5c_' . str_repeat('A', 43)] + $c)->json['error_description'];
    $messages[] = it92_redeem(['code' => 'garbage'] + $c)->json['error_description'];
    eq(1, count(array_unique($messages)), 'one message for unknown, malformed and mismatching codes');

    // Protocol errors.
    $c = it90_code();
    $r = it92_redeem($c, ['resource' => 'https://other.example/wp-json/divi5-mcp/v1/mcp']);
    eq('invalid_target', $r->json['error'] ?? null, 'a token for another resource is not issued');
    $r = it92_redeem($c, ['grant_type' => 'password']);
    eq('unsupported_grant_type', $r->json['error'] ?? null);
    $r = it92_redeem($c, ['client_id' => '']);
    eq('invalid_request', $r->json['error'] ?? null);
    // Codes and tokens in the query string are not read.
    $r = it_http('POST', IT90_OAUTH . '/token?' . http_build_query(['grant_type' => 'authorization_code', 'code' => $c['code'], 'redirect_uri' => $c['redirect_uri'],
        'client_id' => $c['client_id'], 'code_verifier' => $c['verifier']]), '', ['Content-Type: application/x-www-form-urlencoded']);
    eq(400, $r->status);
    eq(200, it92_redeem($c)->status, 'none of the protocol errors above used the code up');
    it90_reset();
});

scenario('oauth.code_replay_and_expiry', function () {
    it90_reset();
    $db = it_wpdb();
    $c = it90_code();
    $first = it92_redeem($c);
    eq(200, $first->status, $first->raw);
    eq(200, it90_rpc($first->json['access_token'], 'tools/list')->status);
    // The same code again with the same verifier (the client's own request was replayed, or the client and a thief
    // both hold everything): refused, and what the first use produced is revoked.
    it92_invalid_grant(it92_redeem($c), 'replayed code');
    eq(0, count(it90_rows('grants')), 'the connection made with that code is ended');
    eq(401, it90_rpc($first->json['access_token'], 'tools/list')->status, 'its access token is dead');
    it92_invalid_grant(it90_token(['grant_type' => 'refresh_token', 'refresh_token' => $first->json['refresh_token'], 'client_id' => $c['client_id']]), 'its refresh token is dead');

    // After a minute the code is worth nothing.
    $c = it90_code();
    $db->query("UPDATE {$db->prefix}divi5_mcp_oauth_tokens SET expires_at = " . (time() - 1) . " WHERE kind = 'code' AND used_at = 0");
    it92_invalid_grant(it92_redeem($c), 'expired code');
    eq(0, count(it90_rows('grants')));

    // A code approved by an administrator who is no administrator any more when it is redeemed.
    $id = wp_insert_user(['user_login' => 'it92_leaving', 'user_pass' => wp_generate_password(24), 'user_email' => 'it92_leaving@example.test', 'role' => 'administrator']);
    ok(!is_wp_error($id));
    try {
        $c = it90_code('it92_leaving');
        wp_cache_flush();
        (new WP_User($id))->set_role('editor');
        it92_invalid_grant(it92_redeem($c), 'the approver lost the right');
    } finally {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        wp_delete_user($id);
    }
    it90_reset();
});

scenario('oauth.refresh_rotation_and_reuse', function () {
    it90_reset();
    $c = it90_connect();
    $refresh = function (string $token, ?string $clientId = null) use ($c): ItResp {
        return it90_token(['grant_type' => 'refresh_token', 'refresh_token' => $token, 'client_id' => $clientId ?? $c['client_id']]);
    };
    $second = $refresh($c['refresh']);
    eq(200, $second->status, $second->raw);
    $third = $refresh($second->json['refresh_token']);
    eq(200, $third->status);
    eq(200, it90_rpc($third->json['access_token'], 'tools/list')->status);
    // The first refresh token again (stolen, or a client gone wrong): the whole connection ends, newest tokens included.
    it92_invalid_grant($refresh($c['refresh']), 'reused refresh token');
    eq(0, count(it90_rows('grants')), 'the connection is revoked');
    eq(0, count(it90_rows('tokens', 'grant_id > 0')));
    eq(401, it90_rpc($third->json['access_token'], 'tools/list')->status, 'the newest access token is dead');
    it92_invalid_grant($refresh($third->json['refresh_token']), 'the newest refresh token is dead');

    // A refresh token presented by another client ends the connection.
    $c2 = it90_connect();
    $other = it90_client(['client_name' => 'Thief'])['client_id'];
    it92_invalid_grant($refresh($c2['refresh'], $other), 'another client');
    eq(401, it90_rpc($c2['access'], 'tools/list')->status);

    // An access token is not a refresh token, and garbage is garbage: same answer, nothing revoked.
    $c3 = it90_connect();
    it92_invalid_grant($refresh($c3['access']), 'an access token as refresh token');
    it92_invalid_grant($refresh('d5r_' . str_repeat('B', 43)), 'unknown refresh token');
    it92_invalid_grant($refresh(''), 'no refresh token');
    eq(200, it90_rpc($c3['access'], 'tools/list')->status);
    // An expired refresh token.
    $db = it_wpdb();
    $db->query("UPDATE {$db->prefix}divi5_mcp_oauth_tokens SET expires_at = " . (time() - 1) . " WHERE kind = 'refresh' AND used_at = 0");
    it92_invalid_grant($refresh($c3['refresh']), 'expired refresh token');
    it90_reset();
});

scenario('oauth.authorize_refusals', function () {
    it90_reset();
    $client = it90_client(['client_name' => 'Refusals <b>App</b>']);
    [, $challenge] = it90_pkce();
    $q = function (array $over = []) use ($client, $challenge): string {
        return it90_query($client['client_id'], $challenge, $over + ['state' => 'keep-me']);
    };
    $screen = it90_screen('admin', $q());
    eq(200, $screen->status);
    has($screen->raw, 'Refusals &lt;b&gt;App&lt;/b&gt;', 'the app name is shown as text');
    lacks($screen->raw, '<b>App</b>');

    // Problems with the client or the redirect URI are shown here; the browser is never sent anywhere.
    $noRedirect = [
        'an unregistered redirect URI' => $q(['redirect_uri' => 'https://evil.example/callback']),
        'the registered URI with something appended' => $q(['redirect_uri' => IT90_CALLBACK . '/x']),
        'the registered host as a subdomain of another' => $q(['redirect_uri' => 'https://app.oauth-it.example.evil.example/callback']),
        'a query added' => $q(['redirect_uri' => IT90_CALLBACK . '?next=https://evil.example']),
        'no redirect URI' => $q(['redirect_uri' => null]),
        'a javascript URI' => $q(['redirect_uri' => 'javascript:alert(1)']),
        'an unknown client' => it90_query('divi5-' . str_repeat('ab', 16), $challenge),
        'no client' => $q(['client_id' => null]),
        'a client id that is no id' => $q(['client_id' => "x' OR 1=1"]),
    ];
    foreach ($noRedirect as $why => $query) {
        $r = it90_screen('admin', $query);
        eq(400, $r->status, $why);
        ok(!isset($r->headers['location']), $why . ': no redirect');
        lacks($r->raw, 'value="allow"', $why . ': no form');
        eq('DENY', $r->headers['x-frame-options'] ?? null);
    }

    // Problems with the rest of the request are shown too. No automatic redirect (a link to the authorization endpoint
    // must not work as a redirector); the page offers a link that tells the app, at its registered URI, with the state.
    $redirected = [
        'invalid_request' => [['code_challenge' => null, 'code_challenge_method' => null], ['code_challenge_method' => 'plain'], ['code_challenge_method' => null], ['code_challenge' => 'tooshort']],
        'unsupported_response_type' => [['response_type' => 'token'], ['response_type' => null]],
        'invalid_target' => [['resource' => 'https://other.example/wp-json/divi5-mcp/v1/mcp'], ['resource' => 'http://' . IT_HOST . '/']],
    ];
    foreach ($redirected as $error => $overs) {
        foreach ($overs as $over) {
            $r = it90_screen('admin', $q($over));
            eq(400, $r->status, $error . ' ' . it_show($over));
            ok(!isset($r->headers['location']), 'no automatic redirect for ' . $error);
            lacks($r->raw, 'value="allow"', 'no form for ' . $error);
            eq(1, preg_match('/<a rel="noreferrer" href="([^"]+)">/', $r->raw, $m), 'a link back to the app');
            $href = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
            ok(strpos($href, IT90_CALLBACK . '?error=') === 0, 'the link goes to the registered URI: ' . $href);
            $back = [];
            parse_str((string) parse_url($href, PHP_URL_QUERY), $back);
            eq($error, $back['error']);
            eq('keep-me', $back['state']);
            eq(IT90_ISSUER, $back['iss']);
            ok(!isset($back['code']));
        }
    }
    eq(0, count(it90_rows('tokens')), 'none of this produced a code');

    // Deny.
    $r = it90_answer('admin', it90_form($screen), 'deny');
    eq(302, $r->status, 'deny: ' . substr(trim(strip_tags($r->raw)), 0, 200));
    $back = it90_back($r);
    eq('access_denied', $back['error']);
    eq('keep-me', $back['state']);
    ok(!isset($back['code']));
    eq(0, count(it90_rows('tokens')));
    it90_reset();
});

scenario('oauth.consent_cannot_be_forged', function () {
    it90_reset();
    $client = it90_client();
    [, $challenge] = it90_pkce();
    $query = it90_query($client['client_id'], $challenge, ['state' => 'mine']);
    $form = it90_form(it90_screen('admin', $query));
    ok(isset($form['_wpnonce'], $form['shown_at']), 'the form carries a nonce');
    $expired = function (ItResp $r, string $why): void {
        eq(403, $r->status, $why . ': ' . substr($r->raw, 0, 200));
        ok(!isset($r->headers['location']), $why . ': no redirect');
        eq(0, count(it90_rows('tokens')), $why . ': no code');
    };
    // A cross-site form post has no nonce, or not this one.
    $expired(it90_answer('admin', array_diff_key($form, ['_wpnonce' => 1]), 'allow'), 'no nonce');
    $expired(it90_answer('admin', ['_wpnonce' => 'abcdef1234'] + $form, 'allow'), 'a made-up nonce');
    // A nonce of one request does not approve another: not another client, redirect URI, challenge or state.
    $attacker = it90_client(['client_name' => 'Attacker', 'redirect_uris' => ['https://evil.example/callback']]);
    $expired(it90_answer('admin', ['client_id' => $attacker['client_id'], 'redirect_uri' => 'https://evil.example/callback'] + $form, 'allow'), 'moved to another client');
    $expired(it90_answer('admin', ['code_challenge' => it90_pkce()[1]] + $form, 'allow'), 'another challenge');
    $expired(it90_answer('admin', ['state' => 'theirs'] + $form, 'allow'), 'another state');
    $expired(it90_answer('admin', ['redirect_uri' => 'https://evil.example/callback'] + $form, 'allow'), 'another redirect URI');
    // Nor another user's session, nor a form older than ten minutes.
    $expired(it90_answer('editor', $form, 'allow'), 'an editor posting an administrator\'s form');
    $expired(it90_answer(null, $form, 'allow'), 'logged out');
    $old = it90_form(it90_screen('admin', $query));
    $expired(it90_answer('admin', ['shown_at' => (string) (time() - 601)] + $old, 'allow'), 'a changed time');
    // The decision cannot be made with a GET (a link or an image on another site).
    $r = it_http('GET', '/wp-admin/admin-post.php?action=divi5_mcp_authorize_decide&decision=allow&' . http_build_query($form), null, [it90_cookie('admin')]);
    eq(405, $r->status);
    eq(0, count(it90_rows('tokens')));
    // The untouched form still works: the refusals above did not burn it.
    $r = it90_answer('admin', $form, 'allow');
    eq(302, $r->status);
    ok(isset(it90_back($r)['code']));

    // Only administrators: an editor sees no form and cannot post one made by hand.
    foreach (['editor', 'author', 'subscriber'] as $login) {
        $r = it90_screen($login, $query);
        eq(403, $r->status, $login);
        lacks($r->raw, 'value="allow"', $login . ' gets no form');
        has($r->raw, 'Only an administrator can connect an app');
        lacks($r->raw, 'IT App', 'nothing about the app is shown to ' . $login);
    }
    $before = count(it90_rows('tokens'));
    wp_cache_flush();
    $editor = get_user_by('login', 'editor');
    $handmade = ['action' => 'divi5_mcp_authorize_decide', 'shown_at' => (string) time(), 'response_type' => 'code', 'client_id' => $client['client_id'],
        'redirect_uri' => IT90_CALLBACK, 'code_challenge' => $challenge, 'code_challenge_method' => 'S256', 'state' => 's', 'scope' => 'mcp', 'resource' => IT90_MCP_URL, '_wpnonce' => 'abcdef1234'];
    $r = it90_answer('editor', $handmade, 'allow');
    eq(403, $r->status);
    eq($before, count(it90_rows('tokens')), 'an editor cannot produce a code');
    ok($editor instanceof WP_User);
    it90_reset();
});

scenario('oauth.bearer_only_on_the_mcp_route', function () {
    it90_reset();
    $c = it90_connect();
    $bearer = ['Authorization: Bearer ' . $c['access']];
    eq(200, it90_rpc($c['access'], 'tools/list')->status);

    // The rest of the REST API does not know the token.
    foreach (['/wp-json/wp/v2/users/me', '/wp-json/wp/v2/settings', '/wp-json/wp/v2/users?context=edit', '/wp-json/wp/v2/plugins'] as $path) {
        $r = it_http('GET', $path, null, $bearer);
        eq(401, $r->status, $path . ': ' . substr($r->raw, 0, 200));
    }
    $r = it_http('POST', '/wp-json/wp/v2/posts', it_json(['title' => 'by bearer', 'status' => 'publish']), array_merge(['Content-Type: application/json'], $bearer));
    eq(401, $r->status, 'no post can be created with the token');
    $r = it_http('GET', '/wp-json/wp/v2/posts?status=draft', null, $bearer);
    ok($r->status === 400 || $r->status === 401, 'drafts stay hidden (got ' . $r->status . ')');
    // Not the plugin's other routes either.
    $r = it_http('POST', '/wp-json/divi5-mcp/v1/upload', '', $bearer);
    eq(401, $r->status);

    // WordPress takes the route from rest_route (query or posted field) before the path: the token must not follow.
    $r = it_http('GET', IT_MCP . '?rest_route=/wp/v2/users/me', null, $bearer);
    eq(401, $r->status, 'MCP path, another route in the query: ' . substr($r->raw, 0, 200));
    $r = it_http('POST', IT_MCP, 'rest_route=' . rawurlencode('/wp/v2/users/me'), array_merge(['Content-Type: application/x-www-form-urlencoded'], $bearer));
    ok($r->status === 401 || $r->status === 404 || $r->status === 405, 'MCP path, another route posted: ' . $r->status . ' ' . substr($r->raw, 0, 200));
    lacks($r->raw, 'admin@example.test', 'no user data');
    $r = it_http('POST', '/wp-json/batch/v1', it_json(['requests' => [['method' => 'POST', 'path' => '/wp/v2/posts', 'body' => ['title' => 'batched']]]]), array_merge(['Content-Type: application/json'], $bearer));
    ok($r->status === 401 || (isset($r->json['responses'][0]['status']) && $r->json['responses'][0]['status'] === 401), 'batch: ' . substr($r->raw, 0, 200));

    // Not wp-admin, admin-ajax, XML-RPC or the front end, whatever the query says.
    $r = it_http('GET', '/wp-admin/options-general.php?page=divi5-mcp', null, $bearer);
    eq(302, $r->status, 'wp-admin asks for a login');
    has((string) $r->headers['location'], 'wp-login.php');
    $r = it_http('GET', '/wp-admin/admin-ajax.php?action=query-attachments&rest_route=/divi5-mcp/v1/mcp', null, $bearer);
    ok($r->status === 400 || trim($r->raw) === '0', 'admin-ajax treats the caller as logged out: ' . $r->status . ' ' . substr($r->raw, 0, 80));
    $r = it_http('GET', '/wp-admin/admin-post.php?action=divi5_mcp_authorize&rest_route=/divi5-mcp/v1/mcp', null, $bearer);
    eq(302, $r->status);
    has((string) $r->headers['location'], 'wp-login.php');
    $draft = make_post(['title' => 'OAuth hidden draft', 'status' => 'draft']);
    $r = it_http('GET', '/?p=' . $draft, null, $bearer);
    lacks($r->raw, 'OAuth hidden draft', 'the front end does not show a draft to a bearer token');
    wp_delete_post($draft, true);

    // The token still works where it belongs, also with the rest_route form of the MCP URL.
    $r = it90_rpc($c['access'], 'tools/list', null, '/?rest_route=/divi5-mcp/v1/mcp');
    eq(200, $r->status, 'the rest_route form of the MCP URL');
    eq(200, it90_rpc($c['access'], 'tools/list', null, IT_MCP . '/')->status, 'a trailing slash');

    // A plugin that asks for the current user while plugins load (before WordPress can build REST URLs): same results.
    update_option('it_oauth_early_user', '1', false);
    try {
        eq(200, it90_rpc($c['access'], 'tools/list')->status, 'early user lookup: the token logs in');
        eq(false, it90_call($c['access'], 'site_info')['error']);
        eq(401, it_http('GET', '/wp-json/wp/v2/users/me', null, $bearer)->status, 'early user lookup: not on other routes');
        eq(401, it_http('GET', IT_MCP . '?rest_route=/wp/v2/users/me', null, $bearer)->status);
        $db = it_wpdb();
        $db->query("UPDATE {$db->prefix}divi5_mcp_oauth_grants SET resource = 'https://other.example/wp-json/divi5-mcp/v1/mcp'");
        eq(401, it90_rpc($c['access'], 'tools/list')->status, 'early user lookup: a token for another resource');
        $db->query($db->prepare("UPDATE {$db->prefix}divi5_mcp_oauth_grants SET resource = %s", IT90_MCP_URL));
    } finally {
        delete_option('it_oauth_early_user');
    }
    eq(200, it90_rpc($c['access'], 'tools/list')->status);

    // The token logs nobody in until WordPress has parsed the request: code that other plugins run on init or
    // wp_loaded sees an anonymous visitor, on the MCP route and everywhere else.
    update_option('it_oauth_probe', '1', false);
    try {
        foreach ([false, true] as $early) {
            if ($early) {
                update_option('it_oauth_early_user', '1', false);
            }
            delete_option('it_oauth_probe_seen');
            eq(200, it90_rpc($c['access'], 'tools/list')->status);
            eq(false, it90_call($c['access'], 'site_info')['error'], 'the tool itself runs as the connected user');
            wp_cache_flush();
            eq(['init' => 0, 'wp_loaded' => 0], get_option('it_oauth_probe_seen'), 'anonymous on init and wp_loaded' . ($early ? ' (early user lookup)' : ''));
            delete_option('it_oauth_probe_seen');
            eq(401, it_http('GET', '/wp-json/wp/v2/users/me', null, $bearer)->status);
            wp_cache_flush();
            eq(['init' => 0, 'wp_loaded' => 0], get_option('it_oauth_probe_seen'), 'anonymous on another route');
        }
    } finally {
        delete_option('it_oauth_probe');
        delete_option('it_oauth_probe_seen');
        delete_option('it_oauth_early_user');
    }

    // Tokens in the wrong place or of the wrong kind.
    eq(401, it_http('POST', IT_MCP . '?access_token=' . $c['access'], it_json(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']), ['Content-Type: application/json'])->status, 'not in the query');
    foreach ([$c['refresh'], 'garbage', 'd5a_' . str_repeat('C', 43), substr($c['access'], 0, -1), strtoupper($c['access']), hash('sha256', $c['access'])] as $bad) {
        $r = it90_rpc($bad, 'tools/list');
        eq(401, $r->status, 'refused: ' . substr($bad, 0, 12));
        has((string) $r->headers['www-authenticate'], 'error="invalid_token"');
    }
    // An invalid bearer token says the same whether the token never existed, expired or was revoked.
    $db = it_wpdb();
    $unknown = it90_rpc('d5a_' . str_repeat('C', 43), 'tools/list');
    $db->query("UPDATE {$db->prefix}divi5_mcp_oauth_tokens SET expires_at = " . (time() - 1) . " WHERE kind = 'access'");
    $expired = it90_rpc($c['access'], 'tools/list');
    eq(401, $expired->status, 'an expired access token');
    eq($unknown->raw, $expired->raw, 'same body');
    eq($unknown->headers['www-authenticate'], $expired->headers['www-authenticate'], 'same challenge');
    // Application passwords next to it: unchanged.
    eq(200, rpc('admin', 'tools/list')->status);
    eq(401, rpc('nobody', 'tools/list')->status);
    it90_reset();
});

scenario('oauth.token_dies_with_the_user_or_the_site', function () {
    it90_reset();
    $db = it_wpdb();
    require_once ABSPATH . 'wp-admin/includes/user.php';
    // The approving administrator is demoted: the token is dead, and stays dead when the role comes back.
    $id = wp_insert_user(['user_login' => 'it92_admin', 'user_pass' => wp_generate_password(24), 'user_email' => 'it92_admin@example.test', 'role' => 'administrator']);
    ok(!is_wp_error($id));
    try {
        $c = it90_connect('it92_admin');
        $info = it90_call($c['access'], 'site_info');
        eq(false, $info['error']);
        wp_cache_flush();
        (new WP_User($id))->set_role('editor');
        eq(401, it90_rpc($c['access'], 'tools/list')->status, 'demoted');
        eq(0, count(it90_rows('grants', 'user_id = ' . (int) $id)), 'the connection is removed');
        wp_cache_flush();
        (new WP_User($id))->set_role('administrator');
        eq(401, it90_rpc($c['access'], 'tools/list')->status, 'still dead after the role came back');

        // Deleted: connections go with the account.
        $c = it90_connect('it92_admin');
        eq(1, count(it90_rows('grants', 'user_id = ' . (int) $id)));
        wp_cache_flush();
        wp_delete_user($id);
        eq(0, count(it90_rows('grants', 'user_id = ' . (int) $id)), 'deleting the user ends the connection');
        eq(401, it90_rpc($c['access'], 'tools/list')->status);
    } finally {
        wp_cache_flush();
        if (get_user_by('id', $id)) {
            wp_delete_user($id);
        }
    }

    // A token is bound to this site's MCP URL: when the stored resource is another site's, it is useless here.
    $c = it90_connect();
    $db->query("UPDATE {$db->prefix}divi5_mcp_oauth_grants SET resource = 'https://other.example/wp-json/divi5-mcp/v1/mcp'");
    eq(401, it90_rpc($c['access'], 'tools/list')->status, 'a token issued for another resource');
    it92_invalid_grant(it90_token(['grant_type' => 'refresh_token', 'refresh_token' => $c['refresh'], 'client_id' => $c['client_id']]), 'refresh for another resource');
    it90_reset();
});
