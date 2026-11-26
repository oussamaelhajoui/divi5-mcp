<?php
// Integrations: cache purge, local business SEO, site-wide SEO (+ performance and translations, added further down).
// Needs mu-plugins/fake-integrations.php (fake SiteGround functions, PageSpeed answer, fake TranslatePress).

function it_sg_calls(): array
{
    wp_cache_delete('it_sg_calls', 'options');
    wp_cache_delete('alloptions', 'options');
    wp_cache_delete('notoptions', 'options');
    $c = get_option('it_sg_calls', []);
    return is_array($c) ? $c : [];
}

function it_jsonld_nodes(string $html, string $class): array
{
    $nodes = [];
    if (preg_match_all('#<script type="application/ld\+json" class="' . preg_quote($class, '#') . '">(.*?)</script>#s', $html, $m)) {
        foreach ($m[1] as $json) {
            $d = json_decode($json, true);
            if (is_array($d)) {
                $nodes[] = $d;
            }
        }
    }
    return $nodes;
}

function it_business_args(array $extra = []): array
{
    return $extra + [
        'name' => 'Voorbeeld Tegelwerken', 'type' => 'HomeAndConstructionBusiness', 'street' => 'Dorpsstraat 1',
        'postal_code' => '5611 AA', 'city' => 'Eindhoven', 'region' => 'Noord-Brabant', 'country' => 'NL',
        'phone' => '+31 40 123 45 67', 'email' => 'info@example.test', 'geo' => ['lat' => 51.44, 'lng' => 5.47],
        'opening_hours' => [['days' => ['Monday', 'Tuesday'], 'opens' => '08:00', 'closes' => '17:00']],
        'area_served' => ['Eindhoven'], 'price_range' => 'EUR', 'same_as' => ['https://facebook.com/voorbeeld'],
    ];
}

function it_reset_business(): void
{
    delete_option('divi5_mcp_local_business');
    delete_option('divi5_mcp_local_business_history');
    delete_option('divi5_mcp_local_business_scope');
    delete_option('divi5_mcp_site_seo_history');
}

// ------------------------------------------------------------------------------------------------ cache

scenario('integ.cache_status_and_purge', function () {
    update_option('siteground_optimizer_enable_cache', 1);
    delete_option('it_sg_calls');
    try {
        $st = ok_call('author', 'get_cache_status')->data;
        eq(true, $st['siteground_speed_optimizer']['present']);
        eq(true, $st['siteground_speed_optimizer']['features_enabled']['dynamic_cache']);
        eq(false, $st['siteground_speed_optimizer']['features_enabled']['file_cache']);
        ok(is_bool($st['object_cache_dropin']), 'object cache is a boolean');
        eq(false, $st['divi_static_css']['static_css_clear_available']);

        $id = builder_page();
        $link = get_permalink($id);
        $p = ok_call('admin', 'purge_cache', ['post_id' => $id])->data;
        in_list('siteground_speed_optimizer', $p['requested']);
        in_list('wordpress_post_cache', $p['purged']);
        in_list('divi_static_css', $p['unavailable']);
        eq($link, $p['url']);
        $calls = it_sg_calls();
        eq([['fn' => 'purge_cache', 'arg' => $link]], $calls, 'SiteGround got exactly the page URL');

        // url form, same site only
        ok_call('admin', 'purge_cache', ['url' => $link]);
        err_call('admin', 'purge_cache', ['url' => 'https://evil.example/'], 'on this site');
        err_call('admin', 'purge_cache', ['url' => 'https://user@' . parse_url(home_url('/'), PHP_URL_HOST) . '/'], 'on this site');
        err_call('admin', 'purge_cache', [], 'exactly one');
        err_call('admin', 'purge_cache', ['post_id' => $id, 'everything' => true], 'exactly one');

        // capabilities
        err_call('author', 'purge_cache', ['post_id' => $id], 'may not edit');
        err_call('editor', 'purge_cache', ['everything' => true], 'manage_options');
        err_call('editor', 'purge_cache', ['url' => home_url('/')], 'manage_options');
        delete_option('it_sg_calls');
        $all = ok_call('admin', 'purge_cache', ['everything' => true])->data;
        in_list('siteground_speed_optimizer', $all['requested']);
        eq([['fn' => 'purge_everything', 'arg' => null]], it_sg_calls());

        // layers that are not there are reported as unavailable, not as purged
        update_option('it_fake_sg', 'off');
        $off = ok_call('admin', 'purge_cache', ['post_id' => $id])->data;
        in_list('siteground_speed_optimizer', $off['unavailable']);
        not_in_list('siteground_speed_optimizer', $off['purged']);
        eq(false, ok_call('admin', 'get_cache_status')->data['siteground_speed_optimizer']['present']);
        delete_option('it_fake_sg');
    } finally {
        delete_option('it_fake_sg');
        delete_option('siteground_optimizer_enable_cache');
        delete_option('it_sg_calls');
    }
});

scenario('integ.cache_auto_purge_and_preview_bypass', function () {
    delete_option('it_sg_calls');
    update_option('siteground_optimizer_enable_cache', 1);
    try {
        $id = builder_page();
        $link = get_permalink($id);
        ok_call('admin', 'set_page_meta', ['post_id' => $id, 'title' => 'Titel na wijziging']);
        $urls = array_column(it_sg_calls(), 'arg');
        in_list($link, $urls, 'a page write through the MCP route purges the page URL');

        // A save outside the MCP route (here: this runner process) is not purged by this plugin.
        delete_option('it_sg_calls');
        wp_update_post(['ID' => $id, 'post_title' => 'Buiten MCP']);
        eq([], it_sg_calls(), 'writes outside the MCP route are left to SiteGround');

        // The preview parameter is handed to SiteGround as a cache bypass parameter.
        $params = apply_filters('sgo_bypass_query_params', []);
        in_list(\Divi5Mcp\Wp\PreviewLink::QUERY_VAR, $params);
    } finally {
        delete_option('siteground_optimizer_enable_cache');
        delete_option('it_sg_calls');
    }
});

// ------------------------------------------------------------------------------------------------ local business

scenario('integ.business_profile_and_standalone_jsonld', function () {
    it_reset_business();
    try {
        err_call('editor', 'set_business_profile', it_business_args(), 'manage_options');
        err_call('admin', 'set_business_profile', ['phone' => '+31 40 123 45 67'], 'name');
        err_call('admin', 'set_business_profile', it_business_args(['type' => 'Spaceship']), 'type');
        err_call('admin', 'set_business_profile', it_business_args(['country' => 'Nederland']), 'alpha-2');
        err_call('admin', 'set_business_profile', it_business_args(['geo' => ['lat' => 95, 'lng' => 5]]), 'out of range');
        err_call('admin', 'set_business_profile', it_business_args(['opening_hours' => [['days' => ['Funday'], 'opens' => '08:00', 'closes' => '17:00']]]), 'day names');
        eq(false, ok_call('admin', 'get_business_profile')->data['configured'], 'refused calls stored nothing');

        $set = ok_call('admin', 'set_business_profile', it_business_args())->data;
        eq(true, $set['saved']);
        eq(true, $set['verified']);
        eq([], $set['missing_for_complete']);
        $get = ok_call('author', 'get_business_profile')->data;
        eq('Voorbeeld Tegelwerken', $get['profile']['name']);
        eq('HomeAndConstructionBusiness', $get['schema_node']['@type']);

        // All in One SEO is absent in this phase: the plugin prints its own script, once, on the front page only.
        $home = it_http('GET', '/', null, []);
        eq(200, $home->status);
        $nodes = it_jsonld_nodes($home->raw, 'divi5-mcp-schema');
        eq(1, count($nodes), 'one JSON-LD script on the front page');
        $n = $nodes[0];
        eq('https://schema.org', $n['@context']);
        eq('HomeAndConstructionBusiness', $n['@type']);
        eq('PostalAddress', $n['address']['@type']);
        eq('5611 AA', $n['address']['postalCode']);
        eq('GeoCoordinates', $n['geo']['@type']);
        eq('OpeningHoursSpecification', $n['openingHoursSpecification'][0]['@type']);
        eq(['Monday', 'Tuesday'], $n['openingHoursSpecification'][0]['dayOfWeek']);
        ok(substr($n['@id'], -14) === '#localbusiness', '@id is stable');

        $page = builder_page();
        $pageHtml = it_http('GET', it_path(get_permalink($page)), null, [])->raw;
        eq(0, count(it_jsonld_nodes($pageHtml, 'divi5-mcp-schema')), 'not on other pages by default');
        ok_call('admin', 'set_business_profile', ['pages' => 'all']);
        $pageHtml = it_http('GET', it_path(get_permalink($page)), null, [])->raw;
        eq(1, count(it_jsonld_nodes($pageHtml, 'divi5-mcp-schema')), 'pages: all');

        // snapshot and restore
        ok_call('admin', 'set_business_profile', ['name' => 'Nieuwe Naam']);
        $hist = ok_call('admin', 'get_business_profile')->data['history'];
        ok(count($hist) >= 2, 'history keeps earlier states');
        ok_call('admin', 'restore_business_profile', ['index' => 0]);
        eq('Voorbeeld Tegelwerken', ok_call('admin', 'get_business_profile')->data['profile']['name']);
        err_call('admin', 'restore_business_profile', ['index' => 99], 'no history entry');
        err_call('editor', 'restore_business_profile', ['index' => 0], 'manage_options');
        // clearing a field
        ok_call('admin', 'set_business_profile', ['email' => '']);
        ok(!isset(ok_call('admin', 'get_business_profile')->data['profile']['email']), 'empty string clears');
    } finally {
        it_reset_business();
    }
});

scenario('integ.site_audit_without_aioseo', function () {
    it_reset_business();
    $blog = get_option('blog_public');
    try {
        $a = ok_call('admin', 'audit_site_seo')->data;
        $m = [];
        foreach ($a['checks'] as $c) {
            foreach (['id', 'status', 'message', 'fix'] as $k) {
                ok(array_key_exists($k, $c), "check has $k");
            }
            $m[$c['id']] = $c;
        }
        eq('fail', $m['business_profile_exists']['status']);
        has($m['business_profile_exists']['fix'], 'set_business_profile');
        eq('skipped', $m['front_title_set']['status'], 'needs All in One SEO');
        eq('pass', $m['indexing_allowed']['status']);
        update_option('blog_public', 0);
        $b = ok_call('admin', 'audit_site_seo')->data;
        $mb = array_column($b['checks'], null, 'id');
        eq('fail', $mb['indexing_allowed']['status']);
        ok_call('admin', 'set_business_profile', it_business_args());
        $c = array_column(ok_call('admin', 'audit_site_seo')->data['checks'], null, 'id');
        eq('pass', $c['business_profile_exists']['status']);
        eq('pass', $c['business_profile_complete']['status']);
        eq('pass', $c['schema_output']['status'], 'the schema hook is registered (FeatureBoot)');
        in_list($c['nap_consistency']['status'], ['skipped', 'warn', 'pass']);
        err_call('admin', 'get_site_seo', [], 'not active');
        err_call('admin', 'set_site_seo', ['home_title' => 'Een titel'], 'not active');
    } finally {
        update_option('blog_public', $blog);
        it_reset_business();
    }
});

scenario('aioseo.integ.business_node_in_aioseo_graph', function () {
    it_reset_business();
    try {
        ok_call('admin', 'set_business_profile', it_business_args());
        $home = it_http('GET', '/', null, [])->raw;
        eq(0, count(it_jsonld_nodes($home, 'divi5-mcp-schema')), 'no second script next to All in One SEO');
        $graphs = it_jsonld_nodes($home, 'aioseo-schema');
        ok(count($graphs) === 1, 'All in One SEO prints its schema once, got ' . count($graphs));
        $local = array_values(array_filter($graphs[0]['@graph'], function ($n) {
            return isset($n['@id']) && substr($n['@id'], -14) === '#localbusiness';
        }));
        eq(1, count($local), 'the LocalBusiness node appears exactly once');
        eq('HomeAndConstructionBusiness', $local[0]['@type']);
        eq('Eindhoven', $local[0]['address']['addressLocality']);
        $types = array_map(function ($n) { return json_encode($n['@type']); }, $graphs[0]['@graph']);
        echo '         (info) graph node types: ' . implode(',', $types) . '; parentOrganization=' . json_encode($local[0]['parentOrganization'] ?? null) . "\n";

        $page = builder_page();
        $pageHtml = it_http('GET', it_path(get_permalink($page)), null, [])->raw;
        $pg = it_jsonld_nodes($pageHtml, 'aioseo-schema');
        $count = 0;
        foreach ($pg as $g) {
            foreach ($g['@graph'] as $n) {
                if (isset($n['@id']) && substr($n['@id'], -14) === '#localbusiness') {
                    $count++;
                }
            }
        }
        eq(0, $count, 'front page only by default');
    } finally {
        it_reset_business();
    }
});

scenario('aioseo.integ.site_seo_roundtrip', function () {
    it_reset_business();
    $keep = get_option('aioseo_options');
    try {
        $g = ok_call('admin', 'get_site_seo')->data;
        eq(true, $g['aioseo_active']);
        foreach (['home_title', 'home_description', 'organization_name', 'social_profiles', 'sitemap_enabled', 'chains'] as $k) {
            ok(array_key_exists($k, $g), "get_site_seo has $k");
        }
        $set = ok_call('admin', 'set_site_seo', [
            'organization_name' => 'Voorbeeld Tegelwerken BV',
            'social_profiles' => ['facebook' => 'https://facebook.com/voorbeeld', 'instagram' => 'https://instagram.com/voorbeeld'],
            'home_title' => 'Tegelwerken Eindhoven | Voorbeeld',
            'home_description' => 'Vakkundige tegelwerken in Eindhoven en omgeving. Vraag een vrijblijvende offerte aan.',
        ]);
        $d = $set->data;
        echo '         (info) set_site_seo saved=' . json_encode($d['saved']) . ' verified=' . json_encode($d['verified']) . ' not_verified=' . json_encode($d['not_verified']) . "\n";
        ok(count($d['saved']) >= 1, 'something was stored');
        in_list('organization_name', $d['saved']);
        $after = ok_call('admin', 'get_site_seo')->data;
        eq('Voorbeeld Tegelwerken BV', $after['organization_name']);
        eq('https://facebook.com/voorbeeld', $after['social_profiles']['facebook']);
        eq('Tegelwerken Eindhoven | Voorbeeld', $after['home_title']);
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('aioseo_options', 'options');
        $stored = json_decode((string) get_option('aioseo_options'), true);
        eq('Voorbeeld Tegelwerken BV', $stored['searchAppearance']['global']['schema']['organizationName'], 'the stored All in One SEO option');
        eq('pass', array_column(ok_call('admin', 'audit_site_seo')->data['checks'], null, 'id')['front_title_set']['status'], 'front_title_set after set_site_seo');

        // validation and rights
        err_call('admin', 'set_site_seo', [], 'Nothing to change');
        err_call('admin', 'set_site_seo', ['social_profiles' => ['myface' => 'https://x.test']], 'Unknown social');
        err_call('admin', 'set_site_seo', ['social_profiles' => ['facebook' => 'nope']], 'http');
        err_call('admin', 'set_site_seo', ['organization_logo_id' => 99999999], 'not an image');
        err_call('editor', 'set_site_seo', ['home_title' => 'Door redacteur'], 'manage_options');
        eq('Voorbeeld Tegelwerken BV', ok_call('admin', 'get_site_seo')->data['organization_name'], 'refused calls changed nothing');

        // restore the touched fields
        $r = ok_call('admin', 'restore_site_seo', ['index' => 0])->data;
        eq(0, $r['restored_index']);
        $back = ok_call('admin', 'get_site_seo')->data;
        ok($back['organization_name'] !== 'Voorbeeld Tegelwerken BV', 'organization name was restored');
        err_call('admin', 'restore_site_seo', ['index' => 99], 'no history entry');
    } finally {
        if ($keep !== false) {
            update_option('aioseo_options', $keep);
        }
        it_reset_business();
    }
});

// ------------------------------------------------------------------------------------------------ performance

scenario('integ.performance_measure_and_hints', function () {
    delete_option('divi5_mcp_performance');
    delete_option('it_psi_last');
    delete_option('it_psi_mode');
    $secret = 'AIzaSyTEST0123456789abcdefghijklmnop';
    try {
        $draft = builder_page(['status' => 'draft']);
        $h = ok_call('admin', 'get_performance_hints', ['post_id' => $draft])->data;
        foreach (['module_count', 'image_count', 'images_missing_dimensions', 'font_families', 'video_module_count', 'animation_count', 'likely_above_the_fold_image', 'hints'] as $k) {
            ok(array_key_exists($k, $h), "get_performance_hints has $k");
        }
        ok($h['module_count'] > 3, 'modules counted on the real page');
        err_call('author', 'get_performance_hints', ['post_id' => $draft], 'may not edit');
        err_call('admin', 'measure_performance', ['post_id' => $draft], 'drafts');

        $id = builder_page();
        $m = ok_call('admin', 'measure_performance', ['post_id' => $id])->data;
        eq(62, $m['score']);
        eq(4300, $m['metrics']['lcp_ms']);
        eq(0.085, $m['metrics']['cls']);
        eq(410, $m['metrics']['tbt_ms']);
        eq('modern-image-formats', $m['opportunities'][0]['id']);
        eq(true, $m['opportunities'][0]['can_fix_with_mcp']);
        eq(false, $m['used_api_key']);
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
        wp_cache_delete('it_psi_last', 'options');
        $last = get_option('it_psi_last');
        eq('mobile', $last['strategy']);
        eq(60, $last['timeout']);
        eq(get_permalink($id), $last['target']);
        eq(false, $last['has_key']);
        eq('desktop', (function () use ($id) { ok_call('admin', 'measure_performance', ['post_id' => $id, 'strategy' => 'desktop']); wp_cache_delete('alloptions', 'options'); wp_cache_delete('notoptions', 'options'); wp_cache_delete('it_psi_last', 'options'); return get_option('it_psi_last')['strategy']; })());
        ok_call('admin', 'measure_performance', ['url' => get_permalink($id)]);
        err_call('admin', 'measure_performance', ['url' => 'https://evil.example/'], 'on this site');
        err_call('admin', 'measure_performance', ['post_id' => $id, 'strategy' => 'tablet'], 'strategy');
        err_call('admin', 'measure_performance', ['post_id' => $id, 'url' => get_permalink($id)], 'exactly one');
        err_call('author', 'measure_performance', ['post_id' => $id], 'may not edit');

        // API key: write-only
        err_call('editor', 'set_performance_settings', ['psi_api_key' => $secret], 'manage_options');
        err_call('admin', 'set_performance_settings', ['psi_api_key' => 'short'], 'does not look');
        $set = ok_call('admin', 'set_performance_settings', ['psi_api_key' => $secret]);
        eq(['has_key' => true], $set->data);
        lacks($set->text, $secret);
        $m2 = ok_call('admin', 'measure_performance', ['post_id' => $id]);
        lacks($m2->text, $secret, 'the key is never in a measurement answer');
        eq(true, $m2->data['used_api_key']);
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('it_psi_last', 'options');
        eq(true, get_option('it_psi_last')['has_key'], 'the key was sent to Google');
        update_option('it_psi_mode', '429');
        $e = err_call('admin', 'measure_performance', ['post_id' => $id], '429');
        lacks($e->text, $secret);
        foreach (['get_performance_hints', 'get_cache_status', 'site_info'] as $tool) {
            lacks(call('admin', $tool, $tool === 'get_performance_hints' ? ['post_id' => $id] : [])->text, $secret, "$tool does not leak the key");
        }
        $off = ok_call('admin', 'set_performance_settings', ['psi_api_key' => '']);
        eq(['has_key' => false], $off->data);
    } finally {
        delete_option('divi5_mcp_performance');
        delete_option('it_psi_last');
        delete_option('it_psi_mode');
    }
});

// ------------------------------------------------------------------------------------------------ translations

function it_trp_table(): string
{
    return it_wpdb()->prefix . 'trp_dictionary_en_us_nl_nl';
}

function it_trp_row(string $original): array
{
    $db = it_wpdb();
    $row = $db->get_row($db->prepare('SELECT * FROM `' . it_trp_table() . '` WHERE BINARY original = %s', $original), ARRAY_A);
    return is_array($row) ? $row : [];
}

scenario('integ.translations_experimental', function () {
    $db = it_wpdb();
    $table = it_trp_table();
    $db->query("CREATE TABLE IF NOT EXISTS `$table` (id bigint(20) NOT NULL AUTO_INCREMENT, original longtext NOT NULL, translated longtext, status int(20) DEFAULT 0, block_type int(20) DEFAULT 0, original_id bigint(20) DEFAULT NULL, PRIMARY KEY (id)) DEFAULT CHARSET=utf8mb4");
    $db->query("TRUNCATE TABLE `$table`");
    delete_option('divi5_mcp_translations_history');
    delete_option('it_sg_calls');
    delete_option('it_trp_invalidations');
    delete_option('it_trp_probe_count');
    update_option('siteground_optimizer_enable_cache', 1);
    try {
        // TranslatePress absent: no translation tools at all.
        foreach (['list_languages', 'get_translation_status', 'set_translations', 'restore_translations'] as $t) {
            not_in_list($t, tool_names('admin'), "$t is hidden without TranslatePress");
        }
        err_call('admin', 'list_languages', [], 'unknown');

        update_option('it_fake_trp', 'on');
        update_option('trp_settings', ['default-language' => 'en_US', 'translation-languages' => ['en_US', 'nl_NL'], 'publish-languages' => ['en_US', 'nl_NL'], 'url-slugs' => ['en_US' => 'en', 'nl_NL' => 'nl']]);
        foreach (['list_languages', 'get_translation_status', 'set_translations', 'restore_translations'] as $t) {
            in_list($t, tool_names('admin'), "$t appears with TranslatePress");
        }

        $l = ok_call('admin', 'list_languages')->data;
        eq('en_US', $l['default_language']);
        eq(2, count($l['languages']));
        eq('nl', $l['languages'][1]['slug']);
        eq(false, $l['seo_pack_active']);
        has($l['translated_slugs_and_seo_meta'], 'unavailable');
        has($l['note'], 'Experimental');
        err_call('editor', 'list_languages', [], 'translating');

        $draft = make_post(['content' => divi_content(['<h2>Welkom</h2><p>Eerste alinea.</p>']), 'meta' => builder_meta(), 'status' => 'draft']);
        err_call('admin', 'get_translation_status', ['post_id' => $draft, 'language' => 'nl'], 'published');

        $id = make_post(['content' => divi_content(['<h2>Welkom bij ons</h2><p>Eerste alinea van de pagina.</p>']), 'meta' => builder_meta(), 'status' => 'publish', 'name' => 'vertaalpagina', 'title' => 'Vertaalpagina']);
        err_call('admin', 'get_translation_status', ['post_id' => $id, 'language' => 'fr'], 'not a translation language');
        err_call('admin', 'get_translation_status', ['post_id' => $id, 'language' => 'en_US'], 'not a translation language');
        err_call('editor', 'get_translation_status', ['post_id' => $id, 'language' => 'nl'], 'translating');
        err_call('author', 'set_translations', ['post_id' => $id, 'language' => 'nl', 'translations' => [['original' => 'x', 'translated' => 'y']], 'expected_strings_hash' => 'x'], 'translating');

        // A machine translation made earlier shows as such.
        $db->insert($table, ['original' => 'Eerste alinea van de pagina.', 'translated' => 'First paragraph (auto)', 'status' => 1, 'block_type' => 0]);

        $s = ok_call('admin', 'get_translation_status', ['post_id' => $id, 'language' => 'nl'])->data;
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
        wp_cache_delete('it_trp_probe_count', 'options');
        eq(1, (int) get_option('it_trp_probe_count'), 'ONE loopback request registered the strings');
        eq('nl_NL', $s['language']);
        eq('translatepress_render', $s['source'], 'the strings come from the (fake) TranslatePress render pass');
        $byOriginal = array_column($s['strings'], null, 'original');
        ok(isset($byOriginal['Welkom bij ons']), 'heading registered and matched: ' . json_encode(array_keys($byOriginal)));
        eq('untranslated', $byOriginal['Welkom bij ons']['status']);
        eq('machine', $byOriginal['Eerste alinea van de pagina.']['status']);
        ok(preg_match('/^[0-9a-f]{16}$/', $s['strings_hash']) === 1, 'strings_hash');
        has($s['notes'][0], 'Experimental');
        $hash = $s['strings_hash'];

        // Fail safe: wrong hash, unknown original, invalid input: nothing is written.
        $pair = ['original' => 'Welkom bij ons', 'translated' => 'Welcome to us'];
        err_call('admin', 'set_translations', ['post_id' => $id, 'language' => 'nl', 'translations' => [$pair], 'expected_strings_hash' => 'deadbeefdeadbeef'], 'changed since');
        err_call('admin', 'set_translations', ['post_id' => $id, 'language' => 'nl', 'translations' => [$pair, ['original' => 'Welkom bij Ons', 'translated' => 'x']], 'expected_strings_hash' => $hash], 'not strings of this page');
        err_call('admin', 'set_translations', ['post_id' => $id, 'language' => 'nl', 'translations' => [['original' => 'Welkom bij ons', 'translated' => '  ']], 'expected_strings_hash' => $hash], 'empty');
        err_call('admin', 'set_translations', ['post_id' => $id, 'language' => 'nl', 'translations' => [], 'expected_strings_hash' => $hash], 'non-empty');
        err_call('admin', 'set_translations', ['post_id' => $id, 'language' => 'nl', 'translations' => [$pair]], 'expected_strings_hash');
        eq('0', (string) it_trp_row('Welkom bij ons')['status'], 'refused calls wrote nothing');
        eq('', (string) it_trp_row('Welkom bij ons')['translated']);

        // The real write.
        delete_option('it_sg_calls');
        $w = ok_call('admin', 'set_translations', ['post_id' => $id, 'language' => 'nl', 'translations' => [$pair, ['original' => 'Eerste alinea van de pagina.', 'translated' => 'First paragraph of the page.']], 'expected_strings_hash' => $hash])->data;
        eq(['Welkom bij ons', 'Eerste alinea van de pagina.'], $w['saved']);
        eq($w['saved'], $w['verified']);
        eq([], $w['not_verified']);
        eq('Welcome to us', it_trp_row('Welkom bij ons')['translated']);
        eq('2', (string) it_trp_row('Welkom bij ons')['status'], 'manual translation = status 2');
        eq('2', (string) it_trp_row('Eerste alinea van de pagina.')['status']);
        eq($hash, $w['strings_hash'], 'the strings_hash stays valid for the next batch (per-string concurrency, 0.11.0)');
        eq(['written' => 2, 'unchanged' => 0, 'conflict' => 0, 'failed' => 0], $w['counts']);
        eq('purged', $w['caches']['translatepress']);
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
        wp_cache_delete('it_trp_invalidations', 'options');
        ok((int) get_option('it_trp_invalidations') >= 1, 'TranslatePress cache invalidated');
        $urls = array_column(it_sg_calls(), 'arg');
        in_list(get_permalink($id), $urls, 'page cache purged for the original URL');
        in_list(home_url('/nl/vertaalpagina/'), $urls, 'page cache purged for the translated URL');

        // 0.11.0: the hash is checked per string. Sending the same pair again is "unchanged"; a string someone else
        // changed after the read is a conflict with its current value, and nothing is written for it.
        $same = ok_call('admin', 'set_translations', ['post_id' => $id, 'language' => 'nl', 'translations' => [$pair], 'expected_strings_hash' => $hash])->data;
        eq('unchanged', $same['results'][0]['result']);
        eq(null, $same['snapshot_index'], 'nothing written, no history entry');
        $db->update($table, ['translated' => 'Changed elsewhere', 'status' => 2], ['id' => (int) it_trp_row('Eerste alinea van de pagina.')['id']]);
        $c = ok_call('admin', 'set_translations', ['post_id' => $id, 'language' => 'nl', 'translations' => [['original' => 'Eerste alinea van de pagina.', 'translated' => 'Mine']], 'expected_strings_hash' => $hash])->data;
        eq('conflict', $c['results'][0]['result']);
        eq('Changed elsewhere', $c['results'][0]['current']['translated']);
        eq('Changed elsewhere', it_trp_row('Eerste alinea van de pagina.')['translated'], 'a conflict writes nothing');
        $db->update($table, ['translated' => 'First paragraph of the page.', 'status' => 2], ['id' => (int) it_trp_row('Eerste alinea van de pagina.')['id']]);
        $again = ok_call('admin', 'get_translation_status', ['post_id' => $id, 'language' => 'nl'])->data;
        eq('manual', array_column($again['strings'], null, 'original')['Welkom bij ons']['status']);

        // Restore index 0: back to untranslated / machine.
        $r = ok_call('admin', 'restore_translations', ['index' => 0])->data;
        eq(2, $r['restored']);
        eq(2, count($r['verified']));
        eq('', (string) it_trp_row('Welkom bij ons')['translated']);
        eq('0', (string) it_trp_row('Welkom bij ons')['status']);
        eq('First paragraph (auto)', it_trp_row('Eerste alinea van de pagina.')['translated']);
        eq('1', (string) it_trp_row('Eerste alinea van de pagina.')['status']);
        err_call('admin', 'restore_translations', ['index' => 99], 'no history entry');
        err_call('editor', 'restore_translations', ['index' => 0], 'translating');
        // the restore itself is undoable
        ok_call('admin', 'restore_translations', ['index' => 0]);
        eq('Welcome to us', it_trp_row('Welkom bij ons')['translated']);
    } finally {
        delete_option('it_fake_trp');
        delete_option('trp_settings');
        delete_option('divi5_mcp_translations_history');
        delete_option('it_trp_invalidations');
        delete_option('it_trp_probe_count');
        delete_option('siteground_optimizer_enable_cache');
        delete_option('it_sg_calls');
        $db->query("DROP TABLE IF EXISTS `$table`");
    }
});
