<?php
/**
 * Plugin Name: Fake Divi contact form (integration tests, scenario 33)
 * Description: Registers divi/contact-form and divi/contact-field with the SYNTHETIC metadata of fake-contact-form.json
 * (the stack has no real Divi) and renders them with the markup Divi's contact form uses: a POST form to the page
 * itself with the hidden et_pb_contactform_submit_<n> field and the nonce that Divi's handler checks. The recipient
 * address is never printed (Divi reads it from the stored attributes when the form is sent).
 */
if (!defined('ABSPATH')) {
    return;
}

/** @return array<string, array> */
function it_fake_contact_form_meta(): array
{
    static $meta = null;
    if ($meta === null) {
        $meta = json_decode((string) file_get_contents(__DIR__ . '/fake-contact-form.json'), true);
        unset($meta['_note']);
    }
    return is_array($meta) ? $meta : [];
}

add_action('init', function () {
    // Only while scenario 33 runs (option it_fake_contact_form = on): other scenarios see the stack without it.
    if (get_option('it_fake_contact_form') !== 'on') {
        return;
    }
    $meta = it_fake_contact_form_meta();
    $value = static function ($attrs, array $path) {
        foreach ($path as $k) {
            if (!is_array($attrs) || !array_key_exists($k, $attrs)) {
                return null;
            }
            $attrs = $attrs[$k];
        }
        return $attrs;
    };
    register_block_type('divi/contact-field', [
        'title' => 'Fake contact field',
        'category' => 'widgets',
        'attributes' => $meta['divi/contact-field']['attributes'],
        'render_callback' => function ($attrs) use ($value) {
            $id = (string) ($value($attrs, ['fieldItem', 'advanced', 'id', 'desktop', 'value']) ?? 'field');
            $title = (string) ($value($attrs, ['fieldItem', 'innerContent', 'desktop', 'value']) ?? '');
            $type = (string) ($value($attrs, ['fieldItem', 'advanced', 'type', 'desktop', 'value']) ?? 'input');
            $required = ($value($attrs, ['fieldItem', 'advanced', 'required', 'desktop', 'value']) ?? 'on') === 'on' ? 'required' : 'not_required';
            $name = 'et_pb_contact_' . sanitize_key($id) . '_0';
            $input = $type === 'text'
                ? '<textarea name="' . esc_attr($name) . '" id="' . esc_attr($name) . '" class="et_pb_contact_message input" data-required_mark="' . $required . '" data-field_type="text" data-original_id="' . esc_attr($id) . '" placeholder="' . esc_attr($title) . '"></textarea>'
                : '<input type="text" id="' . esc_attr($name) . '" class="input" name="' . esc_attr($name) . '" data-required_mark="' . $required . '" data-field_type="' . esc_attr($type) . '" data-original_id="' . esc_attr($id) . '" placeholder="' . esc_attr($title) . '">';
            return '<p class="et_pb_contact_field" data-id="' . esc_attr($id) . '" data-type="' . esc_attr($type) . '"><label for="' . esc_attr($name) . '" class="et_pb_contact_form_label">' . esc_html($title) . '</label>' . $input . '</p>';
        },
    ]);
    register_block_type('divi/contact-form', [
        'title' => 'Fake contact form',
        'category' => 'widgets',
        'attributes' => $meta['divi/contact-form']['attributes'],
        'render_callback' => function ($attrs, $content) use ($value) {
            $title = (string) ($value($attrs, ['title', 'innerContent', 'desktop', 'value']) ?? '');
            $button = (string) ($value($attrs, ['button', 'innerContent', 'desktop', 'value', 'text']) ?? 'Submit');
            $action = get_permalink();
            return '<div id="et_pb_contact_form_0" class="et_pb_module et_pb_contact_form_0 et_pb_contact_form_container clearfix" data-form_unique_num="0">'
                . ($title !== '' ? '<h1 class="et_pb_contact_main_title">' . esc_html($title) . '</h1>' : '')
                . '<div class="et-pb-contact-message"></div><div class="et_pb_contact"><form class="et_pb_contact_form clearfix" method="post" action="' . esc_url((string) $action) . '">'
                . $content
                . '<input type="hidden" value="et_contact_proccess" name="et_pb_contactform_submit_0"/>'
                . '<div class="et_contact_bottom_container"><button type="submit" name="et_builder_submit_button" class="et_pb_contact_submit et_pb_button">' . esc_html($button) . '</button></div>'
                . wp_nonce_field('et-pb-contact-form-submit', '_wpnonce-et-pb-contact-form-submitted-0', true, false)
                . '</form></div></div>';
        },
    ]);
}, 21);
