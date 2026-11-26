<?php
// get_authoring_guide: the core guide stays within its size budget, features come as topics.

function guide_text(string $user, $args = null): string
{
    $out = ok_call($user, 'get_authoring_guide', $args);
    return $out->text;
}

function guide_topic_ids(string $guide): array
{
    $start = strpos($guide, "\n## Topics\n");
    ok($start !== false, 'the core guide has a Topics section');
    $block = substr($guide, $start + 1);
    $next = strpos($block, "\n## ", 4);
    if ($next !== false) {
        $block = substr($block, 0, $next);
    }
    preg_match_all('/^- ([a-z][a-z0-9_]*): (.+)$/m', $block, $m);
    return $m[1];
}

scenario('guide.core_guide_and_topics', function () {
    delete_option('divi5_mcp_design_system');
    $guide = guide_text('admin');
    $max = 30000;
    ok(strlen($guide) <= $max, 'core guide within ' . $max . ' bytes, is ' . strlen($guide));
    has($guide, 'Before using the tools of a topic, call get_authoring_guide with that topic.');
    // The budget: at least 4000 bytes stay for the module list, and the list is not shortened on this stack.
    $modules = strpos($guide, '## 14. Divi modules on this site');
    ok($modules !== false, 'module list present');
    echo sprintf("         (info) core guide: %d bytes in all, %d before the module list\n", strlen($guide), $modules);
    ok($modules <= $max - 4000, 'at least 4000 bytes left for the module list, text before it is ' . $modules . ' bytes');
    ok(strpos($guide, 'the module list was shortened') === false, 'module list not shortened');
    ok(strpos($guide, 'more modules not listed') === false, 'every module listed');
    foreach (['divi/section', 'divi/fullwidth-header', 'divi/column-inner', 'divi/signup'] as $module) {
        has($guide, $module, 'module list');
    }
    // Essential sections stay in the core guide.
    foreach (['SEO workflow', 'Images and videos must live in THIS site', 'set_page_css', 'Choose the right module', 'Keep every call under about 5 KB', 'S6.', 'S2. A divi/section contains only divi/row. A section is fullwidth only when module.advanced.type.desktop.value is exactly "fullwidth"'] as $needle) {
        has($guide, $needle);
    }
    // Feature texts are topics, not part of the core guide.
    ok(strpos($guide, 'Preview links ask SiteGround to bypass') === false, 'cache text is a topic');

    $ids = guide_topic_ids($guide);
    ok(count($ids) >= 8, 'at least 8 topics listed, got ' . implode(',', $ids));
    eq(count($ids), count(array_unique($ids)), 'topic ids are unique');
    foreach (['theme_builder', 'site_identity', 'variables', 'cache', 'library', 'media_video_svg'] as $id) {
        ok(in_array($id, $ids, true), 'topic ' . $id . ' is listed');
    }
    foreach ($ids as $id) {
        $text = guide_text('admin', ['topic' => $id]);
        ok(strlen(trim($text)) > 100, 'topic ' . $id . ' is not empty');
        has($text, '## Topic ' . $id . ':');
        ok(strpos($text, '## 14. Divi modules') === false, 'topic ' . $id . ' has no module list');
    }
    // Case-insensitive; one topic only.
    $cache = guide_text('admin', ['topic' => ' CACHE ']);
    has($cache, 'get_cache_status');
    ok(strpos($cache, 'set_site_identity') === false, 'only the requested topic');
    // All topics, without the size cap and without the module list.
    $all = guide_text('admin', ['topic' => 'all']);
    foreach ($ids as $id) {
        has($all, '## Topic ' . $id . ':');
    }
    ok(strpos($all, '## 14. Divi modules') === false, 'all has no module list');
    // Unknown topic: the refusal lists the valid ids.
    $err = err_call('admin', 'get_authoring_guide', ['topic' => 'nope'], 'Unknown topic "nope"');
    foreach ($ids as $id) {
        has($err->text, $id, 'valid ids in the refusal');
    }
    has($err->text, 'all');
    // An editor gets the same guide.
    ok(count(guide_topic_ids(guide_text('editor'))) === count($ids), 'editor sees the same topics');
});
