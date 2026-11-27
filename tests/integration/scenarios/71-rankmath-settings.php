<?php
// The REAL Rank Math (phase "rankmath"): get_seo_settings / set_seo_settings / restore_seo_settings and the redirects
// of its Redirections module. A setting in every group is changed, checked in Rank Math's own options and on the
// front end, restored and checked again.

function it71(string $name, callable $body): void
{
    scenario($name, $body, ['phase' => 'rankmath']);
}

const IT71_OPTIONS = ['rank-math-options-general', 'rank-math-options-titles', 'rank-math-options-sitemap', 'rank_math_modules', 'divi5_mcp_seo_settings_snapshots'];

function it71_keep(): array
{
    $keep = [];
    wp_cache_delete('alloptions', 'options');
    foreach (IT71_OPTIONS as $name) {
        wp_cache_delete($name, 'options');
        $keep[$name] = get_option($name);
    }
    return $keep;
}

function it71_reset(array $keep): void
{
    foreach ($keep as $name => $value) {
        if ($value === false) {
            delete_option($name);
        } else {
            update_option($name, $value);
        }
    }
    update_option('rewrite_rules', '');
}

/** Rank Math's options as stored now. */
function it71_options(): array
{
    wp_cache_delete('alloptions', 'options');
    $out = [];
    foreach (['general', 'titles', 'sitemap'] as $type) {
        wp_cache_delete('rank-math-options-' . $type, 'options');
        $out[$type] = (array) get_option('rank-math-options-' . $type, []);
    }
    wp_cache_delete('rank_math_modules', 'options');
    $out['modules'] = array_values((array) get_option('rank_math_modules', []));
    return $out;
}

/** Rank Math stores a switch as "on"/"off" or, after its own normalisation, as a boolean. */
function it71_on($value): bool
{
    return $value === true || $value === 'on' || $value === 1 || $value === '1';
}

it71('rankmath.settings_read_shape', function () {
    $r = ok_call('admin', 'get_seo_settings');
    $d = $r->data;
    eq(true, $d['active']);
    eq(true, $d['settings_supported']);
    eq('Rank Math', $d['seo_plugin']['name']);
    $values = it_seo_settings_values($d);
    ok(count($values) >= 120, 'the catalogue covers the settings screens, got ' . count($values));
    foreach (['modules', 'links', 'breadcrumbs', 'webmaster_tools', 'others', 'global_meta', 'local_seo', 'social_meta', 'homepage', 'post_types', 'taxonomies', 'misc_pages', 'sitemap'] as $group) {
        ok(isset($d['groups'][$group]), "group $group");
    }
    eq(true, $values['module_sitemap'], 'the Sitemap module is on by default');
    eq(false, $values['module_redirections'], 'the Redirections module is off by default');
    ok(!isset($d['groups']['redirections']), 'the settings of a module that is off are not listed');
    has(implode(' ', $d['notes']), 'Module redirections is off');
    eq(['index'], $values['robots_global']);
    eq('%title% %sep% %sitename%', $values['pt_page_title']);
    eq(true, $values['pt_page_sitemap']);
    eq(200, $values['items_per_page']);
    eq('-', $values['title_separator']);
    ok(count($d['not_settable']) >= 8, 'not_settable explains what stays in wp-admin');
    has(json_encode($d['not_settable']), 'PRO');
    has(json_encode($d['not_settable']), 'Secrets');
    foreach (['facebook_secret', 'maps_api_key', 'indexnow_api_key', 'htaccess_content', 'usage_tracking', 'module_analytics', 'module_content-ai'] as $key) {
        ok(!array_key_exists($key, $values), "$key is not exposed");
    }
    // Modules Rank Math shows as disabled (their plugin is missing) are not offered.
    ok(!array_key_exists('module_woocommerce', $values), 'no WooCommerce switch without WooCommerce');

    $all = ok_call('admin', 'get_seo_settings', ['group' => 'all'])->data;
    $n = 0;
    foreach ($all['settings'] as $group => $settings) {
        foreach ($settings as $key => $e) {
            $n++;
            ok($e['what'] !== '' && $e['recommended']['reason'] !== '', "$key says what it does and why");
            if (in_array($e['type'], ['enum', 'list'], true)) {
                ok(!empty($e['allowed']), "$key lists its allowed values");
            }
        }
    }
    eq(count($values), $n);
    eq('hides_from_search', $all['settings']['global_meta']['robots_global']['risk']);
    err_call('editor', 'get_seo_settings', [], 'manage_options');
});

it71('rankmath.settings_change_every_group_and_restore', function () {
    $keep = it71_keep();
    $page = builder_page(['name' => 'tegelzetter-' . dechex(mt_rand(65536, 1048575))]);
    try {
        // Switch on the modules whose settings are tested, as a first change of its own.
        $h0 = ok_call('admin', 'get_seo_settings')->data['state_hash'];
        $mods = ok_call('admin', 'set_seo_settings', ['changes' => ['module_redirections' => true, 'module_404-monitor' => true, 'module_image-seo' => true, 'module_llms-txt' => true, 'module_local-seo' => true], 'expected_state_hash' => $h0])->data;
        foreach (['module_redirections', 'module_404-monitor', 'module_image-seo', 'module_llms-txt', 'module_local-seo'] as $key) {
            eq(true, $mods['verified'][$key] ?? null, "$key verified");
        }
        in_list('redirections', it71_options()['modules']);
        ok(it_wpdb()->get_var("SHOW TABLES LIKE '" . it_wpdb()->prefix . "rank_math_redirections'") !== null, 'Rank Math created the redirections table');

        $start = ok_call('admin', 'get_seo_settings')->data;
        $startValues = it_seo_settings_values($start);
        foreach (['redirections', '404_monitor', 'images', 'llms_txt'] as $group) {
            ok(isset($start['groups'][$group]), "group $group is listed now that its module is on");
        }
        eq(200, it_http('GET', '/sitemap_index.xml')->status, 'Rank Math serves its sitemap index before the change');
        $logo = it70_image();

        $changes = [
            'module_link-counter' => false,                                   // modules
            'new_window_external_links' => false,                             // links
            'breadcrumbs' => true,                                            // breadcrumbs
            'breadcrumbs_home_label' => 'Start',
            'add_img_alt' => true,                                            // images
            'google_verify' => 'abcDEF123_-xyz',                              // webmaster_tools
            'rss_after_content' => 'Bron: %POSTLINK% op %BLOGLINK%.',         // others
            'redirections_post_redirect' => true,                             // redirections
            'redirections_header_code' => '302',
            '404_monitor_mode' => 'advanced',                                 // 404_monitor
            '404_monitor_limit' => 250,
            'llms_limit' => 25,                                               // llms_txt
            'title_separator' => '|',                                         // global_meta
            'open_graph_image_id' => $logo,
            'knowledgegraph_type' => 'company',                               // local_seo
            'knowledgegraph_name' => 'Voorbeeld Tegelwerken BV',
            'knowledgegraph_logo_id' => $logo,
            'phone' => '+31 40 123 45 67',
            'social_url_facebook' => 'https://facebook.com/voorbeeld',        // social_meta
            'twitter_author_names' => 'https://x.com/voorbeeld',
            'social_additional_profiles' => ['https://instagram.com/voorbeeld', 'https://linkedin.com/company/voorbeeld'],
            'homepage_title' => 'Tegelwerken Eindhoven %sep% %sitename%',     // homepage
            'pt_page_title' => '%title% %sep% Tegelzetter %sitename%',        // post_types
            'pt_page_default_rich_snippet' => 'off',
            'tax_category_add_meta_box' => false,                             // taxonomies
            'disable_author_archives' => true,                                // misc_pages
            '404_title' => 'Niet gevonden %sep% %sitename%',
            'noindex_password_protected' => true,
            'items_per_page' => 100,                                          // sitemap
            'pt_post_sitemap' => false,
            'authors_sitemap' => false,
        ];
        $groupsTouched = [];
        foreach ($start['values'] as $group => $settings) {
            if (array_intersect_key($changes, $settings) !== []) {
                $groupsTouched[] = $group;
            }
        }
        eq(array_keys($start['groups']), $groupsTouched, 'the test changes a setting in every group');

        $dry = ok_call('admin', 'set_seo_settings', ['changes' => $changes, 'dry_run' => true])->data;
        $will = array_keys($dry['will_change']);
        sort($will);
        $names = array_keys($changes);
        sort($names);
        eq($names, $will);
        eq($start['state_hash'], ok_call('admin', 'get_seo_settings')->data['state_hash'], 'a dry run changes nothing');
        err_call('admin', 'set_seo_settings', ['changes' => $changes], 'expected_state_hash');

        $d = ok_call('admin', 'set_seo_settings', ['changes' => $changes, 'expected_state_hash' => $start['state_hash']])->data;
        foreach (array_keys($changes) as $key) {
            eq(true, $d['verified'][$key] ?? null, "$key verified: " . json_encode($d['not_stored']));
        }
        eq([], (array) $d['not_stored']);
        eq([], (array) $d['failed']);

        // Rank Math's own options hold the values.
        $o = it71_options();
        not_in_list('link-counter', $o['modules']);
        eq(false, it71_on($o['general']['new_window_external_links']));
        eq(true, it71_on($o['general']['breadcrumbs']));
        eq('Start', $o['general']['breadcrumbs_home_label']);
        eq('abcDEF123_-xyz', $o['general']['google_verify']);
        eq('302', (string) $o['general']['redirections_header_code']);
        eq('advanced', $o['general']['404_monitor_mode']);
        eq('|', $o['titles']['title_separator']);
        eq('company', $o['titles']['knowledgegraph_type']);
        eq('Voorbeeld Tegelwerken BV', $o['titles']['knowledgegraph_name']);
        eq(wp_get_attachment_url($logo), $o['titles']['knowledgegraph_logo']);
        eq($logo, (int) $o['titles']['knowledgegraph_logo_id']);
        eq('voorbeeld', $o['titles']['twitter_author_names'], 'Rank Math stores the X account name');
        eq("https://instagram.com/voorbeeld\nhttps://linkedin.com/company/voorbeeld", str_replace("\r\n", "\n", $o['titles']['social_additional_profiles']));
        eq(true, it71_on($o['titles']['disable_author_archives']));
        eq('100', (string) $o['sitemap']['items_per_page']);
        eq(false, it71_on($o['sitemap']['pt_post_sitemap']));

        // And Rank Math acts on them on the front end.
        $front = it_anon((string) get_permalink($page));
        eq('Binnenkort | Tegelzetter Divi5 MCP IT', it_seo_head($front->raw)['title'], 'title template and separator');
        $home = it_http('GET', '/');
        eq('abcDEF123_-xyz', it_seo_head($home->raw)['meta']['google-site-verification'] ?? null, 'the verification code on the home page');
        eq('Tegelwerken Eindhoven | Divi5 MCP IT', it_seo_head($home->raw)['title'], 'the home page title');
        has(str_replace('\\/', '/', $home->raw), 'https://instagram.com/voorbeeld', 'the social profile in the schema (sameAs)');
        has($home->raw, 'Voorbeeld Tegelwerken BV', 'the organization name in the schema');
        eq(wp_get_attachment_url($logo), it_seo_head($home->raw)['meta']['og:image'] ?? null, 'the default social image');
        $index = it_http('GET', '/sitemap_index.xml');
        eq(200, $index->status);
        has($index->raw, 'page-sitemap.xml');
        lacks($index->raw, 'post-sitemap.xml', 'posts were taken out of the sitemap');

        $mid = ok_call('admin', 'get_seo_settings')->data;
        eq($d['state_hash'], $mid['state_hash']);
        eq('voorbeeld', it_seo_settings_values($mid)['twitter_author_names']);
        eq('rankmath', $mid['snapshots'][0]['seo_plugin']);
        eq($o['titles']['knowledgegraph_name'], ok_call('admin', 'get_site_seo')->data['organization_name'], 'get_site_seo sees the same organization');

        // restore
        $r = ok_call('admin', 'restore_seo_settings', ['index' => 0, 'expected_state_hash' => $mid['state_hash']])->data;
        foreach (array_keys($changes) as $key) {
            eq(true, $r['verified'][$key] ?? null, "$key restored: " . json_encode($r['not_stored']));
        }
        $end = ok_call('admin', 'get_seo_settings')->data;
        eq($startValues, it_seo_settings_values($end), 'every setting is back');
        eq($start['state_hash'], $end['state_hash']);
        has(it_http('GET', '/sitemap_index.xml')->raw, 'post-sitemap.xml', 'posts are back in the sitemap');
        ok(it_seo_head(it_anon((string) get_permalink($page))->raw)['title'] !== 'Binnenkort | Tegelzetter Divi5 MCP IT', 'the title template is back');

        // Switching the sitemap module off and on: Rank Math stops and starts serving it, and the audit follows.
        $off = ok_call('admin', 'set_seo_settings', ['changes' => ['module_sitemap' => false], 'expected_state_hash' => $end['state_hash']])->data;
        eq(true, $off['verified']['module_sitemap']);
        $sm = array_column(ok_call('admin', 'audit_site_seo')->data['checks'], null, 'id')['sitemap_enabled'];
        eq('fail', $sm['status']);
        has($sm['fix'], 'module_sitemap');
        $on = ok_call('admin', 'restore_seo_settings', ['index' => 0, 'expected_state_hash' => $off['state_hash']])->data;
        eq(true, $on['verified']['module_sitemap']);
        eq(200, it_http('GET', '/sitemap_index.xml')->status, 'the sitemap is back');
    } finally {
        it71_reset($keep);
    }
});

it71('rankmath.settings_validation_and_refusals', function () {
    $keep = it71_keep();
    try {
        $hash = ok_call('admin', 'get_seo_settings')->data['state_hash'];
        $try = function (array $changes, string $needle) use ($hash) {
            return err_call('admin', 'set_seo_settings', ['changes' => $changes, 'expected_state_hash' => $hash], $needle);
        };
        foreach (['facebook_secret', 'maps_api_key', 'indexnow_api_key', 'htaccess_content', 'robots_txt_content', 'usage_tracking', 'module_analytics', 'module_content-ai', 'module_news-sitemap', 'redirections_fallback'] as $key) {
            $try([$key => 'x'], 'Unknown setting');
        }
        $try(['robots_global' => ['index', 'noindex']], 'both index and noindex');
        $try(['robots_global' => 'noindex'], 'must be a list');
        $try(['twitter_card_type' => 'huge'], 'must be one of');
        $try(['items_per_page' => 0], 'between 1 and 50000');
        $try(['knowledgegraph_logo_id' => 99999999], 'not an image');
        $try(['robots_global' => ['noindex']], 'confirm_hides_from_search');
        $try(['pt_page_robots' => ['noindex', 'nofollow']], 'confirm_hides_from_search');
        eq($hash, ok_call('admin', 'get_seo_settings')->data['state_hash'], 'the refused calls changed nothing');

        // With the confirmation the post type robots are stored, and Rank Math prints noindex on a page.
        $page = builder_page(['name' => 'verborgen-' . dechex(mt_rand(65536, 1048575))]);
        $d = ok_call('admin', 'set_seo_settings', ['changes' => ['pt_page_custom_robots' => true, 'pt_page_robots' => ['noindex']], 'expected_state_hash' => $hash, 'confirm_hides_from_search' => true])->data;
        eq(true, $d['verified']['pt_page_robots']);
        has((string) (it_seo_head(it_anon((string) get_permalink($page))->raw)['meta']['robots'] ?? ''), 'noindex');
        eq(true, ok_call('admin', 'get_seo', ['post_id' => $page])->data['noindex'], 'get_seo shows what Rank Math outputs for a page on the default');
        // set_seo with nofollow keeps such a page hidden: the default is made the page's own, not flipped.
        $s = ok_call('admin', 'set_seo', ['post_id' => $page, 'nofollow' => true])->data;
        eq(true, $s['verified'], json_encode($s));
        eq(true, $s['fields']['noindex']);
        $r = ok_call('admin', 'restore_seo_settings', ['index' => 0, 'expected_state_hash' => $d['state_hash']])->data;
        eq(true, $r['verified']['pt_page_robots']);
    } finally {
        it71_reset($keep);
    }
});

it71('rankmath.redirects', function () {
    $keep = it71_keep();
    $db = it_wpdb();
    try {
        // The module is off: the tools say how to switch it on.
        err_call('admin', 'list_seo_redirects', [], 'module_redirections');
        err_call('admin', 'save_seo_redirect', ['source' => 'oude-pagina', 'destination' => '/nieuw/'], 'module_redirections');
        $hash = ok_call('admin', 'get_seo_settings')->data['state_hash'];
        ok_call('admin', 'set_seo_settings', ['changes' => ['module_redirections' => true], 'expected_state_hash' => $hash]);
        eq(0, ok_call('admin', 'list_seo_redirects')->data['total']);

        $target = builder_page(['name' => 'nieuwe-pagina-' . dechex(mt_rand(65536, 1048575))]);
        $path = it_path((string) get_permalink($target));
        $source = 'oude-pagina-' . dechex(mt_rand(65536, 1048575));
        eq(404, it_http('GET', '/' . $source . '/')->status, 'the old path does not exist');

        $dry = ok_call('admin', 'save_seo_redirect', ['source' => '/' . $source . '/', 'destination' => $path, 'dry_run' => true])->data;
        eq(301, $dry['would_create']['code']);
        eq(0, ok_call('admin', 'list_seo_redirects')->data['total'], 'a dry run saves nothing');

        $d = ok_call('admin', 'save_seo_redirect', ['source' => '/' . $source . '/', 'destination' => $path])->data;
        eq(true, $d['saved']);
        eq(true, $d['verified'], json_encode($d));
        eq('created', $d['action']);
        $id = $d['redirect']['id'];
        ok($id > 0, 'an ID');
        eq(301, $d['redirect']['code']);
        eq('active', $d['redirect']['status']);
        // Rank Math redirects the old path on the front end.
        $hit = it_http('GET', '/' . $source . '/');
        eq(301, $hit->status, 'Rank Math redirects');
        has((string) ($hit->headers['location'] ?? ''), rtrim($path, '/'));
        $list = ok_call('admin', 'list_seo_redirects')->data;
        eq(1, $list['total']);
        eq($id, $list['redirects'][0]['id']);
        eq('exact', $list['redirects'][0]['sources'][0]['comparison']);
        ok($list['redirects'][0]['hits'] >= 1, 'Rank Math counted the hit');
        eq(1, ok_call('admin', 'list_seo_redirects', ['search' => $source])->data['total']);
        eq(0, ok_call('admin', 'list_seo_redirects', ['search' => 'komt-niet-voor'])->data['total']);

        // change the code only: the rest stays
        $u = ok_call('admin', 'save_seo_redirect', ['id' => $id, 'code' => 302])->data;
        eq('updated', $u['action']);
        eq(true, $u['verified'], json_encode($u));
        eq(302, $u['redirect']['code']);
        eq(301, $u['before']['code']);
        eq(302, it_http('GET', '/' . $source . '/')->status);
        // 410 needs no destination
        $gone = ok_call('admin', 'save_seo_redirect', ['source' => 'verwijderd-' . $source, 'code' => 410])->data;
        eq(true, $gone['verified'], json_encode($gone));
        eq(410, it_http('GET', '/verwijderd-' . $source)->status);

        // refusals: system paths, the home page, regular expressions, loops, loose patterns, bad input
        $n = (int) $db->get_var('SELECT COUNT(*) FROM ' . $db->prefix . 'rank_math_redirections');
        foreach ([
            [['source' => 'wp-admin', 'destination' => '/'], 'unreachable'],
            [['source' => 'wp-json/divi5-mcp/v1/mcp', 'destination' => '/'], 'unreachable'],
            [['source' => 'wp-login.php', 'destination' => '/'], 'unreachable'],
            [['source' => 'json', 'comparison' => 'contains', 'destination' => '/'], 'unreachable'],
            [['source' => '.php', 'comparison' => 'end', 'destination' => '/'], 'unreachable'],
            [['source' => '/', 'destination' => '/nieuw/'], 'home page'],
            [['source' => '^oud/(.*)', 'comparison' => 'regex', 'destination' => '/nieuw/'], 'Regular expression'],
            [['source' => 'zelfde', 'destination' => '/zelfde/'], 'loop'],
            [['source' => 'ab', 'comparison' => 'start', 'destination' => '/nieuw/'], 'at least 4'],
            [['source' => 'oud', 'destination' => 'nieuw'], '"destination"'],
            [['source' => 'oud', 'destination' => '//elders.test/x'], '"destination"'],
            [['source' => 'oud', 'destination' => '/nieuw/', 'code' => 303], '"code"'],
            [['source' => 'oud'], '"destination" is required'],
            [['destination' => '/nieuw/'], '"source" is required'],
            [['id' => 99999999, 'code' => 302], 'No redirect with ID'],
            [['source' => 'https://elders.test/oud', 'destination' => '/nieuw/'], 'another site'],
        ] as $case) {
            err_call('admin', 'save_seo_redirect', $case[0], $case[1]);
        }
        eq($n, (int) $db->get_var('SELECT COUNT(*) FROM ' . $db->prefix . 'rank_math_redirections'), 'the refused calls stored nothing');
        err_call('editor', 'save_seo_redirect', ['source' => 'oud', 'destination' => '/nieuw/'], 'manage_options');
        err_call('editor', 'list_seo_redirects', [], 'manage_options');

        // delete = Rank Math's trash; the redirect stops working and can be brought back
        $del = ok_call('admin', 'delete_seo_redirect', ['id' => $id])->data;
        eq(true, $del['trashed']);
        eq('trashed', $del['redirect']['status']);
        eq(404, it_http('GET', '/' . $source . '/')->status, 'a trashed redirect no longer redirects');
        eq(1, ok_call('admin', 'list_seo_redirects')->data['total'], 'the trash is not in the default list');
        eq(1, ok_call('admin', 'list_seo_redirects', ['status' => 'trashed'])->data['total']);
        $back = ok_call('admin', 'save_seo_redirect', ['id' => $id, 'status' => 'active'])->data;
        eq('active', $back['redirect']['status']);
        eq(302, it_http('GET', '/' . $source . '/')->status, 'back out of the trash');
        err_call('admin', 'delete_seo_redirect', ['id' => 99999999], 'No redirect with ID');
        err_call('admin', 'delete_seo_redirect', [], '"id" is required');
    } finally {
        if ($db->get_var("SHOW TABLES LIKE '" . $db->prefix . "rank_math_redirections'") !== null) {
            $db->query('DELETE FROM ' . $db->prefix . 'rank_math_redirections');
            $db->query('DELETE FROM ' . $db->prefix . 'rank_math_redirections_cache');
        }
        it71_reset($keep);
    }
});
