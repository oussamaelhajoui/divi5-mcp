<?php
// Design system, design examples, validator rules, guide, response extras.

const IT_DESIGN = [
    'colors' => ['primary' => '#0b5cad', 'secondary' => '#3b82c4', 'accent' => '#e8590c', 'dark' => '#102a43', 'light' => '#f0f4f8', 'text' => '#1a1a1a', 'muted' => '#6b7c8f'],
    'fonts' => ['heading' => 'Rubik', 'body' => 'Lato', 'heading_weight' => '700', 'body_weight' => '400'],
    'type_scale' => [
        'h1' => ['desktop' => '56px', 'tablet' => '44px', 'phone' => '34px'],
        'h2' => ['desktop' => '40px', 'tablet' => '34px', 'phone' => '28px'],
        'h3' => ['desktop' => '28px', 'tablet' => '24px', 'phone' => '22px'],
        'body' => ['desktop' => '18px', 'tablet' => '17px', 'phone' => '16px'],
    ],
    'section_padding' => ['desktop' => '90px', 'tablet' => '60px', 'phone' => '40px'],
    'content_width' => '1140px',
    'radius' => '10px',
    'button' => ['background' => '#e8590c', 'text_color' => '#ffffff', 'radius' => '10px', 'padding' => '14px 32px', 'uppercase' => false],
    'tone' => 'Vriendelijk en vakkundig',
];

/** Converts an object-decoded get_page outline node into a layout spec (module, attrs, children), keeping [] and {}. */
function it_outline_to_spec($node): array
{
    $spec = ['module' => $node->module];
    if (isset($node->attrs)) {
        $spec['attrs'] = $node->attrs;
    }
    if (!empty($node->children)) {
        $spec['children'] = array_map('it_outline_to_spec', $node->children);
    }
    return $spec;
}

function it_text_spec(string $html, ?string $scheme): array
{
    $attrs = ['content' => ['innerContent' => ['desktop' => ['value' => $html]]]];
    if ($scheme !== null) {
        $attrs['module'] = ['advanced' => ['text' => ['text' => ['desktop' => ['value' => ['color' => $scheme]]]]]];
    }
    return ['module' => 'divi/text', 'attrs' => $attrs];
}

/** A one-section layout; $sectionAttrs go on the section (for example a background colour). */
function it_band(array $text, array $sectionAttrs = []): array
{
    $section = ['module' => 'divi/section', 'children' => [['module' => 'divi/row', 'children' => [['module' => 'divi/column', 'children' => [$text]]]]]];
    if ($sectionAttrs) {
        $section['attrs'] = $sectionAttrs;
    }
    return [$section];
}

function it_bg(string $color): array
{
    return ['module' => ['decoration' => ['background' => ['desktop' => ['value' => ['color' => $color]]]]]];
}

scenario('design.system_get_set_reset', function () {
    delete_option('divi5_mcp_design_system');
    try {
        $d = ok_call('admin', 'get_design_system')->data;
        eq(false, $d['configured']);
        ok(isset($d['suggestion']) && is_array($d['suggestion']), 'a suggestion is offered');
        ok(!empty($d['note']), 'note explains that the suggestion is not stored');
        eq(false, get_option('divi5_mcp_design_system', false) !== false && get_option('divi5_mcp_design_system') !== [], 'the suggestion is not stored');

        $set = ok_call('admin', 'set_design_system', IT_DESIGN)->data;
        eq(true, $set['configured']);
        eq('#0b5cad', $set['design_system']['colors']['primary']);
        eq('Rubik', $set['design_system']['fonts']['heading']);
        eq('90px', $set['design_system']['section_padding']['desktop']);
        eq(false, $set['design_system']['button']['uppercase']);
        $get = ok_call('editor', 'get_design_system')->data;
        eq(true, $get['configured']);
        eq($set['design_system'], $get['design_system'], 'what was stored is what is returned (editors may read)');

        // Refusals name what is valid and change nothing.
        $e = err_call('admin', 'set_design_system', ['colors' => ['primary' => 'blauw']]);
        has($e->text, 'primary');
        $e = err_call('admin', 'set_design_system', ['colors' => ['roze' => '#ffffff']]);
        has($e->text, 'roze');
        has($e->text, 'primary', 'lists the valid colour keys');
        $e = err_call('admin', 'set_design_system', ['section_padding' => ['desktop' => 'veel']]);
        has($e->text, 'desktop');
        err_call('admin', 'set_design_system', ['radius' => 'rond']);
        err_call('admin', 'set_design_system', ['content_width' => '12 meter']);
        err_call('admin', 'set_design_system', ['fonts' => ['heading' => 'Rubik; drop table']]);
        $e = err_call('admin', 'set_design_system', ['kleuren' => ['primary' => '#ffffff']], 'Unknown argument');
        has($e->text, 'colors', 'lists the valid keys');
        err_call('admin', 'set_design_system', [], 'Nothing to change');
        err_call('admin', 'set_design_system', ['reset' => true, 'radius' => '4px'], 'cannot be combined');
        err_call('editor', 'set_design_system', ['colors' => ['primary' => '#000000']], 'manage_options');
        err_call('author', 'set_design_system', ['radius' => '4px'], 'manage_options');
        eq($set['design_system'], ok_call('admin', 'get_design_system')->data['design_system'], 'refused calls changed nothing');

        // A partial update merges key by key; null removes a key.
        $merged = ok_call('admin', 'set_design_system', ['colors' => ['accent' => '#ff6600'], 'radius' => '4px'])->data['design_system'];
        eq('#ff6600', $merged['colors']['accent']);
        eq('#0b5cad', $merged['colors']['primary'], 'other colours kept');
        eq('Lato', $merged['fonts']['body'], 'fonts kept');
        eq('4px', $merged['radius']);
        $removed = ok_call('admin', 'set_design_system', ['colors' => ['muted' => null]])->data['design_system'];
        ok(!isset($removed['colors']['muted']), 'null removes a key');

        // reset clears everything.
        $reset = ok_call('admin', 'set_design_system', ['reset' => true])->data;
        eq(false, $reset['configured']);
        $after = ok_call('admin', 'get_design_system')->data;
        eq(false, $after['configured']);
        ok(isset($after['suggestion']));
    } finally {
        delete_option('divi5_mcp_design_system');
    }
});

scenario('design.examples_validate_and_create', function () {
    delete_option('divi5_mcp_design_system');
    try {
        err_call('admin', 'get_design_example', ['kind' => 'banner'], 'Unknown kind');
        // Without a design system the example says which stand-ins it used.
        $plain = ok_call('admin', 'get_design_example', ['kind' => 'hero'])->data;
        ok(count($plain['used_defaults']) > 0, 'used_defaults lists the neutral stand-ins');

        ok_call('admin', 'set_design_system', IT_DESIGN);
        foreach (['hero', 'two_column_cards', 'cta_band', 'split_image_text', 'feature_grid', 'testimonial_band', 'contact_band'] as $kind) {
            $ex = ok_call('admin', 'get_design_example', ['kind' => $kind]);
            eq($kind, $ex->data['kind']);
            ok($ex->data['explanation'] !== '', "$kind: explanation");
            eq([], $ex->data['used_defaults'], "$kind: built entirely from the stored design system");
            $layout = $ex->obj->layout;
            ok(is_array($layout) && count($layout) >= 1, "$kind: layout");
            $raw = json_encode($layout, JSON_UNESCAPED_SLASHES);
            if (strpos($raw, 'REPLACE_WITH_IMPORTED_MEDIA_URL') !== false) {
                // The placeholder is refused until a real library url replaces it.
                $refused = ok_call('admin', 'validate_layout', ['layout' => $layout]);
                has(implode(' ', $refused->data['errors']), 'REPLACE_WITH_IMPORTED_MEDIA_URL', "$kind: placeholder is an error");
                err_call('admin', 'create_page', ['title' => 'Placeholder ' . $kind, 'layout' => $layout], 'REPLACE_WITH_IMPORTED_MEDIA_URL');
                $layout = json_decode(str_replace('REPLACE_WITH_IMPORTED_MEDIA_URL', 'http://wordpress/wp-content/uploads/it-fixtures/testfoto.jpg', $raw));
                $raw = json_encode($layout, JSON_UNESCAPED_SLASHES);
            }
            if (strpos($raw, 'REPLACE:') !== false) {
                // The "REPLACE:" instructions are refused until real copy replaces them.
                $refused = ok_call('admin', 'validate_layout', ['layout' => $layout]);
                has(implode(' ', $refused->data['errors']), 'REPLACE:', "$kind: REPLACE: instruction is an error");
                err_call('admin', 'create_page', ['title' => 'Instructie ' . $kind, 'layout' => $layout], 'REPLACE:');
                $layout = json_decode(str_replace('REPLACE:', 'Echte tekst:', $raw));
            }

            $v = ok_call('admin', 'validate_layout', ['layout' => $layout]);
            eq([], $v->data['errors'], "$kind: validate_layout errors");
            $colourWarnings = array_filter($v->data['warnings'], function ($w) {
                return stripos($w, 'colour scheme') !== false || stripos($w, 'invisible') !== false || stripos($w, 'hard to read') !== false;
            });
            eq([], array_values($colourWarnings), "$kind: text colour warnings");
            lacks(implode(' ', $v->data['warnings']), 'builderVersion', "$kind: builderVersion is never an unknown key");

            $created = ok_call('admin', 'create_page', ['title' => 'Voorbeeld ' . $kind, 'layout' => $layout]);
            $id = $created->data['post_id'];
            eq(true, $created->data['saved']);
            eq(true, $created->data['render']['ok'], "$kind: render check");
            $content = content_of($id);
            $html = do_blocks($content);
            ok(strlen(trim($html)) > 0, "$kind: do_blocks renders something");
            $used = 0;
            foreach (['#0b5cad', '#e8590c', '#102a43', '#f0f4f8'] as $colour) {
                $used += substr_count(strtolower($content), $colour);
            }
            ok($used > 0, "$kind: the stored design system colours are used in the page");
            ok(stripos($content, 'Rubik') !== false || stripos($content, 'Lato') !== false, "$kind: the design system fonts are used");
            ok(strpos($content, '90px') !== false, "$kind: the design system section padding is used");
            // The explicit padding for the other devices is there too.
            ok(strpos($content, '60px') !== false && strpos($content, '40px') !== false, "$kind: tablet and phone padding");
            // The created page validates as its own replacement (no errors).
            $again = ok_call('admin', 'validate_layout', ['layout' => $layout, 'post_id' => $id]);
            eq([], $again->data['errors']);
        }
        err_call('subscriber', 'get_design_example', ['kind' => 'hero']);
    } finally {
        delete_option('divi5_mcp_design_system');
    }
});

scenario('validator.fullwidth_and_text_colour_rules', function () {
    // divi/fullwidth-* in a regular section is refused with guidance.
    $fw = [['module' => 'divi/section', 'children' => [['module' => 'divi/fullwidth-header']]]];
    $v = ok_call('admin', 'validate_layout', ['layout' => $fw]);
    ok(count($v->data['errors']) >= 1, 'fullwidth-header in a regular section is an error');
    $msg = implode(' ', $v->data['errors']);
    has($msg, 'fullwidth section');
    has($msg, 'divi/row', 'the message says what to build instead');
    $page = builder_page();
    $h = get_page_data('admin', $page)['content_hash'];
    $e = err_call('admin', 'insert_module', ['post_id' => $page, 'parent_path' => '0', 'node' => ['module' => 'divi/fullwidth-header'], 'expected_content_hash' => $h], 'fullwidth');
    has($e->text, 'Nothing was saved');
    eq(IT_FIXTURE_MD5, md5_of($page));
    err_call('admin', 'create_page', ['title' => 'x', 'layout' => $fw], 'fullwidth');

    // "dark" text scheme (renders LIGHT text) on a white / default background: invisible.
    $w = ok_call('admin', 'validate_layout', ['layout' => it_band(it_text_spec('<p>Tekst</p>', 'dark'))])->data;
    eq([], $w['errors']);
    $joined = implode("\n", $w['warnings']);
    has($joined, 'invisible', 'dark scheme on a section without background');
    has($joined, 'divi/text', 'the warning names the module');
    // on a light colour too
    has(implode("\n", ok_call('admin', 'validate_layout', ['layout' => it_band(it_text_spec('<p>Tekst</p>', 'dark'), it_bg('#f5f5f5'))])->data['warnings']), 'invisible');
    // "light" scheme (renders DARK text) on a dark colour: invisible.
    $dark = ok_call('admin', 'validate_layout', ['layout' => it_band(it_text_spec('<p>Tekst</p>', 'light'), it_bg('#0b1f3a'))])->data;
    has(implode("\n", $dark['warnings']), 'invisible', 'light scheme on a dark section colour');

    // The right combinations and "omitted when in doubt" are quiet.
    foreach ([
        'dark on dark' => it_band(it_text_spec('<p>Tekst</p>', 'dark'), it_bg('#0b1f3a')),
        'light on white' => it_band(it_text_spec('<p>Tekst</p>', 'light'), it_bg('#ffffff')),
        'light on default' => it_band(it_text_spec('<p>Tekst</p>', 'light')),
        'no scheme on dark' => it_band(it_text_spec('<p>Tekst</p>', null), it_bg('#0b1f3a')),
        'no scheme on default' => it_band(it_text_spec('<p>Tekst</p>', null)),
    ] as $label => $layout) {
        $r = ok_call('admin', 'validate_layout', ['layout' => $layout])->data;
        eq([], $r['errors'], "$label: errors");
        $bad = array_filter($r['warnings'], function ($x) { return stripos($x, 'invisible') !== false || stripos($x, 'hard to read') !== false; });
        eq([], array_values($bad), "$label: no colour warning");
    }

    // The real stored page has no such warnings, not as a layout, not as an edit.
    $d = ok_call('admin', 'get_page', ['post_id' => $page]);
    $spec = array_map('it_outline_to_spec', $d->obj->outline);
    $real = ok_call('admin', 'validate_layout', ['layout' => $spec, 'post_id' => $page])->data;
    eq([], $real['errors'], 'the real page validates');
    $suspicious = array_filter($real['warnings'], function ($x) { return stripos($x, 'invisible') !== false || stripos($x, 'colour scheme') !== false || stripos($x, 'hard to read') !== false || stripos($x, 'builderVersion') !== false; });
    eq([], array_values($suspicious), 'no colour or builderVersion warnings on the real page');
    $edit = ok_call('admin', 'update_module', ['post_id' => $page, 'path' => '0.0.0.0', 'attrs' => ['content' => ['innerContent' => ['desktop' => ['value' => '<h2>Binnenkort online</h2>']]]], 'expected_content_hash' => $d->data['content_hash']]);
    $suspicious = array_filter($edit->data['warnings'], function ($x) { return stripos($x, 'invisible') !== false || stripos($x, 'hard to read') !== false || stripos($x, 'builderVersion') !== false; });
    eq([], array_values($suspicious), 'no colour or builderVersion warnings after an edit of the real page');
});

scenario('validator.builderversion_is_never_unknown', function () {
    // divi/blurb is registered by the fake Divi WITHOUT builderVersion among its attributes (like the real modules), while
    // the server stamps builderVersion on every new node itself.
    $blurb = ['module' => 'divi/blurb', 'attrs' => ['content' => ['innerContent' => ['desktop' => ['value' => 'x']]]]];
    $layout = [['module' => 'divi/section', 'children' => [['module' => 'divi/row', 'children' => [['module' => 'divi/column', 'children' => [$blurb]]]]]]];
    $out = ok_call('admin', 'create_page', ['title' => 'Blurb', 'layout' => $layout]);
    has(content_of($out->data['post_id']), '"builderVersion":"5.18.2"', 'builderVersion is stamped');
    lacks(implode(' ', $out->data['warnings']), 'builderVersion', 'create_page warnings');
    $page = $out->data['post_id'];
    $h = $out->data['content_hash'];
    $ins = ok_call('admin', 'insert_module', ['post_id' => $page, 'parent_path' => '0.0.0', 'node' => $blurb, 'expected_content_hash' => $h]);
    lacks(implode(' ', $ins->data['warnings']), 'builderVersion', 'insert_module warnings');
    $dry = ok_call('admin', 'validate_layout', ['layout' => $layout])->data;
    lacks(implode(' ', $dry['warnings']), 'builderVersion', 'validate_layout warnings');
    // A genuinely unknown key is still reported.
    $odd = $blurb;
    $odd['attrs']['kleurtje'] = 'rood';
    $dry = ok_call('admin', 'validate_layout', ['layout' => [['module' => 'divi/section', 'children' => [['module' => 'divi/row', 'children' => [['module' => 'divi/column', 'children' => [$odd]]]]]]]])->data;
    has(implode(' ', $dry['warnings']), 'kleurtje', 'real unknown keys are still reported');
});

scenario('guide.design_seo_and_size', function () {
    delete_option('divi5_mcp_design_system');
    $t = hrtime(true);
    $guide = ok_call('admin', 'get_authoring_guide');
    $ms = (hrtime(true) - $t) / 1e6;
    $text = $guide->text;
    echo sprintf("         (info) guide: %d characters, %d ms\n", mb_strlen($text), $ms);
    ok(mb_strlen($text) < 32000, 'guide under 32,000 characters, is ' . mb_strlen($text));
    ok(strlen($text) <= 30000, 'guide within 30000 bytes, is ' . strlen($text));
    ok(strpos($text, 'the module list was shortened') === false, 'module list not shortened');
    has($text, 'Before using the tools of a topic, call get_authoring_guide with that topic.', 'topic list');
    ok(preg_match('//u', $text) === 1, 'valid UTF-8');
    ok($ms < 3000, 'guide answers within 3 s, took ' . (int) $ms . ' ms');
    has($text, 'Design rules');
    has($text, "This site's design system", 'the design-system block');
    has($text, 'SEO workflow', 'SEO workflow (SEO tools are registered)');
    has($text, 'get_design_example');
    has($text, 'get_preview_link');
    has($text, 'validate_layout');
    preg_match_all('#divi/[a-z][a-z-]+#', $text, $m);
    ok(count(array_unique($m[0])) >= 10, 'the guide names at least 10 modules, got ' . count(array_unique($m[0])));
    // The module list itself: every module of the fake Divi appears.
    foreach (['divi/section', 'divi/row', 'divi/column', 'divi/text', 'divi/image', 'divi/button', 'divi/divider', 'divi/signup', 'divi/heading', 'divi/fullwidth-header', 'divi/row-inner', 'divi/column-inner'] as $module) {
        has($text, $module, 'module list');
    }

    // With a configured design system the block shows the stored values instead of a suggestion.
    ok_call('admin', 'set_design_system', IT_DESIGN);
    try {
        $with = ok_call('admin', 'get_authoring_guide')->text;
        has($with, '#e8590c', 'stored accent colour in the guide');
        has($with, 'Rubik');
        ok(mb_strlen($with) < 32000, 'still under 32,000 characters');
    } finally {
        delete_option('divi5_mcp_design_system');
    }

    // Guide for an editor (no manage_options) works too.
    ok(mb_strlen(ok_call('editor', 'get_authoring_guide')->text) > 2000);
});

scenario('responses.next_step_and_modified', function () {
    $created = ok_call('admin', 'create_page', ['title' => 'Stap voor stap', 'layout' => layout_of(['<p>x</p>'])]);
    ok(!empty($created->data['next_step']), 'create_page has next_step');
    has($created->data['next_step'], 'get_preview_link');
    $id = $created->data['post_id'];
    $page = get_page_data('admin', $id);
    eq('draft', $page['status']);
    ok(preg_match('/^\d{4}-\d\d-\d\d/', $page['modified']) === 1 && strpos($page['modified'], '0000-00-00') !== 0, 'a draft has a real modified date, got ' . $page['modified']);
    $listed = null;
    foreach (ok_call('admin', 'list_content', ['status' => 'draft', 'per_page' => 100])->data['items'] as $item) {
        if ($item['id'] === $id) {
            $listed = $item;
        }
    }
    ok($listed !== null && strpos($listed['modified'], '0000-00-00') !== 0, 'list_content shows a real modified date too');

    $r = ok_call('admin', 'replace_page', ['post_id' => $id, 'layout' => layout_of(['<p>y</p>']), 'expected_content_hash' => $page['content_hash']]);
    ok(!empty($r->data['next_step']), 'replace_page has next_step');
    has($r->data['next_step'], 'get_preview_link');
    // Edits do not need to repeat it, but if present it must be the same pointer.
    $e = ok_call('admin', 'set_page_meta', ['post_id' => $id, 'title' => 'Nieuwe stap']);
    ok(!isset($e->data['next_step']) || strpos($e->data['next_step'], 'get_preview_link') !== false);
});

scenario('tools.list_phase2_tools', function () {
    $admin = tool_names('admin');
    foreach (['get_design_system', 'set_design_system', 'get_design_example', 'get_preview_link', 'get_seo', 'set_seo', 'audit_seo'] as $name) {
        in_list($name, $admin);
    }
    // Schemas of the new tools in detail (tools.schema_sanity checks every tool generically).
    $r = rpc('admin', 'tools/list');
    $byName = [];
    foreach ($r->obj->result->tools as $tool) {
        $byName[$tool->name] = $tool;
    }
    eq(['post_id'], $byName['get_preview_link']->inputSchema->required);
    eq(['kind'], $byName['get_design_example']->inputSchema->required);
    eq(['hero', 'two_column_cards', 'cta_band', 'split_image_text', 'feature_grid', 'testimonial_band', 'contact_band', 'faq_accordion', 'process_steps', 'gallery_band', 'before_after', 'contact_form', 'header_solid', 'header_transparent', 'header_split', 'footer_columns'], $byName['get_design_example']->inputSchema->properties->kind->enum);
    eq('array', $byName['set_seo']->inputSchema->properties->additional_keyphrases->type);
    eq('string', $byName['set_seo']->inputSchema->properties->additional_keyphrases->items->type);
    ok(isset($byName['set_design_system']->inputSchema->properties->colors) && !isset($byName['set_design_system']->inputSchema->required), 'set_design_system: no required argument');

    foreach (['get_design_system', 'get_design_example', 'get_preview_link', 'get_seo', 'set_seo', 'audit_seo'] as $name) {
        in_list($name, tool_names('editor'), 'editor');
        in_list($name, tool_names('author'), 'author');
    }
    not_in_list('set_design_system', tool_names('editor'), 'set_design_system needs manage_options');
    not_in_list('set_design_system', tool_names('author'));
    eq([], tool_names('subscriber'), 'a subscriber sees none of the write tools');
    foreach (['set_design_system', 'set_seo', 'get_preview_link', 'create_page'] as $tool) {
        err_call('subscriber', $tool, ['post_id' => 1, 'title' => 'x', 'layout' => []]);
    }
});
