<?php
// search_divi_source / read_divi_source against a fixture "Divi" directory. The stack has no real Divi: the test-only
// filter divi5_mcp_source_roots (fed from the option it_source_roots by the fake-divi mu-plugin) points the roots at it.

function it_source_fixture(): string
{
    $root = WP_CONTENT_DIR . '/uploads/it-fixtures/divi-src';
    wp_mkdir_p($root . '/includes/Section');
    wp_mkdir_p($root . '/includes/Data');
    wp_mkdir_p($root . '/node_modules/pkg');
    wp_mkdir_p($root . '/vendor/lib');
    file_put_contents($root . '/includes/Section/module.json', json_encode([
        'name' => 'divi/section',
        'attributes' => ['module' => ['settings' => ['decoration' => ['animation' => ['style' => ['label' => 'Animation Style', 'default' => 'fade']], 'sticky' => []]]]],
    ], JSON_PRETTY_PRINT));
    file_put_contents($root . '/includes/Data/GlobalData.php', "<?php\nclass GlobalData {\n    // the animation defaults live here\n    const ANIMATION_DURATION = '1000ms';\n    public function colors() {}\n}\n");
    file_put_contents($root . '/includes/Data/long.php', "<?php\n\$x = '" . str_repeat('q', 900) . "needle-in-a-long-line" . str_repeat('r', 900) . "';\n");
    file_put_contents($root . '/includes/Data/readme.txt', "animation in a text file\n");
    file_put_contents($root . '/node_modules/pkg/index.php', "<?php // animation in node_modules\n");
    file_put_contents($root . '/vendor/lib/a.php', "<?php // animation in vendor\n");
    file_put_contents($root . '/includes/Data/big.json', '{"animation":"' . str_repeat('x', 1600000) . '"}');
    file_put_contents($root . '/includes/Data/many.php', "<?php\n" . str_repeat("// repeated-needle\n", 200));
    $link = $root . '/includes/Data/escape.php';
    if (!is_link($link)) {
        @symlink(ABSPATH . 'wp-config.php', $link);
    }
    $dirLink = $root . '/includes/outside';
    if (!is_link($dirLink)) {
        @symlink(ABSPATH . 'wp-includes', $dirLink);
    }
    return $root;
}

function it_with_source_root(callable $body): void
{
    $root = it_source_fixture();
    update_option('it_source_roots', ['Divi theme' => $root]);
    try {
        $body($root);
    } finally {
        delete_option('it_source_roots');
    }
}

scenario('source.search', function () {
    it_with_source_root(function () {
        $r = ok_call('admin', 'search_divi_source', ['query' => 'animation'])->data;
        eq('Divi theme', $r['root_label']);
        $files = array_unique(array_column($r['matches'], 'file'));
        sort($files);
        in_list('includes/Section/module.json', $files);
        in_list('includes/Data/GlobalData.php', $files);
        not_in_list('includes/Data/readme.txt', $files, 'only .php and .json');
        foreach ($files as $file) {
            lacks($file, 'node_modules', 'skipped directory');
            lacks($file, 'vendor/', 'skipped directory');
            lacks($file, 'big.json', 'files over 1.5 MB are skipped');
            lacks($file, 'escape.php', 'a symlink that leaves the root is not followed');
        }
        eq(false, $r['truncated']);
        ok($r['files_scanned'] >= 3 && $r['files_scanned'] < 30, 'files_scanned');
        ok(isset($r['elapsed_ms']));
        has($r['note'], 'GPL');
        $php = null;
        foreach ($r['matches'] as $m) {
            if ($m['file'] === 'includes/Data/GlobalData.php' && $m['line'] === 3) {
                $php = $m;
            }
        }
        ok($php !== null, 'line 3 of GlobalData.php');
        eq('// the animation defaults live here', $php['text']);
        eq([['line' => 2, 'text' => 'class GlobalData {'], ['line' => 4, 'text' => "const ANIMATION_DURATION = '1000ms';"]], $php['context']);

        // file_glob, context_lines 0, max_results and truncation.
        $g = ok_call('admin', 'search_divi_source', ['query' => 'animation', 'file_glob' => '*module.json', 'context_lines' => 0])->data;
        eq(['includes/Section/module.json'], array_values(array_unique(array_column($g['matches'], 'file'))));
        eq([], $g['matches'][0]['context']);
        $g2 = ok_call('admin', 'search_divi_source', ['query' => 'animation', 'file_glob' => '*GlobalData*'])->data;
        eq(['includes/Data/GlobalData.php'], array_values(array_unique(array_column($g2['matches'], 'file'))));
        $many = ok_call('admin', 'search_divi_source', ['query' => 'repeated-needle', 'max_results' => 5])->data;
        eq(5, count($many['matches']));
        eq(true, $many['truncated']);
        eq(0, count(ok_call('admin', 'search_divi_source', ['query' => 'no-such-text-anywhere'])->data['matches']));

        // Long lines are clipped around the match.
        $long = ok_call('admin', 'search_divi_source', ['query' => 'needle-in-a-long-line'])->data['matches'][0];
        ok(strlen($long['text']) <= 310, 'clipped to about 300 characters, got ' . strlen($long['text']));
        has($long['text'], 'needle-in-a-long-line');

        // Regex.
        $rx = ok_call('admin', 'search_divi_source', ['query' => 'ANIMATION_\w+', 'regex' => true])->data;
        eq('includes/Data/GlobalData.php', $rx['matches'][0]['file']);
        err_call('admin', 'search_divi_source', ['query' => '(a+)+$', 'regex' => true], 'Groups');
        err_call('admin', 'search_divi_source', ['query' => str_repeat('a', 201), 'regex' => true], '200 characters');
        err_call('admin', 'search_divi_source', ['query' => ''], '"query" is required');
        err_call('admin', 'search_divi_source', [], 'required');
    });
});

scenario('source.read_lines_and_json_pointer', function () {
    it_with_source_root(function () {
        $r = ok_call('admin', 'read_divi_source', ['file' => 'includes/Data/GlobalData.php', 'start_line' => 2, 'lines' => 3])->data;
        eq('includes/Data/GlobalData.php', $r['file']);
        eq('Divi theme', $r['root_label']);
        eq(2, $r['start_line']);
        eq(4, $r['end_line']);
        eq(7, $r['total_lines']);
        eq([['line' => 2, 'text' => 'class GlobalData {'], ['line' => 3, 'text' => '    // the animation defaults live here'], ['line' => 4, 'text' => "    const ANIMATION_DURATION = '1000ms';"]], $r['lines']);
        has($r['note'], 'GPL');

        // At most 200 lines, each at most 400 characters.
        $many = ok_call('admin', 'read_divi_source', ['file' => 'includes/Data/many.php', 'lines' => 500])->data;
        eq(200, count($many['lines']));
        $long = ok_call('admin', 'read_divi_source', ['file' => 'includes/Data/long.php', 'start_line' => 2, 'lines' => 1])->data;
        ok(strlen($long['lines'][0]['text']) <= 404, 'line cut at 400 characters');
        err_call('admin', 'read_divi_source', ['file' => 'includes/Data/GlobalData.php', 'start_line' => 99], 'past the end');

        // JSON pointer.
        $p = ok_call('admin', 'read_divi_source', ['file' => 'includes/Section/module.json', 'json_pointer' => '/attributes/module/settings/decoration/animation'])->data;
        eq('Animation Style', $p['value']['style']['label']);
        eq('fade', $p['value']['style']['default']);
        eq(false, $p['clipped']);
        $empty = ok_call('admin', 'read_divi_source', ['file' => 'includes/Section/module.json', 'json_pointer' => '/attributes/module/settings/decoration/sticky'])->obj;
        eq(true, $empty->value instanceof stdClass || $empty->value === [], 'an empty registered group');
        $e = err_call('admin', 'read_divi_source', ['file' => 'includes/Section/module.json', 'json_pointer' => '/attributes/module/settings/decoration/nothing'], 'does not exist');
        has($e->text, 'animation, sticky', 'lists the keys that do exist');
        err_call('admin', 'read_divi_source', ['file' => 'includes/Section/module.json', 'json_pointer' => 'attributes'], 'must start with');
        err_call('admin', 'read_divi_source', ['file' => 'includes/Data/GlobalData.php', 'json_pointer' => '/a'], 'only works on .json');
    });
});

scenario('source.path_escapes_and_limits_are_refused', function () {
    it_with_source_root(function () {
        $refused = [
            '../../../wp-config.php' => '".." is not allowed',
            'includes/../../../wp-config.php' => '".." is not allowed',
            '/var/www/html/wp-config.php' => 'Absolute paths',
            ABSPATH . 'wp-config.php' => 'Absolute paths',
            'C:\\Windows\\win.ini' => 'Absolute paths',
            'php://filter/resource=includes/Data/GlobalData.php' => 'Stream wrappers',
            'includes/Data/readme.txt' => 'Only .php and .json',
            'includes/Data/GlobalData.php.bak' => 'Only .php and .json',
            'node_modules/pkg/index.php' => 'node_modules',
            'vendor/lib/a.php' => 'vendor',
            'includes/Data/escape.php' => 'outside',          // symlink to wp-config.php
            'includes/outside/version.php' => 'outside',        // symlinked directory to wp-includes
            'includes/Data/big.json' => '1.5 MB',
            'includes/Data/nothing-here.php' => 'No file',
        ];
        foreach ($refused as $file => $needle) {
            $e = err_call('admin', 'read_divi_source', ['file' => $file], $needle);
            lacks($e->text, 'DB_PASSWORD', "$file: no secret in the answer");
            lacks($e->text, 'ABSPATH', "$file: no wp-config content");
        }
        // The symlinked file never shows up in a search either, and wp-config content is never returned.
        $s = ok_call('admin', 'search_divi_source', ['query' => 'DB_PASSWORD'])->data;
        eq([], $s['matches']);
        $s = ok_call('admin', 'search_divi_source', ['query' => 'wp_version', 'file_glob' => '*version.php'])->data;
        eq([], $s['matches'], 'a symlinked directory is not followed');
        err_call('admin', 'read_divi_source', ['file' => ''], 'required');
        err_call('admin', 'read_divi_source', [], 'required');
        err_call('admin', 'read_divi_source', ['file' => 'includes/Data/GlobalData.php', 'root' => 'Divi Builder plugin'], 'No file');
    });
});

scenario('source.search_stops_at_the_file_limit', function () {
    it_with_source_root(function ($root) {
        $dir = $root . '/bulk';
        wp_mkdir_p($dir);
        for ($i = 0; $i < 4100; $i++) {
            file_put_contents($dir . '/f' . $i . '.json', '{"n":' . $i . '}');
        }
        try {
            $r = ok_call('admin', 'search_divi_source', ['query' => 'zzz-not-there'])->data;
            eq(true, $r['truncated']);
            ok(isset($r['stopped_by']), 'says why it stopped');
            has($r['stopped_by'], 'limit');
            ok($r['files_scanned'] <= 4000, 'at most 4000 files, got ' . $r['files_scanned']);
        } finally {
            foreach (glob($dir . '/*.json') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    });
});

scenario('source.access_and_roots', function () {
    // Administrators only.
    foreach (['editor', 'author', 'contributor', 'subscriber'] as $user) {
        not_in_list('search_divi_source', tool_names($user), $user);
        err_call($user, 'search_divi_source', ['query' => 'x']);
        err_call($user, 'read_divi_source', ['file' => 'a.php']);
    }
    in_list('search_divi_source', tool_names('admin'));
    in_list('read_divi_source', tool_names('admin'));
    // The stack has no Divi theme or Divi Builder plugin, and the filter option is unset: nothing to read, said clearly.
    delete_option('it_source_roots');
    err_call('admin', 'search_divi_source', ['query' => 'animation'], 'not found on this server');
    err_call('admin', 'read_divi_source', ['file' => 'a.php'], 'not found on this server');
});
