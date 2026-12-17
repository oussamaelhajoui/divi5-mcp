<?php
// Elho Modules for Divi 5, phase "elho" (phases/elho.sh): the REAL plugin from its local zip, on the stack's fake Divi.
// Page settings, code fields, site-wide settings and the audit. What is stored is checked in the plugin's own post
// meta and options, and what the tools report is compared with the front-end HTML the plugin prints.
// Helpers of 09-v060.php (it_make_image), 24-admin.php (it24_*), 30-site-code.php and 80-third-party-modules.php.

function it85(string $name, callable $body): void
{
    scenario($name, $body, ['phase' => 'elho']);
}

function it85_page(string $title, string $status = 'publish'): int
{
    return make_post(['title' => $title, 'status' => $status, 'content' => divi_content(['<h1>' . $title . '</h1><p>Tekst van de pagina.</p>']), 'meta' => builder_meta()]);
}

function it85_read(int $id): array
{
    return ok_call('admin', 'get_elho_page_settings', ['post_id' => $id])->data;
}

function it85_set(int $id, array $changes, array $extra = []): array
{
    return ok_call('admin', 'set_elho_page_settings', ['post_id' => $id, 'changes' => $changes, 'expected_state_hash' => it85_read($id)['state_hash']] + $extra)->data;
}

function it85_site(): array
{
    return ok_call('admin', 'get_elho_settings')->data;
}

/** The plugin's site-wide options as a fresh install has them; snapshots of earlier scenarios are dropped. */
function it85_reset_site(): void
{
    delete_option('oedh_divi5_seo_defaults');
    delete_option('oedh_divi5_delete_data_on_uninstall');
    delete_option('divi5_mcp_elho_snapshots');
    wp_cache_flush();
}

/** An option read fresh from the database. @return mixed false when it does not exist */
function it85_option(string $name)
{
    wp_cache_flush();
    return get_option($name, false);
}

/** Post meta read fresh from the database. @return mixed|null null when the key does not exist */
function it85_meta(int $id, string $key)
{
    wp_cache_flush();
    return metadata_exists('post', $id, $key) ? get_post_meta($id, $key, true) : null;
}

it85('elho.tools_guide_and_version', function () {
    it85_reset_site();
    ok(defined('OEDH_DIVI5_HEADER_VERSION'), 'the real plugin is loaded');
    $site = it85_site();
    eq(true, $site['active']);
    eq(OEDH_DIVI5_HEADER_VERSION, $site['version']);
    eq('auto', $site['settings']['provider_mode']['value']);
    eq(false, $site['settings']['delete_data_on_uninstall']['value']);
    eq(false, $site['seo_plugin_found']['active'], 'no SEO plugin is active in this phase');
    has($site['who_prints_seo_tags'], 'Elho: no SEO plugin was found');
    ok(!isset($site['settings']['head_code']), 'the head code is not a plain setting');
    eq(0, $site['head_code']['bytes']);

    $guide = ok_call('admin', 'get_authoring_guide')->text;
    has($guide, "\n- elho: Elho Modules for Divi 5 (settings)");
    $topic = ok_call('admin', 'get_authoring_guide', ['topic' => 'elho'])->text;
    has($topic, 'who_prints');
    has($topic, 'confirm_recipient_change');
});

it85('elho.page_settings_are_stored_by_the_plugin_and_printed_as_reported', function () {
    it85_reset_site();
    $id = it85_page('IT85 pagina');
    $hero = it_make_image('it85-hero', 1600, 900);
    $phone = it_make_image('it85-phone', 800, 1200);
    $social = it_make_image('it85-social', 1200, 630);

    $read = it85_read($id);
    eq(true, $read['active']);
    eq('', $read['seo']['values']['meta_description']);
    eq('default', $read['seo']['values']['robots']);
    eq('none', $read['design']['design_style']);
    eq([], $read['images']['image_rules']);
    eq([], $read['snapshots']);
    eq(true, $read['seo']['who_prints']['elho_prints_seo_tags']);
    eq('nobody', $read['seo']['who_prints']['tags']['meta_description']['printed_by']);

    $changes = [
        'meta_description' => 'Stucwerk met een strakke "afwerking" & advies.',
        'robots' => 'noindex,follow',
        'og_title' => 'IT85 sociale titel',
        'og_description' => 'IT85 sociale beschrijving',
        'og_image' => $social,
        'design_style' => 'editorial',
        'design_override' => true,
        'image_rules' => [['attachment_id' => $hero, 'fetchpriority' => 'high', 'loading' => 'eager', 'preload' => true]],
        'mobile_image_id' => $phone,
    ];
    $dry = ok_call('admin', 'set_elho_page_settings', ['post_id' => $id, 'changes' => $changes, 'dry_run' => true])->data;
    eq(true, $dry['dry_run']);
    eq(array_keys($changes), array_keys($dry['will_change']));
    eq(2, count($dry['will_print']['preload_links']));
    eq('elho', $dry['who_prints_after']['tags']['meta_description']['printed_by']);
    eq(null, it85_meta($id, '_elho_page_meta_description'), 'a dry run stores nothing');
    err_call('admin', 'set_elho_page_settings', ['post_id' => $id, 'changes' => $changes], 'expected_state_hash');
    err_call('admin', 'set_elho_page_settings', ['post_id' => $id, 'changes' => $changes, 'expected_state_hash' => 'outdated'], 'changed since you read them');

    $set = it85_set($id, $changes);
    eq(true, $set['verified']);
    eq([], (array) $set['failed']);
    foreach ($changes as $key => $value) {
        // A rule comes back complete: the keys left out have the plugin's defaults.
        $expected = $key === 'image_rules' ? [['attachment_id' => $hero, 'fetchpriority' => 'high', 'loading' => 'eager', 'decoding' => 'default', 'preload' => true]] : $value;
        eq($expected, $set['stored'][$key]['stored'], $key);
    }
    // The plugin's own post meta, as its save code writes it.
    eq('Stucwerk met een strakke "afwerking" & advies.', it85_meta($id, '_elho_page_meta_description'));
    eq('noindex,follow', it85_meta($id, '_elho_page_robots'));
    eq('IT85 sociale titel', it85_meta($id, '_elho_page_og_title'));
    eq((string) $social, (string) it85_meta($id, '_elho_page_og_image'));
    eq('editorial', it85_meta($id, '_elho_page_design_style'));
    eq('on', it85_meta($id, '_elho_page_design_override'));
    eq((string) $phone, (string) it85_meta($id, '_elho_page_mobile_image_id'));
    eq([['attachment_id' => $hero, 'fetchpriority' => 'high', 'loading' => 'eager', 'decoding' => 'default', 'preload' => 'yes']], it85_meta($id, '_elho_page_image_rules'));
    eq(null, it85_meta($id, '_elho_page_canonical'));
    eq(null, it85_meta($id, '_elho_page_seo_override'));

    // The front end prints exactly what the tools reported.
    $after = it85_read($id);
    $html = it_tp_front($id);
    has($html, '<meta name="description" content="Stucwerk met een strakke &quot;afwerking&quot; &amp; advies.">');
    has($html, '<meta property="og:title" content="IT85 sociale titel">');
    has($html, '<meta property="og:description" content="IT85 sociale beschrijving">');
    has($html, '<meta property="og:image" content="' . esc_url((string) wp_get_attachment_image_url($social, 'full')) . '">');
    eq(2, count($after['images']['prints']['preload_links']));
    foreach ($after['images']['prints']['preload_links'] as $tag) {
        has($html, $tag, 'the preload link the tool reports is in the head');
    }
    eq($dry['will_print']['preload_links'], $after['images']['prints']['preload_links'], 'the dry run predicted the same links');
    has($after['images']['prints']['preload_links'][0], 'media="(min-width: 981px)"');
    has($after['images']['prints']['preload_links'][0], 'imagesrcset=');
    has($after['images']['prints']['preload_links'][1], 'media="(max-width: 980px)"');
    lacks($after['images']['prints']['preload_links'][1], 'imagesrcset=');
    eq(2, substr_count($html, 'rel="preload" as="image"'), 'no other image preload');
    foreach ($after['design']['body_classes'] as $class) {
        ok(preg_match('/<body[^>]*class="[^"]*\b' . preg_quote($class, '/') . '\b/', $html) === 1, 'body class ' . $class);
    }
    eq(['elho-page-design-style--editorial', 'elho-design-style--editorial', 'elho-page-design-style--override'], $after['design']['body_classes']);
    ok(preg_match('/<meta name=.robots. content=.[^>]*noindex[^>]*follow/', $html) === 1, 'the robots tag carries the page value');
    eq('elho', $after['seo']['who_prints']['tags']['robots']['printed_by']);
    // Who prints the canonical: Elho and WordPress both do, with the same address here.
    eq('elho_and_wordpress', $after['seo']['who_prints']['tags']['canonical']['printed_by']);
    eq(2, preg_match_all('/<link rel=.canonical. href=/', $html), 'two canonical tags, as reported');
    eq([], $after['seo']['who_prints']['warnings']);
    eq(1, count($after['snapshots']));

    // An explicit canonical gives two different tags: reported with a warning.
    $canonical = it85_set($id, ['canonical' => 'http://localhost:8089/een-andere-pagina/']);
    has(implode(' ', $canonical['warnings']), 'Two canonical tags');
    $html = it_tp_front($id);
    has($html, '<link rel="canonical" href="http://localhost:8089/een-andere-pagina/">');
    eq(2, preg_match_all('/<link rel=.canonical. href=/', $html));
    has(implode(' ', it85_read($id)['seo']['who_prints']['warnings']), 'two different canonical tags');

    // Clearing: the meta values are removed, like the plugin's page editor box does.
    $clear = it85_set($id, ['og_image' => 0, 'mobile_image_id' => 0, 'robots' => 'default', 'design_style' => 'none', 'design_override' => false, 'image_rules' => [], 'canonical' => '', 'meta_description' => '']);
    eq(true, $clear['verified']);
    foreach (['_elho_page_og_image', '_elho_page_mobile_image_id', '_elho_page_robots', '_elho_page_design_style', '_elho_page_design_override', '_elho_page_image_rules', '_elho_page_canonical', '_elho_page_meta_description'] as $key) {
        eq(null, it85_meta($id, $key), $key . ' is removed');
    }
    $html = it_tp_front($id);
    lacks($html, 'rel="preload" as="image"');
    lacks($html, 'elho-page-design-style');
    lacks($html, '<meta name="description"');

    // Undo: the snapshot before the clearing puts everything back.
    $restore = ok_call('admin', 'restore_elho_page_settings', ['post_id' => $id, 'index' => 0, 'expected_state_hash' => it85_read($id)['state_hash']])->data;
    eq(true, $restore['verified']);
    eq('editorial', it85_meta($id, '_elho_page_design_style'));
    eq((string) $social, (string) it85_meta($id, '_elho_page_og_image'));
    eq('http://localhost:8089/een-andere-pagina/', it85_meta($id, '_elho_page_canonical'));
    eq([['attachment_id' => $hero, 'fetchpriority' => 'high', 'loading' => 'eager', 'decoding' => 'default', 'preload' => 'yes']], it85_meta($id, '_elho_page_image_rules'));
    $again = ok_call('admin', 'restore_elho_page_settings', ['post_id' => $id, 'index' => 0, 'dry_run' => true])->data;
    eq(true, $again['dry_run']);
});

it85('elho.page_settings_refusals', function () {
    $id = it85_page('IT85 weigeringen', 'draft');
    $hero = it_make_image('it85-refuse', 600, 400);
    $pdf = wp_insert_attachment(['post_mime_type' => 'application/pdf', 'post_title' => 'it85-pdf', 'post_status' => 'inherit', 'guid' => 'http://wordpress/wp-content/uploads/it85.pdf']);
    $hash = it85_read($id)['state_hash'];
    $try = static function (array $changes, string $needle) use ($id, $hash): void {
        err_call('admin', 'set_elho_page_settings', ['post_id' => $id, 'changes' => $changes, 'expected_state_hash' => $hash], $needle);
    };
    $try(['og_image' => (int) $pdf], 'is not an image in the media library');
    $try(['mobile_image_id' => 987654], 'attachment 987654 (mobile_image_id) is not an image');
    $try(['image_rules' => [['attachment_id' => $hero], ['attachment_id' => 987655, 'preload' => true]]], 'attachment 987655 (image_rules[1])');
    $try(['head_code' => '<script>alert(1)</script>'], 'set_elho_code');
    $try(['robots' => 'noindex'], 'must be one of');
    $try(['title' => 'x'], 'Unknown setting "title"');
    $try(['canonical' => 'javascript:alert(1)'], 'http:// or https://');
    $try(['og_title' => '<b>x</b>'], 'plain text');
    err_call('admin', 'set_elho_page_settings', ['post_id' => $id, 'changes' => ['robots' => 'default'], 'extra' => 1], 'Unknown argument "extra"');
    eq([], array_values(array_filter(meta_keys($id), static function (string $key): bool {
        return strpos($key, '_elho_') === 0;
    })), 'no refusal stored anything');

    // A design style the plugin does not know: the plugin's own check decides, and the previous value comes back.
    ok_call('admin', 'set_elho_page_settings', ['post_id' => $id, 'changes' => ['design_style' => 'swiss'], 'expected_state_hash' => $hash]);
    $unknown = it85_set($id, ['design_style' => 'it85-no-such-style']);
    eq(false, $unknown['verified']);
    has($unknown['failed']['design_style'], 'does not know this design style');
    eq('swiss', it85_meta($id, '_elho_page_design_style'), 'the previous style was put back');

    // Pages only, and only pages the user may edit.
    $post = make_post(['title' => 'IT85 bericht', 'type' => 'post']);
    err_call('admin', 'get_elho_page_settings', ['post_id' => $post], 'for pages only');
    err_call('admin', 'set_elho_page_settings', ['post_id' => $post, 'changes' => ['og_title' => 'x'], 'dry_run' => true], 'for pages only');
    err_call('admin', 'get_elho_page_settings', ['post_id' => 99999999], 'does not exist');
    err_call('admin', 'get_elho_page_settings', [], '"post_id" is required');
    // An editor may change page settings, not the site-wide ones.
    $byEditor = ok_call('editor', 'set_elho_page_settings', ['post_id' => $id, 'changes' => ['og_title' => 'Door de redacteur'], 'expected_state_hash' => it85_read($id)['state_hash']])->data;
    eq(true, $byEditor['verified']);
    err_call('contributor', 'get_elho_page_settings', ['post_id' => $id]);
    err_call('admin', 'restore_elho_page_settings', ['post_id' => $id, 'index' => 9], 'No snapshot 9');
});

it85('elho.code_fields_follow_the_site_code_rules', function () {
    it85_reset_site();
    it_site_code_reset();
    $id = it85_page('IT85 code');
    $other = it85_page('IT85 zonder code');
    try {
        $hash = it85_read($id)['state_hash'];
        err_call('editor', 'set_elho_code', ['post_id' => $id, 'head' => '<meta name="it85" content="1">', 'expected_state_hash' => $hash], 'manage_options');
        err_call('admin', 'set_elho_code', ['post_id' => $id, 'head' => '<?php echo 1; ?>', 'expected_state_hash' => $hash], 'PHP');
        err_call('admin', 'set_elho_code', ['post_id' => $id, 'footer' => '<div>x</div>', 'expected_state_hash' => $hash], 'not allowed');
        err_call('admin', 'set_elho_code', ['post_id' => $id, 'body_open' => '<script>var a = 1;', 'expected_state_hash' => $hash], 'without its closing');
        err_call('admin', 'set_elho_code', ['post_id' => $id, 'head' => str_repeat('<meta name="a" content="b">', 800), 'expected_state_hash' => $hash], '20 KB');
        err_call('admin', 'set_elho_code', ['post_id' => $id, 'expected_state_hash' => $hash], 'Pass at least one of');
        err_call('admin', 'set_elho_code', ['post_id' => $id, 'head' => '<meta name="it85" content="1">'], 'expected_state_hash');
        eq(null, it85_meta($id, '_elho_page_head_code'));

        // Backslashes survive: WordPress strips slashes from post meta unless they are protected.
        $head = '<meta name="it85-head" content="1">' . "\n" . '<script type="application/ld+json">{"name":"Café \"De Hoek\"","pattern":"\\\\d+"}</script>';
        $footer = '<script>window.it85Footer = /\d+\/x/.test("1/x");</script>';
        $body = '<noscript><img src="https://example.org/p.gif" alt=""></noscript>';
        $dry = ok_call('admin', 'set_elho_code', ['post_id' => $id, 'head' => $head, 'body_open' => $body, 'footer' => $footer, 'dry_run' => true])->data;
        eq(['head_code', 'body_open_code', 'footer_code'], array_keys($dry['will_change']));
        eq(null, it85_meta($id, '_elho_page_head_code'));
        $set = ok_call('admin', 'set_elho_code', ['post_id' => $id, 'head' => $head, 'body_open' => $body, 'footer' => $footer, 'expected_state_hash' => $hash])->data;
        eq(true, $set['verified']);
        eq([], $set['warnings']);
        eq($head, it85_meta($id, '_elho_page_head_code'), 'stored byte for byte');
        eq($footer, it85_meta($id, '_elho_page_footer_code'));
        eq($body, it85_meta($id, '_elho_page_body_open_code'));
        $html = it_tp_front($id);
        has($html, $head);
        has($html, $footer);
        has($html, $body);
        lacks(it_tp_front($other), 'it85-head', 'page code prints on its own page only');

        $read = it85_read($id);
        eq($head, $read['code']['head']['content']);
        eq(strlen($footer), $read['code']['footer']['bytes']);
        eq('the head code of this page', $read['code']['head_printed']);
        eq(null, $read['code']['warning']);

        // Code in two places on one page is reported.
        ok_call('admin', 'set_site_code', ['label' => 'IT85 snippet', 'scope' => [$id], 'content' => '<meta name="it85-snippet" content="1">']);
        $read = it85_read($id);
        eq([['id' => 'it85-snippet', 'location' => 'head']], $read['code']['site_code_snippets_on_this_page']);
        has($read['code']['warning'], 'Both this page');
        $warned = ok_call('admin', 'set_elho_code', ['post_id' => $id, 'footer' => '<script>window.it85Footer = 2;</script>', 'expected_state_hash' => $read['state_hash']])->data;
        has(implode(' ', $warned['warnings']), 'it85-snippet');

        // The settings restore leaves code alone; restore_elho_code puts it back.
        $settings = ok_call('admin', 'restore_elho_page_settings', ['post_id' => $id, 'index' => 0, 'dry_run' => true])->data;
        has(implode(' ', $settings['not_restored']), 'footer code');
        eq([], (array) $settings['will_change']);
        err_call('editor', 'restore_elho_code', ['post_id' => $id, 'index' => 0], 'manage_options');
        $back = ok_call('admin', 'restore_elho_code', ['post_id' => $id, 'index' => 0, 'expected_state_hash' => it85_read($id)['state_hash']])->data;
        eq(true, $back['verified']);
        eq($footer, it85_meta($id, '_elho_page_footer_code'));
        // Removing code.
        ok_call('admin', 'set_elho_code', ['post_id' => $id, 'head' => '', 'body_open' => '', 'footer' => '', 'expected_state_hash' => it85_read($id)['state_hash']]);
        eq(null, it85_meta($id, '_elho_page_head_code'));
        lacks(it_tp_front($id), 'it85Footer');

        // The site-wide head code: same rules, and the plugin's own stricter check on top.
        $siteHash = it85_site()['state_hash'];
        err_call('admin', 'set_elho_code', ['body_open' => $body, 'expected_state_hash' => $siteHash], 'Without post_id only "head"');
        $strict = err_call('admin', 'set_elho_code', ['head' => '<style>.it85{color:red}</style>', 'expected_state_hash' => $siteHash], 'stricter than the site code rules');
        has($strict->text, 'set_site_code');
        eq(false, it85_option('oedh_divi5_seo_defaults'), 'nothing was stored');
        $site = ok_call('admin', 'set_elho_code', ['head' => '<meta name="it85-site" content="1">', 'expected_state_hash' => $siteHash])->data;
        eq(true, $site['verified']);
        eq('<meta name="it85-site" content="1">', it85_option('oedh_divi5_seo_defaults')['head_code']);
        has(it_tp_front($other), '<meta name="it85-site" content="1">');
        eq('the site-wide head code of the plugin (the page has none of its own)', it85_read($other)['code']['head_printed']);
        eq('<meta name="it85-site" content="1">', it85_site()['head_code']['content']);
        // The settings restore does not touch it; restore_elho_code does.
        has(implode(' ', ok_call('admin', 'restore_elho_settings', ['index' => 0, 'dry_run' => true])->data['not_restored']), 'head code');
        $siteBack = ok_call('admin', 'restore_elho_code', ['index' => 0, 'expected_state_hash' => it85_site()['state_hash']])->data;
        eq(true, $siteBack['verified']);
        eq('', it85_option('oedh_divi5_seo_defaults')['head_code']);
        lacks(it_tp_front($other), 'it85-site');
    } finally {
        it_site_code_reset();
        it85_reset_site();
    }
});

it85('elho.site_settings_and_the_uninstall_switch', function () {
    it85_reset_site();
    $id = it85_page('IT85 standaarden');
    $image = it_make_image('it85-default-og', 1200, 630);
    try {
        $read = it85_site();
        $dry = ok_call('admin', 'set_elho_settings', ['changes' => ['meta_description' => 'Standaard beschrijving', 'og_image' => $image], 'dry_run' => true])->data;
        eq(['meta_description', 'og_image'], array_keys($dry['will_change']));
        eq(false, it85_option('oedh_divi5_seo_defaults'));
        err_call('admin', 'set_elho_settings', ['changes' => ['meta_description' => 'x']], 'expected_state_hash');
        err_call('editor', 'get_elho_settings', []);

        $set = ok_call('admin', 'set_elho_settings', ['changes' => ['meta_description' => 'Standaard beschrijving', 'og_title' => 'Standaard titel', 'og_image' => $image], 'expected_state_hash' => $read['state_hash']])->data;
        eq(true, $set['verified']);
        $option = it85_option('oedh_divi5_seo_defaults');
        eq(['provider_mode', 'meta_description', 'robots', 'canonical', 'og_title', 'og_description', 'head_code', 'og_image'], array_keys($option), 'the option has the shape of the plugin\'s own sanitiser');
        eq('Standaard beschrijving', $option['meta_description']);
        eq($image, $option['og_image']);
        eq('auto', $option['provider_mode']);
        // A page without its own values gets the defaults, and the tool says where they come from.
        $who = it85_read($id)['seo']['who_prints']['tags'];
        eq(['elho', 'Standaard beschrijving', 'site default'], [$who['meta_description']['printed_by'], $who['meta_description']['elho_value'], $who['meta_description']['elho_value_from']]);
        eq(['elho', (string) $image, 'site default'], [$who['og_image']['printed_by'], $who['og_image']['elho_value'], $who['og_image']['elho_value_from']]);
        $html = it_tp_front($id);
        has($html, '<meta name="description" content="Standaard beschrijving">');
        has($html, '<meta property="og:title" content="Standaard titel">');
        has($html, '<meta property="og:image" content="' . esc_url((string) wp_get_attachment_image_url($image, 'full')) . '">');

        // provider_mode never: nobody prints the description, as the tools say.
        $never = ok_call('admin', 'set_elho_settings', ['changes' => ['provider_mode' => 'never'], 'expected_state_hash' => it85_site()['state_hash']])->data;
        has(implode(' ', $never['warnings']), 'nobody prints a meta description');
        eq('nobody', it85_read($id)['seo']['who_prints']['tags']['meta_description']['printed_by']);
        eq('wordpress', it85_read($id)['seo']['who_prints']['tags']['canonical']['printed_by']);
        $html = it_tp_front($id);
        lacks($html, '<meta name="description"');
        eq(1, preg_match_all('/<link rel=.canonical. href=/', $html), 'only WordPress prints a canonical');
        // A page can override it.
        it85_set($id, ['seo_override' => 'always']);
        has(it_tp_front($id), '<meta name="description" content="Standaard beschrijving">');
        eq('always', it85_meta($id, '_elho_page_seo_override'));

        // Refusals.
        $hash = it85_site()['state_hash'];
        err_call('admin', 'set_elho_settings', ['changes' => ['head_code' => '<script></script>'], 'expected_state_hash' => $hash], 'set_elho_code');
        err_call('admin', 'set_elho_settings', ['changes' => ['version' => '9.9.9'], 'expected_state_hash' => $hash], 'written by the plugin itself');
        err_call('admin', 'set_elho_settings', ['changes' => ['og_image' => 987656], 'expected_state_hash' => $hash], 'not an image in the media library');
        err_call('admin', 'set_elho_settings', ['changes' => ['provider_mode' => 'sometimes'], 'expected_state_hash' => $hash], 'auto | never | always');
        $on = err_call('admin', 'set_elho_settings', ['changes' => ['delete_data_on_uninstall' => true], 'expected_state_hash' => $hash], 'enable_elho_uninstall_data_removal');
        has($on->text, 'nothing was changed');
        eq(false, it85_option('oedh_divi5_delete_data_on_uninstall'));
        $canonical = ok_call('admin', 'set_elho_settings', ['changes' => ['canonical' => 'http://localhost:8089/', 'robots' => 'noindex,follow'], 'dry_run' => true])->data;
        has(implode(' ', $canonical['warnings']), 'almost never right');
        has(implode(' ', $canonical['warnings']), 'never prints it as a robots tag');

        // The uninstall switch: on is a dangerous change in two steps, off is a normal write.
        [$first, $second] = it24_confirm('admin', 'enable_elho_uninstall_data_removal', ['expected_state_hash' => $hash]);
        has($first->data['preview']['summary'], 'permanently removes its data');
        has($first->data['preview']['summary'], 'Nothing is deleted by this call itself');
        ok(!$second->isError, 'the confirmed call succeeds: ' . $second->text);
        eq(true, $second->data['delete_data_on_uninstall']);
        eq('yes', it85_option('oedh_divi5_delete_data_on_uninstall'));
        eq(true, it85_site()['uninstall']['delete_data_on_uninstall']);
        in_list('uninstall_deletes_data', array_column(ok_call('admin', 'audit_elho')->data['findings'], 'id'));
        err_call('admin', 'enable_elho_uninstall_data_removal', ['expected_state_hash' => it85_site()['state_hash']], 'already on');
        $off = ok_call('admin', 'set_elho_settings', ['changes' => ['delete_data_on_uninstall' => false], 'expected_state_hash' => it85_site()['state_hash']])->data;
        eq(true, $off['verified']);
        eq('no', it85_option('oedh_divi5_delete_data_on_uninstall'));
        // A restore never switches it on again (snapshot 0 holds the state with the switch on).
        $restore = ok_call('admin', 'restore_elho_settings', ['index' => 0, 'expected_state_hash' => it85_site()['state_hash']])->data;
        has(implode(' ', $restore['not_restored']), 'delete_data_on_uninstall');
        eq('no', it85_option('oedh_divi5_delete_data_on_uninstall'));

        // Undo of the defaults: back to the state before provider_mode never.
        $list = it85_site()['snapshots'];
        $index = null;
        foreach ($list as $entry) {
            if ($entry['source'] === 'set_elho_settings' && $index === null) {
                $index = $entry['index'];
            }
        }
        ok($index !== null, 'a snapshot of set_elho_settings exists');
        // The stored version is only read.
        ok(array_key_exists('stored_version', it85_site()));
    } finally {
        it85_reset_site();
    }
});

it85('elho.audit_seo_and_set_page_settings_with_a_real_seo_plugin', function () {
    if (!is_file(WP_PLUGIN_DIR . '/wordpress-seo/wp-seo.php')) {
        echo "         (info) Yoast SEO is not installed (no network in phase elho): the scenario with a real SEO plugin did not run.\n";
        return;
    }
    it85_reset_site();
    $id = it85_page('IT85 met Yoast');
    it85_set($id, ['meta_description' => 'IT85 Elho beschrijving van de pagina.', 'og_title' => 'IT85 Elho titel']);
    wp_cli('plugin activate wordpress-seo');
    try {
        // A first request lets Yoast finish its own setup.
        it_http('GET', '/');
        $read = it85_read($id);
        eq('Yoast SEO', $read['seo']['who_prints']['seo_plugin']);
        eq(false, $read['seo']['who_prints']['elho_prints_seo_tags']);
        eq('seo_plugin', $read['seo']['who_prints']['tags']['meta_description']['printed_by']);
        eq('seo_plugin', $read['seo']['who_prints']['tags']['og_title']['printed_by']);
        eq('Yoast SEO', it85_site()['seo_plugin_found']['name']);

        // Writing a value the SEO plugin prints warns.
        $dry = ok_call('admin', 'set_elho_page_settings', ['post_id' => $id, 'changes' => ['og_title' => 'IT85 nieuwe Elho titel', 'og_description' => 'IT85 Elho sociaal'], 'dry_run' => true])->data;
        $warnings = implode(' ', $dry['warnings']);
        has($warnings, 'og_title: Yoast SEO prints the tag with its own text');
        has($warnings, 'set_seo');

        // The front end: Yoast prints the tags; the Elho title is not printed, the Elho description only fills Yoast's empty one.
        $html = it_tp_front($id);
        lacks($html, 'IT85 Elho titel');
        eq(1, preg_match_all('/<meta name="description"/', $html), 'one description tag');
        has($html, 'IT85 Elho beschrijving van de pagina.', 'Yoast has no description for the page, so it prints the Elho text');
        eq(1, preg_match_all('/<link rel="canonical"/', $html), 'one canonical tag');

        // Both systems hold another value: audit_seo says so, and the front end shows the SEO plugin's.
        $seo = ok_call('admin', 'set_seo', ['post_id' => $id, 'description' => 'IT85 de beschrijving die in Yoast SEO staat, lang genoeg om als meta description te dienen voor deze testpagina van de site.'])->data;
        eq(true, $seo['verified']);
        $html = it_tp_front($id);
        has($html, 'IT85 de beschrijving die in Yoast SEO staat');
        lacks($html, 'IT85 Elho beschrijving van de pagina.');
        $audit = ok_call('admin', 'audit_seo', ['post_id' => $id])->data;
        ok(isset($audit['elho_seo']), 'audit_seo reports the Elho values');
        eq('seo_plugin', $audit['elho_seo']['who_prints']['meta_description']);
        eq('meta_description', $audit['elho_seo']['different_values'][0]['field']);
        eq('IT85 Elho beschrijving van de pagina.', $audit['elho_seo']['different_values'][0]['elho']);
        has($audit['elho_seo']['fix'], 'set_elho_page_settings');
        ok(isset($audit['checks']) && isset($audit['mcp_seo_score']), 'the audit itself is as before');

        // "always" next to the SEO plugin doubles the tags; the write and the audit say so.
        $always = it85_set($id, ['seo_override' => 'always']);
        has(implode(' ', $always['warnings']), 'both print SEO tags');
        $html = it_tp_front($id);
        eq(2, preg_match_all('/<meta name="description"/', $html), 'two description tags, as reported');
        eq(2, preg_match_all('/<link rel="canonical"/', $html), 'two canonical tags, as reported');
        has($html, '<meta property="og:title" content="IT85 Elho titel">');
        eq('elho_and_seo_plugin', it85_read($id)['seo']['who_prints']['tags']['meta_description']['printed_by']);
        $findings = array_column(ok_call('admin', 'audit_elho')->data['findings'], null, 'id');
        ok(isset($findings['seo_two_systems_pages']), 'always next to Yoast is reported: ' . implode(', ', array_keys($findings)));
        has($findings['seo_two_systems_pages']['what'], 'IT85 met Yoast');
        it85_set($id, ['seo_override' => 'auto']);
        $findings = array_column(ok_call('admin', 'audit_elho')->data['findings'], null, 'id');
        lacks(isset($findings['seo_two_systems_pages']) ? $findings['seo_two_systems_pages']['what'] : '', 'IT85 met Yoast', 'back on auto this page is not doubled');
        ok(isset($findings['seo_values_not_printed']), 'values Yoast overrides are reported: ' . implode(', ', array_keys($findings)));
        has($findings['seo_values_not_printed']['what'], 'IT85 met Yoast');
    } finally {
        wp_cli('plugin deactivate wordpress-seo');
    }
});

it85('elho.audit_finds_what_needs_attention', function () {
    it85_reset_site();
    it_site_code_reset();
    $clean = ok_call('admin', 'audit_elho')->data;
    eq(true, $clean['active']);
    eq(false, $clean['checked']['divi_5_loaded'], 'the stack has no Divi runtime');

    $code = it85_page('IT85 audit code');
    ok_call('admin', 'set_elho_code', ['post_id' => $code, 'footer' => '<script>window.it85Audit = 1;</script>', 'expected_state_hash' => it85_read($code)['state_hash']]);
    $rules = it85_page('IT85 audit regels');
    // A rule whose image was deleted afterwards (stored directly, as it would be left behind).
    update_post_meta($rules, '_elho_page_image_rules', [['attachment_id' => 987657, 'fetchpriority' => 'high', 'loading' => 'eager', 'decoding' => 'default', 'preload' => 'yes']]);
    update_post_meta($rules, '_elho_page_canonical', 'http://localhost:8089/elders/');
    $block = static function (array $attrs): string {
        return '<!-- wp:divi/placeholder --><!-- wp:divi/section {"builderVersion":"5.18.2"} --><!-- wp:elho/quote ' . json_encode($attrs + ['builderVersion' => '5.18.2']) . ' /--><!-- /wp:divi/section --><!-- /wp:divi/placeholder -->';
    };
    $value = static function (string $text): array {
        return ['innerContent' => ['desktop' => ['value' => $text]]];
    };
    $formA = make_post(['title' => 'IT85 formulier A', 'status' => 'publish', 'content' => $block(['recipientEmail' => $value('a@bedrijf.test')])]);
    $formB = make_post(['title' => 'IT85 formulier B', 'status' => 'publish', 'content' => $block(['recipientEmail' => $value('b@bedrijf.test'), 'confirmationEnabled' => $value('no')])]);
    $formC = make_post(['title' => 'IT85 formulier C', 'status' => 'publish', 'content' => $block(['formTitle' => $value('Zonder ontvanger')])]);
    $draft = make_post(['title' => 'IT85 formulier concept', 'status' => 'draft', 'content' => $block(['recipientEmail' => $value('c@bedrijf.test')])]);
    try {
        $audit = ok_call('admin', 'audit_elho')->data;
        $found = array_column($audit['findings'], null, 'id');
        foreach ($audit['findings'] as $finding) {
            ok(strlen($finding['fix']) > 15, $finding['id'] . ' has a fix');
        }
        eq('info', $found['page_code']['severity']);
        has($found['page_code']['what'], '"IT85 audit code" (' . $code . ') (footer)');
        eq('problem', $found['image_missing']['severity']);
        has($found['image_missing']['what'], 'attachment 987657 in image_rules[0]');
        eq('warning', $found['canonical_two_tags']['severity']);
        has($found['canonical_two_tags']['what'], 'IT85 audit regels');
        eq('warning', $found['quote_no_recipient']['severity']);
        has($found['quote_no_recipient']['what'], 'IT85 formulier C');
        has($found['quote_recipients_differ']['what'], 'a@bedrijf.test, b@bedrijf.test');
        lacks($found['quote_recipients_differ']['what'], 'c@bedrijf.test', 'a draft is not counted');
        // Without Divi's runtime the plugin registers no submit handler and creates no table: both are reported.
        eq('problem', $found['quote_cannot_submit']['severity']);
        eq('problem', $found['quote_table_missing']['severity']);
        // The form's dataLayer event has no tag on the front page of this stack.
        eq('warning', $found['quote_event_no_tag']['severity']);
        has($found['quote_event_no_tag']['what'], 'elho_quote_submit');
        ok(count($audit['quote_forms']) >= 4, 'every form is listed, drafts too');
        $byPost = array_column($audit['quote_forms'], null, 'post_id');
        eq('a@bedrijf.test', $byPost[$formA]['recipient']);
        eq(false, $byPost[$formB]['confirmation_to_visitor']);
        has($byPost[$formC]['recipient'], 'WordPress admin address');
        eq('draft', $byPost[$draft]['status']);
        eq(3, $audit['checked']['quote_forms_published']);
        eq(true, $audit['checked']['front_page_read']);
        ok($audit['counts']['problem'] >= 3);

        // Code in two places.
        ok_call('admin', 'set_site_code', ['label' => 'IT85 audit snippet', 'content' => '<meta name="it85-audit" content="1">']);
        $found = array_column(ok_call('admin', 'audit_elho')->data['findings'], null, 'id');
        eq('warning', $found['page_code_two_mechanisms']['severity']);
    } finally {
        foreach ([$formA, $formB, $formC, $draft, $rules, $code] as $post) {
            wp_delete_post($post, true);
        }
        it_site_code_reset();
    }
});
