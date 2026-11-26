<?php
// Theme Builder tools (list_templates, get_template, describe_conditions, save_template, set_template_enabled,
// delete_template, list_theme_builder_versions, restore_theme_builder_version). Fixtures: mu-plugins/fake-theme-builder.php.

/** Removes every Theme Builder post, the version history and the helper toggle, so each scenario starts empty. */
function tb_reset(string $helpers = '0'): void
{
    $db = it_wpdb();
    $ids = $db->get_col("SELECT ID FROM {$db->posts} WHERE post_type IN ('et_theme_builder','et_template','et_header_layout','et_body_layout','et_footer_layout')");
    foreach ($ids as $id) {
        wp_delete_post((int) $id, true);
    }
    delete_option('divi5_mcp_tb_versions');
    delete_option('it_tb_calls');
    update_option('it_tb_fake_helpers', $helpers);
    wp_cache_flush();
}

function tb_list(string $user = 'admin'): array
{
    return ok_call($user, 'list_templates')->data;
}

function tb_hash(): string
{
    return (string) tb_list()['state_hash'];
}

function tb_text_layout(string $text): array
{
    return layout_of(['<p>' . $text . '</p>']);
}

function tb_header_html(int $pageId): string
{
    wp_cache_flush();
    return it_http('GET', '/?it_tb_header=' . $pageId)->raw;
}

function tb_template(array $list, int $id): array
{
    foreach ($list['templates'] as $t) {
        if ((int) $t['id'] === $id) {
            return $t;
        }
    }
    it_fail('template ' . $id . ' not in list_templates');
    return [];
}

/** @return string[] the container's _et_template rows */
function tb_rows(): array
{
    $db = it_wpdb();
    return array_map('strval', (array) $db->get_col("SELECT m.meta_value FROM {$db->postmeta} m JOIN {$db->posts} p ON p.ID = m.post_id WHERE p.post_type = 'et_theme_builder' AND m.meta_key = '_et_template' ORDER BY m.meta_id"));
}

/**
 * A Theme Builder write the way the human-in-the-loop flow does it: dry run, then the real call with the same
 * arguments plus the plan_token. Returns the ItOut of the real call.
 */
function tb_write(string $tool, array $args, string $user = 'admin'): ItOut
{
    $dry = ok_call($user, $tool, $args + ['dry_run' => true])->data;
    if (isset($dry['changed']) && $dry['changed'] === false && !isset($dry['plan_token'])) {
        return ok_call($user, $tool, $args);
    }
    ok(isset($dry['plan_token']) && strlen((string) $dry['plan_token']) === 12, $tool . ': dry run returns a plan_token');
    return ok_call($user, $tool, $args + ['plan_token' => $dry['plan_token']]);
}

/** @return array{default: int, header: int, footer: int} a default template with HEADER-SITE / FOOTER-SITE */
function tb_site(): array
{
    $out = tb_write('save_template', [
        'default' => true,
        'title' => 'Default Website Template',
        'header' => ['mode' => 'custom', 'layout' => tb_text_layout('HEADER-SITE')],
        'footer' => ['mode' => 'custom', 'layout' => tb_text_layout('FOOTER-SITE')],
        'expected_state_hash' => tb_hash(),
    ])->data;
    return ['default' => (int) $out['template_id'], 'header' => (int) $out['layouts']['header']['layout_id'], 'footer' => (int) $out['layouts']['footer']['layout_id']];
}

/** A template for one page with its own header and the default (global) footer. */
function tb_page_template(int $pageId, string $headerText): array
{
    return tb_write('save_template', [
        'title' => 'Page ' . $pageId,
        'use_on' => ['singular:post_type:page:id:' . $pageId],
        'header' => ['mode' => 'custom', 'layout' => tb_text_layout($headerText)],
        'footer' => ['mode' => 'global'],
        'expected_state_hash' => tb_hash(),
    ])->data;
}

scenario('tb.list_empty_site', function () {
    tb_reset();
    $list = tb_list();
    eq(0, $list['template_count'], 'no templates');
    eq(null, $list['container_id'], 'no container yet');
    eq([], $list['templates'], 'templates');
    ok(is_string($list['state_hash']) && strlen($list['state_hash']) === 12, 'state_hash');
    has($list['note'], 'default: true');
    has($list['priority_rule'], 'highest priority');
    $c = ok_call('admin', 'describe_conditions')->data;
    $examples = array_column($c['examples'], 'condition');
    foreach (['singular:post_type:page:all', 'singular:post_type:page:children:id:{parent_id}', 'archive:all', 'homepage', '404', 'search', 'archive:post_type:post'] as $e) {
        in_list($e, $examples, 'describe_conditions example');
    }
    eq(false, $c['divi_reported']['available'], 'no Divi function on the fake site');
});

foreach (['0' => 'wordpress', '1' => 'divi'] as $toggle => $via) {
    scenario('tb.create_default_and_page_template_' . $via, function () use ($toggle, $via) {
        tb_reset($toggle);
        $headersBefore = post_count('et_header_layout');

        // dry run first: nothing written
        $h = tb_hash();
        $dry = ok_call('admin', 'save_template', [
            'default' => true,
            'header' => ['mode' => 'custom', 'layout' => tb_text_layout('HEADER-SITE')],
            'expected_state_hash' => $h,
            'dry_run' => true,
        ])->data;
        eq(true, $dry['dry_run'], 'dry_run');
        eq(false, $dry['saved'], 'not saved');
        eq('create', $dry['planned']['layouts']['header']['action'], 'planned header');
        eq($h, tb_hash(), 'state hash unchanged after dry run');
        eq($headersBefore, post_count('et_header_layout'), 'no layout created by the dry run');
        eq([], tb_rows(), 'no container rows after dry run');

        $site = tb_site();
        $calls = (array) get_option('it_tb_calls', []);
        ok($site['default'] > 0 && $site['header'] > 0 && $site['footer'] > 0, 'ids');
        eq('1', meta_of($site['default'], '_et_default'), 'default flag');
        eq((string) $site['header'], meta_of($site['default'], '_et_header_layout_id'), 'header id stored as string');
        eq('0', meta_of($site['default'], '_et_body_layout_id'), 'body not overridden');
        eq([(string) $site['default']], tb_rows(), 'one container row');
        foreach ([$site['header'], $site['footer']] as $lid) {
            eq('on', meta_of($lid, '_et_pb_use_divi_5'), 'divi 5 flag on layout ' . $lid);
            eq('on', meta_of($lid, '_et_pb_use_builder'), 'builder flag on layout ' . $lid);
            eq('publish', field_of($lid, 'post_status'), 'layout published');
        }
        has(content_of($site['header']), 'HEADER-SITE');
        has(content_of($site['header']), '<!-- wp:divi/placeholder -->', 'wrapped like the live layouts');

        if ($via === 'divi') {
            in_list('store_template', $calls, 'Divi store helper used');
            in_list('insert_layout', $calls, 'Divi insert helper used');
            in_list('remove_static_resources:all:all', $calls, 'static CSS cleared');
            in_list('clear_wp_cache:all', $calls, 'page caches cleared');
        } else {
            eq([], $calls, 'no fake helper exists in this run');
        }

        $page = builder_page();
        $other = builder_page();
        $saved = tb_page_template($page, 'HEADER-PAGE-A');
        $tid = (int) $saved['template_id'];
        eq($via, $saved['writer']['divi_helpers']['store_template'], 'writer');
        eq($via === 'divi', $saved['caches']['all_cleared'], 'caches cleared only where Divi\'s functions exist');
        eq((string) $site['footer'], meta_of($tid, '_et_footer_layout_id'), 'global footer = default footer');
        ok((int) meta_of($tid, '_et_header_layout_id') !== $site['header'], 'own header');
        eq('singular:post_type:page:id:' . $page, meta_of($tid, '_et_use_on'), 'condition row');
        eq([(string) $site['default'], (string) $tid], tb_rows(), 'two container rows');

        has(tb_header_html($page), 'HEADER-PAGE-A', 'page A gets its own header');
        has(tb_header_html($other), 'HEADER-SITE', 'other pages keep the site header');
        lacks(tb_header_html($other), 'HEADER-PAGE-A');

        $list = tb_list();
        $t = tb_template($list, $tid);
        eq('custom', $t['header']['mode'], 'header mode');
        eq('global', $t['footer']['mode'], 'footer mode');
        eq('theme', $t['body']['mode'], 'body mode');
        has($t['header']['editable_with'], 'post_id ' . $t['header']['layout_id']);
        has($t['applies_to'], 'Only the page');
        eq(null, $t['use_on'][0]['problem'], 'condition valid');
        eq('site-wide', tb_template($list, $site['default'])['header']['mode'], 'default header mode');
        eq([$site['default'], $tid], tb_template($list, $site['default'])['footer']['used_by_templates'], 'footer shared');

        $one = ok_call('admin', 'get_template', ['template_id' => $tid])->data;
        ok(count($one['header']['outline']) === 1, 'outline of the header layout');
        eq($list['state_hash'], $one['state_hash'], 'same state hash');

        // the layout is edited with the normal page tools
        $pageData = get_page_data('admin', (int) $t['header']['layout_id']);
        eq('et_header_layout', $pageData['post_type'], 'get_page on the layout');
    });
}

scenario('tb.condition_validation', function () {
    tb_reset();
    tb_site();
    $h = tb_hash();
    $rows = tb_rows();
    err_call('admin', 'save_template', ['use_on' => ['singular:post_type:page:id:x'], 'expected_state_hash' => $h], 'Unknown condition');
    err_call('admin', 'save_template', ['use_on' => ['every page'], 'expected_state_hash' => $h], 'describe_conditions');
    err_call('admin', 'save_template', ['use_on' => ['singular:post_type:page:id:999999'], 'expected_state_hash' => $h], 'no page with ID 999999');
    err_call('admin', 'save_template', ['use_on' => ['archive:taxonomy:nope:all'], 'expected_state_hash' => $h], 'not registered');
    err_call('admin', 'save_template', ['exclude_from' => ['archive:user:id:999999'], 'use_on' => ['404'], 'expected_state_hash' => $h], 'no user with ID');
    err_call('admin', 'save_template', ['title' => 'x', 'expected_state_hash' => $h], 'at least one use_on');
    err_call('admin', 'save_template', ['use_on' => ['404'], 'header' => ['mode' => 'shared'], 'expected_state_hash' => $h], 'not valid');
    err_call('admin', 'save_template', ['default' => true, 'expected_state_hash' => $h], 'already is a default template');
    eq($h, tb_hash(), 'nothing changed');
    eq($rows, tb_rows(), 'rows unchanged');
});

scenario('tb.body_layout_needs_post_content', function () {
    tb_reset();
    tb_site();
    $page = builder_page();
    $h = tb_hash();
    $bodies = post_count('et_body_layout');
    err_call('admin', 'save_template', [
        'use_on' => ['singular:post_type:page:id:' . $page],
        'body' => ['mode' => 'custom', 'layout' => tb_text_layout('BODY')],
        'expected_state_hash' => $h,
    ], 'no Post Content module');
    $withContent = [['module' => 'divi/section', 'children' => [['module' => 'divi/row', 'children' => [['module' => 'divi/column', 'children' => [['module' => 'divi/post-content']]]]]]]];
    $dry = ok_call('admin', 'save_template', [
        'use_on' => ['singular:post_type:page:id:' . $page],
        'body' => ['mode' => 'custom', 'layout' => $withContent],
        'expected_state_hash' => $h,
        'dry_run' => true,
    ])->data;
    eq('create', $dry['planned']['layouts']['body']['action'], 'body with post content is accepted');
    err_call('admin', 'save_template', [
        'use_on' => ['singular:post_type:page:id:' . $page],
        'header' => ['mode' => 'custom', 'layout' => $withContent],
        'expected_state_hash' => $h,
    ], 'only renders it in body layouts');
    eq($bodies, post_count('et_body_layout'), 'no body layout created');
    eq($h, tb_hash(), 'nothing changed');
});

scenario('tb.stale_or_missing_hash_refused', function () {
    tb_reset();
    $site = tb_site();
    $page = builder_page();
    $old = tb_hash();
    tb_page_template($page, 'HEADER-X');
    $before = tb_hash();
    err_call('admin', 'save_template', ['template_id' => $site['default'], 'title' => 'x', 'expected_state_hash' => $old], 'changed since you read it');
    err_call('admin', 'save_template', ['template_id' => $site['default'], 'title' => 'x'], 'expected_state_hash is required');
    err_call('admin', 'set_template_enabled', ['template_id' => $site['default'], 'enabled' => true, 'expected_state_hash' => $old], 'call list_templates again');
    err_call('admin', 'delete_template', ['template_id' => $site['default'], 'expected_state_hash' => $old], 'changed since you read it');
    eq($before, tb_hash(), 'nothing changed');
});

scenario('tb.conflict_warning', function () {
    tb_reset();
    tb_site();
    $page = builder_page();
    $first = (int) tb_page_template($page, 'HEADER-1')['template_id'];
    $dry = ok_call('admin', 'save_template', [
        'title' => 'Second',
        'use_on' => ['singular:post_type:page:id:' . $page],
        'expected_state_hash' => tb_hash(),
        'dry_run' => true,
    ])->data;
    eq(1, count($dry['conflicts']), 'one conflict');
    eq($first, $dry['conflicts'][0]['template_id'], 'names the other template');
    has($dry['conflicts'][0]['message'], '"Second"');
    has($dry['conflicts'][0]['message'], '(ID ' . $first . ')');
    has(implode(' ', $dry['warnings']), 'Conflict');
    // a conflict is not blocked
    $second = tb_write('save_template', [
        'title' => 'Second',
        'use_on' => ['singular:post_type:page:id:' . $page],
        'expected_state_hash' => tb_hash(),
    ])->data;
    ok($second['saved'], 'saved despite the conflict');
    eq(1, count(tb_list()['conflicts']), 'list_templates reports the conflict once');
    $wide = ok_call('admin', 'save_template', ['use_on' => ['singular:post_type:page:all'], 'expected_state_hash' => tb_hash(), 'dry_run' => true])->data;
    eq(0, count($wide['conflicts']), 'all pages vs one page is no conflict');
    ok(count($wide['overlaps']) >= 1, 'but an overlap note');
});

scenario('tb.enable_disable', function () {
    tb_reset();
    $site = tb_site();
    $page = builder_page();
    $tid = (int) tb_page_template($page, 'HEADER-EN')['template_id'];
    $out = tb_write('set_template_enabled', ['template_id' => $tid, 'enabled' => false, 'expected_state_hash' => tb_hash()])->data;
    eq(true, $out['changed'], 'changed');
    eq('0', meta_of($tid, '_et_enabled'), 'disabled');
    has(tb_header_html($page), 'HEADER-SITE', 'disabled template: the site header shows');
    tb_write('set_template_enabled', ['template_id' => $tid, 'enabled' => true, 'expected_state_hash' => tb_hash()]);
    eq('1', meta_of($tid, '_et_enabled'), 'enabled');
    has(tb_header_html($page), 'HEADER-EN', 'enabled again');
    err_call('admin', 'set_template_enabled', ['template_id' => $site['default'], 'enabled' => false, 'expected_state_hash' => tb_hash()], 'cannot be disabled');
    err_call('admin', 'save_template', ['template_id' => $site['default'], 'enabled' => false, 'expected_state_hash' => tb_hash()], 'cannot be disabled');
    eq('1', meta_of($site['default'], '_et_enabled'), 'default still enabled');
});

scenario('tb.delete_keeps_shared_layouts', function () {
    tb_reset();
    $site = tb_site();
    $page = builder_page();
    $saved = tb_page_template($page, 'HEADER-DEL');
    $tid = (int) $saved['template_id'];
    $ownHeader = (int) $saved['layouts']['header']['layout_id'];
    err_call('admin', 'delete_template', ['template_id' => $site['default'], 'expected_state_hash' => tb_hash()], 'cannot be deleted');
    $out = tb_write('delete_template', ['template_id' => $tid, 'expected_state_hash' => tb_hash()])->data;
    eq('trashed', $out['layouts']['header']['action'], 'own header trashed');
    eq('kept', $out['layouts']['footer']['action'], 'shared footer kept');
    eq('trash', field_of($tid, 'post_status'), 'template in the trash');
    eq('trash', field_of($ownHeader, 'post_status'), 'own header in the trash');
    eq('publish', field_of($site['footer'], 'post_status'), 'default footer still published');
    eq('publish', field_of($site['header'], 'post_status'), 'default header still published');
    eq([(string) $site['default']], tb_rows(), 'container row removed');
    has(tb_header_html($page), 'HEADER-SITE', 'page falls back to the site header');
});

scenario('tb.snapshot_and_restore', function () {
    tb_reset();
    $site = tb_site();
    $page = builder_page();
    $saved = tb_page_template($page, 'HEADER-ORIGINAL');
    $tid = (int) $saved['template_id'];
    $header = (int) $saved['layouts']['header']['layout_id'];
    $hashBefore = tb_hash();
    $md5Header = md5_of($header);
    $md5Site = md5_of($site['header']);
    $useOn = meta_of($tid, '_et_use_on');

    // replace the page header and its conditions, and the site header
    $upd = tb_write('save_template', [
        'template_id' => $tid,
        'use_on' => ['singular:post_type:page:id:' . $page, 'singular:post_type:page:children:id:' . $page],
        'exclude_from' => ['404'],
        'header' => ['mode' => 'custom', 'layout' => tb_text_layout('HEADER-CHANGED')],
        'expected_state_hash' => $hashBefore,
    ])->data;
    eq('replaced', $upd['layouts']['header']['action'], 'own header replaced in place');
    eq($header, (int) $upd['layouts']['header']['layout_id'], 'same layout post');
    tb_write('save_template', [
        'template_id' => $site['default'],
        'header' => ['mode' => 'custom', 'layout' => tb_text_layout('SITE-CHANGED')],
        'expected_state_hash' => tb_hash(),
    ]);
    has(tb_header_html($page), 'HEADER-CHANGED');
    $versions = ok_call('admin', 'list_theme_builder_versions')->data['versions'];
    ok(count($versions) >= 2, 'versions recorded');
    eq('save_template', $versions[0]['reason'], 'reason');
    eq($hashBefore, $versions[1]['state_hash'], 'version 1 is the state before the first change');

    $r = tb_write('restore_theme_builder_version', ['index' => 1, 'expected_state_hash' => tb_hash()])->data;
    eq([], $r['unrestored'], 'everything restored');
    eq(true, $r['complete'], 'complete');
    eq($hashBefore, $r['state_hash'], 'state hash is back');
    eq($md5Header, md5_of($header), 'page header content byte-identical');
    eq($md5Site, md5_of($site['header']), 'site header content byte-identical');
    eq($useOn, meta_of($tid, '_et_use_on'), 'use_on back');
    eq(1, count(get_post_meta($tid, '_et_use_on', false)), 'one use_on row');
    eq([], get_post_meta($tid, '_et_exclude_from', false), 'exclude_from removed');
    has(tb_header_html($page), 'HEADER-ORIGINAL');

    // delete, then restore brings the template back
    $h = tb_hash();
    tb_write('delete_template', ['template_id' => $tid, 'expected_state_hash' => $h]);
    $r = tb_write('restore_theme_builder_version', ['index' => 0, 'expected_state_hash' => tb_hash()])->data;
    eq(true, $r['complete'], 'delete undone: ' . json_encode($r['unrestored']));
    eq('publish', field_of($tid, 'post_status'), 'template published again');
    eq('publish', field_of($header, 'post_status'), 'its header published again');
    eq($h, tb_hash(), 'state as before the delete');
    has(tb_header_html($page), 'HEADER-ORIGINAL');

    // undoing a restore: version 0 is the state from before it
    eq('restore_theme_builder_version', ok_call('admin', 'list_theme_builder_versions')->data['versions'][0]['reason'], 'restore is itself undoable');
    err_call('admin', 'restore_theme_builder_version', ['index' => 99, 'expected_state_hash' => tb_hash()], 'Valid indexes');
});

scenario('tb.capabilities', function () {
    tb_reset();
    $site = tb_site();
    $h = tb_hash();
    foreach (['editor', 'author', 'subscriber'] as $user) {
        err_call($user, 'list_templates', [], 'lacks the "edit_theme_options"');
        err_call($user, 'save_template', ['template_id' => $site['default'], 'title' => 'x', 'expected_state_hash' => $h], 'lacks the "manage_options"');
        err_call($user, 'delete_template', ['template_id' => $site['default'], 'expected_state_hash' => $h], 'lacks the');
        err_call($user, 'restore_theme_builder_version', ['index' => 0, 'expected_state_hash' => $h], 'lacks the');
        not_in_list('save_template', tool_names($user), 'save_template hidden for ' . $user);
    }
    eq($h, tb_hash(), 'nothing changed');
    tb_reset();
});

scenario('tb.plan_token_required', function () {
    tb_reset();
    $site = tb_site();
    $page = builder_page();
    $h = tb_hash();
    $rows = tb_rows();
    $args = [
        'title' => 'Token page',
        'use_on' => ['singular:post_type:page:id:' . $page],
        'header' => ['mode' => 'custom', 'layout' => tb_text_layout('HEADER-TOKEN')],
        'expected_state_hash' => $h,
    ];
    // malformed booleans are refused, never read as false/true
    foreach (['maybe', [], 1.5, 1, '1'] as $bad) {
        err_call('admin', 'save_template', $args + ['dry_run' => $bad], 'must be true or false');
    }
    err_call('admin', 'set_template_enabled', ['template_id' => $site['default'], 'enabled' => 'maybe', 'expected_state_hash' => $h], 'must be true or false');
    err_call('admin', 'save_template', $args + ['enabled' => 'yes'], 'must be true or false');

    // no plan_token: refused, nothing written
    err_call('admin', 'save_template', $args, 'dry-run first');
    err_call('admin', 'save_template', $args + ['dry_run' => false], 'dry_run: true');
    eq($h, tb_hash(), 'nothing written without a token');
    eq($rows, tb_rows(), 'rows unchanged');

    $dry = ok_call('admin', 'save_template', $args + ['dry_run' => 'true'])->data;
    eq(true, $dry['dry_run'], '"true" as a string is accepted');
    $token = (string) $dry['plan_token'];
    eq(12, strlen($token), 'token length');
    has($dry['next_step'], 'STOP');
    has($dry['next_step'], 'plan_token');

    // the token belongs to these exact arguments
    $other = $args;
    $other['title'] = 'Another title';
    err_call('admin', 'save_template', $other + ['plan_token' => $token], 'does not match');
    err_call('admin', 'save_template', $args + ['plan_token' => 'abcdefabcdef'], 'does not match');
    eq($h, tb_hash(), 'nothing written with a wrong token');

    $out = ok_call('admin', 'save_template', $args + ['plan_token' => $token, 'dry_run' => false])->data;
    eq(true, $out['saved'], 'saved with the token');
    has(tb_header_html($page), 'HEADER-TOKEN');

    // the token is bound to the state: after the write it no longer matches
    $args['expected_state_hash'] = tb_hash();
    err_call('admin', 'save_template', $args + ['plan_token' => $token], 'does not match');

    // template_id present but not a positive number: refused, no new template
    $h = tb_hash();
    foreach ([0, -3, 'abc', '12x'] as $bad) {
        err_call('admin', 'save_template', ['template_id' => $bad, 'use_on' => ['404'], 'expected_state_hash' => $h, 'dry_run' => true], 'positive ID');
    }
    eq($h, tb_hash(), 'no template created');
});

scenario('tb.dry_runs_of_enable_delete_restore', function () {
    tb_reset();
    $site = tb_site();
    $page = builder_page();
    $saved = tb_page_template($page, 'HEADER-DRY');
    $tid = (int) $saved['template_id'];
    $header = (int) $saved['layouts']['header']['layout_id'];
    $h = tb_hash();

    $en = ok_call('admin', 'set_template_enabled', ['template_id' => $tid, 'enabled' => false, 'expected_state_hash' => $h, 'dry_run' => true])->data;
    eq(true, $en['dry_run'], 'enable dry run');
    has($en['planned']['applies_to'], 'Only the page');
    has($en['planned']['effect'], 'fall back');
    eq('1', meta_of($tid, '_et_enabled'), 'still enabled after the dry run');
    err_call('admin', 'set_template_enabled', ['template_id' => $tid, 'enabled' => false, 'expected_state_hash' => $h], 'plan_token');

    $del = ok_call('admin', 'delete_template', ['template_id' => $tid, 'expected_state_hash' => $h, 'dry_run' => true])->data;
    eq(false, $del['deleted'], 'not deleted');
    eq('trashed', $del['planned']['layouts']['header']['action'], 'own header would be trashed');
    eq('kept', $del['planned']['layouts']['footer']['action'], 'shared footer would be kept');
    has($del['planned']['applies_to'], 'Only the page');
    eq('publish', field_of($tid, 'post_status'), 'template untouched');
    eq('publish', field_of($header, 'post_status'), 'header untouched');
    err_call('admin', 'delete_template', ['template_id' => $tid, 'expected_state_hash' => $h], 'plan_token');

    $res = ok_call('admin', 'restore_theme_builder_version', ['index' => 0, 'expected_state_hash' => $h, 'dry_run' => true])->data;
    eq(false, $res['restored'], 'not restored');
    $actions = array_column($res['planned']['templates'], 'action', 'template_id');
    has((string) ($actions[$tid] ?? ''), 'trash', 'the page template (created after version 0) would be removed');
    err_call('admin', 'restore_theme_builder_version', ['index' => 0, 'expected_state_hash' => $h], 'plan_token');
    eq($h, tb_hash(), 'no dry run changed anything');
    eq([(string) $site['default'], (string) $tid], tb_rows(), 'rows unchanged');
});

scenario('tb.title_echo_noop_and_plans', function () {
    tb_reset();
    $site = tb_site();
    $page = builder_page();
    $saved = tb_page_template($page, 'HEADER-ECHO');
    $tid = (int) $saved['template_id'];
    $header = (int) $saved['layouts']['header']['layout_id'];
    // As if Divi generated the title.
    update_post_meta($tid, '_et_autogenerated_title', '1');
    wp_cache_flush();
    $versions = count(ok_call('admin', 'list_theme_builder_versions')->data['versions']);

    // no-op: nothing given, or only the current title echoed back
    $noop = ok_call('admin', 'save_template', ['template_id' => $tid, 'expected_state_hash' => tb_hash()])->data;
    eq(false, $noop['changed'], 'no-op returns changed: false');
    $echo = ok_call('admin', 'save_template', ['template_id' => $tid, 'title' => 'Page ' . $page, 'header' => ['mode' => 'keep'], 'expected_state_hash' => tb_hash()])->data;
    eq(false, $echo['changed'], 'echoing the title is a no-op');
    eq($versions, count(ok_call('admin', 'list_theme_builder_versions')->data['versions']), 'no snapshot for a no-op');

    // title echo plus a real change keeps the generated-title flag
    tb_write('save_template', ['template_id' => $tid, 'title' => 'Page ' . $page, 'exclude_from' => ['404'], 'expected_state_hash' => tb_hash()]);
    eq('1', meta_of($tid, '_et_autogenerated_title'), 'generated-title flag kept');
    eq('404', meta_of($tid, '_et_exclude_from'), 'the real change was made');

    // a rename notes that Divi may retitle the layouts
    $ren = ok_call('admin', 'save_template', ['template_id' => $tid, 'title' => 'Renamed', 'expected_state_hash' => tb_hash(), 'dry_run' => true])->data;
    has($ren['planned']['title']['note'], 'retitle');

    // a replaced layout shows its current hash and outline and the new outline
    $rep = ok_call('admin', 'save_template', ['template_id' => $tid, 'header' => ['mode' => 'custom', 'layout' => tb_text_layout('HEADER-NEW')], 'expected_state_hash' => tb_hash(), 'dry_run' => true])->data;
    $plan = $rep['planned']['layouts']['header'];
    eq('update', $plan['action'], 'own header replaced');
    eq(content_hash_of($header), $plan['current_content_hash'], 'current content hash');
    ok(count($plan['current_outline']) === 1 && count($plan['new_outline']) === 1, 'both outlines');

    // a layout shared with another template is forked, not overwritten
    $page2 = builder_page();
    $other = (int) tb_page_template($page2, 'HEADER-OTHER')['template_id'];
    update_post_meta($other, '_et_header_layout_id', (string) $header);
    wp_cache_flush();
    $fork = ok_call('admin', 'save_template', ['template_id' => $tid, 'header' => ['mode' => 'custom', 'layout' => tb_text_layout('HEADER-FORK')], 'expected_state_hash' => tb_hash(), 'dry_run' => true])->data;
    eq('create', $fork['planned']['layouts']['header']['action'], 'shared header: a new layout');
    has($fork['planned']['layouts']['header']['note'], 'fork');
    has($fork['planned']['layouts']['header']['note'], (string) $other);

    // SITE-WIDE warnings on the default template
    $sw = ok_call('admin', 'save_template', ['template_id' => $site['default'], 'footer' => ['mode' => 'none'], 'expected_state_hash' => tb_hash(), 'dry_run' => true])->data;
    $w = implode("\n", $sw['warnings']);
    has($w, 'SITE-WIDE:');
    has($w, 'removes the footer from every page');
    $sw = ok_call('admin', 'save_template', ['template_id' => $site['default'], 'header' => ['mode' => 'custom', 'layout' => tb_text_layout('SITE-2')], 'expected_state_hash' => tb_hash(), 'dry_run' => true])->data;
    has(implode("\n", $sw['warnings']), 'SITE-WIDE: the default template\'s header changes');

    // versions show a user id, no login name
    $v = ok_call('admin', 'list_theme_builder_versions')->data;
    eq(30, $v['max'], 'ring buffer of 30');
    ok(is_int($v['versions'][0]['user_id']) && $v['versions'][0]['user_id'] > 0, 'user_id');
    ok(!array_key_exists('user', $v['versions'][0]), 'no login name');
});

scenario('tb.page_tools_respect_theme_builder_layouts', function () {
    tb_reset();
    tb_site();
    $page = builder_page();
    $withContent = [['module' => 'divi/section', 'children' => [['module' => 'divi/row', 'children' => [['module' => 'divi/column', 'children' => [['module' => 'divi/post-content']]]]]]]];
    $saved = tb_write('save_template', [
        'use_on' => ['singular:post_type:page:id:' . $page],
        'header' => ['mode' => 'custom', 'layout' => tb_text_layout('HEADER-PS')],
        'body' => ['mode' => 'custom', 'layout' => $withContent],
        'expected_state_hash' => tb_hash(),
    ])->data;
    $header = (int) $saved['layouts']['header']['layout_id'];
    $body = (int) $saved['layouts']['body']['layout_id'];

    err_call('admin', 'set_page_meta', ['post_id' => $header, 'status' => 'draft'], 'status cannot be changed');
    eq('publish', field_of($header, 'post_status'), 'header still published');
    ok_call('admin', 'set_page_meta', ['post_id' => $header, 'title' => 'Header title']);

    $before = content_of($body);
    err_call('admin', 'replace_page', ['post_id' => $body, 'layout' => tb_text_layout('NO CONTENT'), 'expected_content_hash' => get_page_data('admin', $body)['content_hash']], 'Post Content module');
    eq($before, content_of($body), 'body layout unchanged');
});

scenario('tb.restore_safety', function () {
    tb_reset();
    tb_site();
    $page = builder_page();
    $saved = tb_page_template($page, 'HEADER-GONE');
    $tid = (int) $saved['template_id'];
    $header = (int) $saved['layouts']['header']['layout_id'];
    tb_write('save_template', ['template_id' => $tid, 'exclude_from' => ['404'], 'expected_state_hash' => tb_hash()]);
    // the header layout disappears for good outside this server
    wp_delete_post($header, true);
    wp_cache_flush();
    $r = tb_write('restore_theme_builder_version', ['index' => 0, 'expected_state_hash' => tb_hash()])->data;
    eq(false, $r['complete'], 'not complete');
    has(implode("\n", $r['unrestored']), 'not overridden');
    eq('0', meta_of($tid, '_et_header_layout_id'), 'no ID of a missing layout written');
    eq('1', meta_of($tid, '_et_header_layout_enabled'), 'area enabled (not overridden)');
    eq('', (string) meta_of($tid, '_et_exclude_from'), 'the rest was restored');

    // a stale Divi backup (same rows as before the write) is removed even when the write changes the rows
    $cid = (int) tb_list()['container_id'];
    update_option('et_tb_templates_backup_' . $cid, array_map('intval', tb_rows()));
    wp_cache_flush();
    tb_page_template(builder_page(), 'HEADER-BACKUP');
    wp_cache_flush();
    eq(false, get_option('et_tb_templates_backup_' . $cid, false), 'stale backup removed');
    tb_reset();
});
