<?php
// The 0.14 knowledge topics (breakpoints, divi_features, delivery) are topics, not core guide text, and the core
// guide keeps its size budget when more topics are added.

/** @return array{block: string, lines: string[]} the Topics section of the core guide */
function kg76_topics(string $guide): array
{
    $start = strpos($guide, "\n## Topics\n");
    ok($start !== false, 'the core guide has a Topics section');
    $block = substr($guide, $start + 1);
    $next = strpos($block, "\n## ", 4);
    if ($next !== false) {
        $block = substr($block, 0, $next + 1);
    }
    preg_match_all('/^- [a-z][a-z0-9_]*: .+$/m', $block, $m);
    return ['block' => $block, 'lines' => $m[0]];
}

scenario('knowledge_guide.new_topics_stay_out_of_the_core', function () {
    delete_option('et_divi_builder_breakpoints');
    update_option('it_fake_divi_version', '5.18.2');
    flush_plugin_caches();
    $guide = ok_call('admin', 'get_authoring_guide')->text;
    $topics = kg76_topics($guide);
    $listed = implode("\n", $topics['lines']);
    foreach (['breakpoints: Breakpoints', 'divi_features: Native Divi features', 'delivery: Delivery check'] as $line) {
        has($listed, '- ' . $line);
    }
    // The full texts are only in the topics.
    $core = str_replace($topics['block'], '', $guide);
    foreach (['aspectRatio', 'check_page_ready', 'phoneWide', 'backdropBlur'] as $needle) {
        lacks($core, $needle, 'not in the core guide');
    }
    // Each topic says what it is for in its first sentence.
    has(ok_call('admin', 'get_authoring_guide', ['topic' => 'breakpoints'])->text, 'Divi 5 has seven breakpoints (phone, phoneWide, tablet, tabletWide, desktop, widescreen, ultraWide)');
    has(ok_call('admin', 'get_authoring_guide', ['topic' => 'breakpoints'])->text, '- phone: 0-767px');
    has(ok_call('editor', 'get_authoring_guide', ['topic' => 'delivery'])->text, 'check_page_ready');
});

scenario('knowledge_guide.core_budget_with_six_more_topics', function () {
    delete_option('divi5_mcp_design_system');
    flush_plugin_caches();
    $guide = ok_call('admin', 'get_authoring_guide')->text;
    $max = 30000;
    $reserve = 4000;
    $modules = strpos($guide, '## 14. Divi modules on this site');
    ok($modules !== false, 'module list present');
    ok(strlen($guide) <= $max, 'guide within ' . $max . ' bytes, is ' . strlen($guide));
    ok($modules <= $max - $reserve, 'the core guide leaves ' . $reserve . ' bytes for the module list, text before it is ' . $modules . ' bytes');

    // What the core costs without any topic summary: the instruction and one "- id: Title" line per topic. Six more
    // topics (the other 0.14 branches) of about 45 bytes each must still fit; the list then drops its summaries.
    $topics = kg76_topics($guide);
    $bare = strlen("Before using the tools of a topic, call get_authoring_guide with that topic.\n\n");
    foreach ($topics['lines'] as $line) {
        $parts = explode(' - ', $line, 2);
        $bare += strlen($parts[0]) + 1;
    }
    $fixed = $modules - strlen($topics['block']);
    $worst = $fixed + strlen("## Topics\n") + $bare + 6 * 45;
    echo sprintf("         (info) core without topics: %d bytes; bare list of %d topics: %d; with six more topics: %d of %d\n", $fixed, count($topics['lines']), $bare, $worst, $max - $reserve);
    ok($worst <= $max - $reserve, 'the core guide still fits with six more topics: ' . $worst . ' of ' . ($max - $reserve) . ' bytes');
});
