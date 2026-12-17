<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Acf\FieldGroupRules;
use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\Acf\Acf;

/**
 * Custom fields with Advanced Custom Fields or Secure Custom Fields: field groups (group "acf", on by default) and
 * the field values of posts (group "acf_values", off by default because values can hold personal data, like the
 * form entries group). Every tool works without the plugin: it then says so and how to get it.
 */
final class AcfTools extends AbstractToolProvider
{
    const GROUP = 'acf';
    const VALUES_GROUP = 'acf_values';

    public static function groups(): array
    {
        return [self::GROUP => true, self::VALUES_GROUP => false];
    }

    public static function supportedPlugins(): array
    {
        $summary = 'Lists, creates, changes, deletes and restores field groups from a checked definition; reads and sets the field values of a post (switched off by default); gives the Divi dynamic-content token for a field.';
        return [
            ['name' => 'Advanced Custom Fields', 'slug' => 'advanced-custom-fields', 'tested' => '6.8.13.1', 'summary' => $summary],
            ['name' => 'Secure Custom Fields', 'slug' => 'secure-custom-fields', 'tested' => '6.9.12', 'summary' => $summary],
        ];
    }

    public static function guideSections(): array
    {
        return [[
            'id' => 'custom_fields',
            'title' => 'Custom fields (ACF / SCF)',
            'order' => 47,
            'text' => "Custom fields with Advanced Custom Fields or Secure Custom Fields: field groups, the field values of a post, and binding a field to a Divi module.\n"
                . "- First list_field_groups: it says whether a custom fields plugin is active, lists the groups with their field names and gives state_hash.\n"
                . "- A group: get_field_group {key} returns it in the shape save_field_group takes. save_field_group {definition, dry_run: true} first, then again with expected_state_hash. Without definition.key a new group is made; fields are matched by key, or by name when the key is left out; a field you leave out is removed from the group (its stored values stay). Supported types: " . implode(', ', FieldGroupRules::supportedTypes()) . ". Not offered: password, user, oembed, google_map, repeater, flexible_content, gallery, clone; existing fields of those types are kept untouched.\n"
                . "- location decides where the fields show: [[{\"param\": \"post_type\", \"operator\": \"==\", \"value\": \"page\"}]] (inner list = AND, outer list = OR).\n"
                . "- delete_field_group is dangerous (two steps); it removes the definitions, not the stored values. restore_field_group brings back the state before a save or delete.\n"
                . "- Values (tool group acf_values, off by default: an administrator switches it on): get_field_values {post_id} shows the raw stored values of the fields that apply to that post; set_field_values {post_id, values: {name: value}, dry_run: true} then with expected_state_hash; null clears a field; restore_field_values puts the previous values back. Images and files take an attachment ID (list_media), posts and terms their IDs, dates YYYY-MM-DD. User and password fields are never shown or written.\n"
                . "- Showing a field on a page: get_field_binding {field} returns the token to use as a module value; in a Theme Builder template it shows the field of the page being viewed.",
        ]];
    }

    public static function register(ToolRegistry $registry): void
    {
        $dry = ['type' => 'boolean', 'description' => 'true: check and show the plan, save nothing.'];
        $groupHash = ['type' => 'string', 'description' => 'state_hash from your latest list_field_groups or get_field_group call (required unless dry_run).'];

        $registry->register(new Tool(
            'list_field_groups',
            'Lists the field groups of Advanced Custom Fields / Secure Custom Fields: key, title, active, where it is stored, field names and location rules; plus the active plugin and version, state_hash, the snapshots and the supported field types. Says so when no custom fields plugin is active.',
            [],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [Acf::class, 'listGroups']
        ));

        $registry->register(new Tool(
            'get_field_group',
            'Reads one field group: its settings, location rules and fields (key, label, name, type and the settings of each type, sub fields of a group), in the shape save_field_group takes. Fields of types this plugin does not handle are listed with supported: false.',
            ['key' => ['type' => 'string', 'description' => 'Field group key, "group_...".']],
            ['key'],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [Acf::class, 'getGroup']
        ));

        $registry->register(new Tool(
            'save_field_group',
            'Creates a field group (definition without key, or with a key that does not exist yet) or changes one, from a checked definition: {key?, title, fields: [{key?, label, name, type, ...settings}], location: [[{param, operator, value}]], position?, style?, label_placement?, instruction_placement?, hide_on_screen?, active?, description?, show_in_rest?, menu_order?}. Only a closed list of field types and settings is accepted (see get_authoring_guide topic "custom_fields"); unknown keys are refused. Written with the plugin\'s own import function, snapshotted first (restore_field_group) and read back. Call with dry_run: true first.',
            [
                'definition' => ['type' => 'object', 'description' => 'The field group. Fields left out of an existing group are removed from it (stored values stay); fields of unsupported types are kept.'],
                'dry_run' => $dry,
                'expected_state_hash' => $groupHash,
            ],
            ['definition'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [Acf::class, 'saveGroup']
        ));

        $registry->register(new Tool(
            'delete_field_group',
            'Deletes a field group and its field definitions permanently (the plugin does not use the trash for this). The values stored on posts stay in the database but are no longer shown. A snapshot is taken first: restore_field_group brings the group back.',
            ['key' => ['type' => 'string', 'description' => 'Field group key, "group_...".']],
            ['key'],
            self::GROUP,
            Tool::RISK_DANGEROUS,
            'manage_options',
            [Acf::class, 'deleteGroup'],
            [Acf::class, 'previewDelete']
        ));

        $registry->register(new Tool(
            'restore_field_group',
            'Puts a field group back to a snapshot taken before save_field_group, delete_field_group or an import (index 0 = newest; list_field_groups lists them), through the same import path. The current state becomes a new snapshot first.',
            [
                'index' => ['type' => 'integer', 'description' => 'Snapshot index (0 = newest).'],
                'dry_run' => $dry,
                'expected_state_hash' => $groupHash,
            ],
            ['index'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [Acf::class, 'restoreGroup']
        ));

        $registry->register(new Tool(
            'get_field_binding',
            'Tells how to show a custom field in a Divi module: the dynamic-content token for the field ($variable({"type":"content","value":{"name":"custom_meta_<meta key>",...}})$), its meta key, what Divi shows for that field type and where the token goes. Changes nothing. The token shape comes from the Divi source and is not verified against a running Divi.',
            ['field' => ['type' => 'string', 'description' => 'Field name, field key ("field_...") or the meta key of a sub field ("group_sub").']],
            ['field'],
            self::GROUP,
            Tool::RISK_READ,
            'edit_posts',
            [Acf::class, 'binding']
        ));

        $registry->register((new Tool(
            'get_field_values',
            'Reads the custom field values of one post you may edit: per field group that applies to it, each field with its raw stored value (at most 100 fields, texts cut at 2000 characters), state_hash and the value snapshots. Values of user and password fields are never returned. Field values can hold personal data.',
            [
                'post_id' => ['type' => 'integer', 'description' => 'ID of the post, page or other content.'],
                'group_key' => ['type' => 'string', 'description' => 'Only this field group.'],
            ],
            ['post_id'],
            self::VALUES_GROUP,
            Tool::RISK_READ,
            'edit_posts',
            [Acf::class, 'getValues']
        ))->withAuditWhen(static function (): bool {
            return true;
        }));

        $registry->register(new Tool(
            'set_field_values',
            'Sets custom field values of one post you may edit: values {field name or key: value}, null clears a field. Each value is checked against the field type (text, number, choice, attachment / post / term ID, date as YYYY-MM-DD, link {url, title, target}, group {sub field: value}); user and password fields and unsupported types are refused. The previous values are snapshotted (restore_field_values), the new ones written with the plugin\'s update_field and read back. Call with dry_run: true first.',
            [
                'post_id' => ['type' => 'integer', 'description' => 'ID of the post.'],
                'values' => ['type' => 'object', 'description' => '{field name or key: value}; null clears.'],
                'dry_run' => $dry,
                'expected_state_hash' => ['type' => 'string', 'description' => 'state_hash from your latest get_field_values call for this post (required unless dry_run).'],
            ],
            ['post_id', 'values'],
            self::VALUES_GROUP,
            Tool::RISK_WRITE,
            'edit_posts',
            [Acf::class, 'setValues']
        ));

        $registry->register(new Tool(
            'restore_field_values',
            'Puts the custom field values of a post back to a snapshot taken before set_field_values or an earlier restore (index 0 = newest; get_field_values lists them). Only the fields that write changed are restored; the current values become a new snapshot first. Needs the right to edit that post.',
            [
                'index' => ['type' => 'integer', 'description' => 'Snapshot index (0 = newest).'],
                'dry_run' => $dry,
            ],
            ['index'],
            self::VALUES_GROUP,
            Tool::RISK_WRITE,
            'edit_posts',
            [Acf::class, 'restoreValues']
        ));
    }
}
