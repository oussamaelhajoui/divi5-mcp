<?php
/**
 * Plugin Name: Fake trash constants (integration tests)
 * Description: TEST-ONLY. Option it_empty_trash_days = "0" defines EMPTY_TRASH_DAYS 0 (WordPress defines that constant
 * itself only after the must-use plugins load), so a scenario can switch it per request (24-media-trash-and-fixes.php).
 * MEDIA_TRASH cannot be switched this way: WordPress defines it earlier.
 */
if (!defined('ABSPATH')) {
    return;
}

if (!defined('EMPTY_TRASH_DAYS') && get_option('it_empty_trash_days') === '0') {
    define('EMPTY_TRASH_DAYS', 0);
}
