<?php
/**
 * Integration runner. Started by in-container.sh inside the wordpress:cli container:
 *   php /it/runner.php [filter]
 * Loads every scenarios/*.php (each calls scenario(...)), runs them in file order and exits 1 on any failure.
 * A scenario tagged with 'known_failure' => reason is reported but does not fail the run.
 */
error_reporting(E_ALL);
ini_set('display_errors', '1');

$_SERVER['HTTP_HOST'] = 'localhost:8089';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REQUEST_METHOD'] = 'GET';
define('WP_USE_THEMES', false);
require '/var/www/html/wp-load.php';
require __DIR__ . '/lib.php';

$filter = isset($argv[1]) ? (string) $argv[1] : '';
$phase = getenv('IT_PHASE') ?: 'main'; // 'main', or 'aioseo' once All in One SEO is installed (scenario option 'phase')
$started = hrtime(true);

$credsFile = '/tmp/it-creds.json';
It::$creds = is_file($credsFile) ? (array) json_decode((string) file_get_contents($credsFile), true) : [];
if (!isset(It::$creds['admin'])) {
    fwrite(STDERR, "No credentials in {$credsFile}: setup.php did not run.\n");
    exit(2);
}

foreach (glob(__DIR__ . '/scenarios/*.php') as $file) {
    require $file;
}

$results = ['pass' => 0, 'fail' => 0, 'known' => 0, 'xpass' => 0, 'skipped' => 0];
$failures = [];
$ran = 0;

foreach (It::$scenarios as $scenario) {
    $name = $scenario['name'];
    $scenarioPhase = isset($scenario['options']['phase']) ? $scenario['options']['phase'] : 'main';
    if ($scenarioPhase !== 'both' && $scenarioPhase !== $phase) {
        continue; // belongs to the other phase: not counted as skipped
    }
    // The final debug-log checks always run: whatever was selected must not have produced PHP notices.
    if ($filter !== '' && stripos($name, $filter) === false && strpos($name, 'debuglog.') !== 0) {
        $results['skipped']++;
        continue;
    }
    It::$current = $name;
    $known = isset($scenario['options']['known_failure']) ? (string) $scenario['options']['known_failure'] : '';
    $t = hrtime(true);
    $error = null;
    try {
        flush_plugin_caches();
        wp_cache_flush();
        call_user_func($scenario['body']);
    } catch (Throwable $e) {
        $error = $e instanceof ItFail ? $e->getMessage() : get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')';
    }
    $ran++;
    $ms = (int) round((hrtime(true) - $t) / 1e6);

    if ($error === null && $known === '') {
        $results['pass']++;
        printf("  PASS   %-42s %5d ms\n", $name, $ms);
    } elseif ($error === null) {
        $results['xpass']++;
        printf("  XPASS  %-42s %5d ms  (tagged known-failure but passes: %s)\n", $name, $ms, $known);
    } elseif ($known !== '') {
        $results['known']++;
        printf("  KNOWN  %-42s %5d ms\n         reason: %s\n         now: %s\n", $name, $ms, $known, $error);
    } else {
        $results['fail']++;
        $failures[] = [$name, $error];
        printf("  FAIL   %-42s %5d ms\n         %s\n", $name, $ms, $error);
    }
}

$seconds = (hrtime(true) - $started) / 1e9;
echo "\n";
printf(
    "[phase %s] Scenarios: %d run, %d passed, %d failed, %d known-failure, %d unexpectedly passing, %d skipped by filter. Assertions: %d. Runner time: %.1fs\n",
    $phase,
    $ran,
    $results['pass'],
    $results['fail'],
    $results['known'],
    $results['xpass'],
    $results['skipped'],
    It::$assertions,
    $seconds
);
if ($failures) {
    echo "FAILED:\n";
    foreach ($failures as $f) {
        echo '  - ' . $f[0] . "\n";
    }
}
exit($results['fail'] > 0 ? 1 : 0);
