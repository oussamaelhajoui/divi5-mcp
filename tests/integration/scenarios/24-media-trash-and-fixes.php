<?php
// trash_media, the trash constants (mu-plugins/fake-trash.php), and the smaller review fixes that can be seen over
// HTTP: the className warning and the parse error message. Uses it_make_image() from 09-v060.php and the tb_* helpers
// from 21-theme-builder.php (scenarios load in file order).

scenario('media.trash_media', function () {
    $unused = it_make_image('it-tm-ongebruikt', 400, 300, 'Een ongebruikte oranje testfoto');
    $used = it_make_image('it-tm-gebruikt', 400, 300, 'Een gebruikte oranje testfoto');
    $url = (string) wp_get_attachment_url($used);
    $page = make_post(['title' => 'Pagina met foto', 'content' => '<!-- wp:divi/image {"image":{"innerContent":{"desktop":{"value":{"src":"' . $url . '"}}}}} /-->', 'status' => 'publish']);

    // No media trash (the WordPress default): only with permanent: true.
    $r = err_call('admin', 'trash_media', ['attachment_id' => $unused], 'cannot be undone');
    has($r->text, 'permanent: true');
    err_call('admin', 'trash_media', ['attachment_id' => $unused, 'permanent' => 'yes'], 'permanent: true');
    eq('inherit', field_of($unused, 'post_status'), 'still there');

    // In use: refused, also with permanent, unless forced.
    $r = err_call('admin', 'trash_media', ['attachment_id' => $used, 'permanent' => true], 'still used');
    has($r->text, 'Pagina met foto');
    has($r->text, 'force: true');
    eq('inherit', field_of($used, 'post_status'), 'used item still there');

    // Capabilities.
    err_call('contributor', 'trash_media', ['attachment_id' => $unused, 'permanent' => true], 'upload_files');
    err_call('author', 'trash_media', ['attachment_id' => $unused, 'permanent' => true], 'may not delete');
    in_list('trash_media', tool_names('author'));
    not_in_list('trash_media', tool_names('contributor'));
    err_call('admin', 'trash_media', ['attachment_id' => $page, 'permanent' => true], 'No media item');
    eq('publish', field_of($page, 'post_status'), 'a page is never removed by trash_media');

    // Permanent delete of the unused item.
    $file = (string) get_attached_file($unused);
    ok(is_file($file), 'file exists before');
    $out = ok_call('admin', 'trash_media', ['attachment_id' => $unused, 'permanent' => true])->data;
    eq('deleted_permanently', $out['action']);
    eq([], $out['was_used_in']);
    has($out['message'], 'cannot be undone');
    clean_post_cache($unused);
    clearstatcache();
    eq(null, get_post($unused), 'post gone');
    ok(!is_file($file), 'file gone');

    // Forced removal of the used item reports where it was used.
    $out = ok_call('admin', 'trash_media', ['attachment_id' => $used, 'permanent' => true, 'force' => true])->data;
    eq(true, $out['forced']);
    has(implode(' ', $out['was_used_in']), 'post ' . $page);

    // The site icon counts as a use.
    $icon = it_make_image('it-tm-icoon', 512, 512, 'Een vierkant oranje icoon voor de site');
    update_option('site_icon', $icon);
    try {
        err_call('admin', 'trash_media', ['attachment_id' => $icon, 'permanent' => true], 'site icon');
    } finally {
        delete_option('site_icon');
    }

    // The MEDIA_TRASH branch is not covered: WordPress defines MEDIA_TRASH before must-use plugins load, so this
    // stack cannot switch it per request.
});

scenario('tb.trash_off_refuses_trashing', function () {
    tb_reset();
    tb_site();
    $tid = (int) tb_page_template(builder_page(), 'HEADER-NOTRASH')['template_id'];
    $h = tb_hash();
    update_option('it_empty_trash_days', '0');
    try {
        err_call('admin', 'delete_template', ['template_id' => $tid, 'expected_state_hash' => $h, 'dry_run' => true], 'EMPTY_TRASH_DAYS');
        // version 0 is the state before the page template: restoring it would trash the template
        err_call('admin', 'restore_theme_builder_version', ['index' => 0, 'expected_state_hash' => $h, 'dry_run' => true], 'trash');
    } finally {
        delete_option('it_empty_trash_days');
    }
    eq('publish', field_of($tid, 'post_status'), 'template untouched');
    eq($h, tb_hash(), 'nothing changed');
    tb_reset();
});

scenario('validator.class_name_warns', function () {
    $layout = [['module' => 'divi/section', 'children' => [['module' => 'divi/row', 'children' => [['module' => 'divi/column', 'children' => [
        ['module' => 'divi/text', 'attrs' => ['className' => 'blob', 'content' => ['innerContent' => ['desktop' => ['value' => '<p>Tekst</p>']]]]],
    ]]]]]]];
    $dry = ok_call('admin', 'validate_layout', ['layout' => $layout])->data;
    $w = implode("\n", $dry['warnings']);
    has($w, 'className');
    has($w, 'module.decoration.attributes');
});

scenario('protocol.parse_error_says_cut_off', function () {
    // With Content-Type application/json WordPress itself answers rest_invalid_json before this plugin runs;
    // a client that sends another content type gets the plugin's parse error.
    $r = it_http('POST', IT_MCP, '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"create_page","arguments":{"layout":[{"module":"divi/sec', array_merge(['Content-Type: text/plain'], it_auth('admin')));
    eq(400, $r->status, 'invalid JSON');
    has($r->raw, 'probably cut off');
    has($r->raw, 'one section per call');
});
