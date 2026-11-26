<?php
// 0.11.0 A4: duplicate_page makes a draft working copy (layout, page CSS, page settings, featured image, SEO fields and
// structured data); never the source's slug, never published. The test clone points to it.

scenario('pages.v011_duplicate_page', function () {
    $source = builder_page(['name' => 'it32-bron', 'title' => 'Bronpagina']);
    $made = [];
    $image = 0;
    try {
        $image = (int) wp_insert_attachment(['post_title' => 'it32 beeld', 'post_mime_type' => 'image/jpeg', 'post_status' => 'inherit'], false, 0);
        update_post_meta($source, '_thumbnail_id', $image);
        ok_call('admin', 'set_page_css', ['post_id' => $source, 'css' => '.it32{color:red}']);
        ok_call('admin', 'set_structured_data', ['post_id' => $source, 'type' => 'custom', 'custom' => ['@type' => 'Event', 'name' => 'Open dag']]);

        $tools = rpc('admin', 'tools/list')->json['result']['tools'];
        $byName = array_column($tools, null, 'name');
        has($byName['clone_as_draft']['description'], 'duplicate_page', 'the test clone points to duplicate_page');
        has($byName['clone_as_draft']['description'], 'TESTS ONLY');
        not_in_list('duplicate_page', tool_names('author'), 'needs edit_pages');

        err_call('admin', 'duplicate_page', ['post_id' => $source, 'slug' => 'it32-bron'], 'must differ');
        err_call('admin', 'duplicate_page', ['post_id' => $source, 'copy_seo' => 'yes'], 'true or false');
        err_call('admin', 'duplicate_page', ['post_id' => 999999], 'No page or post');

        $d = ok_call('admin', 'duplicate_page', ['post_id' => $source])->data;
        $copy = (int) $d['post_id'];
        $made[] = $copy;
        ok($copy > 0 && $copy !== $source, 'a new post');
        eq('draft', field_of($copy, 'post_status'), 'never published');
        eq('Bronpagina (copy)', field_of($copy, 'post_title'));
        ok(field_of($copy, 'post_name') !== 'it32-bron', 'not the source slug');
        eq(md5_of($source), md5_of($copy), 'the layout bytes are identical');
        eq(true, $d['content_identical']);
        eq(get_page_data('admin', $copy)['content_hash'], $d['content_hash'], 'content_hash of the copy');
        eq('.it32{color:red}', meta_of($copy, '_et_pb_custom_css'), 'page CSS copied');
        eq('on', meta_of($copy, '_et_pb_use_builder'), 'Divi page settings copied');
        eq((string) $image, meta_of($copy, '_thumbnail_id'), 'featured image copied');
        eq(['custom'], array_column(ok_call('admin', 'get_structured_data', ['post_id' => $copy])->data['entries'], 'type'), 'structured data copied');
        eq(null, meta_of($copy, '_divi5_mcp_css_history'), 'the source\'s own histories stay with the source');
        has($d['next_step'], 'get_preview_link');

        // Another plugin's meta (a canonical URL) stays behind; a password-protected source gives a protected copy.
        update_post_meta($source, '_yoast_wpseo_canonical', 'https://example.test/it32-bron/');
        wp_update_post(['ID' => $source, 'post_password' => 'it32-geheim']);
        $d2 = ok_call('admin', 'duplicate_page', ['post_id' => $source, 'title' => 'Tweede kopie', 'slug' => 'it32-tweede', 'parent' => $copy, 'copy_seo' => false])->data;
        $made[] = (int) $d2['post_id'];
        eq(null, meta_of((int) $d2['post_id'], '_yoast_wpseo_canonical'), 'third-party meta is not copied');
        in_list('_yoast_wpseo_canonical', $d2['skipped_meta_keys'], 'and it is reported');
        eq('it32-geheim', field_of((int) $d2['post_id'], 'post_password'), 'the copy keeps the password');
        eq(true, $d2['password_protected']);
        eq('it32-tweede', field_of((int) $d2['post_id'], 'post_name'));
        eq((string) $copy, field_of((int) $d2['post_id'], 'post_parent'));
        eq(null, meta_of((int) $d2['post_id'], '_divi5_mcp_structured_data'), 'copy_seo false leaves the structured data out');
        eq('publish', field_of($source, 'post_status'), 'the source is untouched');
    } finally {
        foreach (array_merge([$source], $made) as $id) {
            wp_delete_post($id, true);
        }
        if ($image > 0) {
            wp_delete_attachment($image, true);
        }
    }
});

scenario('aioseo.pages.v011_duplicate_copies_seo', function () {
    $source = builder_page(['name' => 'it32-seo', 'title' => 'SEO bron']);
    $copy = 0;
    try {
        ok_call('admin', 'set_seo', ['post_id' => $source, 'title' => 'Tegels leggen in Eindhoven | Voorbeeld', 'description' => 'Vakkundig tegels leggen in Eindhoven en omgeving, van badkamer tot woonkamer. Vraag vandaag een vrijblijvende offerte aan.', 'focus_keyphrase' => 'tegels leggen eindhoven', 'canonical_url' => get_permalink($source)]);
        $d = ok_call('admin', 'duplicate_page', ['post_id' => $source])->data;
        $copy = (int) $d['post_id'];
        $seo = ok_call('admin', 'get_seo', ['post_id' => $copy])->data;
        eq('Tegels leggen in Eindhoven | Voorbeeld', $seo['title']);
        eq('tegels leggen eindhoven', $seo['focus_keyphrase']);
        eq('', $seo['canonical_url'], 'the canonical URL of the source is not copied');
        has($d['seo'], 'copied');
    } finally {
        wp_delete_post($source, true);
        if ($copy > 0) {
            wp_delete_post($copy, true);
        }
    }
});
