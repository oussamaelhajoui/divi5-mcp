<?php
// SVG Support. Main phase: the plugin is not installed; the settings tools say so, import_media refuses SVG and
// audit_svg still scans the media library. Phase "svgsupport" (phases/svgsupport.sh): the REAL svg-support from
// wordpress.org; an SVG is imported through import_media, the settings go round trip through the plugin's own option
// and the weakening of upload safety needs the two-step confirmation.

const IT61_FIX_DIR = '/uploads/it-fixtures/';
const IT61_FIX_URL = 'http://wordpress/wp-content/uploads/it-fixtures/';
const IT61_SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 60" width="120" height="60"><rect width="120" height="60" fill="#123456"/><circle cx="60" cy="30" r="20" fill="#ffcc00"/></svg>';

function it_svg(string $name, callable $body): void
{
    scenario($name, $body, ['phase' => 'svgsupport']);
}

function it61_import(string $file, string $svg, string $slug, string $user = 'admin'): ItOut
{
    $dir = WP_CONTENT_DIR . IT61_FIX_DIR;
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    file_put_contents($dir . $file, $svg);
    return call($user, 'import_media', ['url' => IT61_FIX_URL . $file, 'alt' => 'Een gele cirkel op een donkerblauw vlak', 'filename' => $slug]);
}

/** The plugin's option, read fresh from the database. */
function it61_option(): array
{
    wp_cache_flush();
    $value = get_option('bodhi_svgs_settings', []);
    return is_array($value) ? $value : [];
}

function it61_read(): array
{
    return ok_call('admin', 'get_svg_support_settings')->data;
}

function it61_values(): array
{
    $out = [];
    foreach (it61_read()['settings'] as $key => $entry) {
        $out[$key] = $entry['value'];
    }
    return $out;
}

function it61_set(array $changes): array
{
    return ok_call('admin', 'set_svg_support_settings', ['changes' => $changes, 'expected_state_hash' => it61_read()['state_hash']])->data;
}

/** An SVG attachment made directly (as if uploaded before any check existed). */
function it61_attachment(string $name, string $bytes): int
{
    $upload = wp_upload_dir();
    $path = $upload['path'] . '/' . $name;
    file_put_contents($path, $bytes);
    $id = wp_insert_attachment(['post_mime_type' => 'image/svg+xml', 'post_title' => $name, 'post_status' => 'inherit'], $path);
    if (!is_int($id) || $id < 1) {
        it_fail('fixture attachment ' . $name);
    }
    return $id;
}

// ---------------------------------------------------------------- main phase: the plugin is absent

scenario('svgsupport_absent.tools_explain_and_svg_is_refused', function () {
    delete_option('it61_mime');
    $names = tool_names('admin');
    foreach (['get_svg_support_settings', 'set_svg_support_settings', 'weaken_svg_support_settings', 'restore_svg_support_settings', 'audit_svg'] as $tool) {
        in_list($tool, $names);
        not_in_list($tool, tool_names('editor'), $tool . ' needs manage_options');
    }
    $read = ok_call('admin', 'get_svg_support_settings')->data;
    eq(false, $read['active']);
    has($read['note'], 'install_plugin {"slug": "svg-support"}');
    err_call('admin', 'set_svg_support_settings', ['changes' => ['minify' => true], 'dry_run' => true], 'is not active on this site');
    err_call('admin', 'restore_svg_support_settings', ['index' => 0], 'is not active');
    // The dangerous tool refuses before a confirmation code is issued.
    $weaken = err_call('admin', 'weaken_svg_support_settings', ['changes' => ['sanitize_front_end' => false], 'expected_state_hash' => 'x'], 'is not active');
    lacks($weaken->text, 'confirmation_code');
    // Without an SVG plugin the existing refusal of import_media stands.
    $refused = it61_import('it61-geen-plugin.svg', IT61_SVG, 'gele-cirkel-blauw-vlak-zonder-plugin');
    ok($refused->isError, 'SVG refused without an SVG plugin');
    has($refused->text, 'This site does not allow SVG uploads.');
    err_call('admin', 'get_authoring_guide', ['topic' => 'svg_support'], 'Unknown topic');
});

scenario('svgsupport_absent.audit_scans_the_media_library', function () {
    delete_option('it61_mime');
    $hostile = '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" onload="it61GeheimeInhoud()"><script>it61GeheimeInhoud("abc")</script>'
        . '<foreignObject><body xmlns="http://www.w3.org/1999/xhtml">x</body></foreignObject><image xlink:href="https://extern.example.test/a.png"/><a href="JAVA&#x09;SCRIPT:it61GeheimeInhoud()"><rect/></a>'
        . '<image href="data:text/html;base64,PHNjcmlwdD4="/></svg>';
    $ids = [
        'clean' => it61_attachment('it61-schoon.svg', IT61_SVG),
        'hostile' => it61_attachment('it61-vijandig.svg', $hostile),
        'link' => it61_attachment('it61-link.svg', '<svg xmlns="http://www.w3.org/2000/svg"><a href="https://extern.example.test/"><rect width="1" height="1"/></a></svg>'),
        'gzip' => it61_attachment('it61-gezipt.svgz', (string) gzencode($hostile)),
        'big' => it61_attachment('it61-groot.svg', '<svg xmlns="http://www.w3.org/2000/svg">' . str_repeat('<rect width="1" height="1"/>', 40000) . '</svg>'),
        'broken' => it61_attachment('it61-kapot.svg', '<svg><rect><script>it61GeheimeInhoud()</svg>'),
    ];
    $missing = it61_attachment('it61-weg.svg', IT61_SVG);
    unlink((string) get_attached_file($missing));
    $ids['missing'] = $missing;
    try {
        $audit = ok_call('admin', 'audit_svg');
        $d = $audit->data;
        eq(['active' => false], $d['svg_plugin']['svg_support']);
        eq(false, $d['svg_plugin']['svg_upload_allowed_for_connected_user']);
        has($d['svg_plugin']['note'], 'SVG uploads are not allowed on this site');
        $lib = $d['media_library'];
        ok($lib['svg_files_scanned'] >= 7, 'scanned: ' . $lib['svg_files_scanned']);
        $by = array_column($lib['files_with_findings'], null, 'attachment_id');
        ok(!isset($by[$ids['clean']]), 'a clean file is not listed');
        eq('it61-vijandig.svg', $by[$ids['hostile']]['file']);
        eq('dangerous', $by[$ids['hostile']]['verdict']);
        $codes = array_column($by[$ids['hostile']]['findings'], 'count', 'code');
        foreach (['script', 'event_handler', 'foreign_object', 'javascript_url', 'external_reference', 'data_uri_other'] as $code) {
            ok(isset($codes[$code]) && $codes[$code] >= 1, 'hostile file: ' . $code . ' found in ' . it_show($codes));
        }
        eq('review', $by[$ids['link']]['verdict']);
        eq(['external_reference'], array_column($by[$ids['link']]['findings'], 'code'));
        eq('not_scanned', $by[$ids['gzip']]['verdict']);
        has($by[$ids['gzip']]['reason'], 'gzip');
        eq('not_scanned', $by[$ids['big']]['verdict']);
        has($by[$ids['big']]['reason'], '1 MB');
        eq('dangerous', $by[$ids['broken']]['verdict']);
        eq(false, $by[$ids['broken']]['well_formed_xml']);
        eq('not_scanned', $by[$ids['missing']]['verdict']);
        ok($lib['dangerous'] >= 2 && $lib['review'] >= 1 && $lib['not_scanned'] >= 3 && $lib['clean'] >= 1, 'totals: ' . it_show($lib));
        // File names and kinds of findings only: nothing of the content.
        foreach (['it61GeheimeInhoud', 'extern.example.test', 'PHNjcmlwdD4'] as $content) {
            lacks($audit->text, $content, 'no file content in the audit');
        }
        ok(count($d['advice']) >= 2, 'advice for dangerous and unscanned files');
    } finally {
        foreach ($ids as $id) {
            wp_delete_attachment($id, true);
        }
    }
});

// ---------------------------------------------------------------- phase svgsupport: the real plugin

it_svg('svgsupport.detect_and_read', function () {
    $read = it61_read();
    eq(true, $read['active']);
    ok(preg_match('/^\d+\.\d+/', (string) $read['version']) === 1, 'version: ' . it_show($read['version']));
    echo '         (info) SVG Support ' . $read['version'] . "\n";
    eq(['upload_roles', 'unsanitized_upload_roles', 'sanitize_front_end', 'minify', 'frontend_css', 'advanced_mode', 'css_target_class', 'skip_nested_svg', 'js_in_footer', 'use_vanilla_js', 'use_expanded_js', 'force_inline_svg', 'auto_insert_class', 'delete_data_on_uninstall'], array_keys($read['settings']));
    foreach ($read['settings'] as $key => $entry) {
        foreach (['value', 'what', 'advice', 'weakening_needs_confirmation'] as $field) {
            ok(array_key_exists($field, $entry), $key . ' has ' . $field);
        }
    }
    // The plugin's own defaults are the safe state.
    eq(['administrator'], $read['settings']['upload_roles']['value']);
    eq([], $read['settings']['unsanitized_upload_roles']['value']);
    eq(true, $read['settings']['sanitize_front_end']['value']);
    eq(false, $read['settings']['advanced_mode']['value']);
    eq([], $read['weak_now']);
    eq(true, $read['svg_upload_allowed_for_connected_user']);
    in_list('editor', $read['roles_on_this_site']);
    eq([], $read['snapshots']);
    $audit = ok_call('admin', 'audit_svg')->data;
    eq(true, $audit['svg_plugin']['svg_support']['active']);
    eq('roles: administrator (with the upload_files capability)', $audit['svg_plugin']['who_may_upload']);
    eq('every upload is sanitised', $audit['svg_plugin']['sanitize_on_upload']);
    has(ok_call('admin', 'get_authoring_guide', ['topic' => 'svg_support'])->text, 'weaken_svg_support_settings');
    has(ok_call('admin', 'get_authoring_guide')->text, "\n- svg_support: ");
});

it_svg('svgsupport.import_media_stores_an_svg', function () {
    eq(false, get_option('it61_mime'), 'the stand-in SVG plugin of scenario 20 is off');
    $out = it61_import('it61-goed.svg', IT61_SVG, 'gele-cirkel-blauw-vlak-vector');
    ok(!$out->isError, 'SVG accepted with SVG Support active: ' . $out->text);
    eq(true, $out->data['svg']);
    eq('image/svg+xml', $out->data['mime_type']);
    eq('svg', pathinfo($out->data['url'], PATHINFO_EXTENSION));
    $id = (int) $out->data['attachment_id'];
    wp_cache_flush();
    eq('attachment', get_post_type($id));
    eq('image/svg+xml', get_post_mime_type($id));
    $file = (string) get_attached_file($id);
    ok(is_file($file), 'the file is in the uploads folder');
    has((string) file_get_contents($file), '<circle', 'the graphic survived SVG Support\'s sanitiser');
    eq('Een gele cirkel op een donkerblauw vlak', get_post_meta($id, '_wp_attachment_image_alt', true));
    eq(200, it_anon((string) $out->data['url'])->status, 'the stored SVG is served');
    $listed = ok_call('admin', 'list_media', ['mime' => 'image/svg+xml'])->data;
    in_list($id, array_column($listed['items'], 'id'), 'it is in the media library list');
    // The audit sees it as clean.
    $audit = ok_call('admin', 'audit_svg')->data;
    ok(!isset(array_column($audit['media_library']['files_with_findings'], null, 'attachment_id')[$id]), 'the imported SVG has no findings');
    ok($audit['media_library']['clean'] >= 1, 'clean files counted');

    // This plugin's own allow-list stays the gate, also with a sanitiser plugin active.
    $bad = it61_import('it61-script.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'gele-cirkel-met-script-test');
    ok($bad->isError, 'script SVG refused');
    has($bad->text, 'not safe');
    // An editor is not in SVG Support's upload roles: refused as before.
    $editor = it61_import('it61-editor.svg', IT61_SVG, 'gele-cirkel-blauw-vlak-redacteur', 'editor');
    ok($editor->isError, 'editor may not upload SVG');
    has($editor->text, 'This site does not allow SVG uploads.');
    wp_delete_attachment($id, true);
});

it_svg('svgsupport.settings_round_trip', function () {
    $start = it61_option();
    $values = it61_values();
    lacks(it_http('GET', '/')->raw, 'svgs-inline', 'no inline script before advanced mode');

    err_call('admin', 'set_svg_support_settings', ['changes' => ['sanitize_svg' => false], 'dry_run' => true], 'Unknown setting "sanitize_svg"');
    err_call('admin', 'set_svg_support_settings', ['changes' => ['upload_roles' => ['superuser']], 'dry_run' => true], 'is not a role on this site');
    err_call('admin', 'set_svg_support_settings', ['changes' => ['css_target_class' => '"><script>'], 'dry_run' => true], 'one CSS class name');
    err_call('admin', 'set_svg_support_settings', ['changes' => ['minify' => 'yes'], 'dry_run' => true], 'must be true or false');
    err_call('admin', 'set_svg_support_settings', ['changes' => [], 'dry_run' => true], '"changes" must be an object');

    $changes = ['minify' => true, 'advanced_mode' => true, 'css_target_class' => 'it61-inline', 'use_vanilla_js' => true, 'js_in_footer' => true, 'skip_nested_svg' => true, 'delete_data_on_uninstall' => true, 'sanitize_front_end' => true];
    $dry = ok_call('admin', 'set_svg_support_settings', ['changes' => $changes, 'dry_run' => true])->data;
    eq(['minify', 'advanced_mode', 'css_target_class', 'use_vanilla_js', 'js_in_footer', 'skip_nested_svg', 'delete_data_on_uninstall'], array_keys($dry['will_change']));
    eq(['sanitize_front_end'], $dry['already_set']);
    eq($start, it61_option(), 'dry_run changes nothing');
    err_call('admin', 'set_svg_support_settings', ['changes' => $changes], 'expected_state_hash');
    err_call('admin', 'set_svg_support_settings', ['changes' => $changes, 'expected_state_hash' => '0000000000000000'], 'changed since you read them');
    eq($start, it61_option());

    $done = ok_call('admin', 'set_svg_support_settings', ['changes' => $changes, 'expected_state_hash' => $dry['state_hash']])->data;
    eq(array_fill_keys(array_keys($dry['will_change']), true), $done['verified']);
    // Stored exactly as the plugin's settings screen stores it.
    $option = it61_option();
    eq('on', $option['minify_svg']);
    eq('on', $option['advanced_mode']);
    eq('it61-inline', $option['css_target']);
    eq('on', $option['use_vanilla_js']);
    eq('on', $option['js_foot_choice']);
    eq('1', $option['skip_nested_svg']);
    eq('on', $option['del_plugin_data']);
    eq('on', $option['sanitize_svg_front_end']);
    eq(['administrator'], $option['restrict']);
    eq(['none'], $option['sanitize_on_upload_roles'], 'an empty role picker is stored as ["none"]');
    ok(!isset($option['force_inline_svg']) && !isset($option['frontend_css']), 'unchecked switches are left out');
    $now = it61_values();
    eq(array_merge($values, $changes), $now);
    eq(true, it61_read()['svg_upload_allowed_for_connected_user'], 'the administrator may still upload');
    // The plugin really uses them: its inline script is on the front page with the chosen class.
    $home = it_http('GET', '/')->raw;
    has($home, 'svgs-inline-vanilla');
    has($home, 'it61-inline');

    // Nobody may upload: safe, so no confirmation; import_media then refuses.
    $none = it61_set(['upload_roles' => []]);
    eq(['upload_roles' => true], $none['verified']);
    eq(['none'], it61_option()['restrict']);
    has(it61_import('it61-niemand.svg', IT61_SVG, 'gele-cirkel-blauw-vlak-niemand')->text, 'This site does not allow SVG uploads.');

    // Back to the very first state.
    $snapshots = it61_read()['snapshots'];
    eq(2, count($snapshots));
    eq('set_svg_support_settings', $snapshots[1]['source']);
    $plan = ok_call('admin', 'restore_svg_support_settings', ['index' => 1, 'dry_run' => true])->data;
    ok(count((array) $plan['will_change']) === 8, 'restore plan: ' . it_show(array_keys((array) $plan['will_change'])));
    err_call('admin', 'restore_svg_support_settings', ['index' => 1], 'expected_state_hash');
    err_call('admin', 'restore_svg_support_settings', ['index' => 9, 'dry_run' => true], 'No snapshot 9');
    $restored = ok_call('admin', 'restore_svg_support_settings', ['index' => 1, 'expected_state_hash' => $plan['state_hash']])->data;
    ok(!in_array(false, $restored['verified'], true), 'restore verified');
    eq($values, it61_values());
    lacks(it_http('GET', '/')->raw, 'svgs-inline');
    $again = it61_import('it61-terug.svg', IT61_SVG, 'gele-cirkel-blauw-vlak-terug');
    ok(!$again->isError, 'SVG import works again after the restore: ' . $again->text);
    wp_delete_attachment((int) $again->data['attachment_id'], true);
});

it_svg('svgsupport.weakening_needs_confirmation', function () {
    $before = it61_option();
    $hash = it61_read()['state_hash'];
    // The normal tool refuses every weakening and says why.
    foreach ([['unsanitized_upload_roles' => ['administrator']], ['upload_roles' => ['administrator', 'editor']], ['sanitize_front_end' => false]] as $weak) {
        $e = err_call('admin', 'set_svg_support_settings', ['changes' => $weak, 'expected_state_hash' => $hash], 'weaken_svg_support_settings');
        has($e->text, 'stored XSS');
    }
    $mixed = err_call('admin', 'set_svg_support_settings', ['changes' => ['minify' => true, 'sanitize_front_end' => false], 'expected_state_hash' => $hash], 'Refused, nothing was changed');
    eq($before, it61_option(), 'a mixed call changes nothing at all');

    // The confirmed tool: refusals come before a code is issued.
    $tools = rpc('admin', 'tools/list')->json['result']['tools'];
    $tool = array_values(array_filter($tools, function ($t) {
        return $t['name'] === 'weaken_svg_support_settings';
    }))[0];
    has($tool['description'], 'DANGEROUS TOOL');
    eq('string', $tool['inputSchema']['properties']['confirmation_code']['type']);
    $args = ['changes' => ['unsanitized_upload_roles' => ['administrator']], 'expected_state_hash' => $hash];
    lacks(err_call('admin', 'weaken_svg_support_settings', ['changes' => ['minify' => true], 'expected_state_hash' => $hash], 'only takes')->text, 'confirmation_code');
    err_call('admin', 'weaken_svg_support_settings', ['changes' => ['upload_roles' => ['administrator']], 'expected_state_hash' => $hash], 'need no confirmation');
    err_call('admin', 'weaken_svg_support_settings', ['changes' => $args['changes']], 'expected_state_hash');
    err_call('admin', 'weaken_svg_support_settings', ['changes' => $args['changes'], 'expected_state_hash' => '0000000000000000'], 'changed since you read them');

    // Step 1: a preview that says why it is dangerous; nothing changes.
    $first = ok_call('admin', 'weaken_svg_support_settings', $args);
    eq(true, $first->data['requires_confirmation']);
    has($first->data['preview']['summary'], 'PREVIEW (nothing has changed yet): Make SVG uploads LESS SAFE');
    has($first->data['preview']['summary'], 'administrator');
    has($first->data['preview']['why_dangerous'], 'stored XSS');
    eq(['from' => [], 'to' => ['administrator']], $first->data['preview']['will_change']['unsanitized_upload_roles']);
    has($first->data['next_step'], 'wait for their go-ahead');
    $code = (string) $first->data['confirmation_code'];
    ok(preg_match('/^[0-9a-f]{32}$/', $code) === 1, 'a 32-hex code');
    eq($before, it61_option(), 'the preview changes nothing');
    // The code only confirms exactly the previewed call.
    err_call('admin', 'weaken_svg_support_settings', ['changes' => ['unsanitized_upload_roles' => ['administrator', 'editor']], 'expected_state_hash' => $hash, 'confirmation_code' => $code], 'arguments differ');
    eq($before, it61_option());
    err_call('admin', 'weaken_svg_support_settings', $args + ['confirmation_code' => $code], 'already used');

    // Step 2 with a fresh code.
    $code = (string) ok_call('admin', 'weaken_svg_support_settings', $args)->data['confirmation_code'];
    $done = ok_call('admin', 'weaken_svg_support_settings', $args + ['confirmation_code' => $code])->data;
    eq(['unsanitized_upload_roles' => true], $done['verified']);
    has($done['warning'], 'stored XSS');
    eq(['administrator'], it61_option()['sanitize_on_upload_roles'], 'stored in the plugin\'s option');
    err_call('admin', 'weaken_svg_support_settings', $args + ['confirmation_code' => $code], 'already used');
    $read = it61_read();
    has(implode(' ', $read['weak_now']), 'NOT sanitised: administrator');
    has(ok_call('admin', 'audit_svg')->data['svg_plugin']['sanitize_on_upload'], 'NOT sanitised for roles: administrator');
    has(implode(' ', ok_call('admin', 'audit_svg')->data['advice']), 'Fix with set_svg_support_settings');

    // Making it safe again needs no confirmation.
    $safe = it61_set(['unsanitized_upload_roles' => []]);
    eq(['unsanitized_upload_roles' => true], $safe['verified']);
    eq(['none'], it61_option()['sanitize_on_upload_roles']);
    // Snapshot 0 is the weak state: a restore never brings the weakness back.
    $plan = ok_call('admin', 'restore_svg_support_settings', ['index' => 0, 'dry_run' => true])->data;
    eq(['unsanitized_upload_roles'], array_keys($plan['not_restored']));
    eq([], (array) $plan['will_change']);
    has($plan['not_restored_note'], 'never weakens');

    // A non-administrator role and front-end sanitising in one confirmed call; then the editor really may upload.
    ok(it61_import('it61-ed-voor.svg', IT61_SVG, 'gele-cirkel-blauw-vlak-redacteur-voor', 'editor')->isError, 'editor refused before');
    $args = ['changes' => ['upload_roles' => ['administrator', 'editor'], 'sanitize_front_end' => false], 'expected_state_hash' => it61_read()['state_hash']];
    $preview = ok_call('admin', 'weaken_svg_support_settings', $args)->data;
    has($preview['preview']['summary'], 'editor');
    has($preview['preview']['summary'], 'no longer be sanitised in the browser');
    $done = ok_call('admin', 'weaken_svg_support_settings', $args + ['confirmation_code' => $preview['confirmation_code']])->data;
    eq(['upload_roles' => true, 'sanitize_front_end' => true], $done['verified']);
    $option = it61_option();
    eq(['administrator', 'editor'], $option['restrict']);
    eq(false, $option['sanitize_svg_front_end']);
    $ed = it61_import('it61-ed-na.svg', IT61_SVG, 'gele-cirkel-blauw-vlak-redacteur-na', 'editor');
    ok(!$ed->isError, 'the editor may upload SVG after the confirmed change: ' . $ed->text);
    wp_delete_attachment((int) $ed->data['attachment_id'], true);

    // Back to the safe state.
    $safe = it61_set(['upload_roles' => ['administrator'], 'sanitize_front_end' => true]);
    ok(!in_array(false, $safe['verified'], true), 'safe again');
    eq([], it61_read()['weak_now']);
    ok(it61_import('it61-ed-terug.svg', IT61_SVG, 'gele-cirkel-blauw-vlak-redacteur-terug', 'editor')->isError, 'editor refused again');
});

it_svg('svgsupport.debuglog_clean', function () {
    $log = WP_CONTENT_DIR . '/debug.log';
    $lines = is_file($log) ? array_values(array_filter(explode("\n", (string) file_get_contents($log)))) : [];
    $ours = array_values(array_filter($lines, function ($line) {
        return stripos($line, 'divi5-mcp') !== false || stripos($line, 'Divi5Mcp') !== false;
    }));
    eq([], $ours, 'debug.log lines that mention divi5-mcp');
    if ($lines) {
        echo '         (info) ' . count($lines) . " debug.log line(s) from other code, for example:\n           " . substr($lines[0], 0, 220) . "\n";
    }
});
