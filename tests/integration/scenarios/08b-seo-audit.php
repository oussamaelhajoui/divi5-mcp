<?php
// Fuller SEO audit (0.6.0): guideline checks, headings and stats, page types, and seo_check in write responses.
// Uses the helpers of 08-seo.php (it_check_map, it_assert_audit_shape, it_seo_page).

function it_seo_layout(string $h1, array $extra = []): array
{
    $text = static function (string $html): array {
        return ['module' => 'divi/text', 'attrs' => ['content' => ['innerContent' => ['desktop' => ['value' => $html]]]]];
    };
    $modules = array_merge([$text('<h1>' . $h1 . '</h1><p>Een tegelzetter in Breda voor badkamer en keuken. Klik <a href="/contact/">hier</a> voor meer.</p>')], $extra);
    return [['module' => 'divi/section', 'children' => [['module' => 'divi/row', 'children' => [['module' => 'divi/column', 'children' => $modules]]]]]];
}

scenario('seo.audit_new_checks_stats_and_write_check', function () {
    // audit_seo returns headings, stats and the page type used.
    $id = builder_page();
    $a = ok_call('admin', 'audit_seo', ['post_id' => $id])->data;
    it_assert_audit_shape($a);
    $checks = it_check_map($a);
    foreach (['heading_count', 'subheading_distribution', 'heading_length', 'image_count', 'has_image', 'image_alt_variety', 'anchor_text', 'additional_keyphrases_set', 'additional_keyphrases_used', 'word_count', 'single_h1', 'heading_order'] as $needed) {
        ok(isset($checks[$needed]), "check $needed is reported");
    }
    eq($checks['image_count']['status'], $checks['has_image']['status'], 'has_image is an alias of image_count');
    ok(is_array($a['headings']), 'headings list');
    foreach ($a['headings'] as $h) {
        ok(isset($h['level'], $h['text']) && array_key_exists('path', $h), 'heading entry has level, text and path');
    }
    foreach (['words', 'h1', 'h2', 'h3', 'images', 'images_without_alt', 'internal_links', 'external_links', 'keyphrase_count', 'keyphrase_density'] as $key) {
        ok(array_key_exists($key, $a['stats']), "stats.$key");
    }
    eq('page', $a['page_type_used']);
    foreach (['landing', 'service', 'blog', 'cornerstone', 'contact'] as $type) {
        eq($type, ok_call('admin', 'audit_seo', ['post_id' => $id, 'page_type' => $type])->data['page_type_used']);
    }
    $words = ok_call('admin', 'audit_seo', ['post_id' => $id, 'page_type' => 'cornerstone'])->data;
    has(it_check_map($words)['word_count']['message'], 'cornerstone');
    err_call('admin', 'audit_seo', ['post_id' => $id, 'page_type' => 'portfolio'], 'Valid types');
    // Inferred types.
    $contact = make_post(['title' => 'Contact', 'name' => 'contact', 'content' => divi_content(), 'meta' => builder_meta()]);
    eq('contact', ok_call('admin', 'audit_seo', ['post_id' => $contact])->data['page_type_used']);
    $blog = make_post(['type' => 'post', 'title' => 'Nieuws', 'content' => divi_content(), 'meta' => builder_meta()]);
    eq('blog', ok_call('admin', 'audit_seo', ['post_id' => $blog])->data['page_type_used']);

    // A thin page with a weak anchor: one H1, no image.
    $created = ok_call('admin', 'create_page', ['title' => 'Tegelzetter test', 'layout' => it_seo_layout('Tegelzetter in Breda voor badkamer en keuken')]);
    $audit = ok_call('admin', 'audit_seo', ['post_id' => $created->data['post_id']])->data;
    $c = it_check_map($audit);
    eq('warn', $c['anchor_text']['status']);
    has($c['anchor_text']['message'], '"hier"');
    eq('fail', $c['image_count']['status']);
    eq('fail', $c['word_count']['status']);
    eq(1, $audit['stats']['h1']);
    eq(1, count($audit['headings']));
    eq(1, $audit['stats']['internal_links']);
    eq(0, $audit['stats']['images']);

    // Every write response carries a compact seo_check, and next_step points at audit_seo while there are fails.
    $check = $created->data['seo_check'];
    ok(is_int($check['fails']) && is_int($check['warns']) && $check['fails'] > 0, 'fails are counted');
    ok(count($check['top']) >= 1 && count($check['top']) <= 3, 'at most three fixes');
    foreach ($check['top'] as $item) {
        ok(isset($item['id']) && isset($item['fix']) && $item['fix'] !== '', 'top item has id and fix');
    }
    has($created->data['next_step'], 'Run audit_seo and fix every fail before reporting.');
    has($created->data['next_step'], 'get_preview_link');
    eq($audit['counts']['fail'], $check['fails'], 'same fail count as audit_seo');

    $page = $created->data['post_id'];
    $h = get_page_data('admin', $page);
    $u = ok_call('admin', 'update_module', ['post_id' => $page, 'path' => '0.0.0.0', 'attrs' => ['content' => ['innerContent' => ['desktop' => ['value' => '<h1>Tegelzetter in Breda voor badkamer en keuken</h1><p>Een tegelzetter in Breda.</p>']]]], 'expected_content_hash' => $h['content_hash']]);
    ok(isset($u->data['seo_check']), 'update_module has seo_check');
    $i = ok_call('admin', 'insert_module', ['post_id' => $page, 'parent_path' => '0.0.0', 'node' => ['module' => 'divi/text', 'attrs' => ['content' => ['innerContent' => ['desktop' => ['value' => '<p>Meer tekst.</p>']]]]], 'expected_content_hash' => $u->data['content_hash']]);
    ok(isset($i->data['seo_check']), 'insert_module has seo_check');
    $m = ok_call('admin', 'move_module', ['post_id' => $page, 'path' => $i->data['path'], 'to_parent_path' => '0.0.0', 'index' => 0, 'expected_content_hash' => $i->data['content_hash']]);
    ok(isset($m->data['seo_check']), 'move_module has seo_check');
    $d = ok_call('admin', 'delete_module', ['post_id' => $page, 'path' => $m->data['path'], 'expected_content_hash' => $m->data['content_hash']]);
    ok(isset($d->data['seo_check']), 'delete_module has seo_check');
    $r = ok_call('admin', 'replace_page', ['post_id' => $page, 'layout' => it_seo_layout('Tegelzetter in Breda voor badkamer en keuken'), 'expected_content_hash' => $d->data['content_hash']]);
    ok(isset($r->data['seo_check']), 'replace_page has seo_check');

    // With the seo group switched off nothing is added.
    $groups = get_option('divi5_mcp_groups', []);
    update_option('divi5_mcp_groups', array_merge(is_array($groups) ? $groups : [], ['seo' => false]));
    try {
        $off = ok_call('admin', 'create_page', ['title' => 'Zonder seo', 'layout' => it_seo_layout('Tegelzetter in Breda voor badkamer en keuken')]);
        ok(!isset($off->data['seo_check']), 'no seo_check when the seo group is off');
        lacks($off->data['next_step'], 'audit_seo');
    } finally {
        update_option('divi5_mcp_groups', is_array($groups) ? $groups : []);
    }
});

scenario('aioseo.additional_keyphrases_and_seo_check', function () {
    $id = it_seo_page();
    $before = it_check_map(ok_call('admin', 'audit_seo', ['post_id' => $id])->data);
    eq('warn', $before['additional_keyphrases_set']['status']);
    $set = ok_call('admin', 'set_seo', ['post_id' => $id, 'focus_keyphrase' => 'tegelwerken', 'additional_keyphrases' => ['badkamer tegelen', 'vloertegels leggen']])->data;
    eq(true, $set['verified'], json_encode($set['not_stored_fields']));
    $after = ok_call('admin', 'audit_seo', ['post_id' => $id])->data;
    $c = it_check_map($after);
    eq('pass', $c['additional_keyphrases_set']['status']);
    in_list($c['additional_keyphrases_used']['status'], ['warn', 'pass']);
    ok(isset($after['stats']['keyphrase_count']), 'keyphrase stats with a keyphrase');
    // The compact check in a write response sees the stored keyphrases too.
    $h = get_page_data('admin', $id);
    $u = ok_call('admin', 'update_module', ['post_id' => $id, 'path' => '0.0.0.0', 'attrs' => ['content' => ['innerContent' => ['desktop' => ['value' => '<p>Tegelwerken door een vakman.</p>']]]], 'expected_content_hash' => $h['content_hash']]);
    ok(isset($u->data['seo_check']['fails']), 'seo_check with All in One SEO active');
});
