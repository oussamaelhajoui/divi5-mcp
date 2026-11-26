<?php
/**
 * Test-only stand-in for the Divi theme's viewport meta: Divi's functions.php hooks et_add_viewport_meta() to wp_head
 * and prints a non-zoomable viewport meta. The stack has no real Divi theme, so set_site_code {viewport_zoom} is
 * tested against this copy of that hook.
 */
if (!function_exists('et_add_viewport_meta')) {
    function et_add_viewport_meta()
    {
        echo '<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=0" />';
    }
    add_action('wp_head', 'et_add_viewport_meta');
}
