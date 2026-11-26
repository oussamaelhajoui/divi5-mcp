<?php
// The REAL Yoast SEO from wordpress.org (phase "yoast", installed by phases/yoast.sh): per-page SEO fields through
// get_seo / set_seo, checked against Yoast's own front-end output and its indexables table; site-wide fields; the
// audit texts; and the warning when a second SEO plugin is active.

function it60(string $name, callable $body): void
{
    scenario($name, $body, ['phase' => 'yoast']);
}

/** What an SEO plugin prints in the head of a page: title, meta tags by name/property, canonical. */
function it_seo_head(string $html): array
{
    $out = ['title' => null, 'canonical' => null, 'meta' => []];
    if (preg_match('#<title>(.*?)</title>#is', $html, $m) === 1) {
        $out['title'] = html_entity_decode(trim($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    if (preg_match_all('#<meta\s+([^>]*?)/?>#is', $html, $tags) > 0) {
        foreach ($tags[1] as $attrs) {
            if (preg_match('#(?:name|property)=["\']([^"\']+)["\']#i', $attrs, $k) === 1 && preg_match('#content=(["\'])(.*?)\1#is', $attrs, $c) === 1) {
                if (!isset($out['meta'][$k[1]])) {
                    $out['meta'][$k[1]] = html_entity_decode($c[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
            }
        }
    }
    if (preg_match('#<link\s+[^>]*rel=["\']canonical["\'][^>]*>#is', $html, $l) === 1 && preg_match('#href=["\']([^"\']+)["\']#i', $l[0], $h) === 1) {
        $out['canonical'] = html_entity_decode($h[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    return $out;
}

function it_seo_front(int $id): array
{
    $r = it_anon((string) get_permalink($id));
    eq(200, $r->status, 'the published page');
    return it_seo_head($r->raw);
}

const IT60_TITLE = 'Tegelwerken in Eindhoven | Vakkundig tegelzetter';
const IT60_DESC = 'Op zoek naar vakkundige tegelwerken in Eindhoven en omgeving? Wij leggen uw badkamer, keuken en vloer snel en netjes. Vraag een offerte aan.';

function it60_page(): int
{
    return builder_page(['name' => 'tegelwerken-' . dechex(mt_rand(65536, 1048575))]);
}

function it60_indexable(int $id): array
{
    $db = it_wpdb();
    $row = $db->get_row($db->prepare('SELECT * FROM ' . $db->prefix . 'yoast_indexable WHERE object_id = %d AND object_type = %s', $id, 'post'), ARRAY_A);
    return is_array($row) ? $row : [];
}

it60('yoast.detected_and_get_seo_shape', function () {
    ok(defined('WPSEO_VERSION'), 'Yoast SEO is loaded in this phase');
    $version = wp_cli('plugin get wordpress-seo --field=version');
    $id = it60_page();
    $d = ok_call('admin', 'get_seo', ['post_id' => $id])->data;
    foreach (['post_id', 'title', 'description', 'effective_title', 'effective_description', 'focus_keyphrase', 'additional_keyphrases', 'canonical_url', 'og_title', 'og_description', 'og_image_url', 'twitter_title', 'twitter_description', 'noindex', 'nofollow', 'robots_use_site_default', 'seo_plugin', 'not_supported_fields'] as $key) {
        ok(array_key_exists($key, $d), "get_seo has $key");
    }
    eq(['id' => 'yoast', 'name' => 'Yoast SEO', 'version' => $version, 'premium' => false], $d['seo_plugin']);
    eq('', $d['title']);
    eq(true, $d['robots_use_site_default']);
    eq(false, $d['noindex']);
    ok(!array_key_exists('aioseo_version', $d), 'no All in One SEO fields in a Yoast answer');
    eq(['additional_keyphrases'], array_column($d['not_supported_fields'], 'field'), 'free Yoast has no additional keyphrases');
    has($d['not_supported_fields'][0]['reason'], 'Premium');
    // Nothing stored: the effective title is Yoast's template for pages, resolved; it is what the front end prints.
    $front = it_seo_front($id);
    ok(is_string($d['effective_title']) && $d['effective_title'] !== '', 'effective_title is resolved');
    lacks((string) $d['effective_title'], '%%');
    eq($front['title'], $d['effective_title'], 'effective_title is the document title Yoast prints');
    err_call('author', 'get_seo', ['post_id' => $id], 'may not edit');

    $a = ok_call('admin', 'audit_seo', ['post_id' => $id])->data;
    eq('Yoast SEO', $a['seo_plugin']['name']);
    eq($version, $a['seo_plugin']['version']);
    eq(false, $a['aioseo']['active']);
});

it60('yoast.set_seo_every_field_reaches_the_front_end', function () {
    $id = it60_page();
    $fields = [
        'title' => IT60_TITLE,
        'description' => IT60_DESC,
        'focus_keyphrase' => 'tegelwerken',
        'canonical_url' => 'https://example.test/tegelwerken/',
        'og_title' => 'Tegelwerken in Eindhoven (sociaal)',
        'og_description' => 'Vakkundige tegelwerken voor badkamer, keuken en vloer.',
        'og_image_url' => 'https://example.test/wp-content/uploads/og-tegelwerken.jpg',
        'twitter_title' => 'Tegelwerken op X',
        'twitter_description' => 'Tegelzetter in Eindhoven, snel en netjes.',
    ];
    $out = ok_call('admin', 'set_seo', ['post_id' => $id] + $fields);
    $d = $out->data;
    it_assert_set_seo_shape($d);
    eq(true, $d['saved'], 'saved: ' . $out->text);
    eq(true, $d['verified'], 'verified: ' . $out->text);
    eq([], $d['not_stored_fields']);
    eq([], $d['not_supported_fields']);
    eq([], $d['other_columns_changed'], 'no other Yoast meta changed');
    eq(false, $d['created_record']);
    eq('Yoast SEO', $d['seo_plugin']['name']);
    sort($d['stored_fields']);
    $names = array_keys($fields);
    sort($names);
    eq($names, $d['stored_fields']);

    // Yoast's own storage.
    eq(IT60_TITLE, meta_of($id, '_yoast_wpseo_title'));
    eq(IT60_DESC, meta_of($id, '_yoast_wpseo_metadesc'));
    eq('tegelwerken', meta_of($id, '_yoast_wpseo_focuskw'));
    eq('https://example.test/tegelwerken/', meta_of($id, '_yoast_wpseo_canonical'));
    eq('Tegelwerken in Eindhoven (sociaal)', meta_of($id, '_yoast_wpseo_opengraph-title'));
    eq('Tegelwerken op X', meta_of($id, '_yoast_wpseo_twitter-title'));
    // The indexable Yoast keeps in sync is what its front end reads.
    $row = it60_indexable($id);
    eq(IT60_TITLE, $row['title'] ?? null, 'indexable title');
    eq(IT60_DESC, $row['description'] ?? null, 'indexable description');
    eq('tegelwerken', $row['primary_focus_keyword'] ?? null, 'indexable focus keyphrase');
    eq('https://example.test/tegelwerken/', $row['canonical'] ?? null, 'indexable canonical');
    eq('Tegelwerken in Eindhoven (sociaal)', $row['open_graph_title'] ?? null, 'indexable Open Graph title');

    // Yoast's own front-end output.
    $front = it_seo_front($id);
    eq(IT60_TITLE, $front['title'], 'document title');
    eq(IT60_DESC, $front['meta']['description'] ?? null, 'meta description');
    eq('https://example.test/tegelwerken/', $front['canonical'], 'canonical');
    eq('Tegelwerken in Eindhoven (sociaal)', $front['meta']['og:title'] ?? null, 'og:title');
    eq('Vakkundige tegelwerken voor badkamer, keuken en vloer.', $front['meta']['og:description'] ?? null, 'og:description');
    eq('https://example.test/wp-content/uploads/og-tegelwerken.jpg', $front['meta']['og:image'] ?? null, 'og:image');
    eq('Tegelwerken op X', $front['meta']['twitter:title'] ?? null, 'twitter:title');
    eq('Tegelzetter in Eindhoven, snel en netjes.', $front['meta']['twitter:description'] ?? null, 'twitter:description');
    lacks((string) ($front['meta']['robots'] ?? ''), 'noindex');

    // get_seo reads the same back; the same call again changes nothing.
    $g = ok_call('admin', 'get_seo', ['post_id' => $id])->data;
    foreach ($fields as $k => $v) {
        eq($v, $g[$k], "get_seo $k");
    }
    eq(IT60_TITLE, $g['effective_title']);
    $again = ok_call('admin', 'set_seo', ['post_id' => $id] + $fields)->data;
    eq([], $again['stored_fields']);
    eq(true, $again['verified']);
    has($again['summary'], 'Nothing needed to change');
});

it60('yoast.robots_noindex_nofollow_on_the_front_end', function () {
    $id = it60_page();
    $d = ok_call('admin', 'set_seo', ['post_id' => $id, 'noindex' => true, 'nofollow' => true])->data;
    eq(true, $d['verified'], json_encode($d));
    eq(true, $d['fields']['noindex']);
    eq(true, $d['fields']['nofollow']);
    eq(false, $d['fields']['robots_use_site_default']);
    eq('1', meta_of($id, '_yoast_wpseo_meta-robots-noindex'));
    eq('1', meta_of($id, '_yoast_wpseo_meta-robots-nofollow'));
    $robots = (string) (it_seo_front($id)['meta']['robots'] ?? '');
    has($robots, 'noindex', 'robots meta: ' . $robots);
    has($robots, 'nofollow', 'robots meta: ' . $robots);
    eq('1', (string) (it60_indexable($id)['is_robots_noindex'] ?? ''), 'indexable noindex');

    // Back to index, follow: explicit, so the choice does not depend on the post type default.
    $d = ok_call('admin', 'set_seo', ['post_id' => $id, 'noindex' => false, 'nofollow' => false])->data;
    eq(true, $d['verified'], json_encode($d));
    eq('2', meta_of($id, '_yoast_wpseo_meta-robots-noindex'), 'explicit index');
    $robots = (string) (it_seo_front($id)['meta']['robots'] ?? '');
    lacks($robots, 'noindex');
    lacks($robots, 'nofollow');

    // Only nofollow on a page that follows the default: the default (index) is made explicit and reported.
    $other = it60_page();
    $d = ok_call('admin', 'set_seo', ['post_id' => $other, 'nofollow' => true])->data;
    eq(true, $d['verified'], json_encode($d));
    eq(false, $d['fields']['noindex']);
    eq(false, $d['fields']['robots_use_site_default']);
    has(implode(' ', $d['notes']), 'use site default robots');
    $robots = (string) (it_seo_front($other)['meta']['robots'] ?? '');
    has($robots, 'nofollow');
    lacks($robots, 'noindex');
});

it60('yoast.template_variables_raw_and_resolved', function () {
    $id = it60_page();
    $d = ok_call('admin', 'set_seo', ['post_id' => $id, 'title' => '%%title%% %%sep%% Tegelzetter %%sitename%%', 'description' => 'Alles over %%title%% bij %%sitename%%.'])->data;
    eq(true, $d['verified'], json_encode($d));
    $g = ok_call('admin', 'get_seo', ['post_id' => $id])->data;
    eq('%%title%% %%sep%% Tegelzetter %%sitename%%', $g['title'], 'the raw value with variables');
    lacks((string) $g['effective_title'], '%%');
    has((string) $g['effective_title'], 'Binnenkort');
    has((string) $g['effective_title'], 'Tegelzetter Divi5 MCP IT');
    eq('Alles over Binnenkort bij Divi5 MCP IT.', $g['effective_description']);
    $front = it_seo_front($id);
    eq($front['title'], $g['effective_title'], 'the resolved title is what Yoast prints');
    eq($front['meta']['description'] ?? null, $g['effective_description'], 'the resolved description is what Yoast prints');
});

it60('yoast.partial_update_and_clearing', function () {
    $id = it60_page();
    ok_call('admin', 'set_seo', ['post_id' => $id, 'title' => IT60_TITLE, 'description' => IT60_DESC, 'focus_keyphrase' => 'tegelwerken', 'og_title' => 'Sociaal']);
    $d = ok_call('admin', 'set_seo', ['post_id' => $id, 'description' => 'Een andere omschrijving van de tegelwerken in Eindhoven en omgeving, met genoeg tekens voor de test.'])->data;
    eq(['description'], $d['stored_fields']);
    eq(true, $d['verified']);
    eq([], $d['restored_fields']);
    eq([], $d['unrestored_fields']);
    $g = ok_call('admin', 'get_seo', ['post_id' => $id])->data;
    eq(IT60_TITLE, $g['title'], 'the title was left alone');
    eq('tegelwerken', $g['focus_keyphrase']);
    eq('Sociaal', $g['og_title']);

    // An empty string clears a field: Yoast removes the meta and falls back to its template.
    $d = ok_call('admin', 'set_seo', ['post_id' => $id, 'title' => '', 'og_title' => ''])->data;
    eq(true, $d['verified'], json_encode($d));
    eq(null, meta_of($id, '_yoast_wpseo_title'));
    eq(null, meta_of($id, '_yoast_wpseo_opengraph-title'));
    $front = it_seo_front($id);
    ok($front['title'] !== IT60_TITLE, 'the stored title is gone from the front end');

    // Validation happens before anything is written.
    err_call('admin', 'set_seo', ['post_id' => $id], 'Nothing to change');
    err_call('admin', 'set_seo', ['post_id' => $id, 'canonical_url' => 'geen-url'], 'http');
    err_call('admin', 'set_seo', ['post_id' => $id, 'noindex' => 'misschien'], 'true or false');
    err_call('author', 'set_seo', ['post_id' => $id, 'title' => 'Door een auteur zonder rechten'], 'may not edit');
});

it60('yoast.additional_keyphrases_are_reported_not_dropped', function () {
    $id = it60_page();
    $before = meta_keys($id);
    $e = err_call('admin', 'set_seo', ['post_id' => $id, 'additional_keyphrases' => ['tegelzetter Eindhoven']], 'Nothing was changed');
    has($e->text, 'additional_keyphrases');
    has($e->text, 'Premium');
    eq($before, meta_keys($id), 'nothing was written');

    $d = ok_call('admin', 'set_seo', ['post_id' => $id, 'focus_keyphrase' => 'tegelwerken', 'additional_keyphrases' => ['tegelzetter Eindhoven']])->data;
    eq(['focus_keyphrase'], $d['stored_fields']);
    eq(['additional_keyphrases'], array_column($d['not_supported_fields'], 'field'));
    has(implode(' ', $d['warnings']), 'additional_keyphrases');
    not_in_list('_yoast_wpseo_focuskeywords', meta_keys($id), 'the Premium meta is not written');

    // The audit does not hold the missing additional keyphrases against the page.
    $checks = it_check_map(ok_call('admin', 'audit_seo', ['post_id' => $id])->data);
    eq('skipped', $checks['additional_keyphrases_set']['status']);
    has($checks['additional_keyphrases_set']['message'], 'Yoast SEO (free)');
    eq('pass', $checks['keyphrase_set']['status']);
});

it60('yoast.audit_names_yoast', function () {
    $id = it60_page();
    $a = ok_call('admin', 'audit_seo', ['post_id' => $id])->data;
    it_assert_audit_shape($a);
    $checks = it_check_map($a);
    eq('fail', $checks['seo_title_present']['status']);
    has($checks['seo_title_present']['message'], 'Yoast SEO');
    lacks(json_encode($a['checks']), 'All in One SEO');
    ok_call('admin', 'set_seo', ['post_id' => $id, 'title' => IT60_TITLE, 'description' => IT60_DESC, 'focus_keyphrase' => 'tegelwerken']);
    $checks = it_check_map(ok_call('admin', 'audit_seo', ['post_id' => $id])->data);
    eq('pass', $checks['seo_title_present']['status']);
    eq('pass', $checks['seo_title_length']['status']);
    eq('pass', $checks['meta_description_present']['status']);
    eq('pass', $checks['keyphrase_in_title']['status']);

    // A write tool on a page carries the compact check, computed with the Yoast fields.
    $u = ok_call('admin', 'get_page', ['post_id' => $id])->data;
    ok(isset($u['content_hash']) || isset($u['outline']), 'get_page still works with Yoast active');
});

it60('yoast.site_seo_roundtrip', function () {
    $keep = ['wpseo_titles' => get_option('wpseo_titles'), 'wpseo_social' => get_option('wpseo_social'), 'show_on_front' => get_option('show_on_front'), 'page_on_front' => get_option('page_on_front')];
    $history = get_option('divi5_mcp_site_seo_history');
    try {
        update_option('show_on_front', 'posts');
        $g = ok_call('admin', 'get_site_seo')->data;
        eq(false, $g['aioseo_active']);
        eq('Yoast SEO', $g['seo_plugin']['name']);
        eq('posts', $g['front_page']['mode']);
        eq(true, $g['sitemap_enabled'], 'Yoast has XML sitemaps on by default');
        in_list('instagram', $g['social_profile_keys']);

        $set = ok_call('admin', 'set_site_seo', [
            'organization_name' => 'Voorbeeld Tegelwerken BV',
            'social_profiles' => ['facebook' => 'https://facebook.com/voorbeeld', 'twitter' => 'https://x.com/voorbeeld', 'instagram' => 'https://instagram.com/voorbeeld', 'linkedin' => 'https://linkedin.com/company/voorbeeld'],
            'home_title' => 'Tegelwerken Eindhoven | Voorbeeld',
            'home_description' => 'Vakkundige tegelwerken in Eindhoven en omgeving. Vraag een vrijblijvende offerte aan.',
        ])->data;
        eq([], $set['not_verified'], json_encode($set['not_verified']));
        foreach (['organization_name', 'home_title', 'home_description', 'social_profiles.facebook', 'social_profiles.twitter', 'social_profiles.instagram', 'social_profiles.linkedin'] as $f) {
            in_list($f, $set['verified']);
        }
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('wpseo_titles', 'options');
        wp_cache_delete('wpseo_social', 'options');
        $titles = get_option('wpseo_titles');
        $social = get_option('wpseo_social');
        eq('Voorbeeld Tegelwerken BV', $titles['company_name'], 'Yoast option company_name');
        eq('Tegelwerken Eindhoven | Voorbeeld', $titles['title-home-wpseo']);
        eq('https://facebook.com/voorbeeld', $social['facebook_site']);
        eq('voorbeeld', $social['twitter_site'], 'Yoast stores the account name');
        eq(['https://instagram.com/voorbeeld', 'https://linkedin.com/company/voorbeeld'], array_values($social['other_social_urls']));

        $after = ok_call('admin', 'get_site_seo')->data;
        eq('Voorbeeld Tegelwerken BV', $after['organization_name']);
        eq('https://x.com/voorbeeld', $after['social_profiles']['twitter']);
        eq('https://instagram.com/voorbeeld', $after['social_profiles']['instagram']);
        eq('Tegelwerken Eindhoven | Voorbeeld', $after['home_title']);
        // The home page of the site prints it.
        $home = it_seo_head(it_http('GET', '/')->raw);
        eq('Tegelwerken Eindhoven | Voorbeeld', $home['title'], 'the home title on the front end');
        eq('Vakkundige tegelwerken in Eindhoven en omgeving. Vraag een vrijblijvende offerte aan.', $home['meta']['description'] ?? null);

        // Clearing one profile keeps the others.
        $clear = ok_call('admin', 'set_site_seo', ['social_profiles' => ['instagram' => '']])->data;
        in_list('social_profiles.instagram', $clear['verified']);
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('wpseo_social', 'options');
        eq(['https://linkedin.com/company/voorbeeld'], array_values(get_option('wpseo_social')['other_social_urls']));

        $audit = array_column(ok_call('admin', 'audit_site_seo')->data['checks'], null, 'id');
        eq('pass', $audit['front_title_set']['status']);
        eq('pass', $audit['sitemap_enabled']['status']);

        err_call('admin', 'set_site_seo', ['social_profiles' => ['myface' => 'https://x.test']], 'Unknown social');
        err_call('editor', 'set_site_seo', ['home_title' => 'Door redacteur'], 'manage_options');

        $r = ok_call('admin', 'restore_site_seo', ['index' => 1])->data;
        eq(1, $r['restored_index']);
        $back = ok_call('admin', 'get_site_seo')->data;
        ok($back['organization_name'] !== 'Voorbeeld Tegelwerken BV', 'organization name was restored');
        ok(!isset($back['social_profiles']['linkedin']), 'the social profiles were restored');
    } finally {
        foreach ($keep as $name => $value) {
            update_option($name, $value);
        }
        if ($history === false) {
            delete_option('divi5_mcp_site_seo_history');
        } else {
            update_option('divi5_mcp_site_seo_history', $history);
        }
    }
});

it60('yoast.static_front_page_uses_the_page_fields', function () {
    $keep = ['show_on_front' => get_option('show_on_front'), 'page_on_front' => get_option('page_on_front')];
    $history = get_option('divi5_mcp_site_seo_history');
    $id = it60_page();
    try {
        update_option('show_on_front', 'page');
        update_option('page_on_front', $id);
        $set = ok_call('admin', 'set_site_seo', ['home_title' => 'Voorpagina van de tegelzetter in Eindhoven'])->data;
        in_list('home_title', $set['verified']);
        eq('Voorpagina van de tegelzetter in Eindhoven', meta_of($id, '_yoast_wpseo_title'), 'stored on the front page itself');
        eq('Voorpagina van de tegelzetter in Eindhoven', ok_call('admin', 'get_site_seo')->data['home_title']);
        eq('Voorpagina van de tegelzetter in Eindhoven', it_seo_head(it_http('GET', '/')->raw)['title']);
    } finally {
        foreach ($keep as $name => $value) {
            update_option($name, $value);
        }
        if ($history === false) {
            delete_option('divi5_mcp_site_seo_history');
        } else {
            update_option('divi5_mcp_site_seo_history', $history);
        }
    }
});
