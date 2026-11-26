<?php
// 0.11.0 A5: get_attribute_reference lists every settable path (content-side settings too), resolves a bare key and
// suggests the closest paths; get_design_example contact_form builds a form from the module metadata; the recipient is
// set with update_module, read back, and the rendered form posts to Divi's handler. The stack has NO real Divi: the
// contact form modules and their markup come from mu-plugins/fake-contact-form.php (synthetic metadata).

function it33_fill($value)
{
    $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $json = str_replace('REPLACE: e-mail address that receives the messages', 'eerste@example.test', $json);
    return json_decode(str_replace('REPLACE:', 'Echt:', $json));
}

scenario('reference.v011_contact_form', function () {
    $id = 0;
    update_option('it_fake_contact_form', 'on');
    try {
        // The reference: content-side settings and flat value paths
        $r = ok_call('admin', 'get_attribute_reference', ['module' => 'divi/contact-form'])->data;
        $groups = array_column($r['groups'], null, 'group');
        foreach (['module.advanced.email', 'title.innerContent', 'successMessage.innerContent', 'button.innerContent', 'module.advanced.redirect', 'module.advanced.spamProtection', 'module.advanced.customMessage'] as $g) {
            ok(isset($groups[$g]), $g . ' is listed: ' . json_encode(array_keys($groups)));
        }
        $paths = array_column($r['settable_paths'], 'label', 'path');
        eq('Email', $paths['module.advanced.email.desktop.value'] ?? null, 'the recipient path is listed');
        eq('Success Message', $paths['successMessage.innerContent.desktop.value'] ?? null);
        $field = ok_call('admin', 'get_attribute_reference', ['module' => 'divi/contact-field'])->data;
        $fieldPaths = array_column($field['settable_paths'], 'path');
        foreach (['fieldItem.innerContent.desktop.value', 'fieldItem.advanced.id.desktop.value', 'fieldItem.advanced.type.desktop.value', 'fieldItem.advanced.required.desktop.value'] as $p) {
            in_list($p, $fieldPaths);
        }

        // A bare key resolves; a wrong name gets the closest paths.
        $email = ok_call('admin', 'get_attribute_reference', ['module' => 'divi/contact-form', 'group' => 'email'])->data;
        eq('module.advanced.email', $email['group']);
        eq('email', $email['resolved_from']);
        eq('module.advanced.email.desktop.value', $email['items'][0]['value_path']);
        $e = err_call('admin', 'get_attribute_reference', ['module' => 'divi/contact-form', 'group' => 'recipientEmail'], 'Unknown group');
        has($e->text, 'Closest groups and value paths: module.advanced.email');
        $sm = ok_call('admin', 'get_attribute_reference', ['module' => 'divi/contact-form', 'group' => 'title.innerContent'])->data;
        eq('innerContent', $sm['section']);

        // The design example
        $ex = ok_call('admin', 'get_design_example', ['kind' => 'contact_form']);
        $column = $ex->data['layout'][0]['children'][0]['children'][0]['children'];
        eq('divi/contact-form', $column[1]['module']);
        eq(3, count($column[1]['children']));
        in_list('form recipient: module.advanced.email.desktop.value', $ex->data['notes']);
        has(implode(' ', $ex->data['warnings']), '', 'warnings readable');
        $refused = ok_call('admin', 'validate_layout', ['layout' => $ex->obj->layout]);
        has(implode(' ', $refused->data['errors']), 'REPLACE:', 'the placeholders must be filled');
        $layout = it33_fill($ex->obj->layout);
        $created = ok_call('admin', 'create_page', ['title' => 'Contact', 'layout' => $layout]);
        $id = (int) $created->data['post_id'];
        has(content_of($id), 'eerste@example.test');

        // Set the recipient with update_module at the path from the reference, then read it back.
        $page = get_page_data('admin', $id);
        $formPath = null;
        foreach (outline_map($page['outline']) as $path => $node) {
            if (($node['module'] ?? '') === 'divi/contact-form') {
                $formPath = $path;
            }
        }
        ok($formPath !== null, 'the form is in the outline');
        ok_call('admin', 'update_module', ['post_id' => $id, 'path' => $formPath, 'attrs' => ['module' => ['advanced' => ['email' => ['desktop' => ['value' => 'ontvanger@example.test']]]]], 'expected_content_hash' => $page['content_hash']]);
        $after = outline_map(get_page_data('admin', $id)['outline'])[$formPath];
        eq('ontvanger@example.test', $after['attrs']['module']['advanced']['email']['desktop']['value'], 'stored recipient read back');
        lacks(content_of($id), 'eerste@example.test', 'the old recipient is gone');

        // Published, the form posts to the page with Divi's handler fields; the address itself is not printed.
        ok_call('admin', 'set_page_meta', ['post_id' => $id, 'status' => 'publish']);
        $html = it_http('GET', it_path(get_permalink($id)))->raw;
        has($html, 'class="et_pb_contact_form clearfix" method="post"');
        has($html, 'name="et_pb_contactform_submit_0"');
        has($html, 'name="_wpnonce-et-pb-contact-form-submitted-0"');
        has($html, 'data-original_id="email"');
        lacks($html, 'ontvanger@example.test', 'the recipient is not in the page');
    } finally {
        if ($id > 0) {
            wp_delete_post($id, true);
        }
        delete_option('it_fake_contact_form');
        flush_plugin_caches();
    }
});
