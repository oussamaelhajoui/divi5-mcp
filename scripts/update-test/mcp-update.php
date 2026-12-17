<?php
// What the tool update_self does without a zip: look up the newest release, download and check it, then install it
// (the two calls of a dangerous tool: preview, then the confirmed call). Runs inside the web container, because the
// health check after the swap requests the site itself.
$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);
try {
    $first = Divi5Mcp\Wp\SelfUpdate::binding([]);
    $preview = Divi5Mcp\Wp\SelfUpdate::preview([]);
    $second = Divi5Mcp\Wp\SelfUpdate::binding([]);
    $result = Divi5Mcp\Wp\SelfUpdate::update([]);
    echo 'preview:' . $preview['new_version'] . '|source:' . $preview['source'] . '|bound:' . ($first === $second && $first === $preview['sha256'] ? 'release' : 'differs')
        . '|updated:' . var_export($result['updated'], true) . '|version:' . $result['version'] . "\n";
} catch (Throwable $e) {
    echo 'refused:' . $e->getMessage() . "\n";
}
