<?php
// 0.6.0: design system fonts and type scale, guide texts (toolbox, SEO, images, rule 3), validator placeholder via insert.

scenario('design.fonts_weights_and_type_scale', function () {
    delete_option('divi5_mcp_design_system');
    try {
        $r = ok_call('admin', 'set_design_system', ['fonts' => ['heading' => 'Playfair Display', 'body' => 'Lato', 'accent' => 'Bebas Neue', 'heading_weight' => '800', 'body_weight' => 400], 'type_scale' => ['h1' => ['desktop' => '60px', 'tablet' => '46px', 'phone' => '34px']]])->data;
        eq('Bebas Neue', $r['design_system']['fonts']['accent']);
        eq('800', $r['design_system']['fonts']['heading_weight']);
        eq('400', $r['design_system']['fonts']['body_weight']);
        eq('46px', $r['design_system']['type_scale']['h1']['tablet']);
        // Merging is device by device.
        $m = ok_call('admin', 'set_design_system', ['type_scale' => ['h1' => ['phone' => '30px'], 'body' => ['desktop' => '17px']]])->data;
        eq(['desktop' => '60px', 'tablet' => '46px', 'phone' => '30px'], $m['design_system']['type_scale']['h1']);
        eq('17px', $m['design_system']['type_scale']['body']['desktop']);
        err_call('admin', 'set_design_system', ['fonts' => ['heading_weight' => '450']], 'font weight from 100 to 900');
        err_call('admin', 'set_design_system', ['type_scale' => ['h1' => ['desktop' => 'huge']]], 'not a valid CSS length');
        err_call('admin', 'set_design_system', ['type_scale' => ['h6' => ['desktop' => '10px']]], 'Valid keys: h1, h2, h3, body');
        // The example uses them.
        $ex = ok_call('admin', 'get_design_example', ['kind' => 'hero'])->text;
        has($ex, 'Bebas Neue');
        has($ex, '"size": "60px"');
        has($ex, '"weight": "800"');
        // The unconfigured suggestion carries the type scale.
        delete_option('divi5_mcp_design_system');
        $s = ok_call('admin', 'get_design_system')->data;
        eq('56px', $s['suggestion']['type_scale']['h1']['desktop']);
    } finally {
        delete_option('divi5_mcp_design_system');
    }
});

scenario('design.example_options', function () {
    $strong = ok_call('admin', 'get_design_example', ['kind' => 'hero', 'text_side' => 'center', 'overlay' => 'medium'])->data;
    eq('center', $strong['options']['text_side']);
    eq('medium', $strong['options']['overlay']);
    $stops = $strong['layout'][0]['attrs']['module']['decoration']['background']['desktop']['value']['gradient']['stops'];
    has($stops[0]['color'], '0.72');
    has($stops[1]['color'], '0.55');
    $split = ok_call('admin', 'get_design_example', ['kind' => 'split_image_text', 'reverse' => true])->data;
    eq('divi/text', $split['layout'][0]['children'][0]['children'][0]['children'][0]['module']);
    $grid = ok_call('admin', 'get_design_example', ['kind' => 'feature_grid', 'count' => 4])->data;
    eq(4, count($grid['layout'][0]['children'][1]['children']));
    err_call('admin', 'get_design_example', ['kind' => 'feature_grid', 'count' => 9], 'from 2 to 4');
    err_call('admin', 'get_design_example', ['kind' => 'hero', 'text_side' => 'right'], 'left, center');
    $ignored = ok_call('admin', 'get_design_example', ['kind' => 'cta_band', 'count' => 3])->data;
    ok(count($ignored['warnings']) === 1, 'an option of another kind is ignored with a warning');
    // contact_band takes the area served from the site profile.
    ok_call('admin', 'set_site_profile', ['location' => 'Eindhoven en omstreken']);
    try {
        has(ok_call('admin', 'get_design_example', ['kind' => 'contact_band'])->text, 'Eindhoven en omstreken');
    } finally {
        delete_option('divi5_mcp_site_profile');
    }
    // The image placeholder is refused when inserted, too.
    $page = builder_page();
    $h = get_page_data('admin', $page)['content_hash'];
    err_call('admin', 'insert_module', ['post_id' => $page, 'parent_path' => '0.0.0', 'node' => ['module' => 'divi/image', 'attrs' => ['image' => ['innerContent' => ['desktop' => ['value' => ['src' => 'REPLACE_WITH_IMPORTED_MEDIA_URL']]]]]], 'expected_content_hash' => $h], 'REPLACE_WITH_IMPORTED_MEDIA_URL');
    err_call('admin', 'insert_module', ['post_id' => $page, 'parent_path' => '0.0.0', 'node' => ['module' => 'divi/image', 'attrs' => ['image' => ['innerContent' => ['desktop' => ['value' => ['src' => 'https://example.com/a.jpg']]]]]], 'expected_content_hash' => $h], 'example.com');
});

scenario('guide.v060_texts', function () {
    $g = rpc('admin', 'tools/call', ['name' => 'get_authoring_guide', 'arguments' => new stdClass()])->json['result']['content'][0]['text'];
    foreach (['Advanced design toolbox', 'get_attribute_reference', 'set_page_css', 'Google Fonts', 'prefer native attributes over page CSS', 'clamp()', 'never write JavaScript', 'search_divi_source', 'list_media', 'update_media', 'get_upload_link', 'og_title, og_description, og_image_url, twitter_title and twitter_description', 'All in One SEO may re-analyse a page after it is saved; the score in wp-admin can lag or stay unchanged until the page is opened in the editor.', 'EVERY page you create or review', 'factory defaults'] as $needle) {
        has($g, $needle);
    }
    ok(strpos($g, 'Before importing anything, call list_media') !== false && strpos($g, 'Before importing anything, call list_media') < strpos($g, 'Images and videos must live'), 'the list_media rule comes first in Images');
    // The same sentence in the SEO tool descriptions.
    $tools = rpc('admin', 'tools/list')->json['result']['tools'];
    $by = [];
    foreach ($tools as $t) {
        $by[$t['name']] = $t;
    }
    foreach (['get_seo', 'audit_seo'] as $name) {
        has($by[$name]['description'], 'All in One SEO may re-analyse a page after it is saved; the score in wp-admin can lag or stay unchanged until the page is opened in the editor.');
    }
});
