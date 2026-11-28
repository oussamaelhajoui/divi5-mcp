<?php
namespace Divi5Mcp\Wp\Acf;

use Divi5Mcp\Acf\FieldGroupRules;
use Divi5Mcp\Acf\ValueRules;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Site\RingBuffer;

/**
 * Advanced Custom Fields and Secure Custom Fields (one code path: both define the same acf_* functions). Field groups
 * are read and written with the plugin's own API (acf_get_field_groups, acf_get_fields, acf_import_field_group,
 * acf_delete_field_group), field values with acf_get_value, update_field and delete_field. Read against ACF 6.8.12
 * and SCF 6.9.10.
 */
final class Acf
{
    const GROUP_SNAPSHOTS = 'divi5_mcp_acf_group_snapshots';
    const VALUE_SNAPSHOTS = 'divi5_mcp_acf_value_snapshots';
    const MAX_SHOWN_FIELDS = 100;
    const SNAPSHOT_BYTES = 300000;
    const NEEDED = ['acf_get_field_groups', 'acf_get_field_group', 'acf_get_fields', 'acf_import_field_group', 'acf_delete_field_group', 'acf_get_value', 'update_field', 'delete_field'];

    /** @return array{name: string, slug: string, version: string}|null the active plugin, null when there is none */
    public static function plugin(): ?array
    {
        foreach (self::NEEDED as $function) {
            if (!function_exists($function)) {
                return null;
            }
        }
        $basename = defined('ACF_BASENAME') ? (string) constant('ACF_BASENAME') : '';
        $slug = strpos($basename, '/') !== false ? (string) substr($basename, 0, (int) strpos($basename, '/')) : 'advanced-custom-fields';
        $names = ['secure-custom-fields' => 'Secure Custom Fields', 'advanced-custom-fields-pro' => 'Advanced Custom Fields PRO'];
        return [
            'name' => $names[$slug] ?? 'Advanced Custom Fields',
            'slug' => $slug,
            'version' => defined('ACF_VERSION') ? (string) constant('ACF_VERSION') : '',
        ];
    }

    public static function requireActive(): array
    {
        $plugin = self::plugin();
        if ($plugin === null) {
            throw new ToolException('Neither Advanced Custom Fields nor Secure Custom Fields is active on this site, so there are no field groups. To get one: install_plugin {"slug": "advanced-custom-fields"} or {"slug": "secure-custom-fields"}, then activate_plugin (plugins group, switched off by default; an administrator enables it in wp-admin > Settings > Divi 5 MCP). Or install it in wp-admin > Plugins.');
        }
        return $plugin;
    }

    /** The plugin's own capability for managing field groups (manage_options unless a site changed it). */
    private static function requireManage(): void
    {
        $cap = function_exists('acf_get_setting') ? (string) acf_get_setting('capability') : '';
        if ($cap !== '' && !current_user_can($cap)) {
            throw new ToolException(sprintf('The connected WordPress user may not manage field groups (missing capability "%s").', $cap));
        }
    }

    // ------------------------------------------------------------------ field groups

    /** @return array<int, array> every group (database and local), ACF's own arrays */
    private static function rawGroups(): array
    {
        $groups = acf_get_field_groups();
        return is_array($groups) ? array_values(array_filter($groups, 'is_array')) : [];
    }

    private static function stateHash(): string
    {
        $rows = [];
        foreach (self::rawGroups() as $group) {
            $rows[] = [(string) ($group['key'] ?? ''), (string) ($group['title'] ?? ''), (int) ($group['modified'] ?? 0), !empty($group['active'])];
        }
        return FieldGroupRules::hash($rows);
    }

    /** A group with its fields nested, as ACF exports it; null when there is none with this key. */
    public static function export(string $key): ?array
    {
        if (preg_match(FieldGroupRules::GROUP_KEY, $key) !== 1) {
            return null;
        }
        $group = acf_get_field_group($key);
        if (!is_array($group)) {
            return null;
        }
        $fields = acf_get_fields($group);
        $group['fields'] = is_array($fields) ? $fields : [];
        $export = function_exists('acf_prepare_field_group_for_export') ? acf_prepare_field_group_for_export($group) : $group;
        $export = is_array($export) ? $export : $group;
        $export['key'] = (string) $group['key'];
        return $export;
    }

    /** Where a group is stored: "database", or "local (json|php)" for groups defined in files or code. */
    private static function source(array $group): string
    {
        if (!empty($group['ID'])) {
            return 'database';
        }
        return 'local' . (isset($group['local']) && is_string($group['local']) ? ' (' . $group['local'] . ')' : '');
    }

    public static function listGroups(array $args): array
    {
        $plugin = self::plugin();
        if ($plugin === null) {
            try {
                self::requireActive();
            } catch (ToolException $e) {
                return ['active' => false, 'field_groups' => [], 'note' => $e->getMessage()];
            }
        }
        $items = [];
        foreach (self::rawGroups() as $group) {
            $fields = acf_get_fields($group);
            $names = [];
            foreach (is_array($fields) ? $fields : [] as $field) {
                if (is_array($field) && (string) ($field['name'] ?? '') !== '') {
                    $names[] = (string) $field['name'];
                }
            }
            $items[] = [
                'key' => (string) ($group['key'] ?? ''),
                'title' => (string) ($group['title'] ?? ''),
                'active' => !empty($group['active']),
                'source' => self::source($group),
                'field_count' => count($names),
                'fields' => array_slice($names, 0, 30),
                'location' => FieldGroupRules::view($group)['location'],
            ];
        }
        return [
            'active' => true,
            'plugin' => $plugin,
            'state_hash' => self::stateHash(),
            'field_groups' => $items,
            'group_snapshots' => self::snapshotList(self::GROUP_SNAPSHOTS),
            'supported_field_types' => FieldGroupRules::supportedTypes(),
            'note' => 'save_field_group creates or changes a group; get_field_group shows one in the shape save_field_group takes. Groups with source "local" are defined in theme or plugin files and cannot be changed here.',
        ];
    }

    public static function getGroup(array $args): array
    {
        $plugin = self::requireActive();
        $key = isset($args['key']) && is_string($args['key']) ? $args['key'] : '';
        $export = self::export($key);
        if ($export === null) {
            throw new ToolException(sprintf('No field group with key "%s". list_field_groups shows the keys.', $key));
        }
        $raw = acf_get_field_group($key);
        return [
            'plugin' => $plugin,
            'state_hash' => self::stateHash(),
            'source' => self::source(is_array($raw) ? $raw : []),
            'field_group' => FieldGroupRules::view($export),
            'note' => 'To change it: send this object (changed) as "definition" to save_field_group. Fields the definition leaves out are removed from the group; their stored values stay in the database. Field names are the meta keys.',
        ];
    }

    public static function saveGroup(array $args): array
    {
        self::requireActive();
        self::requireManage();
        $definition = $args['definition'] ?? null;
        $dryRun = self::flag($args, 'dry_run');
        $key = is_array($definition) && isset($definition['key']) && is_string($definition['key']) ? $definition['key'] : '';
        $existing = $key !== '' ? self::export($key) : null;
        if ($existing !== null) {
            $raw = acf_get_field_group($key);
            if (!is_array($raw) || empty($raw['ID'])) {
                throw new ToolException(sprintf('Field group "%s" is defined in theme or plugin files (local), not in the database, so it cannot be changed here. Nothing was saved.', $key));
            }
        }
        try {
            $built = FieldGroupRules::build($definition, $existing, [self::class, 'newKey']);
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
        $plan = [
            'action' => $existing === null ? 'create' : 'update',
            'key' => $built['group']['key'],
            'title' => $built['group']['title'],
            'fields' => $built['fields'],
        ];
        if ($dryRun) {
            return ['dry_run' => true, 'saved' => false, 'state_hash' => self::stateHash(), 'plan' => $plan, 'summary' => 'Nothing was saved. Call again without dry_run and with expected_state_hash to save.'];
        }
        self::assertHash($args);
        self::snapshot(self::GROUP_SNAPSHOTS, ['key' => $built['group']['key'], 'title' => $built['group']['title'], 'group' => $existing, 'reason' => 'save_field_group']);
        $stored = self::import($built['group']);
        $view = FieldGroupRules::view($stored);
        $verified = self::sameFields($built['group']['fields'], $stored['fields'] ?? []);
        return [
            'saved' => true,
            'verified' => $verified,
            'state_hash' => self::stateHash(),
            'plan' => $plan,
            'field_group' => $view,
            'snapshot' => 'The state before this write was snapshotted (index 0); restore_field_group brings it back.',
            'summary' => $verified ? 'The field group was saved and read back from the plugin.' : 'The field group was saved, but reading it back gave other fields than asked: compare field_group with your definition.',
        ];
    }

    /** Writes a validated group through acf_import_field_group and returns it as stored. */
    private static function import(array $group): array
    {
        $post = function_exists('acf_get_field_group_post') ? acf_get_field_group_post($group['key']) : null;
        if ($post instanceof \WP_Post) {
            $group['ID'] = (int) $post->ID;
        }
        $result = acf_import_field_group($group);
        $stored = self::export((string) $group['key']);
        if (!is_array($result) || $stored === null) {
            throw new ToolException('The custom fields plugin did not store the field group. Nothing else was changed.');
        }
        return $stored;
    }

    /** @param mixed $a @param mixed $b */
    private static function sameFields($a, $b): bool
    {
        $shape = static function ($fields) use (&$shape): array {
            $out = [];
            foreach (is_array($fields) ? $fields : [] as $field) {
                if (is_array($field)) {
                    $out[] = [(string) ($field['key'] ?? ''), (string) ($field['name'] ?? ''), (string) ($field['type'] ?? ''), $shape($field['sub_fields'] ?? [])];
                }
            }
            return $out;
        };
        return $shape($a) === $shape($b);
    }

    public static function newKey(string $prefix): string
    {
        return $prefix . substr(md5(uniqid((string) wp_rand(), true)), 0, 13);
    }

    /** Preview of delete_field_group. */
    public static function previewDelete(array $args): array
    {
        self::requireActive();
        self::requireManage();
        [$key, $export] = self::deletable($args);
        $names = [];
        foreach (FieldGroupRules::view($export)['fields'] as $field) {
            $names[] = $field['name'] !== '' ? $field['name'] : $field['label'];
        }
        return [
            'summary' => sprintf('Field group "%s" (%s) and its %d field definition(s) would be deleted permanently. The values already stored on posts stay in the database but are no longer shown or editable in wp-admin. A snapshot is kept for restore_field_group.', (string) $export['title'], $key, count($names)),
            'fields' => $names,
        ];
    }

    public static function deleteGroup(array $args): array
    {
        self::requireActive();
        self::requireManage();
        [$key, $export] = self::deletable($args);
        self::snapshot(self::GROUP_SNAPSHOTS, ['key' => $key, 'title' => (string) $export['title'], 'group' => $export, 'reason' => 'delete_field_group']);
        $ok = acf_delete_field_group($key);
        $gone = self::export($key) === null;
        return [
            'deleted' => (bool) $ok && $gone,
            'verified' => $gone,
            'state_hash' => self::stateHash(),
            'note' => 'The field definitions are gone; stored values on posts were not touched. restore_field_group {index: 0} brings the group back.',
        ];
    }

    /** @return array{0: string, 1: array} */
    private static function deletable(array $args): array
    {
        $key = isset($args['key']) && is_string($args['key']) ? $args['key'] : '';
        $export = self::export($key);
        if ($export === null) {
            throw new ToolException(sprintf('No field group with key "%s". list_field_groups shows the keys.', $key));
        }
        $raw = acf_get_field_group($key);
        if (!is_array($raw) || empty($raw['ID'])) {
            throw new ToolException(sprintf('Field group "%s" is defined in theme or plugin files (local), so it cannot be deleted here.', $key));
        }
        return [$key, $export];
    }

    public static function restoreGroup(array $args): array
    {
        self::requireActive();
        self::requireManage();
        $entry = RingBuffer::get(self::history(self::GROUP_SNAPSHOTS), isset($args['index']) && is_numeric($args['index']) ? (int) $args['index'] : -1);
        if ($entry === null) {
            throw new ToolException(sprintf('No field group snapshot with that index; there are %d (0 = newest). list_field_groups lists them.', count(self::history(self::GROUP_SNAPSHOTS))));
        }
        $key = (string) ($entry['key'] ?? '');
        if (!isset($entry['group']) || !is_array($entry['group'])) {
            throw new ToolException(sprintf('Before that write there was no field group "%s", so there is nothing to put back. Use delete_field_group to remove it.', $key));
        }
        $current = self::export($key);
        if (self::flag($args, 'dry_run')) {
            return ['dry_run' => true, 'restored' => false, 'state_hash' => self::stateHash(), 'would_restore' => FieldGroupRules::view($entry['group']), 'current' => $current === null ? null : FieldGroupRules::view($current)];
        }
        self::assertHash($args);
        self::snapshot(self::GROUP_SNAPSHOTS, ['key' => $key, 'title' => (string) ($entry['title'] ?? ''), 'group' => $current, 'reason' => 'before restore_field_group']);
        $group = $entry['group'];
        $group['key'] = $key;
        unset($group['ID']);
        $stored = self::import($group);
        return [
            'restored' => true,
            'verified' => self::sameFields($group['fields'] ?? [], $stored['fields'] ?? []),
            'state_hash' => self::stateHash(),
            'field_group' => FieldGroupRules::view($stored),
        ];
    }

    // ------------------------------------------------------------------ field values of a post

    private static function editablePost(array $args): \WP_Post
    {
        $id = isset($args['post_id']) && is_numeric($args['post_id']) ? (int) $args['post_id'] : 0;
        $post = $id > 0 ? get_post($id) : null;
        if (!$post || in_array((string) $post->post_type, ['revision', 'acf-field-group', 'acf-field'], true)) {
            throw new ToolException(sprintf('No post with ID %d. Use list_content to find valid IDs.', $id));
        }
        if (!current_user_can('edit_post', $post->ID)) {
            throw new ToolException(sprintf('You may not edit post %d, so its field values cannot be read or changed through this tool.', $post->ID));
        }
        return $post;
    }

    /**
     * The fields that apply to a post, by ACF's own location rules.
     *
     * @return array<int, array{group: array, fields: array[]}>
     */
    private static function fieldsFor(int $postId): array
    {
        $out = [];
        $groups = acf_get_field_groups(['post_id' => $postId]);
        foreach (is_array($groups) ? $groups : [] as $group) {
            if (!is_array($group)) {
                continue;
            }
            $fields = acf_get_fields($group);
            $out[] = ['group' => $group, 'fields' => is_array($fields) ? array_values(array_filter($fields, 'is_array')) : []];
        }
        return $out;
    }

    /** Hash of the visible raw values of a post, for expected_state_hash. */
    private static function valueHash(int $postId, array $sets): string
    {
        $rows = [];
        foreach ($sets as $set) {
            foreach ($set['fields'] as $field) {
                $type = (string) ($field['type'] ?? '');
                if (!isset(ValueRules::HIDDEN_TYPES[$type]) && !in_array($type, ValueRules::NO_VALUE_TYPES, true)) {
                    $rows[(string) $field['key']] = self::comparable(self::strip($field, acf_get_value($postId, $field)));
                }
            }
        }
        return FieldGroupRules::hash($rows);
    }

    /** A group value without its user and password sub fields. */
    private static function strip(array $field, $raw)
    {
        if ((string) ($field['type'] ?? '') !== 'group' || !is_array($raw)) {
            return $raw;
        }
        foreach (isset($field['sub_fields']) && is_array($field['sub_fields']) ? $field['sub_fields'] : [] as $sub) {
            $key = (string) ($sub['key'] ?? '');
            if (isset(ValueRules::HIDDEN_TYPES[(string) ($sub['type'] ?? '')])) {
                unset($raw[$key]);
            } elseif (array_key_exists($key, $raw)) {
                $raw[$key] = self::strip($sub, $raw[$key]);
            }
        }
        return $raw;
    }

    /** @param mixed $value @return mixed scalars as strings, so "5" and 5 compare equal */
    private static function comparable($value)
    {
        if (is_array($value)) {
            return array_map([self::class, 'comparable'], $value);
        }
        if ($value === null || $value === false) {
            return '';
        }
        return is_scalar($value) ? (string) $value : '';
    }

    public static function getValues(array $args): array
    {
        $plugin = self::requireActive();
        $post = self::editablePost($args);
        $sets = self::fieldsFor((int) $post->ID);
        $only = isset($args['group_key']) && is_string($args['group_key']) ? $args['group_key'] : '';
        $groups = [];
        $shown = 0;
        $truncated = false;
        foreach ($sets as $set) {
            if ($only !== '' && (string) ($set['group']['key'] ?? '') !== $only) {
                continue;
            }
            $rows = [];
            foreach ($set['fields'] as $field) {
                if ($shown >= self::MAX_SHOWN_FIELDS) {
                    $truncated = true;
                    break;
                }
                $row = ValueRules::shown($field, acf_get_value((int) $post->ID, $field));
                if ($row !== null) {
                    $rows[] = $row;
                    $shown++;
                }
            }
            $groups[] = ['key' => (string) ($set['group']['key'] ?? ''), 'title' => (string) ($set['group']['title'] ?? ''), 'fields' => $rows];
        }
        $out = [
            'plugin' => $plugin,
            'post_id' => (int) $post->ID,
            'post_type' => (string) $post->post_type,
            'title' => (string) $post->post_title,
            'state_hash' => self::valueHash((int) $post->ID, $sets),
            'groups' => $groups,
            'value_snapshots' => self::snapshotList(self::VALUE_SNAPSHOTS),
            'note' => 'Raw stored values (IDs for images, posts and terms; Ymd for dates). Values of user and password fields are never shown; long texts are cut at ' . ValueRules::SHOW_TEXT . ' characters. Field values can hold personal data: repeat only what the task needs.',
        ];
        if ($truncated) {
            $out['truncated'] = sprintf('Only the first %d fields are shown; pass group_key to read one group.', self::MAX_SHOWN_FIELDS);
        }
        if (count($groups) === 0) {
            $out['note'] = $only !== '' ? sprintf('Field group "%s" does not apply to this post (its location rules do not match).', $only) : 'No field group applies to this post (location rules). list_field_groups shows where each group shows.';
        }
        return $out;
    }

    public static function setValues(array $args): array
    {
        self::requireActive();
        $post = self::editablePost($args);
        $postId = (int) $post->ID;
        $values = $args['values'] ?? null;
        if (!is_array($values) || $values === [] || array_keys($values) === range(0, count($values) - 1)) {
            throw new ToolException('"values" is required: an object {field name or key: value}; null clears a field.');
        }
        if (count($values) > ValueRules::MAX_FIELDS_PER_CALL) {
            throw new ToolException(sprintf('At most %d fields per call.', ValueRules::MAX_FIELDS_PER_CALL));
        }
        $sets = self::fieldsFor($postId);
        $byKey = [];
        $byName = [];
        foreach ($sets as $set) {
            foreach ($set['fields'] as $field) {
                $byKey[(string) $field['key']] = $field;
                if ((string) ($field['name'] ?? '') !== '') {
                    $byName[(string) $field['name']][] = $field;
                }
            }
        }
        $errors = [];
        $writes = [];
        foreach ($values as $selector => $value) {
            $selector = (string) $selector;
            $field = $byKey[$selector] ?? null;
            if ($field === null && isset($byName[$selector])) {
                if (count($byName[$selector]) > 1) {
                    $errors[] = sprintf('"%s" is the name of %d fields on this post; use the field key (get_field_values shows it).', $selector, count($byName[$selector]));
                    continue;
                }
                $field = $byName[$selector][0];
            }
            if ($field === null) {
                $errors[] = sprintf('"%s" is not a field of this post. get_field_values lists the fields that apply to it.', $selector);
                continue;
            }
            if (isset($writes[(string) $field['key']])) {
                $errors[] = sprintf('"%s" is given twice (once by name, once by key).', $selector);
                continue;
            }
            try {
                $clean = $value === null ? null : ValueRules::coerce($field, $value);
                if ($clean !== null) {
                    self::assertTargetsExist($field, $clean);
                }
            } catch (\InvalidArgumentException $e) {
                $errors[] = sprintf('"%s": %s', $selector, $e->getMessage());
                continue;
            }
            if ($value === null && !isset(FieldGroupRules::TYPES[(string) ($field['type'] ?? '')])) {
                $errors[] = sprintf('"%s": this tool does not change %s fields.', $selector, (string) ($field['type'] ?? ''));
                continue;
            }
            $writes[(string) $field['key']] = ['field' => $field, 'value' => $clean];
        }
        if (count($errors) > 0) {
            throw new ToolException("The values are not valid:\n- " . implode("\n- ", $errors) . "\nNothing was saved.");
        }
        $plan = [];
        $previous = [];
        foreach ($writes as $key => $write) {
            $before = self::strip($write['field'], acf_get_value($postId, $write['field']));
            $previous[$key] = $before;
            $plan[] = [
                'name' => (string) $write['field']['name'],
                'key' => $key,
                'type' => (string) $write['field']['type'],
                'action' => $write['value'] === null ? 'clear' : (ValueRules::isEmpty($before) ? 'set' : 'change'),
            ];
        }
        $hash = self::valueHash($postId, $sets);
        if (self::flag($args, 'dry_run')) {
            return ['dry_run' => true, 'saved' => false, 'post_id' => $postId, 'state_hash' => $hash, 'plan' => $plan, 'summary' => count($plan) . ' field(s) would change. Nothing was saved.'];
        }
        $expected = isset($args['expected_state_hash']) && is_string($args['expected_state_hash']) ? $args['expected_state_hash'] : '';
        if ($expected === '' || $expected !== $hash) {
            throw new ToolException('The field values of this post changed since you read them, or expected_state_hash is missing. Call get_field_values again and pass its state_hash. Nothing was saved.');
        }
        self::snapshot(self::VALUE_SNAPSHOTS, ['post_id' => $postId, 'values' => $previous, 'reason' => 'set_field_values']);
        $failed = self::write($postId, $writes, $plan);
        return [
            'saved' => count($failed) === 0,
            'verified' => count($failed) === 0,
            'post_id' => $postId,
            'state_hash' => self::valueHash($postId, self::fieldsFor($postId)),
            'fields' => $plan,
            'not_saved' => $failed,
            'snapshot' => 'The previous values were snapshotted (index 0); restore_field_values puts them back.',
        ];
    }

    /**
     * @param array<string, array{field: array, value: mixed}> $writes
     * @param array[] $plan rows get "verified"
     * @return string[] names of the fields that did not read back as written
     */
    private static function write(int $postId, array $writes, array &$plan): array
    {
        $failed = [];
        $n = 0;
        foreach ($writes as $key => $write) {
            $isGroup = (string) ($write['field']['type'] ?? '') === 'group';
            $value = $write['value'] === null && $isGroup ? self::emptyGroup($write['field']) : $write['value'];
            if ($value === null) {
                delete_field($key, $postId);
                // ACF answers a missing value with the field's default, so look at the stored meta itself.
                $ok = !metadata_exists('post', $postId, (string) $write['field']['name']);
            } else {
                update_field($key, $value, $postId);
                $ok = self::holds($write['field'], acf_get_value($postId, $write['field']), $value);
            }
            if (isset($plan[$n])) {
                $plan[$n]['verified'] = $ok;
            }
            if (!$ok) {
                $failed[] = (string) $write['field']['name'];
            }
            $n++;
        }
        return $failed;
    }

    /**
     * Clearing a group writes an empty value to each of its sub fields, except user and password sub fields:
     * delete_field on the group would remove those too.
     */
    private static function emptyGroup(array $field): array
    {
        $out = [];
        foreach (isset($field['sub_fields']) && is_array($field['sub_fields']) ? $field['sub_fields'] : [] as $sub) {
            $type = is_array($sub) ? (string) ($sub['type'] ?? '') : '';
            if (!is_array($sub) || isset(ValueRules::HIDDEN_TYPES[$type]) || in_array($type, ValueRules::NO_VALUE_TYPES, true)) {
                continue;
            }
            $out[(string) $sub['key']] = $type === 'group' ? self::emptyGroup($sub) : '';
        }
        return $out;
    }

    /** A cleared group reads back as an array of empty sub values. */
    private static function flat($value)
    {
        if (!is_array($value)) {
            return $value;
        }
        foreach ($value as $item) {
            if (!ValueRules::isEmpty(self::flat($item))) {
                return $value;
            }
        }
        return [];
    }

    /** Whether the stored value holds what was written (a group write only names some sub fields). */
    private static function holds(array $field, $stored, $written): bool
    {
        if ((string) ($field['type'] ?? '') === 'group' && is_array($written)) {
            foreach ($written as $key => $value) {
                if (!is_array($stored) || self::comparable($stored[$key] ?? null) !== self::comparable($value)) {
                    return false;
                }
            }
            return true;
        }
        return self::comparable($stored) === self::comparable($written);
    }

    /** IDs must point at something of the right kind on this site. */
    private static function assertTargetsExist(array $field, $value): void
    {
        $type = (string) ($field['type'] ?? '');
        $ids = is_array($value) ? $value : [$value];
        if ($type === 'image' || $type === 'file') {
            foreach ($ids as $id) {
                $post = get_post((int) $id);
                if (!$post || (string) $post->post_type !== 'attachment' || ($type === 'image' && !wp_attachment_is_image((int) $id))) {
                    throw new \InvalidArgumentException(sprintf('%d is not %s in the media library.', (int) $id, $type === 'image' ? 'an image' : 'a file'));
                }
            }
        } elseif (in_array($type, ['post_object', 'page_link', 'relationship'], true)) {
            foreach ($ids as $id) {
                $post = get_post((int) $id);
                if (!$post || in_array((string) $post->post_status, ['trash', 'auto-draft'], true)) {
                    throw new \InvalidArgumentException(sprintf('there is no post with ID %d.', (int) $id));
                }
            }
        } elseif ($type === 'taxonomy') {
            foreach ($ids as $id) {
                $term = get_term((int) $id, (string) ($field['taxonomy'] ?? ''));
                if (!$term || is_wp_error($term)) {
                    throw new \InvalidArgumentException(sprintf('there is no term with ID %d in taxonomy "%s".', (int) $id, (string) ($field['taxonomy'] ?? '')));
                }
            }
        } elseif ($type === 'group' && is_array($value)) {
            foreach (isset($field['sub_fields']) && is_array($field['sub_fields']) ? $field['sub_fields'] : [] as $sub) {
                if (is_array($sub) && array_key_exists((string) ($sub['key'] ?? ''), $value) && $value[(string) $sub['key']] !== '') {
                    self::assertTargetsExist($sub, $value[(string) $sub['key']]);
                }
            }
        }
    }

    public static function restoreValues(array $args): array
    {
        self::requireActive();
        $entry = RingBuffer::get(self::history(self::VALUE_SNAPSHOTS), isset($args['index']) && is_numeric($args['index']) ? (int) $args['index'] : -1);
        if ($entry === null) {
            throw new ToolException(sprintf('No field value snapshot with that index; there are %d (0 = newest). get_field_values lists them.', count(self::history(self::VALUE_SNAPSHOTS))));
        }
        $post = self::editablePost(['post_id' => (int) ($entry['post_id'] ?? 0)]);
        $postId = (int) $post->ID;
        $writes = [];
        $plan = [];
        $skipped = [];
        foreach (is_array($entry['values'] ?? null) ? $entry['values'] : [] as $key => $value) {
            $field = function_exists('acf_get_field') ? acf_get_field((string) $key) : null;
            if (!is_array($field) || isset(ValueRules::HIDDEN_TYPES[(string) ($field['type'] ?? '')])) {
                $skipped[] = (string) $key;
                continue;
            }
            $writes[(string) $key] = ['field' => $field, 'value' => ValueRules::isEmpty(self::flat($value)) ? null : $value];
            $plan[] = ['name' => (string) $field['name'], 'key' => (string) $key, 'type' => (string) $field['type'], 'action' => 'restore'];
        }
        if (self::flag($args, 'dry_run')) {
            return ['dry_run' => true, 'restored' => false, 'post_id' => $postId, 'fields' => $plan, 'skipped_fields_that_no_longer_exist' => $skipped];
        }
        $current = [];
        foreach ($writes as $key => $write) {
            $current[$key] = self::strip($write['field'], acf_get_value($postId, $write['field']));
        }
        self::snapshot(self::VALUE_SNAPSHOTS, ['post_id' => $postId, 'values' => $current, 'reason' => 'before restore_field_values']);
        $failed = self::write($postId, $writes, $plan);
        return [
            'restored' => count($failed) === 0,
            'verified' => count($failed) === 0,
            'post_id' => $postId,
            'state_hash' => self::valueHash($postId, self::fieldsFor($postId)),
            'fields' => $plan,
            'not_restored' => $failed,
            'skipped_fields_that_no_longer_exist' => $skipped,
        ];
    }

    // ------------------------------------------------------------------ binding to Divi dynamic content

    public static function binding(array $args): array
    {
        $plugin = self::requireActive();
        $selector = isset($args['field']) && is_string($args['field']) ? trim($args['field']) : '';
        if ($selector === '') {
            throw new ToolException('"field" is required: a field name or key (list_field_groups / get_field_group show them).');
        }
        $matches = [];
        foreach (self::rawGroups() as $group) {
            $fields = acf_get_fields($group);
            self::findFields(is_array($fields) ? $fields : [], $selector, '', (string) ($group['title'] ?? ''), (string) ($group['key'] ?? ''), $matches);
        }
        if (count($matches) === 0) {
            throw new ToolException(sprintf('No field with name or key "%s". list_field_groups shows the field names.', $selector));
        }
        return [
            'plugin' => $plugin,
            'matches' => $matches,
            'how_to_use' => [
                'A token replaces a text value of a module: update_module {attrs: {"content": {"innerContent": {"desktop": {"value": "<token>"}}}}} on a divi/text, or the title, button text or link URL of another module. For an image: the src value of the image element.',
                'The token shows the field of the post being viewed. In a Theme Builder body template that is the page or post the template is used on; inside a Loop the looped post.',
                'settings.before and settings.after wrap the value with fixed text.',
                'Divi hides custom fields from users without its "Dynamic Content Custom Fields" role permission while editing; visitors always get the value.',
            ],
            'note' => 'Token shape from the Divi 5.18.2 source (DynamicContentOptionPostMetaKey.php: name "custom_meta_<meta key>"). Not verified against a running Divi here: check get_preview_link on a post that has a value.',
        ];
    }

    private static function findFields(array $fields, string $selector, string $prefix, string $groupTitle, string $groupKey, array &$matches): void
    {
        foreach ($fields as $field) {
            if (!is_array($field)) {
                continue;
            }
            $name = (string) ($field['name'] ?? '');
            $type = (string) ($field['type'] ?? '');
            $metaKey = $prefix . $name;
            if ($name !== '' && ($name === $selector || $metaKey === $selector || (string) ($field['key'] ?? '') === $selector) && count($matches) < 20) {
                $row = [
                    'field_group' => $groupTitle,
                    'field_group_key' => $groupKey,
                    'key' => (string) ($field['key'] ?? ''),
                    'label' => (string) ($field['label'] ?? ''),
                    'type' => $type,
                    'meta_key' => $metaKey,
                    'note' => ValueRules::bindingNote($type),
                ];
                if ($type !== 'group' && !isset(ValueRules::HIDDEN_TYPES[$type]) && !in_array($type, ValueRules::NO_VALUE_TYPES, true) && preg_match('/^[A-Za-z0-9_-]+\z/', $metaKey) === 1) {
                    $row['token'] = ValueRules::bindingToken($metaKey);
                }
                $matches[] = $row;
            }
            if ($type === 'group' && isset($field['sub_fields']) && is_array($field['sub_fields'])) {
                self::findFields($field['sub_fields'], $selector, $metaKey . '_', $groupTitle, $groupKey, $matches);
            }
        }
    }

    // ------------------------------------------------------------------ moving groups between sites

    /**
     * Every database field group as a definition save_field_group accepts.
     *
     * @return array<int, array{definition: array, left_out: string[]}>
     */
    public static function definitions(): array
    {
        $out = [];
        foreach (self::rawGroups() as $group) {
            if (empty($group['ID'])) {
                continue;
            }
            $export = self::export((string) ($group['key'] ?? ''));
            if ($export !== null) {
                $out[] = FieldGroupRules::definition($export);
            }
        }
        return $out;
    }

    /**
     * Imports one definition from another site. Returns what happened: "add", "replace" or "skip".
     *
     * @return array{key: string, title: string, action: string, reason?: string, fields?: array}
     */
    public static function importDefinition(array $definition, bool $replace, bool $dryRun): array
    {
        self::requireActive();
        self::requireManage();
        $key = isset($definition['key']) && is_string($definition['key']) ? $definition['key'] : '';
        $title = isset($definition['title']) && is_string($definition['title']) ? $definition['title'] : '';
        $existing = $key !== '' ? self::export($key) : null;
        if ($existing !== null && !$replace) {
            return ['key' => $key, 'title' => $title, 'action' => 'skip', 'reason' => 'a field group with this key exists'];
        }
        if ($existing !== null) {
            $raw = acf_get_field_group($key);
            if (!is_array($raw) || empty($raw['ID'])) {
                return ['key' => $key, 'title' => $title, 'action' => 'skip', 'reason' => 'the group is defined in files (local) on this site'];
            }
        }
        try {
            $built = FieldGroupRules::build($definition, $existing, [self::class, 'newKey']);
        } catch (\InvalidArgumentException $e) {
            return ['key' => $key, 'title' => $title, 'action' => 'skip', 'reason' => $e->getMessage()];
        }
        $row = ['key' => $built['group']['key'], 'title' => $built['group']['title'], 'action' => $existing === null ? 'add' : 'replace', 'fields' => $built['fields']];
        if (!$dryRun) {
            self::snapshot(self::GROUP_SNAPSHOTS, ['key' => $row['key'], 'title' => $row['title'], 'group' => $existing, 'reason' => 'import_design_bundle']);
            self::import($built['group']);
        }
        return $row;
    }

    /** A value for the bundle's state hash: every group with its modification time. */
    public static function stateForHash(): string
    {
        return self::plugin() === null ? 'inactive' : self::stateHash();
    }

    // ------------------------------------------------------------------ snapshots

    /** @return array<int, array> newest first */
    private static function history(string $option): array
    {
        $stored = get_option($option, []);
        return is_array($stored) ? array_values(array_filter($stored, 'is_array')) : [];
    }

    private static function snapshot(string $option, array $entry): void
    {
        $user = wp_get_current_user();
        $entry += ['time' => time(), 'user_login' => (string) $user->user_login];
        $list = RingBuffer::push(self::history($option), $entry);
        // Keep the option small: drop the oldest snapshots while it is too big.
        while (count($list) > 1 && strlen((string) wp_json_encode($list)) > self::SNAPSHOT_BYTES) {
            array_pop($list);
        }
        update_option($option, $list, false);
    }

    /** @return array<int, array<string, mixed>> index, time and what it holds; never the values */
    private static function snapshotList(string $option): array
    {
        $out = [];
        foreach (self::history($option) as $index => $entry) {
            $row = ['index' => $index, 'time' => gmdate('c', (int) ($entry['time'] ?? 0)), 'reason' => (string) ($entry['reason'] ?? '')];
            if ($option === self::GROUP_SNAPSHOTS) {
                $row['key'] = (string) ($entry['key'] ?? '');
                $row['title'] = (string) ($entry['title'] ?? '');
                $row['existed_before'] = isset($entry['group']) && is_array($entry['group']);
            } else {
                $row['post_id'] = (int) ($entry['post_id'] ?? 0);
                $row['field_count'] = is_array($entry['values'] ?? null) ? count($entry['values']) : 0;
            }
            $out[] = $row;
        }
        return $out;
    }

    private static function assertHash(array $args): void
    {
        $expected = isset($args['expected_state_hash']) && is_string($args['expected_state_hash']) ? $args['expected_state_hash'] : '';
        if ($expected === '' || $expected !== self::stateHash()) {
            throw new ToolException('The field groups changed since you read them, or expected_state_hash is missing. Call list_field_groups again and pass its state_hash. Nothing was saved.');
        }
    }

    private static function flag(array $args, string $key): bool
    {
        return isset($args[$key]) && filter_var($args[$key], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === true;
    }
}
