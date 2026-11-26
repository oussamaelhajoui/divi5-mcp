<?php
/**
 * Plugin Name: Fake Divi menu module (integration tests)
 * Description: Registers divi/menu so the header and footer design examples (28-header-footer.php) can be built and
 *              saved on the fake Divi. It renders a plain <nav class="fake-menu">.
 */
if (!defined('ABSPATH')) {
    return;
}

add_action('init', function () {
    if (!function_exists('register_block_type') || WP_Block_Type_Registry::get_instance()->is_registered('divi/menu')) {
        return;
    }
    register_block_type('divi/menu', [
        'title' => 'Fake menu',
        'category' => 'widgets',
        'attributes' => [
            'module' => ['type' => 'object'],
            'menu' => ['type' => 'object'],
            'builderVersion' => ['type' => 'string'],
        ],
        'render_callback' => function () {
            return '<nav class="fake-menu">menu</nav>';
        },
    ]);
}, 20);
