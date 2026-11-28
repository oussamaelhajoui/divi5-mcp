<?php
// Custom fields (AcfTools). Main phase: no custom fields plugin is installed and every tool says so. Phase "acf"
// (phases/acf.sh): the REAL Advanced Custom Fields from wordpress.org and then the REAL Secure Custom Fields; the same
// scenarios run against each. Field groups are checked in the database (post types acf-field-group / acf-field).

function it_acf(string $name, callable $body): void
{
    scenario($name, $body, ['phase' => 'acf']);
}

/** Removes what earlier runs left: the IT68 field groups with their fields, and the snapshots. */
function it68_reset(): void
{
    $db = it_wpdb();
    $groups = $db->get_col("SELECT ID FROM {$db->posts} WHERE post_type = 'acf-field-group' AND post_title LIKE 'IT68%'");
    foreach ($groups as $id) {
        foreach ($db->get_col($db->prepare("SELECT ID FROM {$db->posts} WHERE post_type = 'acf-field' AND post_parent = %d", (int) $id)) as $field) {
            $db->query($db->prepare("DELETE FROM {$db->posts} WHERE post_type = 'acf-field' AND post_parent = %d", (int) $field));
            wp_delete_post((int) $field, true);
        }
        wp_delete_post((int) $id, true);
    }
    delete_option('divi5_mcp_acf_group_snapshots');
    delete_option('divi5_mcp_acf_value_snapshots');
    wp_cache_flush();
}

/** Stored field rows of a group: post_excerpt (name) => post_name (key), straight from the database. */
function it68_stored_fields(string $groupKey): array
{
    $db = it_wpdb();
    $id = (int) $db->get_var($db->prepare("SELECT ID FROM {$db->posts} WHERE post_type = 'acf-field-group' AND post_name = %s AND post_status IN ('publish', 'acf-disabled')", $groupKey));
    $out = [];
    foreach ($db->get_results($db->prepare("SELECT post_name, post_excerpt FROM {$db->posts} WHERE post_type = 'acf-field' AND post_parent = %d ORDER BY menu_order", $id)) as $row) {
        $out[(string) $row->post_excerpt] = (string) $row->post_name;
    }
    return $out;
}

function it68_hash(): string
{
    return (string) ok_call('admin', 'list_field_groups')->data['state_hash'];
}

function it68_definition(array $extra = []): array
{
    return $extra + [
        'title' => 'IT68 Page extras',
        'location' => [[['param' => 'post_type', 'operator' => '==', 'value' => 'page']]],
        'fields' => [
            ['label' => 'Subtitle', 'name' => 'it68_subtitle', 'type' => 'text', 'maxlength' => 120],
            ['label' => 'Rating', 'name' => 'it68_rating', 'type' => 'number', 'min' => 1, 'max' => 5],
            ['label' => 'Mood', 'name' => 'it68_mood', 'type' => 'select', 'choices' => ['calm' => 'Calm', 'loud' => 'Loud']],
            ['label' => 'Featured', 'name' => 'it68_featured', 'type' => 'true_false'],
            ['label' => 'Picture', 'name' => 'it68_picture', 'type' => 'image', 'return_format' => 'id'],
            ['label' => 'Opening', 'name' => 'it68_opening', 'type' => 'date_picker'],
            ['label' => 'More', 'name' => 'it68_more', 'type' => 'link'],
            ['label' => 'Hero', 'name' => 'it68_hero', 'type' => 'group', 'sub_fields' => [
                ['label' => 'Hero text', 'name' => 'text', 'type' => 'textarea'],
            ]],
        ],
    ];
}

/** Creates the IT68 group through the tool and returns its key. */
function it68_group(array $extra = []): string
{
    $r = ok_call('admin', 'save_field_group', ['definition' => it68_definition($extra), 'expected_state_hash' => it68_hash()])->data;
    eq(true, $r['saved']);
    eq(true, $r['verified']);
    return (string) $r['field_group']['key'];
}

/** A user and a password field added to a group with the plugin's own API (the tools refuse to create them). */
function it68_add_hidden_fields(string $groupKey): void
{
    $db = it_wpdb();
    $groupId = (int) $db->get_var($db->prepare("SELECT ID FROM {$db->posts} WHERE post_type = 'acf-field-group' AND post_name = %s", $groupKey));
    foreach ([['field_it68secret', 'it68_secret', 'password'], ['field_it68owner', 'it68_owner', 'user']] as $n => [$key, $name, $type]) {
        acf_update_field(['key' => $key, 'label' => ucfirst($type), 'name' => $name, 'type' => $type, 'parent' => $groupId, 'menu_order' => 50 + $n]);
    }
    wp_cache_flush();
}

scenario('acf.absent', function () {
    $list = ok_call('admin', 'list_field_groups')->data;
    eq(false, $list['active']);
    has($list['note'], 'advanced-custom-fields');
    has($list['note'], 'secure-custom-fields');
    $page = make_post(['title' => 'IT68 absent']);
    $before = it24_enable(['acf_values']);
    try {
        foreach ([
            ['get_field_group', ['key' => 'group_x']],
            ['save_field_group', ['definition' => it68_definition(), 'dry_run' => true]],
            ['restore_field_group', ['index' => 0]],
            ['get_field_binding', ['field' => 'subtitle']],
            ['get_field_values', ['post_id' => $page]],
            ['set_field_values', ['post_id' => $page, 'values' => ['a' => 'b'], 'dry_run' => true]],
            ['restore_field_values', ['index' => 0]],
        ] as [$tool, $args]) {
            err_call('admin', $tool, $args, 'Neither Advanced Custom Fields nor Secure Custom Fields is active');
        }
        // The dangerous tool refuses before it hands out a confirmation code.
        $delete = err_call('admin', 'delete_field_group', ['key' => 'group_x'], 'Neither Advanced Custom Fields');
        lacks($delete->text, 'confirmation_code');
    } finally {
        it24_restore($before);
    }
    // Field groups are on by default; field values (possibly personal data) are off until an administrator switches them on.
    $names = tool_names('admin');
    in_list('list_field_groups', $names);
    in_list('save_field_group', $names);
    in_list('get_field_binding', $names);
    not_in_list('get_field_values', $names);
    not_in_list('set_field_values', $names);
    not_in_list('restore_field_values', $names);
});

it_acf('acf.field_group_lifecycle', function () {
    it68_reset();
    $list = ok_call('admin', 'list_field_groups')->data;
    eq(true, $list['active']);
    in_list($list['plugin']['slug'], ['advanced-custom-fields', 'secure-custom-fields']);
    ok($list['plugin']['version'] !== '', 'the plugin version is reported');
    in_list('text', $list['supported_field_types']);
    not_in_list('password', $list['supported_field_types']);

    // Dry run first; the real write needs the state hash.
    $dry = ok_call('admin', 'save_field_group', ['definition' => it68_definition(), 'dry_run' => true])->data;
    eq('create', $dry['plan']['action']);
    eq(9, count($dry['plan']['fields']));
    eq(0, (int) it_wpdb()->get_var("SELECT COUNT(*) FROM " . it_wpdb()->posts . " WHERE post_type = 'acf-field-group' AND post_title LIKE 'IT68%'"), 'a dry run stores nothing');
    err_call('admin', 'save_field_group', ['definition' => it68_definition()], 'expected_state_hash');
    err_call('admin', 'save_field_group', ['definition' => it68_definition(), 'expected_state_hash' => 'deadbeef0000'], 'changed since');

    $key = it68_group();
    ok(preg_match('/^group_[a-z0-9]+$/', $key) === 1, 'a group key was generated: ' . $key);
    $stored = it68_stored_fields($key);
    eq(['it68_subtitle', 'it68_rating', 'it68_mood', 'it68_featured', 'it68_picture', 'it68_opening', 'it68_more', 'it68_hero'], array_keys($stored));

    $got = ok_call('admin', 'get_field_group', ['key' => $key])->data;
    eq('database', $got['source']);
    eq('IT68 Page extras', $got['field_group']['title']);
    eq([[['param' => 'post_type', 'operator' => '==', 'value' => 'page']]], $got['field_group']['location']);
    eq('it68_subtitle', $got['field_group']['fields'][0]['name']);
    eq(['calm' => 'Calm', 'loud' => 'Loud'], $got['field_group']['fields'][2]['choices']);
    eq('text', $got['field_group']['fields'][7]['sub_fields'][0]['name']);
    $row = array_values(array_filter(ok_call('admin', 'list_field_groups')->data['field_groups'], function ($g) use ($key) { return $g['key'] === $key; }))[0];
    eq(8, $row['field_count']);

    // Update: what get_field_group returned goes back changed. A field left out is removed, a renamed one keeps its key.
    $definition = $got['field_group'];
    $definition['title'] = 'IT68 Page extras v2';
    $definition['fields'][0]['label'] = 'Sub title';
    array_splice($definition['fields'], 1, 1); // rating goes
    $definition['fields'][] = ['label' => 'Colour', 'name' => 'it68_colour', 'type' => 'color_picker'];
    foreach ($definition['fields'] as $n => $field) {
        unset($definition['fields'][$n]['supported']);
        if (isset($field['sub_fields'])) {
            foreach ($field['sub_fields'] as $m => $sub) {
                unset($definition['fields'][$n]['sub_fields'][$m]['supported']);
            }
        }
    }
    $plan = ok_call('admin', 'save_field_group', ['definition' => $definition, 'dry_run' => true])->data['plan'];
    eq('update', $plan['action']);
    $actions = array_column($plan['fields'], 'action', 'name');
    eq('update', $actions['it68_subtitle']);
    eq('create', $actions['it68_colour']);
    has($actions['it68_rating'], 'remove');
    $saved = ok_call('admin', 'save_field_group', ['definition' => $definition, 'expected_state_hash' => it68_hash()])->data;
    eq(true, $saved['verified']);
    $after = it68_stored_fields($key);
    ok(!isset($after['it68_rating']), 'the field left out is gone');
    eq($stored['it68_subtitle'], $after['it68_subtitle'], 'an updated field keeps its key');
    ok(isset($after['it68_colour']));
    eq('IT68 Page extras v2', (string) it_wpdb()->get_var(it_wpdb()->prepare("SELECT post_title FROM " . it_wpdb()->posts . " WHERE post_type = 'acf-field-group' AND post_name = %s", $key)));

    // Refusals: unsafe or unknown types and settings never reach the plugin.
    $bad = function (array $field, string $needle) {
        err_call('admin', 'save_field_group', ['definition' => it68_definition(['title' => 'IT68 bad', 'fields' => [$field]]), 'dry_run' => true], $needle);
    };
    $bad(['label' => 'P', 'name' => 'p', 'type' => 'password'], 'not supported');
    $bad(['label' => 'U', 'name' => 'u', 'type' => 'user'], 'personal data');
    $bad(['label' => 'R', 'name' => 'r', 'type' => 'repeater'], 'not supported');
    $bad(['label' => 'T', 'name' => 't', 'type' => 'text', 'wrapper_callback' => 'x'], 'unknown setting');
    $bad(['label' => 'T', 'name' => 'Bad Name', 'type' => 'text'], 'is not valid');
    err_call('admin', 'save_field_group', ['definition' => it68_definition(['location' => [[['param' => 'nope', 'operator' => '==', 'value' => 'x']]]]), 'dry_run' => true], 'location must be');
    err_call('admin', 'save_field_group', ['definition' => 'group_x', 'dry_run' => true], 'must be an object');
    err_call('admin', 'get_field_group', ['key' => 'group_doesnotexist'], 'No field group');
    err_call('editor', 'list_field_groups', [], 'manage_options');
    err_call('editor', 'save_field_group', ['definition' => it68_definition(), 'dry_run' => true], 'manage_options');
    eq(1, (int) it_wpdb()->get_var("SELECT COUNT(*) FROM " . it_wpdb()->posts . " WHERE post_type = 'acf-field-group' AND post_title LIKE 'IT68%'"), 'refused definitions store nothing');

    // A field of an unsupported type that exists already is shown as such and survives an update.
    it68_add_hidden_fields($key);
    $got = ok_call('admin', 'get_field_group', ['key' => $key])->data['field_group'];
    $secret = array_values(array_filter($got['fields'], function ($f) { return $f['name'] === 'it68_secret'; }))[0];
    eq(false, $secret['supported']);
    $keep = ok_call('admin', 'save_field_group', ['definition' => ['key' => $key, 'fields' => [['label' => 'Only one', 'name' => 'it68_subtitle', 'type' => 'text']]], 'expected_state_hash' => it68_hash()])->data;
    $kept = array_column($keep['plan']['fields'], 'action', 'name');
    has($kept['it68_secret'], 'kept as it is');
    has($kept['it68_owner'], 'kept as it is');
    eq(['it68_subtitle', 'it68_secret', 'it68_owner'], array_keys(it68_stored_fields($key)));

    // Restore the state before that last save, then delete (two steps) and restore the deleted group.
    $snapshots = ok_call('admin', 'list_field_groups')->data['group_snapshots'];
    eq($key, $snapshots[0]['key']);
    eq(true, $snapshots[0]['existed_before']);
    err_call('admin', 'restore_field_group', ['index' => 0], 'expected_state_hash');
    err_call('admin', 'restore_field_group', ['index' => 99, 'expected_state_hash' => it68_hash()], 'No field group snapshot');
    eq(true, ok_call('admin', 'restore_field_group', ['index' => 0, 'dry_run' => true])->data['dry_run']);
    $restored = ok_call('admin', 'restore_field_group', ['index' => 0, 'expected_state_hash' => it68_hash()])->data;
    eq(true, $restored['verified']);
    ok(isset(it68_stored_fields($key)['it68_colour']), 'the fields from before the save are back');

    [$first, $second] = it24_confirm('admin', 'delete_field_group', ['key' => $key]);
    has($first->data['preview']['summary'], 'IT68 Page extras v2');
    ok(!$second->isError, 'delete confirmed: ' . $second->text);
    eq(true, $second->data['deleted']);
    eq([], it68_stored_fields($key));
    err_call('admin', 'delete_field_group', ['key' => $key], 'No field group');
    $back = ok_call('admin', 'restore_field_group', ['index' => 0, 'expected_state_hash' => it68_hash()])->data;
    eq(true, $back['restored']);
    ok(isset(it68_stored_fields($key)['it68_colour']), 'the deleted group is back with its fields');

    // The snapshot of a group that did not exist before cannot be "restored".
    $list = ok_call('admin', 'list_field_groups')->data;
    $created = array_values(array_filter($list['group_snapshots'], function ($s) { return $s['existed_before'] === false; }));
    ok(count($created) >= 1, 'the snapshot taken when the group was created is listed');
    err_call('admin', 'restore_field_group', ['index' => $created[0]['index'], 'expected_state_hash' => $list['state_hash']], 'nothing to put back');
    it68_reset();
});

it_acf('acf.field_values', function () {
    it68_reset();
    $key = it68_group();
    it68_add_hidden_fields($key);
    $page = make_post(['title' => 'IT68 values', 'status' => 'publish']);
    $dir = wp_upload_dir()['basedir'] . '/it68';
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    file_put_contents($dir . '/it68-image.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
    $image = (int) wp_insert_attachment(['post_title' => 'IT68 image', 'post_mime_type' => 'image/png', 'post_status' => 'inherit'], 'it68/it68-image.png');
    // A secret and a user reference stored the way the plugin stores them: the tools must never show them.
    update_post_meta($page, 'it68_secret', 'hunter2-it68-secret');
    update_post_meta($page, '_it68_secret', 'field_it68secret');
    update_post_meta($page, 'it68_owner', (string) It::$creds['author']['id']);
    update_post_meta($page, '_it68_owner', 'field_it68owner');
    wp_cache_flush();

    not_in_list('get_field_values', tool_names('admin'), 'the values group is off by default');
    $before = it24_enable(['acf_values']);
    try {
        $read = ok_call('admin', 'get_field_values', ['post_id' => $page]);
        eq($key, $read->data['groups'][0]['key']);
        $fields = array_column($read->data['groups'][0]['fields'], null, 'name');
        eq(false, $fields['it68_subtitle']['is_set']);
        eq(true, $fields['it68_secret']['hidden']);
        eq(true, $fields['it68_secret']['has_value']);
        eq(true, $fields['it68_owner']['hidden']);
        lacks($read->text, 'hunter2', 'a password value never leaves the site');
        ok(!array_key_exists('value', $fields['it68_owner']), 'a user field has no value in the answer');
        $hash = $read->data['state_hash'];

        $values = [
            'it68_subtitle' => 'A fine subtitle',
            'it68_rating' => 4,
            'it68_mood' => 'loud',
            'it68_featured' => true,
            'it68_picture' => $image,
            'it68_opening' => '2026-03-14',
            'it68_more' => ['url' => '/contact/', 'title' => 'Contact'],
            'it68_hero' => ['text' => 'Hero text here'],
        ];
        $dry = ok_call('admin', 'set_field_values', ['post_id' => $page, 'values' => $values, 'dry_run' => true])->data;
        eq(8, count($dry['plan']));
        eq('set', $dry['plan'][0]['action']);
        eq('', (string) meta_of($page, 'it68_subtitle'), 'a dry run stores nothing');
        err_call('admin', 'set_field_values', ['post_id' => $page, 'values' => $values], 'expected_state_hash');
        err_call('admin', 'set_field_values', ['post_id' => $page, 'values' => $values, 'expected_state_hash' => 'deadbeef0000'], 'changed since');

        $set = ok_call('admin', 'set_field_values', ['post_id' => $page, 'values' => $values, 'expected_state_hash' => $hash])->data;
        eq(true, $set['saved'], it_show($set));
        eq([], $set['not_saved']);
        wp_cache_flush();
        eq('A fine subtitle', meta_of($page, 'it68_subtitle'));
        eq('4', meta_of($page, 'it68_rating'));
        eq('loud', meta_of($page, 'it68_mood'));
        eq('1', meta_of($page, 'it68_featured'));
        eq((string) $image, meta_of($page, 'it68_picture'));
        eq('20260314', meta_of($page, 'it68_opening'));
        eq('Hero text here', meta_of($page, 'it68_hero_text'));
        eq('/contact/', maybe_unserialize(meta_of($page, 'it68_more'))['url']);
        ok(strpos((string) meta_of($page, '_it68_subtitle'), 'field_') === 0, 'the plugin wrote its field reference');
        eq('hunter2-it68-secret', meta_of($page, 'it68_secret'), 'untouched');

        $read = ok_call('admin', 'get_field_values', ['post_id' => $page, 'group_key' => $key]);
        $fields = array_column($read->data['groups'][0]['fields'], null, 'name');
        eq('A fine subtitle', $fields['it68_subtitle']['value']);
        eq('Hero text here', $fields['it68_hero']['sub_fields'][0]['value']);
        lacks($read->text, 'hunter2');
        has(ok_call('admin', 'get_field_values', ['post_id' => $page, 'group_key' => 'group_other'])->data['note'], 'does not apply');

        // Each wrong value is refused by name and nothing is written.
        $hash = $read->data['state_hash'];
        $refuse = function (array $values, string $needle) use ($page, $hash) {
            err_call('admin', 'set_field_values', ['post_id' => $page, 'values' => $values, 'expected_state_hash' => $hash], $needle);
        };
        $refuse(['it68_rating' => 9], 'at most 5');
        $refuse(['it68_mood' => 'angry'], 'one of the choices');
        $refuse(['it68_opening' => '14 March'], 'YYYY-MM-DD');
        $refuse(['it68_picture' => 99999999], 'not an image');
        $refuse(['it68_more' => ['url' => 'javascript:alert(1)']], 'url must be');
        $refuse(['it68_hero' => ['nope' => 'x']], 'no sub field');
        $refuse(['it68_secret' => 'new-secret'], 'does not write password fields');
        $refuse(['it68_secret' => null], 'does not change password fields');
        $refuse(['it68_owner' => 1], 'does not write user fields');
        $refuse(['it68_unknown' => 'x'], 'is not a field of this post');
        $refuse(['it68_subtitle' => 'x', 'it68_rating' => 'many'], 'Nothing was saved');
        err_call('admin', 'set_field_values', ['post_id' => $page, 'values' => []], '"values" is required');
        wp_cache_flush();
        eq('A fine subtitle', meta_of($page, 'it68_subtitle'), 'refused writes change nothing');

        // Change and clear; then the snapshot brings the previous values back.
        $second = ok_call('admin', 'set_field_values', ['post_id' => $page, 'values' => ['it68_subtitle' => 'Changed', 'it68_mood' => null, 'it68_hero' => ['text' => 'Other hero']], 'expected_state_hash' => $hash])->data;
        eq(true, $second['saved'], it_show($second));
        eq(['change', 'clear', 'change'], array_column($second['fields'], 'action'));
        wp_cache_flush();
        eq('Changed', meta_of($page, 'it68_subtitle'));
        eq(null, meta_of($page, 'it68_mood'));
        $snapshots = ok_call('admin', 'get_field_values', ['post_id' => $page])->data['value_snapshots'];
        eq($page, $snapshots[0]['post_id']);
        eq(3, $snapshots[0]['field_count']);
        ok(!isset($snapshots[0]['values']), 'the snapshot list holds no values');
        err_call('admin', 'restore_field_values', ['index' => 42], 'No field value snapshot');
        $restored = ok_call('admin', 'restore_field_values', ['index' => 0])->data;
        eq(true, $restored['restored'], it_show($restored));
        wp_cache_flush();
        eq('A fine subtitle', meta_of($page, 'it68_subtitle'));
        eq('loud', meta_of($page, 'it68_mood'));
        eq('Hero text here', meta_of($page, 'it68_hero_text'));

        // Long texts are cut when read.
        ok_call('admin', 'set_field_values', ['post_id' => $page, 'values' => ['it68_hero' => ['text' => str_repeat('long ', 1000)]], 'expected_state_hash' => $restored['state_hash']]);
        $long = array_column(ok_call('admin', 'get_field_values', ['post_id' => $page])->data['groups'][0]['fields'], null, 'name')['it68_hero']['sub_fields'][0];
        eq(true, $long['truncated']);
        ok(strlen($long['value']) < 2100);

        // Rights: reading and writing need edit_post on that post.
        $authorPost = make_post(['title' => 'IT68 of the author', 'type' => 'post', 'author' => (int) It::$creds['author']['id']]);
        err_call('author', 'get_field_values', ['post_id' => $page], 'may not edit post');
        err_call('author', 'set_field_values', ['post_id' => $page, 'values' => ['it68_subtitle' => 'x'], 'dry_run' => true], 'may not edit post');
        err_call('author', 'restore_field_values', ['index' => 0], 'may not edit post');
        has(ok_call('author', 'get_field_values', ['post_id' => $authorPost])->data['note'], 'No field group applies');
        err_call('subscriber', 'get_field_values', ['post_id' => $page], 'edit_posts');
        err_call('admin', 'get_field_values', ['post_id' => 99999999], 'No post');
        wp_cache_flush();
        eq('A fine subtitle', meta_of($page, 'it68_subtitle'));
    } finally {
        it24_restore($before);
        it68_reset();
    }
});

it_acf('acf.binding', function () {
    it68_reset();
    $key = it68_group();
    it68_add_hidden_fields($key);
    try {
        $one = ok_call('admin', 'get_field_binding', ['field' => 'it68_subtitle'])->data;
        eq(1, count($one['matches']));
        eq('it68_subtitle', $one['matches'][0]['meta_key']);
        eq('$variable({"type":"content","value":{"name":"custom_meta_it68_subtitle","settings":{"before":"","after":""}}})$', $one['matches'][0]['token']);
        has($one['note'], 'Not verified against a running Divi');

        $byKey = ok_call('admin', 'get_field_binding', ['field' => $one['matches'][0]['key']])->data;
        eq('it68_subtitle', $byKey['matches'][0]['meta_key']);

        $sub = ok_call('admin', 'get_field_binding', ['field' => 'it68_hero_text'])->data['matches'][0];
        eq('it68_hero_text', $sub['meta_key']);
        has($sub['token'], 'custom_meta_it68_hero_text');
        $group = ok_call('admin', 'get_field_binding', ['field' => 'it68_hero'])->data['matches'][0];
        ok(!isset($group['token']), 'a group has no value to bind');
        has($group['note'], 'sub fields');
        has(ok_call('admin', 'get_field_binding', ['field' => 'it68_picture'])->data['matches'][0]['note'], 'image URL');
        ok(!isset(ok_call('admin', 'get_field_binding', ['field' => 'it68_secret'])->data['matches'][0]['token']), 'no token for a password field');

        // The token is accepted as a module value on a page.
        $page = make_post(['title' => 'IT68 bound', 'content' => divi_content(['<p>Fixed</p>']), 'meta' => builder_meta()]);
        $hash = get_page_data('admin', $page)['content_hash'];
        ok_call('admin', 'update_module', ['post_id' => $page, 'path' => '0.0.0.0', 'attrs' => ['content' => ['innerContent' => ['desktop' => ['value' => $one['matches'][0]['token']]]]], 'expected_content_hash' => $hash]);
        has(content_of($page), 'custom_meta_it68_subtitle');

        err_call('admin', 'get_field_binding', ['field' => 'it68_nothing'], 'No field with name or key');
        err_call('admin', 'get_field_binding', [], '"field" is required');
        ok(isset(ok_call('editor', 'get_field_binding', ['field' => 'it68_subtitle'])->data['matches'][0]['token']), 'an editor may ask for a binding');
        err_call('subscriber', 'get_field_binding', ['field' => 'it68_subtitle'], 'edit_posts');
    } finally {
        it68_reset();
    }
});

it_acf('acf.debuglog_nothing_from_divi5_mcp', function () {
    $log = WP_CONTENT_DIR . '/debug.log';
    $lines = is_file($log) ? array_values(array_filter(explode("\n", (string) file_get_contents($log)))) : [];
    $ours = array_values(array_filter($lines, function ($line) {
        return stripos($line, 'divi5-mcp') !== false || stripos($line, 'divi5mcp') !== false || stripos($line, 'Divi5Mcp') !== false;
    }));
    eq([], $ours, 'debug.log lines that mention divi5-mcp with the real custom fields plugin');
    if ($lines) {
        echo '         (info) ' . count($lines) . " debug.log line(s) from other code, for example:\n";
        foreach (array_slice($lines, 0, 5) as $line) {
            echo '           ' . substr($line, 0, 220) . "\n";
        }
    }
});
