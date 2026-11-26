<?php
/**
 * Plugin Name: Fake theme updates (integration tests, scenario 30)
 * Description: While the option it_theme_update exists, WordPress's theme update check is answered locally (no request to
 * api.wordpress.org) and the update_themes transient carries the update in the option, the way a premium theme's updater
 * injects its own update: ['stylesheet' => ..., 'new_version' => ..., 'package' => URL or '' (= no licence key)].
 */
if (!defined('ABSPATH')) {
    return;
}

add_filter('pre_http_request', function ($pre, $args, $url) {
    if ((get_option('it_theme_update', null) === null && get_option('it_theme_update_admin_only', null) === null) || strpos((string) $url, 'api.wordpress.org/themes/update-check') === false) {
        return $pre;
    }
    return ['headers' => [], 'body' => '{"themes":[],"translations":[],"no_update":[]}', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
}, 10, 3);

add_filter('site_transient_update_themes', function ($value) {
    $u = get_option('it_theme_update', null);
    if (!is_array($u) || empty($u['stylesheet'])) {
        return $value;
    }
    if (!is_object($value)) {
        $value = new stdClass();
        $value->last_checked = time();
        $value->checked = [];
    }
    if (!isset($value->response) || !is_array($value->response)) {
        $value->response = [];
    }
    $value->response[$u['stylesheet']] = ['theme' => $u['stylesheet'], 'new_version' => $u['new_version'], 'url' => '', 'package' => $u['package'], 'requires' => '', 'requires_php' => ''];
    return $value;
});

// Option it_theme_update_admin_only: an updater that hooks the transient's SAVE only in wp-admin (as premium theme
// updaters do): its entry is added whenever WordPress stores the update check in an admin request, never elsewhere.
if (is_admin() && is_array(get_option('it_theme_update_admin_only', null))) {
    add_filter('pre_set_site_transient_update_themes', function ($value) {
        $u = get_option('it_theme_update_admin_only');
        if (!is_object($value)) {
            $value = new stdClass();
        }
        if (!isset($value->response) || !is_array($value->response)) {
            $value->response = [];
        }
        $value->response[$u['stylesheet']] = ['theme' => $u['stylesheet'], 'new_version' => $u['new_version'], 'url' => '', 'package' => $u['package'], 'requires' => '', 'requires_php' => ''];
        return $value;
    });
}
