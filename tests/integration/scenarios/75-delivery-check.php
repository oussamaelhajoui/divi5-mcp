<?php
// check_page_ready: the delivery check before a page is published. Pages are written straight to the database (as
// Divi stores them), so the check also sees modules the stack's fake Divi does not register. Uses tb_* helpers from
// 21-theme-builder.php for the header and footer.

/** One Divi block comment, the way Divi writes it ("<" and ">" as unicode escapes). */
function dc75_block(string $name, array $attrs = [], string $inner = ''): string
{
    $json = str_replace(['<', '>'], [IT_LT, IT_GT], (string) json_encode($attrs + ['builderVersion' => '5.18.2'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    return $inner === ''
        ? '<!-- wp:divi/' . $name . ' ' . $json . ' /-->'
        : '<!-- wp:divi/' . $name . ' ' . $json . ' -->' . $inner . '<!-- /wp:divi/' . $name . ' -->';
}

/** A wrapped page: one section > row > column holding the given module blocks (the first at path 0.0.0.0). */
function dc75_page(array $modules, array $o = []): int
{
    $content = '<!-- wp:divi/placeholder -->' . dc75_block('section', [], dc75_block('row', [], dc75_block('column', [], implode('', $modules)))) . '<!-- /wp:divi/placeholder -->';
    return make_post($o + ['content' => $content, 'title' => 'IT delivery', 'status' => 'draft', 'meta' => builder_meta()]);
}

function dc75_value($value): array
{
    return ['innerContent' => ['desktop' => ['value' => $value]]];
}

/** @return array<string, string[]> path => rules found there */
function dc75_by_path(array $findings, string $area = 'page'): array
{
    $out = [];
    foreach ($findings as $f) {
        if ($f['area'] === $area) {
            $out[$f['path']][] = $f['rule'];
        }
    }
    return $out;
}

scenario('delivery.page_with_every_kind_of_finding', function () {
    $draft = make_post(['title' => 'IT unpublished target', 'status' => 'draft', 'name' => 'it-delivery-draft']);
    $live = make_post(['title' => 'IT published target', 'status' => 'publish', 'name' => 'it-delivery-live']);
    $modules = [
        /* 0 */ dc75_block('button', ['button' => dc75_value(['text' => 'More', 'linkUrl' => '#'])]),
        /* 1 */ dc75_block('button', ['button' => dc75_value(['text' => 'Book now', 'linkUrl' => ''])]),
        /* 2 */ dc75_block('text', ['content' => dc75_value('<p>See <a href="javascript:void(0)">this</a>, <a href="">that</a> and <a href="/it-delivery-draft/">the new page</a>.</p>')]),
        /* 3 */ dc75_block('button', ['button' => dc75_value(['text' => 'Draft by id', 'linkUrl' => '/?page_id=' . $draft])]),
        /* 4 */ dc75_block('heading', ['title' => dc75_value('')]),
        /* 5 */ dc75_block('image', ['image' => dc75_value(['src' => '', 'alt' => ''])]),
        /* 6 */ dc75_block('blurb', ['module' => ['meta' => ['adminLabel' => ['desktop' => ['value' => 'Blurb']]]]]),
        /* 7 */ dc75_block('text', ['content' => dc75_value('<p>Lorem ipsum dolor sit amet.</p>')]),
        /* 8 */ dc75_block('heading', ['title' => dc75_value('Your Title Goes Here')]),
        /* 9 */ dc75_block('text', ['content' => dc75_value('<p>Your content goes here. Edit or remove this text inline or in the module Content settings.</p>')]),
        /* 10 */ dc75_block('image', ['image' => dc75_value(['src' => 'data:image/svg+xml;base64,PHN2ZyB3aWR0aD0iMTA4MCIgaGVpZ2h0PSI1NDAiIHZpZXdCb3g9IjAgMCAxMDgwIDU0MCI', 'alt' => 'x'])]),
        /* 11 */ dc75_block('image', ['image' => dc75_value(['src' => '/wp-content/uploads/2026/11/it-real.webp'])]),
        /* 12 */ dc75_block('contact-form', ['title' => dc75_value('Contact us')]),
        /* 13 */ dc75_block('button', ['button' => dc75_value(['text' => 'Click Here', 'linkUrl' => '/it-delivery-live/'])]),
        /* 14 */ dc75_block('text', ['content' => dc75_value('<p>A real sentence with a <a href="/it-delivery-live/">good link</a>.</p>')]),
    ];
    $id = dc75_page($modules);
    $before = md5_of($id);
    try {
        $out = ok_call('admin', 'check_page_ready', ['post_id' => $id])->data;
        eq($id, $out['post_id']);
        eq('draft', $out['status']);
        eq(false, $out['ready']);
        eq(['page'], $out['checked']);
        has($out['next_step'], 'Not ready');

        $by = dc75_by_path($out['findings']);
        eq(['link_placeholder'], $by['0.0.0.0'], 'button to #');
        eq(['button_no_url'], $by['0.0.0.1'], 'button without a url');
        eq(['link_javascript', 'link_empty', 'link_unpublished'], $by['0.0.0.2'], 'links in a text');
        eq(['link_unpublished'], $by['0.0.0.3'], 'link to a draft by id');
        eq(['empty_module'], $by['0.0.0.4'], 'heading without text');
        eq(['image_missing'], $by['0.0.0.5'], 'image without source');
        eq(['empty_module'], $by['0.0.0.6'], 'blurb without anything');
        eq(['placeholder_text'], $by['0.0.0.7'], 'lorem ipsum');
        eq(['placeholder_text'], $by['0.0.0.8'], 'Divi default title');
        eq(['placeholder_text'], $by['0.0.0.9'], 'Divi default body');
        eq(['placeholder_image'], $by['0.0.0.10'], 'Divi placeholder image');
        eq(['image_no_alt'], $by['0.0.0.11'], 'image without alt');
        eq(['form_no_recipient'], $by['0.0.0.12'], 'contact form without recipient');
        eq(['placeholder_label'], $by['0.0.0.13'], 'Click Here');
        ok(!isset($by['0.0.0.14']), 'a good text with a link to a published page has no finding');

        $levels = [];
        foreach ($out['findings'] as $f) {
            foreach (['level', 'rule', 'area', 'path', 'module', 'message', 'fix'] as $key) {
                ok(isset($f[$key]) && is_string($f[$key]), 'every finding has ' . $key);
            }
            ok(in_array($f['level'], ['error', 'warning'], true), 'level is error or warning');
            ok(strlen($f['fix']) > 15, 'every finding says how to fix it');
            $levels[$f['rule']] = $f['level'];
        }
        eq('warning', $levels['image_no_alt'], 'a missing alt text is the lower level');
        eq('warning', $levels['placeholder_label']);
        foreach (['link_placeholder', 'link_javascript', 'link_empty', 'link_unpublished', 'button_no_url', 'empty_module', 'image_missing', 'placeholder_text', 'placeholder_image', 'form_no_recipient'] as $rule) {
            eq('error', $levels[$rule], $rule . ' is an error');
        }
        eq(14, $out['errors']);
        eq(2, $out['warnings']);
        // Errors come first.
        $seenWarning = false;
        foreach ($out['findings'] as $f) {
            ok(!($seenWarning && $f['level'] === 'error'), 'errors are listed before warnings');
            $seenWarning = $seenWarning || $f['level'] === 'warning';
        }
        $json = json_encode($out);
        has($json, 'IT unpublished target', 'the unpublished page is named');
        has($json, 'status \"draft\"');
        eq($before, md5_of($id), 'the check changes nothing');

        // An editor can run it; a subscriber cannot.
        eq(false, ok_call('editor', 'check_page_ready', ['post_id' => $id])->data['ready']);
        $refused = call('subscriber', 'check_page_ready', ['post_id' => $id]);
        ok($refused->isError || $refused->rpcError !== null, 'a subscriber is refused');
        // Somebody else's draft is not revealed: an author's page linking to the admin's draft gets no finding about it.
        $own = dc75_page([dc75_block('text', ['content' => dc75_value('<p>See <a href="/it-delivery-draft/">the new page</a>.</p>')])], ['author' => (int) It::$creds['author']['id'], 'type' => 'post']);
        $asAuthor = ok_call('author', 'check_page_ready', ['post_id' => $own])->data;
        eq([], $asAuthor['findings'], 'an author learns nothing about a draft they may not read');
        eq(1, ok_call('admin', 'check_page_ready', ['post_id' => $own])->data['errors'], 'an administrator sees the dead link');
        wp_delete_post($own, true);
        err_call('admin', 'check_page_ready', [], '"post_id" is required');
        err_call('admin', 'check_page_ready', ['post_id' => 99999999], 'No post with ID');
    } finally {
        wp_delete_post($id, true);
        wp_delete_post($draft, true);
        wp_delete_post($live, true);
    }
});

scenario('delivery.clean_page_is_ready', function () {
    $live = make_post(['title' => 'IT published target', 'status' => 'publish', 'name' => 'it-delivery-live']);
    $modules = [
        dc75_block('heading', ['title' => dc75_value('Bike repair in one day')]),
        dc75_block('text', ['content' => dc75_value('<p>We repair every bike. <a href="/it-delivery-live/">Our prices</a>, <a href="#contact">contact</a> or <a href="tel:+31201234567">call us</a>.</p>')]),
        dc75_block('image', ['image' => dc75_value(['src' => '/wp-content/uploads/2026/11/it-real.webp', 'alt' => 'The workshop'])]),
        dc75_block('button', ['button' => dc75_value(['text' => 'See our prices', 'linkUrl' => home_url('/it-delivery-live/')])]),
        dc75_block('button', ['button' => dc75_value(['text' => 'Open the menu']), 'module' => ['decoration' => ['interactions' => ['desktop' => ['value' => ['interactions' => [['trigger' => 'click']]]]]]]]),
        dc75_block('blurb', ['title' => dc75_value('Fast'), 'content' => dc75_value('<p>Ready the same day.</p>')]),
        dc75_block('contact-form', ['title' => dc75_value('Contact us'), 'email' => ['advanced' => ['receiver' => ['desktop' => ['value' => 'owner@it-delivery.test']]]]]),
    ];
    $id = dc75_page($modules);
    try {
        $out = ok_call('admin', 'check_page_ready', ['post_id' => $id])->data;
        eq([], $out['findings'], 'a clean page has no findings: ' . json_encode($out['findings']));
        eq(true, $out['ready']);
        eq(0, $out['errors']);
        eq(0, $out['warnings']);
        has($out['next_step'], 'get_preview_link');
        lacks(json_encode($out), 'owner@it-delivery.test', 'the recipient address is not returned');

        // Only warnings: still ready.
        $warn = dc75_page([dc75_block('image', ['image' => dc75_value(['src' => '/wp-content/uploads/2026/11/it-real.webp'])])]);
        $w = ok_call('admin', 'check_page_ready', ['post_id' => $warn])->data;
        eq(true, $w['ready']);
        eq(1, $w['warnings']);
        wp_delete_post($warn, true);

        // A page without a layout is not ready.
        $empty = make_post(['title' => 'IT delivery empty', 'status' => 'draft']);
        $e = ok_call('admin', 'check_page_ready', ['post_id' => $empty])->data;
        eq(false, $e['ready']);
        eq('page_empty', $e['findings'][0]['rule']);
        wp_delete_post($empty, true);
    } finally {
        wp_delete_post($id, true);
        wp_delete_post($live, true);
    }
});

scenario('delivery.header_and_footer_on_request', function () {
    tb_reset();
    $id = dc75_page([dc75_block('text', ['content' => dc75_value('<p>A real page.</p>')])]);
    $other = dc75_page([dc75_block('text', ['content' => dc75_value('<p>Another real page.</p>')])]);
    try {
        $site = tb_site();
        // Without the flag only the page is checked.
        $plain = ok_call('admin', 'check_page_ready', ['post_id' => $id])->data;
        eq(['page'], $plain['checked']);
        ok(!isset($plain['theme_builder']), 'no Theme Builder report unless asked');

        // Site-wide header and footer are fine.
        $out = ok_call('admin', 'check_page_ready', ['post_id' => $id, 'include_theme_builder' => true])->data;
        eq(['page', 'header', 'footer'], $out['checked']);
        eq(true, $out['ready']);
        eq($site['default'], $out['theme_builder']['template']['id']);
        eq(true, $out['theme_builder']['template']['default']);
        eq($site['header'], $out['theme_builder']['header']['layout_id']);
        eq($site['footer'], $out['theme_builder']['footer']['layout_id']);

        // Break the footer (written to the database like Divi stores it) and give this page its own header.
        $db = it_wpdb();
        $footer = '<!-- wp:divi/placeholder -->' . dc75_block('section', [], dc75_block('row', [], dc75_block('column', [],
            dc75_block('text', ['content' => dc75_value('<p>FOOTER-SITE <a href="#">Privacy</a></p>')])))) . '<!-- /wp:divi/placeholder -->';
        $db->update($db->posts, ['post_content' => $footer], ['ID' => $site['footer']]);
        clean_post_cache($site['footer']);
        $own = tb_page_template($id, 'Lorem ipsum header');
        $ownHeader = (int) $own['layouts']['header']['layout_id'];

        $out = ok_call('admin', 'check_page_ready', ['post_id' => $id, 'include_theme_builder' => true])->data;
        eq(false, $out['ready']);
        eq((int) $own['template_id'], $out['theme_builder']['template']['id'], 'the template of this page applies, not the default');
        eq($ownHeader, $out['theme_builder']['header']['layout_id']);
        eq($site['footer'], $out['theme_builder']['footer']['layout_id'], 'the global footer');
        eq(['0.0.0.0' => ['placeholder_text']], dc75_by_path($out['findings'], 'header'));
        eq(['0.0.0.0' => ['link_placeholder']], dc75_by_path($out['findings'], 'footer'));
        foreach ($out['findings'] as $f) {
            eq($f['area'] === 'header' ? $ownHeader : $site['footer'], $f['layout_id'], 'a header or footer finding names its layout');
        }

        // Another page gets the default header (fine) and the same broken footer.
        $o = ok_call('admin', 'check_page_ready', ['post_id' => $other, 'include_theme_builder' => true])->data;
        eq($site['default'], $o['theme_builder']['template']['id']);
        eq([], dc75_by_path($o['findings'], 'header'));
        eq(['0.0.0.0' => ['link_placeholder']], dc75_by_path($o['findings'], 'footer'));

        // An editor may not read the Theme Builder: the page is checked, the header and footer are not, and it says so.
        $ed = ok_call('editor', 'check_page_ready', ['post_id' => $id, 'include_theme_builder' => true])->data;
        eq(['page'], $ed['checked']);
        eq(false, $ed['theme_builder']['checked']);
        has($ed['theme_builder']['note'], 'edit_theme_options');
        eq(true, $ed['ready']);

        // No templates at all: the theme's own header and footer, said plainly.
        tb_reset();
        $none = ok_call('admin', 'check_page_ready', ['post_id' => $id, 'include_theme_builder' => true])->data;
        eq(['page'], $none['checked']);
        eq(null, $none['theme_builder']['template']);
        eq('theme', $none['theme_builder']['header']['state']);
    } finally {
        tb_reset();
        wp_delete_post($id, true);
        wp_delete_post($other, true);
    }
});

scenario('delivery.listed_and_in_the_guide', function () {
    in_list('check_page_ready', tool_names('admin'));
    in_list('check_page_ready', tool_names('editor'));
    $topic = ok_call('admin', 'get_authoring_guide', ['topic' => 'delivery'])->text;
    has($topic, 'Run check_page_ready before a page is published');
    has($topic, 'include_theme_builder');
});
