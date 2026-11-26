<?php
namespace Divi5Mcp\Wp\Forms;

use Divi5Mcp\Forms\AnalyticsRules;
use Divi5Mcp\Forms\FormAudit;
use Divi5Mcp\Forms\FormShape;
use Divi5Mcp\Forms\NotificationRules;
use Divi5Mcp\Mcp\StrictFlag;
use Divi5Mcp\Mcp\ToolException;

/**
 * The form tools for Gravity Forms: list_forms, get_form, create_form, update_form, restore_form, delete_form_fields,
 * set_form_notification (and its dangerous twin for a new recipient), set_form_confirmation, set_form_active and
 * audit_forms. Forms are read and written through GFAPI only; every change keeps the previous form as a snapshot.
 */
final class FormService
{
    const NEW_RECIPIENT_TOOL = 'set_form_notification_new_recipient';

    // ------------------------------------------------------------------------------------------------- reading

    public static function listForms(array $args): array
    {
        if (!GravityForms::active()) {
            return ['active' => false, 'note' => GravityForms::missingNote()];
        }
        $embeds = GravityForms::embeds();
        $forms = [];
        foreach (GravityForms::forms() as $form) {
            $id = (int) $form['id'];
            $notifications = 0;
            foreach (is_array($form['notifications'] ?? null) ? $form['notifications'] : [] as $n) {
                $notifications += is_array($n) && (!array_key_exists('isActive', $n) || !empty($n['isActive'])) ? 1 : 0;
            }
            $row = [
                'id' => $id,
                'title' => (string) ($form['title'] ?? ''),
                'active' => !empty($form['is_active']),
                'entries' => GravityForms::countEntries($id, 'active'),
                'fields' => count($form['fields']),
                'active_notifications' => $notifications,
                'confirmations' => count(is_array($form['confirmations'] ?? null) ? $form['confirmations'] : []),
                'feeds' => count(GravityForms::feeds($id)),
            ];
            if ($embeds !== null) {
                $row['embedded_in'] = array_slice($embeds[$id] ?? [], 0, 5);
            }
            $forms[] = $row;
        }
        return [
            'active' => true,
            'version' => GravityForms::version(),
            'forms' => $forms,
            'notes' => array_values(array_filter([
                'entries = entries with status active (-1: this Gravity Forms version cannot count); forms in the trash are not listed.',
                $embeds === null ? 'Where the forms are embedded could not be checked.' : 'embedded_in: pages, posts and Theme Builder layouts whose content holds the form\'s shortcode or block (at most 5 per form; widgets and PHP templates are not searched).',
            ])),
            'next_step' => 'get_form {form_id} for the fields, notifications and confirmations; audit_forms for what needs attention.',
        ];
    }

    public static function describe(array $form): array
    {
        $id = (int) ($form['id'] ?? 0);
        $fields = [];
        $unsupported = [];
        foreach ($form['fields'] as $field) {
            $row = FormShape::describeField($field);
            if (isset($row['supported'])) {
                $unsupported[] = $row['type'];
            }
            $fields[] = $row;
        }
        $pages = 1;
        foreach ($form['fields'] as $field) {
            $pages += ($field['type'] ?? '') === 'page' ? 1 : 0;
        }
        $notifications = [];
        foreach (is_array($form['notifications'] ?? null) ? $form['notifications'] : [] as $n) {
            if (is_array($n)) {
                $notifications[] = NotificationRules::describeNotification($n);
            }
        }
        $confirmations = [];
        foreach (is_array($form['confirmations'] ?? null) ? $form['confirmations'] : [] as $c) {
            if (is_array($c)) {
                $confirmations[] = NotificationRules::describeConfirmation($c);
            }
        }
        $out = [
            'id' => $id,
            'active' => !empty($form['is_active']),
            'settings' => FormShape::describeSettings($form),
            'pages' => $pages,
            'fields' => $fields,
            'confirmations' => $confirmations,
            'notifications' => $notifications,
            'form_hash' => FormShape::hash($form),
        ];
        if ($unsupported !== []) {
            $out['unsupported_field_types'] = array_values(array_unique($unsupported));
            $out['unsupported_note'] = 'Fields marked supported: false are kept as they are: list them in update_form as {"id": N} only; change them in the form editor.';
        }
        return $out;
    }

    public static function getForm(array $args): array
    {
        if (!GravityForms::active()) {
            return ['active' => false, 'note' => GravityForms::missingNote()];
        }
        StrictFlag::onlyArgs($args, ['form_id']);
        $form = GravityForms::form($args['form_id'] ?? null);
        $id = (int) $form['id'];
        $embeds = GravityForms::embeds();
        return self::describe($form) + [
            'entries' => GravityForms::countEntries($id, 'active'),
            'embedded_in' => $embeds === null ? null : ($embeds[$id] ?? []),
            'embed' => self::embedHelp($id),
            'snapshots' => GravityForms::snapshotList(GravityForms::FORM_SNAPSHOTS, $id),
        ];
    }

    /** @return array{shortcode: string, block: string, in_divi_5: string} */
    public static function embedHelp(int $id): array
    {
        return [
            'shortcode' => '[gravityform id="' . $id . '" title="false" description="false" ajax="true"]',
            'block' => '<!-- wp:gravityforms/form {"formId":"' . $id . '","title":false,"description":false,"ajax":true} /-->',
            'in_divi_5' => 'This plugin has no tool of its own for shortcodes and its guide gives no Gravity Forms module: put the shortcode as the content of a Divi code module (divi/code), or of a text module, with insert_module; get_module_starter {"module": "divi/code"} gives the exact content path on this site. WordPress runs the shortcode when the page is shown. Look at get_preview_link afterwards: the form is drawn by Gravity Forms, so its look comes from the Gravity Forms theme, not from the Divi design system. The block markup is for pages built with the WordPress block editor, not for Divi layouts.',
        ];
    }

    // ------------------------------------------------------------------------------------------------- create / update

    public static function createForm(array $args): array
    {
        GravityForms::requireActive();
        GravityForms::need('add_form');
        StrictFlag::onlyArgs($args, ['form', 'dry_run']);
        $dryRun = StrictFlag::arg($args, 'dry_run');
        $input = $args['form'] ?? null;
        $html = GravityForms::htmlCleaner();
        $form = FormShape::create($input, $html);
        if (in_array('captcha', array_column($form['fields'], 'type'), true) && !in_array(true, GravityForms::captchaConfigured(), true)) {
            throw new ToolException('A captcha field needs reCAPTCHA or Turnstile keys, which are not configured (get_gravityforms_settings). The site owner enters them in wp-admin > Forms > Settings; the honeypot (settings.honeypot, on by default) needs no keys.');
        }
        $existing = GravityForms::forms();
        foreach ($existing as $other) {
            if (strcasecmp((string) ($other['title'] ?? ''), (string) $form['title']) === 0) {
                throw new ToolException(sprintf('A form with the title "%s" already exists (id %d). Choose another title, or change that form with update_form.', $form['title'], (int) $other['id']));
            }
        }
        $ids = self::fieldIds($form);
        $known = NotificationRules::knownAddresses($existing, (string) get_option('admin_email', ''));

        $form['notifications'] = [];
        $given = is_array($input) && array_key_exists('notifications', $input) ? $input['notifications'] : [['name' => 'Admin notification', 'to' => ['type' => 'admin']]];
        if (!is_array($given)) {
            throw new ToolException('form.notifications must be a list of notifications (see set_form_notification), or [] for none.');
        }
        foreach ($given as $n) {
            $nid = self::newId($form['notifications']);
            $built = NotificationRules::applyNotification(null, is_array($n) ? array_diff_key($n, ['id' => 1]) : $n, $nid, $ids['email'], $ids['value'], $known, $html);
            if ($built['new_addresses'] !== []) {
                throw new ToolException(sprintf('The notification "%s" would send form data to %s, an address no notification on this site uses yet. Create the form without it (to: {"type": "admin"}), then add it with %s, which asks the user to confirm.', $built['notification']['name'], implode(', ', $built['new_addresses']), self::NEW_RECIPIENT_TOOL));
            }
            $form['notifications'][$nid] = $built['notification'];
        }
        $form['confirmations'] = [];
        $given = is_array($input) && array_key_exists('confirmations', $input) ? $input['confirmations'] : [];
        if (!is_array($given)) {
            throw new ToolException('form.confirmations must be a list of confirmations (see set_form_confirmation).');
        }
        $default = ['id' => self::newId([]), 'name' => 'Default Confirmation', 'isDefault' => true, 'type' => 'message', 'message' => 'Thanks for contacting us! We will get in touch with you shortly.', 'url' => '', 'pageId' => '', 'queryString' => '', 'disableAutoformat' => false];
        foreach (array_values($given) as $i => $c) {
            if ($i === 0) {
                $c = NotificationRules::applyConfirmation($default, is_array($c) ? array_diff_key($c, ['id' => 1, 'conditional_logic' => 1]) : $c, $default['id'], $ids['value'], $html);
                self::checkConfirmation($c);
                $form['confirmations'][$c['id']] = $c;
            } else {
                $cid = self::newId($form['confirmations']);
                $c = NotificationRules::applyConfirmation(null, is_array($c) ? array_diff_key($c, ['id' => 1]) : $c, $cid, $ids['value'], $html);
                self::checkConfirmation($c);
                $form['confirmations'][$cid] = $c;
            }
        }
        if ($form['confirmations'] === []) {
            $form['confirmations'][$default['id']] = $default;
        }

        if ($dryRun) {
            return ['dry_run' => true, 'would_create' => self::describe($form + ['id' => 0, 'is_active' => true]), 'next_step' => 'Nothing was created. Call again without dry_run to create the form.'];
        }
        $id = \GFAPI::add_form($form);
        if (is_wp_error($id)) {
            throw new ToolException('Gravity Forms refused the form: ' . $id->get_error_message());
        }
        $id = (int) $id;
        $saved = GravityForms::form($id);
        return [
            'created' => true,
            'form_id' => $id,
            'form' => self::describe($saved),
            'embed' => self::embedHelp($id),
            'next_step' => 'The form exists and is active but is on no page yet. Embed it (see embed.in_divi_5), submit a test entry yourself on the preview, then audit_forms.',
        ];
    }

    /** @return array{value: int[], email: int[]} ids of the fields that store a value, and of the e-mail fields */
    private static function fieldIds(array $form): array
    {
        $out = ['value' => [], 'email' => []];
        foreach (FormShape::fields($form) as $field) {
            $type = (string) ($field['type'] ?? '');
            if (!in_array($type, FormShape::DISPLAY_ONLY, true)) {
                $out['value'][] = (int) $field['id'];
            }
            if ($type === 'email') {
                $out['email'][] = (int) $field['id'];
            }
        }
        return $out;
    }

    /** A 13-character id like Gravity Forms' own (uniqid), not yet used as a key of $taken. */
    private static function newId(array $taken): string
    {
        do {
            $id = uniqid();
        } while (isset($taken[$id]));
        return $id;
    }

    private static function checkConfirmation(array $c): void
    {
        if ($c['type'] === 'page' && get_post((int) $c['pageId']) === null) {
            throw new ToolException(sprintf('confirmation.page_id %d is not an existing page (list_content finds pages).', (int) $c['pageId']));
        }
    }

    /** Fields in $removed that store values while the form has entries: these need delete_form_fields. */
    private static function blockedRemovals(int $formId, array $removed): array
    {
        $storing = array_values(array_filter($removed, function ($field) {
            return $field['stores_values'];
        }));
        if ($storing === []) {
            return [];
        }
        return self::entryTotal($formId) === 0 ? [] : $storing;
    }

    /** Entries of a form in every status; 1 when Gravity Forms cannot count (so nothing is taken for empty). */
    private static function entryTotal(int $formId): int
    {
        $total = 0;
        foreach (['active', 'spam', 'trash'] as $status) {
            $count = GravityForms::countEntries($formId, $status);
            if ($count < 0) {
                return 1;
            }
            $total += $count;
        }
        return $total;
    }

    /** What still points at fields that go away: conditional logic of fields, notifications and confirmations. */
    private static function danglingReferences(array $form, array $removedIds): array
    {
        $out = [];
        $check = function ($logic, string $what) use (&$out, $removedIds) {
            foreach (is_array($logic) && is_array($logic['rules'] ?? null) ? $logic['rules'] : [] as $rule) {
                if (in_array((int) ($rule['fieldId'] ?? 0), $removedIds, true)) {
                    $out[] = $what . ' has conditional logic on removed field ' . (int) $rule['fieldId'];
                }
            }
        };
        foreach (FormShape::fields($form) as $field) {
            $check($field['conditionalLogic'] ?? null, 'field ' . $field['id']);
        }
        foreach (is_array($form['notifications'] ?? null) ? $form['notifications'] : [] as $n) {
            $check($n['conditionalLogic'] ?? null, 'notification "' . ($n['name'] ?? '') . '"');
            if (($n['toType'] ?? '') === 'field' && in_array((int) ($n['to'] ?? 0), $removedIds, true)) {
                $out[] = 'notification "' . ($n['name'] ?? '') . '" is sent to removed field ' . (int) $n['to'] . ' and will have no recipient';
            }
        }
        foreach (is_array($form['confirmations'] ?? null) ? $form['confirmations'] : [] as $c) {
            $check($c['conditionalLogic'] ?? null, 'confirmation "' . ($c['name'] ?? '') . '"');
        }
        return array_values(array_unique($out));
    }

    public static function updateForm(array $args): array
    {
        GravityForms::requireActive();
        StrictFlag::onlyArgs($args, ['form_id', 'form', 'expected_form_hash', 'dry_run']);
        $dryRun = StrictFlag::arg($args, 'dry_run');
        $before = GravityForms::form($args['form_id'] ?? null);
        $id = (int) $before['id'];
        $input = $args['form'] ?? null;
        if (is_array($input)) {
            FormShape::onlyKeys($input, ['settings', 'fields'], '"form" (notifications and confirmations have their own tools: set_form_notification, set_form_confirmation)');
            if ($input === []) {
                throw new ToolException('Nothing to change: pass form.settings and/or form.fields.');
            }
        }
        $result = FormShape::update($before, $input, GravityForms::htmlCleaner());
        $after = $result['form'];
        $newTypes = [];
        foreach ($after['fields'] as $field) {
            if (in_array((int) $field['id'], $result['added'], true)) {
                $newTypes[] = (string) $field['type'];
            }
        }
        if (in_array('captcha', $newTypes, true) && !in_array(true, GravityForms::captchaConfigured(), true)) {
            throw new ToolException('A captcha field needs reCAPTCHA or Turnstile keys, which are not configured (get_gravityforms_settings). The site owner enters them in wp-admin > Forms > Settings.');
        }
        if (strcasecmp((string) $after['title'], (string) ($before['title'] ?? '')) !== 0) {
            foreach (GravityForms::forms() as $other) {
                if ((int) $other['id'] !== $id && strcasecmp((string) ($other['title'] ?? ''), (string) $after['title']) === 0) {
                    throw new ToolException(sprintf('A form with the title "%s" already exists (id %d).', $after['title'], (int) $other['id']));
                }
            }
        }
        $blocked = self::blockedRemovals($id, $result['removed']);
        if ($blocked !== []) {
            throw new ToolException(sprintf(
                'Refused, nothing was changed: field(s) %s would be removed, but this form has entries and their values for these fields would be lost from view. Keep them in form.fields (as {"id": N}), or remove them on purpose with delete_form_fields {form_id, field_ids: [%s], delete_field_data: true}, which deletes those entry values and asks the user to confirm.',
                implode(', ', array_map(function ($f) {
                    return $f['id'] . ' ("' . $f['label'] . '")';
                }, $blocked)),
                implode(', ', array_column($blocked, 'id'))
            ));
        }
        $report = [
            'dry_run' => $dryRun,
            'form_id' => $id,
            'fields_added' => $result['added'],
            'fields_changed' => $result['changed'],
            'fields_removed' => array_column($result['removed'], 'id'),
            'settings_changed' => self::settingsDiff($before, $after),
            'warnings' => self::danglingReferences($after, array_column($result['removed'], 'id')),
        ];
        $hash = FormShape::hash($before);
        if ($dryRun) {
            return $report + ['form_hash' => $hash, 'next_step' => 'Nothing was changed. Call again without dry_run and with expected_form_hash to apply.'];
        }
        GravityForms::assertHash($args['expected_form_hash'] ?? null, $hash, 'expected_form_hash', 'get_form');
        if (FormShape::hash($after) === $hash) {
            return $report + ['note' => 'Nothing to do: the form already is like that.', 'form_hash' => $hash];
        }
        GravityForms::need('update_form');
        GravityForms::pushSnapshot(GravityForms::FORM_SNAPSHOTS, $id, $before, 'update_form', GravityForms::FORM_SNAPSHOT_LIMIT);
        $saved = GravityForms::save($after, $id);
        return $report + [
            'verified' => self::sameFields($after, $saved),
            'snapshot_index' => 0,
            'undo' => 'restore_form {"form_id": ' . $id . ', "index": 0, "expected_form_hash": ...} puts the form back as it was.',
            'form_hash' => FormShape::hash($saved),
        ];
    }

    /** @return string[] names of the compact settings that differ */
    private static function settingsDiff(array $before, array $after): array
    {
        $a = FormShape::describeSettings($before);
        $b = FormShape::describeSettings($after);
        $out = [];
        foreach ($b as $key => $value) {
            if (!array_key_exists($key, $a) || $a[$key] != $value) {
                $out[] = $key;
            }
        }
        return $out;
    }

    /** The stored form has the same fields (ids, types, order) and title as what was sent. */
    private static function sameFields(array $sent, array $saved): bool
    {
        $shape = function (array $form): array {
            return [(string) ($form['title'] ?? ''), array_map(function ($f) {
                return [(int) $f['id'], (string) ($f['type'] ?? ''), (string) ($f['label'] ?? '')];
            }, FormShape::fields($form))];
        };
        return $shape($sent) === $shape($saved);
    }

    public static function restoreForm(array $args): array
    {
        GravityForms::requireActive();
        StrictFlag::onlyArgs($args, ['form_id', 'index', 'expected_form_hash', 'dry_run']);
        $dryRun = StrictFlag::arg($args, 'dry_run');
        $current = GravityForms::form($args['form_id'] ?? null);
        $id = (int) $current['id'];
        $snapshot = GravityForms::snapshot(GravityForms::FORM_SNAPSHOTS, $id, $args['index'] ?? null, 'get_form');
        // Whether the form is active is not part of a snapshot: set_form_active changes that.
        foreach (['id', 'is_active', 'is_trash'] as $key) {
            if (array_key_exists($key, $current)) {
                $snapshot[$key] = $current[$key];
            }
        }
        $ids = function (array $form): array {
            return array_map('intval', array_column(FormShape::fields($form), 'id'));
        };
        $gone = array_values(array_diff($ids($current), $ids($snapshot)));
        $blocked = $gone === [] || self::entryTotal($id) === 0 ? [] : array_values(array_filter($gone, function ($fieldId) use ($current) {
            foreach ($current['fields'] as $field) {
                if ((int) $field['id'] === $fieldId) {
                    return !in_array((string) ($field['type'] ?? ''), FormShape::DISPLAY_ONLY, true);
                }
            }
            return false;
        }));
        if ($blocked !== []) {
            throw new ToolException(sprintf('Refused, nothing was changed: this snapshot is from before field(s) %s existed, and the form has entries with values for them. Remove those fields on purpose first (delete_form_fields), or pick a newer snapshot.', implode(', ', $blocked)));
        }
        $back = array_values(array_diff($ids($snapshot), $ids($current)));
        $report = [
            'dry_run' => $dryRun,
            'form_id' => $id,
            'restoring_index' => (int) $args['index'],
            'fields_coming_back' => $back,
            'fields_going_away' => $gone,
            'settings_changed' => self::settingsDiff($current, $snapshot),
            'notes' => $back === [] ? [] : ['Fields that come back are empty in the entries made since they were removed; entry values deleted with delete_form_fields do not come back.'],
        ];
        $hash = FormShape::hash($current);
        if ($dryRun) {
            return $report + ['form_hash' => $hash, 'next_step' => 'Nothing was changed. Call again without dry_run and with expected_form_hash to restore.'];
        }
        GravityForms::assertHash($args['expected_form_hash'] ?? null, $hash, 'expected_form_hash', 'get_form');
        GravityForms::need('update_form');
        GravityForms::pushSnapshot(GravityForms::FORM_SNAPSHOTS, $id, $current, 'restore_form ' . (int) $args['index'], GravityForms::FORM_SNAPSHOT_LIMIT);
        $saved = GravityForms::save($snapshot, $id);
        return $report + ['restored' => true, 'verified' => self::sameFields($snapshot, $saved), 'undo' => 'restore_form {"form_id": ' . $id . ', "index": 0, ...} undoes this restore.', 'form_hash' => FormShape::hash($saved)];
    }

    // ------------------------------------------------------------------------------------------------- delete fields

    /** @return array{form: array, fields: array<int, array>, entries: int} */
    private static function deletionPlan(array $args): array
    {
        GravityForms::requireActive();
        StrictFlag::onlyArgs($args, ['form_id', 'field_ids', 'delete_field_data', 'expected_form_hash']);
        $form = GravityForms::form($args['form_id'] ?? null);
        if (!StrictFlag::arg($args, 'delete_field_data')) {
            throw new ToolException('delete_form_fields removes the fields AND the values every entry holds for them. Pass delete_field_data: true to say that this is intended; to keep the values, keep the fields.');
        }
        $wanted = $args['field_ids'] ?? null;
        if (!is_array($wanted) || $wanted === [] || array_filter($wanted, 'is_int') !== $wanted) {
            throw new ToolException('"field_ids" must be a list of field ids (get_form lists them).');
        }
        $fields = [];
        foreach ($form['fields'] as $field) {
            if (in_array((int) $field['id'], $wanted, true)) {
                $fields[(int) $field['id']] = $field;
            }
        }
        $unknown = array_diff($wanted, array_keys($fields));
        if ($unknown !== []) {
            throw new ToolException(sprintf('Field(s) %s do not exist in form %d.', implode(', ', $unknown), (int) $form['id']));
        }
        if (count($fields) === count($form['fields'])) {
            throw new ToolException('A form needs at least one field; these are all of them.');
        }
        if (!GravityForms::has('delete_field_values', 'GFFormsModel') && !GravityForms::has('delete_field', 'GFFormsModel')) {
            throw new ToolException('The installed Gravity Forms offers neither GFFormsModel::delete_field_values() nor GFFormsModel::delete_field(), so the entry values cannot be removed here; nothing was changed. Delete the fields in the form editor (wp-admin > Forms).');
        }
        GravityForms::assertHash($args['expected_form_hash'] ?? null, FormShape::hash($form), 'expected_form_hash', 'get_form');
        return ['form' => $form, 'fields' => $fields, 'entries' => self::entryTotal((int) $form['id'])];
    }

    public static function previewDeleteFields(array $args): array
    {
        $plan = self::deletionPlan($args);
        $names = [];
        foreach ($plan['fields'] as $id => $field) {
            $names[] = $id . ' "' . ($field['label'] ?? '') . '" (' . ($field['type'] ?? '') . ')';
        }
        return [
            'summary' => sprintf('Delete %d field(s) from form %d "%s" together with the values that %d entr%s hold for them: %s. The entry values cannot be brought back; restore_form only brings back the empty fields.', count($names), (int) $plan['form']['id'], (string) ($plan['form']['title'] ?? ''), $plan['entries'], $plan['entries'] === 1 ? 'y' : 'ies', implode('; ', $names)),
            'fields' => $names,
            'entries_affected' => $plan['entries'],
            'also_affected' => self::danglingReferences($plan['form'], array_keys($plan['fields'])),
        ];
    }

    public static function deleteFields(array $args): array
    {
        $plan = self::deletionPlan($args);
        $form = $plan['form'];
        $id = (int) $form['id'];
        GravityForms::need('update_form');
        GravityForms::pushSnapshot(GravityForms::FORM_SNAPSHOTS, $id, $form, 'delete_form_fields', GravityForms::FORM_SNAPSHOT_LIMIT);
        $viaDeleteField = !GravityForms::has('delete_field_values', 'GFFormsModel');
        foreach (array_keys($plan['fields']) as $fieldId) {
            if ($viaDeleteField) {
                \GFFormsModel::delete_field($id, $fieldId); // removes the field and its entry values
            } else {
                \GFFormsModel::delete_field_values($id, $fieldId);
            }
        }
        $current = GravityForms::form($id);
        $current['fields'] = array_values(array_filter($current['fields'], function ($field) use ($plan) {
            return !isset($plan['fields'][(int) $field['id']]);
        }));
        $saved = GravityForms::save(FormShape::update($current, [])['form'], $id);
        return [
            'deleted_fields' => array_keys($plan['fields']),
            'entry_values_deleted' => true,
            'entries_affected' => $plan['entries'],
            'warnings' => self::danglingReferences($saved, array_keys($plan['fields'])),
            'undo' => 'restore_form {"form_id": ' . $id . ', "index": 0, ...} brings the field definitions back, not the deleted entry values.',
            'form_hash' => FormShape::hash($saved),
        ];
    }

    // ------------------------------------------------------------------------------------------------- active

    public static function setActive(array $args): array
    {
        GravityForms::requireActive();
        StrictFlag::onlyArgs($args, ['form_id', 'active']);
        $form = GravityForms::form($args['form_id'] ?? null);
        $id = (int) $form['id'];
        if (!array_key_exists('active', $args)) {
            throw new ToolException('"active" (true or false) is required.');
        }
        $active = StrictFlag::arg($args, 'active');
        if (!empty($form['is_active']) === $active) {
            return ['form_id' => $id, 'active' => $active, 'note' => 'Nothing to do: the form already is ' . ($active ? 'active' : 'inactive') . '.'];
        }
        if (GravityForms::has('update_form_property')) {
            $result = \GFAPI::update_form_property($id, 'is_active', $active ? 1 : 0);
            if (is_wp_error($result)) {
                throw new ToolException('Gravity Forms refused the change: ' . $result->get_error_message());
            }
        } else {
            GravityForms::need('update_form_active', 'GFFormsModel');
            \GFFormsModel::update_form_active($id, $active);
        }
        $now = GravityForms::form($id);
        $embeds = GravityForms::embeds();
        $out = ['form_id' => $id, 'active' => !empty($now['is_active']), 'verified' => !empty($now['is_active']) === $active, 'form_hash' => FormShape::hash($now)];
        if (!$active && !empty($embeds[$id])) {
            $out['warning'] = 'An inactive form shows nothing where it is embedded: ' . implode(', ', array_map(function ($p) {
                return '"' . $p['title'] . '" (' . $p['post_id'] . ')';
            }, array_slice($embeds[$id], 0, 5))) . '.';
        }
        $out['undo'] = 'set_form_active {"form_id": ' . $id . ', "active": ' . ($active ? 'false' : 'true') . '}';
        return $out;
    }

    // ------------------------------------------------------------------------------------------------- notifications

    /** @return array{form: array, notification: array, new_addresses: string[], is_new: bool} */
    private static function notificationPlan(array $args): array
    {
        GravityForms::requireActive();
        StrictFlag::onlyArgs($args, ['form_id', 'notification', 'expected_form_hash', 'dry_run']);
        $form = GravityForms::form($args['form_id'] ?? null);
        $input = $args['notification'] ?? null;
        $notifications = is_array($form['notifications'] ?? null) ? $form['notifications'] : [];
        $existing = null;
        $nid = is_array($input) && isset($input['id']) ? (string) $input['id'] : null;
        if ($nid !== null) {
            if (!isset($notifications[$nid]) || !is_array($notifications[$nid])) {
                throw new ToolException(sprintf('Notification %s does not exist in form %d (get_form lists them). Leave "id" out to add a notification.', json_encode($nid), (int) $form['id']));
            }
            $existing = $notifications[$nid];
        } else {
            $nid = self::newId($notifications);
        }
        $ids = self::fieldIds($form);
        $known = NotificationRules::knownAddresses(GravityForms::forms(), (string) get_option('admin_email', ''));
        $built = NotificationRules::applyNotification($existing, $input, $nid, $ids['email'], $ids['value'], $known, GravityForms::htmlCleaner());
        return ['form' => $form, 'notification' => $built['notification'], 'new_addresses' => $built['new_addresses'], 'is_new' => $existing === null];
    }

    public static function setNotification(array $args): array
    {
        $plan = self::notificationPlan($args);
        if ($plan['new_addresses'] !== []) {
            throw new ToolException(sprintf(
                'Refused, nothing was changed: %s is not used by any notification on this site yet, so form data would go to a new recipient. Use %s with the same arguments: it shows the user what will be sent where and asks for confirmation. Addresses already in use, {"type": "admin"} and {"type": "field"} need no confirmation.',
                implode(', ', $plan['new_addresses']),
                self::NEW_RECIPIENT_TOOL
            ));
        }
        return self::writeNotification($plan, $args, 'set_form_notification');
    }

    public static function previewNewRecipient(array $args): array
    {
        unset($args['dry_run']);
        $plan = self::notificationPlan($args);
        if ($plan['new_addresses'] === []) {
            throw new ToolException('This call adds no new recipient: every address is already used by a notification on this site (or it is the admin address or a form field). Use set_form_notification.');
        }
        GravityForms::assertHash($args['expected_form_hash'] ?? null, FormShape::hash($plan['form']), 'expected_form_hash', 'get_form');
        $personal = [];
        foreach ($plan['form']['fields'] as $field) {
            if (in_array((string) ($field['type'] ?? ''), ['email', 'phone', 'name', 'address'], true)) {
                $personal[] = (string) ($field['label'] ?? $field['type']);
            }
        }
        return [
            'summary' => sprintf('From now on every submission of form %d "%s" is e-mailed to %s, an address that receives no form data from this site yet (notification "%s").', (int) $plan['form']['id'], (string) ($plan['form']['title'] ?? ''), implode(', ', $plan['new_addresses']), (string) $plan['notification']['name']),
            'new_recipients' => $plan['new_addresses'],
            'message_template' => (string) $plan['notification']['message'],
            'personal_fields_in_this_form' => $personal,
        ];
    }

    public static function setNotificationNewRecipient(array $args): array
    {
        if (array_key_exists('dry_run', $args)) {
            throw new ToolException('This tool has no dry_run: its first call is the preview.');
        }
        $plan = self::notificationPlan($args);
        if ($plan['new_addresses'] === []) {
            throw new ToolException('This call adds no new recipient; use set_form_notification.');
        }
        return self::writeNotification($plan, $args, self::NEW_RECIPIENT_TOOL) + ['new_recipients' => $plan['new_addresses']];
    }

    private static function writeNotification(array $plan, array $args, string $source): array
    {
        $form = $plan['form'];
        $id = (int) $form['id'];
        $n = $plan['notification'];
        $dryRun = StrictFlag::arg($args, 'dry_run');
        $hash = FormShape::hash($form);
        $report = ['dry_run' => $dryRun, 'form_id' => $id, 'action' => $plan['is_new'] ? 'add' : 'change', 'notification' => NotificationRules::describeNotification($n)];
        if (!empty($n['isActive'])) {
            $report['effect'] = 'While active, this notification sends an e-mail on every "' . $n['event'] . '" of this form.';
        }
        if ($dryRun) {
            return $report + ['form_hash' => $hash, 'next_step' => 'Nothing was changed. Call again without dry_run and with expected_form_hash to apply.'];
        }
        GravityForms::assertHash($args['expected_form_hash'] ?? null, $hash, 'expected_form_hash', 'get_form');
        GravityForms::need('update_form');
        GravityForms::pushSnapshot(GravityForms::FORM_SNAPSHOTS, $id, $form, $source, GravityForms::FORM_SNAPSHOT_LIMIT);
        $form['notifications'] = is_array($form['notifications'] ?? null) ? $form['notifications'] : [];
        $form['notifications'][$n['id']] = $n;
        $saved = GravityForms::save($form, $id);
        $stored = $saved['notifications'][$n['id']] ?? null;
        return $report + [
            'verified' => is_array($stored) && (string) ($stored['to'] ?? '') === (string) $n['to'] && (string) ($stored['toType'] ?? '') === (string) $n['toType'],
            'undo' => 'restore_form {"form_id": ' . $id . ', "index": 0, ...}; or switch it off: set_form_notification {form_id, notification: {id: "' . $n['id'] . '", active: false}}.',
            'form_hash' => FormShape::hash($saved),
        ];
    }

    // ------------------------------------------------------------------------------------------------- confirmations

    public static function setConfirmation(array $args): array
    {
        GravityForms::requireActive();
        StrictFlag::onlyArgs($args, ['form_id', 'confirmation', 'expected_form_hash', 'dry_run']);
        $dryRun = StrictFlag::arg($args, 'dry_run');
        $form = GravityForms::form($args['form_id'] ?? null);
        $id = (int) $form['id'];
        $input = $args['confirmation'] ?? null;
        $confirmations = is_array($form['confirmations'] ?? null) ? $form['confirmations'] : [];
        $existing = null;
        $cid = is_array($input) && isset($input['id']) ? (string) $input['id'] : null;
        if ($cid !== null) {
            if (!isset($confirmations[$cid]) || !is_array($confirmations[$cid])) {
                throw new ToolException(sprintf('Confirmation %s does not exist in form %d (get_form lists them). Leave "id" out to add one.', json_encode($cid), $id));
            }
            $existing = $confirmations[$cid];
        } else {
            $cid = self::newId($confirmations);
        }
        $c = NotificationRules::applyConfirmation($existing, $input, $cid, self::fieldIds($form)['value'], GravityForms::htmlCleaner());
        self::checkConfirmation($c);
        $report = ['dry_run' => $dryRun, 'form_id' => $id, 'action' => $existing === null ? 'add' : 'change', 'confirmation' => NotificationRules::describeConfirmation($c)];
        if ($c['type'] === 'redirect') {
            $host = (string) parse_url((string) $c['url'], PHP_URL_HOST);
            if (NotificationRules::foreignDomain('x@' . $host, (string) parse_url(home_url('/'), PHP_URL_HOST)) !== null) {
                $report['warning'] = 'After submitting, visitors are sent to ' . $host . ', another site; a query_string with merge tags would hand their answers to that site.';
            }
        }
        $hash = FormShape::hash($form);
        if ($dryRun) {
            return $report + ['form_hash' => $hash, 'next_step' => 'Nothing was changed. Call again without dry_run and with expected_form_hash to apply.'];
        }
        GravityForms::assertHash($args['expected_form_hash'] ?? null, $hash, 'expected_form_hash', 'get_form');
        GravityForms::need('update_form');
        GravityForms::pushSnapshot(GravityForms::FORM_SNAPSHOTS, $id, $form, 'set_form_confirmation', GravityForms::FORM_SNAPSHOT_LIMIT);
        $form['confirmations'] = $confirmations;
        $form['confirmations'][$cid] = $c;
        $saved = GravityForms::save($form, $id);
        return $report + [
            'verified' => isset($saved['confirmations'][$cid]) && (string) ($saved['confirmations'][$cid]['type'] ?? '') === (string) $c['type'],
            'undo' => 'restore_form {"form_id": ' . $id . ', "index": 0, ...}',
            'form_hash' => FormShape::hash($saved),
        ];
    }

    // ------------------------------------------------------------------------------------------------- audit

    public static function audit(array $args): array
    {
        if (!GravityForms::active()) {
            return ['active' => false, 'note' => GravityForms::missingNote()];
        }
        StrictFlag::onlyArgs($args, ['form_id']);
        $forms = isset($args['form_id']) ? [GravityForms::form($args['form_id'])] : GravityForms::forms();
        $embeds = GravityForms::embeds();
        $captcha = in_array(true, GravityForms::captchaConfigured(), true);
        $ga = GravityForms::analyticsVersion() !== null;
        $host = (string) parse_url(home_url('/'), PHP_URL_HOST);
        $out = [];
        $total = 0;
        foreach ($forms as $form) {
            $id = (int) $form['id'];
            $feeds = 0;
            foreach ($ga ? GravityForms::feeds($id, AnalyticsRules::SLUG) : [] as $feed) {
                $feeds += !empty($feed['is_active']) ? 1 : 0;
            }
            $findings = FormAudit::findings($form, [
                'embedded' => $embeds === null ? null : ($embeds[$id] ?? []),
                'akismet' => GravityForms::akismet($id),
                'captcha_configured' => $captcha,
                'ga_active' => $ga,
                'ga_feeds' => $feeds,
                'site_host' => $host,
            ]);
            $total += count($findings);
            $out[] = ['form_id' => $id, 'title' => (string) ($form['title'] ?? ''), 'active' => !empty($form['is_active']), 'findings' => $findings];
        }
        return [
            'active' => true,
            'forms_checked' => count($out),
            'findings_total' => $total,
            'forms' => $out,
            'not_checked' => 'Whether notification e-mails really arrive (that depends on the site\'s mail setup), forms placed in widgets or PHP templates, and the legal side of consent.',
        ];
    }
}
