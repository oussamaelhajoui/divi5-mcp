<?php
// Gravity Forms and its Google Analytics Add-On (GravityFormsTools, groups "forms" and "form_entries"). Both are paid
// plugins that cannot be installed here: mu-plugins/fake-gravityforms.php stands in for the documented GFAPI calls
// while the option it_fake_gf is "on". NOTHING in this file runs against the real plugins. With the option off the
// scenarios check the "plugin absent" answers.

const IT45_OPTIONS = [
    'it_fake_gf', 'it_fake_gf_ga', 'it_fake_gf_akismet', 'it_gf_forms', 'it_gf_entries', 'it_gf_feeds', 'it_gf_seq',
    'divi5_mcp_gf_form_snapshots', 'divi5_mcp_gf_settings_snapshots', 'divi5_mcp_gf_feed_snapshots',
    'gravityformsaddon_gravityformsgoogleanalytics_settings', 'gravityformsaddon_gravityformsrecaptcha_settings',
    'rg_gforms_key', 'rg_gforms_captcha_public_key', 'rg_gforms_captcha_private_key', 'rg_gforms_currency', 'rg_gforms_disable_css',
    'rg_gforms_default_theme', 'rg_gforms_enable_html5', 'gform_enable_noconflict', 'gform_enable_toolbar_menu', 'gform_enable_logging',
    'gform_enable_background_updates', 'rg_gforms_dataCollection', 'rg_gforms_enable_akismet',
];

function it45_reset(): void
{
    global $wpdb;
    it24_fresh();
    foreach (IT45_OPTIONS as $option) {
        delete_option($option);
    }
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}gf_form_view");
    it24_fresh();
}

function it45_on(bool $analytics = false): void
{
    it45_reset();
    update_option('it_fake_gf', 'on');
    if ($analytics) {
        update_option('it_fake_gf_ga', 'on');
    }
}

/** A stored option as the web server wrote it. */
function it45_opt(string $name)
{
    it24_fresh();
    return get_option($name, []);
}

/** Stores an entry the way a submission would (the fake keeps entries in an option). */
function it45_entry(int $formId, array $values, string $status = 'active', string $date = ''): int
{
    $entries = it45_opt('it_gf_entries');
    $seq = it45_opt('it_gf_seq');
    $seq['entry'] = (int) ($seq['entry'] ?? 0) + 1;
    $id = $seq['entry'];
    $entries[$id] = [
        'id' => (string) $id, 'form_id' => (string) $formId, 'date_created' => $date !== '' ? $date : gmdate('Y-m-d H:i:s'), 'status' => $status,
        'ip' => '203.0.113.77', 'user_agent' => 'Mozilla/5.0 (IT45 agent)', 'created_by' => '1', 'source_url' => 'http://localhost:8089/contact/?utm=it45secret',
    ] + $values;
    update_option('it_gf_entries', $entries, false);
    update_option('it_gf_seq', $seq, false);
    return $id;
}

function it45_form(array $extraFields = []): array
{
    return [
        'settings' => ['title' => 'IT45 Contact', 'button_text' => 'Send'],
        'fields' => array_merge([
            ['type' => 'name', 'label' => 'Name', 'required' => true],
            ['type' => 'email', 'label' => 'E-mail', 'required' => true],
            ['type' => 'select', 'label' => 'Topic', 'choices' => ['Sales', 'Support']],
            ['type' => 'textarea', 'label' => 'Message'],
        ], $extraFields),
    ];
}

function it45_hash(int $formId): string
{
    return (string) ok_call('admin', 'get_form', ['form_id' => $formId])->data['form_hash'];
}

// ---------------------------------------------------------------------------------------------- plugin absent

scenario('gravityforms_absent.tools_explain', function () {
    it45_reset();
    $admin = tool_names('admin');
    foreach (['list_forms', 'get_form', 'create_form', 'update_form', 'restore_form', 'delete_form_fields', 'set_form_notification', 'set_form_notification_new_recipient', 'set_form_confirmation', 'set_form_active', 'get_form_entries_summary', 'get_gravityforms_settings', 'set_gravityforms_settings', 'restore_gravityforms_settings', 'get_form_analytics', 'set_form_analytics_feed', 'restore_form_analytics_feeds', 'audit_forms'] as $tool) {
        in_list($tool, $admin, 'listed although Gravity Forms is absent');
    }
    not_in_list('get_form_entries', $admin, 'the form_entries group is off by default');
    $editor = tool_names('editor');
    in_list('list_forms', $editor);
    foreach (['get_form', 'create_form', 'audit_forms', 'get_form_entries_summary', 'get_form_analytics'] as $tool) {
        not_in_list($tool, $editor, $tool . ' needs manage_options');
    }

    foreach (['list_forms' => [], 'get_form' => ['form_id' => 1], 'get_form_entries_summary' => [], 'get_gravityforms_settings' => [], 'get_form_analytics' => [], 'audit_forms' => []] as $tool => $args) {
        $out = ok_call('admin', $tool, $args)->data;
        eq(false, $out['active'], $tool);
        has($out['note'], 'Gravity Forms is not active on this site', $tool);
    }
    has(ok_call('admin', 'list_forms')->data['note'], 'get_design_example {"kind": "contact_form"}', 'the Divi contact form is offered instead');
    $refused = [
        'create_form' => ['form' => it45_form()],
        'update_form' => ['form_id' => 1, 'form' => ['settings' => ['title' => 'x']], 'dry_run' => true],
        'restore_form' => ['form_id' => 1, 'index' => 0],
        'set_form_notification' => ['form_id' => 1, 'notification' => ['name' => 'x'], 'dry_run' => true],
        'set_form_confirmation' => ['form_id' => 1, 'confirmation' => ['name' => 'x'], 'dry_run' => true],
        'set_form_active' => ['form_id' => 1, 'active' => false],
        'set_gravityforms_settings' => ['changes' => ['html5' => true], 'dry_run' => true],
        'restore_gravityforms_settings' => ['index' => 0],
        'set_form_analytics_feed' => ['form_id' => 1, 'feed' => ['name' => 'x'], 'dry_run' => true],
        'restore_form_analytics_feeds' => ['form_id' => 1, 'index' => 0],
        'delete_form_fields' => ['form_id' => 1, 'field_ids' => [1], 'delete_field_data' => true, 'expected_form_hash' => 'x'],
        'set_form_notification_new_recipient' => ['form_id' => 1, 'notification' => ['name' => 'x'], 'expected_form_hash' => 'x'],
    ];
    foreach ($refused as $tool => $args) {
        err_call('admin', $tool, $args, 'Gravity Forms is not active on this site');
    }
    err_call('admin', 'get_form_entries', ['form_id' => 1], 'tool group "form_entries" is switched off');

    $guide = ok_call('admin', 'get_authoring_guide', ['topic' => 'forms'])->text;
    has($guide, 'Divi contact form module');
    has($guide, 'set_form_notification_new_recipient');
    has(ok_call('admin', 'get_authoring_guide')->text, '- forms: Forms (Gravity Forms)');
});

// ---------------------------------------------------------------------------------------------- forms

scenario('gravityforms.create_get_update_restore', function () {
    it45_on();
    try {
        $list = ok_call('admin', 'list_forms')->data;
        eq(true, $list['active']);
        eq('3.2.3.1', $list['version']);
        eq([], $list['forms']);

        // dry run creates nothing
        $dry = ok_call('admin', 'create_form', ['form' => it45_form(), 'dry_run' => true])->data;
        eq(true, $dry['dry_run']);
        eq('IT45 Contact', $dry['would_create']['settings']['title']);
        eq([], it45_opt('it_gf_forms'), 'dry run stored nothing');

        $created = ok_call('admin', 'create_form', ['form' => it45_form()])->data;
        $id = (int) $created['form_id'];
        ok($id > 0, 'a form id');
        eq('[gravityform id="' . $id . '" title="false" description="false" ajax="true"]', $created['embed']['shortcode']);
        has($created['embed']['block'], 'wp:gravityforms/form {"formId":"' . $id . '"');
        has($created['embed']['in_divi_5'], 'divi/code');
        eq([1, 2, 3, 4], array_column($created['form']['fields'], 'id'));
        eq(1, count($created['form']['notifications']), 'a notification to the admin by default');
        eq(['type' => 'admin'], $created['form']['notifications'][0]['to']);
        eq(true, $created['form']['confirmations'][0]['default']);

        // what the plugin stored
        $stored = it45_opt('it_gf_forms')[$id];
        eq('IT45 Contact', $stored['title']);
        eq(['type' => 'text', 'text' => 'Send', 'imageUrl' => ''], $stored['button']);
        eq(true, $stored['enableHoneypot']);
        eq('{admin_email}', array_values($stored['notifications'])[0]['to']);
        eq(['1.3', '1.4', '1.6', '1.8'], array_column($stored['fields'][0]['inputs'], 'id'));

        $form = ok_call('admin', 'get_form', ['form_id' => $id])->data;
        eq('name', $form['fields'][0]['type']);
        eq(true, $form['fields'][0]['required']);
        eq([['text' => 'Sales'], ['text' => 'Support']], $form['fields'][2]['choices']);
        eq(true, $form['settings']['honeypot']);
        eq(1, $form['pages']);
        eq(0, $form['entries']);
        eq([], $form['embedded_in']);
        eq([], $form['snapshots']);
        eq(16, strlen($form['form_hash']));
        err_call('admin', 'create_form', ['form' => it45_form()], 'already exists');
        err_call('admin', 'get_form', ['form_id' => 999], 'does not exist');
        err_call('admin', 'get_form', ['form_id' => 'one'], 'must be the ID of a form');

        // update: dry run, hash guard, then the change
        $change = ['settings' => ['title' => 'IT45 Contact 2', 'limit_entries' => ['enabled' => true, 'count' => 100, 'period' => 'month']], 'fields' => [
            ['id' => 1],
            ['id' => 2, 'label' => 'Your e-mail'],
            ['type' => 'phone', 'label' => 'Phone'],
            ['id' => 3, 'choices' => ['Sales', 'Support', 'Other']],
            ['id' => 4, 'conditional_logic' => ['action' => 'show', 'match' => 'all', 'rules' => [['field_id' => 3, 'operator' => 'is', 'value' => 'Other']]]],
        ]];
        $plan = ok_call('admin', 'update_form', ['form_id' => $id, 'form' => $change, 'dry_run' => true])->data;
        eq([5], $plan['fields_added']);
        eq([2, 3, 4], $plan['fields_changed']);
        eq([], $plan['fields_removed']);
        eq(['title', 'limit_entries'], $plan['settings_changed']);
        eq($form['form_hash'], it45_hash($id), 'the dry run changed nothing');
        err_call('admin', 'update_form', ['form_id' => $id, 'form' => $change], 'expected_form_hash');
        err_call('admin', 'update_form', ['form_id' => $id, 'form' => $change, 'expected_form_hash' => 'stale00000000000'], 'changed since you read it');

        $done = ok_call('admin', 'update_form', ['form_id' => $id, 'form' => $change, 'expected_form_hash' => $form['form_hash']])->data;
        eq(true, $done['verified']);
        ok($done['form_hash'] !== $form['form_hash'], 'a new hash');
        $after = ok_call('admin', 'get_form', ['form_id' => $id])->data;
        eq($done['form_hash'], $after['form_hash']);
        eq([1, 2, 5, 3, 4], array_column($after['fields'], 'id'), 'ids are stable, the new field got id 5');
        eq('Your e-mail', $after['fields'][1]['label']);
        eq('IT45 Contact 2', $after['settings']['title']);
        eq(['enabled' => true, 'count' => 100, 'period' => 'month', 'message' => ''], $after['settings']['limit_entries']);
        eq(3, $after['fields'][4]['conditional_logic']['rules'][0]['field_id']);
        eq(1, count($after['snapshots']));
        eq('update_form', $after['snapshots'][0]['source']);
        eq(1, count($after['notifications']), 'update_form leaves notifications alone');

        // nothing to do
        has(ok_call('admin', 'update_form', ['form_id' => $id, 'form' => ['settings' => ['title' => 'IT45 Contact 2']], 'expected_form_hash' => $after['form_hash']])->data['note'], 'Nothing to do');

        // restore
        $back = ok_call('admin', 'restore_form', ['form_id' => $id, 'index' => 0, 'dry_run' => true])->data;
        eq([5], $back['fields_going_away']);
        err_call('admin', 'restore_form', ['form_id' => $id, 'index' => 0], 'expected_form_hash');
        err_call('admin', 'restore_form', ['form_id' => $id, 'index' => 7, 'dry_run' => true], 'snapshot number');
        $restored = ok_call('admin', 'restore_form', ['form_id' => $id, 'index' => 0, 'expected_form_hash' => $after['form_hash']])->data;
        eq(true, $restored['restored']);
        eq($form['form_hash'], $restored['form_hash'], 'byte for byte the form from before the update');
        $again = ok_call('admin', 'get_form', ['form_id' => $id])->data;
        eq([1, 2, 3, 4], array_column($again['fields'], 'id'));
        eq('IT45 Contact', $again['settings']['title']);
        eq(2, count($again['snapshots']), 'the restore kept the state before it');

        // active on/off
        $off = ok_call('admin', 'set_form_active', ['form_id' => $id, 'active' => false])->data;
        eq(false, $off['active']);
        eq(true, $off['verified']);
        eq(false, ok_call('admin', 'list_forms')->data['forms'][0]['active']);
        has(ok_call('admin', 'set_form_active', ['form_id' => $id, 'active' => false])->data['note'], 'Nothing to do');
        err_call('admin', 'set_form_active', ['form_id' => $id, 'active' => 'no'], 'must be true or false');
        eq(true, ok_call('admin', 'set_form_active', ['form_id' => $id, 'active' => true])->data['active']);
        not_in_list('delete_form', tool_names('admin'), 'forms cannot be deleted');
        not_in_list('trash_form', tool_names('admin'));
    } finally {
        it45_reset();
    }
});

scenario('gravityforms.pages_and_field_types', function () {
    it45_on();
    try {
        $fields = [
            ['type' => 'text', 'label' => 'Company', 'placeholder' => 'Your company', 'max_length' => 80],
            ['type' => 'number', 'label' => 'Employees', 'min' => 1, 'max' => 5000],
            ['type' => 'radio', 'label' => 'Plan', 'choices' => [['text' => 'Small', 'value' => 's'], ['text' => 'Large', 'value' => 'l', 'selected' => true]]],
            ['type' => 'checkbox', 'label' => 'Days', 'choices' => ['Mon', 'Tue']],
            ['type' => 'page', 'next_button' => 'Next step'],
            ['type' => 'section', 'label' => 'About you'],
            ['type' => 'phone', 'label' => 'Phone', 'phone_format' => 'international'],
            ['type' => 'website', 'label' => 'Website'],
            ['type' => 'date', 'label' => 'Start', 'date_format' => 'dmy'],
            ['type' => 'time', 'label' => 'Time', 'time_format' => '24'],
            ['type' => 'address', 'label' => 'Address'],
            ['type' => 'fileupload', 'label' => 'Brief', 'allowed_extensions' => 'pdf, docx', 'max_file_size_mb' => 5],
            ['type' => 'hidden', 'label' => 'Source', 'default_value' => '{referer}'],
            ['type' => 'html', 'content' => '<p>We answer <strong>within a day</strong>.</p>'],
            ['type' => 'consent', 'label' => 'Privacy', 'required' => true, 'checkbox_label' => 'I agree.'],
        ];
        $created = ok_call('admin', 'create_form', ['form' => ['settings' => ['title' => 'IT45 Types', 'progress' => 'steps', 'page_names' => ['Company', 'You']], 'fields' => $fields]])->data;
        $id = (int) $created['form_id'];
        eq(2, $created['form']['pages']);
        eq('steps', $created['form']['settings']['progress']);
        eq(['Company', 'You'], $created['form']['settings']['page_names']);
        $stored = it45_opt('it_gf_forms')[$id];
        eq(['type' => 'steps', 'pages' => ['Company', 'You']], $stored['pagination']);
        eq([1, 1, 1, 1, 2, 2, 2, 2, 2, 2, 2, 2, 2, 2, 2], array_column($stored['fields'], 'pageNumber'));
        eq(true, $stored['fields'][2]['enableChoiceValue']);
        eq(['4.1', '4.2'], array_column($stored['fields'][3]['inputs'], 'id'));
        eq(6, count($stored['fields'][10]['inputs']), 'the six address inputs');
        eq('15.1', $stored['fields'][14]['inputs'][0]['id']);
        eq('I agree.', $stored['fields'][14]['checkboxLabel']);
        $read = ok_call('admin', 'get_form', ['form_id' => $id])->data;
        eq(['text' => 'Large', 'value' => 'l', 'selected' => true], $read['fields'][2]['choices'][1]);
        eq('24', $read['fields'][9]['time_format']);
        ok(!isset($read['fields'][13]['required']), 'an html field has no "required"');

        // captcha only when keys are configured
        $hash = $read['form_hash'];
        $keep = array_map(function ($f) {
            return ['id' => $f['id']];
        }, $read['fields']);
        err_call('admin', 'update_form', ['form_id' => $id, 'form' => ['fields' => array_merge($keep, [['type' => 'captcha']])], 'dry_run' => true], 'reCAPTCHA or Turnstile keys');
        update_option('rg_gforms_captcha_public_key', 'it45-site-key');
        update_option('rg_gforms_captcha_private_key', 'it45-private-key-SECRET');
        $with = ok_call('admin', 'update_form', ['form_id' => $id, 'form' => ['fields' => array_merge($keep, [['type' => 'captcha']])], 'expected_form_hash' => $hash])->data;
        eq([16], $with['fields_added']);

        // a field type these tools do not change is shown and kept
        $forms = it45_opt('it_gf_forms');
        $forms[$id]['fields'][] = ['id' => 17, 'type' => 'product', 'label' => 'Shirt', 'basePrice' => '10', 'formId' => $id, 'pageNumber' => 2];
        update_option('it_gf_forms', $forms, false);
        $read = ok_call('admin', 'get_form', ['form_id' => $id])->data;
        eq(['product'], $read['unsupported_field_types']);
        eq(false, $read['fields'][16]['supported']);
        $keep = array_map(function ($f) {
            return ['id' => $f['id']];
        }, $read['fields']);
        $keep[16]['label'] = 'Trousers';
        err_call('admin', 'update_form', ['form_id' => $id, 'form' => ['fields' => $keep], 'dry_run' => true], 'which these tools do not change');
        unset($keep[16]['label']);
        $keep[0]['label'] = 'Organisation';
        ok_call('admin', 'update_form', ['form_id' => $id, 'form' => ['fields' => $keep], 'expected_form_hash' => $read['form_hash']]);
        $stored = it45_opt('it_gf_forms')[$id];
        eq('10', $stored['fields'][16]['basePrice'], 'the product field is untouched');
        eq('Organisation', $stored['fields'][0]['label']);
    } finally {
        it45_reset();
    }
});

scenario('gravityforms.refusals_and_delete_fields', function () {
    it45_on();
    try {
        $id = (int) ok_call('admin', 'create_form', ['form' => it45_form()])->data['form_id'];
        $hash = it45_hash($id);
        $keep = [['id' => 1], ['id' => 2], ['id' => 3], ['id' => 4]];

        err_call('admin', 'update_form', ['form_id' => $id, 'form' => ['fields' => [['id' => 1, 'type' => 'text'], ['id' => 2], ['id' => 3], ['id' => 4]]], 'dry_run' => true], 'cannot change because entries depend on it');
        err_call('admin', 'update_form', ['form_id' => $id, 'form' => ['fields' => array_merge($keep, [['id' => 9]])], 'dry_run' => true], 'does not exist in this form');
        err_call('admin', 'update_form', ['form_id' => $id, 'form' => ['fields' => array_merge($keep, [['type' => 'signature', 'label' => 'Sign']])], 'dry_run' => true], 'is not supported');
        err_call('admin', 'update_form', ['form_id' => $id, 'form' => ['notifications' => []], 'dry_run' => true], 'set_form_notification');
        err_call('admin', 'update_form', ['form_id' => $id, 'form' => [], 'dry_run' => true], 'Nothing to change');
        err_call('admin', 'update_form', ['form_id' => $id, 'form' => ['settings' => ['honeypot' => 'off']], 'dry_run' => true], 'must be true or false');
        err_call('admin', 'update_form', ['form_id' => $id, 'form' => ['settings' => ['title' => 'x']], 'dry_run' => 'yes'], 'must be true or false');
        err_call('admin', 'update_form', ['form_id' => $id, 'form' => ['settings' => ['title' => 'x']], 'force' => true], 'Unknown argument');
        err_call('editor', 'update_form', ['form_id' => $id, 'form' => ['settings' => ['title' => 'x']], 'dry_run' => true], 'manage_options');

        // Without entries a field may be removed with update_form.
        $removed = ok_call('admin', 'update_form', ['form_id' => $id, 'form' => ['fields' => [['id' => 1], ['id' => 2], ['id' => 4]]], 'expected_form_hash' => $hash])->data;
        eq([3], $removed['fields_removed']);
        $hash = ok_call('admin', 'restore_form', ['form_id' => $id, 'index' => 0, 'expected_form_hash' => $removed['form_hash']])->data['form_hash'];

        // With entries it is refused, also for a restore that would drop a field with values.
        it45_entry($id, ['1.3' => 'Jane', '1.6' => 'Doe', '2' => 'jane@doe.test', '3' => 'Sales', '4' => 'Hello there']);
        it45_entry($id, ['1.3' => 'Old', '2' => 'old@doe.test', '3' => 'Support'], 'trash');
        $e = err_call('admin', 'update_form', ['form_id' => $id, 'form' => ['fields' => [['id' => 1], ['id' => 2], ['id' => 4]]], 'expected_form_hash' => $hash], 'this form has entries');
        has($e->text, 'delete_form_fields');
        has($e->text, '3 ("Topic")');
        eq($hash, it45_hash($id), 'nothing changed');
        // A display-only field can still go.
        $withHtml = ok_call('admin', 'update_form', ['form_id' => $id, 'form' => ['fields' => array_merge($keep, [['type' => 'html', 'content' => '<p>Note</p>']])], 'expected_form_hash' => $hash])->data;
        $hash = ok_call('admin', 'update_form', ['form_id' => $id, 'form' => ['fields' => $keep], 'expected_form_hash' => $withHtml['form_hash']])->data['form_hash'];

        // delete_form_fields: dangerous, needs the flag, a preview, then the code
        err_call('admin', 'delete_form_fields', ['form_id' => $id, 'field_ids' => [3], 'delete_field_data' => false, 'expected_form_hash' => $hash], 'delete_field_data: true');
        err_call('admin', 'delete_form_fields', ['form_id' => $id, 'field_ids' => [8], 'delete_field_data' => true, 'expected_form_hash' => $hash], 'do not exist');
        err_call('admin', 'delete_form_fields', ['form_id' => $id, 'field_ids' => [1, 2, 3, 4], 'delete_field_data' => true, 'expected_form_hash' => $hash], 'at least one field');
        err_call('admin', 'delete_form_fields', ['form_id' => $id, 'field_ids' => [3], 'delete_field_data' => true, 'expected_form_hash' => 'stale00000000000'], 'changed since you read it');
        $args = ['form_id' => $id, 'field_ids' => [3], 'delete_field_data' => true, 'expected_form_hash' => $hash];
        $preview = ok_call('admin', 'delete_form_fields', $args)->data;
        eq(true, $preview['requires_confirmation']);
        has($preview['preview']['summary'], '3 "Topic" (select)');
        has($preview['preview']['summary'], '2 entries');
        eq(2, $preview['preview']['entries_affected']);
        eq($hash, it45_hash($id), 'the preview changed nothing');
        eq('Sales', it45_opt('it_gf_entries')[1]['3']);
        $done = ok_call('admin', 'delete_form_fields', $args + ['confirmation_code' => $preview['confirmation_code']])->data;
        eq([3], $done['deleted_fields']);
        eq(true, $done['entry_values_deleted']);
        $entries = it45_opt('it_gf_entries');
        ok(!array_key_exists('3', $entries[1]) && !array_key_exists('3', $entries[2]), 'the values of field 3 are gone in every entry');
        eq('jane@doe.test', $entries[1]['2'], 'other values stay');
        eq([1, 2, 4], array_column(ok_call('admin', 'get_form', ['form_id' => $id])->data['fields'], 'id'));

        // restore brings the empty field back; a restore that drops a field with values is refused
        $back = ok_call('admin', 'restore_form', ['form_id' => $id, 'index' => 0, 'expected_form_hash' => $done['form_hash']])->data;
        eq([3], $back['fields_coming_back']);
        has(implode(' ', $back['notes']), 'do not come back');
        err_call('admin', 'restore_form', ['form_id' => $id, 'index' => 0, 'dry_run' => true], 'has entries with values for them');
    } finally {
        it45_reset();
    }
});

scenario('gravityforms.notifications_and_confirmations', function () {
    it45_on();
    try {
        $id = (int) ok_call('admin', 'create_form', ['form' => it45_form()])->data['form_id'];
        $form = ok_call('admin', 'get_form', ['form_id' => $id])->data;
        $hash = $form['form_hash'];
        $adminNotification = $form['notifications'][0]['id'];

        // a notification to an e-mail field of the form: no confirmation needed
        $user = ok_call('admin', 'set_form_notification', ['form_id' => $id, 'expected_form_hash' => $hash, 'notification' => ['name' => 'Copy to visitor', 'to' => ['type' => 'field', 'field_id' => 2], 'subject' => 'Thanks {Name (First):1.3}', 'message' => 'We got it.', 'reply_to' => '{admin_email}']])->data;
        eq('add', $user['action']);
        eq(true, $user['verified']);
        has($user['effect'], 'sends an e-mail on every');
        $hash = $user['form_hash'];
        $stored = it45_opt('it_gf_forms')[$id]['notifications'];
        eq(2, count($stored));
        $new = $stored[$user['notification']['id']];
        eq(['2', 'field', 'wordpress', 'form_submission'], [$new['to'], $new['toType'], $new['service'], $new['event']]);
        eq(13, strlen($new['id']));

        err_call('admin', 'set_form_notification', ['form_id' => $id, 'expected_form_hash' => $hash, 'notification' => ['name' => 'x', 'to' => ['type' => 'field', 'field_id' => 4]]], 'is not an e-mail field');
        err_call('admin', 'set_form_notification', ['form_id' => $id, 'expected_form_hash' => $hash, 'notification' => ['id' => 'nope', 'active' => false]], 'does not exist');
        err_call('admin', 'set_form_notification', ['form_id' => $id, 'notification' => ['id' => $adminNotification, 'active' => false]], 'expected_form_hash');

        // the admin address as a literal is known; a new literal address is refused by the write tool
        $literal = ok_call('admin', 'set_form_notification', ['form_id' => $id, 'dry_run' => true, 'notification' => ['id' => $adminNotification, 'to' => ['type' => 'email', 'address' => 'admin@example.test']]])->data;
        eq(['type' => 'email', 'address' => 'admin@example.test'], $literal['notification']['to']);
        $args = ['form_id' => $id, 'expected_form_hash' => $hash, 'notification' => ['name' => 'Sales desk', 'to' => ['type' => 'email', 'address' => 'sales@elsewhere.test'], 'subject' => 'Lead', 'message' => '{all_fields}']];
        $e = err_call('admin', 'set_form_notification', $args, 'new recipient');
        has($e->text, 'sales@elsewhere.test');
        has($e->text, 'set_form_notification_new_recipient');
        err_call('admin', 'set_form_notification', ['form_id' => $id, 'expected_form_hash' => $hash, 'notification' => ['id' => $adminNotification, 'bcc' => 'boss@elsewhere.test']], 'new recipient');
        err_call('admin', 'set_form_notification', ['dry_run' => true] + $args, 'new recipient');
        eq($hash, it45_hash($id), 'nothing changed');

        // the dangerous twin: preview, then the code
        $preview = ok_call('admin', 'set_form_notification_new_recipient', $args)->data;
        eq(true, $preview['requires_confirmation']);
        has($preview['preview']['summary'], 'sales@elsewhere.test');
        has($preview['preview']['summary'], 'IT45 Contact');
        eq(['sales@elsewhere.test'], $preview['preview']['new_recipients']);
        eq(['Name', 'E-mail'], $preview['preview']['personal_fields_in_this_form']);
        eq(2, count(it45_opt('it_gf_forms')[$id]['notifications']), 'the preview changed nothing');
        err_call('admin', 'set_form_notification_new_recipient', ['notification' => ['name' => 'Sales desk', 'to' => ['type' => 'email', 'address' => 'other@elsewhere.test'], 'subject' => 'Lead', 'message' => '{all_fields}']] + $args + ['confirmation_code' => $preview['confirmation_code']], 'arguments differ');
        $preview = ok_call('admin', 'set_form_notification_new_recipient', $args)->data;
        $done = ok_call('admin', 'set_form_notification_new_recipient', $args + ['confirmation_code' => $preview['confirmation_code']])->data;
        eq(true, $done['verified']);
        eq(['sales@elsewhere.test'], $done['new_recipients']);
        $hash = $done['form_hash'];
        eq(3, count(it45_opt('it_gf_forms')[$id]['notifications']));
        // the dangerous tool is not a way around the write tool for known recipients
        err_call('admin', 'set_form_notification_new_recipient', ['form_id' => $id, 'expected_form_hash' => $hash, 'notification' => ['name' => 'Again', 'to' => ['type' => 'admin']]], 'adds no new recipient');

        // once used, the address is known: another form may use it without confirmation
        $second = (int) ok_call('admin', 'create_form', ['form' => ['settings' => ['title' => 'IT45 Second'], 'fields' => [['type' => 'email', 'label' => 'E-mail']], 'notifications' => [['name' => 'Sales desk', 'to' => ['type' => 'email', 'address' => 'Sales@Elsewhere.test']]]]])->data['form_id'];
        eq('Sales@Elsewhere.test', array_values(it45_opt('it_gf_forms')[$second]['notifications'])[0]['to']);
        err_call('admin', 'create_form', ['form' => ['settings' => ['title' => 'IT45 Third'], 'fields' => [['type' => 'email', 'label' => 'E-mail']], 'notifications' => [['name' => 'x', 'to' => ['type' => 'email', 'address' => 'unknown@elsewhere.test']]]]], 'no notification on this site uses yet');
        eq(2, count(it45_opt('it_gf_forms')), 'the refused form was not created');

        // switch a notification off
        $off = ok_call('admin', 'set_form_notification', ['form_id' => $id, 'expected_form_hash' => $hash, 'notification' => ['id' => $adminNotification, 'active' => false]])->data;
        eq('change', $off['action']);
        eq(false, it45_opt('it_gf_forms')[$id]['notifications'][$adminNotification]['isActive']);
        $hash = $off['form_hash'];

        // confirmations
        $read = ok_call('admin', 'get_form', ['form_id' => $id])->data;
        $default = $read['confirmations'][0]['id'];
        $page = make_post(['title' => 'IT45 Thanks', 'status' => 'publish']);
        $c = ok_call('admin', 'set_form_confirmation', ['form_id' => $id, 'expected_form_hash' => $hash, 'confirmation' => ['id' => $default, 'type' => 'page', 'page_id' => $page]])->data;
        eq(true, $c['verified']);
        eq($page, it45_opt('it_gf_forms')[$id]['confirmations'][$default]['pageId']);
        $hash = $c['form_hash'];
        err_call('admin', 'set_form_confirmation', ['form_id' => $id, 'dry_run' => true, 'confirmation' => ['id' => $default, 'type' => 'page', 'page_id' => 987654]], 'not an existing page');
        err_call('admin', 'set_form_confirmation', ['form_id' => $id, 'dry_run' => true, 'confirmation' => ['id' => $default, 'type' => 'redirect', 'url' => 'javascript:alert(1)']], 'http(s)');
        err_call('admin', 'set_form_confirmation', ['form_id' => $id, 'dry_run' => true, 'confirmation' => ['name' => 'Extra', 'type' => 'message', 'message' => 'x']], 'needs "conditional_logic"');
        $away = ok_call('admin', 'set_form_confirmation', ['form_id' => $id, 'dry_run' => true, 'confirmation' => ['id' => $default, 'type' => 'redirect', 'url' => 'https://other-site.test/thanks']])->data;
        has($away['warning'], 'other-site.test');
        $extra = ok_call('admin', 'set_form_confirmation', ['form_id' => $id, 'expected_form_hash' => $hash, 'confirmation' => ['name' => 'Sales answer', 'type' => 'message', 'message' => 'Sales will call you.', 'conditional_logic' => ['rules' => [['field_id' => 3, 'operator' => 'is', 'value' => 'Sales']]]]])->data;
        eq('add', $extra['action']);
        eq(2, count(it45_opt('it_gf_forms')[$id]['confirmations']));

        // every one of these changes left a snapshot; the newest restore undoes the last change
        $read = ok_call('admin', 'get_form', ['form_id' => $id])->data;
        eq(['set_form_confirmation', 'set_form_confirmation', 'set_form_notification', 'set_form_notification_new_recipient', 'set_form_notification'], array_column($read['snapshots'], 'source'));
        ok_call('admin', 'restore_form', ['form_id' => $id, 'index' => 0, 'expected_form_hash' => $read['form_hash']]);
        eq(1, count(it45_opt('it_gf_forms')[$id]['confirmations']));
        wp_delete_post($page, true);
    } finally {
        it45_reset();
    }
});

// ---------------------------------------------------------------------------------------------- entries

scenario('gravityforms.entries_group_off_masking_and_summary', function () {
    global $wpdb;
    it45_on();
    $groups = null;
    $enabled = false;
    try {
        $id = (int) ok_call('admin', 'create_form', ['form' => it45_form([['type' => 'phone', 'label' => 'Phone'], ['type' => 'fileupload', 'label' => 'File'], ['type' => 'text', 'label' => 'Company']])])->data['form_id'];
        $today = current_time('Y-m-d');
        $yesterday = gmdate('Y-m-d', strtotime($today . ' 00:00:00 UTC') - DAY_IN_SECONDS);
        it45_entry($id, ['1.3' => 'Jane', '1.6' => 'Doe', '2' => 'jane@doe.test', '3' => 'Sales', '4' => 'Mail me at jane@doe.test', '5' => '+31 6 12345678', '6' => 'http://localhost:8089/wp-content/uploads/gravity_forms/cv-it45.pdf', '7' => 'Acme'], 'active', $yesterday . ' 09:00:00');
        it45_entry($id, ['1.3' => 'Piet', '1.6' => 'Jansen', '2' => 'piet@jansen.test', '3' => 'Support', '4' => 'Hi'], 'active', $today . ' 08:00:00');
        it45_entry($id, ['1.3' => 'Spam', '2' => 'spam@spam.test'], 'spam', $today . ' 08:30:00');
        for ($i = 0; $i < 27; $i++) {
            it45_entry($id, ['1.3' => 'Bulk' . $i, '2' => 'bulk' . $i . '@bulk.test'], 'active', '2026-01-0' . (1 + $i % 9) . ' 10:00:00');
        }

        // group off by default: not listed, refused
        not_in_list('get_form_entries', tool_names('admin'));
        err_call('admin', 'get_form_entries', ['form_id' => $id], 'tool group "form_entries" is switched off');

        // the summary (group forms) gives counts only
        $summary = ok_call('admin', 'get_form_entries_summary', ['form_id' => $id, 'from' => $yesterday, 'to' => $today]);
        $row = $summary->data['forms'][0];
        eq(['active' => 29, 'spam' => 1, 'trash' => 0], $row['total']);
        eq(['active' => 2, 'spam' => 1, 'trash' => 0], $row['in_range']);
        eq([$yesterday => 1, $today => 1], $row['per_day']);
        eq(null, $row['views_in_range'], 'no view table: unknown, not zero');
        eq(null, $row['conversion_percent']);
        foreach (['jane', 'doe.test', 'Acme', '203.0.113.77', 'Mozilla'] as $private) {
            lacks($summary->text, $private, 'the summary holds no values');
        }
        err_call('admin', 'get_form_entries_summary', ['from' => '2026-01-01', 'to' => '2026-06-01'], 'at most 92 days');
        err_call('admin', 'get_form_entries_summary', ['from' => '01-02-2026'], 'YYYY-MM-DD');
        ok(!isset(ok_call('admin', 'get_form_entries_summary')->data['forms'][0]['per_day']), 'per day only for one form');

        // views, when Gravity Forms stores them
        $wpdb->query("CREATE TABLE {$wpdb->prefix}gf_form_view (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, form_id mediumint(8) unsigned NOT NULL, date_created datetime NOT NULL, ip char(15) DEFAULT NULL, count mediumint(8) unsigned NOT NULL DEFAULT 1, PRIMARY KEY (id))");
        $wpdb->insert($wpdb->prefix . 'gf_form_view', ['form_id' => $id, 'date_created' => $today . ' 07:00:00', 'ip' => '', 'count' => 8]);
        $wpdb->insert($wpdb->prefix . 'gf_form_view', ['form_id' => $id, 'date_created' => '2026-01-01 07:00:00', 'ip' => '', 'count' => 500]);
        $row = ok_call('admin', 'get_form_entries_summary', ['form_id' => $id, 'from' => $yesterday, 'to' => $today])->data['forms'][0];
        eq(8, $row['views_in_range']);
        eq(25.0, (float) $row['conversion_percent']);

        // group on: masked by default
        $groups = it24_enable(['form_entries']);
        $enabled = true;
        in_list('get_form_entries', tool_names('admin'));
        not_in_list('get_form_entries', tool_names('editor'), 'needs manage_options');
        $masked = ok_call('admin', 'get_form_entries', ['form_id' => $id, 'from' => $yesterday, 'to' => $today]);
        eq(2, $masked->data['total']);
        eq(true, $masked->data['masked']);
        has($masked->data['personal_data'], 'personal data');
        eq([2, 1], array_column($masked->data['entries'], 'id'), 'newest first');
        $jane = array_column($masked->data['entries'][1]['fields'], null, 'id');
        eq('J*** D***', $jane[1]['value']);
        eq('j***@***', $jane[2]['value']);
        eq('Sales', $jane[3]['value']);
        eq('Mail me at j***@***', $jane[4]['value']);
        eq('***78', $jane[5]['value']);
        eq(null, $jane[6]['value']);
        has($jane[6]['withheld'], '1 uploaded file');
        eq('Acme', $jane[7]['value']);
        eq('/contact/', $masked->data['entries'][1]['source_path']);
        foreach (['jane@doe.test', 'Jane Doe', '@doe.test', '12345678', 'cv-it45', 'piet@', 'Jansen', '203.0.113.77', 'Mozilla', 'IT45 agent', 'it45secret', 'user_agent', 'created_by'] as $private) {
            lacks($masked->text, $private, 'masked answer');
        }

        // unmask: values, a repeated warning, still no IP or user agent
        $open = ok_call('admin', 'get_form_entries', ['form_id' => $id, 'from' => $yesterday, 'to' => $today, 'unmask' => true]);
        eq(false, $open->data['masked']);
        has($open->data['personal_data'], 'UNMASKED');
        has($open->data['personal_data'], 'personal data');
        $jane = array_column($open->data['entries'][1]['fields'], null, 'id');
        eq('Jane Doe', $jane[1]['value']);
        eq('jane@doe.test', $jane[2]['value']);
        eq(['http://localhost:8089/wp-content/uploads/gravity_forms/cv-it45.pdf'], $jane[6]['value']);
        foreach (['203.0.113.77', 'Mozilla', 'IT45 agent', 'it45secret', 'user_agent', 'created_by'] as $private) {
            lacks($open->text, $private, 'unmasked answer');
        }
        err_call('admin', 'get_form_entries', ['form_id' => $id, 'unmask' => 'yes'], 'must be true or false');

        // paging, at most 25, status filter
        $page1 = ok_call('admin', 'get_form_entries', ['form_id' => $id, 'per_page' => 25])->data;
        eq(29, $page1['total']);
        eq(25, count($page1['entries']));
        eq(30, $page1['entries'][0]['id']);
        $page2 = ok_call('admin', 'get_form_entries', ['form_id' => $id, 'per_page' => 25, 'page' => 2])->data;
        eq(4, count($page2['entries']));
        eq(10, count(ok_call('admin', 'get_form_entries', ['form_id' => $id])->data['entries']), '10 by default');
        err_call('admin', 'get_form_entries', ['form_id' => $id, 'per_page' => 26], '1 to 25');
        err_call('admin', 'get_form_entries', ['form_id' => $id, 'status' => 'all'], 'must be one of');
        $spam = ok_call('admin', 'get_form_entries', ['form_id' => $id, 'status' => 'spam'])->data;
        eq(1, $spam['total']);
        eq('spam', $spam['entries'][0]['status']);

        // every read of entries is in the audit log; nothing edits or deletes entries
        $log = ok_call('admin', 'get_audit_log', ['tool' => 'get_form_entries', 'per_page' => 100])->data;
        ok($log['total'] >= 7, 'get_form_entries calls are audited, found ' . $log['total']);
        lacks(json_encode($log), 'jane@doe.test', 'the audit log holds no entry values');
        foreach (tool_names('admin') as $name) {
            ok(!preg_match('/^(update|delete|trash|set)_form_entr/', $name), $name . ': no tool changes entries');
        }
        eq(30, count(it45_opt('it_gf_entries')), 'reading changed no entry');
    } finally {
        if ($enabled) {
            it24_restore($groups);
        }
        it45_reset();
    }
});

// ---------------------------------------------------------------------------------------------- settings

scenario('gravityforms.settings_and_secrets', function () {
    it45_on();
    try {
        update_option('rg_gforms_key', 'it45-md5-KEYVALUE');
        update_option('rg_gforms_captcha_public_key', 'it45-public-site-key');
        update_option('rg_gforms_captcha_private_key', 'it45-PRIVVALUE-captcha');
        update_option('rg_gforms_currency', 'USD');
        update_option('rg_gforms_disable_css', '');
        $read = ok_call('admin', 'get_gravityforms_settings');
        $s = $read->data;
        eq(true, $s['active']);
        eq(['currency', 'output_css', 'default_theme', 'html5', 'no_conflict_mode', 'toolbar_menu', 'logging', 'background_updates', 'data_collection', 'akismet'], array_keys($s['settings']));
        eq('USD', $s['settings']['currency']['value']);
        eq(true, $s['settings']['output_css']['value']);
        eq(null, $s['settings']['html5']['value']);
        has($s['settings']['html5']['note'], 'never saved');
        eq(['recaptcha_configured' => true, 'turnstile_configured' => false, 'license_key_configured' => true], $s['configured']);
        foreach (['KEYVALUE', 'it45-md5', 'PRIVVALUE', 'it45-public-site-key'] as $secret) {
            lacks($read->text, $secret, 'no key in the answer');
        }

        // refusals
        foreach (['license_key' => 'abc', 'rg_gforms_key' => 'abc', 'recaptcha_secret_key' => 'abc', 'rg_gforms_captcha_private_key' => 'abc'] as $key => $value) {
            err_call('admin', 'set_gravityforms_settings', ['changes' => [$key => $value], 'dry_run' => true], 'cannot be set through the MCP');
        }
        err_call('admin', 'set_gravityforms_settings', ['changes' => ['currency' => 'XXX'], 'dry_run' => true], 'three-letter currency code');
        err_call('admin', 'set_gravityforms_settings', ['changes' => ['html5' => 'yes'], 'dry_run' => true], 'must be true or false');
        err_call('admin', 'set_gravityforms_settings', ['changes' => ['html5' => true]], 'expected_state_hash');
        err_call('admin', 'set_gravityforms_settings', ['changes' => ['html5' => true], 'expected_state_hash' => 'stale00000000000'], 'changed since you read it');
        err_call('editor', 'get_gravityforms_settings', [], 'manage_options');

        $changes = ['currency' => 'EUR', 'output_css' => false, 'html5' => true, 'logging' => true, 'data_collection' => false, 'default_theme' => 'orbital'];
        $dry = ok_call('admin', 'set_gravityforms_settings', ['changes' => $changes, 'dry_run' => true])->data;
        eq(['from' => 'USD', 'to' => 'EUR'], $dry['will_change']['currency']);
        has(implode(' ', $dry['warnings']), 'log files can hold submitted form data');
        eq('USD', it45_opt('rg_gforms_currency'), 'dry run wrote nothing');

        $done = ok_call('admin', 'set_gravityforms_settings', ['changes' => $changes, 'expected_state_hash' => $s['state_hash']])->data;
        foreach (array_keys($changes) as $key) {
            eq(true, $done['verified'][$key], $key . ' read back');
        }
        eq(['html5', 'logging', 'data_collection', 'default_theme'], $done['stored_but_effect_unverified'], 'settings that were never saved before are flagged');
        eq('EUR', it45_opt('rg_gforms_currency'));
        eq('1', get_option('rg_gforms_disable_css'));
        eq('1', get_option('rg_gforms_enable_html5'));
        eq('1', get_option('gform_enable_logging'));
        eq('0', get_option('rg_gforms_dataCollection'));
        eq('orbital', get_option('rg_gforms_default_theme'));
        eq('it45-md5-KEYVALUE', get_option('rg_gforms_key'), 'the licence key is untouched');
        $after = ok_call('admin', 'get_gravityforms_settings')->data;
        eq(false, $after['settings']['output_css']['value']);
        eq(1, count($after['snapshots']));
        has(ok_call('admin', 'set_gravityforms_settings', ['changes' => ['currency' => 'EUR'], 'expected_state_hash' => $after['state_hash']])->data['note'], 'Nothing to do');

        // restore: values back, never-saved options removed again
        $restored = ok_call('admin', 'restore_gravityforms_settings', ['index' => 0, 'expected_state_hash' => $after['state_hash']])->data;
        eq(['from' => 'EUR', 'to' => 'USD'], $restored['will_change']['currency']);
        eq('USD', it45_opt('rg_gforms_currency'));
        eq('0', get_option('rg_gforms_disable_css'));
        eq(false, get_option('rg_gforms_enable_html5'), 'an option that did not exist is removed again');
        eq($s['state_hash'], ok_call('admin', 'get_gravityforms_settings')->data['state_hash']);
        err_call('admin', 'restore_gravityforms_settings', ['index' => 9, 'dry_run' => true], 'snapshot number');
    } finally {
        it45_reset();
    }
});

// ---------------------------------------------------------------------------------------------- analytics

scenario('gravityforms.analytics_feeds', function () {
    it45_on();
    try {
        $id = (int) ok_call('admin', 'create_form', ['form' => it45_form()])->data['form_id'];
        // add-on absent
        $absent = ok_call('admin', 'get_form_analytics')->data;
        eq(true, $absent['active']);
        eq(false, $absent['addon_active']);
        has($absent['note'], 'Google Analytics Add-On');
        err_call('admin', 'set_form_analytics_feed', ['form_id' => $id, 'feed' => ['name' => 'x'], 'dry_run' => true], 'is not active on this site');
        err_call('admin', 'restore_form_analytics_feeds', ['form_id' => $id, 'index' => 0], 'is not active on this site');

        // add-on active and connected
        update_option('it_fake_gf_ga', 'on');
        update_option('gravityformsaddon_gravityformsgoogleanalytics_settings', ['mode' => 'gmp', 'ga4_account' => 'G-IT45TEST01', 'gmp_api_secret' => 'it45-API-SECRET', 'auth_token' => ['token' => 'ya29.it45-OAUTH-TOKEN', 'refresh' => 'it45-REFRESH']]);
        // a feed of another add-on must not show up
        $feeds = ['99' => ['id' => '99', 'form_id' => (string) $id, 'is_active' => '1', 'feed_order' => '0', 'meta' => ['feedName' => 'Webhook', 'requestURL' => 'https://hooks.example.test/it45-WEBHOOK-SECRET'], 'addon_slug' => 'gravityformswebhooks']];
        update_option('it_gf_feeds', $feeds, false);
        update_option('it_gf_seq', ['feed' => 99] + (array) it45_opt('it_gf_seq'), false);

        $read = ok_call('admin', 'get_form_analytics', ['form_id' => $id]);
        $a = $read->data;
        eq(true, $a['addon_active']);
        eq('gmp', $a['connection']['mode']);
        eq(true, $a['connection']['connected']);
        eq('G-IT45TEST01', $a['connection']['measurement_id']);
        eq(['mode', 'ga4_account', 'gmp_api_secret', 'auth_token'], $a['connection']['settings_keys']);
        eq([], $a['forms'][0]['feeds']);
        foreach (['API-SECRET', 'OAUTH-TOKEN', 'REFRESH', 'WEBHOOK-SECRET', 'hooks.example'] as $secret) {
            lacks($read->text, $secret, 'no secret in the answer');
        }
        eq(1, ok_call('admin', 'list_forms')->data['forms'][0]['feeds'], 'list_forms counts feeds of every add-on');
        $hash = $a['forms'][0]['state_hash'];

        // refusals
        err_call('admin', 'set_form_analytics_feed', ['form_id' => $id, 'dry_run' => true, 'feed' => ['name' => 'Lead', 'event_name' => 'generate_lead']], 'no event name per feed');
        err_call('admin', 'set_form_analytics_feed', ['form_id' => $id, 'dry_run' => true, 'feed' => ['name' => 'Lead', 'event_name' => 'ga_bad']], 'may not start with "ga_"');
        err_call('admin', 'set_form_analytics_feed', ['form_id' => $id, 'dry_run' => true, 'feed' => ['name' => 'Lead', 'parameters' => [['name' => 'form name', 'value' => 'x']]]], 'only letters, digits and underscores');
        err_call('admin', 'set_form_analytics_feed', ['form_id' => $id, 'dry_run' => true, 'feed' => ['name' => 'Lead', 'parameters' => [['name' => 'topic', 'field_id' => 44]]]], 'must be a field of this form');
        err_call('admin', 'set_form_analytics_feed', ['form_id' => $id, 'dry_run' => true, 'feed' => ['feed_id' => 99, 'name' => 'Hijack']], 'is not a Google Analytics feed of form');
        err_call('admin', 'set_form_analytics_feed', ['form_id' => $id, 'feed' => ['name' => 'Lead']], 'expected_state_hash');
        err_call('admin', 'set_form_analytics_feed', ['form_id' => $id, 'feed' => ['name' => 'Lead', 'measurement_id' => 'G-OTHER']], 'unknown key "measurement_id"');

        // create
        $feed = ['name' => 'Lead', 'parameters' => [['name' => 'form_name', 'value' => '{form_title}'], ['name' => 'topic', 'field_id' => 3]], 'conditional_logic' => ['rules' => [['field_id' => 3, 'operator' => 'is', 'value' => 'Sales']]]];
        $dry = ok_call('admin', 'set_form_analytics_feed', ['form_id' => $id, 'feed' => $feed, 'dry_run' => true])->data;
        eq('add', $dry['action']);
        eq('gforms_submission', $dry['feed']['event_name']);
        eq(1, count(it45_opt('it_gf_feeds')), 'dry run stored nothing');
        $made = ok_call('admin', 'set_form_analytics_feed', ['form_id' => $id, 'feed' => $feed, 'expected_state_hash' => $hash])->data;
        eq(true, $made['verified']);
        $feedId = (int) $made['feed_id'];
        $stored = it45_opt('it_gf_feeds')[$feedId];
        eq('gravityformsgoogleanalytics', $stored['addon_slug']);
        eq('Lead', $stored['meta']['feedName']);
        eq(['key' => 'gf_custom', 'custom_key' => 'topic', 'value' => '3', 'custom_value' => ''], $stored['meta']['submission_parameters'][1]);
        eq('1', $stored['meta']['feed_condition_conditional_logic']);
        eq('Sales', $stored['meta']['feed_condition_conditional_logic_object']['conditionalLogic']['rules'][0]['value']);
        $a = ok_call('admin', 'get_form_analytics', ['form_id' => $id])->data['forms'][0];
        eq('Topic', $a['feeds'][0]['parameters'][1]['field_label']);
        eq(1, count($a['snapshots']));

        // change: name and active only; the parameters stay
        $changed = ok_call('admin', 'set_form_analytics_feed', ['form_id' => $id, 'feed' => ['feed_id' => $feedId, 'name' => 'Lead (sales)', 'active' => false], 'expected_state_hash' => $a['state_hash']])->data;
        eq('change', $changed['action']);
        eq(true, $changed['verified']);
        $stored = it45_opt('it_gf_feeds')[$feedId];
        eq('Lead (sales)', $stored['meta']['feedName']);
        eq('0', $stored['is_active']);
        eq(2, count($stored['meta']['submission_parameters']));
        // only active changes (the meta stays the same)
        $on = ok_call('admin', 'set_form_analytics_feed', ['form_id' => $id, 'feed' => ['feed_id' => $feedId, 'active' => true], 'expected_state_hash' => $changed['state_hash']])->data;
        eq(true, $on['verified']);

        // restore to the state before the first change of that feed
        $second = ok_call('admin', 'set_form_analytics_feed', ['form_id' => $id, 'feed' => ['name' => 'Second'], 'expected_state_hash' => $on['state_hash']])->data;
        $plan = ok_call('admin', 'restore_form_analytics_feeds', ['form_id' => $id, 'index' => 2, 'dry_run' => true])->data;
        eq([$feedId], $plan['put_back']);
        eq([(int) $second['feed_id']], $plan['switched_off']);
        err_call('admin', 'restore_form_analytics_feeds', ['form_id' => $id, 'index' => 2], 'expected_state_hash');
        $restored = ok_call('admin', 'restore_form_analytics_feeds', ['form_id' => $id, 'index' => 2, 'expected_state_hash' => $second['state_hash']])->data;
        eq(true, $restored['restored']);
        $all = it45_opt('it_gf_feeds');
        eq('Lead', $all[$feedId]['meta']['feedName']);
        eq('1', $all[$feedId]['is_active']);
        eq('0', $all[(int) $second['feed_id']]['is_active'], 'a feed made after the snapshot is switched off, not deleted');
        eq('Webhook', $all[99]['meta']['feedName'], 'feeds of other add-ons are never touched');

        // not connected: a warning, nothing refused
        update_option('gravityformsaddon_gravityformsgoogleanalytics_settings', []);
        $warn = ok_call('admin', 'set_form_analytics_feed', ['form_id' => $id, 'feed' => ['name' => 'Third'], 'dry_run' => true])->data;
        has($warn['warning'], 'does not look connected');
        eq(false, ok_call('admin', 'get_form_analytics')->data['connection']['connected']);
    } finally {
        it45_reset();
    }
});

// ---------------------------------------------------------------------------------------------- audit

scenario('gravityforms.audit_and_embeds', function () {
    it45_on(true);
    $posts = [];
    try {
        $good = (int) ok_call('admin', 'create_form', ['form' => it45_form([['type' => 'consent', 'label' => 'Privacy', 'required' => true]])])->data['form_id'];
        $bad = (int) ok_call('admin', 'create_form', ['form' => ['settings' => ['title' => 'IT45 Newsletter', 'honeypot' => false], 'fields' => [['type' => 'email', 'label' => 'E-mail']], 'notifications' => []]])->data['form_id'];
        // an address on another domain, stored as the form editor would
        $forms = it45_opt('it_gf_forms');
        $forms[$good]['notifications']['ext0000000001'] = ['id' => 'ext0000000001', 'name' => 'Owner private', 'isActive' => true, 'event' => 'form_submission', 'toType' => 'email', 'to' => 'owner@privatemail.test', 'subject' => 's', 'message' => 'm'];
        update_option('it_gf_forms', $forms, false);
        $posts[] = make_post(['title' => 'IT45 Contact page', 'status' => 'publish', 'content' => '<!-- wp:divi/code {"content":{"innerContent":{"desktop":{"value":"[gravityform id=\"' . $good . '\" title=\"false\"]"}}}} /-->']);
        $posts[] = make_post(['title' => 'IT45 Block page', 'status' => 'draft', 'content' => '<!-- wp:gravityforms/form {"formId":"' . $good . '"} /-->']);
        $posts[] = make_post(['title' => 'IT45 Other', 'status' => 'publish', 'content' => '<p>[gallery id="' . $bad . '"]</p>']);

        $list = array_column(ok_call('admin', 'list_forms')->data['forms'], null, 'id');
        eq(['IT45 Contact page', 'IT45 Block page'], array_column($list[$good]['embedded_in'], 'title'));
        eq([], $list[$bad]['embedded_in']);
        eq(2, $list[$good]['active_notifications']);
        eq(0, $list[$bad]['active_notifications']);
        eq(2, count(ok_call('admin', 'get_form', ['form_id' => $good])->data['embedded_in']));
        eq(2, count(ok_call('editor', 'list_forms')->data['forms']), 'editors may list forms');

        $audit = ok_call('admin', 'audit_forms');
        $byForm = array_column($audit->data['forms'], null, 'form_id');
        eq(['external_recipient', 'no_analytics_feed'], array_column($byForm[$good]['findings'], 'code'));
        has($byForm[$good]['findings'][0]['message'], 'privatemail.test');
        lacks($audit->text, 'owner@privatemail.test', 'the audit names the domain, not the address');
        eq(['no_notification', 'no_antispam', 'not_embedded', 'no_required_consent', 'no_analytics_feed'], array_column($byForm[$bad]['findings'], 'code'));
        eq(7, $audit->data['findings_total']);
        foreach ($byForm[$bad]['findings'] as $finding) {
            ok($finding['fix'] !== '' && $finding['tool'] !== '', $finding['code'] . ' has a fix and a tool');
        }

        // fix what the audit names, with the tools it names
        $hash = it45_hash($bad);
        $hash = ok_call('admin', 'update_form', ['form_id' => $bad, 'expected_form_hash' => $hash, 'form' => ['settings' => ['honeypot' => true, 'honeypot_action' => 'spam'], 'fields' => [['id' => 1], ['type' => 'consent', 'label' => 'Privacy', 'required' => true, 'checkbox_label' => 'I agree to the privacy policy.']]]])->data['form_hash'];
        ok_call('admin', 'set_form_notification', ['form_id' => $bad, 'expected_form_hash' => $hash, 'notification' => ['name' => 'Admin notification', 'to' => ['type' => 'admin'], 'subject' => 'New submission from {form_title}', 'message' => '{all_fields}']]);
        $feedHash = ok_call('admin', 'get_form_analytics', ['form_id' => $bad])->data['forms'][0]['state_hash'];
        ok_call('admin', 'set_form_analytics_feed', ['form_id' => $bad, 'expected_state_hash' => $feedHash, 'feed' => ['name' => 'Submission', 'parameters' => [['name' => 'form_name', 'value' => '{form_title}']]]]);
        eq(['not_embedded'], array_column(ok_call('admin', 'audit_forms', ['form_id' => $bad])->data['forms'][0]['findings'], 'code'));

        // Akismet counts as spam protection; switching an embedded form off warns
        $hash = it45_hash($good);
        ok_call('admin', 'update_form', ['form_id' => $good, 'expected_form_hash' => $hash, 'form' => ['settings' => ['honeypot' => false]]]);
        in_list('no_antispam', array_column(ok_call('admin', 'audit_forms', ['form_id' => $good])->data['forms'][0]['findings'], 'code'));
        update_option('it_fake_gf_akismet', 'on');
        not_in_list('no_antispam', array_column(ok_call('admin', 'audit_forms', ['form_id' => $good])->data['forms'][0]['findings'], 'code'));
        $off = ok_call('admin', 'set_form_active', ['form_id' => $good, 'active' => false])->data;
        has($off['warning'], 'IT45 Contact page');
        eq([], ok_call('admin', 'audit_forms', ['form_id' => $good])->data['forms'][0]['findings'], 'an inactive form has no findings');
    } finally {
        foreach ($posts as $post) {
            wp_delete_post($post, true);
        }
        it45_reset();
    }
});
