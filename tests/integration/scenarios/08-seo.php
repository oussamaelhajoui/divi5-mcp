<?php
// SEO tools: without All in One SEO (phase "main") and with the real plugin (phase "aioseo", installed by in-container.sh).

const IT_CHECK_STATUSES = ['pass', 'warn', 'fail', 'skipped'];
const IT_CHECK_GROUPS = ['basics', 'keywords', 'readability'];
const IT_SET_SEO_KEYS = ['saved', 'verified', 'stored_fields', 'unchanged_fields', 'not_stored_fields', 'restored_fields', 'unrestored_fields', 'other_columns_changed', 'created_record', 'warnings', 'notes', 'fields', 'summary'];

function it_check_map(array $audit): array
{
    $map = [];
    foreach ($audit['checks'] as $check) {
        $map[$check['id']] = $check;
    }
    return $map;
}

function it_assert_audit_shape(array $audit): void
{
    ok(is_int($audit['mcp_seo_score']) && $audit['mcp_seo_score'] >= 0 && $audit['mcp_seo_score'] <= 100, 'mcp_seo_score is 0-100, got ' . json_encode($audit['mcp_seo_score']));
    ok(count($audit['checks']) >= 8, 'checks');
    $seen = [];
    foreach ($audit['checks'] as $check) {
        foreach (['id', 'group', 'status', 'message', 'fix'] as $key) {
            ok(array_key_exists($key, $check), 'check has ' . $key . ': ' . json_encode($check));
        }
        ok(!isset($seen[$check['id']]), 'check ids are unique: ' . $check['id']);
        $seen[$check['id']] = true;
        in_list($check['status'], IT_CHECK_STATUSES, $check['id'] . ' status');
        in_list($check['group'], IT_CHECK_GROUPS, $check['id'] . ' group');
        ok(is_string($check['message']) && $check['message'] !== '', $check['id'] . ' message');
        ok(is_string($check['fix']), $check['id'] . ' fix');
        if (in_array($check['status'], ['warn', 'fail'], true)) {
            ok($check['fix'] !== '', $check['id'] . ': a warn or fail names how to fix it');
        }
    }
    ok(isset($audit['summary']) && isset($audit['counts']), 'summary and counts');
}

function it_assert_set_seo_shape(array $d): void
{
    foreach (IT_SET_SEO_KEYS as $key) {
        ok(array_key_exists($key, $d), "set_seo result has $key: " . json_encode(array_keys($d)));
    }
    foreach (['stored_fields', 'unchanged_fields', 'not_stored_fields', 'restored_fields', 'unrestored_fields', 'warnings', 'notes'] as $list) {
        ok(is_array($d[$list]) && array_keys($d[$list]) === array_keys(array_values($d[$list])), "$list is a list");
    }
    ok(is_bool($d['saved']) && is_bool($d['verified']) && is_bool($d['created_record']), 'saved, verified, created_record are booleans');
    foreach ($d['not_stored_fields'] as $f) {
        foreach (['field', 'sent', 'stored', 'hint'] as $key) {
            ok(array_key_exists($key, $f), "not_stored_fields entry has $key: " . json_encode($f));
        }
        ok(is_string($f['hint']) && $f['hint'] !== '', 'a not-stored field comes with a hint');
    }
    ok(is_string($d['summary']) && $d['summary'] !== '', 'summary');
}

// ------------------------------------------------------------- without All in One SEO

scenario('seo.audit_without_aioseo', function () {
    ok(!is_dir(WP_PLUGIN_DIR . '/all-in-one-seo-pack/') || !in_array('all-in-one-seo-pack/all_in_one_seo_pack.php', (array) get_option('active_plugins'), true), 'All in One SEO is not active in this phase');
    $id = builder_page();
    $a = ok_call('admin', 'audit_seo', ['post_id' => $id])->data;
    it_assert_audit_shape($a);
    $checks = it_check_map($a);
    eq($id, $a['post_id']);
    eq(false, $a['aioseo']['active']);
    // Keyphrase checks cannot run without a keyphrase; title and description are in All in One SEO, which is absent.
    foreach (['keyphrase_in_slug', 'keyphrase_in_intro', 'keyphrase_density', 'keyphrase_in_image_alt', 'keyphrase_in_subheading'] as $skipped) {
        if (isset($checks[$skipped])) {
            eq('skipped', $checks[$skipped]['status'], "$skipped without a keyphrase");
        }
    }
    foreach (['seo_title_present', 'meta_description_present'] as $needsPlugin) {
        ok(!isset($checks[$needsPlugin]) || $checks[$needsPlugin]['status'] === 'skipped', "$needsPlugin is skipped without All in One SEO, was " . ($checks[$needsPlugin]['status'] ?? 'absent'));
    }
    ok(count(array_filter($a['checks'], function ($c) { return $c['status'] === 'skipped'; })) >= 3, 'several checks are skipped');
    eq('pass', $checks['single_h1']['status'], 'the real page has exactly one H1');
    ok(isset($checks['word_count']), 'word_count check');
    has($a['score_note'], 'TruSEO');

    // The audit reads the page, not just the fields: a page without any H1 fails that check.
    $noH1 = make_post(['content' => divi_content(['<h2>Alleen een tussenkop</h2><p>Tekst.</p>']), 'meta' => builder_meta(), 'status' => 'publish']);
    $bad = it_check_map(ok_call('admin', 'audit_seo', ['post_id' => $noH1])->data);
    eq('fail', $bad['single_h1']['status']);
    has($bad['single_h1']['fix'], 'update_module');

    // Rights: the audit is per page like every page tool.
    err_call('author', 'audit_seo', ['post_id' => $id], 'may not edit');
    err_call('admin', 'audit_seo', ['post_id' => 99999999], 'No post with ID');
    err_call('admin', 'audit_seo', [], 'post_id');
});

scenario('seo.get_and_set_without_aioseo', function () {
    $id = builder_page();
    $e = err_call('admin', 'get_seo', ['post_id' => $id], 'not active');
    has($e->text, 'All in One SEO');
    $e = err_call('admin', 'set_seo', ['post_id' => $id, 'title' => 'Een titel van genoeg lengte voor de test'], 'not active');
    has($e->text, 'All in One SEO');
});

// ----------------------------------------------------------------- with All in One SEO

function it_aioseo_row(int $id): array
{
    $db = it_wpdb();
    $row = $db->get_row($db->prepare('SELECT * FROM ' . $db->prefix . 'aioseo_posts WHERE post_id = %d', $id), ARRAY_A);
    return is_array($row) ? $row : [];
}

function it_seo_page(array $o = []): int
{
    return builder_page($o + ['name' => 'tegelwerken-' . dechex(mt_rand(65536, 1048575))]);
}

const IT_SEO_TITLE = 'Tegelwerken in Eindhoven | Vakkundig tegelzetter';
const IT_SEO_DESC = 'Op zoek naar vakkundige tegelwerken in Eindhoven en omgeving? Wij leggen uw badkamer, keuken en vloer snel en netjes. Vraag een offerte aan.';

function it_seo_all_fields(): array
{
    return [
        'title' => IT_SEO_TITLE,
        'description' => IT_SEO_DESC,
        'focus_keyphrase' => 'tegelwerken',
        'additional_keyphrases' => ['tegelzetter Eindhoven', 'badkamer tegels'],
        'canonical_url' => 'https://example.test/tegelwerken/',
        'og_title' => 'Tegelwerken in Eindhoven',
        'og_description' => 'Vakkundige tegelwerken voor badkamer, keuken en vloer.',
        'og_image_url' => 'https://example.test/wp-content/uploads/og-tegelwerken.jpg',
    ];
}

scenario('aioseo.plugin_is_active_and_get_seo_shape', function () {
    ok(defined('AIOSEO_VERSION') || function_exists('aioseo') || is_dir(WP_PLUGIN_DIR . '/all-in-one-seo-pack'), 'All in One SEO is installed');
    $id = it_seo_page();
    $d = ok_call('admin', 'get_seo', ['post_id' => $id])->data;
    foreach (['post_id', 'aioseo_version', 'title', 'description', 'effective_title', 'effective_description', 'focus_keyphrase', 'additional_keyphrases', 'canonical_url', 'og_title', 'og_description', 'og_image_url', 'twitter_title', 'twitter_description', 'noindex', 'nofollow', 'robots_use_site_default', 'aioseo_truseo_score'] as $key) {
        ok(array_key_exists($key, $d), "get_seo has $key");
    }
    eq($id, $d['post_id']);
    ok(is_string($d['aioseo_version']) && preg_match('/^\d+\.\d+/', $d['aioseo_version']) === 1, 'aioseo_version, got ' . json_encode($d['aioseo_version']));
    eq(wp_cli('plugin get all-in-one-seo-pack --field=version'), $d['aioseo_version'], 'the version wp-cli reports');
    eq('', $d['title']);
    eq('', $d['focus_keyphrase']);
    eq([], $d['additional_keyphrases']);
    ok($d['effective_title'] === null || is_string($d['effective_title']), 'effective_title');
    err_call('author', 'get_seo', ['post_id' => $id], 'may not edit');
    $a = ok_call('admin', 'audit_seo', ['post_id' => $id])->data;
    eq(true, $a['aioseo']['active']);
    eq($d['aioseo_version'], $a['aioseo']['version']);
});

scenario('aioseo.set_seo_stores_and_verifies', function () {
    $id = it_seo_page();
    $fields = it_seo_all_fields();
    $out = ok_call('admin', 'set_seo', ['post_id' => $id] + $fields);
    $d = $out->data;
    it_assert_set_seo_shape($d);
    eq(true, $d['saved'], 'saved: ' . $out->text);
    eq(true, $d['verified'], 'verified: ' . $out->text);
    eq([], $d['not_stored_fields'], 'nothing refused');
    eq([], $d['unrestored_fields']);
    foreach (array_keys($fields) as $field) {
        in_list($field, $d['stored_fields'], 'stored_fields');
    }
    foreach ($fields as $field => $value) {
        eq($value, $d['fields'][$field], "fields.$field read back");
    }

    $got = ok_call('admin', 'get_seo', ['post_id' => $id])->data;
    foreach ($fields as $field => $value) {
        eq($value, $got[$field], "get_seo.$field");
    }
    eq($d['fields']['title'], $got['title']);

    // The database row of All in One SEO has them (checked with wp-cli SQL).
    $table = it_wpdb()->prefix . 'aioseo_posts';
    $sql = wp_cli('db query "SELECT title, description, canonical_url, og_title, og_image_custom_url, keyphrases FROM ' . $table . ' WHERE post_id = ' . $id . '"');
    has($sql, IT_SEO_TITLE, 'wp-cli SQL: title in the row');
    has($sql, 'https://example.test/tegelwerken/', 'wp-cli SQL: canonical');
    $row = it_aioseo_row($id);
    eq(IT_SEO_TITLE, $row['title']);
    eq(IT_SEO_DESC, $row['description']);
    eq('https://example.test/tegelwerken/', $row['canonical_url']);
    eq('Tegelwerken in Eindhoven', $row['og_title']);
    eq('https://example.test/wp-content/uploads/og-tegelwerken.jpg', $row['og_image_custom_url']);
    $kp = json_decode((string) $row['keyphrases'], true);
    eq('tegelwerken', $kp['focus']['keyphrase'], 'focus keyphrase in the keyphrases column');
    eq(['tegelzetter Eindhoven', 'badkamer tegels'], array_column($kp['additional'], 'keyphrase'));

    // Validation.
    err_call('admin', 'set_seo', ['post_id' => $id], 'Nothing to change');
    err_call('admin', 'set_seo', ['post_id' => $id, 'canonical_url' => 'geen url'], 'canonical');
    err_call('admin', 'set_seo', ['post_id' => $id, 'title' => str_repeat('t', 300)], 'title');
    err_call('admin', 'set_seo', ['post_id' => $id, 'noindex' => 'misschien'], 'true or false');
    err_call('admin', 'set_seo', ['post_id' => $id, 'additional_keyphrases' => array_fill(0, 11, 'x')]);
    eq(IT_SEO_TITLE, it_aioseo_row($id)['title'], 'refused calls changed nothing');
    err_call('author', 'set_seo', ['post_id' => $id, 'title' => 'Door de auteur gewijzigd'], 'may not edit');
    eq(IT_SEO_TITLE, it_aioseo_row($id)['title'], 'the author changed nothing');
});

scenario('aioseo.partial_update_leaves_other_fields', function () {
    $id = it_seo_page();
    ok_call('admin', 'set_seo', ['post_id' => $id] + it_seo_all_fields());
    $before = it_aioseo_row($id);

    $new = 'Nieuwe omschrijving van de tegelwerken in Eindhoven en omgeving, met een duidelijke oproep om contact op te nemen voor een offerte.';
    $out = ok_call('admin', 'set_seo', ['post_id' => $id, 'description' => $new]);
    it_assert_set_seo_shape($out->data);
    eq(true, $out->data['saved']);
    eq(true, $out->data['verified']);
    eq(['description'], $out->data['stored_fields']);
    eq([], $out->data['restored_fields'], 'nothing else was changed by All in One SEO');

    $after = it_aioseo_row($id);
    eq($new, $after['description']);
    foreach (['title', 'canonical_url', 'og_title', 'og_description', 'og_image_custom_url', 'keyphrases', 'focus_keyword', 'robots_default', 'robots_noindex', 'robots_nofollow'] as $column) {
        if (array_key_exists($column, $before)) {
            eq($before[$column], $after[$column], "column $column untouched by a description-only change");
        }
    }
    $get = ok_call('admin', 'get_seo', ['post_id' => $id])->data;
    eq(IT_SEO_TITLE, $get['title']);
    eq('tegelwerken', $get['focus_keyphrase']);
    eq(['tegelzetter Eindhoven', 'badkamer tegels'], $get['additional_keyphrases']);
    eq('https://example.test/tegelwerken/', $get['canonical_url']);

    // The same values again: unchanged, not stored again.
    $again = ok_call('admin', 'set_seo', ['post_id' => $id, 'description' => $new])->data;
    eq(true, $again['saved']);
    eq(true, $again['verified']);
    in_list('description', $again['unchanged_fields']);
    eq([], $again['stored_fields']);
    $all = ok_call('admin', 'set_seo', ['post_id' => $id] + ['title' => IT_SEO_TITLE, 'focus_keyphrase' => 'tegelwerken'])->data;
    eq([], $all['stored_fields']);
    eq(['title', 'focus_keyphrase'], $all['unchanged_fields']);

    // Clearing one field with an empty string leaves the others.
    $clear = ok_call('admin', 'set_seo', ['post_id' => $id, 'og_title' => ''])->data;
    ok(in_array(it_aioseo_row($id)['og_title'], ['', null], true), 'og_title column is empty after clearing');
    eq(IT_SEO_TITLE, it_aioseo_row($id)['title']);
    in_list('og_title', $clear['stored_fields']);

    // A new keyphrase list replaces the list but keeps the focus keyphrase.
    ok_call('admin', 'set_seo', ['post_id' => $id, 'additional_keyphrases' => ['badkamer renoveren']]);
    $get = ok_call('admin', 'get_seo', ['post_id' => $id])->data;
    eq(['badkamer renoveren'], $get['additional_keyphrases']);
    eq('tegelwerken', $get['focus_keyphrase']);
});

scenario('aioseo.title_equal_to_default_format', function () {
    $id = it_seo_page();
    // All in One SEO's default title format. Whatever the plugin makes of it, the answer is a structured outcome.
    $default = '#post_title #separator_sa #site_title';
    $out = call('admin', 'set_seo', ['post_id' => $id, 'title' => $default]);
    ok(!$out->isError, 'a value the plugin treats specially is reported, not thrown: ' . $out->text);
    $d = $out->data;
    it_assert_set_seo_shape($d);
    $reported = array_merge($d['stored_fields'], $d['unchanged_fields'], array_column($d['not_stored_fields'], 'field'));
    in_list('title', $reported, 'the title is accounted for exactly once');
    eq(1, count(array_keys($reported, 'title', true)), 'once');
    $row = it_aioseo_row($id);
    if (in_array('title', $d['not_stored_fields'] ? array_column($d['not_stored_fields'], 'field') : [], true)) {
        eq(false, $d['verified'] && $d['saved'] && $row['title'] === $default, 'not stored is not reported as stored');
    } else {
        eq($default, $row['title'], 'reported as stored, so it is in the database');
    }
    echo '         (info) default-format title: saved=' . json_encode($d['saved']) . ' verified=' . json_encode($d['verified']) . ' stored=' . json_encode($d['stored_fields']) . ' not_stored=' . json_encode($d['not_stored_fields']) . "\n";
    // Together with a field that does stick, the call as a whole still succeeds.
    $mixed = ok_call('admin', 'set_seo', ['post_id' => $id, 'title' => $default, 'focus_keyphrase' => 'tegelwerken'])->data;
    it_assert_set_seo_shape($mixed);
    in_list('focus_keyphrase', array_merge($mixed['stored_fields'], $mixed['unchanged_fields']));
});

scenario('aioseo.noindex_switches_off_site_default', function () {
    $id = it_seo_page();
    $before = ok_call('admin', 'get_seo', ['post_id' => $id])->data;
    eq(true, $before['robots_use_site_default']);
    eq(false, $before['noindex']);
    $out = ok_call('admin', 'set_seo', ['post_id' => $id, 'noindex' => true]);
    $d = $out->data;
    it_assert_set_seo_shape($d);
    eq(true, $d['saved'], $out->text);
    eq(true, $d['verified'], $out->text);
    in_list('noindex', $d['stored_fields']);
    eq(true, $d['fields']['noindex']);
    eq(false, $d['fields']['robots_use_site_default'], 'the page no longer follows the site default');
    has(implode(' ', array_merge($d['notes'], $d['warnings'])), 'default', 'the answer mentions the site default robots setting');
    $row = it_aioseo_row($id);
    eq('1', (string) $row['robots_noindex'], 'robots_noindex column');
    eq('0', (string) $row['robots_default'], 'robots_default column');
    $html = it_http('GET', it_path(get_permalink($id)), null, [])->raw;
    ok(preg_match('/<meta[^>]+name=["\']robots["\'][^>]*noindex/i', $html) === 1, 'the front end carries a robots noindex');

    $back = ok_call('admin', 'set_seo', ['post_id' => $id, 'noindex' => false, 'nofollow' => true])->data;
    eq(false, $back['fields']['noindex']);
    eq(true, $back['fields']['nofollow']);
});

scenario('aioseo.frontend_shows_title_and_description', function () {
    $id = it_seo_page();
    $out = ok_call('admin', 'set_seo', ['post_id' => $id, 'title' => IT_SEO_TITLE, 'description' => IT_SEO_DESC, 'focus_keyphrase' => 'tegelwerken'])->data;
    eq(true, $out['verified']);
    $url = get_permalink($id);
    $r = it_http('GET', it_path($url), null, []);
    eq(200, $r->status, 'the published page');
    has($r->raw, '<title>' . IT_SEO_TITLE . '</title>', 'the SEO title is the document title');
    ok(preg_match('/<meta\s+name=["\']description["\']\s+content=["\']' . preg_quote(IT_SEO_DESC, '/') . '["\']/i', $r->raw) === 1, 'the meta description is output as stored');
    $og = ok_call('admin', 'set_seo', ['post_id' => $id, 'og_title' => 'Sociale titel tegelwerken'])->data;
    $r = it_http('GET', it_path($url), null, []);
    has($r->raw, 'Sociale titel tegelwerken', 'the Open Graph title is output');
});

scenario('aioseo.audit_evaluates_keyphrase_and_score_improves', function () {
    $id = it_seo_page();
    $beforeRow = it_aioseo_row($id);
    $before = ok_call('admin', 'audit_seo', ['post_id' => $id])->data;
    it_assert_audit_shape($before);
    $b = it_check_map($before);
    eq('fail', $b['keyphrase_set']['status'], 'no keyphrase yet');
    eq('skipped', $b['keyphrase_in_intro']['status'], 'keyphrase checks are skipped before a keyphrase exists');
    eq('fail', $b['seo_title_present']['status']);
    eq('fail', $b['meta_description_present']['status']);

    ok_call('admin', 'set_seo', ['post_id' => $id, 'title' => IT_SEO_TITLE, 'description' => IT_SEO_DESC, 'focus_keyphrase' => 'tegelwerken']);
    $after = ok_call('admin', 'audit_seo', ['post_id' => $id])->data;
    it_assert_audit_shape($after);
    $a = it_check_map($after);
    eq('pass', $a['keyphrase_set']['status']);
    eq('pass', $a['seo_title_present']['status']);
    eq('pass', $a['meta_description_present']['status']);
    foreach (['keyphrase_in_slug', 'keyphrase_in_intro', 'keyphrase_density'] as $check) {
        ok($a[$check]['status'] !== 'skipped', "$check is evaluated once there is a keyphrase, was " . $a[$check]['status']);
    }
    ok($after['mcp_seo_score'] > $before['mcp_seo_score'], 'mcp_seo_score improves: ' . $before['mcp_seo_score'] . ' -> ' . $after['mcp_seo_score']);
    eq(true, $after['aioseo']['active']);

    // Informational: does All in One SEO's own score move after a save without the editor?
    $afterRow = it_aioseo_row($id);
    echo '         (info) AIOSEO seo_score column before=' . json_encode($beforeRow['seo_score'] ?? null) . ' after=' . json_encode($afterRow['seo_score'] ?? null)
        . '; get_seo aioseo_truseo_score=' . json_encode(ok_call('admin', 'get_seo', ['post_id' => $id])->data['aioseo_truseo_score']) . "\n";
});
