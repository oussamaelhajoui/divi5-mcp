<?php
// Phases "yoast" and "rankmath": the SEO plugins write their own notices to debug.log; nothing in it may come from
// divi5-mcp. Its own file so it runs after every yoast.* / rankmath.* scenario (the phase file empties the log first).
// (A function, because scenario files are loaded in the runner's own scope and must not set its variables.)
function it89_debuglog(string $phaseName, string $plugin): void
{
    scenario($phaseName . '.debuglog_nothing_from_divi5_mcp', function () use ($plugin) {
        $log = WP_CONTENT_DIR . '/debug.log';
        $lines = is_file($log) ? array_values(array_filter(explode("\n", (string) file_get_contents($log)))) : [];
        $ours = array_values(array_filter($lines, function ($line) {
            return stripos($line, 'divi5-mcp') !== false || stripos($line, 'divi5mcp') !== false || stripos($line, 'Divi5Mcp') !== false;
        }));
        eq([], $ours, 'debug.log lines that mention divi5-mcp with the real ' . $plugin);
        if ($lines) {
            echo '         (info) ' . count($lines) . " debug.log line(s) from other code, for example:\n";
            foreach (array_slice($lines, 0, 5) as $line) {
                echo '           ' . substr($line, 0, 220) . "\n";
            }
        }
    }, ['phase' => $phaseName]);
}

it89_debuglog('yoast', 'Yoast SEO');
it89_debuglog('rankmath', 'Rank Math');
