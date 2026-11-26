<?php
// TranslatePress settings, language switcher and the translation tools against the REAL TranslatePress (free, from
// wordpress.org): phase "translatepress" (in-container.sh phase 3). Plus two small checks that run in the main phase:
// the CSS scope of a Theme Builder layout and the "live" warning on published pages.

/** An option as stored now (the runner shares the object cache with the web server only through the database). */
function it_trp_option(string $name)
{
    wp_cache_delete('alloptions', 'options');
    wp_cache_delete('notoptions', 'options');
    wp_cache_delete($name, 'options');
    return get_option($name);
}

/** WPLANG without WordPress's check that the language pack is installed (TranslatePress downloads it on save). */
function it_trp_wplang(string $locale): void
{
    $db = it_wpdb();
    $db->query("DELETE FROM {$db->options} WHERE option_name = 'WPLANG'");
    $db->insert($db->options, ['option_name' => 'WPLANG', 'option_value' => $locale, 'autoload' => 'yes']);
    it_trp_option('WPLANG');
}

function it_trp_hash(): string
{
    return ok_call('admin', 'get_translation_settings')->data['state_hash'];
}

function it_trp_set(array $args): array
{
    return ok_call('admin', 'set_translation_settings', $args + ['expected_state_hash' => it_trp_hash()])->data;
}

function it_trp_menu_items(int $menuId): array
{
    // Raw rows (wp_get_nav_menu_items in this process would depend on TranslatePress's post type registration).
    $out = [];
    wp_cache_flush(); // the web server changed the rows; this process's query cache does not know
    $posts = get_posts(['post_type' => 'nav_menu_item', 'post_status' => 'any', 'nopaging' => true, 'orderby' => 'menu_order', 'order' => 'ASC', 'suppress_filters' => true, 'tax_query' => [['taxonomy' => 'nav_menu', 'field' => 'term_id', 'terms' => [$menuId]]]]);
    foreach ($posts as $p) {
        $out[] = ['object' => (string) get_post_meta($p->ID, '_menu_item_object', true), 'object_id' => (int) get_post_meta($p->ID, '_menu_item_object_id', true), 'parent' => (int) get_post_meta($p->ID, '_menu_item_menu_item_parent', true)];
    }
    return $out;
}

scenario('trp.settings_switcher_and_translations', function () {
    $original = it_trp_option('trp_settings');
    ok(is_array($original) && isset($original['default-language']), 'TranslatePress made its settings on activation');
    $originalWplang = get_option('WPLANG', '');
    $menuId = 0;
    $pageId = 0;
    try {
        foreach (['get_translation_settings', 'set_translation_settings', 'restore_translation_settings', 'add_language_switcher_to_menu', 'list_languages', 'get_translation_status', 'set_translations'] as $t) {
            in_list($t, tool_names('admin'), "$t is listed with the real TranslatePress");
        }
        // The owner's situation: a Dutch site, TranslatePress still on its default (the site language at activation).
        it_trp_wplang('nl_NL');
        delete_option('divi5_mcp_trp_settings_history');

        $g = ok_call('admin', 'get_translation_settings')->data;
        eq('en_US', $g['default_language']);
        eq(1, count($g['languages']));
        eq('free', $g['edition']['edition']);
        eq(1, $g['edition']['max_additional_languages']);
        eq('v2', $g['switcher']['mode'], 'a fresh TranslatePress 3.x uses the current switcher');
        eq('[language-switcher]', $g['switcher']['shortcode_tag']);
        eq(false, $g['content_language']['matches']);
        has($g['content_language']['warning'], 'set_translation_settings');
        ok(preg_match('/^[0-9a-f]{12}$/', $g['state_hash']) === 1, 'state_hash');
        lacks(json_encode($g), 'api-key', 'no key fields in the output');
        err_call('editor', 'get_translation_settings', [], '');

        $l = ok_call('admin', 'list_languages')->data;
        has($l['warning'], 'nl_NL');
        eq('set_translation_settings', $l['fix_call']['tool']);
        eq('nl_NL', $l['fix_call']['arguments']['default_language']);

        $site = ok_call('admin', 'get_translation_status')->data;
        eq('site', $site['scope'], 'get_translation_status without post_id is a site summary');

        // Dry run: reports, changes nothing.
        $before = it_trp_option('trp_settings');
        $dry = ok_call('admin', 'set_translation_settings', $l['fix_call']['arguments'])->data;
        eq(true, $dry['dry_run']);
        $fields = array_column($dry['changes'], 'to', 'field');
        eq('nl_NL', $fields['default_language']);
        eq(0, $dry['existing_translations']['count']);
        eq($before, it_trp_option('trp_settings'), 'a dry run changes nothing');
        err_call('admin', 'set_translation_settings', ['default_language' => 'nl_NL'], 'expected_state_hash');
        err_call('admin', 'set_translation_settings', ['default_language' => 'nl_NL', 'expected_state_hash' => 'aaaaaaaaaaaa'], 'changed since');
        err_call('admin', 'set_translation_settings', ['add_languages' => ['de_DE', 'fr_FR'], 'dry_run' => true], 'allows 1 additional language');
        err_call('admin', 'set_translation_settings', ['default_language' => 'xx_YY', 'dry_run' => true], 'does not know');
        err_call('editor', 'set_translation_settings', ['default_language' => 'nl_NL', 'dry_run' => true], '');

        // Default nl_NL: en_US stays as the additional language.
        $w = it_trp_set(['default_language' => 'nl_NL']);
        eq(true, $w['saved']);
        eq(true, $w['all_verified'], 'verified: ' . json_encode($w['verified']));
        eq([['language' => 'en_US', 'table' => it_wpdb()->prefix . 'trp_dictionary_nl_nl_en_us', 'exists' => true]], $w['dictionary_tables']);
        $s = it_trp_option('trp_settings');
        eq('nl_NL', $s['default-language']);
        eq(['nl_NL', 'en_US'], array_values($s['translation-languages']));
        eq('en', $s['url-slugs']['en_US']);
        ok((string) it_wpdb()->get_var("SHOW TABLES LIKE '" . it_wpdb()->prefix . "trp\\_dictionary\\_nl\\_nl\\_en\\_us'") !== '', 'the dictionary table exists');
        $ls = get_posts(['post_type' => 'language_switcher', 'post_status' => 'publish', 'posts_per_page' => -1]);
        ok(count($ls) >= 3, 'TranslatePress made its language-switcher menu entries');
        $l = ok_call('admin', 'list_languages')->data;
        ok(!isset($l['warning']), 'no warning once TranslatePress matches the site language: ' . json_encode($l['warning'] ?? null));
        eq(200, it_http('GET', '/')->status, 'home page');
        $en = it_http('GET', '/en/');
        eq(200, $en->status, 'the front page is reachable under /en/');
        has($en->raw, 'lang="en', 'served in English');

        // Strict flags, unknown arguments, reserved slugs, URL change (review 0.10.0).
        $h = it_trp_hash();
        err_call('admin', 'set_translation_settings', ['floater' => ['enabled' => true], 'dry_run' => 'yes'], 'must be true or false');
        err_call('admin', 'set_translation_settings', ['floater' => ['enabled' => true], 'dry_run' => 1], 'must be true or false');
        err_call('admin', 'set_translation_settings', ['default_language' => 'en_US', 'dry_run' => true, 'confirm_existing_translations' => 'yes'], 'must be true or false');
        err_call('admin', 'set_translation_settings', ['floater' => ['enabled' => 'maybe'], 'dry_run' => true], 'true or false');
        err_call('admin', 'set_translation_settings', ['colour' => 'red', 'dry_run' => true], 'Unknown argument "colour". Valid arguments:');
        foreach (['wp-admin', 'wp-json', 'feed', 'page', 'wp-login.php'] as $reserved) {
            err_call('admin', 'set_translation_settings', ['url_slugs' => ['en_US' => $reserved], 'dry_run' => true], 'reserved');
        }
        $slugPage = make_post(['content' => divi_content(['<p>x</p>']), 'meta' => builder_meta(), 'status' => 'publish', 'name' => 'it27-bestaat', 'title' => 'Bestaat']);
        try {
            err_call('admin', 'set_translation_settings', ['url_slugs' => ['en_US' => 'it27-bestaat'], 'dry_run' => true], 'existing page or post');
        } finally {
            wp_delete_post($slugPage, true);
        }
        $dry = ok_call('admin', 'set_translation_settings', ['subdirectory_for_default_language' => true, 'dry_run' => true])->data;
        has(implode(' ', $dry['warnings']), 'EVERY PUBLIC URL OF THE DEFAULT LANGUAGE CHANGES');
        has($dry['next_step'], 'confirm_url_change');
        err_call('admin', 'set_translation_settings', ['subdirectory_for_default_language' => true, 'expected_state_hash' => $h], 'confirm_url_change');
        err_call('admin', 'set_translation_settings', ['subdirectory_for_default_language' => true, 'expected_state_hash' => $h, 'confirm_url_change' => 'yes'], 'must be true or false');
        eq('no', it_trp_option('trp_settings')['add-subdirectory-to-default-language'] ?? 'no', 'refused: URL setting unchanged');
        eq($h, it_trp_hash(), 'refused calls changed nothing');
        // restore: dry run, hash required, unknown argument
        $rd = ok_call('admin', 'restore_translation_settings', ['index' => 0, 'dry_run' => true])->data;
        eq(true, $rd['dry_run']);
        ok(is_array($rd['differing_trp_settings_keys']), 'the dry run lists the differing keys');
        err_call('admin', 'restore_translation_settings', ['index' => 0], 'expected_state_hash');
        err_call('admin', 'restore_translation_settings', ['index' => 0, 'dry_run' => 'yes'], 'must be true or false');
        err_call('admin', 'restore_translation_settings', ['index' => 0, 'turbo' => true], 'Unknown argument');

        // Floater off / on.
        $w = it_trp_set(['floater' => ['enabled' => false]]);
        eq(true, $w['all_verified']);
        lacks(it_http('GET', '/')->raw, 'trp-floating-switcher', 'floater off: no floater markup');
        $w = it_trp_set(['floater' => ['enabled' => true, 'position' => 'top-left']]);
        eq(true, $w['all_verified']);
        $home = it_http('GET', '/')->raw;
        has($home, 'trp-floating-switcher', 'floater on: floater markup');
        has($home, 'trp-switcher-position-top');
        err_call('admin', 'set_translation_settings', ['floater' => ['color' => 'light'], 'dry_run' => true], 'cannot be set with the current (v2)');

        // The switcher in a menu, the way wp-admin adds it.
        $menuId = (int) wp_create_nav_menu('IT taalmenu');
        $m = ok_call('admin', 'add_language_switcher_to_menu', ['menu_id' => $menuId])->data;
        eq(3, count($m['added_item_ids']), 'current language plus one item per language');
        eq('[language-switcher]', substr($m['shortcode_alternative'], 0, 19));
        $items = it_trp_menu_items($menuId);
        eq(3, count($items));
        eq(['language_switcher'], array_values(array_unique(array_column($items, 'object'))));
        eq('current_language', get_post($items[0]['object_id'])->post_content);
        err_call('admin', 'add_language_switcher_to_menu', ['menu_id' => $menuId], 'already contains');
        err_call('admin', 'add_language_switcher_to_menu', ['menu_id' => $menuId, 'mode' => 'everything'], 'mode must be');
        ok_call('admin', 'restore_menu', ['index' => 0]);
        eq([], it_trp_menu_items($menuId), 'restore_menu takes the switcher out again');
        $m = ok_call('admin', 'add_language_switcher_to_menu', ['menu_id' => $menuId, 'mode' => 'opposite_language'])->data;
        eq(1, count($m['added_item_ids']));

        // The translation tools against the real plugin.
        $pageId = make_post(['content' => divi_content(['<h2>Welkom bij ons</h2><p>Eerste alinea van de pagina.</p>']), 'meta' => builder_meta(), 'status' => 'publish', 'name' => 'vertaalpagina', 'title' => 'Vertaalpagina']);
        $st = ok_call('admin', 'get_translation_status', ['post_id' => $pageId, 'language' => 'en'])->data;
        eq('en_US', $st['language']);
        $byOriginal = array_column($st['strings'], null, 'original');
        ok(isset($byOriginal['Welkom bij ons']), 'TranslatePress registered the heading: ' . json_encode(['strings' => array_keys($byOriginal), 'not_settable' => $st['not_settable'], 'notes' => $st['notes']]));
        eq('untranslated', $byOriginal['Welkom bij ons']['status']);
        $t = ok_call('admin', 'set_translations', ['post_id' => $pageId, 'language' => 'en', 'translations' => [['original' => 'Welkom bij ons', 'translated' => 'Welcome to us']], 'expected_strings_hash' => $st['strings_hash']])->data;
        eq(['Welkom bij ons'], $t['verified'], json_encode($t));
        $page = it_http('GET', '/en/vertaalpagina/');
        eq(200, $page->status);
        has($page->raw, 'Welcome to us', 'the translation shows on the /en/ page');
        has(it_http('GET', '/vertaalpagina/')->raw, 'Welkom bij ons', 'the Dutch page is unchanged');

        $site = ok_call('admin', 'get_translation_status')->data;
        $tables = array_column($site['dictionary_tables'], null, 'table');
        $tbl = it_wpdb()->prefix . 'trp_dictionary_nl_nl_en_us';
        ok(isset($tables[$tbl]) && $tables[$tbl]['in_use'] && $tables[$tbl]['manual'] >= 1, 'site summary counts the manual translation: ' . json_encode($site['dictionary_tables']));

        // Changing the default language while translations exist: warned in capitals and refused without confirmation.
        $dry = ok_call('admin', 'set_translation_settings', ['default_language' => 'en_US', 'dry_run' => true])->data;
        ok($dry['existing_translations']['count'] >= 1, 'counts the existing translations');
        has($dry['warnings'][0], 'CHANGING THE DEFAULT LANGUAGE');
        err_call('admin', 'set_translation_settings', ['default_language' => 'en_US', 'expected_state_hash' => it_trp_hash()], 'CHANGING THE DEFAULT LANGUAGE');
        eq('nl_NL', it_trp_option('trp_settings')['default-language'], 'refused: nothing changed');

        // Removing the language keeps its table.
        $w = it_trp_set(['remove_languages' => ['en_US']]);
        eq(true, $w['all_verified']);
        has(implode(' ', $w['notes']), 'never drops');
        ok((string) it_wpdb()->get_var("SHOW TABLES LIKE '" . it_wpdb()->prefix . "trp\\_dictionary\\_nl\\_nl\\_en\\_us'") !== '', 'the table is kept');

        // Restore the settings from before the first change (history: remove, floater on, floater off, default).
        $hist = ok_call('admin', 'get_translation_settings')->data['history'];
        eq(4, count($hist));
        // a key that wp-admin or an add-on changed meanwhile must survive the restore
        $withOther = it_trp_option('trp_settings');
        $withOther['it27-other-key'] = 'changed in wp-admin';
        update_option('trp_settings', $withOther);
        $dry = ok_call('admin', 'restore_translation_settings', ['index' => 3, 'dry_run' => true])->data;
        ok(in_array('default-language', $dry['differing_trp_settings_keys'], true), 'dry run lists default-language: ' . json_encode($dry['differing_trp_settings_keys']));
        ok(!in_array('it27-other-key', $dry['differing_trp_settings_keys'], true));
        ok($dry['existing_translations']['count'] >= 1, 'the restore would change the default language while translations exist');
        err_call('admin', 'restore_translation_settings', ['index' => 3, 'expected_state_hash' => it_trp_hash()], 'CHANGING THE DEFAULT LANGUAGE');
        err_call('admin', 'restore_translation_settings', ['index' => 3, 'expected_state_hash' => it_trp_hash(), 'confirm_existing_translations' => 'true '], 'must be true or false');
        eq('nl_NL', it_trp_option('trp_settings')['default-language'], 'refused: nothing restored');
        $r = ok_call('admin', 'restore_translation_settings', ['index' => 3, 'expected_state_hash' => it_trp_hash(), 'confirm_existing_translations' => true])->data;
        eq(true, $r['all_verified'], json_encode($r['verified']));
        eq('changed in wp-admin', it_trp_option('trp_settings')['it27-other-key'], 'keys this tool does not manage are not restored');
        $now = it_trp_option('trp_settings');
        foreach (['default-language', 'translation-languages', 'publish-languages'] as $k) {
            eq(array_values((array) $original[$k]), array_values((array) $now[$k]), "restored $k");
        }
        $sw = it_trp_option('trp_language_switcher_settings');
        eq(true, (bool) $sw['floater']['enabled']);
        eq('bottom-right', $sw['floater']['layoutCustomizer']['desktop']['position']);
        // and the restore itself can be undone
        $r = ok_call('admin', 'restore_translation_settings', ['index' => 0, 'expected_state_hash' => it_trp_hash(), 'confirm_existing_translations' => true])->data;
        eq('nl_NL', it_trp_option('trp_settings')['default-language']);
        ok_call('admin', 'restore_translation_settings', ['index' => 0, 'expected_state_hash' => it_trp_hash(), 'confirm_existing_translations' => true]);
        eq($original['default-language'], it_trp_option('trp_settings')['default-language']);
    } finally {
        if ($menuId > 0) {
            wp_delete_nav_menu($menuId);
        }
        if ($pageId > 0) {
            wp_delete_post($pageId, true);
        }
        update_option('trp_settings', $original);
        it_trp_wplang((string) $originalWplang);
        delete_option('divi5_mcp_trp_settings_history');
        delete_option('divi5_mcp_menu_history');
    }
}, ['phase' => 'translatepress']);

// Main phase: page CSS on a Theme Builder layout applies to every page using it; writes on published posts are live.
scenario('pagecss.layout_scope_and_live_warning', function () {
    $layout = make_post(['type' => 'et_header_layout', 'content' => divi_content(['<p>Kop</p>']), 'meta' => builder_meta(), 'status' => 'publish', 'title' => 'IT header']);
    $page = make_post(['content' => divi_content(['<p>Hallo</p>']), 'meta' => builder_meta(), 'status' => 'publish']);
    $draft = make_post(['content' => divi_content(['<p>Hallo</p>']), 'meta' => builder_meta(), 'status' => 'draft']);
    try {
        $r = ok_call('admin', 'set_page_css', ['post_id' => $layout, 'css' => '.it-x{color:red}'])->data;
        eq('every page that uses this Theme Builder layout', $r['applies_to']);
        has(implode(' ', $r['notes']), 'every page that uses this layout');
        eq(true, $r['live']);
        eq('This page is published: the change is live now.', $r['warnings'][0]);
        $g = ok_call('admin', 'get_page_css', ['post_id' => $layout])->data;
        eq('every page that uses this Theme Builder layout', $g['applies_to']);

        $r = ok_call('admin', 'set_page_css', ['post_id' => $page, 'css' => '.it-y{color:red}'])->data;
        eq('this page only', $r['applies_to']);

        $w = ok_call('admin', 'replace_page', ['post_id' => $page, 'layout' => layout_of(['<p>Nieuw</p>']), 'expected_content_hash' => content_hash_of($page)])->data;
        eq(true, $w['live']);
        eq('This page is published: the change is live now.', $w['warnings'][0]);
        $d = ok_call('admin', 'replace_page', ['post_id' => $draft, 'layout' => layout_of(['<p>Nieuw</p>']), 'expected_content_hash' => content_hash_of($draft)])->data;
        eq(false, $d['live']);
        not_in_list('This page is published: the change is live now.', $d['warnings']);
    } finally {
        foreach ([$layout, $page, $draft] as $id) {
            wp_delete_post($id, true);
        }
    }
});
