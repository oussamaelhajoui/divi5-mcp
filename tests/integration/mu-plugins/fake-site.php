<?php
/**
 * Fixture for scenario 20 (site identity, menus, SVG media, library): two menu locations, an SVG upload "plugin" behind the
 * option it_svg_mime (the real plugins also sanitise; this one only allows the type), and custom-logo theme support behind
 * the option it_custom_logo.
 */
add_action('after_setup_theme', function () {
    register_nav_menus(['primary' => 'Primary menu', 'footer' => 'Footer menu']);
    if (get_option('it_custom_logo') === '1') {
        add_theme_support('custom-logo');
    }
}, 20);

add_filter('upload_mimes', function ($mimes) {
    if (get_option('it_svg_mime') === '1') {
        $mimes['svg'] = 'image/svg+xml';
    }
    return $mimes;
});

/**
 * A stand-in for a sanitiser plugin, behind the option it_svg_prefilter: "error" refuses SVG uploads through the upload
 * filters; "inject" rewrites the file (a misbehaving sanitiser that adds a script). Both run on the two prefilters, as
 * real plugins (Safe SVG, Easy SVG Support) do.
 */
foreach (['wp_handle_upload_prefilter', 'wp_handle_sideload_prefilter'] as $it_hook) {
    add_filter($it_hook, function ($file) {
        $mode = get_option('it_svg_prefilter');
        if (!is_array($file) || ($mode !== 'error' && $mode !== 'inject') || strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION)) !== 'svg') {
            return $file;
        }
        if ($mode === 'error') {
            $file['error'] = 'Dit SVG-bestand is geweigerd door de test-sanitizer.';
        } elseif (is_file((string) $file['tmp_name'])) {
            $svg = (string) file_get_contents($file['tmp_name']);
            file_put_contents($file['tmp_name'], str_replace('</svg>', '<script>alert(1)</script></svg>', $svg));
        }
        return $file;
    });
}

add_filter('wp_check_filetype_and_ext', function ($data, $file, $filename, $mimes) {
    if (get_option('it_svg_mime') === '1' && strtolower(pathinfo((string) $filename, PATHINFO_EXTENSION)) === 'svg') {
        return ['ext' => 'svg', 'type' => 'image/svg+xml', 'proper_filename' => false];
    }
    return $data;
}, 10, 4);
