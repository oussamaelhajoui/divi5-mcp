<?php
/**
 * Plugin Name: Fake Divi Theme Builder (integration tests)
 * Description: TEST-ONLY stand-ins for the Theme Builder scenarios (21-theme-builder.php).
 *
 * - Registers divi/post-content (the body layout's Post Content module).
 * - Option it_tb_fake_helpers = "1": defines fake versions of Divi's Theme Builder helpers
 *   (et_theme_builder_get_theme_builder_post_id, et_theme_builder_insert_layout, et_theme_builder_store_template,
 *   et_theme_builder_clear_wp_cache, ET_Core_PageResource, ET_Builder_Dynamic_Assets_Feature), modelled on the Divi 5.18
 *   source findings, so both the "Divi helper" and the "WordPress fallback" code paths are tested. Each call is recorded
 *   in the option it_tb_calls.
 * - A tiny TEST-ONLY resolver: GET /?it_tb_header=<page id> prints the header the Theme Builder assigns to that page
 *   (specific page > children > all pages > default template), so scenarios can see the right header on the right page.
 */
if (!defined('ABSPATH')) {
    return;
}

add_action('init', function () {
    if (!WP_Block_Type_Registry::get_instance()->is_registered('divi/post-content')) {
        register_block_type('divi/post-content', [
            'title' => 'Fake post content',
            'category' => 'widgets',
            'attributes' => ['module' => ['type' => 'object'], 'builderVersion' => ['type' => 'string']],
            'render_callback' => function () {
                return '<div class="fake-post-content"></div>';
            },
        ]);
    }
}, 21);

function it_tb_record(string $call): void
{
    $calls = get_option('it_tb_calls', []);
    $calls = is_array($calls) ? $calls : [];
    $calls[] = $call;
    update_option('it_tb_calls', $calls, false);
}

if (get_option('it_tb_fake_helpers') === '1') {
    function et_theme_builder_get_theme_builder_post_id($live, $create = true)
    {
        it_tb_record('get_theme_builder_post_id');
        $query = new WP_Query([
            'post_type' => 'et_theme_builder',
            'post_status' => $live ? 'publish' : 'auto-draft',
            'posts_per_page' => 1,
            'orderby' => 'date',
            'order' => 'desc',
            'fields' => 'ids',
            'no_found_rows' => true,
            'meta_key' => '_et_library_theme_builder',
            'meta_compare' => 'NOT EXISTS',
        ]);
        if (!empty($query->posts)) {
            return $query->posts[0];
        }
        if (!$create) {
            return 0;
        }
        return wp_insert_post(['post_type' => 'et_theme_builder', 'post_status' => $live ? 'publish' : 'auto-draft', 'post_title' => 'Theme Builder']);
    }

    function et_theme_builder_insert_layout($options)
    {
        if (!current_user_can('edit_others_posts')) {
            wp_die();
        }
        it_tb_record('insert_layout');
        $post_id = wp_insert_post(array_merge(['post_status' => 'publish', 'post_title' => 'Theme Builder Layout'], $options), true);
        if (is_wp_error($post_id)) {
            return $post_id;
        }
        // Like Divi: only the legacy builder flag (the plugin must add _et_pb_use_divi_5 itself).
        update_post_meta($post_id, '_et_pb_use_builder', 'on');
        update_post_meta($post_id, '_et_pb_show_page_creation', 'on');
        return $post_id;
    }

    function et_theme_builder_store_template($theme_builder_id, $template, $allow_default)
    {
        if (!current_user_can('edit_others_posts')) {
            wp_die();
        }
        it_tb_record('store_template');
        $get = function ($path, $default) use ($template) {
            $value = $template;
            foreach (explode('.', $path) as $part) {
                if (!is_array($value) || !array_key_exists($part, $value)) {
                    return $default;
                }
                $value = $value[$part];
            }
            return $value;
        };
        $raw_id = $get('id', 0);
        $post_id = is_numeric($raw_id) ? (int) $raw_id : 0;
        $title = sanitize_text_field($get('title', ''));
        $default = $allow_default && '1' === $get('default', '1');
        $enabled = '1' === $get('enabled', '1');
        $ids = [];
        $on = [];
        foreach (['header' => 'et_header_layout', 'body' => 'et_body_layout', 'footer' => 'et_footer_layout'] as $area => $type) {
            $ids[$area] = (int) $get('layouts.' . $area . '.id', 0);
            $on[$area] = (bool) $get('layouts.' . $area . '.enabled', true);
            if ($type !== get_post_type($ids[$area]) || 'publish' !== get_post_status($ids[$area])) {
                $ids[$area] = 0;
            }
        }
        $use_on = array_map('sanitize_text_field', $get('use_on', []));
        $exclude_from = array_map('sanitize_text_field', $get('exclude_from', []));
        $exists = $post_id > 0 && 'et_template' === get_post_type($post_id) && 'publish' === get_post_status($post_id);
        if ($exists) {
            if (get_post_field('post_title', $post_id, 'raw') !== $title) {
                wp_update_post(['ID' => $post_id, 'post_title' => $title]);
            }
            update_post_meta($post_id, '_et_onboarding_created', '0');
        } else {
            $post_id = wp_insert_post(['post_type' => 'et_template', 'post_status' => 'publish', 'post_title' => $title]);
        }
        if (0 === $post_id || is_wp_error($post_id)) {
            return false;
        }
        $metas = [
            '_et_autogenerated_title' => '1' === $get('autogenerated_title', '1') ? '1' : '0',
            '_et_default' => $default ? '1' : '0',
            '_et_enabled' => $enabled ? '1' : '0',
            '_et_header_layout_id' => $ids['header'],
            '_et_header_layout_enabled' => $on['header'] ? '1' : '0',
            '_et_body_layout_id' => $ids['body'],
            '_et_body_layout_enabled' => $on['body'] ? '1' : '0',
            '_et_footer_layout_id' => $ids['footer'],
            '_et_footer_layout_enabled' => $on['footer'] ? '1' : '0',
        ];
        foreach ($metas as $key => $value) {
            if (strval($value) !== strval(get_post_meta($post_id, $key, true))) {
                update_post_meta($post_id, $key, $value);
            }
        }
        delete_post_meta($post_id, '_et_use_on');
        foreach (array_unique($use_on) as $condition) {
            add_post_meta($post_id, '_et_use_on', $condition);
        }
        delete_post_meta($post_id, '_et_exclude_from');
        foreach (array_unique($exclude_from) as $condition) {
            add_post_meta($post_id, '_et_exclude_from', $condition);
        }
        return $post_id;
    }

    function et_theme_builder_clear_wp_cache($post_ids = 'all')
    {
        it_tb_record('clear_wp_cache:' . (is_string($post_ids) ? $post_ids : 'ids'));
    }

    class ET_Core_PageResource
    {
        public static function remove_static_resources($post_id, $owner = 'core', $force = false)
        {
            it_tb_record('remove_static_resources:' . $post_id . ':' . $owner);
        }

        public static function clear_post_meta_caches($post_ids)
        {
            it_tb_record('clear_post_meta_caches:' . (is_string($post_ids) ? $post_ids : 'ids'));
        }
    }

    class ET_Builder_Dynamic_Assets_Feature
    {
        public static function purge_cache()
        {
            it_tb_record('purge_cache');
        }
    }
}

/** TEST-ONLY: which header the Theme Builder gives page $pageId ('' = hidden, 'THEME-HEADER' = not overridden). */
function it_tb_header_for(int $pageId): array
{
    $query = new WP_Query(['post_type' => 'et_theme_builder', 'post_status' => 'publish', 'posts_per_page' => 1, 'orderby' => 'date', 'order' => 'desc', 'fields' => 'ids', 'no_found_rows' => true]);
    $cid = empty($query->posts) ? 0 : (int) $query->posts[0];
    $best = null;
    $bestPriority = -1;
    $default = null;
    $ancestors = array_map('intval', get_post_ancestors($pageId));
    foreach (array_map('intval', $cid ? get_post_meta($cid, '_et_template', false) : []) as $tid) {
        if (get_post_status($tid) !== 'publish' || get_post_meta($tid, '_et_enabled', true) !== '1') {
            continue;
        }
        if (get_post_meta($tid, '_et_default', true) === '1') {
            $default = $default === null ? $tid : $default;
            continue;
        }
        $matches = function ($condition) use ($pageId, $ancestors) {
            if ($condition === 'singular:post_type:page:id:' . $pageId) {
                return 100;
            }
            if (preg_match('/^singular:post_type:page:children:id:(\d+)$/', $condition, $m) && in_array((int) $m[1], $ancestors, true)) {
                return 90;
            }
            return $condition === 'singular:post_type:page:all' ? 70 : -1;
        };
        foreach ((array) get_post_meta($tid, '_et_exclude_from', false) as $condition) {
            if ($matches($condition) >= 0) {
                continue 2;
            }
        }
        foreach ((array) get_post_meta($tid, '_et_use_on', false) as $condition) {
            $p = $matches($condition);
            if ($p > $bestPriority) {
                $bestPriority = $p;
                $best = $tid;
            }
        }
    }
    $template = $best !== null ? $best : $default;
    if ($template === null) {
        return ['template' => 0, 'html' => 'THEME-HEADER'];
    }
    if (get_post_meta($template, '_et_header_layout_enabled', true) !== '1') {
        return ['template' => $template, 'html' => ''];
    }
    $lid = (int) get_post_meta($template, '_et_header_layout_id', true);
    if ($lid <= 0) {
        return ['template' => $template, 'html' => 'THEME-HEADER'];
    }
    return ['template' => $template, 'html' => do_blocks((string) get_post_field('post_content', $lid))];
}

add_action('wp_loaded', function () {
    if (!isset($_GET['it_tb_header'])) {
        return;
    }
    $result = it_tb_header_for((int) $_GET['it_tb_header']);
    header('Content-Type: text/html; charset=utf-8');
    echo '<div id="it-tb-header" data-template="' . (int) $result['template'] . '">' . $result['html'] . '</div>';
    exit;
});
