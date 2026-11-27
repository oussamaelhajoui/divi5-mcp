<?php
// The REAL Rank Math from wordpress.org (phase "rankmath", installed by phases/rankmath.sh): per-page SEO fields through
// get_seo / set_seo, checked against Rank Math's own front-end output; site-wide fields; the audit texts.

function it70(string $name, callable $body): void
{
    scenario($name, $body, ['phase' => 'rankmath']);
}

function it70_page(): int
{
    return builder_page(['name' => 'tegelwerken-' . dechex(mt_rand(65536, 1048575))]);
}

const IT70_TITLE = 'Tegelwerken in Eindhoven | Vakkundig tegelzetter';
const IT70_DESC = 'Op zoek naar vakkundige tegelwerken in Eindhoven en omgeving? Wij leggen uw badkamer, keuken en vloer snel en netjes. Vraag een offerte aan.';

it70('rankmath.detected_and_get_seo_shape', function () {
    ok(defined('RANK_MATH_VERSION'), 'Rank Math is loaded in this phase');
    $version = wp_cli('plugin get seo-by-rank-math --field=version');
    $id = it70_page();
    $d = ok_call('admin', 'get_seo', ['post_id' => $id])->data;
    foreach (['post_id', 'title', 'description', 'effective_title', 'effective_description', 'focus_keyphrase', 'additional_keyphrases', 'canonical_url', 'og_title', 'og_description', 'og_image_url', 'twitter_title', 'twitter_description', 'noindex', 'nofollow', 'robots_use_site_default', 'seo_plugin'] as $key) {
        ok(array_key_exists($key, $d), "get_seo has $key");
    }
    eq(['id' => 'rankmath', 'name' => 'Rank Math', 'version' => $version, 'premium' => false], $d['seo_plugin']);
    ok(!isset($d['not_supported_fields']), 'Rank Math has an equivalent of every field');
    eq('', $d['title']);
    eq([], $d['additional_keyphrases']);
    eq(true, $d['robots_use_site_default']);
    eq(false, $d['noindex']);
    $front = it_seo_front($id);
    ok(is_string($d['effective_title']) && $d['effective_title'] !== '', 'effective_title is resolved');
    lacks((string) $d['effective_title'], '%');
    eq($front['title'], $d['effective_title'], 'effective_title is the document title Rank Math prints');
    err_call('author', 'get_seo', ['post_id' => $id], 'may not edit');

    $a = ok_call('admin', 'audit_seo', ['post_id' => $id])->data;
    eq('Rank Math', $a['seo_plugin']['name']);
    eq($version, $a['seo_plugin']['version']);
    eq(false, $a['aioseo']['active']);
});

it70('rankmath.set_seo_every_field_reaches_the_front_end', function () {
    $id = it70_page();
    $image = (string) wp_get_attachment_url(it70_image());
    $fields = [
        'title' => IT70_TITLE,
        'description' => IT70_DESC,
        'focus_keyphrase' => 'tegelwerken',
        'additional_keyphrases' => ['tegelzetter Eindhoven', 'badkamer tegels'],
        'canonical_url' => 'https://example.test/tegelwerken/',
        'og_title' => 'Tegelwerken in Eindhoven (sociaal)',
        'og_description' => 'Vakkundige tegelwerken voor badkamer, keuken en vloer.',
        'og_image_url' => $image,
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
    eq([], $d['other_columns_changed'], 'no other Rank Math meta changed');
    eq('Rank Math', $d['seo_plugin']['name']);
    sort($d['stored_fields']);
    $names = array_keys($fields);
    sort($names);
    eq($names, $d['stored_fields']);
    has(implode(' ', $d['notes']), 'Use Data from Facebook Tab');

    // Rank Math's own storage.
    eq(IT70_TITLE, meta_of($id, 'rank_math_title'));
    eq(IT70_DESC, meta_of($id, 'rank_math_description'));
    eq('tegelwerken,tegelzetter Eindhoven,badkamer tegels', meta_of($id, 'rank_math_focus_keyword'), 'one comma separated list, focus first');
    eq('https://example.test/tegelwerken/', meta_of($id, 'rank_math_canonical_url'));
    eq('Tegelwerken in Eindhoven (sociaal)', meta_of($id, 'rank_math_facebook_title'));
    eq('off', meta_of($id, 'rank_math_twitter_use_facebook'));

    // Rank Math's own front-end output.
    $front = it_seo_front($id);
    eq(IT70_TITLE, $front['title'], 'document title');
    eq(IT70_DESC, $front['meta']['description'] ?? null, 'meta description');
    eq('https://example.test/tegelwerken/', $front['canonical'], 'canonical');
    eq('Tegelwerken in Eindhoven (sociaal)', $front['meta']['og:title'] ?? null, 'og:title');
    eq('Vakkundige tegelwerken voor badkamer, keuken en vloer.', $front['meta']['og:description'] ?? null, 'og:description');
    eq($image, $front['meta']['og:image'] ?? null, 'og:image');
    eq('Tegelwerken op X', $front['meta']['twitter:title'] ?? null, 'twitter:title');
    eq('Tegelzetter in Eindhoven, snel en netjes.', $front['meta']['twitter:description'] ?? null, 'twitter:description');
    lacks((string) ($front['meta']['robots'] ?? ''), 'noindex');

    $g = ok_call('admin', 'get_seo', ['post_id' => $id])->data;
    foreach ($fields as $k => $v) {
        eq($v, $g[$k], "get_seo $k");
    }
    eq(IT70_TITLE, $g['effective_title']);
    $again = ok_call('admin', 'set_seo', ['post_id' => $id] + $fields)->data;
    eq([], $again['stored_fields']);
    eq(true, $again['verified']);
    has($again['summary'], 'Nothing needed to change');
});

it70('rankmath.robots_noindex_nofollow_on_the_front_end', function () {
    $id = it70_page();
    $d = ok_call('admin', 'set_seo', ['post_id' => $id, 'noindex' => true, 'nofollow' => true])->data;
    eq(true, $d['verified'], json_encode($d));
    eq(true, $d['fields']['noindex']);
    eq(true, $d['fields']['nofollow']);
    eq(false, $d['fields']['robots_use_site_default']);
    eq(['noindex', 'nofollow'], get_post_meta($id, 'rank_math_robots', true));
    $robots = (string) (it_seo_front($id)['meta']['robots'] ?? '');
    has($robots, 'noindex', 'robots meta: ' . $robots);
    has($robots, 'nofollow', 'robots meta: ' . $robots);

    $d = ok_call('admin', 'set_seo', ['post_id' => $id, 'noindex' => false, 'nofollow' => false])->data;
    eq(true, $d['verified'], json_encode($d));
    wp_cache_delete($id, 'post_meta');
    eq(['index'], get_post_meta($id, 'rank_math_robots', true));
    $robots = (string) (it_seo_front($id)['meta']['robots'] ?? '');
    lacks($robots, 'noindex');
    lacks($robots, 'nofollow');

    // Only nofollow on a page that follows the default: index stays, and the robots are the page's own from now on.
    $other = it70_page();
    $d = ok_call('admin', 'set_seo', ['post_id' => $other, 'nofollow' => true])->data;
    eq(true, $d['verified'], json_encode($d));
    eq(false, $d['fields']['noindex']);
    eq(false, $d['fields']['robots_use_site_default']);
    $robots = (string) (it_seo_front($other)['meta']['robots'] ?? '');
    has($robots, 'nofollow');
    lacks($robots, 'noindex');
});

it70('rankmath.template_variables_raw_and_resolved', function () {
    $id = it70_page();
    $d = ok_call('admin', 'set_seo', ['post_id' => $id, 'title' => '%title% %sep% Tegelzetter %sitename%', 'description' => 'Alles over %title% bij %sitename%.'])->data;
    eq(true, $d['verified'], json_encode($d));
    $g = ok_call('admin', 'get_seo', ['post_id' => $id])->data;
    eq('%title% %sep% Tegelzetter %sitename%', $g['title'], 'the raw value with variables');
    lacks((string) $g['effective_title'], '%');
    has((string) $g['effective_title'], 'Binnenkort');
    has((string) $g['effective_title'], 'Tegelzetter Divi5 MCP IT');
    eq('Alles over Binnenkort bij Divi5 MCP IT.', $g['effective_description']);
    $front = it_seo_front($id);
    eq($front['title'], $g['effective_title'], 'the resolved title is what Rank Math prints');
    eq($front['meta']['description'] ?? null, $g['effective_description'], 'the resolved description is what Rank Math prints');
});

it70('rankmath.partial_update_keyphrases_and_clearing', function () {
    $id = it70_page();
    ok_call('admin', 'set_seo', ['post_id' => $id, 'title' => IT70_TITLE, 'description' => IT70_DESC, 'focus_keyphrase' => 'tegelwerken', 'additional_keyphrases' => ['tegelzetter Eindhoven'], 'og_title' => 'Sociaal']);
    $d = ok_call('admin', 'set_seo', ['post_id' => $id, 'description' => 'Een andere omschrijving van de tegelwerken in Eindhoven en omgeving, met genoeg tekens voor de test.'])->data;
    eq(['description'], $d['stored_fields']);
    eq(true, $d['verified']);
    eq([], $d['restored_fields']);
    $g = ok_call('admin', 'get_seo', ['post_id' => $id])->data;
    eq(IT70_TITLE, $g['title'], 'the title was left alone');
    eq('tegelwerken', $g['focus_keyphrase']);
    eq(['tegelzetter Eindhoven'], $g['additional_keyphrases']);

    // A new focus keyphrase keeps the additional ones, and the other way round.
    $d = ok_call('admin', 'set_seo', ['post_id' => $id, 'focus_keyphrase' => 'tegelzetter'])->data;
    eq(true, $d['verified'], json_encode($d));
    eq('tegelzetter,tegelzetter Eindhoven', meta_of($id, 'rank_math_focus_keyword'));
    $d = ok_call('admin', 'set_seo', ['post_id' => $id, 'additional_keyphrases' => ['vloertegels', 'wandtegels']])->data;
    eq(true, $d['verified'], json_encode($d));
    eq('tegelzetter,vloertegels,wandtegels', meta_of($id, 'rank_math_focus_keyword'));
    // Rank Math (free) takes five keywords: one focus keyphrase and four more.
    err_call('admin', 'set_seo', ['post_id' => $id, 'additional_keyphrases' => ['a1', 'a2', 'a3', 'a4', 'a5']], 'maximum is 4 with Rank Math');

    // An empty string clears a field: the meta is removed and Rank Math falls back to its template.
    $d = ok_call('admin', 'set_seo', ['post_id' => $id, 'title' => '', 'og_title' => '', 'additional_keyphrases' => []])->data;
    eq(true, $d['verified'], json_encode($d));
    eq(null, meta_of($id, 'rank_math_title'));
    eq(null, meta_of($id, 'rank_math_facebook_title'));
    eq('tegelzetter', meta_of($id, 'rank_math_focus_keyword'));
    ok(it_seo_front($id)['title'] !== IT70_TITLE, 'the stored title is gone from the front end');

    err_call('admin', 'set_seo', ['post_id' => $id], 'Nothing to change');
    err_call('admin', 'set_seo', ['post_id' => $id, 'canonical_url' => 'geen-url'], 'http');
    err_call('author', 'set_seo', ['post_id' => $id, 'title' => 'Door een auteur zonder rechten'], 'may not edit');
});

it70('rankmath.audit_names_rank_math', function () {
    $id = it70_page();
    $a = ok_call('admin', 'audit_seo', ['post_id' => $id])->data;
    it_assert_audit_shape($a);
    $checks = it_check_map($a);
    eq('fail', $checks['seo_title_present']['status']);
    has($checks['seo_title_present']['message'], 'Rank Math');
    lacks(json_encode($a['checks']), 'All in One SEO');
    ok_call('admin', 'set_seo', ['post_id' => $id, 'title' => IT70_TITLE, 'description' => IT70_DESC, 'focus_keyphrase' => 'tegelwerken', 'additional_keyphrases' => ['tegelzetter Eindhoven', 'badkamer tegels']]);
    $checks = it_check_map(ok_call('admin', 'audit_seo', ['post_id' => $id])->data);
    eq('pass', $checks['seo_title_present']['status']);
    eq('pass', $checks['seo_title_length']['status']);
    eq('pass', $checks['meta_description_present']['status']);
    eq('pass', $checks['keyphrase_in_title']['status']);
    eq('pass', $checks['additional_keyphrases_set']['status'], 'Rank Math has additional keyphrases');
});

it70('rankmath.site_seo_roundtrip', function () {
    $keep = ['rank-math-options-titles' => get_option('rank-math-options-titles'), 'show_on_front' => get_option('show_on_front'), 'page_on_front' => get_option('page_on_front')];
    $history = get_option('divi5_mcp_site_seo_history');
    try {
        update_option('show_on_front', 'posts');
        $g = ok_call('admin', 'get_site_seo')->data;
        eq(false, $g['aioseo_active']);
        eq('Rank Math', $g['seo_plugin']['name']);
        eq(true, $g['sitemap_enabled'], 'the Sitemap module is on by default');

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
        wp_cache_delete('rank-math-options-titles', 'options');
        $titles = get_option('rank-math-options-titles');
        eq('Voorbeeld Tegelwerken BV', $titles['knowledgegraph_name'], 'Rank Math option knowledgegraph_name');
        eq('Tegelwerken Eindhoven | Voorbeeld', $titles['homepage_title']);
        eq('https://facebook.com/voorbeeld', $titles['social_url_facebook']);
        eq('voorbeeld', $titles['twitter_author_names'], 'Rank Math stores the account name');
        eq("https://instagram.com/voorbeeld\nhttps://linkedin.com/company/voorbeeld", str_replace("\r\n", "\n", $titles['social_additional_profiles']));

        $after = ok_call('admin', 'get_site_seo')->data;
        eq('Voorbeeld Tegelwerken BV', $after['organization_name']);
        eq('https://x.com/voorbeeld', $after['social_profiles']['twitter']);
        eq('https://instagram.com/voorbeeld', $after['social_profiles']['instagram']);
        eq('Tegelwerken Eindhoven | Voorbeeld', $after['home_title']);
        $home = it_seo_head(it_http('GET', '/')->raw);
        eq('Tegelwerken Eindhoven | Voorbeeld', $home['title'], 'the home title on the front end');
        eq('Vakkundige tegelwerken in Eindhoven en omgeving. Vraag een vrijblijvende offerte aan.', $home['meta']['description'] ?? null);

        $clear = ok_call('admin', 'set_site_seo', ['social_profiles' => ['instagram' => '']])->data;
        in_list('social_profiles.instagram', $clear['verified']);
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('rank-math-options-titles', 'options');
        eq('https://linkedin.com/company/voorbeeld', get_option('rank-math-options-titles')['social_additional_profiles']);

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

it70('rankmath.static_front_page_uses_the_page_fields', function () {
    $keep = ['show_on_front' => get_option('show_on_front'), 'page_on_front' => get_option('page_on_front')];
    $history = get_option('divi5_mcp_site_seo_history');
    $id = it70_page();
    try {
        update_option('show_on_front', 'page');
        update_option('page_on_front', $id);
        $set = ok_call('admin', 'set_site_seo', ['home_title' => 'Voorpagina van de tegelzetter in Eindhoven'])->data;
        in_list('home_title', $set['verified']);
        eq('Voorpagina van de tegelzetter in Eindhoven', meta_of($id, 'rank_math_title'), 'stored on the front page itself');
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

// Rank Math prints a social image by its media library ID only: an image from elsewhere is reported, not stored.
it70('rankmath.social_image_must_be_in_the_media_library', function () {
    $id = it70_page();
    $d = ok_call('admin', 'set_seo', ['post_id' => $id, 'og_title' => 'Sociaal', 'og_image_url' => 'https://example.test/wp-content/uploads/og-tegelwerken.jpg'])->data;
    eq(['og_title'], $d['stored_fields']);
    eq(['og_image_url'], array_column($d['not_stored_fields'], 'field'));
    eq(false, $d['verified']);
    has(implode(' ', $d['notes']), 'media library');
    eq(null, meta_of($id, 'rank_math_facebook_image'), 'nothing Rank Math would ignore is stored');
});

/** A real 1200 x 630 PNG in the media library, with its metadata. */
function it70_image(): int
{
    require_once ABSPATH . 'wp-admin/includes/image.php';
    $upload = wp_upload_dir();
    wp_mkdir_p($upload['path']);
    $file = trailingslashit($upload['path']) . 'it70-social-' . dechex(mt_rand(65536, 1048575)) . '.png';
    $im = imagecreatetruecolor(1200, 630);
    imagefill($im, 0, 0, imagecolorallocate($im, 20, 90, 160));
    imagepng($im, $file);
    $id = wp_insert_attachment(['post_mime_type' => 'image/png', 'post_title' => 'it70 social image', 'post_status' => 'inherit', 'guid' => trailingslashit($upload['url']) . basename($file)], $file);
    wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, $file));
    return (int) $id;
}

// A freshly installed Rank Math loads nothing until its welcome screen is answered (connect an account or "Skip").
// The tools must say so instead of writing fields that Rank Math would not output.
it70('rankmath.not_set_up_is_reported', function () {
    $id = it70_page();
    $keep = get_option('rank_math_registration_skip');
    delete_option('rank_math_registration_skip');
    try {
        $e = err_call('admin', 'get_seo', ['post_id' => $id], 'setup is not finished');
        has($e->text, 'Skip');
        err_call('admin', 'set_seo', ['post_id' => $id, 'title' => IT70_TITLE], 'setup is not finished');
        eq(null, meta_of($id, 'rank_math_title'), 'nothing was written');
        err_call('admin', 'get_site_seo', [], 'setup is not finished');
        $a = ok_call('admin', 'audit_seo', ['post_id' => $id])->data;
        eq('Rank Math', $a['seo_plugin']['name']);
        has($a['seo_plugin']['setup_needed'], 'setup is not finished');
        eq('skipped', it_check_map($a)['seo_title_present']['status']);
        $site = array_column(ok_call('admin', 'audit_site_seo')->data['checks'], null, 'id');
        eq('skipped', $site['front_title_set']['status']);
        has($site['front_title_set']['message'], 'setup is not finished');
    } finally {
        update_option('rank_math_registration_skip', $keep === false ? '1' : $keep);
    }
    eq(true, ok_call('admin', 'set_seo', ['post_id' => $id, 'title' => IT70_TITLE])->data['verified'], 'works again once the setup choice is made');
});
