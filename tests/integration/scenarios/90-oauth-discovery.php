<?php
// Connecting without an application password (OAuth 2.1): discovery and client registration. The helpers below are
// shared by 91-oauth-flow.php, 92-oauth-refusals.php and 93-oauth-admin.php.

const IT90_MCP_URL = 'http://' . IT_HOST . IT_MCP;
const IT90_OAUTH = '/wp-json/divi5-mcp/v1/oauth';
const IT90_ISSUER = 'http://' . IT_HOST . IT90_OAUTH;
const IT90_CALLBACK = 'https://app.oauth-it.example/callback';

/** Empties the OAuth tables and puts both switches back on. */
function it90_reset(): void
{
    $db = it_wpdb();
    foreach (['tokens', 'grants', 'clients'] as $table) {
        $name = $db->prefix . 'divi5_mcp_oauth_' . $table;
        if ($db->get_var($db->prepare('SHOW TABLES LIKE %s', $db->esc_like($name))) === $name) {
            $db->query("DELETE FROM {$name}");
        }
    }
    delete_option('divi5_mcp_access');
    delete_option('divi5_mcp_oauth');
    delete_option('divi5_mcp_oauth_documents');
    delete_option('divi5_mcp_oauth_pruned');
    delete_option('it_oauth_documents');
    delete_option('it_oauth_fetches');
    wp_cache_flush();
}

/** @return array<int, array<string, mixed>> */
function it90_rows(string $table, string $where = '1=1'): array
{
    $db = it_wpdb();
    return (array) $db->get_results("SELECT * FROM {$db->prefix}divi5_mcp_oauth_{$table} WHERE {$where} ORDER BY id ASC", ARRAY_A);
}

/** One browser session per user: the consent form's nonce belongs to the session that asked for it. */
function it90_cookie(string $login): string
{
    static $cookies = [];
    if (!isset($cookies[$login])) {
        wp_cache_flush();
        $user = get_user_by('login', $login);
        $expires = time() + 3600;
        $token = WP_Session_Tokens::get_instance($user->ID)->create($expires);
        $cookies[$login] = 'Cookie: ' . AUTH_COOKIE . '=' . rawurlencode(wp_generate_auth_cookie($user->ID, $expires, 'auth', $token))
            . '; ' . LOGGED_IN_COOKIE . '=' . rawurlencode(wp_generate_auth_cookie($user->ID, $expires, 'logged_in', $token));
    }
    return $cookies[$login];
}

function it90_register(array $over = []): ItResp
{
    $body = $over + ['client_name' => 'IT App', 'redirect_uris' => [IT90_CALLBACK], 'grant_types' => ['authorization_code', 'refresh_token'],
        'response_types' => ['code'], 'token_endpoint_auth_method' => 'none'];
    return it_http('POST', IT90_OAUTH . '/register', it_json($body), ['Content-Type: application/json']);
}

function it90_client(array $over = []): array
{
    $r = it90_register($over);
    eq(201, $r->status, 'registration: ' . $r->raw);
    return $r->json;
}

/** @return array{0: string, 1: string} verifier and S256 challenge */
function it90_pkce(): array
{
    $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
    return [$verifier, rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=')];
}

/** The query string of an authorization request. */
function it90_query(string $clientId, string $challenge, array $over = []): string
{
    $params = $over + ['response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => IT90_CALLBACK, 'code_challenge' => $challenge,
        'code_challenge_method' => 'S256', 'state' => 'st-' . bin2hex(random_bytes(4)), 'scope' => 'mcp', 'resource' => IT90_MCP_URL];
    return http_build_query(array_filter($params, function ($value) {
        return $value !== null;
    }), '', '&', PHP_QUERY_RFC3986);
}

/** The consent screen as the browser of $login sees it (null = not logged in). */
function it90_screen(?string $login, string $query): ItResp
{
    return it_http('GET', '/wp-admin/admin-post.php?action=divi5_mcp_authorize&' . $query, null, $login === null ? [] : [it90_cookie($login)]);
}

/** @return array<string, string> the hidden fields of the consent form */
function it90_form(ItResp $screen): array
{
    preg_match_all('/<input type="hidden" name="([^"]+)" value="([^"]*)">/', $screen->raw, $m, PREG_SET_ORDER);
    $fields = [];
    foreach ($m as $input) {
        $fields[$input[1]] = html_entity_decode($input[2], ENT_QUOTES, 'UTF-8');
    }
    return $fields;
}

/** Posts the consent form. */
function it90_answer(?string $login, array $fields, string $decision): ItResp
{
    $fields['decision'] = $decision;
    return it_http('POST', '/wp-admin/admin-post.php', http_build_query($fields, '', '&'), array_merge(
        ['Content-Type: application/x-www-form-urlencoded'],
        $login === null ? [] : [it90_cookie($login)]
    ));
}

/** @return array<string, string> the query parameters of a redirect's Location header */
function it90_back(ItResp $resp): array
{
    $params = [];
    parse_str((string) parse_url($resp->headers['location'] ?? '', PHP_URL_QUERY), $params);
    return $params;
}

function it90_token(array $params): ItResp
{
    return it_http('POST', IT90_OAUTH . '/token', http_build_query($params, '', '&'), ['Content-Type: application/x-www-form-urlencoded']);
}

/**
 * Register, approve as $login and return the authorization code with everything needed to redeem it.
 *
 * @return array{client_id: string, code: string, verifier: string, state: string, redirect_uri: string}
 */
function it90_code(string $login = 'admin', array $register = [], array $query = []): array
{
    $client = it90_client($register);
    [$verifier, $challenge] = it90_pkce();
    $state = 'st-' . bin2hex(random_bytes(6));
    $screen = it90_screen($login, it90_query($client['client_id'], $challenge, $query + ['state' => $state]));
    eq(200, $screen->status, 'consent screen: ' . substr($screen->raw, 0, 300));
    $done = it90_answer($login, it90_form($screen), 'allow');
    eq(302, $done->status, 'allow redirects: ' . substr($done->raw, 0, 300));
    $back = it90_back($done);
    ok(isset($back['code']), 'a code came back: ' . it_show($done->headers));
    eq($state, $back['state'] ?? null, 'state passed through');
    return ['client_id' => $client['client_id'], 'code' => $back['code'], 'verifier' => $verifier, 'state' => $state,
        'redirect_uri' => $query['redirect_uri'] ?? IT90_CALLBACK];
}

/**
 * The whole way to tokens.
 *
 * @return array{client_id: string, access: string, refresh: string}
 */
function it90_connect(string $login = 'admin', array $register = []): array
{
    $c = it90_code($login, $register);
    $r = it90_token(['grant_type' => 'authorization_code', 'code' => $c['code'], 'redirect_uri' => $c['redirect_uri'],
        'client_id' => $c['client_id'], 'code_verifier' => $c['verifier'], 'resource' => IT90_MCP_URL]);
    eq(200, $r->status, 'token: ' . $r->raw);
    return ['client_id' => $c['client_id'], 'access' => $r->json['access_token'], 'refresh' => $r->json['refresh_token']];
}

/** A JSON-RPC call with a bearer token (or any other Authorization value). */
function it90_rpc(?string $token, string $method, $params = null, string $path = IT_MCP, array $headers = []): ItResp
{
    $message = ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method];
    if ($params !== null) {
        $message['params'] = $params;
    }
    $auth = $token === null ? [] : ['Authorization: Bearer ' . $token];
    return it_http('POST', $path, it_json($message), array_merge(['Content-Type: application/json'], $auth, $headers));
}

/** tools/call with a bearer token; returns the decoded text of the answer. */
function it90_call(string $token, string $tool, array $args = []): array
{
    $r = it90_rpc($token, 'tools/call', ['name' => $tool, 'arguments' => $args === [] ? new stdClass() : $args]);
    eq(200, $r->status, $tool . ' with a bearer token: ' . substr($r->raw, 0, 300));
    $text = (string) ($r->json['result']['content'][0]['text'] ?? '');
    return ['error' => !empty($r->json['result']['isError']), 'text' => $text, 'data' => json_decode($text, true)];
}

scenario('oauth.discovery_challenge', function () {
    it90_reset();
    // No credentials: 401 with the old JSON body and its Basic hint, plus the pointer OAuth clients look for.
    $r = it90_rpc(null, 'initialize', ['protocolVersion' => '2025-11-25', 'capabilities' => new stdClass(), 'clientInfo' => ['name' => 'it', 'version' => '1']]);
    eq(401, $r->status);
    eq('divi5_mcp_unauthorized', $r->json['code'] ?? null, 'the JSON error body is unchanged');
    has((string) ($r->json['message'] ?? ''), 'Authorization: Basic');
    eq('Bearer resource_metadata="' . IT90_ISSUER . '/protected-resource", scope="mcp"', $r->headers['www-authenticate'] ?? null);
    // A wrong application password gets the same pointer.
    $r = it_post('nobody', it_json(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']));
    eq(401, $r->status);
    has((string) ($r->headers['www-authenticate'] ?? ''), 'resource_metadata=');
    // Application passwords work as before, and a 200 carries no challenge.
    $r = rpc('admin', 'tools/list');
    eq(200, $r->status);
    ok(!isset($r->headers['www-authenticate']), 'no challenge on success');
    // Other routes of the site are not touched.
    $r = it_http('GET', '/wp-json/wp/v2/users/me');
    eq(401, $r->status);
    ok(!isset($r->headers['www-authenticate']), 'no challenge on other REST routes');
});

scenario('oauth.discovery_documents', function () {
    it90_reset();
    $mcpPath = IT_MCP;
    // Protected resource metadata (RFC 9728): the URL from the challenge, the root form and the path-inserted form.
    foreach ([IT90_OAUTH . '/protected-resource', '/.well-known/oauth-protected-resource', '/.well-known/oauth-protected-resource' . $mcpPath] as $path) {
        $r = it_http('GET', $path);
        eq(200, $r->status, $path . ': ' . substr($r->raw, 0, 200));
        has((string) ($r->headers['content-type'] ?? ''), 'application/json', $path);
        eq(IT90_MCP_URL, $r->json['resource'] ?? null, $path . ' names the MCP URL exactly');
        eq([IT90_ISSUER], $r->json['authorization_servers'] ?? null, $path);
        eq(['header'], $r->json['bearer_methods_supported'] ?? null);
        has((string) ($r->headers['cache-control'] ?? ''), 'no-store', $path);
        eq('*', $r->headers['access-control-allow-origin'] ?? null, $path . ' is readable by browser-based clients');
        ok(!isset($r->headers['access-control-allow-credentials']), $path . ' without credentials');
    }
    // Authorization server metadata (RFC 8414): every place a client tries for an issuer with a path.
    $places = [
        '/.well-known/oauth-authorization-server' . IT90_OAUTH => false,
        '/.well-known/openid-configuration' . IT90_OAUTH => true,
        IT90_OAUTH . '/.well-known/openid-configuration' => true,
        IT90_OAUTH . '/.well-known/oauth-authorization-server' => false,
        IT90_OAUTH . '/authorization-server' => false,
        '/.well-known/oauth-authorization-server' => false,
    ];
    foreach ($places as $path => $openid) {
        $r = it_http('GET', $path);
        eq(200, $r->status, $path . ': ' . substr($r->raw, 0, 200));
        $d = $r->json;
        eq(IT90_ISSUER, $d['issuer'] ?? null, $path . ': the issuer is the same everywhere');
        eq(IT90_ISSUER . '/authorize', $d['authorization_endpoint']);
        eq(IT90_ISSUER . '/token', $d['token_endpoint']);
        eq(IT90_ISSUER . '/register', $d['registration_endpoint']);
        eq(['S256'], $d['code_challenge_methods_supported']);
        eq(['none'], $d['token_endpoint_auth_methods_supported']);
        eq(['authorization_code', 'refresh_token'], $d['grant_types_supported']);
        eq(['code'], $d['response_types_supported']);
        eq(true, $d['authorization_response_iss_parameter_supported']);
        ok(is_bool($d['client_id_metadata_document_supported']), 'the document flag is a boolean');
        eq($openid, isset($d['jwks_uri']), $path . ': jwks_uri only in the OpenID form');
        eq('*', $r->headers['access-control-allow-origin'] ?? null, $path);
        has((string) ($r->headers['cache-control'] ?? ''), 'no-store', $path);
    }
    eq(['keys' => []], it_http('GET', IT90_OAUTH . '/jwks')->json);

    // A preflight of a browser-based client.
    $r = it_http('OPTIONS', '/.well-known/oauth-protected-resource', null, ['Origin: https://inspector.example', 'Access-Control-Request-Method: GET']);
    eq(204, $r->status);
    eq('*', $r->headers['access-control-allow-origin'] ?? null);
    $r = it_http('OPTIONS', IT_MCP, null, ['Origin: https://inspector.example', 'Access-Control-Request-Method: POST', 'Access-Control-Request-Headers: authorization, mcp-protocol-version']);
    has((string) ($r->headers['access-control-allow-headers'] ?? ''), 'MCP-Protocol-Version', 'the MCP endpoint lets a browser send the protocol header');
    $r = it_http('POST', IT_MCP, '{}', ['Origin: https://inspector.example', 'Content-Type: application/json']);
    has((string) ($r->headers['access-control-expose-headers'] ?? ''), 'WWW-Authenticate', 'a browser-based client may read the challenge');

    // Only GET; and only these names.
    eq(405, it_http('POST', '/.well-known/oauth-protected-resource', '{}')->status);
    foreach (['/.well-known/oauth-protected-resource/wp-json/wp/v2/posts', '/.well-known/oauth-protected-resources', '/.well-known/security.txt',
        '/.well-known/oauth-authorization-server' . IT_MCP] as $path) {
        $r = it_http('GET', $path);
        ok(!isset($r->json['resource']) && !isset($r->json['issuer']), $path . ' is not answered with metadata');
        ok($r->status === 404 || $r->status === 301, $path . ' is left to WordPress (got ' . $r->status . ')');
    }
    // The authorization endpoint is a plain URL without a query: it forwards the browser to the screen in wp-admin.
    $r = it_http('GET', IT90_OAUTH . '/authorize?response_type=code&client_id=x&state=a%20b&evil=1&redirect_uri=' . rawurlencode('https://evil.example/cb'));
    eq(302, $r->status);
    $location = (string) ($r->headers['location'] ?? '');
    ok(strpos($location, 'http://' . IT_HOST . '/wp-admin/admin-post.php?action=divi5_mcp_authorize&') === 0, 'forwards to this site only: ' . $location);
    has($location, 'state=a%20b');
    lacks($location, 'evil=1', 'unknown parameters are dropped');
});

scenario('oauth.registration', function () {
    it90_reset();
    $r = it90_register(['client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback', 'http://localhost:8787/callback'],
        'token_endpoint_auth_method' => 'client_secret_post', 'client_uri' => 'https://claude.ai', 'logo_uri' => 'https://claude.ai/x.png']);
    eq(201, $r->status, $r->raw);
    $d = $r->json;
    eq(1, preg_match('/^divi5-[0-9a-f]{32}$/', (string) $d['client_id']));
    eq('none', $d['token_endpoint_auth_method'], 'every client is a public client');
    ok(!array_key_exists('client_secret', $d), 'no secret is issued');
    eq('Claude', $d['client_name']);
    eq(['https://claude.ai/api/mcp/auth_callback', 'http://localhost:8787/callback'], $d['redirect_uris']);
    eq(['authorization_code', 'refresh_token'], $d['grant_types']);
    has((string) ($r->headers['cache-control'] ?? ''), 'no-store');
    eq('*', $r->headers['access-control-allow-origin'] ?? null);
    $rows = it90_rows('clients');
    eq(1, count($rows));
    eq('dcr', $rows[0]['kind']);
    eq('0', (string) $rows[0]['authorized_at'], 'registered, not yet approved by anyone');
    lacks((string) $rows[0]['ip_hash'], '172.', 'the caller address is stored as a keyed hash only');
    eq(64, strlen((string) $rows[0]['ip_hash']));

    // A name is cut to 80 characters and stays text.
    $d = it90_client(['client_name' => str_repeat('N', 300) . '<script>']);
    eq(str_repeat('N', 80), $d['client_name']);

    $refused = [
        'invalid_redirect_uri' => [
            ['redirect_uris' => []],
            ['redirect_uris' => ['http://app.oauth-it.example/callback']],
            ['redirect_uris' => ['https://app.oauth-it.example/cb#frag']],
            ['redirect_uris' => ['https://user@app.oauth-it.example/cb']],
            ['redirect_uris' => ['javascript:alert(1)']],
            ['redirect_uris' => ['myapp://callback']],
            ['redirect_uris' => ['https://app.oauth-it.example/a/../b']],
            ['redirect_uris' => 'https://app.oauth-it.example/callback'],
            ['redirect_uris' => array_map(function ($i) {
                return 'https://app.oauth-it.example/cb' . $i;
            }, range(1, 11))],
        ],
        'invalid_client_metadata' => [
            ['grant_types' => ['implicit']],
            ['response_types' => ['token']],
        ],
    ];
    foreach ($refused as $error => $bodies) {
        foreach ($bodies as $body) {
            $r = it90_register($body);
            eq(400, $r->status, it_show($body));
            eq($error, $r->json['error'] ?? null, it_show($body));
            ok(($r->json['error_description'] ?? '') !== '');
        }
    }
    $r = it_http('POST', IT90_OAUTH . '/register', 'not json', ['Content-Type: text/plain']);
    eq(400, $r->status);
    eq('invalid_client_metadata', $r->json['error'] ?? null);
    $r = it_http('POST', IT90_OAUTH . '/register', it_json(['redirect_uris' => [IT90_CALLBACK], 'client_name' => str_repeat('x', 25000)]), ['Content-Type: application/json']);
    eq(400, $r->status, 'a huge body is refused');
    in_list(it_http('GET', IT90_OAUTH . '/register')->status, [404, 405], 'registration is POST only');
    eq(2, count(it90_rows('clients')), 'refused requests store nothing');
});

scenario('oauth.registration_limits', function () {
    it90_reset();
    $db = it_wpdb();
    $table = $db->prefix . 'divi5_mcp_oauth_clients';
    // 20 registrations an hour from one address.
    for ($i = 0; $i < 20; $i++) {
        eq(201, it90_register(['client_name' => 'Flood ' . $i])->status, 'registration ' . $i);
    }
    $r = it90_register(['client_name' => 'Flood 21']);
    eq(429, $r->status, $r->raw);
    eq('temporarily_unavailable', $r->json['error'] ?? null);
    ok(isset($r->headers['retry-after']));
    eq(20, count(it90_rows('clients')));

    // An hour later: the limit is free again, and clients nobody approved within a day are gone.
    $db->query("UPDATE {$table} SET created_at = created_at - 90000");
    eq(201, it90_register(['client_name' => 'Next day'])->status);
    $names = array_column(it90_rows('clients'), 'name');
    eq(['Next day'], $names, 'the 20 unused clients were pruned');

    // The table never grows beyond 200 clients: unused ones older than an hour make room, approved ones stay.
    $now = time();
    for ($i = 0; $i < 210; $i++) {
        $db->insert($table, ['client_key' => hash('sha256', 'fill' . $i), 'client_id' => 'divi5-' . md5('fill' . $i), 'kind' => 'dcr', 'name' => 'Fill ' . $i,
            'redirect_uris' => '[]', 'created_at' => $now - 4000 - $i, 'authorized_at' => $i < 5 ? $now - 4000 : 0, 'ip_hash' => '']);
    }
    eq(201, it90_register(['client_name' => 'Room made'])->status);
    $rows = it90_rows('clients');
    ok(count($rows) <= 200, 'at most 200 clients, found ' . count($rows));
    eq(5, count(array_filter($rows, function ($row) {
        return (int) $row['authorized_at'] > 0;
    })), 'approved clients are never pruned to make room');
    in_list('Room made', array_column($rows, 'name'));

    // Making room never removes a client registered within the last hour, nor one whose consent form an administrator
    // has open (however long ago it registered); the oldest unused ones go first.
    $db->query("DELETE FROM {$table}");
    $waiting = it90_client(['client_name' => 'Waiting For Consent']);
    $db->query($db->prepare("UPDATE {$table} SET created_at = %d WHERE client_id = %s", $now - 5000, $waiting['client_id']));
    [, $challenge] = it90_pkce();
    $screen = it90_screen('admin', it90_query($waiting['client_id'], $challenge));
    eq(200, $screen->status);
    $fill = function (string $name, int $count, int $age, int $authorized) use ($db, $table, $now): void {
        for ($i = 0; $i < $count; $i++) {
            $db->insert($table, ['client_key' => hash('sha256', $name . $i), 'client_id' => 'divi5-' . md5($name . $i), 'kind' => 'dcr', 'name' => $name . ' ' . $i,
                'redirect_uris' => '[]', 'created_at' => $now - $age - $i, 'authorized_at' => $authorized, 'ip_hash' => '']);
        }
    };
    $fill('Recent', 30, 1800, 0);
    $fill('Old', 175, 4000, 0);
    eq(201, it90_register(['client_name' => 'Newest'])->status);
    $names = array_column(it90_rows('clients'), 'name');
    ok(count($names) <= 200, 'at most 200 clients, found ' . count($names));
    in_list('Waiting For Consent', $names, 'the client with an open consent form stays');
    eq(30, count(preg_grep('/^Recent /', $names)), 'clients of the last hour stay');
    eq(125, count(preg_grep('/^Old /', $names)), 'the 50 oldest unused clients made room');
    in_list('Old 0', $names, 'the newest of the old ones stay');
    not_in_list('Old 174', $names, 'the oldest go');
    $done = it90_answer('admin', it90_form($screen), 'allow');
    eq(302, $done->status, 'the open consent form still works');
    ok(isset(it90_back($done)['code']));
    // Nothing older than an hour to remove: registration is refused, the recent clients stay.
    $db->query("DELETE FROM {$table}");
    $fill('Recent', 55, 1800, 0);
    $fill('Approved', 145, 4000, $now);
    eq(503, it90_register(['client_name' => 'No room for now'])->status);
    eq(55, count(preg_grep('/^Recent /', array_column(it90_rows('clients'), 'name'))), 'no recent client was evicted');
    $db->query("DELETE FROM {$table}");
    $db->query("DELETE FROM {$db->prefix}divi5_mcp_oauth_tokens");
    $fill('Fill', 195, 4000, 0);
    $db->query("UPDATE {$table} SET authorized_at = {$now} - 4000 WHERE name IN ('Fill 0', 'Fill 1', 'Fill 2', 'Fill 3', 'Fill 4')");

    // Full of approved clients: registration is refused instead of growing.
    $db->query("UPDATE {$table} SET authorized_at = {$now}, created_at = {$now} - 4000");
    $have = count(it90_rows('clients'));
    for ($i = 0; $i < 200 - $have; $i++) {
        $db->insert($table, ['client_key' => hash('sha256', 'full' . $i), 'client_id' => 'divi5-' . md5('full' . $i), 'kind' => 'dcr', 'name' => 'Full ' . $i,
            'redirect_uris' => '[]', 'created_at' => $now - 4000, 'authorized_at' => $now, 'ip_hash' => '']);
    }
    $r = it90_register(['client_name' => 'No room']);
    eq(503, $r->status, $r->raw);
    eq(200, count(it90_rows('clients')));
    it90_reset();
});
