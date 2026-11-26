<?php
// 0.7.0: get_module_starter, container/item rules, the module chooser in the guide, structure hints in audit_seo,
// and the design examples that sit on a purpose-built module (faq_accordion, process_steps, ...).
// The fake Divi registers divi/accordion + accordion-item and divi/icon-list + icon-list-item with settings.childrenName
// (mu-plugins/fake-divi.php and fake-divi-module-api.php); it has no gallery, before-after-image or timeline.

/** A starter node (stdClass) with the REPLACE: instructions swapped for copy, ready for insert_module. */
function it_filled_node($node)
{
    return json_decode(str_replace('REPLACE:', 'Echte tekst:', json_encode($node, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
}

scenario('v070.starter_accordion_inserts_into_a_page', function () {
    $r = ok_call('admin', 'get_module_starter', ['module' => 'divi/accordion', 'items' => 3]);
    $d = $r->data;
    eq('divi/accordion', $d['node']['module']);
    eq('divi/accordion-item', $d['children_module']);
    eq(3, count($d['node']['children']));
    eq('divi/accordion-item', $d['node']['children'][0]['module']);
    eq('REPLACE: Title 1', $d['node']['children'][0]['attrs']['title']['innerContent']['desktop']['value']);
    eq('REPLACE: Content 3', $d['node']['children'][2]['attrs']['content']['innerContent']['desktop']['value']);
    eq('off', $d['node']['children'][1]['attrs']['module']['advanced']['open']['desktop']['value'], "Divi's default attributes of the item");
    eq(['title.innerContent.desktop.value', 'content.innerContent.desktop.value'], array_column($d['child_content_fields'], 'path'));
    eq([], $d['content_fields'], 'the accordion itself has no text field');
    ok(count($d['notes']) > 0 && is_array($d['warnings']), 'notes and warnings');
    ok(is_array($d['site_examples']) && count($d['site_examples']) === 0, 'no accordion on this site yet');
    has($d['site_examples_note'], 'No page on this site uses divi/accordion');

    // with the design system: the item title and body get the fonts
    delete_option('divi5_mcp_design_system');
    ok_call('admin', 'set_design_system', IT_DESIGN);
    try {
        $styled = ok_call('admin', 'get_module_starter', ['module' => 'divi/accordion', 'items' => 2])->data;
        eq('Rubik', $styled['node']['children'][0]['attrs']['title']['decoration']['font']['font']['desktop']['value']['family']);
        eq('Lato', $styled['node']['children'][0]['attrs']['content']['decoration']['bodyFont']['body']['font']['desktop']['value']['family']);
        eq('h5', $styled['node']['children'][0]['attrs']['title']['decoration']['font']['font']['desktop']['value']['headingLevel']);
    } finally {
        delete_option('divi5_mcp_design_system');
    }

    // The raw starter is refused (instructions left), the filled one is inserted and renders.
    $page = builder_page();
    $h = get_page_data('admin', $page)['content_hash'];
    err_call('admin', 'insert_module', ['post_id' => $page, 'parent_path' => '0.0.0', 'node' => $r->obj->node, 'expected_content_hash' => $h], 'REPLACE:');

    $ins = ok_call('admin', 'insert_module', ['post_id' => $page, 'parent_path' => '0.0.0', 'node' => it_filled_node($r->obj->node), 'expected_content_hash' => $h]);
    $content = content_of($page);
    ok(substr_count($content, 'wp:divi/accordion-item') >= 3, 'three items stored');
    $html = do_blocks($content);
    has($html, 'fake-accordion', 'renders');
    has($html, 'Echte tekst: Title 2', 'renders the filled text');

    // get_page shows the children
    $outline = get_page_data('admin', $page)['outline'];
    $map = outline_map($outline);
    $accordion = null;
    foreach ($map as $path => $item) {
        if ($item['module'] === 'divi/accordion') {
            $accordion = $path;
        }
    }
    ok($accordion !== null, 'the accordion is in the outline');
    $items = array_filter($map, function ($item, $path) use ($accordion) {
        return strpos($path, $accordion . '.') === 0 && $item['module'] === 'divi/accordion-item';
    }, ARRAY_FILTER_USE_BOTH);
    eq(3, count($items), 'get_page lists the three items as children of the accordion');
});

scenario('v070.starter_arguments_and_refusals', function () {
    $twelve = ok_call('admin', 'get_module_starter', ['module' => 'divi/icon-list', 'items' => 12])->data;
    eq(12, count($twelve['node']['children']));
    eq('divi/icon-list-item', $twelve['children_module']);
    eq(['title.innerContent.desktop.value'], array_column($twelve['child_content_fields'], 'path'));
    eq(['icon.innerContent.desktop.value.icon'], array_column($twelve['child_optional_fields'], 'path'));
    eq(3, count(ok_call('admin', 'get_module_starter', ['module' => 'divi/icon-list'])->data['node']['children']), 'default items');

    err_call('admin', 'get_module_starter', ['module' => 'divi/accordion', 'items' => 13], 'from 1 to 12');
    err_call('admin', 'get_module_starter', ['module' => 'divi/accordion', 'items' => 0], 'from 1 to 12');
    err_call('admin', 'get_module_starter', ['module' => 'divi/accordion', 'items' => 'many'], 'whole number');
    err_call('admin', 'get_module_starter', [], '"module" is required');
    $unknown = err_call('admin', 'get_module_starter', ['module' => 'divi/acordion']);
    has($unknown->text, 'Unknown module', 'unknown');
    has($unknown->text, 'divi/accordion', 'closest names');
    foreach (['divi/section', 'divi/row', 'divi/column', 'divi/fullwidth-header'] as $structure) {
        err_call('admin', 'get_module_starter', ['module' => $structure], 'get_design_example');
    }

    // A leaf module (the fake divi/text registers no field metadata): items are ignored with a warning, nothing is invented.
    $text = ok_call('admin', 'get_module_starter', ['module' => 'divi/text', 'items' => 4])->data;
    ok(!isset($text['node']['children']), 'a leaf module has no children');
    ok(!isset($text['children_module']));
    has(implode(' ', $text['warnings']), '"items" was ignored');
    has(implode(' ', $text['warnings']), 'No content field could be derived');
    eq('divi/text', $text['node']['module']);

    // An item module says where it belongs.
    $item = ok_call('admin', 'get_module_starter', ['module' => 'divi/accordion-item'])->data;
    has(implode(' ', $item['notes']), 'only works directly inside divi/accordion');

    // Who may call it: edit_posts, like the other page tools.
    foreach (['editor', 'author'] as $user) {
        in_list('get_module_starter', tool_names($user), $user);
    }
    err_call('subscriber', 'get_module_starter', ['module' => 'divi/accordion']);
    $tools = [];
    foreach (rpc('admin', 'tools/list')->obj->result->tools as $tool) {
        $tools[$tool->name] = $tool;
    }
    eq(['module'], $tools['get_module_starter']->inputSchema->required);
    eq('integer', $tools['get_module_starter']->inputSchema->properties->items->type);
    has($tools['get_design_example']->description, 'get_module_starter');
    has($tools['get_module_schema']->description, 'get_module_starter');
    has($tools['get_module_starter']->description, 'never write that content as plain text');
});

scenario('v070.item_without_container_is_refused', function () {
    $page = builder_page();
    $h = get_page_data('admin', $page)['content_hash'];
    $item = ['module' => 'divi/accordion-item', 'attrs' => ['title' => ['innerContent' => ['desktop' => ['value' => 'Vraag']]]]];
    $e = err_call('admin', 'insert_module', ['post_id' => $page, 'parent_path' => '0.0.0', 'node' => $item, 'expected_content_hash' => $h], 'divi/accordion');
    has($e->text, 'item module');
    has($e->text, 'not inside divi/column');
    eq($h, content_hash_of($page), 'nothing was written');

    // Wrong container, and a container holding something else.
    $wrong = ['module' => 'divi/icon-list', 'children' => [$item]];
    err_call('admin', 'insert_module', ['post_id' => $page, 'parent_path' => '0.0.0', 'node' => $wrong, 'expected_content_hash' => $h], 'not inside divi/icon-list');
    $foreign = ['module' => 'divi/accordion', 'children' => [['module' => 'divi/text', 'attrs' => ['content' => ['innerContent' => ['desktop' => ['value' => '<p>x</p>']]]]]]];
    err_call('admin', 'insert_module', ['post_id' => $page, 'parent_path' => '0.0.0', 'node' => $foreign, 'expected_content_hash' => $h], 'may only contain divi/accordion-item');

    // validate_layout reports the same without saving.
    $v = ok_call('admin', 'validate_layout', ['layout' => [['module' => 'divi/section', 'children' => [['module' => 'divi/row', 'children' => [['module' => 'divi/column', 'children' => [$item]]]]]]]]);
    ok(count($v->data['errors']) === 1, 'one error');
    has($v->data['errors'][0], 'divi/accordion');
    eq($h, content_hash_of($page), 'the page is untouched');

    // An accordion with its items passes (with copy filled in).
    $ok = ['module' => 'divi/accordion', 'children' => [$item, $item]];
    $v2 = ok_call('admin', 'validate_layout', ['layout' => [['module' => 'divi/section', 'children' => [['module' => 'divi/row', 'children' => [['module' => 'divi/column', 'children' => [$ok]]]]]]]]);
    eq([], $v2->data['errors']);
});

scenario('v070.faq_accordion_example_creates_a_valid_page', function () {
    delete_option('divi5_mcp_design_system');
    ok_call('admin', 'set_design_system', IT_DESIGN);
    try {
        $ex = ok_call('admin', 'get_design_example', ['kind' => 'faq_accordion', 'items' => 4]);
        eq('faq_accordion', $ex->data['kind']);
        eq([], $ex->data['used_defaults'], 'built from the stored design system');
        eq(4, $ex->data['options']['items']);
        $column = $ex->data['layout'][0]['children'][0]['children'][0]['children'];
        eq('divi/text', $column[0]['module']);
        eq('divi/accordion', $column[1]['module']);
        eq(4, count($column[1]['children']));
        eq('REPLACE: question 1', $column[1]['children'][0]['attrs']['title']['innerContent']['desktop']['value']);

        $layout = $ex->obj->layout;
        $refused = ok_call('admin', 'validate_layout', ['layout' => $layout]);
        has(implode(' ', $refused->data['errors']), 'REPLACE:', 'instructions are an error');

        $filled = it_filled_node($layout);
        $v = ok_call('admin', 'validate_layout', ['layout' => $filled]);
        eq([], $v->data['errors'], 'validate_layout errors');
        eq([], $v->data['warnings'], 'validate_layout warnings');
        $created = ok_call('admin', 'create_page', ['title' => 'Veelgestelde vragen', 'layout' => $filled]);
        eq(true, $created->data['saved']);
        eq(true, $created->data['render']['ok'], 'render check');
        $content = content_of($created->data['post_id']);
        eq(4, substr_count($content, '<!-- wp:divi/accordion-item'), 'four items');
        has(do_blocks($content), 'fake-accordion');
        ok(strpos($content, 'Rubik') !== false, 'the design system font is in the items');

        // process_steps uses the icon list of this site.
        $steps = ok_call('admin', 'get_design_example', ['kind' => 'process_steps'])->data;
        eq('divi/icon-list', $steps['layout'][0]['children'][0]['children'][0]['children'][1]['module']);
        eq(4, count($steps['layout'][0]['children'][0]['children'][0]['children'][1]['children']), 'default 4 steps');
        $stepsFilled = it_filled_node(ok_call('admin', 'get_design_example', ['kind' => 'process_steps'])->obj->layout);
        eq([], ok_call('admin', 'validate_layout', ['layout' => $stepsFilled])->data['errors']);

        // The kinds whose module this site does not have degrade to a clear error.
        foreach (['gallery_band' => 'divi/gallery', 'before_after' => 'divi/before-after-image'] as $kind => $module) {
            $e = err_call('admin', 'get_design_example', ['kind' => $kind], 'is not available on this site');
            has($e->text, $module);
        }
        err_call('admin', 'get_design_example', ['kind' => 'faq_accordion', 'items' => 13], 'from 1 to 12');
        err_call('subscriber', 'get_design_example', ['kind' => 'faq_accordion']);
    } finally {
        delete_option('divi5_mcp_design_system');
    }
});

scenario('v070.guide_has_the_module_chooser', function () {
    $g = ok_call('admin', 'get_authoring_guide')->text;
    has($g, '## 2a. Choose the right module');
    $pos = strpos($g, '## 2a. Choose the right module');
    ok($pos > strpos($g, '### This site\'s design system'), 'after the design rules and the design system');
    ok($pos < strpos($g, '## 2b. Advanced design toolbox'), 'directly before the toolbox');
    $section = substr($g, $pos, strpos($g, '## 2b.') - $pos);
    has($section, '| Questions and answers (FAQ) | divi/accordion |');
    has($section, 'Steps, process, how it works | divi/icon-list');
    has($section, 'Opening hours, checklists | divi/icon-list |');
    has($section, 'Services or features with an icon | divi/blurb |');
    has($section, 'Headings | divi/heading |');
    lacks($section, 'divi/testimonial', 'only modules that exist on this site are listed');
    lacks($section, 'divi/gallery');
    has($section, 'Never write this kind of content as a plain text module. Call get_module_starter for the module, fill the fields, style it from the design system, and verify it in the preview.');
    has($g, 'get_module_starter for every module with a purpose');
    echo sprintf("         (info) chooser section: %d characters, guide: %d characters\n", mb_strlen($section), mb_strlen($g));
    ok(mb_strlen($g) < 32000, 'guide under 32,000 characters, is ' . mb_strlen($g));
});

scenario('v070.audit_seo_reports_faq_as_text', function () {
    $questions = '<h2>Wat kost een nieuwe badkamer?</h2><p>Dat hangt af van de grootte.</p>'
        . '<h2>Hoe lang duurt een verbouwing?</h2><p>Meestal twee weken.</p>'
        . '<h2>Is er garantie op het werk?</h2><p>Ja, tien jaar.</p>';
    $created = ok_call('admin', 'create_page', ['title' => 'Vragen en antwoorden', 'layout' => layout_of(['<h1>Tegelzetter in Breda voor badkamers</h1><p>Een korte introductie.</p>' . $questions])]);
    $id = $created->data['post_id'];
    $a = ok_call('admin', 'audit_seo', ['post_id' => $id])->data;
    $checks = it_check_map($a);
    ok(isset($checks['faq_as_text']), 'faq_as_text is reported');
    eq('warn', $checks['faq_as_text']['status']);
    eq('structure', $checks['faq_as_text']['group']);
    has($checks['faq_as_text']['fix'], 'get_module_starter');
    has($checks['faq_as_text']['fix'], 'divi/accordion');
    ok(!isset($checks['list_as_text']) && !isset($checks['gallery_as_images']), 'the other hints do not apply');

    // With an accordion on the page the hint is gone (that it is left out of the score is covered by the unit tests).
    $page = get_page_data('admin', $id);
    $starter = ok_call('admin', 'get_module_starter', ['module' => 'divi/accordion', 'items' => 3])->obj->node;
    $ins = ok_call('admin', 'insert_module', ['post_id' => $id, 'parent_path' => '0.0.0', 'node' => it_filled_node($starter), 'expected_content_hash' => $page['content_hash']]);
    $b = ok_call('admin', 'audit_seo', ['post_id' => $id])->data;
    ok(!isset(it_check_map($b)['faq_as_text']), 'no hint once the page has an accordion');
});
