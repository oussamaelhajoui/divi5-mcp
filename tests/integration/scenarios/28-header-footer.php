<?php
// Header and footer design examples saved as Theme Builder layouts (get_design_example header_solid / footer_columns,
// then save_template with a dry run and the plan_token). Uses tb_* helpers from 21-theme-builder.php and the fake
// divi/menu module of mu-plugins/fake-menu.php.

scenario('header_footer.save_header_solid', function () {
    tb_reset();
    try {
        $example = ok_call('admin', 'get_design_example', ['kind' => 'header_solid', 'cta_label' => 'Plan een afspraak', 'cta_url' => '/contact/', 'sticky' => true])->data;
        eq('header_solid', $example['kind']);
        ok(count($example['notes']) > 0, 'notes about the menu settings');
        has($example['next_step'], 'save_template');
        $json = json_encode($example['layout'], JSON_UNESCAPED_SLASHES);
        has($json, '"module":"divi/menu"');
        has($json, '"maxWidth":"1280px"');
        lacks($json, 'REPLACE:', 'brand and call to action are known, so nothing is left to fill in');

        $saved = tb_write('save_template', [
            'default' => true,
            'title' => 'Default Website Template',
            'header' => ['mode' => 'custom', 'layout' => $example['layout']],
            'expected_state_hash' => tb_hash(),
        ])->data;
        $headerId = (int) $saved['layouts']['header']['layout_id'];
        ok($headerId > 0, 'a header layout was saved');
        $content = (string) get_post_field('post_content', $headerId);
        has($content, 'wp:divi/menu');
        has($content, 'Plan een afspraak');
        has($content, '"sticky"');

        $footer = ok_call('admin', 'get_design_example', ['kind' => 'footer_columns'])->data;
        has(json_encode($footer['layout']), 'REPLACE: contact details', 'no contact details are invented on a site without a business profile');
        err_call('admin', 'get_design_example', ['kind' => 'header_solid', 'cta_url' => 'javascript:alert(1)'], 'cta_url');
    } finally {
        tb_reset();
    }
});
