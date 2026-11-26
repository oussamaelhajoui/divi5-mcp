<?php
// 0.11.0 B2: root text files served virtually (llms.txt, humans.txt, security.txt, ads.txt), physical files win,
// generate_llms_txt, robots.txt/sitemap check; phase aioseo: All in One SEO's llms.txt setting wins.

function it32_reset(): void
{
    foreach (['llms.txt', 'llms-full.txt', 'humans.txt', 'security.txt', 'ads.txt'] as $n) {
        delete_option('divi5_mcp_site_file_' . str_replace(['.', '-'], '_', $n));
    }
    delete_option('divi5_mcp_site_files');
    delete_option('divi5_mcp_site_files_history');
}

function it32_file(array $list, string $name): array
{
    foreach ($list['files'] as $f) {
        if ($f['name'] === $name) {
            return $f;
        }
    }
    it_fail('no entry ' . $name);
    return [];
}

scenario('site_files.serve_physical_and_generate', function () {
    it32_reset();
    $physical = ABSPATH . 'ads.txt';
    try {
        $list = ok_call('admin', 'list_site_files')->data;
        eq(5, count($list['files']));
        eq('none', it32_file($list, 'humans.txt')['served_by']);
        $rs = $list['robots_and_sitemap'];
        eq(200, $rs['robots_txt']['status'], 'robots.txt answers');
        eq(true, $rs['robots_references_sitemap'], 'robots.txt names the sitemap');
        eq(true, $rs['sitemap']['is_sitemap_xml'], 'the sitemap answers with XML');
        eq(false, $rs['robots_txt']['blocks_everything']);

        err_call('admin', 'set_site_file', ['name' => 'robots.txt', 'content' => 'x'], 'must be one of');
        err_call('admin', 'set_site_file', ['name' => 'humans.txt', 'content' => '<?php phpinfo();'], 'PHP');
        err_call('admin', 'set_site_file', ['name' => 'humans.txt', 'content' => "Team\n<script>x</script>"], 'HTML');
        err_call('editor', 'set_site_file', ['name' => 'humans.txt', 'content' => 'x'], 'manage_options');

        $dry = ok_call('admin', 'set_site_file', ['name' => 'humans.txt', 'content' => "/* TEAM */\nDeveloper: IT\n", 'dry_run' => true])->data;
        eq(true, $dry['dry_run']);
        eq(404, it_http('GET', '/humans.txt')->status, 'dry run serves nothing');
        ok_call('admin', 'set_site_file', ['name' => 'humans.txt', 'content' => "/* TEAM */\r\nDeveloper: IT\r\n"]);
        $r = it_http('GET', '/humans.txt');
        eq(200, $r->status);
        eq('text/plain; charset=utf-8', strtolower($r->headers['content-type'] ?? ''));
        eq("/* TEAM */\nDeveloper: IT\n", $r->raw);
        has($r->headers['cache-control'] ?? '', 'max-age');

        $sec = ok_call('admin', 'set_site_file', ['name' => 'security.txt', 'content' => "Contact: mailto:security@example.test\n"])->data;
        has(implode(' ', $sec['warnings']), 'Expires');
        has(it_http('GET', '/.well-known/security.txt')->raw, 'Contact: mailto:security@example.test');
        has(it_http('GET', '/security.txt')->raw, 'Contact:');

        // Versions: change and restore.
        ok_call('admin', 'set_site_file', ['name' => 'humans.txt', 'content' => "Developer: changed\n"]);
        $g = ok_call('admin', 'get_site_file', ['name' => 'humans.txt'])->data;
        eq("Developer: changed\n", $g['stored_content']);
        eq(2, count($g['versions']));
        ok_call('admin', 'set_site_file', ['name' => 'humans.txt', 'restore_version' => 0]);
        eq("/* TEAM */\nDeveloper: IT\n", it_http('GET', '/humans.txt')->raw, 'version 0 restored');
        ok_call('admin', 'remove_site_file', ['name' => 'humans.txt']);
        eq(404, it_http('GET', '/humans.txt')->status, 'removed');

        // A physical file wins and is read-only.
        file_put_contents($physical, "example.com, pub-123, DIRECT\n");
        $f = it32_file(ok_call('admin', 'list_site_files')->data, 'ads.txt');
        eq('physical_file', $f['served_by']);
        eq("example.com, pub-123, DIRECT\n", ok_call('admin', 'get_site_file', ['name' => 'ads.txt'])->data['physical_content']);
        err_call('admin', 'set_site_file', ['name' => 'ads.txt', 'content' => "other.com, pub-9, DIRECT\n"], 'physical file');
        err_call('admin', 'remove_site_file', ['name' => 'ads.txt'], 'hosting file manager');

        // llms.txt: review first, store on the second call.
        $page = make_post(['title' => 'IT llms dienst', 'status' => 'publish', 'content' => divi_content(['<p>Dienst</p>'])]);
        wp_update_post(['ID' => $page, 'post_excerpt' => 'Een korte samenvatting van de dienst.']);
        $child = make_post(['title' => 'IT llms subdienst', 'status' => 'publish', 'content' => divi_content(['<p>Sub</p>'])]);
        wp_update_post(['ID' => $child, 'post_parent' => $page]);
        make_post(['title' => 'IT llms concept', 'status' => 'draft']);
        $draft = ok_call('admin', 'generate_llms_txt')->data;
        eq(true, $draft['dry_run']);
        has($draft['content'], "# ");
        has($draft['content'], '- [IT llms dienst](' . get_permalink($page) . '): Een korte samenvatting van de dienst.');
        has($draft['content'], "## IT llms dienst\n\n- [IT llms subdienst](" . get_permalink($child) . ')');
        lacks($draft['content'], 'IT llms concept', 'drafts are not listed');
        eq(404, it_http('GET', '/llms.txt')->status, 'the review call stores nothing');
        err_call('admin', 'generate_llms_txt', ['dry_run' => false], 'expected_sha256');
        err_call('admin', 'generate_llms_txt', ['dry_run' => false, 'expected_sha256' => str_repeat('0', 64)], 'changed since');
        $stored = ok_call('admin', 'generate_llms_txt', ['dry_run' => false, 'expected_sha256' => $draft['sha256']])->data;
        eq(true, $stored['generated']);
        $l = it_http('GET', '/llms.txt');
        eq(200, $l->status);
        has($l->raw, 'IT llms subdienst');
    } finally {
        @unlink($physical);
        it32_reset();
    }
});

scenario('aioseo.site_files_llms_setting_wins', function () {
    it32_reset();
    $before = \Divi5Mcp\Wp\AioseoOptions::read(['sitemap', 'llms', 'enable']);
    ok($before['ok'], 'All in One SEO has the llms.txt option: ' . json_encode($before));
    try {
        ok_call('admin', 'set_site_file', ['name' => 'llms.txt', 'content' => "# IT ours\n"]);
        eq("# IT ours\n", it_http('GET', '/llms.txt')->raw);
        \Divi5Mcp\Wp\AioseoOptions::assign(['sitemap', 'llms', 'enable'], true);
        \Divi5Mcp\Wp\AioseoOptions::save();
        wp_cache_flush();
        $f = it32_file(ok_call('admin', 'list_site_files')->data, 'llms.txt');
        eq('All in One SEO', $f['generated_by_seo_plugin']);
        ok(in_array($f['served_by'], ['seo_plugin', 'physical_file'], true), 'All in One SEO wins: ' . $f['served_by']);
        lacks(it_http('GET', '/llms.txt')->raw, '# IT ours', 'this plugin steps aside');
        $set = ok_call('admin', 'set_site_file', ['name' => 'humans.txt', 'content' => "x\n"])->data;
        eq([], $set['warnings']);
    } finally {
        \Divi5Mcp\Wp\AioseoOptions::assign(['sitemap', 'llms', 'enable'], (bool) $before['value']);
        \Divi5Mcp\Wp\AioseoOptions::save();
        @unlink(dirname(WP_CONTENT_DIR) . '/llms.txt');
        it32_reset();
    }
}, ['phase' => 'aioseo']);
