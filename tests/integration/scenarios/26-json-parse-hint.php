<?php
// A cut-off body sent as application/json gets the plugin's hint, not WordPress's generic invalid-JSON error.

scenario('protocol.parse_error_hint_for_application_json', function () {
    $cut = '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"create_page","arguments":{"layout":[{"module":"divi/sec';
    $r = it_http('POST', IT_MCP, $cut, array_merge(['Content-Type: application/json'], it_auth('admin')));
    eq(400, $r->status, 'invalid JSON');
    ok(is_array($r->json) && $r->json['jsonrpc'] === '2.0', 'a JSON-RPC answer, got ' . substr($r->raw, 0, 200));
    eq(-32700, $r->json['error']['code']);
    has($r->raw, 'probably cut off');
    has($r->raw, 'one section per call');
    ok(strpos($r->raw, 'rest_invalid_json') === false, 'not the WordPress error');

    // A valid body still works, an unauthenticated caller still gets 401 first.
    ok_call('admin', 'site_info');
    $anon = it_http('POST', IT_MCP, $cut, ['Content-Type: application/json']);
    ok($anon->status === 401 || $anon->status === 403 || $anon->status === 400, 'anonymous caller refused, status ' . $anon->status);
    ok(strpos($anon->raw, 'probably cut off') === false, 'the hint is for authenticated callers only');
});
