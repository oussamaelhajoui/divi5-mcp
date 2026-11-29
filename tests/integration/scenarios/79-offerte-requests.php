<?php
// Offerte Wizard, phase "offertewizard" (the real plugin): the requests. They are made with the plugin's own code
// (SubmissionBuilder::build, Mailer::compose, Storage::save), exactly what its REST route does, minus the mails.
// Helpers it77_* are in 77-offerte.php.

const IT79_PLAN = 'a3f0c2d4e5f60718293a4b5c6d7e8f90';
/** Personal values of the fixture requests; none may appear in a masked answer or in the counts. */
const IT79_PERSONAL = ['Petra', 'Vries', 'petra.it79@voorbeeld.test', '0612345678', 'Dorpsstraat 12', '8011 AB', 'Zwolle', 'Karel', 'Bakker', 'karel.it79@voorbeeld.test', '0687654321', 'Kade 3', '3511 CD', 'Utrecht', 'Sanne', 'Jong', 'sanne.it79@voorbeeld.test', '0611112222', 'Laan 9', '1012 EF', 'Amsterdam'];

/** Stores one request the way the plugin's submit route does. @return int post id */
function it79_request(array $answers): int
{
    wp_cache_flush();
    $settings = \OfferteWizard\Settings::get();
    $built = \OfferteWizard\SubmissionBuilder::build($answers + [
        'type_woning' => 'renovatie', 'onderdelen' => 'beide', 'schilderen' => 'ja', 'periode_keuze' => '3m', 'beschrijving' => '',
    ], wp_date('Y-m-d'), $settings);
    if ($built['errors']) {
        it_fail('the plugin refused the fixture request: ' . it_show($built['errors']));
    }
    $id = \OfferteWizard\Storage::save($built['data'], \OfferteWizard\Mailer::compose($built['data'], [], false)['body']);
    if ($id <= 0) {
        it_fail('the plugin could not store the fixture request');
    }
    return $id;
}

function it79_clear(): void
{
    $db = it_wpdb();
    foreach ($db->get_col("SELECT ID FROM {$db->posts} WHERE post_type = 'ow_aanvraag'") as $id) {
        wp_delete_post((int) $id, true);
    }
    wp_cache_flush();
}

it77('offerte.requests_counts_and_masked_list', function () {
    it77_reset();
    it79_clear();
    $empty = ok_call('admin', 'get_offerte_requests_summary')->data;
    eq(true, $empty['active']);
    eq(0, $empty['total']);
    eq(['nieuw' => 0, 'verstuurd' => 0, 'afgehandeld' => 0], $empty['per_status']);

    // Three requests: sizes typed (with a price), sizes unknown (no price), a floor plan with rooms.
    $typed = it79_request([
        'm2' => 'ja', 'm2_wand' => '80', 'm2_plafond' => '40', 'daktype' => 'plat',
        'first_name' => 'Petra', 'last_name' => 'de Vries', 'email' => 'petra.it79@voorbeeld.test', 'phone_number' => '0612345678',
        'address_line' => 'Dorpsstraat 12', 'locality' => 'Zwolle', 'post_code' => '8011 AB',
        'beschrijving' => 'Bel me op 0612345678 of mail petra.it79@voorbeeld.test.',
    ]);
    $unknown = it79_request([
        'm2' => 'nee', 'ondergrond' => ['gips'], 'schilderen' => 'nee', 'periode_keuze' => 'kort',
        'first_name' => 'Karel', 'last_name' => 'Bakker', 'email' => 'karel.it79@voorbeeld.test', 'phone_number' => '0687654321',
        'address_line' => 'Kade 3', 'locality' => 'Utrecht', 'post_code' => '3511 CD',
    ]);
    $plan = it79_request([
        'm2' => 'bouwplan', 'plan_token' => IT79_PLAN, 'rooms' => [['name' => 'Woonkamer', 'floor_m2' => '24,5', 'wall_m2' => '52']],
        'm2_wand' => '52', 'm2_plafond' => '24,5', 'daktype' => 'punt',
        'first_name' => 'Sanne', 'last_name' => 'de Jong', 'email' => 'sanne.it79@voorbeeld.test', 'phone_number' => '0611112222',
        'address_line' => 'Laan 9', 'locality' => 'Amsterdam', 'post_code' => '1012 EF',
    ]);
    // The middle one got a quote, an older one was handled by the owner: the plugin's own status code.
    \OfferteWizard\Storage::setStatus($unknown, \OfferteWizard\Storage::STATUS_DONE);
    \OfferteWizard\Storage::setStatus($plan, \OfferteWizard\Storage::STATUS_SENT);
    update_post_meta($plan, '_ow_sent_at', time() - 3600);
    update_post_meta($plan, '_ow_quote', wp_slash(wp_json_encode(['stucwerk' => ['min' => 1500, 'max' => 1500], 'schilderwerk' => null, 'note' => 'Bel 0611112222 gerust.'])));
    $db = it_wpdb();
    $old = gmdate('Y-m-d H:i:s', time() - 400 * DAY_IN_SECONDS);
    $db->update($db->posts, ['post_date' => $old, 'post_date_gmt' => $old], ['ID' => $unknown]);
    $mid = gmdate('Y-m-d H:i:s', time() - 20 * DAY_IN_SECONDS);
    $db->update($db->posts, ['post_date' => $mid, 'post_date_gmt' => $mid], ['ID' => $plan]);
    clean_post_cache($unknown);
    clean_post_cache($plan);
    $before = it_wpdb()->get_results("SELECT ID, post_status, post_modified, post_content, post_title FROM {$db->posts} WHERE post_type = 'ow_aanvraag' ORDER BY ID", ARRAY_A);
    $metaBefore = [get_post_meta($typed), get_post_meta($unknown), get_post_meta($plan)];

    // Counts only, in the main group.
    $out = ok_call('admin', 'get_offerte_requests_summary');
    $summary = $out->data;
    eq(3, $summary['total']);
    eq(3, $summary['counted']);
    eq(['nieuw' => 1, 'verstuurd' => 1, 'afgehandeld' => 1], $summary['per_status']);
    eq(1, $summary['last_7_days']);
    eq(2, $summary['last_30_days']);
    eq(['ja' => 1, 'nee' => 1, 'bouwplan' => 1], $summary['per_size_choice']);
    eq(2, $summary['with_price_indication']);
    eq(1, $summary['with_floor_plan_file']);
    eq(2, $summary['with_painting']);
    eq(0, $summary['unreadable']);
    eq(0, $summary['in_trash']);
    foreach (IT79_PERSONAL as $value) {
        lacks($out->text, $value, 'the summary holds no personal value');
    }
    not_in_list('get_offerte_requests_summary', tool_names('editor'), 'needs manage_options');
    // The audit names the request the plugin will never delete.
    $audit = ok_call('admin', 'audit_offerte')->data;
    in_list('old_requests_kept', array_column($audit['findings'], 'id'));
    eq(3, $audit['checked']['requests_stored']);

    // The values are in a group that is off by default.
    not_in_list('get_offerte_requests', tool_names('admin'));
    err_call('admin', 'get_offerte_requests', [], 'tool group "offerte_entries" is switched off');
    $groups = it24_enable(['offerte_entries']);
    try {
        in_list('get_offerte_requests', tool_names('admin'));
        not_in_list('get_offerte_requests', tool_names('editor'), 'needs manage_options');
        $masked = ok_call('admin', 'get_offerte_requests');
        $list = $masked->data;
        has($list['personal_data'], 'personal data');
        eq(true, $list['masked']);
        eq(3, $list['total']);
        eq([$typed, $plan, $unknown], array_column($list['requests'], 'id'), 'newest first');
        foreach (IT79_PERSONAL as $value) {
            lacks($masked->text, $value, 'masked by default');
        }
        lacks($masked->text, IT79_PLAN, 'the floor plan token is never returned');
        lacks($masked->text, 'NIEUWE OFFERTE-AANVRAAG', 'the stored mail text is never returned');
        $first = $list['requests'][0];
        eq(['name' => 'P*** d*** V***', 'email' => 'p***@***', 'phone' => '***78'], $first['customer']);
        eq(['address' => '***', 'postcode' => '***', 'city' => '***'], $first['job_address']);
        eq('Bel me op *** of mail p***@***.', $first['remarks']);
        eq('nieuw', $first['status']);
        eq(['renovatie', 'beide', 'ja', 'plat', true, '3m'], [$first['job']['type_woning'], $first['job']['onderdelen'], $first['job']['m2_keuze'], $first['job']['daktype'], $first['job']['schilderen'], $first['job']['periode_keuze']]);
        eq([80.0, 40.0], [(float) $first['job']['m2_wand'], (float) $first['job']['m2_plafond']]);
        eq(['min' => 1840, 'max' => 2560], $first['price_indication']['stucwerk']);
        eq(false, $first['floor_plan_file']);
        $second = $list['requests'][1];
        eq('verstuurd', $second['status']);
        eq(true, $second['floor_plan_file']);
        eq('Woonkamer', $second['rooms_from_floor_plan'][0]['name']);
        eq('Bel *** gerust.', $second['quote_sent']['note']);
        ok(preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d UTC$/', $second['quote_sent_at']) === 1, 'quote_sent_at: ' . it_show($second['quote_sent_at']));
        $third = $list['requests'][2];
        eq('afgehandeld', $third['status']);
        eq(null, $third['price_indication'], 'no price without sizes');
        eq(['gips'], $third['job']['ondergrond']);

        // Unmasked only on request.
        $open = ok_call('admin', 'get_offerte_requests', ['unmask' => true]);
        eq(false, $open->data['masked']);
        has($open->data['personal_data'], 'UNMASKED');
        eq(['name' => 'Petra de Vries', 'email' => 'petra.it79@voorbeeld.test', 'phone' => '0612345678'], $open->data['requests'][0]['customer']);
        eq(['address' => 'Dorpsstraat 12', 'postcode' => '8011 AB', 'city' => 'Zwolle'], $open->data['requests'][0]['job_address']);
        lacks($open->text, IT79_PLAN, 'not even unmasked');
        lacks($open->text, 'NIEUWE OFFERTE-AANVRAAG');
        err_call('admin', 'get_offerte_requests', ['unmask' => 'yes'], 'must be true or false');

        // Filters and the cap.
        eq([$plan], array_column(ok_call('admin', 'get_offerte_requests', ['status' => 'verstuurd'])->data['requests'], 'id'));
        eq([$typed], array_column(ok_call('admin', 'get_offerte_requests', ['status' => 'nieuw'])->data['requests'], 'id'));
        eq([$typed], array_column(ok_call('admin', 'get_offerte_requests', ['from' => gmdate('Y-m-d', time() - 2 * DAY_IN_SECONDS)])->data['requests'], 'id'));
        eq([$unknown], array_column(ok_call('admin', 'get_offerte_requests', ['to' => gmdate('Y-m-d', time() - 100 * DAY_IN_SECONDS)])->data['requests'], 'id'));
        $paged = ok_call('admin', 'get_offerte_requests', ['per_page' => 2, 'page' => 2])->data;
        eq([$unknown], array_column($paged['requests'], 'id'));
        eq(3, $paged['total']);
        err_call('admin', 'get_offerte_requests', ['per_page' => 26], '1 to 25');
        err_call('admin', 'get_offerte_requests', ['page' => 0], 'starts at 1');
        err_call('admin', 'get_offerte_requests', ['status' => 'all'], 'must be one of: nieuw, verstuurd, afgehandeld');
        err_call('admin', 'get_offerte_requests', ['from' => '01-02-2026'], 'YYYY-MM-DD');
        err_call('admin', 'get_offerte_requests', ['from' => '2026-06-01', 'to' => '2026-01-01'], '"from" is after "to"');
        err_call('admin', 'get_offerte_requests', ['id' => $typed], 'Unknown argument "id"');

        // Every call is in the audit log, with its arguments.
        $log = ok_call('admin', 'get_audit_log', ['tool' => 'get_offerte_requests', 'per_page' => 100])->data;
        ok($log['total'] >= 7, 'get_offerte_requests calls are audited, found ' . $log['total']);
    } finally {
        it24_restore($groups);
    }

    // Nothing was changed, deleted or sent: the requests and their meta are byte for byte what they were.
    wp_cache_flush();
    eq($before, it_wpdb()->get_results("SELECT ID, post_status, post_modified, post_content, post_title FROM {$db->posts} WHERE post_type = 'ow_aanvraag' ORDER BY ID", ARRAY_A));
    eq($metaBefore, [get_post_meta($typed), get_post_meta($unknown), get_post_meta($plan)]);
    foreach (tool_names('admin') as $tool) {
        ok(preg_match('/^(set|update|delete|trash|send|restore)_offerte_(request|quote)/', $tool) !== 1, 'no tool changes, deletes or sends a request: ' . $tool);
    }
    it79_clear();
    it77_reset();
});

it77('offerte.debuglog', function () {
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
