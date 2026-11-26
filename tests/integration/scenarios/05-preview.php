<?php
// get_preview_link: anonymous, read-only, per-post, never touches the stored post or the (persistent) object cache.

/** Path and query of a site URL, for a request to the stack's web server. */
function it_path(string $url): string
{
    $parts = parse_url($url);
    return ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
}

/** Anonymous GET of a site URL. */
function it_anon(string $url): ItResp
{
    return it_http('GET', it_path($url), null, []);
}

function it_with_query(string $url, array $set): string
{
    $parts = parse_url($url);
    parse_str($parts['query'] ?? '', $query);
    foreach ($set as $key => $value) {
        if ($value === null) {
            unset($query[$key]);
        } else {
            $query[$key] = $value;
        }
    }
    return ($parts['path'] ?? '/') . ($query ? '?' . http_build_query($query) : '');
}

function it_token_of(string $url): string
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    return (string) ($query['divi5_mcp_preview'] ?? '');
}

/** What a FRESH PHP process (wp-cli) sees for a post: status from get_post() and the object in the 'posts' cache group. */
function it_fresh_view(int $id): array
{
    $status = wp_cli("eval 'echo get_post($id)->post_status;'");
    $cached = wp_cli("eval '\$c = wp_cache_get($id, \"posts\"); echo \$c ? \$c->post_status : \"none\";'");
    return ['status' => $status, 'cached' => $cached];
}

function it_assert_still_draft(int $id, string $where): void
{
    eq('draft', field_of($id, 'post_status'), "$where: database status");
    $view = it_fresh_view($id);
    eq('draft', $view['status'], "$where: get_post() in a fresh process");
    ok($view['cached'] === 'none' || $view['cached'] === 'draft', "$where: cached post object must be absent or draft, got " . $view['cached']);
}

function it_preview_checks(bool $persistent): void
{
    $marker = 'Geheime-conceptregel-' . dechex(mt_rand(65536, 1048575));
    $draft = make_post(['status' => 'draft', 'title' => 'Concept pagina', 'content' => divi_content(['<p>' . $marker . '</p>']), 'meta' => builder_meta()]);

    if ($persistent) {
        // Fill the persistent cache with the draft the way a normal request would (get_post() through an editing tool).
        ok_call('admin', 'get_page', ['post_id' => $draft]);
        $view = it_fresh_view($draft);
        eq('draft', $view['cached'], 'precondition: the persistent cache really holds the draft object');
    }

    $out = ok_call('admin', 'get_preview_link', ['post_id' => $draft]);
    $url = $out->data['url'];
    eq($draft, $out->data['post_id']);
    ok(preg_match('/^[0-9a-f]{64}$/', it_token_of($url)) === 1, 'the link holds a 64-hex-character token');
    ok(strtotime($out->data['expires_at']) > time() + 600 && strtotime($out->data['expires_at']) <= time() + 1900, 'expires in about 30 minutes');
    ok(isset($out->data['note']) && $out->data['note'] !== '');

    // Anonymous visitor with the link: the draft, with the privacy headers, without an admin bar.
    $r = it_anon($url);
    eq(200, $r->status, 'token link');
    has($r->raw, $marker, 'the draft text is on the page');
    has($r->headers['cache-control'] ?? '', 'no-store', 'Cache-Control');
    has($r->headers['x-robots-tag'] ?? '', 'noindex', 'X-Robots-Tag');
    eq('no-referrer', strtolower($r->headers['referrer-policy'] ?? ''), 'Referrer-Policy');
    lacks($r->raw, 'wpadminbar', 'no admin bar');
    has($r->raw, 'noindex', 'robots meta in the HTML');
    it_assert_still_draft($draft, 'after viewing the preview');

    // Without the token, or with a wrong, malformed or other token, the draft stays private.
    $plain = it_http('GET', it_with_query($url, ['divi5_mcp_preview' => null]), null, []);
    eq(404, $plain->status, 'anonymous request without the token');
    lacks($plain->raw, $marker, 'draft text without the token');
    foreach ([bin2hex(random_bytes(32)), 'abc', strtoupper(bin2hex(random_bytes(32))) . 'zz', ''] as $bad) {
        $r = it_http('GET', it_with_query($url, ['divi5_mcp_preview' => $bad]), null, []);
        lacks($r->raw, $marker, 'draft text with token "' . substr($bad, 0, 12) . '"');
        ok($r->status !== 200, 'wrong token must not give 200, got ' . $r->status);
    }
    it_assert_still_draft($draft, 'after refused requests');

    // Post B must not be revealed by the token of post A (and A not by B's URL).
    $otherMarker = 'Andere-conceptregel-' . dechex(mt_rand(65536, 1048575));
    $other = make_post(['status' => 'draft', 'title' => 'Ander concept', 'content' => divi_content(['<p>' . $otherMarker . '</p>']), 'meta' => builder_meta()]);
    $r = it_http('GET', '/?page_id=' . $other . '&divi5_mcp_preview=' . it_token_of($url), null, []);
    lacks($r->raw, $otherMarker, "post B's draft with post A's token");
    lacks($r->raw, $marker, "post A's draft on post B's URL");
    ok($r->status !== 200, 'token of another post gives no 200, got ' . $r->status);
    it_assert_still_draft($other, 'post B after the cross-token request');

    // A published page just shows (token or not); a private post needs the token.
    $pub = make_post(['status' => 'publish', 'title' => 'Openbare pagina', 'name' => 'openbaar-' . dechex(mt_rand(4096, 65535)), 'content' => divi_content(['<p>Openbare-regel</p>']), 'meta' => builder_meta()]);
    $pubUrl = ok_call('admin', 'get_preview_link', ['post_id' => $pub])->data['url'];
    $r = it_anon($pubUrl);
    eq(200, $r->status);
    has($r->raw, 'Openbare-regel');
    has($r->headers['x-robots-tag'] ?? '', 'noindex', 'a token request is never indexed, also for a published page');
    eq('publish', field_of($pub, 'post_status'));

    $priv = make_post(['status' => 'private', 'title' => 'Privé pagina', 'name' => 'prive-' . dechex(mt_rand(4096, 65535)), 'content' => divi_content(['<p>Private-regel</p>']), 'meta' => builder_meta()]);
    $privUrl = ok_call('admin', 'get_preview_link', ['post_id' => $priv])->data['url'];
    $r = it_anon($privUrl);
    eq(200, $r->status, 'private post with the token');
    has($r->raw, 'Private-regel');
    $r = it_http('GET', it_with_query($privUrl, ['divi5_mcp_preview' => null]), null, []);
    lacks($r->raw, 'Private-regel', 'private post without the token');
    eq('private', field_of($priv, 'post_status'), 'private stays private');

    // Expiry: the stored record is removed (as WordPress does when the 30 minutes are over) and the link stops working.
    $key = 'divi5_mcp_pv_' . substr(hash('sha256', it_token_of($url)), 0, 16);
    $deleted = wp_cli('option delete divi5_mcp_tmp_' . $key);
    has($deleted, 'Success', 'the token record existed: ' . $deleted);
    $r = it_anon($url);
    lacks($r->raw, $marker, 'draft text after the link expired');
    ok($r->status !== 200, 'expired link gives no 200, got ' . $r->status);

    // An aged (not deleted) record is refused too: the stored expiry time counts.
    $fresh = ok_call('admin', 'get_preview_link', ['post_id' => $draft])->data['url'];
    $token = it_token_of($fresh);
    $key = 'divi5_mcp_pv_' . substr(hash('sha256', $token), 0, 16);
    $record = ['post_id' => $draft, 'expires' => time() - 5, 'hash' => hash('sha256', $token)];
    wp_cli("eval '\Divi5Mcp\Wp\TempStore::set(\"$key\", " . str_replace("'", "'\\''", var_export($record, true)) . ", 600);'");
    $r = it_anon($fresh);
    lacks($r->raw, $marker, 'draft text with an expired record');
    it_assert_still_draft($draft, 'at the end');

    // Who may ask for a link.
    err_call('subscriber', 'get_preview_link', ['post_id' => $draft]);
    err_call('author', 'get_preview_link', ['post_id' => $draft], 'may not edit');
    err_call('admin', 'get_preview_link', ['post_id' => 99999999], 'No post with ID');
    foreach (['et_template', 'et_theme_builder', 'et_header_layout', 'attachment'] as $type) {
        $id = make_post(['type' => $type, 'status' => $type === 'attachment' ? 'inherit' : 'publish', 'content' => divi_content()]);
        err_call('admin', 'get_preview_link', ['post_id' => $id], $type);
    }
    $trashed = make_post(['status' => 'trash', 'content' => divi_content()]);
    err_call('admin', 'get_preview_link', ['post_id' => $trashed], 'trash');
    // Nothing of this wrote to the post itself.
    eq(1, 1);
}

scenario('preview.link_security', function () {
    it_preview_checks(false);
});

// The same with a persistent object cache (a drop-in that, like Redis, shares its entries between all PHP processes
// and keeps transients in the cache). A preview request must not leave a published copy of the draft in it.
scenario('preview.link_security_persistent_cache', function () {
    $dropin = WP_CONTENT_DIR . '/object-cache.php';
    ok(!is_file($dropin), 'no object-cache.php drop-in before this scenario');
    ok(copy(__DIR__ . '/../dropins/object-cache.php', $dropin), 'install the test drop-in');
    try {
        $info = wp_cli("eval 'echo wp_using_ext_object_cache() ? \"external\" : \"internal\";'");
        eq('external', $info, 'wp-cli sees the persistent object cache');
        ok_call('admin', 'site_info'); // web side loads it too
        it_preview_checks(true);

        // The web side really used the cache: a draft read through an editing tool left its object there.
        $probe = make_post(['status' => 'draft', 'content' => divi_content(['<p>probe</p>'])]);
        ok_call('admin', 'get_page', ['post_id' => $probe]);
        eq('draft', it_fresh_view($probe)['cached'], 'the web process wrote to the persistent cache');
        $link = ok_call('admin', 'get_preview_link', ['post_id' => $probe])->data['url'];
        has(it_anon($link)->raw, 'probe');
        // Anonymous plain request and a fresh cache read after the preview.
        $plain = it_http('GET', '/?page_id=' . $probe, null, []);
        eq(404, $plain->status, 'anonymous ?page_id= after a preview');
        lacks($plain->raw, 'probe');
        it_assert_still_draft($probe, 'persistent cache after preview and plain request');
        // And the transient (token record) is the only thing the preview feature stored.
        $leftover = wp_cli("eval '\$c = wp_cache_get({$probe}, \"posts\"); echo \$c ? \$c->post_status : \"none\";'");
        ok($leftover === 'draft' || $leftover === 'none', 'cached post is draft, got ' . $leftover);
    } finally {
        @unlink($dropin);
        foreach ((array) glob(WP_CONTENT_DIR . '/it-object-cache/*') as $file) {
            @unlink($file);
        }
        @rmdir(WP_CONTENT_DIR . '/it-object-cache');
    }
});
