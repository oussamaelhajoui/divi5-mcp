<?php
// The REAL Yoast SEO (phase "yoast"): get_seo_settings / set_seo_settings / restore_seo_settings. A setting in every
// group is changed, checked in Yoast's own options and on the front end, restored and checked again.

function it61(string $name, callable $body): void
{
    scenario($name, $body, ['phase' => 'yoast']);
}

/** Yoast's options as stored now (the runner keeps its own option cache). */
function it61_options(): array
{
    $out = [];
    foreach (['wpseo', 'wpseo_titles', 'wpseo_social', 'wpseo_llmstxt'] as $name) {
        wp_cache_delete($name, 'options');
    }
    wp_cache_delete('alloptions', 'options');
    foreach (['wpseo', 'wpseo_titles', 'wpseo_social', 'wpseo_llmstxt'] as $name) {
        $out += (array) get_option($name, []);
    }
    return $out;
}

/** @return array<string, mixed> setting => value, from the overview of get_seo_settings */
function it_seo_settings_values(array $read): array
{
    $out = [];
    foreach ($read['values'] as $group) {
        $out += $group;
    }
    return $out;
}

function it61_reset(array $keep): void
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

function it61_keep(): array
{
    $keep = [];
    foreach (['wpseo', 'wpseo_titles', 'wpseo_social', 'wpseo_llmstxt', 'divi5_mcp_seo_settings_snapshots'] as $name) {
        wp_cache_delete($name, 'options');
        $keep[$name] = get_option($name);
    }
    return $keep;
}

it61('yoast.settings_read_shape', function () {
    $r = ok_call('admin', 'get_seo_settings');
    $d = $r->data;
    eq(true, $d['active']);
    eq(true, $d['settings_supported']);
    eq('Yoast SEO', $d['seo_plugin']['name']);
    eq(['site_features', 'site_basics', 'site_representation', 'site_connections', 'homepage', 'content_types', 'taxonomies', 'archives', 'rss', 'breadcrumbs', 'crawl_optimization', 'llms_txt'], array_keys($d['groups']));
    $values = it_seo_settings_values($d);
    ok(count($values) >= 150, 'the catalogue covers the settings screens, got ' . count($values));
    eq(true, $values['enable_xml_sitemap']);
    eq(true, $values['opengraph']);
    eq('company', $values['company_or_person']);
    eq('sc-dash', $values['separator']);
    eq('%%title%% %%page%% %%sep%% %%sitename%%', $values['title-page']);
    eq(false, $values['noindex-page']);
    eq([], $values['other_social_urls']);
    eq(50, $values['search_character_limit']);
    eq('auto', $values['llms_txt_selection_mode']);
    ok(preg_match('/^[0-9a-f]{16}$/', $d['state_hash']) === 1, 'state_hash');
    ok(count($d['not_settable']) >= 6, 'not_settable explains what stays in wp-admin');
    has(json_encode($d['not_settable']), 'Premium');
    has(json_encode($d['not_settable']), 'secrets');
    has(implode(' ', $d['notes']), 'Redirects are a Yoast SEO Premium feature');
    // Every key of the catalogue is a real key of the installed Yoast, and nothing secret or internal is in it.
    $real = it61_options();
    foreach (array_keys($values) as $key) {
        ok(array_key_exists($key, $real), "$key is an option key of the installed Yoast SEO");
    }
    foreach (['myyoast-oauth', 'semrush_tokens', 'wincher_tokens', 'index_now_key', 'tracking', 'version', 'license_server_version'] as $secret) {
        ok(!array_key_exists($secret, $values), "$secret is not exposed");
    }
    lacks($r->text, 'access_tokens');

    // One group in full, and all groups in full.
    $g = ok_call('admin', 'get_seo_settings', ['group' => 'site_features'])->data;
    eq(['site_features'], array_keys($g['settings']));
    $entry = $g['settings']['site_features']['enable_xml_sitemap'];
    eq(true, $entry['value']);
    eq('bool', $entry['type']);
    has($entry['what'], 'sitemap');
    eq(true, $entry['recommended']['value']);
    eq(true, $entry['recommended']['is_set']);
    ok($entry['recommended']['reason'] !== '', 'a reason');
    $all = ok_call('admin', 'get_seo_settings', ['group' => 'all'])->data;
    $n = 0;
    foreach ($all['settings'] as $group => $settings) {
        foreach ($settings as $key => $e) {
            $n++;
            foreach (['value', 'type', 'what', 'recommended'] as $k) {
                ok(array_key_exists($k, $e), "$group.$key has $k");
            }
            ok($e['what'] !== '' && $e['recommended']['reason'] !== '', "$key says what it does and why");
            if (in_array($e['type'], ['enum', 'list'], true)) {
                ok(!empty($e['allowed']), "$key lists its allowed values");
            }
        }
    }
    eq(count($values), $n, 'the full view has the same settings as the overview');
    eq($d['state_hash'], $all['state_hash']);
    in_list('ItemPage', $all['settings']['content_types']['schema-page-type-page']['allowed']);
    eq('hides_from_search', $all['settings']['content_types']['noindex-page']['risk']);

    err_call('admin', 'get_seo_settings', ['group' => 'nope'], 'Unknown group');
    err_call('editor', 'get_seo_settings', [], 'manage_options');
    err_call('editor', 'set_seo_settings', ['changes' => ['enable_xml_sitemap' => false], 'dry_run' => true], 'manage_options');
});

it61('yoast.settings_change_every_group_and_restore', function () {
    $keep = it61_keep();
    $page = builder_page(['name' => 'tegelzetter-' . dechex(mt_rand(65536, 1048575))]);
    try {
        $start = ok_call('admin', 'get_seo_settings')->data;
        $startValues = it_seo_settings_values($start);
        // Without a name and a logo Yoast prints no Organization: the tools say so.
        has(implode(' ', ok_call('admin', 'get_site_seo')->data['warnings'] ?? []), 'organization logo');
        eq('warn', array_column(ok_call('admin', 'audit_site_seo')->data['checks'], null, 'id')['organization_schema']['status'] ?? null);
        eq(200, it_http('GET', '/sitemap_index.xml')->status, 'Yoast serves its sitemap index before the change');
        has(it_anon((string) get_permalink($page))->raw, "rel='shortlink'", 'WordPress prints a shortlink before the change');

        $logo = it61_image();
        $changes = [
            'enable_xml_sitemap' => false,                                  // site_features
            'enable_cornerstone_content' => false,
            'website_name' => 'Voorbeeld Tegelwerken',                      // site_basics
            'separator' => 'sc-pipe',
            'company_name' => 'Voorbeeld Tegelwerken BV',                   // site_representation
            'company_logo_id' => $logo,
            'org-phone' => '+31 40 123 45 67',
            'twitter_site' => 'https://x.com/voorbeeld',
            'other_social_urls' => ['https://instagram.com/voorbeeld', 'https://linkedin.com/company/voorbeeld'],
            'googleverify' => 'abcDEF123_-xyz',                             // site_connections
            'title-home-wpseo' => 'Tegelwerken Eindhoven %%sep%% %%sitename%%', // homepage
            'title-page' => '%%title%% %%sep%% Tegelzetter %%sitename%%',   // content_types
            'schema-page-type-page' => 'ItemPage',
            'display-metabox-tax-post_tag' => false,                        // taxonomies
            'disable-author' => true,                                       // archives
            'title-404-wpseo' => 'Niet gevonden %%sep%% %%sitename%%',
            'rssafter' => 'Bron: %%POSTLINK%% op %%BLOGLINK%%.',            // rss
            'breadcrumbs-home' => 'Start',                                  // breadcrumbs
            'breadcrumbs-boldlast' => true,
            'post_types-post-maintax' => 'category',
            'remove_shortlinks' => true,                                    // crawl_optimization
            'deny_search_crawling' => true,
            'search_character_limit' => 40,
            'llms_txt_selection_mode' => 'manual',                          // llms_txt
        ];
        $groupsTouched = [];
        foreach ($start['values'] as $group => $settings) {
            if (array_intersect_key($changes, $settings) !== []) {
                $groupsTouched[] = $group;
            }
        }
        eq(array_keys($start['groups']), $groupsTouched, 'the test changes a setting in every group');

        // dry run: reports, changes nothing
        $dry = ok_call('admin', 'set_seo_settings', ['changes' => $changes, 'dry_run' => true])->data;
        eq(true, $dry['dry_run']);
        $will = array_keys($dry['will_change']);
        sort($will);
        $names = array_keys($changes);
        sort($names);
        eq($names, $will);
        eq($start['state_hash'], $dry['state_hash']);
        eq($start['state_hash'], ok_call('admin', 'get_seo_settings')->data['state_hash'], 'a dry run changes nothing');

        err_call('admin', 'set_seo_settings', ['changes' => $changes], 'expected_state_hash');
        err_call('admin', 'set_seo_settings', ['changes' => $changes, 'expected_state_hash' => 'deadbeefdeadbeef'], 'changed since you read them');

        $set = ok_call('admin', 'set_seo_settings', ['changes' => $changes, 'expected_state_hash' => $start['state_hash']]);
        $d = $set->data;
        foreach (array_keys($changes) as $key) {
            eq(true, $d['verified'][$key] ?? null, "$key verified: " . json_encode($d['not_stored']));
        }
        eq([], (array) $d['not_stored']);
        eq([], (array) $d['failed']);
        eq(0, $d['snapshot_index']);

        // Yoast's own options hold the values.
        $o = it61_options();
        eq(false, $o['enable_xml_sitemap']);
        eq('Voorbeeld Tegelwerken', $o['website_name']);
        eq('sc-pipe', $o['separator']);
        eq('Voorbeeld Tegelwerken BV', $o['company_name']);
        eq('voorbeeld', $o['twitter_site'], 'Yoast stores the X account name');
        eq(['https://instagram.com/voorbeeld', 'https://linkedin.com/company/voorbeeld'], array_values($o['other_social_urls']));
        eq('abcDEF123_-xyz', $o['googleverify']);
        eq('ItemPage', $o['schema-page-type-page']);
        eq(true, $o['disable-author']);
        eq('category', $o['post_types-post-maintax']);
        eq(true, $o['remove_shortlinks']);
        eq(40, $o['search_character_limit']);
        eq('manual', $o['llms_txt_selection_mode']);

        // And Yoast acts on them on the front end.
        $front = it_anon((string) get_permalink($page));
        eq('Binnenkort | Tegelzetter Divi5 MCP IT', it_seo_head($front->raw)['title'], 'title template and separator');
        has($front->raw, 'Voorbeeld Tegelwerken"', 'the website name in the schema (WebSite name)');
        lacks($front->raw, "rel='shortlink'", 'the shortlink is gone');
        has($front->raw, '"ItemPage"', 'the schema page type');
        $home = it_http('GET', '/');
        eq('abcDEF123_-xyz', it_seo_head($home->raw)['meta']['google-site-verification'] ?? null, 'the verification code on the home page');
        has(str_replace('\/', '/', $home->raw), 'https://instagram.com/voorbeeld', 'the social profile in the schema (sameAs)');
        eq(404, it_http('GET', '/sitemap_index.xml')->status, 'the sitemap is switched off');
        has(it_http('GET', '/robots.txt')->raw, 'Disallow: /?s=', 'robots.txt keeps crawlers away from the search results');

        // get_seo_settings shows the new values and what differs from the advice.
        $mid = ok_call('admin', 'get_seo_settings')->data;
        $midValues = it_seo_settings_values($mid);
        eq('https://instagram.com/voorbeeld', $midValues['other_social_urls'][0]);
        eq('voorbeeld', $midValues['twitter_site']);
        eq($d['state_hash'], $mid['state_hash']);
        ok(isset($mid['not_as_recommended']['enable_xml_sitemap']), 'sitemap off is listed as not recommended');
        eq(true, $mid['not_as_recommended']['enable_xml_sitemap']['recommended']);
        eq('set_seo_settings', $mid['snapshots'][0]['source']);
        eq('yoast', $mid['snapshots'][0]['seo_plugin']);
        $site = ok_call('admin', 'audit_site_seo')->data;
        ok(!isset(array_column($site['checks'], null, 'id')['organization_schema']), 'name and logo are set: no organization warning');
        $sm = array_column($site['checks'], null, 'id')['sitemap_enabled'];
        eq('fail', $sm['status']);
        has($sm['fix'], 'set_seo_settings');
        has($sm['fix'], 'enable_xml_sitemap');

        // restore
        $rdry = ok_call('admin', 'restore_seo_settings', ['index' => 0, 'dry_run' => true])->data;
        $will = array_keys($rdry['will_change']);
        sort($will);
        eq($names, $will, 'the restore puts back exactly what was changed');
        $r = ok_call('admin', 'restore_seo_settings', ['index' => 0, 'expected_state_hash' => $mid['state_hash']])->data;
        foreach (array_keys($changes) as $key) {
            eq(true, $r['verified'][$key] ?? null, "$key restored: " . json_encode($r['not_stored']));
        }
        $end = ok_call('admin', 'get_seo_settings')->data;
        eq($startValues, it_seo_settings_values($end), 'every setting is back');
        eq($start['state_hash'], $end['state_hash']);
        eq(200, it_http('GET', '/sitemap_index.xml')->status, 'the sitemap is back');
        $front = it_anon((string) get_permalink($page));
        has($front->raw, "rel='shortlink'", 'the shortlink is back');
        lacks(it_http('GET', '/robots.txt')->raw, 'Disallow: /?s=');
        err_call('admin', 'restore_seo_settings', ['index' => 99, 'dry_run' => true], 'No snapshot 99');
    } finally {
        it61_reset($keep);
    }
});

it61('yoast.settings_validation_and_refusals', function () {
    $keep = it61_keep();
    try {
        $hash = ok_call('admin', 'get_seo_settings')->data['state_hash'];
        $try = function (array $changes, string $needle, array $more = []) use ($hash) {
            return err_call('admin', 'set_seo_settings', ['changes' => $changes, 'expected_state_hash' => $hash] + $more, $needle);
        };
        $e = $try(['enable_xml_sitemaps' => false], 'Unknown setting');
        has($e->text, 'did you mean "enable_xml_sitemap"');
        // Secrets, account connections, internal state and Premium settings are not in the list.
        foreach (['index_now_key', 'myyoast-oauth', 'semrush_tokens', 'tracking', 'version', 'enable_index_now', 'social-title-page', 'blogdescription', 'deny_gptbot_crawling'] as $key) {
            $try([$key => 'x'], 'Unknown setting');
        }
        $try(['enable_xml_sitemap' => 'nee'], 'true or false');
        $try(['separator' => 'sc-nope'], 'must be one of');
        $try(['search_character_limit' => 0], 'between 1 and 500');
        $try(['facebook_site' => 'facebook.com/voorbeeld'], 'full http');
        $try(['other_social_urls' => 'https://instagram.com/x'], 'must be a list');
        $try(['googleverify' => '<meta name="google-site-verification" content="abc" />'], 'verification code');
        $try(['company_logo_id' => 99999999], 'not an image');
        $try(['about_us_page' => 99999999], 'not a published page');
        $try(['website_name' => str_repeat('x', 201)], 'too long');
        err_call('admin', 'set_seo_settings', ['changes' => []], 'Pass "changes"');
        err_call('admin', 'set_seo_settings', ['changes' => ['enable_xml_sitemap' => false], 'expected_state_hash' => $hash, 'force' => true], 'Unknown argument');
        // Hiding content from search needs an explicit confirmation.
        $dry = ok_call('admin', 'set_seo_settings', ['changes' => ['noindex-page' => true], 'dry_run' => true])->data;
        has($dry['needs_confirmation'], 'confirm_hides_from_search');
        has(implode(' ', $dry['warnings']), 'noindex-page');
        $try(['noindex-page' => true], 'confirm_hides_from_search');
        eq($hash, ok_call('admin', 'get_seo_settings')->data['state_hash'], 'the refused calls changed nothing');
        wp_cache_delete('divi5_mcp_seo_settings_snapshots', 'options');
        eq($keep['divi5_mcp_seo_settings_snapshots'], get_option('divi5_mcp_seo_settings_snapshots'), 'no snapshot for a refused call');

        // With the confirmation it is stored, and Yoast prints noindex on a page.
        $page = builder_page(['name' => 'verborgen-' . dechex(mt_rand(65536, 1048575))]);
        $d = ok_call('admin', 'set_seo_settings', ['changes' => ['noindex-page' => true], 'expected_state_hash' => $hash, 'confirm_hides_from_search' => true])->data;
        eq(true, $d['verified']['noindex-page']);
        has((string) (it_seo_head(it_anon((string) get_permalink($page))->raw)['meta']['robots'] ?? ''), 'noindex');
        // set_seo with nofollow on such a page keeps it hidden: the post type default is made explicit.
        $s = ok_call('admin', 'set_seo', ['post_id' => $page, 'nofollow' => true])->data;
        eq(true, $s['fields']['noindex'], 'the default (noindex) was made explicit, not flipped');
        $r = ok_call('admin', 'restore_seo_settings', ['index' => 0, 'expected_state_hash' => $d['state_hash']])->data;
        eq(true, $r['verified']['noindex-page']);

        // A value Yoast's own validation rejects is reported, not claimed.
        $h2 = ok_call('admin', 'get_seo_settings')->data['state_hash'];
        $bad = ok_call('admin', 'set_seo_settings', ['changes' => ['msverify' => 'zzz-not-hexadecimal'], 'expected_state_hash' => $h2])->data;
        eq(false, $bad['verified']['msverify']);
        has($bad['not_stored']['msverify']['hint'], 'Yoast SEO did not keep this value');
        eq('', it61_options()['msverify']);

        // An image setting takes a media ID; Yoast gets the URL next to it.
        $img = it61_image();
        $h3 = ok_call('admin', 'get_seo_settings')->data['state_hash'];
        $logo = ok_call('admin', 'set_seo_settings', ['changes' => ['company_logo_id' => $img, 'og_default_image_id' => $img], 'expected_state_hash' => $h3])->data;
        eq(true, $logo['verified']['company_logo_id']);
        eq(true, $logo['verified']['og_default_image_id']);
        $o = it61_options();
        eq(wp_get_attachment_url($img), $o['company_logo']);
        eq(wp_get_attachment_url($img), $o['og_default_image']);
        eq(wp_get_attachment_url($img), ok_call('admin', 'get_site_seo')->data['organization_logo_url'], 'get_site_seo sees the same logo');
    } finally {
        it61_reset($keep);
    }
});

/** A small real PNG in the media library. */
function it61_image(): int
{
    $upload = wp_upload_dir();
    $file = trailingslashit($upload['path']) . 'it61-logo-' . dechex(mt_rand(65536, 1048575)) . '.png';
    file_put_contents($file, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
    $id = wp_insert_attachment(['post_mime_type' => 'image/png', 'post_title' => 'it61 logo', 'post_status' => 'inherit'], $file);
    update_post_meta($id, '_wp_attachment_metadata', ['width' => 1, 'height' => 1, 'file' => _wp_relative_upload_path($file)]);
    return (int) $id;
}
