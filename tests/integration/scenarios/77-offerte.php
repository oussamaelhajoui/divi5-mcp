<?php
// Offerte Wizard (OfferteWizardTools, groups "offerte" and "offerte_entries"): settings, guards, snapshots.
// - main phase: the plugin is not installed; every tool is listed, says so and never fatals.
// - phase "offertewizard" (phases/offertewizard.sh): the REAL plugin from its public GitHub release zip. What is
//   stored is checked in the plugin's own option (ow_settings) and with the plugin's own classes.

const IT77_TOOLS = ['get_offerte_settings', 'set_offerte_settings', 'restore_offerte_settings', 'set_offerte_recipient', 'get_offerte_tracking_preview', 'audit_offerte', 'find_offerte_wizard', 'get_offerte_requests_summary'];
const IT77_KEY = 'sk-it77-SECRET-key-0001';
const IT77_GTM = 'GTM-ITEST77';

function it77(string $name, callable $body): void
{
    scenario($name, $body, ['phase' => 'offertewizard']);
}

/** The plugin's stored option, read fresh from the database. */
function it77_option(): array
{
    wp_cache_flush();
    $stored = get_option('ow_settings', []);
    return is_array($stored) ? $stored : [];
}

/** The plugin's defaults with the given values, stored directly; snapshots of earlier scenarios are dropped. */
function it77_reset(array $over = []): void
{
    wp_cache_flush();
    update_option('ow_settings', array_merge(\OfferteWizard\Settings::defaults(), $over)); // the plugin's own key order
    delete_option('divi5_mcp_offerte_snapshots');
    wp_cache_flush();
}

function it77_read(): array
{
    return ok_call('admin', 'get_offerte_settings')->data;
}

/** @return array<string, array> every setting of the read answer, by name */
function it77_settings(array $read): array
{
    $out = [];
    foreach ($read['groups'] as $group) {
        $out += $group['settings'];
    }
    return $out;
}

function it77_set(array $changes, array $extra = []): array
{
    return ok_call('admin', 'set_offerte_settings', ['changes' => $changes, 'expected_state_hash' => it77_read()['state_hash']] + $extra)->data;
}

function it77_gtm4wp(): bool
{
    return defined('GTM4WP_VERSION');
}

// Phase main: Offerte Wizard is not installed.
scenario('offerte_absent.tools_explain', function () {
    $names = tool_names('admin');
    foreach (IT77_TOOLS as $tool) {
        in_list($tool, $names);
        not_in_list($tool, tool_names('editor'), 'needs manage_options');
    }
    not_in_list('get_offerte_requests', $names, 'the offerte_entries group is off by default');
    foreach (['get_offerte_settings', 'get_offerte_tracking_preview', 'audit_offerte', 'find_offerte_wizard', 'get_offerte_requests_summary'] as $tool) {
        $out = ok_call('admin', $tool)->data;
        eq(false, $out['active'], $tool);
        has($out['note'], 'Offerte Wizard is not active on this site', $tool);
        has($out['note'], 'offerte-wizard.zip', $tool);
    }
    err_call('admin', 'set_offerte_settings', ['changes' => ['show_price' => true], 'dry_run' => true], 'is not active on this site');
    err_call('admin', 'restore_offerte_settings', ['index' => 0], 'is not active on this site');
    $recipient = err_call('admin', 'set_offerte_recipient', ['recipient' => 'new@elsewhere.test', 'expected_state_hash' => 'x'], 'is not active on this site');
    ok(strpos($recipient->text, 'confirmation_code') === false, 'no confirmation code is issued without the plugin');
    err_call('admin', 'get_offerte_requests', [], 'tool group "offerte_entries" is switched off');
    $before = it24_enable(['offerte_entries']);
    try {
        $requests = ok_call('admin', 'get_offerte_requests')->data;
        eq(false, $requests['active']);
        not_in_list('get_offerte_requests', tool_names('editor'), 'needs manage_options');
    } finally {
        it24_restore($before);
    }
    $guide = ok_call('admin', 'get_authoring_guide')->text;
    ok(strpos($guide, "\n- offerte: ") === false, 'the offerte topic is only listed while the plugin is active');
    eq(false, get_option('divi5_mcp_offerte_snapshots', false), 'nothing was stored');
});

it77('offerte.read_every_setting', function () {
    @unlink(WP_CONTENT_DIR . '/debug.log'); // lines from installing and activating the plugins are not ours
    echo '         (info) Offerte Wizard ' . OW_VERSION . " is the version this phase installed\n";
    it77_reset(['ai_key' => IT77_KEY]);
    foreach (IT77_TOOLS as $tool) {
        in_list($tool, tool_names('admin'));
        not_in_list($tool, tool_names('editor'), 'needs manage_options');
    }
    $out = ok_call('admin', 'get_offerte_settings');
    $read = $out->data;
    eq(true, $read['active']);
    eq(OW_VERSION, $read['version']);
    eq('1.10.1', $read['tested_with']);
    lacks($out->text, IT77_KEY, 'the API key is never returned');
    lacks($out->text, 'sk-it77', 'not even a part of the key');
    eq(['general', 'prices', 'texts', 'mails', 'appearance', 'floor_plan', 'uploads', 'tracking', 'updates'], array_keys($read['groups']));

    // Every setting of the plugin's own defaults is listed with its default value; the key only as a boolean.
    $settings = it77_settings($read);
    $defaults = \OfferteWizard\Settings::defaults();
    foreach ($defaults as $key => $default) {
        if ($key === 'ai_key') {
            ok(!isset($settings['ai_key']), 'ai_key is not a listed setting');
            continue;
        }
        ok(isset($settings[$key]), 'setting ' . $key . ' is listed');
        $expected = is_int($default) && in_array($default, [0, 1], true) && ($settings[$key]['type'] ?? '') === 'switch' ? (bool) $default : $default;
        // JSON has one number type: 16.0 arrives as 16.
        $same = function ($value) use ($expected) {
            return is_float($expected) ? (is_int($value) || is_float($value)) && (float) $value === $expected : $value === $expected;
        };
        ok($same($settings[$key]['value']), $key . ' has the plugin default: ' . it_show($settings[$key]['value']));
        ok($same($settings[$key]['default']), $key . ' names the plugin default: ' . it_show($settings[$key]['default']));
        ok($settings[$key]['what'] !== '', $key . ' is explained');
    }
    eq(count($defaults), count($settings), 'nothing else is listed (ai_key_configured stands for ai_key)');
    eq(true, $settings['ai_key_configured']['value']);
    eq(false, $settings['ai_key_configured']['settable']);
    eq(false, $settings['update_url']['settable']);
    eq(\OfferteWizard\Settings::DEFAULT_UPDATE_URL, $settings['update_url']['value'], 'the update address is shown');
    ok(!isset($read['unknown_settings']), 'no setting of this plugin version is unknown to the tools');

    // Allowed values are the plugin's own constants.
    eq(\OfferteWizard\Settings::MODES, array_keys($settings['mode']['allowed']));
    eq(\OfferteWizard\Settings::PROVIDERS, array_keys($settings['ai_provider']['allowed']));
    eq(\OfferteWizard\Settings::CUSTOMER_MAIL, array_keys($settings['customer_mail']['allowed']));
    eq(\OfferteWizard\Settings::TRACKING, array_keys($settings['tracking']['allowed']));
    eq(\OfferteWizard\TrackingPayload::PRESETS, array_keys($settings['tracking_payload']['allowed']));
    eq('1 to 365', $settings['retention_days']['range']);
    eq('1 to 25', $settings['max_upload_mb']['range']);
    eq('2 to 4', $settings['ceiling_height']['range']);
    eq(array_keys(\OfferteWizard\TrackingPayload::SOURCES), array_keys($read['tracking_sources']));
    foreach (\OfferteWizard\TrackingPayload::SOURCES as $name => $def) {
        eq((bool) $def[1], $read['tracking_sources'][$name]['personal_data'], $name);
    }
    has($read['tracking_mapping_syntax'], 'At most ' . \OfferteWizard\TrackingPayload::MAX_LINES . ' lines');
    eq(false, $read['tracking_now']['sends_an_event']);
    eq([], $read['tracking_now']['personal_parameters']);
    eq(['ai_key', 'update_url', 'recipient'], array_keys($read['not_settable']));
    eq([], $read['snapshots']);
    ok(preg_match('/^[0-9a-f]{16}$/', $read['state_hash']) === 1, 'state_hash');

    // Without a key the answer says so; the hash follows.
    it77_reset();
    $without = it77_read();
    eq(false, it77_settings($without)['ai_key_configured']['value']);
    ok($without['state_hash'] !== $read['state_hash'], 'the hash changes with the key being there or not');

    // The guide topic is listed while the plugin is active and explains placing the wizard.
    has(ok_call('admin', 'get_authoring_guide')->text, "\n- offerte: ");
    $topic = ok_call('admin', 'get_authoring_guide', ['topic' => 'offerte'])->text;
    has($topic, '[offerte_wizard]');
    has($topic, 'divi/code');
    has($topic, 'get_offerte_tracking_preview');
});

it77('offerte.settings_round_trip', function () {
    it77_reset(['ai_key' => IT77_KEY]);
    $hash = it77_read()['state_hash'];
    $changes = [
        'brand_name' => 'Stukadoor IT77', 'load_everywhere' => true,
        'price_stuc_wand_min' => 18, 'price_stuc_wand_max' => 24.5, 'price_stuc_plafond_min' => 15.25, 'price_stuc_plafond_max' => 21,
        'price_schilder_min' => 1.125, 'price_schilder_max' => 19.99,
        'show_price' => true, 'price_disclaimer' => "Richtprijs IT77.\nOnder voorbehoud.", 'shown_price_extra' => 'Actie: gratis voorstrijken.',
        'hidden_price_title' => 'Bedankt IT77', 'hidden_price_message' => 'We bellen je.',
        'customer_mail' => 'uit', 'mail_price' => true, 'quote_intro' => 'Hierbij je offerte.', 'owner_link_send' => false, 'owner_link_admin' => false,
        'logo_url' => '/wp-content/uploads/logo-it77.svg', 'color_accent' => '#AA5500', 'color_dark' => '#101010', 'color_soft' => '#fafafa',
        'mode' => 'tekst', 'ai_provider' => 'openai', 'ai_model' => 'gpt-it77', 'ceiling_height' => 2.75,
        'max_upload_mb' => 8, 'retention_days' => 120,
    ];
    $stored = it77_option();

    // dry run: reports, stores nothing, needs no hash
    $dry = ok_call('admin', 'set_offerte_settings', ['changes' => $changes, 'dry_run' => true])->data;
    eq(true, $dry['dry_run']);
    eq(array_keys($changes), array_keys($dry['will_change']));
    eq(['from' => false, 'to' => true], $dry['will_change']['show_price']);
    eq($hash, $dry['state_hash']);
    has(implode(' ', $dry['warnings']), 'show_price');
    eq($stored, it77_option(), 'a dry run stores nothing');
    eq([], it77_read()['snapshots']);

    err_call('admin', 'set_offerte_settings', ['changes' => $changes], 'Pass expected_state_hash');
    err_call('admin', 'set_offerte_settings', ['changes' => $changes, 'expected_state_hash' => 'deadbeefdeadbeef'], 'changed since you read them');
    eq($stored, it77_option(), 'a refused call stores nothing');

    $done = ok_call('admin', 'set_offerte_settings', ['changes' => $changes, 'expected_state_hash' => $hash])->data;
    eq(true, $done['verified'], it_show($done['failed']));
    foreach ($changes as $key => $value) {
        $asked = $key === 'color_accent' ? '#aa5500' : $value;
        // JSON has one number type: compare numbers by value.
        $row = $done['stored'][$key];
        eq(true, $row['verified'], $key);
        ok(is_string($asked) || is_bool($asked) ? $row['asked'] === $asked && $row['stored'] === $asked : (float) $row['asked'] === (float) $asked && (float) $row['stored'] === (float) $asked, $key . ': ' . it_show($row));
    }
    eq(0, $done['snapshot_index']);

    // What the plugin itself now holds, in its own types.
    wp_cache_flush();
    $now = \OfferteWizard\Settings::get();
    eq('Stukadoor IT77', $now['brand_name']);
    eq(1, $now['load_everywhere']);
    eq(1, $now['show_price']);
    eq(0, $now['owner_link_send']);
    eq(18.0, $now['price_stuc_wand_min']);
    eq(24.5, $now['price_stuc_wand_max']);
    eq(1.125, $now['price_schilder_min'], 'three decimals survive the plugin\'s number parser');
    eq("Richtprijs IT77.\nOnder voorbehoud.", $now['price_disclaimer']);
    eq('uit', $now['customer_mail']);
    eq('#aa5500', $now['color_accent']);
    eq('tekst', $now['mode']);
    eq('openai', $now['ai_provider']);
    eq('gpt-it77', $now['ai_model']);
    eq(2.75, $now['ceiling_height']);
    eq(8, $now['max_upload_mb']);
    eq(120, $now['retention_days']);
    // Left alone: the key, the update address, the recipient and every tracking setting.
    eq(IT77_KEY, $now['ai_key'], 'the stored API key is untouched');
    eq(\OfferteWizard\Settings::DEFAULT_UPDATE_URL, $now['update_url']);
    eq('', $now['recipient']);
    eq('uit', $now['tracking']);
    eq(1, $now['tracking_pii']);
    eq(\OfferteWizard\TrackingPayload::DEFAULT_MAPPING, $now['tracking_mapping']);
    eq([], array_values(array_diff(array_keys($now), array_keys(\OfferteWizard\Settings::defaults()))), 'no foreign key was added to the option');

    // The same call again: nothing to do, no new snapshot.
    $again = it77_set($changes);
    has($again['note'], 'Nothing to do');
    eq(1, count(it77_read()['snapshots']));

    // The plugin's validation has the last word: it collapses double spaces, and the answer says so.
    $spaces = it77_set(['brand_name' => 'Stuc  IT77']);
    eq(false, $spaces['verified']);
    eq(['asked' => 'Stuc  IT77', 'stored' => 'Stuc IT77', 'verified' => false], $spaces['stored']['brand_name']);
    eq(['brand_name'], array_keys($spaces['failed']));

    // An empty model falls back to the plugin's default model of the provider.
    $model = it77_set(['ai_model' => '']);
    eq(\OfferteWizard\Settings::DEFAULT_MODELS['openai'], $model['stored']['ai_model']['stored']);
    lacks(json_encode(get_option('divi5_mcp_offerte_snapshots')), IT77_KEY, 'snapshots never hold the key');
    it77_reset();
});

it77('offerte.refusals', function () {
    it77_reset(['ai_key' => IT77_KEY]);
    $stored = it77_option();
    $hash = it77_read()['state_hash'];
    $refused = [
        [['ai_key' => 'sk-new-key'], 'never read or written'],
        [['ai_key' => ''], 'never read or written'],
        [['ai_key_clear' => true], 'owner\'s step'],
        [['ai_key_configured' => false], 'owner enters or removes'],
        [['update_url' => 'https://updates.elsewhere.test/offerte-wizard.json'], 'cannot be changed through the MCP'],
        [['update_url' => ''], 'cannot be changed through the MCP'],
        [['tracking_event' => 'bad event name!'], 'event name of 1 to 40'],
        [['tracking_event' => str_repeat('e', 41)], 'event name of 1 to 40'],
        [['tracking_event_extra' => 'x y'], 'event name'],
        [['tracking_container_id' => 'GTM-!!'], 'container ID'],
        [['tracking_container_id' => 'G-ABCDEFGH'], 'container ID'],
        [['tracking_load_container' => true], 'needs a container'],
        [['tracking_datalayer_name' => 'data-layer'], 'JavaScript variable name'],
        [['tracking_currency' => 'EURO'], 'three letters'],
        [['tracking' => 'ga4'], 'must be one of: uit, datalayer, gtag'],
        [['tracking_payload' => 'gtm'], 'must be one of: gforms, ga4, custom'],
        [['tracking_pii' => 'yes'], 'switch'],
        [['tracking_mapping' => "request_id = id\nstad = town"], 'line 2 (stad = town): "town" is not a source'],
        [['tracking_mapping' => 'no mapping at all'], 'no "="'],
        [['tracking_mapping' => '9x = id'], 'parameter name "9x" is not valid'],
        [['tracking_mapping' => 'label = "has <b> in it"'], 'fixed text is not valid'],
        [['tracking_mapping' => "a = id\na = value"], 'names a parameter twice (a)'],
        [['tracking_mapping' => implode("\n", array_map(function ($i) {
            return 'p' . $i . ' = id';
        }, range(1, 21)))], 'at most 20'],
        [['price_schilder_min' => 0], 'above 0'],
        [['price_schilder_min' => 25], 'would be above price_schilder_max'],
        [['retention_days' => 400], '1 to 365'],
        [['brand_name' => '<b>IT77</b>'], 'plain text'],
        [['does_not_exist' => 1], 'has no setting "does_not_exist"'],
    ];
    foreach ($refused as $case) {
        err_call('admin', 'set_offerte_settings', ['changes' => $case[0], 'expected_state_hash' => $hash], $case[1]);
        err_call('admin', 'set_offerte_settings', ['changes' => $case[0], 'dry_run' => true], $case[1]);
    }
    $mapping = err_call('admin', 'set_offerte_settings', ['changes' => ['tracking_mapping' => 'stad = town'], 'dry_run' => true]);
    has($mapping->text, implode(', ', array_keys(\OfferteWizard\TrackingPayload::SOURCES)), 'the refusal lists the sources the plugin accepts');
    // A valid change next to a refused one stores nothing either.
    err_call('admin', 'set_offerte_settings', ['changes' => ['show_price' => true, 'ai_key' => 'sk-new-key'], 'expected_state_hash' => $hash], 'never read or written');
    err_call('admin', 'set_offerte_settings', ['changes' => ['show_price' => true], 'expected_state_hash' => $hash, 'force' => true], 'Unknown argument "force"');
    err_call('admin', 'set_offerte_settings', ['changes' => [], 'expected_state_hash' => $hash], 'at least one setting');
    err_call('admin', 'set_offerte_settings', ['changes' => ['show_price' => true], 'expected_state_hash' => $hash, 'dry_run' => 'yes'], 'must be true or false');
    // The preview validates a proposed configuration the same way.
    err_call('admin', 'get_offerte_tracking_preview', ['changes' => ['tracking_mapping' => 'stad = town']], '"town" is not a source');
    err_call('admin', 'get_offerte_tracking_preview', ['changes' => ['tracking_event' => 'bad name']], 'event name');
    err_call('admin', 'get_offerte_tracking_preview', ['changes' => ['ai_key' => 'x']], 'never read or written');
    err_call('admin', 'restore_offerte_settings', ['index' => 0, 'dry_run' => true], 'No snapshot 0');
    eq($stored, it77_option(), 'no refusal changed the option');
    eq(IT77_KEY, it77_option()['ai_key']);
    eq(false, get_option('divi5_mcp_offerte_snapshots', false), 'no refusal left a snapshot');
    it77_reset();
});

it77('offerte.tracking_gforms_and_personal_data_guard', function () {
    it77_reset();
    // The plugin's defaults have the personal-data switch on: switching tracking on would start sending names.
    $dry = ok_call('admin', 'set_offerte_settings', ['changes' => ['tracking' => 'datalayer'], 'dry_run' => true])->data;
    eq(['confirm_personal_data'], array_keys($dry['needs_confirmation']));
    has($dry['needs_confirmation']['confirm_personal_data'], 'customer_name, customer_mail, customer_tel');
    has(implode(' ', $dry['warnings']), 'PERSONAL DATA');
    has(implode(' ', $dry['warnings']), 'Tracking goes on');
    has($dry['next_step'], 'confirm_personal_data: true');
    $hash = $dry['state_hash'];
    $refused = err_call('admin', 'set_offerte_settings', ['changes' => ['tracking' => 'datalayer'], 'expected_state_hash' => $hash], 'confirm_personal_data: true');
    has($refused->text, 'nothing was changed');
    err_call('admin', 'set_offerte_settings', ['changes' => ['tracking' => 'datalayer'], 'expected_state_hash' => $hash, 'confirm_personal_data' => 'yes'], 'must be true or false');
    err_call('admin', 'set_offerte_settings', ['changes' => ['tracking' => 'datalayer'], 'expected_state_hash' => $hash, 'confirm_personal_data' => false], 'confirm_personal_data: true');
    eq('uit', it77_option()['tracking'], 'tracking stayed off');

    // Without personal data no confirmation is needed.
    $quiet = it77_set(['tracking' => 'datalayer', 'tracking_pii' => false]);
    eq(true, $quiet['verified']);
    eq([], $quiet['needs_confirmation']);
    eq(['datalayer', 0], [it77_option()['tracking'], it77_option()['tracking_pii']]);
    $preview = ok_call('admin', 'get_offerte_tracking_preview')->data;
    eq([], $preview['personal_parameters']);
    eq(['customer_id' => '123', 'customer_value' => 4484, 'customer_valuta' => 'EUR'], array_map(function ($v) {
        return is_float($v) ? (int) $v : $v;
    }, $preview['parameters']));

    // Switching the switch on now starts sending: refused without the argument, stored with it.
    err_call('admin', 'set_offerte_settings', ['changes' => ['tracking_pii' => true], 'expected_state_hash' => it77_read()['state_hash']], 'confirm_personal_data: true');
    $full = it77_set([
        'tracking' => 'datalayer', 'tracking_event' => 'gforms_submission', 'tracking_payload' => 'gforms', 'tracking_event_extra' => '',
        'tracking_datalayer_name' => 'dataLayer', 'tracking_pii' => true, 'tracking_currency' => 'EUR', 'tracking_container_id' => '', 'tracking_load_container' => false,
    ], ['confirm_personal_data' => true]);
    eq(true, $full['verified']);
    eq(['tracking_pii'], array_keys($full['will_change']));
    has(implode(' ', $full['warnings']), 'customer_name, customer_mail, customer_tel');
    $now = it77_option();
    eq(['datalayer', 'gforms_submission', 'gforms', '', 'dataLayer', 1, 'EUR', '', 0], [$now['tracking'], $now['tracking_event'], $now['tracking_payload'], $now['tracking_event_extra'], $now['tracking_datalayer_name'], $now['tracking_pii'], $now['tracking_currency'], $now['tracking_container_id'], $now['tracking_load_container']]);
    $read = it77_read();
    eq(true, $read['tracking_now']['sends_an_event']);
    eq(['customer_name', 'customer_mail', 'customer_tel'], $read['tracking_now']['personal_parameters']);

    // The preview is the plugin's own payload for a sample request.
    $preview = ok_call('admin', 'get_offerte_tracking_preview')->data;
    eq('the current settings', $preview['previewing']);
    eq(true, $preview['sends_an_event']);
    eq(1, count($preview['calls']));
    eq('window.dataLayer.push', $preview['calls'][0]['call']);
    $args = $preview['calls'][0]['arguments'];
    eq('gforms_submission', $args['event']);
    eq(['customer_name' => 'Jan Jansen', 'customer_mail' => 'jan.jansen@example.com', 'customer_tel' => '0612345678', 'customer_id' => '123'], array_intersect_key($args, ['customer_name' => 1, 'customer_mail' => 1, 'customer_tel' => 1, 'customer_id' => 1]));
    eq(4484.0, (float) $args['customer_value'], 'the middle of the price ranges for 80 + 40 m2 with painting at the default prices');
    eq('EUR', $args['customer_valuta']);
    eq(['customer_name', 'customer_mail', 'customer_tel'], $preview['personal_parameters']);
    has($preview['personal_data'], 'PERSONAL DATA');
    ok(!isset($preview['parameters_without_price']['customer_value']) && !isset($preview['parameters_without_price']['customer_valuta']), 'no value or currency without a price');
    eq('123', $preview['parameters_without_price']['customer_id']);
    eq(null, $preview['loads_container_itself']);
    // It equals what the plugin builds itself for the same request.
    $sample = \Divi5Mcp\Offerte\PreviewRules::sample();
    wp_cache_flush();
    $settings = \OfferteWizard\Settings::get();
    $sample['pricing'] = \OfferteWizard\Pricing::compute(80.0, 40.0, true, $settings);
    eq(json_decode((string) json_encode(\OfferteWizard\TrackingPayload::build($sample, 123, $settings)), true), $preview['parameters']);

    // Personal data that is already sent needs no new confirmation for another tracking change.
    $more = it77_set(['tracking_event_extra' => 'ow_lead']);
    eq(true, $more['verified']);
    eq(2, count(ok_call('admin', 'get_offerte_tracking_preview')->data['calls']));
    // gtag plus personal data is warned about loudly.
    $gtag = ok_call('admin', 'set_offerte_settings', ['changes' => ['tracking' => 'gtag'], 'dry_run' => true])->data;
    has(implode(' ', $gtag['warnings']), 'does not allow names');
    it77_reset();
});

it77('offerte.tracking_ga4', function () {
    it77_reset();
    $changes = [
        'tracking' => 'gtag', 'tracking_event' => 'generate_lead', 'tracking_payload' => 'ga4', 'tracking_event_extra' => 'ow_lead',
        'tracking_datalayer_name' => 'owLayer', 'tracking_pii' => true, 'tracking_currency' => 'usd', 'tracking_container_id' => 'gtm-itest77', 'tracking_load_container' => true,
    ];
    // Proposed, not saved: the preview shows it first.
    $proposed = ok_call('admin', 'get_offerte_tracking_preview', ['changes' => $changes])->data;
    has($proposed['previewing'], 'proposed changes');
    eq('uit', it77_option()['tracking'], 'the preview saved nothing');
    eq([], $proposed['needs_confirmation'],'the GA4 lead never carries personal data, whatever the switch says');
    eq([], $proposed['personal_parameters']);

    $done = it77_set($changes);
    eq(true, $done['verified'], it_show($done['failed']));
    eq('USD', $done['stored']['tracking_currency']['stored']);
    eq(IT77_GTM, $done['stored']['tracking_container_id']['stored']);
    has(implode(' ', $done['warnings']), 'Only use a container ID the owner gave you');
    has(implode(' ', $done['warnings']), 'must match the container snippet');
    $now = it77_option();
    eq(['gtag', 'generate_lead', 'ga4', 'ow_lead', 'owLayer', 1, 'USD', IT77_GTM, 1], [$now['tracking'], $now['tracking_event'], $now['tracking_payload'], $now['tracking_event_extra'], $now['tracking_datalayer_name'], $now['tracking_pii'], $now['tracking_currency'], $now['tracking_container_id'], $now['tracking_load_container']]);

    $preview = ok_call('admin', 'get_offerte_tracking_preview')->data;
    eq($proposed['calls'], $preview['calls'], 'the proposal previewed exactly what is now stored');
    eq(['window.owLayer.push', 'gtag (only when a gtag function exists on the page)', 'window.owLayer.push', 'gtag (only when a gtag function exists on the page)'], array_column($preview['calls'], 'call'));
    eq('generate_lead', $preview['calls'][0]['arguments']['event']);
    eq(['event', 'generate_lead'], array_slice($preview['calls'][1]['arguments'], 0, 2));
    eq('ow_lead', $preview['calls'][2]['arguments']['event']);
    eq(['form_id', 'form_name', 'request_id', 'value', 'currency'], array_keys($preview['parameters']));
    eq(['offerte-wizard', 'Offerte aanvraag', '123', 4484.0, 'USD'], [$preview['parameters']['form_id'], $preview['parameters']['form_name'], $preview['parameters']['request_id'], (float) $preview['parameters']['value'], $preview['parameters']['currency']]);
    eq(['form_id', 'form_name', 'request_id'], array_keys($preview['parameters_without_price']));
    eq([], $preview['personal_parameters']);
    eq('The event carries no personal data.', $preview['personal_data']);
    eq(IT77_GTM, $preview['loads_container_itself']);
    eq(true, $preview['configuration']['tracking_load_container']);
    // The plugin hands the same to the browser: its own config endpoint names the container to load.
    $config = it_http('GET', '/wp-json/offerte-wizard/v1/config')->json;
    eq(['mode' => 'gtag', 'event' => 'generate_lead', 'extra' => 'ow_lead', 'layer' => 'owLayer', 'container' => IT77_GTM], array_intersect_key($config['tracking'], ['mode' => 1, 'event' => 1, 'extra' => 1, 'layer' => 1, 'container' => 1]));

    // Removing the container while the plugin loads it itself is refused; with the switch off it is stored.
    err_call('admin', 'set_offerte_settings', ['changes' => ['tracking_container_id' => ''], 'expected_state_hash' => it77_read()['state_hash']], 'needs a container');
    $off = it77_set(['tracking_container_id' => '', 'tracking_load_container' => false]);
    eq(true, $off['verified']);
    eq(['', 0], [it77_option()['tracking_container_id'], it77_option()['tracking_load_container']]);
    it77_reset();
});

it77('offerte.tracking_custom_mapping', function () {
    it77_reset();
    $mapping = "form_name = \"Offerte IT77\"\r\nrequest_id   =   id\n\nbedrag = value\nvaluta = currency\nstad = city\nmail=email\ntype = type_woning\ntotaal = m2_totaal";
    $normal = "form_name = \"Offerte IT77\"\nrequest_id = id\nbedrag = value\nvaluta = currency\nstad = city\nmail = email\ntype = type_woning\ntotaal = m2_totaal";
    eq($normal, \OfferteWizard\TrackingPayload::normalizeMapping($mapping), 'the fixture is what the plugin itself makes of it');

    // Check the mapping before saving: with the switch off the personal lines are left out.
    $proposed = ok_call('admin', 'get_offerte_tracking_preview', ['changes' => ['tracking' => 'datalayer', 'tracking_event' => 'offerte_lead', 'tracking_payload' => 'custom', 'tracking_mapping' => $mapping, 'tracking_pii' => false]])->data;
    eq($normal, $proposed['configuration']['tracking_mapping']);
    eq(['form_name', 'request_id', 'bedrag', 'valuta', 'type', 'totaal'], array_keys($proposed['parameters']));
    eq(['Offerte IT77', '123', 4484.0, 'EUR', 'renovatie', 120.0], [$proposed['parameters']['form_name'], $proposed['parameters']['request_id'], (float) $proposed['parameters']['bedrag'], $proposed['parameters']['valuta'], $proposed['parameters']['type'], (float) $proposed['parameters']['totaal']]);
    eq(['form_name', 'request_id', 'type'], array_keys($proposed['parameters_without_price']));
    eq([], $proposed['personal_parameters']);
    eq('offerte_lead', $proposed['calls'][0]['arguments']['event']);
    eq(true, $proposed['sources']['city']['personal_data']);
    eq(\OfferteWizard\TrackingPayload::DEFAULT_MAPPING, it77_option()['tracking_mapping'], 'nothing was saved');

    $done = it77_set(['tracking' => 'datalayer', 'tracking_event' => 'offerte_lead', 'tracking_payload' => 'custom', 'tracking_mapping' => $mapping, 'tracking_pii' => false, 'tracking_currency' => 'EUR']);
    eq(true, $done['verified'], it_show($done['failed']));
    eq(['asked' => $normal, 'stored' => $normal, 'verified' => true], $done['stored']['tracking_mapping']);
    $now = it77_option();
    eq(['datalayer', 'offerte_lead', 'custom', $normal, 0], [$now['tracking'], $now['tracking_event'], $now['tracking_payload'], $now['tracking_mapping'], $now['tracking_pii']]);
    eq($proposed['parameters'], ok_call('admin', 'get_offerte_tracking_preview')->data['parameters']);

    // With the switch on the mapped personal sources are sent: that needs the confirmation.
    $dry = ok_call('admin', 'set_offerte_settings', ['changes' => ['tracking_pii' => true], 'dry_run' => true])->data;
    has($dry['needs_confirmation']['confirm_personal_data'], 'stad, mail');
    err_call('admin', 'set_offerte_settings', ['changes' => ['tracking_pii' => true], 'expected_state_hash' => $dry['state_hash']], 'confirm_personal_data: true');
    $on = it77_set(['tracking_pii' => true], ['confirm_personal_data' => true]);
    eq(true, $on['verified']);
    $preview = ok_call('admin', 'get_offerte_tracking_preview')->data;
    eq(['stad', 'mail'], $preview['personal_parameters']);
    eq(['Utrecht', 'jan.jansen@example.com'], [$preview['parameters']['stad'], $preview['parameters']['mail']]);
    eq(['form_name', 'request_id', 'bedrag', 'valuta', 'stad', 'mail', 'type', 'totaal'], array_keys($preview['parameters']));

    // A mapping without personal sources needs no confirmation even with the switch on.
    $plain = it77_set(['tracking_mapping' => "request_id = id\nbron = \"wizard\""]);
    eq(true, $plain['verified']);
    eq(['request_id' => '123', 'bron' => 'wizard'], ok_call('admin', 'get_offerte_tracking_preview')->data['parameters']);
    eq([], it77_read()['tracking_now']['personal_parameters']);
    // Adding a personal line later asks again.
    err_call('admin', 'set_offerte_settings', ['changes' => ['tracking_mapping' => "request_id = id\ntel = phone"], 'expected_state_hash' => it77_read()['state_hash']], 'confirm_personal_data: true');
    it77_reset();
});

it77('offerte.recipient_guard', function () {
    it77_reset();
    $admin = (string) get_option('admin_email');
    $hash = it77_read()['state_hash'];
    $new = 'sales@elsewhere.test';
    $e = err_call('admin', 'set_offerte_settings', ['changes' => ['recipient' => $new], 'expected_state_hash' => $hash], 'set_offerte_recipient');
    has($e->text, $new);
    has($e->text, 'nothing was changed');
    err_call('admin', 'set_offerte_settings', ['changes' => ['recipient' => $new], 'dry_run' => true], 'set_offerte_recipient');
    err_call('admin', 'set_offerte_settings', ['changes' => ['recipient' => 'not an address'], 'dry_run' => true], 'one e-mail address');
    eq('', it77_option()['recipient']);

    // The WordPress admin address needs no confirmation: the plugin already mails there when the setting is empty.
    $toAdmin = it77_set(['recipient' => $admin]);
    eq(true, $toAdmin['verified']);
    eq($admin, it77_option()['recipient']);

    // The dangerous twin: a preview first, then the code.
    $hash = it77_read()['state_hash'];
    err_call('admin', 'set_offerte_recipient', ['recipient' => $admin, 'expected_state_hash' => $hash], 'nothing to do');
    err_call('admin', 'set_offerte_recipient', ['recipient' => '', 'expected_state_hash' => $hash], 'not a new recipient');
    err_call('admin', 'set_offerte_recipient', ['recipient' => 'nope', 'expected_state_hash' => $hash], 'one e-mail address');
    err_call('admin', 'set_offerte_recipient', ['recipient' => $new, 'expected_state_hash' => 'deadbeefdeadbeef'], 'changed since you read them');
    $args = ['recipient' => $new, 'expected_state_hash' => $hash];
    [$first, $second] = it24_confirm('admin', 'set_offerte_recipient', $args);
    has($first->data['preview']['summary'], $new);
    has($first->data['preview']['summary'], $admin);
    has($first->data['preview']['summary'], 'phone number');
    eq($new, $first->data['preview']['new_recipient']);
    ok(!$second->isError, 'the confirmed call succeeds: ' . $second->text);
    eq(true, $second->data['verified']);
    eq($new, $second->data['new_recipient']);
    eq($new, it77_option()['recipient']);
    // A code is bound to its arguments.
    $preview = ok_call('admin', 'set_offerte_recipient', ['recipient' => 'other@elsewhere.test', 'expected_state_hash' => it77_read()['state_hash']])->data;
    err_call('admin', 'set_offerte_recipient', ['recipient' => 'third@elsewhere.test', 'expected_state_hash' => it77_read()['state_hash'], 'confirmation_code' => $preview['confirmation_code']], 'arguments differ');
    eq($new, it77_option()['recipient']);

    // Emptying it again is allowed; a restore does not bring the confirmed address back by itself.
    $empty = it77_set(['recipient' => '']);
    eq(true, $empty['verified']);
    $restore = ok_call('admin', 'restore_offerte_settings', ['index' => 0, 'expected_state_hash' => it77_read()['state_hash']])->data;
    has($restore['note'], 'Nothing to do');
    has(implode(' ', $restore['not_restored']), 'set_offerte_recipient');
    eq('', it77_option()['recipient']);
    it77_reset();
});

it77('offerte.snapshot_and_restore', function () {
    it77_reset(['ai_key' => IT77_KEY]);
    $start = it77_option();
    it77_set(['brand_name' => 'IT77 one', 'show_price' => true, 'retention_days' => 200]);
    $second = it77_option();
    // A shorter retention deletes files at the next clean-up: its own confirmation.
    $dry = ok_call('admin', 'set_offerte_settings', ['changes' => ['retention_days' => 30], 'dry_run' => true])->data;
    eq(['confirm_shorter_retention'], array_keys($dry['needs_confirmation']));
    has(implode(' ', $dry['warnings']), 'retention_days 200 -> 30');
    err_call('admin', 'set_offerte_settings', ['changes' => ['retention_days' => 30], 'expected_state_hash' => $dry['state_hash']], 'confirm_shorter_retention: true');
    it77_set(['retention_days' => 30, 'brand_name' => 'IT77 two', 'tracking' => 'datalayer', 'tracking_payload' => 'ga4', 'tracking_event' => 'generate_lead'], ['confirm_shorter_retention' => true]);
    eq(30, it77_option()['retention_days']);

    $read = it77_read();
    eq(2, count($read['snapshots']));
    eq(['index' => 0, 'user_login' => 'admin', 'source' => 'set_offerte_settings'], array_intersect_key($read['snapshots'][0], ['index' => 1, 'user_login' => 1, 'source' => 1]));

    // Back to the state before the last change.
    $dry = ok_call('admin', 'restore_offerte_settings', ['index' => 0, 'dry_run' => true])->data;
    eq(['brand_name', 'retention_days', 'tracking', 'tracking_event', 'tracking_payload'], array_keys($dry['will_change']));
    eq(['from' => 'IT77 two', 'to' => 'IT77 one'], $dry['will_change']['brand_name']);
    eq(30, it77_option()['retention_days'], 'the dry run restored nothing');
    err_call('admin', 'restore_offerte_settings', ['index' => 0], 'Pass expected_state_hash');
    $back = ok_call('admin', 'restore_offerte_settings', ['index' => 0, 'expected_state_hash' => $read['state_hash']])->data;
    eq(true, $back['verified'], it_show($back['failed']));
    eq(0, $back['restoring_index']);
    eq($second, it77_option(), 'the option is exactly what it was before the last change');
    eq(IT77_KEY, it77_option()['ai_key']);
    eq(3, count(it77_read()['snapshots']), 'the state before the restore became a snapshot');

    // The oldest snapshot is the starting point.
    $first = ok_call('admin', 'restore_offerte_settings', ['index' => 2, 'expected_state_hash' => it77_read()['state_hash'], 'confirm_shorter_retention' => true])->data;
    eq(true, $first['verified']);
    eq($start, it77_option());
    // Restoring a state that sends personal data needs the same confirmation as setting it.
    it77_set(['tracking' => 'datalayer'], ['confirm_personal_data' => true]);
    it77_set(['tracking' => 'uit']);
    $personal = ok_call('admin', 'restore_offerte_settings', ['index' => 0, 'dry_run' => true])->data;
    eq(['confirm_personal_data'], array_keys($personal['needs_confirmation']));
    err_call('admin', 'restore_offerte_settings', ['index' => 0, 'expected_state_hash' => $personal['state_hash']], 'confirm_personal_data: true');
    eq('uit', it77_option()['tracking']);
    err_call('admin', 'restore_offerte_settings', ['index' => 99, 'dry_run' => true], 'No snapshot 99');
    err_call('admin', 'restore_offerte_settings', ['index' => '0', 'dry_run' => true], 'must be a snapshot number');
    $snapshots = json_encode(get_option('divi5_mcp_offerte_snapshots'));
    lacks($snapshots, IT77_KEY, 'snapshots never hold the API key');
    it77_reset();
});

it77('offerte.container_loaded_twice_warning', function () {
    if (!it77_gtm4wp()) {
        echo "         (info) GTM4WP is not installed in this run: the second-loader warning was not exercised\n";
        return;
    }
    it77_reset();
    wp_cache_flush();
    delete_option('gtm4wp-options');
    delete_option('divi5_mcp_gtm4wp_snapshots');
    $gtm = ok_call('admin', 'get_gtm_settings')->data;
    ok_call('admin', 'set_gtm_settings', ['containers' => [['id' => IT77_GTM]], 'expected_state_hash' => $gtm['state_hash']]);
    try {
        $same = ok_call('admin', 'set_offerte_settings', ['changes' => ['tracking' => 'datalayer', 'tracking_pii' => false, 'tracking_container_id' => IT77_GTM, 'tracking_load_container' => true], 'dry_run' => true])->data;
        has(implode(' ', $same['warnings']), 'Container ' . IT77_GTM . ' is already loaded by GTM4WP');
        has(implode(' ', $same['warnings']), 'Leave tracking_load_container off');
        $preview = ok_call('admin', 'get_offerte_tracking_preview', ['changes' => ['tracking' => 'datalayer', 'tracking_pii' => false, 'tracking_container_id' => IT77_GTM, 'tracking_load_container' => true]])->data;
        has(implode(' ', $preview['warnings']), 'already loaded by GTM4WP');
        // Another container, or the same one without the plugin loading it itself: no such warning.
        $other = ok_call('admin', 'set_offerte_settings', ['changes' => ['tracking' => 'datalayer', 'tracking_pii' => false, 'tracking_container_id' => 'GTM-OTHER77', 'tracking_load_container' => true], 'dry_run' => true])->data;
        lacks(implode(' ', $other['warnings']), 'already loaded');
        $noLoad = ok_call('admin', 'set_offerte_settings', ['changes' => ['tracking' => 'datalayer', 'tracking_pii' => false, 'tracking_container_id' => IT77_GTM], 'dry_run' => true])->data;
        lacks(implode(' ', $noLoad['warnings']), 'already loaded');
        // Stored like that, the audit reports it.
        it77_set(['tracking' => 'datalayer', 'tracking_pii' => false, 'tracking_container_id' => IT77_GTM, 'tracking_load_container' => true]);
        $audit = ok_call('admin', 'audit_offerte')->data;
        in_list('container_loaded_twice', array_column($audit['findings'], 'id'));
        foreach ($audit['findings'] as $finding) {
            if ($finding['id'] === 'container_loaded_twice') {
                has($finding['what'], 'GTM4WP');
                eq('set_offerte_settings', $finding['tool']);
            }
        }
    } finally {
        wp_cache_flush();
        delete_option('gtm4wp-options');
        delete_option('divi5_mcp_gtm4wp_snapshots');
        it77_reset();
    }
});
