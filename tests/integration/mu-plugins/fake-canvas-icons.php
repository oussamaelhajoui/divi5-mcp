<?php
/**
 * Plugin Name: Fake Divi canvases and Icon Manager (integration tests)
 * Description: TEST-ONLY. Stands in for two parts of Divi 5.18 the stack does not have:
 *  - the canvas post type et_pb_canvas, registered with the arguments of OffCanvasHooks::register_global_canvas_post_type()
 *    (title and editor only: no revisions). The option it_fake_no_canvas leaves it out, like an older Divi.
 *  - IconManager::catalog(): defined only while the option it_fake_icon_manager holds a catalogue (assets, icons,
 *    collections), which it returns. Without the option the class does not exist, like Divi before 5.17.
 */
namespace {
    if (!defined('ABSPATH')) {
        return;
    }

    add_action('init', function () {
        if (get_option('it_fake_no_canvas')) {
            return;
        }
        register_post_type('et_pb_canvas', [
            'label' => 'Global Canvases',
            'labels' => ['name' => 'Global Canvases', 'singular_name' => 'Global Canvas'],
            'public' => false,
            'show_ui' => false,
            'show_in_menu' => false,
            'show_in_admin_bar' => false,
            'show_in_nav_menus' => false,
            'can_export' => true,
            'has_archive' => false,
            'exclude_from_search' => true,
            'publicly_queryable' => false,
            'rewrite' => false,
            'capability_type' => 'post',
            'supports' => ['title', 'editor'],
            'show_in_rest' => true,
        ]);
    });
}

namespace ET\Builder\Packages\IconLibrary\IconManager {
    if (function_exists('is_blog_installed') && is_blog_installed() && is_array(get_option('it_fake_icon_manager')) && !class_exists(__NAMESPACE__ . '\\IconManager')) {
        class IconManager
        {
            public static function catalog(): array
            {
                $catalog = get_option('it_fake_icon_manager');
                return is_array($catalog) ? $catalog : [];
            }
        }
    }
}
