<?php
// Tracking tools (TrackingTools): Site Kit by Google and GTM4WP.
// - main phase: neither plugin is installed; every tool answers cleanly and the audit still reads the front page.
// - phase "gtm4wp" (phases/gtm4wp.sh): the real GTM4WP from wordpress.org.
// - phase "sitekit" (phases/sitekit.sh): the real Site Kit by Google plus GTM4WP. Site Kit cannot be connected to
//   Google in the stack, so the connected state is seeded through Site Kit's own storage classes (the same options
//   and user options a finished setup writes), and Google's answers for the reports are canned by it-tracking.php.

const IT60_GTM = 'GTM-ITEST01';
const IT60_GA4 = 'G-ITEST12345';
/** Values seeded into the plugins' own options; none of them may ever appear in an answer. */
const IT60_SECRETS = [
    'IT-SITE-SECRET-9f3a', 'it-site-id-77', 'IT-ACCESS-TOKEN-ya29', 'IT-REFRESH-TOKEN-1x0g', 'owner.secret@example.org', 'Owner Secret',
    'IT-VERIFY-TOKEN-xyz', 'ITSECRETAUTH_abc123', 'env-42',
];

function it60_snippet(string $id): string
{
    return "<script>(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':\nnew Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],\nj=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;j.src=\n'https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);\n})(window,document,'script','dataLayer','" . $id . "');</script>";
}

function it60_no_secrets(string $text, string $context): void
{
    foreach (IT60_SECRETS as $secret) {
        lacks($text, $secret, $context . ' leaks a seeded secret');
    }
}

/** @return string[] finding ids */
function it60_ids(array $audit): array
{
    return array_column($audit['findings'], 'id');
}

function it60_finding(array $audit, string $id): array
{
    foreach ($audit['findings'] as $finding) {
        if ($finding['id'] === $id) {
            return $finding;
        }
    }
    it_fail('audit_tracking has no finding "' . $id . '"; it has: ' . it_show(it60_ids($audit)));
    return [];
}

/** The runner's own option cache is older than what the web requests stored: flush it before writing. */
function it60_code_reset(): void
{
    wp_cache_flush();
    it_site_code_reset();
}

function it60_gtm_reset(): void
{
    wp_cache_flush();
    delete_option('gtm4wp-options');
    delete_option('divi5_mcp_gtm4wp_snapshots');
}

function it60_gtm_stored(): array
{
    wp_cache_delete('gtm4wp-options', 'options');
    wp_cache_delete('alloptions', 'options');
    $stored = get_option('gtm4wp-options', []);
    return is_array($stored) ? $stored : [];
}

function it60_fresh_option(string $name)
{
    wp_cache_delete($name, 'options');
    wp_cache_delete('alloptions', 'options');
    wp_cache_delete('notoptions', 'options');
    $db = it_wpdb();
    $raw = $db->get_var($db->prepare("SELECT option_value FROM {$db->options} WHERE option_name = %s", $name));
    return $raw === null ? null : maybe_unserialize($raw);
}

// ---------------------------------------------------------------------------------------------------- main phase

scenario('tracking_absent.tools_explain', function () {
    it60_code_reset();
    try {
        $names = tool_names('admin');
        foreach (['get_tracking_status', 'audit_tracking', 'get_site_kit_settings', 'set_site_kit_settings', 'restore_site_kit_settings', 'get_gtm_settings', 'set_gtm_settings', 'restore_gtm_settings', 'get_search_console_report', 'get_analytics_report'] as $tool) {
            in_list($tool, $names);
        }
        not_in_list('get_tracking_status', tool_names('editor'), 'needs manage_options');
        not_in_list('audit_tracking', tool_names('editor'));

        $status = ok_call('admin', 'get_tracking_status')->data;
        eq(['active' => false], $status['site_kit']);
        eq(['active' => false], $status['gtm4wp']);
        has($status['note'], 'Neither Site Kit');
        eq([], $status['consent_plugins']);

        $sk = ok_call('admin', 'get_site_kit_settings')->data;
        eq(false, $sk['active']);
        has($sk['note'], 'install_plugin {"slug": "google-site-kit"}');
        $gtm = ok_call('admin', 'get_gtm_settings')->data;
        eq(false, $gtm['active']);
        has($gtm['note'], 'duracelltomi-google-tag-manager');
        err_call('admin', 'set_site_kit_settings', ['changes' => ['consent_mode_enabled' => true], 'dry_run' => true], 'is not active on this site');
        err_call('admin', 'restore_site_kit_settings', ['index' => 0], 'is not active');
        err_call('admin', 'set_gtm_settings', ['containers' => [['id' => IT60_GTM]], 'dry_run' => true], 'is not active on this site');
        err_call('admin', 'restore_gtm_settings', ['index' => 0], 'is not active');
        err_call('admin', 'get_search_console_report', [], 'is not active');
        err_call('admin', 'get_analytics_report', ['days' => 7], 'is not active');
        err_call('admin', 'get_analytics_report', ['days' => 400], '1 to 90');

        // No plugin and no snippet: the audit reads the front page and says there is no tag.
        $audit = ok_call('admin', 'audit_tracking')->data;
        eq(200, $audit['front_page']['status']);
        eq([], $audit['front_page']['tags']['gtm_containers']);
        eq(['no_tag'], it60_ids($audit));
        eq('problem', $audit['findings'][0]['severity']);

        // Hand-placed: the same container in two site code snippets, no noscript part.
        $a = ok_call('admin', 'set_site_code', ['label' => 'IT60 GTM', 'content' => it60_snippet(IT60_GTM)])->data['snippet']['id'];
        $b = ok_call('admin', 'set_site_code', ['label' => 'IT60 GTM again', 'content' => it60_snippet(IT60_GTM)])->data['snippet']['id'];
        $status = ok_call('admin', 'get_tracking_status')->data;
        eq([$a, $b], $status['site_code_tags'][IT60_GTM]);
        $audit = ok_call('admin', 'audit_tracking')->data;
        eq(2, count($audit['front_page']['tags']['gtm_containers']));
        $dup = it60_finding($audit, 'duplicate_gtm_container');
        has($dup['what'], IT60_GTM . ' is loaded 2 times');
        has($dup['where'], 'site code snippet "' . $a . '"');
        has($dup['where'], 'site code snippet "' . $b . '"');
        has($dup['fix'], 'remove_site_code {"id": "' . $a . '"}');
        eq('set_site_code', it60_finding($audit, 'noscript_missing')['tool']);

        // Fixed: one snippet, plus the noscript part right after <body>.
        ok_call('admin', 'remove_site_code', ['id' => $b]);
        ok_call('admin', 'set_site_code', ['label' => 'IT60 GTM noscript', 'location' => 'body_open', 'content' => '<noscript><iframe src="https://www.googletagmanager.com/ns.html?id=' . IT60_GTM . '" height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>']);
        $audit = ok_call('admin', 'audit_tracking')->data;
        eq([], it60_ids($audit), 'one container with its noscript part: nothing to report');
        eq('body_start', $audit['front_page']['tags']['gtm_noscript_iframes'][0]['position']);
        eq('No problem found on the front page.', $audit['verdict']);
    } finally {
        it60_code_reset();
    }
});

// ---------------------------------------------------------------------------------------------- phase "gtm4wp"

function it60g(string $name, callable $body): void
{
    scenario($name, $body, ['phase' => 'gtm4wp']);
}

it60g('tracking.gtm4wp.status_and_read', function () {
    @unlink(WP_CONTENT_DIR . '/debug.log'); // lines from installing and activating the plugin are not ours
    it60_gtm_reset();
    $status = ok_call('admin', 'get_tracking_status')->data;
    eq(['active' => false], $status['site_kit']);
    $g = $status['gtm4wp'];
    eq(true, $g['active']);
    ok(version_compare($g['version'], '2.0.0', '>='), 'GTM4WP 2.x: ' . $g['version']);
    eq([], $g['containers']);
    eq('footer', $g['placement']);
    eq('dataLayer', $g['data_layer_name']);
    eq(false, $g['consent_mode']['enabled']);
    eq(false, $g['google_data_manager']['destinations_configured']);
    ok(isset($g['modules']['page-variables']['on']), 'the page variables module is listed');

    not_in_list('get_gtm_settings', tool_names('editor'), 'needs manage_options');
    $s = ok_call('admin', 'get_gtm_settings')->data;
    eq(true, $s['settable']);
    eq([], $s['containers']);
    eq('footer', $s['settings']['container']['gtm-code-placement']['value']);
    eq(['footer', 'body_open_manual', 'body_open_auto', 'off'], $s['settings']['container']['gtm-code-placement']['choices']);
    eq('checkbox', $s['settings']['consent']['integrate-consent-mode']['type']);
    in_list('administrator', $s['settings']['container']['gtm-no-gtm-for-logged-in']['choices']);
    ok(!isset($s['settings']['container']['gtm-containers']), 'the container table is shown as "containers", without environment parameters');
    ok(isset($s['settings']['page-variables']['include-useremail']['personal_data']), 'personal data switches are marked');
    eq(['gdm-destinations', 'gdm-send-refunds', 'gdm-consent-policy'], array_keys($s['owner_only']));
    eq(false, $s['owner_only']['gdm-destinations']['configured']);
    eq(16, strlen($s['state_hash']));
    eq([], $s['snapshots']);
    $all = json_encode($s);
    lacks(json_encode($s['settings']), 'gtm_auth', 'no setting is called after the environment parameters');
    lacks($all, 'gtm-env-gtm-auth');
});

it60g('tracking.gtm4wp.set_container_front_page_restore', function () {
    it60_gtm_reset();
    $hash = ok_call('admin', 'get_gtm_settings')->data['state_hash'];
    lacks(it_http('GET', '/')->raw, 'googletagmanager.com/gtm.js', 'no container before');

    // Refused before anything is written.
    foreach ([
        [['containers' => [['id' => IT60_GA4]], 'dry_run' => true], 'not a Tag Manager container ID'],
        [['containers' => [['id' => IT60_GTM, 'gtm_auth' => 'abc']], 'dry_run' => true], 'environment parameters'],
        [['changes' => ['gdm-destinations' => []], 'dry_run' => true], 'owner-only'],
        [['changes' => ['gtm-env-gtm-auth' => 'abc'], 'dry_run' => true], 'environment parameters'],
        [['changes' => ['gtm-containers' => []], 'dry_run' => true], '"containers" argument'],
        [['changes' => ['no-such-setting' => true], 'dry_run' => true], 'has no setting'],
        [['changes' => ['gtm-code-placement' => 'header'], 'dry_run' => true], 'must be one of'],
        [['changes' => ['include-posttype' => 'yes'], 'dry_run' => true], 'true or false'],
        [['dry_run' => true], 'Nothing to change'],
        [['changes' => ['include-posttype' => true], 'secret' => 'x'], 'Unknown argument'],
    ] as $case) {
        err_call('admin', 'set_gtm_settings', $case[0], $case[1]);
    }
    eq(null, it60_fresh_option('gtm4wp-options'), 'refusals wrote nothing');

    $args = ['containers' => [['id' => IT60_GTM]], 'changes' => ['gtm-code-placement' => 'body_open_auto', 'integrate-consent-mode' => true, 'gtm-no-gtm-for-logged-in' => ['administrator']]];
    $dry = ok_call('admin', 'set_gtm_settings', $args + ['dry_run' => true])->data;
    eq(true, $dry['dry_run']);
    eq(['gtm-code-placement', 'integrate-consent-mode', 'gtm-no-gtm-for-logged-in', 'gtm-containers'], array_keys($dry['will_change']));
    eq('body_open_auto', $dry['will_change']['gtm-code-placement']['to']);
    has(implode(' ', $dry['warnings']), IT60_GTM . ' starts receiving');
    eq(null, it60_fresh_option('gtm4wp-options'), 'a dry run stores nothing');
    err_call('admin', 'set_gtm_settings', $args, 'expected_state_hash');
    err_call('admin', 'set_gtm_settings', $args + ['expected_state_hash' => 'ffffffffffffffff'], 'changed since you read them');

    $done = ok_call('admin', 'set_gtm_settings', $args + ['expected_state_hash' => $hash])->data;
    eq(['gtm-code-placement' => true, 'integrate-consent-mode' => true, 'gtm-no-gtm-for-logged-in' => true, 'gtm-containers' => true], $done['verified']);
    eq('body_open_auto', ok_call('admin', 'get_gtm_settings')->data['settings']['container']['gtm-code-placement']['value'], 'placement reads back');
    $stored = it60_gtm_stored();
    eq(IT60_GTM, $stored['gtm-containers'][0]['id'], 'stored as GTM4WP stores it');
    eq(IT60_GTM, $stored['gtm-code'], 'GTM4WP derived its legacy key');
    eq('administrator', $stored['gtm-no-gtm-for-logged-in']);
    eq(2, (int) $stored['gtm-code-placement']);

    // The real plugin prints the container for a logged-out visitor.
    $html = it_http('GET', '/')->raw;
    has($html, "'" . IT60_GTM . "'", 'the loader is on the front page');
    has($html, 'ns.html?id=' . IT60_GTM, 'the noscript iframe is on the front page');
    ok(strpos($html, 'ns.html?id=' . IT60_GTM) > stripos($html, '<body'), 'the iframe comes after <body>');

    $audit = ok_call('admin', 'audit_tracking')->data;
    eq(1, count($audit['front_page']['tags']['gtm_containers']));
    eq(IT60_GTM, $audit['front_page']['tags']['gtm_containers'][0]['id']);
    eq('gtm4wp', $audit['front_page']['tags']['gtm_containers'][0]['source']);
    eq('body_start', $audit['front_page']['tags']['gtm_noscript_iframes'][0]['position']);
    eq(true, $audit['front_page']['tags']['consent_default_set'], 'GTM4WP consent mode prints a consent default');
    eq([], it60_ids($audit), 'one container, noscript after <body>, admins excluded');
    eq(true, $audit['settings']['gtm4wp']['output']);

    // Footer placement: the iframe moves to the end and the audit says so; no excluded role: a note.
    $hash = ok_call('admin', 'get_gtm_settings')->data['state_hash'];
    ok_call('admin', 'set_gtm_settings', ['changes' => ['gtm-code-placement' => 'footer', 'gtm-no-gtm-for-logged-in' => []], 'expected_state_hash' => $hash]);
    $audit = ok_call('admin', 'audit_tracking')->data;
    eq('later', $audit['front_page']['tags']['gtm_noscript_iframes'][0]['position']);
    $late = it60_finding($audit, 'noscript_not_after_body');
    eq('set_gtm_settings', $late['tool']);
    has($late['where'], 'GTM4WP');
    it60_finding($audit, 'logged_in_tracked_gtm4wp');

    // A value GTM4WP itself refuses is reported as failed, and nothing else is lost.
    $hash = ok_call('admin', 'get_gtm_settings')->data['state_hash'];
    $bad = ok_call('admin', 'set_gtm_settings', ['changes' => ['gtm-datalayer-variable-name' => 'my-layer', 'gtm-load-gtm-early' => true], 'expected_state_hash' => $hash])->data;
    eq(false, $bad['verified']['gtm-datalayer-variable-name']);
    has($bad['failed']['gtm-datalayer-variable-name'], 'GTM4WP refused');
    eq(true, $bad['verified']['gtm-load-gtm-early']);
    eq('', (string) (it60_gtm_stored()['gtm-datalayer-variable-name'] ?? ''), 'the refused name was not stored');

    // Placement off: no container, and the audit explains why.
    $hash = ok_call('admin', 'get_gtm_settings')->data['state_hash'];
    $off = ok_call('admin', 'set_gtm_settings', ['changes' => ['gtm-code-placement' => 'off'], 'expected_state_hash' => $hash])->data;
    has(implode(' ', $off['warnings']), 'stops loading the container');
    lacks(it_http('GET', '/')->raw, "'" . IT60_GTM . "'", 'placement off prints no loader');
    $audit = ok_call('admin', 'audit_tracking')->data;
    has(it60_finding($audit, 'no_tag')['what'], 'container output is off');

    // Restore the very first snapshot: everything as before the first change.
    $list = ok_call('admin', 'get_gtm_settings')->data;
    eq(4, count($list['snapshots']));
    eq('set_gtm_settings', $list['snapshots'][0]['source']);
    err_call('admin', 'restore_gtm_settings', ['index' => 9, 'expected_state_hash' => $list['state_hash']], 'No snapshot 9');
    $dry = ok_call('admin', 'restore_gtm_settings', ['index' => 3, 'dry_run' => true])->data;
    eq([], $dry['will_change']['gtm-containers']['to']);
    $back = ok_call('admin', 'restore_gtm_settings', ['index' => 3, 'expected_state_hash' => $list['state_hash']])->data;
    foreach ($back['verified'] as $key => $fine) {
        eq(true, $fine, 'restored ' . $key);
    }
    $after = ok_call('admin', 'get_gtm_settings')->data;
    eq([], $after['containers']);
    eq('footer', $after['settings']['container']['gtm-code-placement']['value']);
    eq(false, $after['settings']['consent']['integrate-consent-mode']['value']);
    eq(false, $after['settings']['container']['gtm-load-gtm-early']['value']);
    lacks(it_http('GET', '/')->raw, 'ns.html?id=' . IT60_GTM, 'the container is gone again');
});

it60g('tracking.gtm4wp.environment_parameters_stay_hidden', function () {
    it60_gtm_reset();
    // What the settings screen stores when the owner entered a GTM environment.
    update_option('gtm4wp-options', [
        'gtm-containers' => [['id' => IT60_GTM, 'gtm_auth' => 'ITSECRETAUTH_abc123', 'gtm_preview' => 'env-42', 'domain' => '', 'path' => '', 'no_id' => '']],
        'gtm-code' => IT60_GTM,
        'gtm-env-gtm-auth' => 'ITSECRETAUTH_abc123',
        'gtm-env-gtm-preview' => 'env-42',
    ]);
    $status = ok_call('admin', 'get_tracking_status');
    eq([['id' => IT60_GTM, 'environment_configured' => true, 'custom_domain' => '', 'custom_path' => '', 'omit_id' => false]], $status->data['gtm4wp']['containers']);
    it60_no_secrets($status->text, 'get_tracking_status');
    $read = ok_call('admin', 'get_gtm_settings');
    it60_no_secrets($read->text, 'get_gtm_settings');
    it60_no_secrets(ok_call('admin', 'audit_tracking')->text, 'audit_tracking');

    // Adding a second container keeps the environment of the first one, still without showing it.
    $new = [['id' => IT60_GTM], ['id' => 'GTM-ITEST02', 'domain' => 'sst.example.org', 'path' => 'load/gtm.js']];
    $dry = ok_call('admin', 'set_gtm_settings', ['containers' => $new, 'dry_run' => true]);
    it60_no_secrets($dry->text, 'set_gtm_settings dry run');
    $done = ok_call('admin', 'set_gtm_settings', ['containers' => $new, 'expected_state_hash' => $read->data['state_hash']]);
    it60_no_secrets($done->text, 'set_gtm_settings');
    eq(true, $done->data['verified']['gtm-containers']);
    $stored = it60_gtm_stored();
    eq('ITSECRETAUTH_abc123', $stored['gtm-containers'][0]['gtm_auth'], 'the environment of the kept container is untouched');
    eq('env-42', $stored['gtm-containers'][0]['gtm_preview']);
    eq('', $stored['gtm-containers'][1]['gtm_auth']);
    eq('sst.example.org', $stored['gtm-containers'][1]['domain']);
    it60_no_secrets((string) json_encode(it60_fresh_option('divi5_mcp_gtm4wp_snapshots')), 'the snapshot option');
    has(it_http('GET', '/')->raw, 'sst.example.org/load/gtm.js', 'the custom loader of the second container is printed');

    $back = ok_call('admin', 'restore_gtm_settings', ['index' => 0, 'expected_state_hash' => $done->data['state_hash']]);
    it60_no_secrets($back->text, 'restore_gtm_settings');
    $stored = it60_gtm_stored();
    eq(1, count($stored['gtm-containers']));
    eq('ITSECRETAUTH_abc123', $stored['gtm-containers'][0]['gtm_auth'], 'restore keeps the environment of a container that stays');
    it60_gtm_reset();
});

it60g('tracking.gtm4wp.debuglog', function () {
    $log = WP_CONTENT_DIR . '/debug.log';
    clearstatcache();
    $lines = is_file($log) ? array_values(array_filter(explode("\n", (string) file_get_contents($log)))) : [];
    $ours = array_values(array_filter($lines, function ($line) {
        return stripos($line, 'divi5-mcp') !== false || stripos($line, 'Divi5Mcp') !== false;
    }));
    eq([], $ours, 'debug.log lines that mention divi5-mcp');
    foreach (array_slice($lines, 0, 5) as $line) {
        echo '         (info) other code logged: ' . substr($line, 0, 200) . "\n";
    }
});

// --------------------------------------------------------------------------------------------- phase "sitekit"

function it60s(string $name, callable $body): void
{
    scenario($name, $body, ['phase' => 'sitekit']);
}

function it60_sitekit_reset(): void
{
    $db = it_wpdb();
    $db->query("DELETE FROM {$db->options} WHERE option_name LIKE 'googlesitekit\\_%' OR option_name = 'divi5_mcp_sitekit_snapshots'");
    $db->query("DELETE FROM {$db->usermeta} WHERE meta_key LIKE '%googlesitekit\\_%'");
    wp_cache_flush();
    foreach (['it_tracking_env', 'it_tracking_consent', 'it_tracking_google', 'it_tracking_google_calls'] as $switch) {
        delete_option($switch);
    }
}

/** The state a finished Site Kit setup leaves behind, written with Site Kit's own storage classes. */
function it60_sitekit_seed(): void
{
    $admin = (int) It::$creds['admin']['id'];
    $context = \Google\Site_Kit\Plugin::instance()->context();
    $options = new \Google\Site_Kit\Core\Storage\Options($context);
    (new \Google\Site_Kit\Core\Storage\Encrypted_Options($options))->set('googlesitekit_credentials', [
        'oauth2_client_id' => 'it-site-id-77.apps.sitekit.withgoogle.com',
        'oauth2_client_secret' => 'IT-SITE-SECRET-9f3a',
    ]);
    $options->set('googlesitekit_active_modules', ['pagespeed-insights', 'analytics-4', 'tagmanager']);
    $options->set('googlesitekit_search-console_settings', ['propertyID' => 'http://localhost:8089/', 'ownerID' => $admin]);
    $options->set('googlesitekit_analytics-4_settings', [
        'ownerID' => $admin, 'accountID' => '100200', 'propertyID' => '300400500', 'webDataStreamID' => '600700', 'measurementID' => IT60_GA4,
        'useSnippet' => true, 'trackingDisabled' => ['loggedinUsers'], 'googleTagID' => IT60_GA4,
    ]);
    $options->set('googlesitekit_tagmanager_settings', ['ownerID' => $admin, 'accountID' => '800900', 'containerID' => IT60_GTM, 'internalContainerID' => '4455', 'ampContainerID' => '', 'internalAMPContainerID' => '', 'useSnippet' => true]);
    $options->set('googlesitekit_has_connected_admins', 1);
    $options->set('googlesitekit_connected_proxy_url', 'http://localhost:8089/');

    $user = new \Google\Site_Kit\Core\Storage\User_Options($context, $admin);
    (new \Google\Site_Kit\Core\Authentication\Token($user))->set(['access_token' => 'IT-ACCESS-TOKEN-ya29', 'refresh_token' => 'IT-REFRESH-TOKEN-1x0g', 'expires_in' => 3600, 'created' => time()]);
    $user->set('googlesitekit_auth_scopes', [
        'openid', 'https://www.googleapis.com/auth/userinfo.profile', 'https://www.googleapis.com/auth/userinfo.email',
        'https://www.googleapis.com/auth/siteverification', 'https://www.googleapis.com/auth/webmasters',
        'https://www.googleapis.com/auth/analytics.readonly', 'https://www.googleapis.com/auth/tagmanager.readonly',
    ]);
    $user->set('googlesitekit_profile', ['email' => 'owner.secret@example.org', 'photo' => '', 'full_name' => 'Owner Secret', 'last_updated' => time()]);
    $user->set('googlesitekit_site_verified_meta', 'verified');
    $user->set('googlesitekit_site_verification_meta', 'IT-VERIFY-TOKEN-xyz');
    wp_cache_flush();
}

it60s('tracking.sitekit.unconnected', function () {
    @unlink(WP_CONTENT_DIR . '/debug.log'); // lines from installing and activating the plugins are not ours
    it60_sitekit_reset();
    it60_gtm_reset();
    $status = ok_call('admin', 'get_tracking_status')->data;
    $sk = $status['site_kit'];
    eq(true, $sk['active']);
    ok(version_compare($sk['version'], '1.100.0', '>='), 'Site Kit version: ' . $sk['version']);
    eq(false, $sk['setup_complete']);
    eq(false, $sk['connected_account']);
    eq(false, $sk['any_administrator_connected']);
    eq(false, $sk['prints_tags_here'], 'the stack is a "local" environment');
    has($sk['prints_tags_note'], 'environment type "local"');
    eq(true, $sk['modules']['search-console']['active']);
    eq(false, $sk['modules']['search-console']['connected'], 'no property yet');
    eq(true, $sk['modules']['pagespeed-insights']['active']);
    eq(false, $sk['modules']['analytics-4']['active']);
    eq(false, $sk['modules']['tagmanager']['active']);
    eq(false, $sk['consent_mode']['enabled']);
    in_list('NL', $sk['consent_mode']['regions'], 'Site Kit\'s default regions');
    eq(true, $sk['admin_bar_menu_enabled']);
    eq(true, $status['gtm4wp']['active'], 'GTM4WP is active in this phase too');

    not_in_list('get_site_kit_settings', tool_names('editor'), 'needs manage_options');
    $s = ok_call('admin', 'get_site_kit_settings')->data;
    eq(true, $s['active']);
    eq(false, $s['setup_complete']);
    eq(false, $s['settings']['analytics_use_snippet']['available']);
    has($s['settings']['analytics_use_snippet']['why_not'], 'Analytics 4 module is not active');
    eq(['available' => true, 'value' => false], array_intersect_key($s['settings']['consent_mode_enabled'], ['available' => 1, 'value' => 1]));
    eq(true, $s['settings']['admin_bar_menu_enabled']['value']);
    eq(false, $s['settings']['tracking_optin']['value']);
    ok(count($s['not_settable']) >= 5, 'owner-only things are listed');
    has(json_encode($s['not_settable']), 'Connected Services');

    // Refused: owner-only things and settings of modules that are not connected.
    foreach ([
        [['changes' => ['measurementID' => 'G-OTHER00001']], 'cannot be set'],
        [['changes' => ['containerID' => 'GTM-OTHER01']], 'owner-only'],
        [['changes' => ['googlesitekit_credentials' => ['oauth2_client_secret' => 'x']]], 'cannot be set'],
        [['changes' => ['consent_mode_enabled' => 'yes']], 'true or false'],
        [['changes' => ['consent_mode_regions' => ['Holland']]], 'not a region code'],
        [['changes' => ['analytics_use_snippet' => false], 'dry_run' => true], 'Analytics 4 module is not active'],
        [['changes' => ['consent_mode_enabled' => true], 'token' => 'x'], 'Unknown argument'],
    ] as $case) {
        err_call('admin', 'set_site_kit_settings', $case[0], $case[1]);
    }

    $args = ['changes' => ['consent_mode_enabled' => true, 'consent_mode_regions' => ['nl', 'BE', 'US-CA'], 'conversion_tracking_enabled' => true, 'admin_bar_menu_enabled' => false, 'tracking_optin' => true]];
    $dry = ok_call('admin', 'set_site_kit_settings', $args + ['dry_run' => true])->data;
    eq(['consent_mode_enabled', 'consent_mode_regions', 'conversion_tracking_enabled', 'admin_bar_menu_enabled', 'tracking_optin'], array_keys($dry['will_change']));
    eq(['NL', 'BE', 'US-CA'], $dry['will_change']['consent_mode_regions']['to']);
    eq(null, it60_fresh_option('googlesitekit_consent_mode'), 'a dry run stores nothing');
    err_call('admin', 'set_site_kit_settings', $args, 'expected_state_hash');
    err_call('admin', 'set_site_kit_settings', $args + ['expected_state_hash' => 'ffffffffffffffff'], 'changed since you read them');
    $done = ok_call('admin', 'set_site_kit_settings', $args + ['expected_state_hash' => $s['state_hash']])->data;
    foreach ($done['verified'] as $key => $fine) {
        eq(true, $fine, 'verified ' . $key);
    }
    eq(['enabled' => true, 'regions' => ['NL', 'BE', 'US-CA']], it60_fresh_option('googlesitekit_consent_mode'), 'stored the way Site Kit stores it');
    eq(['enabled' => true], it60_fresh_option('googlesitekit_conversion_tracking'));
    ok(!it60_fresh_option('googlesitekit_admin_bar_menu_enabled'), 'admin bar menu off');
    wp_cache_flush();
    ok((bool) get_user_option('googlesitekit_tracking_optin', (int) It::$creds['admin']['id']), 'the opt-in is a user option of the calling user');
    $status = ok_call('admin', 'get_tracking_status')->data['site_kit'];
    eq(['enabled' => true, 'regions' => ['NL', 'BE', 'US-CA']], $status['consent_mode']);
    eq(true, $status['conversion_tracking']['enabled']);
    eq(false, $status['admin_bar_menu_enabled']);

    $again = ok_call('admin', 'set_site_kit_settings', ['changes' => ['consent_mode_enabled' => true], 'expected_state_hash' => $done['state_hash']])->data;
    has($again['note'], 'Nothing to do');

    $list = ok_call('admin', 'get_site_kit_settings')->data;
    eq(1, count($list['snapshots']));
    $back = ok_call('admin', 'restore_site_kit_settings', ['index' => 0, 'expected_state_hash' => $list['state_hash']])->data;
    foreach ($back['verified'] as $key => $fine) {
        eq(true, $fine, 'restored ' . $key);
    }
    $after = ok_call('admin', 'get_site_kit_settings')->data;
    eq(false, $after['settings']['consent_mode_enabled']['value']);
    in_list('DE', $after['settings']['consent_mode_regions']['value'], 'the default regions are back');
    eq(true, $after['settings']['admin_bar_menu_enabled']['value']);
    eq(false, $after['settings']['tracking_optin']['value']);
    eq($s['state_hash'], $after['state_hash'], 'the state is exactly the one from before');

    err_call('admin', 'get_analytics_report', [], 'Analytics 4 module is not active in Site Kit');
    err_call('admin', 'get_search_console_report', [], 'not connected to a Google property');
});

it60s('tracking.sitekit.seeded_connected_state', function () {
    it60_sitekit_reset();
    it60_sitekit_seed();
    $out = ok_call('admin', 'get_tracking_status');
    it60_no_secrets($out->text, 'get_tracking_status');
    lacks($out->text, 'ownerID');
    lacks($out->text, 'internalContainerID');
    $sk = $out->data['site_kit'];
    eq(true, $sk['setup_complete'], 'credentials are stored');
    eq(true, $sk['connected_account'], 'the admin has a stored token');
    eq(true, $sk['any_administrator_connected']);
    eq(['name' => 'Analytics 4', 'active' => true, 'connected' => true], array_intersect_key($sk['modules']['analytics-4'], ['name' => 1, 'active' => 1, 'connected' => 1]));
    $ga = $sk['modules']['analytics-4']['settings'];
    eq(IT60_GA4, $ga['measurementID']);
    eq('300400500', $ga['propertyID']);
    eq('100200', $ga['accountID']);
    eq('600700', $ga['webDataStreamID']);
    eq(true, $ga['useSnippet']);
    eq(['loggedinUsers'], $ga['trackingDisabled']);
    eq(true, $sk['modules']['tagmanager']['connected']);
    eq(IT60_GTM, $sk['modules']['tagmanager']['settings']['containerID']);
    eq(true, $sk['modules']['tagmanager']['settings']['useSnippet']);
    eq('http://localhost:8089/', $sk['modules']['search-console']['settings']['propertyID']);
    eq(true, $sk['modules']['search-console']['connected']);
    eq(false, $sk['modules']['adsense']['active']);

    $read = ok_call('admin', 'get_site_kit_settings');
    it60_no_secrets($read->text, 'get_site_kit_settings');
    eq(true, $read->data['setup_complete']);
    eq(['available' => true, 'value' => true], array_intersect_key($read->data['settings']['analytics_use_snippet'], ['available' => 1, 'value' => 1]));
    eq(['loggedinUsers'], $read->data['settings']['analytics_tracking_disabled']['value']);
    eq(false, $read->data['settings']['adsense_use_snippet']['available']);

    // Snippet placement and excluded users: only those keys change, the linked property stays.
    $before = it60_fresh_option('googlesitekit_analytics-4_settings');
    $done = ok_call('admin', 'set_site_kit_settings', ['changes' => ['analytics_use_snippet' => false, 'analytics_tracking_disabled' => [], 'tagmanager_use_snippet' => false], 'expected_state_hash' => $read->data['state_hash']]);
    it60_no_secrets($done->text, 'set_site_kit_settings');
    eq(['analytics_use_snippet' => true, 'analytics_tracking_disabled' => true, 'tagmanager_use_snippet' => true], $done->data['verified']);
    has(implode(' ', $done->data['warnings']), 'stops printing the Google tag');
    $stored = it60_fresh_option('googlesitekit_analytics-4_settings');
    eq(false, $stored['useSnippet']);
    eq([], $stored['trackingDisabled']);
    foreach (['ownerID', 'accountID', 'propertyID', 'webDataStreamID', 'measurementID', 'googleTagID'] as $key) {
        eq($before[$key], $stored[$key], 'the linked ' . $key . ' is untouched');
    }
    $gtm = it60_fresh_option('googlesitekit_tagmanager_settings');
    eq(false, $gtm['useSnippet']);
    eq(IT60_GTM, $gtm['containerID']);
    eq((int) It::$creds['admin']['id'], (int) $gtm['ownerID']);
    it60_no_secrets((string) json_encode(it60_fresh_option('divi5_mcp_sitekit_snapshots')), 'the snapshot option');

    $back = ok_call('admin', 'restore_site_kit_settings', ['index' => 0, 'expected_state_hash' => $done->data['state_hash']]);
    it60_no_secrets($back->text, 'restore_site_kit_settings');
    $stored = it60_fresh_option('googlesitekit_analytics-4_settings');
    eq(true, $stored['useSnippet']);
    eq(['loggedinUsers'], $stored['trackingDisabled']);
    eq(true, it60_fresh_option('googlesitekit_tagmanager_settings')['useSnippet']);
});

it60s('tracking.sitekit.duplicate_tag_audit', function () {
    it60_sitekit_reset();
    it60_sitekit_seed();
    it60_gtm_reset();
    it60_code_reset();
    try {
        // On this "local" stack Site Kit prints nothing: the audit says why instead of reporting a duplicate.
        $audit = ok_call('admin', 'audit_tracking')->data;
        eq('local', $audit['settings']['site_kit']['blocked_environment']);
        has(it60_finding($audit, 'no_tag')['what'], 'environment type "local"');

        update_option('it_tracking_env', 'on');     // Site Kit may print its tags
        update_option('it_tracking_consent', 'on'); // a consent plugin is "active"
        $hash = ok_call('admin', 'get_gtm_settings')->data['state_hash'];
        ok_call('admin', 'set_gtm_settings', ['containers' => [['id' => IT60_GTM]], 'changes' => ['gtm-no-gtm-for-logged-in' => ['administrator']], 'expected_state_hash' => $hash]);
        $snippet = ok_call('admin', 'set_site_code', ['label' => 'IT60 hand placed', 'content' => it60_snippet(IT60_GTM)])->data['snippet']['id'];

        $html = it_http('GET', '/')->raw;
        eq(3, substr_count($html, "'" . IT60_GTM . "'"), 'Site Kit, GTM4WP and the site code snippet each print the loader');
        has($html, 'gtag/js?id=' . IT60_GA4, 'Site Kit prints the Google tag');

        $out = ok_call('admin', 'audit_tracking');
        it60_no_secrets($out->text, 'audit_tracking');
        $audit = $out->data;
        eq(['Complianz'], $audit['consent_plugins']);
        eq(3, count($audit['front_page']['tags']['gtm_containers']));
        $sources = array_column($audit['front_page']['tags']['gtm_containers'], 'source');
        sort($sources);
        eq(['gtm4wp', 'other', 'site_kit'], $sources);
        $dup = it60_finding($audit, 'duplicate_gtm_container');
        eq('problem', $dup['severity']);
        has($dup['what'], IT60_GTM . ' is loaded 3 times');
        has($dup['where'], 'Site Kit');
        has($dup['where'], 'GTM4WP');
        has($dup['where'], 'site code snippet "' . $snippet . '"');
        lacks($dup['where'], 'another plugin');
        has($dup['fix'], 'remove_site_code {"id": "' . $snippet . '"}');
        has($dup['fix'], '"tagmanager_use_snippet": false');
        has($dup['fix'], 'set_gtm_settings');
        $both = it60_finding($audit, 'ga4_direct_and_gtm');
        eq('warning', $both['severity']);
        has($both['what'], IT60_GA4);
        has($both['what'], 'cannot be proven');
        has($both['where'], 'direct GA4: Site Kit');
        $consent = it60_finding($audit, 'consent_mode_off');
        has($consent['what'], 'Complianz');
        has($consent['fix'], '"consent_mode_enabled": true');
        not_in_list('duplicate_gtag', it60_ids($audit), 'the GA4 loader plus its config call is one install');
        not_in_list('logged_in_tracked_site_kit', it60_ids($audit), 'Site Kit excludes logged-in users by default');
        ok($audit['counts']['problem'] >= 1 && $audit['counts']['warning'] >= 2, 'counts: ' . it_show($audit['counts']));

        // Fix it with the tools the findings name, then audit again.
        ok_call('admin', 'remove_site_code', ['id' => $snippet]);
        $hash = ok_call('admin', 'get_site_kit_settings')->data['state_hash'];
        ok_call('admin', 'set_site_kit_settings', ['changes' => ['tagmanager_use_snippet' => false, 'consent_mode_enabled' => true], 'expected_state_hash' => $hash]);
        eq(1, substr_count(it_http('GET', '/')->raw, "'" . IT60_GTM . "'"), 'one loader left');
        $audit = ok_call('admin', 'audit_tracking')->data;
        not_in_list('duplicate_gtm_container', it60_ids($audit));
        not_in_list('consent_mode_off', it60_ids($audit));
        eq('gtm4wp', $audit['front_page']['tags']['gtm_containers'][0]['source']);
        eq(true, $audit['front_page']['tags']['consent_default_set'], 'Site Kit consent mode prints a consent default');
        in_list('ga4_direct_and_gtm', it60_ids($audit), 'GA4 next to the container is still worth a look');
    } finally {
        it60_code_reset();
        it60_gtm_reset();
    }
});

it60s('tracking.sitekit.reports_through_site_kit', function () {
    it60_sitekit_reset();
    it60_sitekit_seed();
    update_option('it_tracking_google', 'on'); // Google's answers are canned; Site Kit itself runs unchanged
    not_in_list('get_search_console_report', tool_names('editor'), 'needs manage_options');

    $out = ok_call('admin', 'get_search_console_report', ['days' => 28, 'dimensions' => ['query'], 'limit' => 2]);
    it60_no_secrets($out->text, 'get_search_console_report');
    $r = $out->data;
    eq('http://localhost:8089/', $r['property']);
    eq(28, $r['range']['days']);
    eq(['query'], $r['dimensions']);
    eq(2, count($r['rows']));
    eq(['query' => 'mail [e-mail removed]', 'clicks' => 40, 'impressions' => 90, 'ctr_percent' => 44.44, 'position' => 1.5], $r['rows'][0]);
    eq('divi webdesign', $r['rows'][1]['query']);
    eq(['clicks' => 52, 'impressions' => 390], $r['totals_of_these_rows']);
    lacks($out->text, 'jan@example.org');

    $out = ok_call('admin', 'get_analytics_report', ['start_date' => gmdate('Y-m-d', time() - 10 * 86400), 'end_date' => gmdate('Y-m-d', time() - 86400), 'metrics' => ['totalUsers', 'sessions'], 'dimensions' => ['pagePath'], 'limit' => 5]);
    it60_no_secrets($out->text, 'get_analytics_report');
    $r = $out->data;
    eq('300400500', $r['property_id']);
    eq(IT60_GA4, $r['measurement_id']);
    eq(10, $r['range']['days']);
    eq([['pagePath' => '/', 'totalUsers' => 210, 'sessions' => 260], ['pagePath' => '/contact/', 'totalUsers' => 45, 'sessions' => 50]], $r['rows']);
    eq(['totalUsers' => 255, 'sessions' => 310], $r['totals']);

    // Site Kit sent both calls itself, with the token it holds for this user; the tools never saw it.
    $calls = (array) it60_fresh_option('it_tracking_google_calls');
    eq(2, count($calls), 'two Google API calls: ' . it_show(array_column($calls, 'url')));
    has($calls[0]['url'], 'searchAnalytics/query');
    eq(true, $calls[0]['bearer']);
    has($calls[0]['body'], '"rowLimit":2');
    has($calls[1]['url'], 'properties/300400500:runReport');
    eq(true, $calls[1]['bearer']);
    has($calls[1]['body'], 'totalUsers');
    has($calls[1]['body'], 'pagePath');

    // Closed lists and limits are enforced before Site Kit is asked.
    err_call('admin', 'get_search_console_report', ['days' => 120], '1 to 90');
    err_call('admin', 'get_search_console_report', ['dimensions' => ['searchAppearance']], 'is not allowed');
    err_call('admin', 'get_search_console_report', ['limit' => 500], '1 to 50');
    err_call('admin', 'get_search_console_report', ['page_url' => 'https://example.org/'], 'on this site');
    err_call('admin', 'get_analytics_report', ['metrics' => ['userEmail']], 'is not allowed');
    err_call('admin', 'get_analytics_report', ['dimensions' => ['userId']], 'is not allowed');
    eq(2, count((array) it60_fresh_option('it_tracking_google_calls')), 'refused calls never reached Google');

    // A WordPress user without a Google sign-in in Site Kit gets a clear answer, not a report.
    // (What Site Kit's own "disconnect" leaves: no token, no granted scopes, no profile.)
    $db = it_wpdb();
    $db->query("DELETE FROM {$db->usermeta} WHERE meta_key LIKE '%googlesitekit\\_%'");
    wp_cache_flush();
    eq(false, ok_call('admin', 'get_tracking_status')->data['site_kit']['connected_account']);
    $refused = err_call('admin', 'get_search_console_report', [], 'Site Kit');
    it60_no_secrets($refused->text, 'a refused report');
    eq(2, count((array) it60_fresh_option('it_tracking_google_calls')), 'no Google call without a token');
    it60_sitekit_reset();
});

it60s('tracking.sitekit.debuglog', function () {
    $log = WP_CONTENT_DIR . '/debug.log';
    clearstatcache();
    $lines = is_file($log) ? array_values(array_filter(explode("\n", (string) file_get_contents($log)))) : [];
    $ours = array_values(array_filter($lines, function ($line) {
        return stripos($line, 'divi5-mcp') !== false || stripos($line, 'Divi5Mcp') !== false;
    }));
    eq([], $ours, 'debug.log lines that mention divi5-mcp');
    foreach (array_slice($lines, 0, 5) as $line) {
        echo '         (info) other code logged: ' . substr($line, 0, 200) . "\n";
    }
});
