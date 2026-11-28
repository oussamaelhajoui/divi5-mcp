<?php
// The switches (MCP access, OAuth connections), the settings page, clients that identify themselves with a metadata
// document, pruning and uninstall. Helpers: 90-oauth-discovery.php and 91-oauth-flow.php.

const IT93_DOC_HOST = 'app.oauth-it.example';
const IT93_DOC_URL = 'https://app.oauth-it.example/oauth/client.json';

function it93_switches(array $fields, string $login = 'admin', ?string $nonce = null): ItResp
{
    if ($nonce === null) {
        $nonce = it91_nonce(it91_settings_page()->raw, 'divi5_mcp_oauth_switches');
    }
    return it91_admin_post($login, ['action' => 'divi5_mcp_oauth_switches', '_wpnonce' => $nonce] + $fields);
}

/** @param array<string, array<string, mixed>> $documents host => {ip, status, body} */
function it93_documents(array $documents): void
{
    update_option('it_oauth_documents', $documents, false);
    update_option('it_oauth_fetches', 0, false);
    $db = it_wpdb();
    $db->query("DELETE FROM {$db->options} WHERE option_name LIKE '\\_transient\\_divi5\\_mcp\\_cimd\\_%' OR option_name LIKE '\\_transient\\_timeout\\_divi5\\_mcp\\_cimd\\_%'");
    wp_cache_flush();
}

function it93_fetches(): int
{
    wp_cache_flush();
    return (int) get_option('it_oauth_fetches', 0);
}

/**
 * Other spellings of the plugin's routes that WordPress still routes to the same handlers: another case, and a line
 * break after the route. The switches must hold for all of them.
 *
 * @param array{client_id: string, access: string, refresh: string} $c a live connection
 * @param string $uploadToken a valid upload-link token
 * @param bool $mcpOff true: MCP access is off (everything 403); false: only OAuth is off (OAuth routes 404)
 */
function it93_other_spellings(array $c, string $uploadToken, bool $mcpOff): void
{
    $nl = '%0A';
    $list = it_json(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
    $json = ['Content-Type: application/json'];
    $form = ['Content-Type: application/x-www-form-urlencoded'];
    $basic = array_merge($json, it_auth('admin'));
    $bearer = array_merge($json, ['Authorization: Bearer ' . $c['access']]);

    foreach (['/wp-json/divi5-mcp/v1/MCP', '/wp-json/DIVI5-MCP/V1/Mcp', '/?rest_route=/divi5-mcp/v1/mcp' . $nl, '/?rest_route=/Divi5-Mcp/v1/MCP' . $nl] as $path) {
        $r = it_http('POST', $path, $list, $basic);
        if ($mcpOff) {
            eq(403, $r->status, 'application password on ' . $path . ': ' . substr($r->raw, 0, 200));
            eq('divi5_mcp_disabled', $r->json['code'] ?? null, $path);
        } else {
            eq(200, $r->status, 'application passwords keep working on ' . $path);
        }
        ok(!$mcpOff || !isset($r->json['result']), 'no tool list on ' . $path);
        $r = it_http('POST', $path, $list, $bearer);
        ok($r->status === 401 || $r->status === 403, 'bearer token on ' . $path . ': ' . $r->status);
        ok(!isset($r->json['result']), 'no tool list for a bearer token on ' . $path);
    }
    if ($mcpOff) {
        foreach (['/wp-json/divi5-mcp/v1/UPLOAD', '/wp-json/divi5-mcp/v1/Upload', '/?rest_route=/divi5-mcp/v1/upload' . $nl] as $path) {
            $r = it_http('POST', $path, '', ['X-Divi5-Upload-Token: ' . $uploadToken]);
            eq(403, $r->status, 'a valid upload link on ' . $path . ': ' . substr($r->raw, 0, 200));
            eq('divi5_mcp_disabled', $r->json['code'] ?? null, $path);
        }
    }
    $expected = $mcpOff ? 403 : 404;
    $clients = count(it90_rows('clients'));
    $registration = it_json(['client_name' => 'Around the switch', 'redirect_uris' => [IT90_CALLBACK]]);
    $refresh = http_build_query(['grant_type' => 'refresh_token', 'refresh_token' => $c['refresh'], 'client_id' => $c['client_id']]);
    $revoke = http_build_query(['token' => $c['refresh']]);
    $bases = ['/wp-json/divi5-mcp/v1/OAuth/', '/wp-json/divi5-mcp/v1/OAUTH/', '/?rest_route=/divi5-mcp/v1/oauth/'];
    foreach ($bases as $i => $base) {
        $end = $i === 2 ? $nl : '';
        $upper = $i === 1;
        $name = function (string $route) use ($upper, $end): string {
            return ($upper ? strtoupper($route) : $route) . $end;
        };
        $r = it_http('POST', $base . $name('register'), $registration, $json);
        eq($expected, $r->status, $base . $name('register') . ': ' . substr($r->raw, 0, 200));
        ok(!isset($r->json['client_id']), 'no client from ' . $base);
        $r = it_http('POST', $base . $name('token'), $refresh, $form);
        eq($expected, $r->status, $base . $name('token') . ': ' . substr($r->raw, 0, 200));
        ok(!isset($r->json['access_token']), 'no token from ' . $base);
        $r = it_http('POST', $base . $name('revoke'), $revoke, $form);
        eq($expected, $r->status, $base . $name('revoke'));
        foreach (['protected-resource', 'authorization-server', '.well-known/openid-configuration', 'jwks'] as $document) {
            $r = it_http('GET', $base . $name($document));
            eq($expected, $r->status, $base . $name($document));
            ok(!isset($r->json['resource']) && !isset($r->json['issuer']) && !isset($r->json['keys']), 'no metadata from ' . $base . $name($document));
        }
        $r = it_http('GET', $base . $name('authorize') . ($i === 2 ? '&' : '?') . 'client_id=x');
        eq($expected, $r->status, $base . $name('authorize'));
        ok(!isset($r->headers['location']), 'no forward to the consent screen from ' . $base);
    }
    eq($clients, count(it90_rows('clients')), 'nothing was registered');
    eq(1, count(it90_rows('grants')), 'the connection was not revoked');
    eq(1, count(it90_rows('tokens', "kind = 'refresh' AND used_at = 0")), 'the refresh token was not used');
}

scenario('oauth.master_switch', function () {
    it90_reset();
    $c = it90_connect();
    $nonce = it91_nonce(it91_settings_page()->raw, 'divi5_mcp_oauth_switches');
    // Only an administrator with the nonce can turn it.
    eq(403, it93_switches(['oauth' => '1'], 'editor', $nonce)->status, 'an editor');
    eq(403, it93_switches(['oauth' => '1'], 'admin', 'abcdef1234')->status, 'no valid nonce');
    eq(200, rpc('admin', 'tools/list')->status, 'still on');

    $uploadToken = (string) ok_call('admin', 'get_upload_link')->data['token'];
    // While it is on, the other spellings reach the same handlers (so the checks further down mean something).
    eq(200, it_http('POST', '/wp-json/divi5-mcp/v1/MCP', it_json(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']), array_merge(['Content-Type: application/json'], it_auth('admin')))->status);
    eq(200, it_http('POST', '/?rest_route=/divi5-mcp/v1/mcp%0A', it_json(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']), array_merge(['Content-Type: application/json'], it_auth('admin')))->status);
    eq(200, it_http('GET', '/wp-json/divi5-mcp/v1/OAuth/protected-resource')->status);
    eq(200, it_http('GET', '/?rest_route=/divi5-mcp/v1/oauth/jwks%0A')->status);
    // Off: one clear error for every caller and every endpoint.
    eq(302, it93_switches(['oauth' => '1'], 'admin', $nonce)->status);
    try {
        $r = rpc('admin', 'tools/list');
        eq(403, $r->status, 'application password: ' . $r->raw);
        eq('divi5_mcp_disabled', $r->json['code'] ?? null);
        has((string) $r->json['message'], 'MCP access is switched off');
        $r = it90_rpc($c['access'], 'tools/list');
        eq(403, $r->status, 'bearer token');
        eq('divi5_mcp_disabled', $r->json['code'] ?? null);
        eq(403, it90_rpc(null, 'tools/list')->status, 'no credentials: the same answer, not a login challenge');
        eq(403, it_http('POST', '/wp-json/divi5-mcp/v1/upload', '', ['X-Divi5-Upload-Token: ' . str_repeat('a', 64)])->status, 'upload links');
        foreach ([IT90_OAUTH . '/protected-resource', IT90_OAUTH . '/authorization-server', '/.well-known/oauth-protected-resource', '/.well-known/oauth-authorization-server' . IT90_OAUTH] as $path) {
            $r = it_http('GET', $path);
            eq(403, $r->status, $path);
            ok(!isset($r->json['resource']) && !isset($r->json['issuer']), $path . ' gives no metadata');
        }
        $r = it90_register();
        eq(403, $r->status);
        eq('access_denied', $r->json['error'] ?? null);
        $r = it90_token(['grant_type' => 'refresh_token', 'refresh_token' => $c['refresh'], 'client_id' => $c['client_id']]);
        eq(403, $r->status);
        ok(!isset($r->json['access_token']));
        [, $challenge] = it90_pkce();
        $r = it90_screen('admin', it90_query($c['client_id'], $challenge));
        eq(403, $r->status, 'the consent screen');
        lacks($r->raw, 'value="allow"');
        $page = it91_settings_page();
        has($page->raw, 'MCP access is switched off.');
        // The switch is enforced in the handlers: no other spelling of a route gets around it.
        it93_other_spellings($c, $uploadToken, true);
    } finally {
        eq(302, it93_switches(['mcp_access' => '1', 'oauth' => '1', 'documents' => '1'])->status);
    }
    // On again: the connection was kept (the refresh attempt above did not use the token up).
    eq(200, rpc('admin', 'tools/list')->status);
    eq(200, it90_rpc($c['access'], 'tools/list')->status, 'the same token works again');
    eq(200, it90_token(['grant_type' => 'refresh_token', 'refresh_token' => $c['refresh'], 'client_id' => $c['client_id']])->status);
    it90_reset();
});

scenario('oauth.oauth_switch', function () {
    it90_reset();
    $c = it90_connect();
    eq(302, it93_switches(['mcp_access' => '1'])->status, 'OAuth off, MCP on');
    try {
        // Application passwords are untouched.
        eq(200, rpc('admin', 'tools/list')->status);
        eq(false, ok_call('admin', 'site_info')->isError);
        // Bearer tokens are refused, and nothing invites an OAuth client to try.
        $r = it90_rpc($c['access'], 'tools/list');
        eq(401, $r->status);
        ok(!isset($r->headers['www-authenticate']), 'no Bearer challenge while OAuth is off');
        $r = it90_rpc(null, 'tools/list');
        eq(401, $r->status);
        ok(!isset($r->headers['www-authenticate']));
        has((string) $r->json['message'], 'Authorization: Basic');
        foreach ([IT90_OAUTH . '/protected-resource', IT90_OAUTH . '/.well-known/openid-configuration', '/.well-known/oauth-protected-resource' . IT_MCP, '/.well-known/oauth-authorization-server' . IT90_OAUTH] as $path) {
            $r = it_http('GET', $path);
            eq(404, $r->status, $path);
            ok(!isset($r->json['resource']) && !isset($r->json['issuer']), $path);
        }
        eq(404, it90_register()->status);
        eq(404, it90_token(['grant_type' => 'refresh_token', 'refresh_token' => $c['refresh'], 'client_id' => $c['client_id']])->status);
        [, $challenge] = it90_pkce();
        eq(403, it90_screen('admin', it90_query($c['client_id'], $challenge))->status);
        $page = it91_settings_page();
        has($page->raw, 'Connecting without an application password is switched off.');
        has($page->raw, 'claude mcp add --transport http divi5', 'the application-password instructions stay');
        // Other spellings of the OAuth routes are off too; application passwords keep working on any spelling.
        it93_other_spellings($c, '', false);
    } finally {
        eq(302, it93_switches(['mcp_access' => '1', 'oauth' => '1', 'documents' => '1'])->status);
    }
    eq(200, it90_rpc($c['access'], 'tools/list')->status, 'connections were kept');
    it90_reset();
});

scenario('oauth.settings_page', function () {
    it90_reset();
    $one = it90_connect('admin', ['client_name' => 'First <i>App</i>']);
    $two = it90_connect('admin', ['client_name' => 'Second App']);
    it90_client(['client_name' => 'Never Approved']);
    $page = it91_settings_page();
    eq(200, $page->status);
    // The existing instructions and the new sections.
    has($page->raw, 'BASE64_OF_USERNAME:APPLICATION_PASSWORD', 'application-password instructions are still there');
    has($page->raw, 'Tool groups');
    foreach (['MCP access', 'Connect an app', 'Connected apps', 'Claude (web and desktop app)', 'ChatGPT', 'Claude Code', 'Codex', 'Cursor', 'Application password'] as $heading) {
        has($page->raw, $heading);
    }
    has($page->raw, 'claude mcp add --transport http divi5 ' . IT90_MCP_URL . '</code>', 'the Claude Code command without a header');
    has($page->raw, 'codex mcp add divi5 --url ' . IT90_MCP_URL);
    has($page->raw, 'codex mcp login divi5');
    has($page->raw, '&quot;url&quot;: &quot;' . IT90_MCP_URL . '&quot;', 'the Cursor configuration');
    // Connections: name (as text), user, dates; clients nobody approved are not connections.
    has($page->raw, 'First &lt;i&gt;App&lt;/i&gt;');
    lacks($page->raw, '<i>App</i>');
    has($page->raw, 'Second App');
    lacks($page->raw, 'Never Approved');
    has($page->raw, gmdate('Y-m-d'));
    foreach ([$one, $two] as $c) {
        lacks($page->raw, substr($c['access'], 4), 'no token on the page');
        lacks($page->raw, substr($c['refresh'], 4));
        lacks($page->raw, $c['client_id'], 'client ids are not shown');
    }
    eq(403, it91_settings_page('editor')->status);

    // Revoke all: nonce and administrator.
    $nonce = it91_nonce($page->raw, 'divi5_mcp_oauth_revoke_all');
    eq(403, it91_admin_post('admin', ['action' => 'divi5_mcp_oauth_revoke_all'])->status);
    eq(403, it91_admin_post('editor', ['action' => 'divi5_mcp_oauth_revoke_all', '_wpnonce' => $nonce])->status);
    eq(403, it91_admin_post('admin', ['action' => 'divi5_mcp_oauth_revoke_all', '_wpnonce' => it91_nonce($page->raw, 'divi5_mcp_oauth_revoke')])->status, 'the nonce of another form');
    eq(2, count(it90_rows('grants')));
    eq(302, it91_admin_post('admin', ['action' => 'divi5_mcp_oauth_revoke_all', '_wpnonce' => $nonce])->status);
    eq(0, count(it90_rows('grants')));
    eq(0, count(it90_rows('tokens')));
    eq(401, it90_rpc($one['access'], 'tools/list')->status);
    eq(401, it90_rpc($two['access'], 'tools/list')->status);
    has(it91_settings_page()->raw, 'No app is connected.');
    it90_reset();
});

scenario('oauth.client_metadata_documents', function () {
    it90_reset();
    $document = ['client_id' => IT93_DOC_URL, 'client_name' => 'Document App', 'redirect_uris' => ['http://localhost/callback', IT90_CALLBACK],
        'token_endpoint_auth_method' => 'none', 'grant_types' => ['authorization_code', 'refresh_token']];
    it93_documents([IT93_DOC_HOST => ['ip' => '93.184.216.34', 'body' => it_json($document)]]);
    $server = it_http('GET', IT90_OAUTH . '/authorization-server')->json;
    eq(true, $server['client_id_metadata_document_supported'], 'this stack has cURL');

    // The client id is the URL of the document: no registration.
    [$verifier, $challenge] = it90_pkce();
    $screen = it90_screen('admin', it90_query(IT93_DOC_URL, $challenge));
    eq(200, $screen->status, substr($screen->raw, 0, 400));
    has($screen->raw, 'Document App');
    has($screen->raw, IT93_DOC_URL, 'the document URL is shown as what identifies the app');
    eq(1, it93_fetches());
    eq(0, count(it90_rows('clients')), 'nothing is stored before someone approves');
    $done = it90_answer('admin', it90_form($screen), 'allow');
    eq(302, $done->status, substr($done->raw, 0, 300));
    eq(1, it93_fetches(), 'the form post reuses the document fetched a moment ago');
    $r = it90_token(['grant_type' => 'authorization_code', 'code' => it90_back($done)['code'], 'redirect_uri' => IT90_CALLBACK, 'client_id' => IT93_DOC_URL, 'code_verifier' => $verifier]);
    eq(200, $r->status, $r->raw);
    eq(200, it90_rpc($r->json['access_token'], 'tools/list')->status);
    $clients = it90_rows('clients');
    eq(1, count($clients));
    eq('cimd', $clients[0]['kind']);
    eq(IT93_DOC_URL, $clients[0]['client_id']);
    has(it91_settings_page()->raw, 'Document App');
    eq(200, it90_token(['grant_type' => 'refresh_token', 'refresh_token' => $r->json['refresh_token'], 'client_id' => IT93_DOC_URL])->status);
    // The loopback redirect URI of the document, on a port chosen at run time.
    $s = it90_screen('admin', it90_query(IT93_DOC_URL, $challenge, ['redirect_uri' => 'http://localhost:40123/callback']));
    eq(200, $s->status);
    // A redirect URI the document does not list.
    $s = it90_screen('admin', it90_query(IT93_DOC_URL, $challenge, ['redirect_uri' => 'https://evil.example/callback']));
    eq(400, $s->status);
    ok(!isset($s->headers['location']));

    // Documents that are refused: shown on the screen, never redirected, nothing stored.
    $bad = [
        'another client_id inside' => ['client_id' => 'https://other.example/oauth/client.json'] + $document,
        'a client secret' => $document + ['client_secret' => 's3cret'],
        'a secret-based method' => ['token_endpoint_auth_method' => 'client_secret_basic'] + $document,
        'no redirect URIs' => array_diff_key($document, ['redirect_uris' => 1]),
        'an http redirect URI' => ['redirect_uris' => ['http://evil.example/cb']] + $document,
    ];
    foreach ($bad as $why => $doc) {
        it93_documents([IT93_DOC_HOST => ['ip' => '93.184.216.34', 'body' => it_json($doc)]]);
        $s = it90_screen('admin', it90_query(IT93_DOC_URL, $challenge));
        eq(400, $s->status, $why);
        lacks($s->raw, 'value="allow"', $why);
        ok(!isset($s->headers['location']), $why);
        lacks($s->raw, 's3cret');
    }
    foreach (['not json' => ['body' => '<html>hello</html>'], 'a 404' => ['status' => 404, 'body' => it_json($document)], 'a redirect' => ['status' => 302, 'body' => ''],
        'larger than 32 KB' => ['body' => it_json($document + ['padding' => str_repeat('x', 40000)])]] as $why => $answer) {
        it93_documents([IT93_DOC_HOST => ['ip' => '93.184.216.34'] + $answer]);
        $s = it90_screen('admin', it90_query(IT93_DOC_URL, $challenge));
        eq(400, $s->status, $why);
        lacks($s->raw, 'value="allow"', $why);
    }

    // A good document that did not come over a connection pinned to the checked address (WordPress used another
    // transport than cURL): not used.
    it93_documents([IT93_DOC_HOST => ['ip' => '93.184.216.34', 'body' => it_json($document), 'unpinned' => true]]);
    $s = it90_screen('admin', it90_query(IT93_DOC_URL, $challenge));
    eq(400, $s->status, 'unpinned fetch');
    has($s->raw, 'could pin to a checked address');
    lacks($s->raw, 'value="allow"');
    lacks($s->raw, 'Document App', 'nothing from the document is shown');
    eq(1, it93_fetches());
    it93_documents([IT93_DOC_HOST => ['ip' => '93.184.216.34', 'body' => it_json($document)]]);
    eq(200, it90_screen('admin', it90_query(IT93_DOC_URL, $challenge))->status, 'the refusal was not cached');

    // Addresses that are never fetched (server-side request forgery): no request leaves, whatever the name says.
    $internal = ['10.0.0.5', '127.0.0.1', '169.254.169.254', '192.168.1.1', '172.17.0.1', '100.64.0.1', '0.0.0.0'];
    foreach ($internal as $ip) {
        it93_documents([IT93_DOC_HOST => ['ip' => $ip, 'body' => it_json($document)]]);
        $s = it90_screen('admin', it90_query(IT93_DOC_URL, $challenge));
        eq(400, $s->status, $ip);
        has($s->raw, 'does not resolve to a public address', $ip);
        eq(0, it93_fetches(), 'no request was made for ' . $ip);
    }
    it93_documents([IT93_DOC_HOST => ['ip' => '93.184.216.34', 'body' => it_json($document)]]);
    $urls = [
        'https://localhost/oauth/client.json', 'https://127.0.0.1/oauth/client.json', 'https://wordpress/oauth/client.json', 'https://[::1]/client.json',
        'https://169.254.169.254/latest/meta-data', 'https://app.oauth-it.example:8443/oauth/client.json', 'https://app.oauth-it.example/',
        'https://app.oauth-it.example/oauth/client.json?x=1', 'https://app.oauth-it.example/a/../oauth/client.json', 'https://user@app.oauth-it.example/oauth/client.json',
        'https://unknown-host.oauth-it.example/oauth/client.json',
    ];
    foreach ($urls as $url) {
        $s = it90_screen('admin', it90_query($url, $challenge));
        eq(400, $s->status, $url);
        ok(!isset($s->headers['location']), $url);
        lacks($s->raw, 'value="allow"', $url);
    }
    eq(0, it93_fetches(), 'none of those URLs was requested');
    // Switched off by the owner: the metadata says so, nothing is fetched, registration still works.
    eq(302, it93_switches(['mcp_access' => '1', 'oauth' => '1'])->status);
    try {
        eq(false, it_http('GET', IT90_OAUTH . '/authorization-server')->json['client_id_metadata_document_supported']);
        $s = it90_screen('admin', it90_query(IT93_DOC_URL, $challenge));
        eq(400, $s->status);
        has($s->raw, 'does not accept apps that identify themselves with a metadata document');
        eq(0, it93_fetches());
        eq(201, it90_register()->status);
    } finally {
        eq(302, it93_switches(['mcp_access' => '1', 'oauth' => '1', 'documents' => '1'])->status);
    }
    eq(true, it_http('GET', IT90_OAUTH . '/authorization-server')->json['client_id_metadata_document_supported']);
    // Someone who may not approve cannot make the site fetch anything.
    $s = it90_screen('editor', it90_query(IT93_DOC_URL, $challenge));
    eq(403, $s->status);
    eq(0, it93_fetches());
    // A document client is unknown at the token endpoint until an administrator approved it.
    $r = it90_token(['grant_type' => 'authorization_code', 'code' => 'd5c_' . str_repeat('A', 43), 'redirect_uri' => IT90_CALLBACK, 'client_id' => 'https://never.oauth-it.example/c.json', 'code_verifier' => $verifier]);
    eq('invalid_grant', $r->json['error'] ?? null);
    eq(0, it93_fetches(), 'the token endpoint never fetches');
    it90_reset();
});

scenario('oauth.pruning_and_uninstall', function () {
    it90_reset();
    $db = it_wpdb();
    $tokens = $db->prefix . 'divi5_mcp_oauth_tokens';
    $grants = $db->prefix . 'divi5_mcp_oauth_grants';
    $keep = it90_connect('admin', ['client_name' => 'Kept']);
    $gone = it90_connect('admin', ['client_name' => 'Expired']);
    $goneGrant = (int) $db->get_var("SELECT MAX(id) FROM {$grants}");
    $now = time();
    // An expired connection, an expired access token and a code used long ago.
    $db->query("UPDATE {$grants} SET expires_at = " . ($now - 10) . " WHERE id = {$goneGrant}");
    $db->query("UPDATE {$tokens} SET expires_at = " . ($now - 700) . " WHERE kind = 'access' AND grant_id <> {$goneGrant}");
    $db->query("UPDATE {$tokens} SET expires_at = " . ($now - 700) . ", used_at = " . ($now - 700) . " WHERE kind = 'code'");
    eq(401, it90_rpc($gone['access'], 'tools/list')->status, 'an expired connection is dead before it is pruned');
    delete_option('divi5_mcp_oauth_pruned');
    wp_cache_flush();
    // Pruning runs with the next token that is issued.
    $r = it90_token(['grant_type' => 'refresh_token', 'refresh_token' => $keep['refresh'], 'client_id' => $keep['client_id']]);
    eq(200, $r->status, $r->raw);
    eq(0, count(it90_rows('grants', 'id = ' . $goneGrant)), 'the expired connection is gone');
    eq(0, count(it90_rows('tokens', 'grant_id = ' . $goneGrant)), 'with its tokens');
    eq(0, count(it90_rows('tokens', "kind = 'code'")), 'old codes are gone');
    eq(0, count(it90_rows('tokens', 'expires_at < ' . ($now - 600))), 'expired tokens are gone');
    eq(1, count(it90_rows('tokens', "kind = 'refresh' AND used_at > 0")), 'the refresh token just rotated stays known, so its reuse is noticed');
    eq(200, it90_rpc($r->json['access_token'], 'tools/list')->status);

    // When creating the tables failed, callers without a login cannot make the site try again and again: for ten
    // minutes nothing is created, and everything that needs the tables answers "no".
    foreach (['tokens', 'grants', 'clients'] as $table) {
        $db->query("DROP TABLE IF EXISTS {$db->prefix}divi5_mcp_oauth_{$table}");
    }
    set_transient('divi5_mcp_oauth_install_failed', 1, 600);
    $none = function () use ($db): int {
        return count((array) $db->get_col($db->prepare('SHOW TABLES LIKE %s', $db->esc_like($db->prefix . 'divi5_mcp_oauth_') . '%')));
    };
    $r = it90_token(['grant_type' => 'refresh_token', 'refresh_token' => 'd5r_' . str_repeat('A', 43), 'client_id' => 'x']);
    eq('invalid_grant', $r->json['error'] ?? null);
    eq(401, it90_rpc('d5a_' . str_repeat('A', 43), 'tools/list')->status);
    $r = it90_register();
    eq(503, $r->status, 'registration says no: ' . $r->raw);
    eq(0, $none(), 'no table was created while the failure is remembered');
    eq(200, rpc('admin', 'tools/list')->status, 'application passwords do not need the tables');
    delete_transient('divi5_mcp_oauth_install_failed');
    eq(201, it90_register()->status, 'afterwards the tables are created on first use');
    eq(3, $none());

    // uninstall.php removes every table and option of this feature.
    $source = (string) file_get_contents(WP_PLUGIN_DIR . '/divi5-mcp/uninstall.php');
    $tables = $db->get_col($db->prepare('SHOW TABLES LIKE %s', $db->esc_like($db->prefix . 'divi5_mcp_oauth_') . '%'));
    eq(3, count($tables));
    foreach ($tables as $table) {
        has($source, "'" . substr($table, strlen($db->prefix)) . "'", 'uninstall drops ' . $table);
    }
    $options = $db->get_col("SELECT option_name FROM {$db->options} WHERE option_name LIKE 'divi5\\_mcp\\_oauth%' OR option_name = 'divi5_mcp_access'");
    ok(count($options) >= 2, 'the feature has options: ' . it_show($options));
    foreach (array_merge($options, ['divi5_mcp_access', 'divi5_mcp_oauth', 'divi5_mcp_oauth_documents']) as $option) {
        has($source, "delete_option('" . $option . "')", 'uninstall deletes ' . $option);
    }
    it90_reset();
});

// Plain permalinks give the MCP URL a query string, which neither an OAuth resource nor an issuer may have: OAuth is
// not offered there, nothing breaks, and application passwords keep working.
scenario('oauth.plain_permalinks', function () {
    it90_reset();
    $c = it90_connect();
    $plainMcp = '/?rest_route=/divi5-mcp/v1/mcp';
    $list = it_json(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
    wp_cache_flush();
    $structure = get_option('permalink_structure');
    update_option('permalink_structure', '');
    try {
        $r = it_http('POST', $plainMcp, $list, array_merge(['Content-Type: application/json'], it_auth('admin')));
        eq(200, $r->status, 'application password with plain permalinks: ' . substr($r->raw, 0, 200));
        $r = it_http('POST', $plainMcp, $list, ['Content-Type: application/json']);
        eq(401, $r->status);
        ok(!isset($r->headers['www-authenticate']), 'no OAuth pointer');
        eq('divi5_mcp_unauthorized', $r->json['code'] ?? null);
        $r = it90_rpc($c['access'], 'tools/list', null, $plainMcp);
        eq(401, $r->status, 'bearer tokens are not accepted');
        foreach (['/?rest_route=/divi5-mcp/v1/oauth/protected-resource', '/?rest_route=/divi5-mcp/v1/oauth/authorization-server'] as $path) {
            $r = it_http('GET', $path);
            eq(404, $r->status, $path);
            has((string) ($r->json['error_description'] ?? ''), 'plain permalinks');
        }
        $r = it_http('GET', '/.well-known/oauth-protected-resource');
        ok(!isset($r->json['resource']), 'no metadata at the well-known address');
        $r = it_http('POST', '/?rest_route=/divi5-mcp/v1/oauth/register', it_json(['redirect_uris' => [IT90_CALLBACK]]), ['Content-Type: application/json']);
        eq(404, $r->status);
        [, $challenge] = it90_pkce();
        eq(403, it90_screen('admin', it90_query($c['client_id'], $challenge))->status);
        $page = it91_settings_page();
        eq(200, $page->status);
        has($page->raw, 'This site uses plain permalinks.');
        has($page->raw, 'BASE64_OF_USERNAME:APPLICATION_PASSWORD');
    } finally {
        update_option('permalink_structure', $structure);
        delete_option('rewrite_rules');
        wp_cache_flush();
    }
    eq(200, it90_rpc($c['access'], 'tools/list')->status, 'back on pretty permalinks the connection works again');
    eq(200, rpc('admin', 'tools/list')->status);
    it90_reset();
});

// Phase "wordfence" (the real plugin): Wordfence switches application passwords off by default. A connected app does
// not use one, so it keeps working, and the whole flow runs with Wordfence's firewall and login security active.
scenario('oauth.wordfence_without_application_passwords', function () {
    it90_reset();
    wfConfig::set('loginSec_disableApplicationPasswords', 1);
    try {
        eq(401, rpc('admin', 'tools/list')->status, 'application passwords are off');
        $r = it90_rpc(null, 'tools/list');
        eq(401, $r->status);
        has((string) ($r->headers['www-authenticate'] ?? ''), 'resource_metadata=', 'the pointer for OAuth clients is still there');
        eq(200, it_http('GET', '/.well-known/oauth-protected-resource' . IT_MCP)->status);
        $c = it90_connect('admin', ['client_name' => 'Wordfence App']);
        $r = it90_rpc($c['access'], 'tools/list');
        eq(200, $r->status, 'the bearer token works without application passwords: ' . substr($r->raw, 0, 200));
        ok(count($r->json['result']['tools']) > 10);
        eq(false, it90_call($c['access'], 'site_info')['error']);
        eq(401, it_http('GET', '/wp-json/wp/v2/users/me', null, ['Authorization: Bearer ' . $c['access']])->status, 'and still only on the MCP route');
        $r = it90_token(['grant_type' => 'refresh_token', 'refresh_token' => $c['refresh'], 'client_id' => $c['client_id']]);
        eq(200, $r->status, $r->raw);
        eq(200, it90_rpc($r->json['access_token'], 'tools/list')->status);
    } finally {
        wfConfig::set('loginSec_disableApplicationPasswords', 0);
        it90_reset();
    }
}, ['phase' => 'wordfence']);
