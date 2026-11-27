<?php
/**
 * Plugin Name: Mail capture and WP Mail SMTP constants (integration tests, scenarios 41 and 42)
 * Description: Test switches for the WP Mail SMTP phase. Everything is off unless its option is set.
 *
 * - option it_mail_capture: "on" = wp_mail() sends nothing: the recipient and subject are recorded in the option
 *   it_mail_captured and wp_mail() answers true. "fail" = wp_mail() fails with an SMTP-like error that names an
 *   address (wp_mail_failed fires, wp_mail() answers false). Anything else: untouched.
 * - option it_wpms_constants: "on" = defines the WP Mail SMTP constants a site owner would put in wp-config.php
 *   (WPMS_ON, a from address, an SMTP port and an SMTP password), before the plugin loads.
 */
if (!defined('ABSPATH')) {
    return;
}

add_filter('pre_wp_mail', function ($return, $atts) {
    $mode = get_option('it_mail_capture', 'off');
    if ($mode === 'on') {
        $captured = get_option('it_mail_captured', []);
        $captured = is_array($captured) ? $captured : [];
        $captured[] = ['to' => isset($atts['to']) ? $atts['to'] : null, 'subject' => isset($atts['subject']) ? (string) $atts['subject'] : ''];
        update_option('it_mail_captured', $captured, false);
        return true;
    }
    if ($mode === 'fail') {
        do_action('wp_mail_failed', new WP_Error('wp_mail_failed', 'SMTP Error: Could not authenticate. Server said: 535 5.7.8 rejected <boss@example.test> from 203.0.113.77'));
        return false;
    }
    return $return;
}, PHP_INT_MAX, 2); // after fake-admin.php, which already keeps every e-mail inside the container

if (get_option('it_wpms_constants', 'off') === 'on') {
    define('WPMS_ON', true);
    define('WPMS_MAIL_FROM', 'locked@example.test');
    define('WPMS_SMTP_PORT', 2525);
    define('WPMS_SMTP_PASS', 'It41-Const-Passw0rd-XYZ');
}
