<?php
// Offerte Wizard, phase "offertewizard" (the real plugin): where the wizard is placed (find_offerte_wizard) and the
// audit on a clean and on a broken set-up (audit_offerte). Helpers it77_* are in 77-offerte.php.

/** @return string[] finding ids */
function it78_ids(array $audit): array
{
    return array_column($audit['findings'], 'id');
}

function it78_finding(array $audit, string $id): array
{
    foreach ($audit['findings'] as $finding) {
        if ($finding['id'] === $id) {
            return $finding;
        }
    }
    it_fail('audit_offerte has no finding "' . $id . '"; it has: ' . it_show(it78_ids($audit)));
    return [];
}

/** Removes every post of earlier scenarios that holds the wizard. */
function it78_clear_places(): void
{
    $db = it_wpdb();
    $ids = $db->get_col("SELECT ID FROM {$db->posts} WHERE post_type <> 'ow_aanvraag' AND (post_content LIKE '%offerte\\_wizard%' OR post_content LIKE '%data-offerte-wizard%')");
    foreach ($ids as $id) {
        wp_delete_post((int) $id, true);
    }
}

it77('offerte.find_wizard_on_pages', function () {
    it77_reset();
    it78_clear_places();
    $none = ok_call('admin', 'find_offerte_wizard')->data;
    eq(true, $none['active']);
    eq('offerte_wizard', $none['shortcode']);
    eq(['fullpage', 'mode', 'bouwplan'], array_keys($none['attributes']));
    eq(['0', '', 'aan'], array_column($none['attributes'], 'default'));
    eq([], $none['places']);
    eq(0, $none['published_places']);
    has($none['notes'][0], 'on no page yet');
    in_list('[offerte_wizard fullpage="1"]', array_column($none['snippets'], 'code'));
    not_in_list('find_offerte_wizard', tool_names('editor'), 'needs manage_options');

    // A plain published page with the shortcode: the plugin itself renders the wizard and loads its script there.
    $plain = make_post(['title' => 'IT78 Offerte', 'status' => 'publish', 'name' => 'it78-offerte', 'content' => '<p>Vraag een offerte aan.</p>[offerte_wizard mode="handmatig" bouwplan="uit"]']);
    $html = it_http('GET', '/it78-offerte/')->raw;
    has($html, '<offerte-wizard data-offerte-wizard', 'the plugin rendered the shortcode');
    has($html, 'data-mode="handmatig"');
    has($html, 'data-bouwplan="uit"');
    has($html, 'offerte-wizard/assets/wizard.js', 'and loaded its script');
    // A Divi 5 page: the shortcode sits inside block-comment JSON, with escaped quotes.
    $divi = make_post(['title' => 'IT78 Divi wizard', 'status' => 'publish', 'content' => divi_content(['[offerte_wizard fullpage="1" mode="ai"]'])]);
    has(content_of($divi), 'fullpage=\\"1\\"', 'the fixture really stores escaped quotes');
    ok(has_shortcode(content_of($divi), 'offerte_wizard'), 'WordPress (and so the plugin) sees the shortcode in the Divi content');
    // The draft the plugin's own "create a page" button makes.
    $draft = make_post(['title' => 'Offerte aanvragen (wizard)', 'status' => 'draft', 'content' => '[offerte_wizard fullpage="1"]']);
    // The bare element in a layout that is not a single page: no script unless load_everywhere is on.
    $layout = make_post(['title' => 'IT78 Header', 'type' => 'et_header_layout', 'status' => 'publish', 'content' => '<offerte-wizard data-offerte-wizard style="display:block" data-bouwplan="uit"></offerte-wizard>']);
    // Not a placement: the escaped shortcode in a text about it, and a stored request that quotes it.
    $text = make_post(['title' => 'IT78 Manual', 'status' => 'publish', 'content' => '<p>Type [[offerte_wizard]] in a module.</p>']);

    $found = ok_call('admin', 'find_offerte_wizard')->data;
    $byId = [];
    foreach ($found['places'] as $place) {
        $byId[$place['id']] = $place;
    }
    ok(isset($byId[$plain], $byId[$divi], $byId[$draft], $byId[$layout]), 'all four places are found: ' . it_show(array_keys($byId)));
    ok(!isset($byId[$text]), 'an escaped shortcode is not a placement');
    eq(3, $found['published_places']);
    eq(1, $found['other_places']);
    eq('publish', $byId[$plain]['status']);
    eq('page', $byId[$plain]['type']);
    has($byId[$plain]['url'], '/it78-offerte/');
    eq([['kind' => 'shortcode', 'attributes' => ['mode' => 'handmatig', 'bouwplan' => 'uit'], 'fullpage' => false, 'mode' => 'handmatig', 'floor_plan_upload' => false, 'unknown_attributes' => [], 'script_loads' => true]], $byId[$plain]['placements']);
    eq(['fullpage' => '1', 'mode' => 'ai'], $byId[$divi]['placements'][0]['attributes']);
    eq(true, $byId[$divi]['placements'][0]['fullpage']);
    eq('draft', $byId[$draft]['status']);
    eq(null, $byId[$draft]['url'], 'an unpublished page has no public address');
    eq('element', $byId[$layout]['placements'][0]['kind']);
    eq(false, $byId[$layout]['placements'][0]['script_loads']);
    eq(false, $byId[$layout]['placements'][0]['floor_plan_upload']);
    eq(false, $found['load_everywhere']);
    eq('auto', $found['site_default_mode']);
    ok(array_search($draft, array_keys($byId), true) === count($byId) - 1, 'published places come first');

    // The audit reads the same places: the layout's script does not load, and one placement asks for AI without a key.
    $audit = ok_call('admin', 'audit_offerte')->data;
    has(it78_finding($audit, 'wizard_script_not_loaded')['what'], 'IT78 Header');
    has(it78_finding($audit, 'placement_ai_without_key')['what'], 'IT78 Divi wizard');
    not_in_list('wizard_not_placed', it78_ids($audit));
    it77_set(['load_everywhere' => true]);
    $everywhere = ok_call('admin', 'find_offerte_wizard')->data;
    foreach ($everywhere['places'] as $place) {
        if ($place['id'] === $layout) {
            eq(true, $place['placements'][0]['script_loads'], 'with load_everywhere the element gets its script');
        }
    }
    not_in_list('wizard_script_not_loaded', it78_ids(ok_call('admin', 'audit_offerte')->data));
    foreach ([$plain, $divi, $draft, $layout, $text] as $id) {
        wp_delete_post($id, true);
    }
    it77_reset();
});

it77('offerte.audit_clean_and_broken', function () {
    it78_clear_places();
    it_site_code_reset();
    // Clean: a recipient, the real business name, the wizard on a published page, tracking off, clean-up scheduled.
    it77_reset(['recipient' => 'info@bedrijf-it78.test', 'brand_name' => 'Stukadoor IT78']);
    if (!wp_next_scheduled('ow_cleanup')) {
        wp_schedule_event(time() + 3600, 'daily', 'ow_cleanup');
    }
    $page = make_post(['title' => 'IT78 Offerte', 'status' => 'publish', 'content' => '[offerte_wizard]']);
    $clean = ok_call('admin', 'audit_offerte')->data;
    eq(true, $clean['active']);
    eq([], $clean['findings'], 'a clean set-up has no findings');
    eq('Nothing needs attention.', $clean['verdict']);
    eq(['problem' => 0, 'warning' => 0, 'info' => 0], $clean['counts']);
    eq(1, $clean['checked']['published_places']);
    eq('uit', $clean['checked']['tracking']);
    not_in_list('audit_offerte', tool_names('editor'), 'needs manage_options');

    // Broken: no recipient, placeholder name, price shown with example prices, AI without a key, wizard on no page,
    // tracking with personal data and nothing that reads the event, the clean-up gone, updates from elsewhere.
    wp_delete_post($page, true);
    wp_clear_scheduled_hook('ow_cleanup');
    it77_reset([
        'show_price' => 1, 'mode' => 'ai', 'tracking' => 'datalayer', 'tracking_pii' => 1,
        'update_url' => 'https://downloads.elsewhere.test/offerte-wizard.json?token=IT78SECRET',
    ]);
    $out = ok_call('admin', 'audit_offerte');
    $broken = $out->data;
    $ids = it78_ids($broken);
    foreach (['no_recipient', 'brand_name_default', 'price_shown_with_default_prices', 'ai_mode_without_key', 'wizard_not_placed', 'tracking_without_tag', 'personal_data_without_consent', 'cleanup_not_scheduled', 'update_url_changed'] as $id) {
        in_list($id, $ids);
        $finding = it78_finding($broken, $id);
        ok($finding['what'] !== '' && $finding['fix'] !== '', $id . ' has a description and a fix');
        in_list($finding['severity'], ['problem', 'warning', 'info']);
    }
    eq(9, count($ids), 'exactly these findings: ' . it_show($ids));
    eq('set_offerte_recipient', it78_finding($broken, 'no_recipient')['tool']);
    eq('problem', it78_finding($broken, 'ai_mode_without_key')['severity']);
    eq('problem', it78_finding($broken, 'personal_data_without_consent')['severity']);
    has(it78_finding($broken, 'personal_data_without_consent')['what'], 'customer_name, customer_mail, customer_tel');
    has(it78_finding($broken, 'update_url_changed')['what'], 'downloads.elsewhere.test');
    lacks($out->text, 'IT78SECRET', 'only the host of the update address is named');
    // The settings answer shows the address without its query string, and a write posts the stored one back unchanged.
    $shown = ok_call('admin', 'get_offerte_settings');
    lacks($shown->text, 'IT78SECRET', 'a token in the update address is not returned');
    has(it77_settings($shown->data)['update_url']['value'], 'https://downloads.elsewhere.test/offerte-wizard.json');
    eq(true, it77_set(['hidden_price_title' => 'IT78 bedankt'])['verified']);
    eq('https://downloads.elsewhere.test/offerte-wizard.json?token=IT78SECRET', it77_option()['update_url'], 'the stored update address is untouched by a write');
    eq(true, $broken['checked']['front_page_read']);
    ok($broken['counts']['problem'] >= 2 && $broken['counts']['warning'] >= 5, 'counts: ' . it_show($broken['counts']));
    has($broken['verdict'], 'problem(s)');

    // A consent plugin on the site takes the consent finding away; a container on the front page the missing tag.
    update_option('it_tracking_consent', 'on');
    $snippet = ok_call('admin', 'set_site_code', ['label' => 'IT78 GTM', 'content' => it60_snippet(IT77_GTM)])->data['snippet']['id'];
    try {
        $better = it78_ids(ok_call('admin', 'audit_offerte')->data);
        not_in_list('personal_data_without_consent', $better);
        not_in_list('tracking_without_tag', $better);
        // The wizard is told to load that same container itself.
        it77_reset(['tracking' => 'datalayer', 'tracking_pii' => 0, 'tracking_container_id' => IT77_GTM, 'tracking_load_container' => 1, 'recipient' => 'info@bedrijf-it78.test', 'brand_name' => 'Stukadoor IT78']);
        $twice = ok_call('admin', 'audit_offerte')->data;
        has(it78_finding($twice, 'container_loaded_twice')['what'], IT77_GTM);
        // Another data layer name than the container reads.
        it77_reset(['tracking' => 'datalayer', 'tracking_pii' => 0, 'tracking_datalayer_name' => 'owLayer', 'recipient' => 'info@bedrijf-it78.test', 'brand_name' => 'Stukadoor IT78']);
        has(it78_finding(ok_call('admin', 'audit_offerte')->data, 'data_layer_name_differs')['fix'], '"dataLayer"');
        // gtag with personal data: straight to Google.
        it77_reset(['tracking' => 'gtag', 'tracking_pii' => 1, 'recipient' => 'info@bedrijf-it78.test', 'brand_name' => 'Stukadoor IT78']);
        $google = ok_call('admin', 'audit_offerte')->data;
        eq('problem', it78_finding($google, 'personal_data_to_google')['severity']);
        in_list('gtag_missing', it78_ids($google));
    } finally {
        ok_call('admin', 'remove_site_code', ['id' => $snippet]);
        delete_option('it_tracking_consent');
        it_site_code_reset();
        wp_cache_flush();
        if (!wp_next_scheduled('ow_cleanup')) {
            wp_schedule_event(time() + 3600, 'daily', 'ow_cleanup');
        }
        it77_reset();
    }
});
