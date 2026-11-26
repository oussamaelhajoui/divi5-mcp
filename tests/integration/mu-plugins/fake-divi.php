<?php
/**
 * Plugin Name: Fake Divi (integration tests)
 * Description: Stands in for Divi 5 so divi5-mcp can be tested without the commercial theme.
 *
 * - ET_BUILDER_VERSION: 5.18.2, or the option it_fake_divi_version ("none" = not defined),
 *   or a constant IT_FAKE_DIVI_VERSION defined earlier (for example in wp-config).
 * - Dynamic divi/* blocks with simple render callbacks (deliberately no divi/placeholder, like real Divi).
 * - The et_* post types of Divi.
 * - it_revisions_to_keep option: overrides wp_revisions_to_keep (the suite toggles it per scenario).
 * - Lets WordPress download from the host "wordpress" (the stack's own web server) for the import_media test.
 */
if (!defined('ABSPATH')) {
    return;
}

$it_version = defined('IT_FAKE_DIVI_VERSION') ? IT_FAKE_DIVI_VERSION : '5.18.2';
if (!defined('IT_FAKE_DIVI_VERSION') && function_exists('is_blog_installed') && is_blog_installed()) {
    $it_version = (string) get_option('it_fake_divi_version', '5.18.2');
}
if ($it_version !== '' && $it_version !== 'none' && !defined('ET_BUILDER_VERSION')) {
    define('ET_BUILDER_VERSION', $it_version);
}

add_action('init', function () {
    foreach (['et_pb_layout', 'et_header_layout', 'et_body_layout', 'et_footer_layout', 'et_template', 'et_theme_builder'] as $type) {
        register_post_type($type, [
            'public' => false,
            'show_ui' => true,
            'capability_type' => 'post',
            'supports' => ['title', 'editor', 'author', 'excerpt', 'revisions'],
            'labels' => ['name' => $type, 'singular_name' => $type],
        ]);
    }

    // A module without builderVersion among its registered attributes, like the real Divi modules.
    register_block_type('divi/blurb', [
        'title' => 'Fake blurb',
        'category' => 'widgets',
        'attributes' => [
            // Registered settings in the shape of the real module metadata, for get_attribute_reference.
            'module' => ['type' => 'object', 'settings' => [
                'advanced' => [
                    'dividers' => ['panel' => 'design', 'groupType' => 'group', 'component' => ['name' => 'divi/dividers']],
                    'html' => [],
                ],
                'decoration' => [
                    'animation' => [
                        'style' => ['label' => 'Animation Style', 'description' => 'Pick the <b>style</b> of the animation.', 'attrName' => 'module.decoration.animation', 'subName' => 'style', 'component' => ['type' => 'field', 'name' => 'divi/select', 'props' => ['options' => ['fade' => ['label' => 'Fade'], 'slide' => ['label' => 'Slide']], 'default' => 'fade']]],
                        'duration' => ['label' => 'Duration', 'attrName' => 'module.decoration.animation', 'subName' => 'duration', 'defaultValue' => '1000ms', 'component' => ['type' => 'field', 'name' => 'divi/range']],
                    ],
                    'scroll' => [],
                    'boxShadow' => ['item' => ['label' => 'Box Shadow', 'attrName' => 'module.decoration.boxShadow', 'component' => ['name' => 'divi/box-shadow']]],
                ],
            ]],
            'content' => ['type' => 'object'],
        ],
        'render_callback' => function ($attrs, $content) {
            return '<div class="fake-blurb">' . $content . '</div>';
        },
    ]);

    $modules = ['section', 'row', 'column', 'text', 'image', 'button', 'divider', 'signup', 'heading', 'fullwidth-header', 'row-inner', 'column-inner'];
    foreach ($modules as $name) {
        register_block_type('divi/' . $name, [
            'title' => 'Fake ' . $name,
            'category' => 'widgets',
            'attributes' => [
                'module' => ['type' => 'object'],
                'content' => ['type' => 'object'],
                'builderVersion' => ['type' => 'string'],
                'button' => ['type' => 'object'],
                'image' => ['type' => 'object'],
                'divider' => ['type' => 'object'],
                'field' => ['type' => 'object'],
                'style' => ['type' => 'array'],
                'lock' => ['type' => 'object'],
            ],
            'render_callback' => function ($attrs, $content) use ($name) {
                $extra = '';
                if (isset($attrs['content']['innerContent']['desktop']['value']) && is_string($attrs['content']['innerContent']['desktop']['value'])) {
                    $extra = html_entity_decode($attrs['content']['innerContent']['desktop']['value']);
                }
                return '<div class="fake-' . $name . '">' . $extra . $content . '</div>';
            },
        ]);
    }

    // Container and item modules with registered attributes in the shape of the real module metadata (see
    // tests/fixtures/modules): elements with settings.innerContent, the title and content elements of the blurb
    // (no labelled item: the starter infers them), decoration groups font / bodyFont. Their settings (childrenName,
    // category) come from fake-divi-module-api.php.
    $moduleElement = ['type' => 'object', 'settings' => [
        'meta' => ['meta' => ['label' => 'Admin Label', 'attrName' => 'module.meta', 'subName' => 'adminLabel']],
        'advanced' => ['text' => ['groupType' => 'group-item', 'item' => ['label' => 'Text Color', 'attrName' => 'module.advanced.text']]],
        'decoration' => ['spacing' => ['groupType' => 'group-item', 'item' => ['label' => 'Spacing', 'attrName' => 'module.decoration.spacing']]],
    ]];
    $titleElement = static function (string $tag) {
        return ['type' => 'object', 'tagName' => $tag, 'inlineEditor' => 'plainText', 'allowHtml' => true, 'elementType' => 'headingLink', 'settings' => [
            'innerContent' => [],
            'decoration' => ['font' => ['component' => ['props' => ['dynamicSubgroupHost' => true]]]],
        ]];
    };
    $contentElement = ['type' => 'object', 'elementType' => 'content', 'settings' => [
        'innerContent' => ['item' => ['groupSlug' => 'contentText', 'category' => 'basic_option', 'features' => ['dynamicContent' => ['type' => 'text']]]],
        'decoration' => ['bodyFont' => ['component' => ['props' => ['dynamicSubgroupHost' => true]]]],
    ]];
    $listTitle = ['type' => 'object', 'tagName' => 'span', 'inlineEditor' => 'plainText', 'elementType' => 'headingLink', 'settings' => [
        'innerContent' => ['item' => ['groupSlug' => 'contentText', 'attrName' => 'title.innerContent', 'label' => 'Title', 'features' => ['dynamicContent' => ['type' => 'text']], 'component' => ['name' => 'divi/text', 'type' => 'field']]],
    ]];
    $iconElement = ['type' => 'object', 'settings' => ['innerContent' => ['groupType' => 'group-items', 'items' => [
        'icon' => ['label' => 'Icon', 'subName' => 'icon', 'component' => ['type' => 'field', 'name' => 'divi/icon-picker']],
    ]]]];
    $containerRender = static function (string $class) {
        return static function ($attrs, $content) use ($class) {
            $own = '';
            foreach (['title', 'content'] as $element) {
                if (isset($attrs[$element]['innerContent']['desktop']['value']) && is_string($attrs[$element]['innerContent']['desktop']['value'])) {
                    $own .= '<div class="' . $element . '">' . $attrs[$element]['innerContent']['desktop']['value'] . '</div>';
                }
            }
            return '<div class="' . $class . '">' . $own . $content . '</div>';
        };
    };
    foreach ([
        'accordion' => ['module' => $moduleElement],
        'accordion-item' => ['module' => $moduleElement, 'title' => $titleElement('h5'), 'content' => $contentElement],
        'icon-list' => ['module' => $moduleElement],
        'icon-list-item' => ['module' => $moduleElement, 'title' => $listTitle, 'icon' => $iconElement],
    ] as $name => $attributes) {
        register_block_type('divi/' . $name, [
            'title' => 'Fake ' . $name,
            'category' => 'widgets',
            'attributes' => $attributes + ['builderVersion' => ['type' => 'string']],
            'render_callback' => $containerRender('fake-' . $name),
        ]);
    }
}, 20);

add_filter('wp_revisions_to_keep', function ($num) {
    $override = get_option('it_revisions_to_keep', null);
    return $override === null || $override === '' ? $num : (int) $override;
}, 99);

// download_url() uses wp_safe_remote_get(), which refuses hosts that resolve to private addresses.
// Allowing exactly the stack's own web server keeps that protection for everything else.
add_filter('http_request_host_is_external', function ($external, $host) {
    return $host === 'wordpress' ? true : $external;
}, 10, 2);

// Proves that the suite's "debug log must be empty" check can see web-side output: while the option it_log_canary is
// set, every REST request writes one line through error_log() (which WP_DEBUG_LOG sends to wp-content/debug.log).
add_action('rest_api_init', function () {
    if (get_option('it_log_canary')) {
        error_log('it-canary: debug log is wired up');
    }
});

// Prints the page-level custom CSS meta in the head of singular views, like Divi does (for the set_page_css scenarios).
add_action('wp_head', function () {
    if (is_singular()) {
        $css = get_post_meta(get_the_ID(), '_et_pb_custom_css', true);
        if (is_string($css) && $css !== '') {
            echo '<style id="et-builder-page-custom-style">' . $css . '</style>' . "
";
        }
    }
});

// TEST-ONLY: the plugin applies the divi5_mcp_source_roots filter only when this constant is true.
if (!defined('DIVI5_MCP_TESTING')) {
    define('DIVI5_MCP_TESTING', true);
}

// TEST-ONLY: points the roots of search_divi_source / read_divi_source at a fixture directory (option it_source_roots,
// label => path). Without the option the plugin's own roots (none on this stack) apply.
add_filter('divi5_mcp_source_roots', function ($roots) {
    $override = get_option('it_source_roots', null);
    return is_array($override) ? $override : $roots;
});
