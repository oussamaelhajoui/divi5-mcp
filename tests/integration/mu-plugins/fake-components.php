<?php
/**
 * Plugin Name: Fake Divi components (integration tests)
 * Description: What the component tools need from Divi: the Slot module and, while the option
 * it_fake_library_taxonomies is "on", the library taxonomies scope and layout_type.
 *
 * - divi/global-slot is a registered module in real Divi (Packages/ModuleLibrary/GlobalSlot/GlobalSlotModule.php).
 * - divi/global-layout is NOT registered as a block by real Divi (its parser expands it), so it is not registered here.
 */
if (!defined('ABSPATH')) {
    return;
}

add_action('init', function () {
    register_block_type('divi/global-slot', [
        'title' => 'Fake slot',
        'category' => 'widgets',
        'attributes' => [
            'module' => ['type' => 'object'],
            'slotId' => ['type' => 'string'],
            'builderVersion' => ['type' => 'string'],
        ],
        'render_callback' => function ($attrs, $content) {
            return trim((string) $content) === '' ? '' : '<div class="fake-slot">' . $content . '</div>';
        },
    ]);
    if (get_option('it_fake_library_taxonomies') === 'on') {
        foreach (['scope', 'layout_type'] as $taxonomy) {
            register_taxonomy($taxonomy, 'et_pb_layout', ['public' => false, 'hierarchical' => false, 'show_ui' => false]);
        }
    }
}, 21);
