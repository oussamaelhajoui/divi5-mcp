<?php
// Transport, authentication, tools/list, schemas, site_info, version gate.

const IT_PAGE_TOOLS = [
    'get_authoring_guide', 'get_module_schema', 'validate_layout', 'list_content', 'get_page', 'create_page', 'replace_page',
    'set_page_meta', 'trash_content', 'update_module', 'insert_module', 'move_module', 'delete_module', 'list_versions',
    'restore_version', 'import_media',
];
const IT_SITE_TOOLS = ['site_info', 'get_site_profile', 'set_site_profile', 'inspect_post', 'inspect_theme_builder', 'inspect_design', 'inspect_modules', 'clone_as_draft'];

scenario('protocol.auth', function () {
    $body = '{"jsonrpc":"2.0","id":1,"method":"ping"}';

    $r = it_post(null, $body);
    eq(401, $r->status, 'no credentials');
    eq('divi5_mcp_unauthorized', $r->json['code'] ?? null);

    $r = it_post('admin', $body);
    eq(200, $r->status, 'valid application password');

    $bad = it_http('POST', IT_MCP, $body, ['Content-Type: application/json', 'Authorization: Basic ' . base64_encode('admin:definitely wrong')]);
    eq(401, $bad->status, 'wrong application password');

    $unknownUser = it_http('POST', IT_MCP, $body, ['Content-Type: application/json', 'Authorization: Basic ' . base64_encode('nobody:abcd efgh')]);
    eq(401, $unknownUser->status, 'unknown user');

    // GET is not offered (no server-initiated stream), with or without credentials.
    foreach ([[], it_auth('admin')] as $headers) {
        $g = it_http('GET', IT_MCP, null, $headers);
        eq(405, $g->status, 'GET');
    }

    // Garbage and non-single-message bodies.
    eq(400, it_post('admin', '{not json')->status, 'invalid JSON');
    $r = it_post('admin', '[{"jsonrpc":"2.0","id":1,"method":"ping"}]');
    eq(-32600, $r->json['error']['code'] ?? null, 'a batch is an invalid request');
    $r = it_post('admin', '{"jsonrpc":"1.0","id":1,"method":"ping"}');
    eq(-32600, $r->json['error']['code'] ?? null, 'wrong jsonrpc version');
});

// Finding: the controller sets "Allow: POST" on its 405, but WordPress's rest_send_allow_header filter replaces it
// with the methods of the route the caller may use ("GET" here), so the header contradicts the 405 it accompanies.
scenario('protocol.get_405_allow_header', function () {
    $g = it_http('GET', IT_MCP, null, it_auth('admin'));
    eq(405, $g->status);
    has($g->headers['allow'] ?? '', 'POST', 'Allow header of the 405');
    lacks($g->headers['allow'] ?? '', 'GET', 'Allow header must not offer GET');
}, ['known_failure' => 'Allow header says GET on the 405 (WordPress rest_send_allow_header overrides the controller header); cosmetic']);

scenario('protocol.basics', function () {
    $r = rpc('admin', 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass(), 'clientInfo' => ['name' => 'it', 'version' => '1']]);
    eq(200, $r->status);
    eq('2025-06-18', $r->json['result']['protocolVersion'], 'supported protocol version is echoed');
    eq('divi5-mcp', $r->json['result']['serverInfo']['name']);
    ok($r->json['result']['serverInfo']['version'] !== '', 'serverInfo.version');
    ok(isset($r->obj->result->capabilities->tools) && $r->obj->result->capabilities->tools instanceof stdClass, 'capabilities.tools is an object');

    $r = rpc('admin', 'initialize', ['protocolVersion' => '1999-01-01']);
    eq('2025-11-25', $r->json['result']['protocolVersion'], 'unknown protocol version falls back to the newest');

    $r = rpc('admin', 'ping', null, 7);
    eq(7, $r->json['id']);
    has($r->raw, '"result":{}', 'ping result is an empty object, not a list');

    // Notification: 202 and no body at all.
    $r = rpc('admin', 'notifications/initialized', null, null);
    eq(202, $r->status, 'notification');
    eq('', $r->raw, 'notification body');

    $r = rpc('admin', 'resources/list', null, 3);
    eq(-32601, $r->json['error']['code'], 'unknown method');

    $r = call('admin', 'no_such_tool');
    ok($r->isError, 'unknown tool is an error');
    eq(-32602, $r->rpcError['code'] ?? null, 'unknown tool code');

    // arguments: [] / missing / null all mean "no arguments".
    foreach (['"arguments":[]', '"arguments":null', '"x":1'] as $variant) {
        $r = it_post('admin', '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"site_info",' . $variant . '}}');
        ok(empty($r->json['result']['isError']), 'site_info with ' . $variant);
    }
});

scenario('tools.list_per_role', function () {
    $admin = tool_names('admin');
    foreach (array_merge(IT_PAGE_TOOLS, IT_SITE_TOOLS) as $name) {
        in_list($name, $admin, 'admin tool');
    }
    // New tools may be added; the list only has to contain the known ones.
    ok(count($admin) >= 24, 'admin has at least the 24 known tools, got ' . count($admin));

    eq([], tool_names('subscriber'), 'subscriber sees no tools');

    $editor = tool_names('editor');
    in_list('get_page', $editor);
    in_list('import_media', $editor);
    not_in_list('set_site_profile', $editor, 'editor lacks manage_options');

    $author = tool_names('author');
    in_list('update_module', $author);
    in_list('import_media', $author, 'author has upload_files');
    not_in_list('set_site_profile', $author);

    $contributor = tool_names('contributor');
    in_list('get_page', $contributor);
    not_in_list('import_media', $contributor, 'contributor lacks upload_files');
    not_in_list('set_site_profile', $contributor);

    // A hidden tool is also refused when called directly.
    err_call('subscriber', 'site_info', null, 'edit_posts');
    err_call('contributor', 'import_media', ['url' => 'https://example.com/a.jpg', 'alt' => 'Een lang genoeg alt', 'filename' => 'mooie-tegels-vloer'], 'upload_files');
    err_call('editor', 'set_site_profile', ['brand' => 'x'], 'manage_options');
});

scenario('tools.schema_sanity', function () {
    foreach (['admin', 'editor'] as $user) {
        $r = rpc($user, 'tools/list');
        ok(isset($r->obj->result->tools) && is_array($r->obj->result->tools), 'tools array');
        foreach ($r->obj->result->tools as $tool) {
            $n = $tool->name;
            ok(is_string($tool->description) && trim($tool->description) !== '', $n . ': description');
            ok($tool->inputSchema instanceof stdClass, $n . ': inputSchema is an object');
            eq('object', $tool->inputSchema->type ?? null, $n . ': inputSchema.type');
            ok(isset($tool->inputSchema->properties) && $tool->inputSchema->properties instanceof stdClass, $n . ': properties must be an object ({}), not a list ([])');
            $props = array_keys(get_object_vars($tool->inputSchema->properties));
            foreach ((array) ($tool->inputSchema->required ?? []) as $required) {
                in_list($required, $props, $n . ': required entry must be a property');
            }
            foreach (get_object_vars($tool->inputSchema->properties) as $prop => $schema) {
                ok($schema instanceof stdClass, $n . '.' . $prop . ': property schema is an object');
                if (($schema->type ?? '') === 'array') {
                    ok(isset($schema->items), $n . '.' . $prop . ': array property needs items');
                }
                ok(isset($schema->type) || isset($schema->enum), $n . '.' . $prop . ': property has a type');
            }
        }
    }
});

scenario('site.info_shape_no_secrets', function () {
    $out = ok_call('admin', 'site_info');
    $d = $out->data;
    ok(preg_match('/^\d+\.\d+/', $d['plugin_version']) === 1, 'plugin_version');
    ok($d['site_url'] !== '', 'site_url');
    ok($d['wordpress_version'] !== '' && $d['php_version'] !== '', 'versions');
    eq('5.18.2', $d['divi']['et_builder_version'], 'fake Divi version');
    eq('admin', $d['user']['login']);
    eq(['administrator'], $d['user']['roles']);
    eq(true, $d['page_tools']['available']);
    ok(is_string($d['page_tools']['reason']), 'page_tools.reason');
    ok(is_bool($d['media']['webp_supported']), 'media.webp_supported');
    ok(array_key_exists('ffmpeg', $d['media']), 'media.ffmpeg');
    ok(is_int($d['revisions_to_keep']), 'revisions_to_keep');
    ok(is_array($d['active_plugins']) && count($d['active_plugins']) >= 1, 'active_plugins');
    foreach ($d['active_plugins'] as $plugin) {
        $keys = array_keys($plugin);
        sort($keys);
        eq(['name', 'slug', 'version'], $keys, 'active plugin entries carry only name, version, slug');
    }
    ok(is_array($d['tool_groups']), 'tool_groups');

    // No secrets anywhere in the answer: application passwords, salts, the database password.
    $secrets = [];
    foreach (It::$creds as $c) {
        $secrets[] = $c['pass'];
        $secrets[] = str_replace(' ', '', $c['pass']);
    }
    foreach (['AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'DB_PASSWORD'] as $constant) {
        if (defined($constant) && strlen((string) constant($constant)) >= 2) {
            $secrets[] = (string) constant($constant);
        }
    }
    foreach ($secrets as $secret) {
        if (strlen($secret) >= 8) {
            lacks($out->text, $secret, 'secret value in site_info');
        }
    }
    ok(preg_match('/"[^"]*(password|passwd|secret|token|salt|api_key|auth_key)[^"]*"\s*:/i', $out->text) === 0, 'no key that looks like a secret in site_info');
    lacks($out->text, 'divi5_mcp_site_profile');
});

scenario('divi.version_gate', function () {
    try {
        foreach (['5.0.9', '4.27', 'none'] as $version) {
            update_option('it_fake_divi_version', $version);
            $names = tool_names('admin');
            foreach (IT_PAGE_TOOLS as $tool) {
                not_in_list($tool, $names, "page tool hidden with Divi $version");
            }
            in_list('site_info', $names, 'site_info stays');
            in_list('get_site_profile', $names, 'site profile tools stay');
            $r = call('admin', 'get_page', ['post_id' => 1]);
            ok($r->isError, 'page tool refused');
            has($r->text, 'Unknown tool', 'hidden tools are unknown');
            $info = ok_call('admin', 'site_info')->data;
            eq(false, $info['page_tools']['available'], "page_tools with $version");
            has($info['page_tools']['reason'], $version === 'none' ? 'ET_BUILDER_VERSION' : $version);
            has($info['page_tools']['reason'], $version === 'none' ? 'not active' : '5.1');
        }
        foreach (['5.1', '5.18.2', '6.0.0'] as $version) {
            update_option('it_fake_divi_version', $version);
            $names = tool_names('admin');
            foreach (IT_PAGE_TOOLS as $tool) {
                in_list($tool, $names, "page tool present with Divi $version");
            }
            eq(true, ok_call('admin', 'site_info')->data['page_tools']['available']);
        }
    } finally {
        update_option('it_fake_divi_version', '5.18.2');
    }
});
