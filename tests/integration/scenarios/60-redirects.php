<?php
// The redirect tools. Main phase: the 301 Redirects plugin is not installed and every tool says so. Phase "redirects"
// (phases/redirects.sh): the REAL eps-301-redirects from wordpress.org; redirects are saved through the tools and then
// fetched over HTTP without following redirects, so the 301 and its Location come from the plugin itself.

const IT60_HOME = 'http://localhost:8089';

function it_redir(string $name, callable $body): void
{
    scenario($name, $body, ['phase' => 'redirects']);
}

function it60_table(): string
{
    return it_wpdb()->prefix . 'redirects';
}

function it60_count(): int
{
    return (int) it_wpdb()->get_var('SELECT COUNT(*) FROM ' . it60_table());
}

/** @return array<string, mixed>|null the stored row */
function it60_row(int $id): ?array
{
    $row = it_wpdb()->get_row(it_wpdb()->prepare('SELECT * FROM ' . it60_table() . ' WHERE id = %d', $id), ARRAY_A);
    return is_array($row) ? $row : null;
}

function it60_hash(): string
{
    return (string) ok_call('admin', 'list_redirects', ['check_targets' => false])->data['state_hash'];
}

/** Saves through the tool with a fresh state hash. */
function it60_save(array $args): array
{
    return ok_call('admin', 'save_redirect', $args + ['expected_state_hash' => it60_hash()])->data;
}

function it60_insert(string $from, string $to, string $status = '301'): int
{
    it_wpdb()->insert(it60_table(), ['url_from' => $from, 'url_to' => $to, 'status' => $status, 'type' => is_numeric($to) ? 'post' : 'url']);
    return (int) it_wpdb()->insert_id;
}

function it_redir_page(string $slug, int $parent = 0): int
{
    $id = make_post(['status' => 'publish', 'title' => 'IT60 ' . $slug, 'name' => $slug]);
    if ($parent > 0) {
        wp_update_post(['ID' => $id, 'post_parent' => $parent]);
    }
    return $id;
}

/** Runs $body with the loopback fixture on (mu-plugins/it-loopback-host.php): server-side requests carry the site's host. */
function it60_with_loopback(callable $body): void
{
    update_option('it_loopback_host', '1');
    try {
        $body();
    } finally {
        delete_option('it_loopback_host');
    }
}

// ---------------------------------------------------------------- main phase: the plugin is absent

scenario('redirects_absent.tools_explain', function () {
    it60_with_loopback(function () {
        $names = tool_names('admin');
        foreach (['list_redirects', 'save_redirect', 'delete_redirect', 'import_redirects', 'restore_redirects', 'get_redirect_404_log', 'suggest_redirects', 'test_redirect'] as $tool) {
            in_list($tool, $names);
            not_in_list($tool, tool_names('editor'), $tool . ' needs manage_options');
        }
        $list = ok_call('admin', 'list_redirects')->data;
        eq(false, $list['active']);
        has($list['note'], 'install_plugin {"slug": "eps-301-redirects"}');
        eq(false, ok_call('admin', 'get_redirect_404_log')->data['active']);
        eq(false, ok_call('admin', 'suggest_redirects')->data['active']);
        err_call('admin', 'save_redirect', ['source' => '/old', 'target' => 'https://example.org/', 'dry_run' => true], 'is not active on this site');
        err_call('admin', 'delete_redirect', ['id' => 1, 'dry_run' => true], 'eps-301-redirects');
        err_call('admin', 'import_redirects', ['redirects' => [['source' => '/old', 'target' => 'https://example.org/']], 'dry_run' => true], 'is not active');
        err_call('admin', 'restore_redirects', ['index' => 0], 'is not active');
        // The live test works without the plugin: it only asks the site.
        $test = ok_call('admin', 'test_redirect', ['path' => '/'])->data;
        eq(200, $test['status']);
        eq(false, $test['redirects']);
        has($test['note'], 'not active');
        err_call('admin', 'test_redirect', ['path' => 'https://example.org/x'], 'without scheme and host');
        // No guide topic while the plugin is not there.
        err_call('admin', 'get_authoring_guide', ['topic' => 'redirects'], 'Unknown topic');
    });
});

// ---------------------------------------------------------------- phase redirects: the real plugin

it_redir('redirects.detect_and_list_empty', function () {
    $list = ok_call('admin', 'list_redirects')->data;
    eq(true, $list['active']);
    ok(preg_match('/^\d+\.\d+/', (string) $list['plugin_version']) === 1, 'plugin version: ' . it_show($list['plugin_version']));
    echo '         (info) 301 Redirects ' . $list['plugin_version'] . "\n";
    eq([], $list['redirects']);
    eq(0, $list['total']);
    eq([], $list['snapshots']);
    ok(preg_match('/^[0-9a-f]{16}$/', (string) $list['state_hash']) === 1, 'state hash');
    eq(0, it60_count());
    $topic = ok_call('admin', 'get_authoring_guide', ['topic' => 'redirects'])->text;
    has($topic, 'save_redirect');
    has($topic, 'test_redirect');
});

it_redir('redirects.add_and_the_plugin_answers_301', function () {
    it60_with_loopback(function () {
        $page = it_redir_page('it60-nieuw-adres');
        $url = (string) get_permalink($page);
        eq(404, it_http('GET', '/it60-oud-adres')->status, 'the old path is a 404 before the redirect');
    
        $args = ['source' => '/It60-Oud-Adres/', 'target' => $page];
        $dry = ok_call('admin', 'save_redirect', $args + ['dry_run' => true])->data;
        eq(true, $dry['dry_run']);
        eq('add', $dry['action']);
        eq('/It60-Oud-Adres', $dry['redirect']['source']);
        eq($url, $dry['redirect']['target_url']);
        eq(301, $dry['redirect']['status']);
        eq(0, it60_count(), 'dry_run stores nothing');
        err_call('admin', 'save_redirect', $args, 'expected_state_hash');
        err_call('admin', 'save_redirect', $args + ['expected_state_hash' => '0000000000000000'], 'changed since you read them');
        eq(0, it60_count());
    
        $saved = ok_call('admin', 'save_redirect', $args + ['expected_state_hash' => $dry['state_hash']])->data;
        eq(true, $saved['verified']);
        eq(0, $saved['snapshot_index']);
        eq(IT60_HOME . '/It60-Oud-Adres', $saved['cache'][0]['url'], 'the old address is purged from the cache');
        ok(!isset($saved['cache'][0]['note']), 'the purge ran: ' . it_show($saved['cache'][0]));
        $id = (int) $saved['saved']['id'];
        $row = it60_row($id);
        eq('It60-Oud-Adres', $row['url_from'], 'stored as the plugin stores it: no outer slashes');
        eq((string) $page, $row['url_to']);
        eq('301', $row['status']);
        eq('post', $row['type']);
    
        // The real plugin answers; letter case and a trailing slash do not matter, a query string does.
        foreach (['/it60-oud-adres', '/IT60-OUD-ADRES/', '/It60-Oud-Adres'] as $path) {
            $r = it_http('GET', $path);
            eq(301, $r->status, $path);
            eq($url, $r->headers['location'] ?? null, $path . ' Location');
        }
        eq(404, it_http('GET', '/it60-oud-adres?utm_source=x')->status, 'the plugin compares the whole request, query included');
    
        $test = ok_call('admin', 'test_redirect', ['path' => '/it60-oud-adres'])->data;
        eq(301, $test['status']);
        eq($url, $test['location']);
        eq(true, $test['redirects']);
        has($test['verdict'], 'OK: redirect ' . $id);
        $none = ok_call('admin', 'test_redirect', ['path' => '/it60-geen-redirect-qzx'])->data;
        eq(404, $none['status']);
        has($none['verdict'], 'No redirect is stored');
    
        $list = ok_call('admin', 'list_redirects', ['search' => 'oud-adres'])->data;
        eq(1, $list['total']);
        $item = $list['redirects'][0];
        eq($id, $item['id']);
        eq('/It60-Oud-Adres', $item['source']);
        eq($page, $item['target_post_id']);
        eq($url, $item['target_url']);
        eq(true, $item['active']);
        ok($item['hits'] >= 4, 'the plugin counted the hits: ' . $item['hits']);
        eq([], $item['problems']);
        eq(1, count($list['snapshots']));
    
        // A full URL of a page on this site: the plugin itself turns it into the post id.
        $second = it60_save(['source' => '/it60-oud-twee', 'target' => $url]);
        eq(true, $second['verified']);
        eq((string) $page, it60_row((int) $second['saved']['id'])['url_to']);
        eq($url, it_http('GET', '/it60-oud-twee/')->headers['location'] ?? null);
    });
});

it_redir('redirects.update_delete_restore', function () {
    $list = ok_call('admin', 'list_redirects', ['search' => 'It60-Oud-Adres'])->data;
    $id = (int) $list['redirects'][0]['id'];
    $pageUrl = (string) $list['redirects'][0]['target_url'];
    $count = it60_count();

    // Change: only the given fields.
    $changed = it60_save(['id' => $id, 'target' => 'https://example.org/elders/', 'status' => 302]);
    eq('update', $changed['action']);
    eq(true, $changed['verified']);
    has(implode(' ', $changed['warnings']), 'another host (example.org)');
    has(implode(' ', $changed['warnings']), 'temporary');
    eq('It60-Oud-Adres', it60_row($id)['url_from'], 'the source was kept');
    eq($count, it60_count());
    $r = it_http('GET', '/it60-oud-adres');
    eq(302, $r->status);
    eq('https://example.org/elders/', $r->headers['location'] ?? null);

    // Switch off, and on again.
    it60_save(['id' => $id, 'status' => 'inactive']);
    eq(404, it_http('GET', '/it60-oud-adres')->status, 'an inactive redirect does not fire');
    eq(false, ok_call('admin', 'list_redirects', ['search' => 'It60-Oud-Adres'])->data['redirects'][0]['active']);
    it60_save(['id' => $id, 'status' => 302]);
    eq(302, it_http('GET', '/it60-oud-adres')->status);

    // Delete.
    $dry = ok_call('admin', 'delete_redirect', ['id' => $id, 'dry_run' => true])->data;
    eq($id, $dry['will_delete']['id']);
    eq($count, it60_count());
    err_call('admin', 'delete_redirect', ['id' => $id], 'expected_state_hash');
    err_call('admin', 'delete_redirect', ['id' => 99999999, 'dry_run' => true], 'No redirect with id');
    $deleted = ok_call('admin', 'delete_redirect', ['id' => $id, 'expected_state_hash' => $dry['state_hash']])->data;
    eq(true, $deleted['verified']);
    eq(null, it60_row($id));
    eq($count - 1, it60_count());
    eq(404, it_http('GET', '/it60-oud-adres')->status);

    // Restore the table from before the delete: the row is back under its own id.
    $plan = ok_call('admin', 'restore_redirects', ['index' => 0, 'dry_run' => true])->data;
    eq(1, $plan['will_bring_back']);
    eq(0, $plan['will_delete']);
    eq(null, it60_row($id), 'dry_run restores nothing');
    err_call('admin', 'restore_redirects', ['index' => 0], 'expected_state_hash');
    err_call('admin', 'restore_redirects', ['index' => 99, 'dry_run' => true], 'No snapshot 99');
    $restored = ok_call('admin', 'restore_redirects', ['index' => 0, 'expected_state_hash' => $plan['state_hash']])->data;
    eq(true, $restored['verified']);
    eq('https://example.org/elders/', it60_row($id)['url_to']);
    eq(302, it_http('GET', '/it60-oud-adres')->status);

    // An older snapshot: the one taken before the first change of this scenario (301 to the page).
    $snapshots = ok_call('admin', 'list_redirects', ['check_targets' => false])->data['snapshots'];
    $index = null;
    foreach ($snapshots as $snapshot) {
        if ($snapshot['source'] === 'save_redirect ' . $id) {
            $index = $snapshot['index']; // the oldest "save_redirect <id>" wins: the list is newest first
        }
    }
    ok($index !== null, 'snapshot of the first change found');
    $back = ok_call('admin', 'restore_redirects', ['index' => $index, 'expected_state_hash' => it60_hash()])->data;
    eq(1, $back['will_change_back']);
    eq(true, $back['verified']);
    $r = it_http('GET', '/it60-oud-adres');
    eq(301, $r->status);
    eq($pageUrl, $r->headers['location'] ?? null);
    ok(count(ok_call('admin', 'list_redirects', ['check_targets' => false])->data['snapshots']) <= 5, 'at most 5 snapshots are kept');
});

it_redir('redirects.refused_sources_targets_loops_chains', function () {
    $count = it60_count();
    $hash = it60_hash();
    $page = (int) url_to_postid(IT60_HOME . '/it60-nieuw-adres/');
    ok($page > 0, 'target page');
    $draft = make_post(['status' => 'draft', 'title' => 'IT60 concept']);
    $ok = 'https://example.org/';
    $sources = [
        '/' => 'front page',
        '/wp-admin' => 'belong to WordPress',
        '/wp-admin/admin-ajax.php' => 'belong to WordPress',
        '/wp-login.php' => 'lock everyone out',
        '/wp-json' => 'belong to WordPress',
        '/wp-json/divi5-mcp/v1/mcp' => 'belong to WordPress',
        '/WP-JSON/wp/v2/posts' => 'belong to WordPress',
        '/wp-content/uploads/logo.png' => 'belong to WordPress',
        '/index.php?rest_route=/divi5-mcp/v1/mcp' => 'belong to WordPress',
        '/pagina?rest_route=/divi5-mcp/v1/mcp' => 'rest_route',
        IT60_HOME . '/it60-volledig' => 'without scheme and host',
        '//evil.test/x' => 'without scheme and host',
        '/it60 met spatie' => 'cannot match',
        '/it60/../wp-admin' => '".."',
        '' => 'must be a path',
    ];
    foreach ($sources as $source => $needle) {
        err_call('admin', 'save_redirect', ['source' => $source, 'target' => $ok, 'expected_state_hash' => $hash], $needle);
    }
    $targets = [
        '/relatief' => 'absolute http',
        'javascript:alert(1)' => 'absolute http',
        'https://user:pw@example.org/' => 'without credentials',
        'https://example.org/a b' => 'cannot be stored',
        (string) $draft => 'is not a published',
        '99999999' => 'does not exist',
    ];
    foreach ($targets as $target => $needle) {
        err_call('admin', 'save_redirect', ['source' => '/it60-doel-test', 'target' => $target, 'expected_state_hash' => $hash], $needle);
    }
    err_call('admin', 'save_redirect', ['source' => '/it60-status', 'target' => $ok, 'status' => 308, 'expected_state_hash' => $hash], '"status" must be 301');
    err_call('admin', 'save_redirect', ['source' => '/it60-status', 'target' => $ok, 'regex' => true, 'expected_state_hash' => $hash], 'Unknown argument "regex"');
    err_call('admin', 'save_redirect', ['source' => '/it60-status', 'target' => $ok, 'dry_run' => 'yes'], '"dry_run" must be true or false');
    err_call('admin', 'save_redirect', ['target' => $ok, 'expected_state_hash' => $hash], '"source" must be a path');
    err_call('admin', 'save_redirect', ['id' => 99999999, 'status' => 302, 'expected_state_hash' => $hash], 'No redirect with id');

    // /it60-oud-adres -> the page exists. A duplicate, a chain, a loop and a self-redirect are refused.
    err_call('admin', 'save_redirect', ['source' => '/IT60-oud-adres/', 'target' => $ok, 'expected_state_hash' => $hash], 'already exists (id ');
    $chain = err_call('admin', 'save_redirect', ['source' => '/it60-keten', 'target' => IT60_HOME . '/it60-oud-adres/', 'expected_state_hash' => $hash], 'the target is itself redirected');
    has($chain->text, 'Use the final target instead: "' . get_permalink($page) . '"');
    $existing = err_call('admin', 'save_redirect', ['source' => '/it60-nieuw-adres', 'target' => $ok, 'expected_state_hash' => $hash], 'Existing redirect');
    has($existing->text, 'would make a chain');
    err_call('admin', 'save_redirect', ['source' => '/it60-nieuw-adres', 'target' => IT60_HOME . '/it60-oud-adres', 'expected_state_hash' => $hash], 'loop');
    err_call('admin', 'save_redirect', ['source' => '/it60-zelf', 'target' => IT60_HOME . '/IT60-zelf/', 'expected_state_hash' => $hash], 'same address');

    eq($count, it60_count(), 'nothing was stored by any refused call');
    eq($hash, it60_hash(), 'the table is unchanged');
    eq(200, it_http('GET', '/wp-login.php')->status, 'the login page still answers');

    // A source that is a live published page is allowed, with a warning.
    $live = it_redir_page('it60-live-pagina');
    $dry = ok_call('admin', 'save_redirect', ['source' => '/it60-live-pagina', 'target' => $page, 'dry_run' => true])->data;
    has(implode(' ', $dry['warnings']), 'a published page or post (id ' . $live . ') lives at this address');
});

it_redir('redirects.import_all_or_nothing', function () {
    $page = (int) url_to_postid(IT60_HOME . '/it60-nieuw-adres/');
    $url = (string) get_permalink($page);
    $count = it60_count();
    $rows = [
        ['source' => '/it60-imp-1', 'target' => $page],
        ['source' => '/it60-imp-2/', 'target' => $url, 'status' => 302],
        ['source' => 'it60-imp-3', 'target' => 'https://example.org/drie'],
    ];
    // One bad row refuses the whole call.
    $bad = $rows;
    $bad[1]['source'] = '/wp-admin/it60';
    $refused = err_call('admin', 'import_redirects', ['redirects' => $bad, 'expected_state_hash' => it60_hash()], 'nothing was imported');
    has($refused->text, 'Row 2:');
    eq($count, it60_count());
    // Rows are checked against each other: a duplicate and a chain inside the batch.
    err_call('admin', 'import_redirects', ['redirects' => [$rows[0], ['source' => '/IT60-IMP-1/', 'target' => $page]], 'dry_run' => true], 'is also in row 1');
    err_call('admin', 'import_redirects', ['redirects' => [['source' => '/it60-k1', 'target' => IT60_HOME . '/it60-k2'], ['source' => '/it60-k2', 'target' => $page]], 'dry_run' => true], 'the target is itself redirected');
    err_call('admin', 'import_redirects', ['redirects' => [['source' => '/it60-x1', 'target' => $page, 'note' => 'x']], 'dry_run' => true], 'unknown field "note"');
    err_call('admin', 'import_redirects', ['redirects' => [['source' => '/it60-x1']], 'dry_run' => true], 'needs both');
    err_call('admin', 'import_redirects', ['redirects' => [], 'dry_run' => true], 'must be a list');
    $many = [];
    for ($i = 0; $i < 101; $i++) {
        $many[] = ['source' => '/it60-veel-' . $i, 'target' => $page];
    }
    err_call('admin', 'import_redirects', ['redirects' => $many, 'dry_run' => true], 'At most 100');
    eq($count, it60_count());

    $dry = ok_call('admin', 'import_redirects', ['redirects' => $rows, 'dry_run' => true])->data;
    eq(['add', 'add', 'add'], array_column($dry['plan'], 'action'));
    eq($count, it60_count());
    err_call('admin', 'import_redirects', ['redirects' => $rows], 'expected_state_hash');
    $done = ok_call('admin', 'import_redirects', ['redirects' => $rows, 'expected_state_hash' => $dry['state_hash']])->data;
    eq(3, $done['imported']);
    eq(true, $done['verified']);
    eq($count + 3, it60_count());
    eq([301, $url], [it_http('GET', '/it60-imp-1')->status, it_http('GET', '/it60-imp-1')->headers['location'] ?? null]);
    eq([302, $url], [it_http('GET', '/it60-imp-2')->status, it_http('GET', '/it60-imp-2')->headers['location'] ?? null]);
    eq('https://example.org/drie', it_http('GET', '/it60-imp-3/')->headers['location'] ?? null);

    // The same rows again.
    err_call('admin', 'import_redirects', ['redirects' => $rows, 'expected_state_hash' => it60_hash()], 'already has a redirect');
    $skip = ok_call('admin', 'import_redirects', ['redirects' => $rows, 'on_existing' => 'skip', 'expected_state_hash' => it60_hash()])->data;
    eq(3, count($skip['skipped']));
    has($skip['note'], 'Nothing to do');
    $rows[0]['status'] = 307;
    $update = ok_call('admin', 'import_redirects', ['redirects' => [$rows[0], ['source' => '/it60-imp-4', 'target' => $page]], 'on_existing' => 'update', 'expected_state_hash' => it60_hash()])->data;
    eq(['update', 'add'], array_column($update['plan'], 'action'));
    eq($count + 4, it60_count());
    eq(307, it_http('GET', '/it60-imp-1')->status);
    eq(301, it_http('GET', '/it60-imp-4')->status);

    // One restore undoes a whole import.
    ok_call('admin', 'restore_redirects', ['index' => 0, 'expected_state_hash' => it60_hash()]);
    eq($count + 3, it60_count());
    eq(301, it_http('GET', '/it60-imp-1')->status);
    eq(404, it_http('GET', '/it60-imp-4')->status);
});

it_redir('redirects.problems_are_reported', function () {
    it60_with_loopback(function () {
        // Rows as someone could have made them in wp-admin, written straight to the plugin's table.
        $page = (int) url_to_postid(IT60_HOME . '/it60-nieuw-adres/');
        $visible = it_redir_page('it60-zichtbaar');
        $ids = [
            'chain' => it60_insert('it60-p-a', IT60_HOME . '/it60-p-b/'),
            'chain_end' => it60_insert('it60-p-b', IT60_HOME . '/it60-nieuw-adres/'),
            'loop_a' => it60_insert('it60-l-a', IT60_HOME . '/it60-l-b'),
            'loop_b' => it60_insert('it60-l-b', IT60_HOME . '/It60-L-A/'),
            'self' => it60_insert('it60-zelf', IT60_HOME . '/it60-zelf/'),
            'dup_old' => it60_insert('it60-dup', 'https://example.org/een'),
            'dup_new' => it60_insert('IT60-dup/', 'https://example.org/twee'),
            'gone' => it60_insert('it60-weg', '99999999'),
            'dead' => it60_insert('it60-dood', IT60_HOME . '/it60-bestaat-niet-qzx/'),
            'hides' => it60_insert('it60-zichtbaar', (string) $page),
            'off' => it60_insert('it60-uit', IT60_HOME . '/it60-p-a', 'inactive'),
        ];
        try {
            $list = ok_call('admin', 'list_redirects', ['search' => 'it60-', 'per_page' => 200])->data;
            $by = [];
            foreach ($list['redirects'] as $item) {
                $by[$item['id']] = $item;
            }
            $codes = function (string $key) use ($by, $ids): array {
                return array_column($by[$ids[$key]]['problems'], 'code');
            };
            eq(['chain'], $codes('chain'));
            eq(get_permalink($page), $by[$ids['chain']]['problems'][0]['final_target']);
            eq([], $codes('chain_end'));
            eq(['loop'], $codes('loop_a'));
            eq(['loop'], $codes('loop_b'));
            eq(['same_as_target'], $codes('self'));
            eq(['duplicate_source'], $codes('dup_old'));
            has($by[$ids['dup_old']]['problems'][0]['detail'], 'Redirect ' . $ids['dup_new'] . ' is used');
            eq(['duplicate_source'], $codes('dup_new'));
            eq(['target_missing'], $codes('gone'));
            eq(['target_404'], $codes('dead'));
            eq(['hides_published_page'], $codes('hides'));
            eq($visible, $by[$ids['hides']]['problems'][0]['post_id']);
            eq([], $codes('off'));
            eq(false, $by[$ids['off']]['active']);
            ok($list['target_requests_made'] >= 1 && $list['target_requests_made'] <= 10, 'capped target requests: ' . $list['target_requests_made']);
            // Of the duplicates the newest row answers, as the tool says.
            eq('https://example.org/twee', it_http('GET', '/it60-dup')->headers['location'] ?? null);
            // Without target requests the dead target is not reported.
            $quiet = ok_call('admin', 'list_redirects', ['search' => 'it60-dood', 'check_targets' => false])->data;
            eq([], $quiet['redirects'][0]['problems']);
            eq(0, $quiet['target_requests_made']);
            // Paging.
            $paged = ok_call('admin', 'list_redirects', ['search' => 'it60-', 'per_page' => 3, 'page' => 2, 'check_targets' => false])->data;
            eq(3, count($paged['redirects']));
            eq($list['total'], $paged['total']);
            // An existing mess does not block an unrelated new redirect.
            $dry = ok_call('admin', 'save_redirect', ['source' => '/it60-los', 'target' => $page, 'dry_run' => true])->data;
            eq('add', $dry['action']);
        } finally {
            foreach ($ids as $id) {
                it_wpdb()->delete(it60_table(), ['id' => $id]);
            }
        }
    });
});

it_redir('redirects.404_log_without_visitor_data_and_suggestions', function () {
    delete_option('eps_redirects_404_log');
    wp_cache_flush();
    $r = it_http('GET', '/it60-bestaat-niet-qzx/?email=jan%40example.test&token=geheim123', null, ['User-Agent: IT60-Secret-Agent/1.0', 'Referer: https://referrer.example.test/pagina']);
    eq(404, $r->status);
    it_http('GET', '/it60-bestaat-niet-qzx/');
    $log = ok_call('admin', 'get_redirect_404_log');
    eq(true, $log->data['active']);
    $paths = array_column($log->data['paths'], null, 'path');
    ok(isset($paths['/it60-bestaat-niet-qzx/']), 'the plugin logged the 404: ' . it_show(array_keys($paths)));
    eq(2, $paths['/it60-bestaat-niet-qzx/']['count']);
    eq(true, $paths['/it60-bestaat-niet-qzx/']['query_string_removed']);
    ok(preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d$/', (string) $paths['/it60-bestaat-niet-qzx/']['last_seen']) === 1, 'last_seen');
    foreach (['jan', 'example.test', 'geheim123', 'IT60-Secret-Agent', 'utm', 'token'] as $private) {
        lacks($log->text, $private, 'no visitor data in the 404 log answer');
    }
    wp_cache_flush();
    $stored = get_option('eps_redirects_404_log');
    has((string) json_encode($stored), 'IT60-Secret-Agent', 'the plugin itself does store the user agent');

    // Suggestions: a page that moved under a parent, and a typo. Log entries in the plugin's own format.
    $parent = it_redir_page('it60-diensten');
    $moved = it_redir_page('it60-zolder-verbouwing', $parent);
    $entry = function (string $url): array {
        return ['timestamp' => time(), 'url' => $url, 'user_agent' => 'x'];
    };
    update_option('eps_redirects_404_log', [
        $entry('/it60-zolder-verbouwing/'),
        $entry('/it60-zolder-verbouwing/?utm=1'),
        $entry('/it60-diensten/it60-zolder-verbouwin'),
        $entry('/it60-heel-iets-anders-qzx'),
        $entry('/wp-login.php'),
        $entry('/it60-oud-adres/'),
    ]);
    $suggest = ok_call('admin', 'suggest_redirects')->data;
    $by = array_column($suggest['suggestions'], null, 'source');
    eq(['/it60-diensten/it60-zolder-verbouwin', '/it60-zolder-verbouwing'], (function (array $keys) {
        sort($keys);
        return $keys;
    })(array_keys($by)));
    eq($moved, $by['/it60-zolder-verbouwing']['target_post_id']);
    eq('high', $by['/it60-zolder-verbouwing']['confidence']);
    eq(2, $by['/it60-zolder-verbouwing']['requests_in_log']);
    eq('medium', $by['/it60-diensten/it60-zolder-verbouwin']['confidence']);
    eq(get_permalink($moved), $by['/it60-zolder-verbouwing']['target_url']);
    // The suggestion can be saved as given, and then fires.
    $saved = it60_save($by['/it60-zolder-verbouwing']['save_with']);
    eq(true, $saved['verified']);
    $r = it_http('GET', '/it60-zolder-verbouwing/');
    eq(301, $r->status);
    eq(get_permalink($moved), $r->headers['location'] ?? null);
    ok(!isset(array_column(ok_call('admin', 'suggest_redirects')->data['suggestions'], null, 'source')['/it60-zolder-verbouwing']), 'a path with a redirect is not suggested again');
    delete_option('eps_redirects_404_log');
});

it_redir('redirects.mcp_still_answers_and_log_is_clean', function () {
    eq(true, ok_call('admin', 'list_redirects', ['check_targets' => false])->data['active']);
    has(ok_call('admin', 'get_authoring_guide')->text, "
- redirects: ", 'the core guide lists the topic while the plugin is active');
    $log = WP_CONTENT_DIR . '/debug.log';
    $lines = is_file($log) ? array_values(array_filter(explode("\n", (string) file_get_contents($log)))) : [];
    $ours = array_values(array_filter($lines, function ($line) {
        return stripos($line, 'divi5-mcp') !== false || stripos($line, 'Divi5Mcp') !== false;
    }));
    eq([], $ours, 'debug.log lines that mention divi5-mcp');
    if ($lines) {
        echo '         (info) ' . count($lines) . " debug.log line(s) from other code, for example:\n           " . substr($lines[0], 0, 220) . "\n";
    }
});
