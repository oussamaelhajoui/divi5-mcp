<?php
namespace Divi5Mcp\Acf;

/**
 * Validates a field group definition for Advanced Custom Fields / Secure Custom Fields and turns it into the array
 * acf_import_field_group() takes (ACF 6.8.12, includes/post-types/class-acf-field-group.php). Only a closed list of
 * field types and settings passes; everything else is refused by name. Pure.
 */
final class FieldGroupRules
{
    const MAX_FIELDS = 100;
    const MAX_DEPTH = 3;
    const MAX_CHOICES = 100;
    const GROUP_KEY = '/^group_[a-z0-9_]{1,60}\z/';
    const FIELD_KEY = '/^field_[a-z0-9_]{1,60}\z/';
    const FIELD_NAME = '/^[a-z][a-z0-9_]{0,63}\z/';
    const LAYOUT_TYPES = ['message', 'tab', 'accordion'];
    const LOCATION_PARAMS = [
        'post_type', 'post_template', 'post_status', 'post_format', 'post_category', 'post_taxonomy', 'post', 'page_template', 'page_type',
        'page_parent', 'page', 'current_user', 'current_user_role', 'user_form', 'user_role', 'taxonomy', 'attachment', 'comment', 'widget',
        'nav_menu', 'nav_menu_item',
    ];
    const HIDE_ON_SCREEN = [
        'permalink', 'the_content', 'excerpt', 'discussion', 'comments', 'revisions', 'slug', 'author', 'format', 'page_attributes',
        'featured_image', 'categories', 'tags', 'send-trackbacks',
    ];
    const GROUP_SETTINGS = [
        'menu_order' => 'int',
        'position' => 'enum:normal|side|acf_after_title',
        'style' => 'enum:default|seamless',
        'label_placement' => 'enum:top|left',
        'instruction_placement' => 'enum:label|field',
        'active' => 'bool',
        'description' => 'text',
        'show_in_rest' => 'bool',
    ];
    const CONDITION_OPERATORS = ['==', '!=', '==empty', '!=empty', '==pattern', '==contains', '>', '<'];
    /** Why a type is not offered. */
    const REFUSED_TYPES = [
        'password' => 'it stores a secret as readable text',
        'user' => 'it links to user accounts (personal data)',
        'oembed' => 'it fetches a remote page when shown',
        'google_map' => 'it needs a Google Maps API key',
        'repeater' => 'it is a PRO field type (free in Secure Custom Fields only) and is not handled here',
        'flexible_content' => 'it is a PRO field type (free in Secure Custom Fields only) and is not handled here',
        'gallery' => 'it is a PRO field type (free in Secure Custom Fields only) and is not handled here',
        'clone' => 'it is a PRO field type (free in Secure Custom Fields only) and is not handled here',
    ];
    /** Field type => setting => kind (text, longtext, int, number, bool, enum:a|b, choices, slugs, default). */
    const TYPES = [
        'text' => ['default_value' => 'text', 'placeholder' => 'text', 'prepend' => 'text', 'append' => 'text', 'maxlength' => 'int'],
        'textarea' => ['default_value' => 'longtext', 'placeholder' => 'text', 'maxlength' => 'int', 'rows' => 'int', 'new_lines' => 'enum:|wpautop|br'],
        'number' => ['default_value' => 'number', 'placeholder' => 'text', 'prepend' => 'text', 'append' => 'text', 'min' => 'number', 'max' => 'number', 'step' => 'number'],
        'range' => ['default_value' => 'number', 'prepend' => 'text', 'append' => 'text', 'min' => 'number', 'max' => 'number', 'step' => 'number'],
        'email' => ['default_value' => 'text', 'placeholder' => 'text', 'prepend' => 'text', 'append' => 'text'],
        'url' => ['default_value' => 'text', 'placeholder' => 'text'],
        'wysiwyg' => ['default_value' => 'longtext', 'tabs' => 'enum:all|visual|text', 'toolbar' => 'enum:full|basic', 'media_upload' => 'bool', 'delay' => 'bool'],
        'select' => ['choices' => 'choices', 'default_value' => 'default', 'allow_null' => 'bool', 'multiple' => 'bool', 'ui' => 'bool', 'return_format' => 'enum:value|label|array', 'placeholder' => 'text'],
        'checkbox' => ['choices' => 'choices', 'default_value' => 'default', 'layout' => 'enum:vertical|horizontal', 'toggle' => 'bool', 'return_format' => 'enum:value|label|array'],
        'radio' => ['choices' => 'choices', 'default_value' => 'text', 'layout' => 'enum:vertical|horizontal', 'allow_null' => 'bool', 'return_format' => 'enum:value|label|array'],
        'button_group' => ['choices' => 'choices', 'default_value' => 'text', 'layout' => 'enum:vertical|horizontal', 'allow_null' => 'bool', 'return_format' => 'enum:value|label|array'],
        'true_false' => ['default_value' => 'bool', 'message' => 'text', 'ui' => 'bool', 'ui_on_text' => 'text', 'ui_off_text' => 'text'],
        'link' => ['return_format' => 'enum:array|url'],
        'image' => ['return_format' => 'enum:array|url|id', 'preview_size' => 'text', 'library' => 'enum:all|uploadedTo', 'min_width' => 'int', 'min_height' => 'int', 'max_width' => 'int', 'max_height' => 'int', 'min_size' => 'number', 'max_size' => 'number', 'mime_types' => 'text'],
        'file' => ['return_format' => 'enum:array|url|id', 'library' => 'enum:all|uploadedTo', 'min_size' => 'number', 'max_size' => 'number', 'mime_types' => 'text'],
        'post_object' => ['post_type' => 'slugs', 'allow_null' => 'bool', 'multiple' => 'bool', 'return_format' => 'enum:object|id', 'ui' => 'bool'],
        'page_link' => ['post_type' => 'slugs', 'allow_null' => 'bool', 'multiple' => 'bool', 'allow_archives' => 'bool'],
        'relationship' => ['post_type' => 'slugs', 'filters' => 'slugs', 'min' => 'int', 'max' => 'int', 'return_format' => 'enum:object|id'],
        'taxonomy' => ['taxonomy' => 'text', 'field_type' => 'enum:checkbox|multi_select|radio|select', 'allow_null' => 'bool', 'multiple' => 'bool', 'return_format' => 'enum:id|object', 'add_term' => 'bool', 'save_terms' => 'bool', 'load_terms' => 'bool'],
        'date_picker' => ['display_format' => 'text', 'return_format' => 'text', 'first_day' => 'int'],
        'date_time_picker' => ['display_format' => 'text', 'return_format' => 'text', 'first_day' => 'int'],
        'time_picker' => ['display_format' => 'text', 'return_format' => 'text'],
        'color_picker' => ['default_value' => 'text', 'enable_opacity' => 'bool', 'return_format' => 'enum:string|array'],
        'message' => ['message' => 'longtext', 'new_lines' => 'enum:|wpautop|br', 'esc_html' => 'bool'],
        'tab' => ['placement' => 'enum:top|left', 'endpoint' => 'bool'],
        'accordion' => ['open' => 'bool', 'multi_expand' => 'bool', 'endpoint' => 'bool'],
        'group' => ['layout' => 'enum:block|table|row'],
    ];
    const COMMON_KEYS = ['key', 'label', 'name', 'type', 'instructions', 'required', 'wrapper', 'conditional_logic', 'sub_fields'];

    /** @return string[] */
    public static function supportedTypes(): array
    {
        return array_keys(self::TYPES);
    }

    /**
     * @param mixed $definition {key?, title, fields: [...], location: [[{param, operator, value}]], ...group settings}
     * @param array|null $existing the stored group as ACF exports it (with nested fields), null for a new group
     * @param callable $newKey function (string $prefix): string, a new unique key such as "field_65f0c0ffee123"
     * @return array{group: array, fields: array<int, array{key: string, name: string, type: string, action: string}>}
     * @throws \InvalidArgumentException naming every problem
     */
    public static function build($definition, ?array $existing, callable $newKey): array
    {
        $errors = [];
        if (!is_array($definition) || self::isList($definition)) {
            throw new \InvalidArgumentException('"definition" must be an object: {title, fields: [...], location: [[{param, operator, value}]]}.');
        }
        $allowed = array_merge(['key', 'title', 'fields', 'location', 'hide_on_screen'], array_keys(self::GROUP_SETTINGS));
        $unknown = array_values(array_diff(array_map('strval', array_keys($definition)), $allowed));
        if (count($unknown) > 0) {
            $errors[] = 'Unknown key(s) ' . implode(', ', $unknown) . '. Valid: ' . implode(', ', $allowed) . '.';
        }

        $key = isset($definition['key']) && is_string($definition['key']) ? $definition['key'] : '';
        if ($existing !== null) {
            $key = (string) ($existing['key'] ?? $key);
        } elseif ($key === '') {
            $key = (string) $newKey('group_');
        }
        if (preg_match(self::GROUP_KEY, $key) !== 1) {
            $errors[] = sprintf('key "%s" is not a field group key: "group_" followed by 1-60 lowercase letters, digits or underscores.', $key);
        }

        $title = isset($definition['title']) && is_string($definition['title']) ? trim($definition['title']) : (string) ($existing['title'] ?? '');
        if ($title === '' || strlen($title) > 120 || self::hasMarkup($title)) {
            $errors[] = '"title" is required: 1-120 characters without tags.';
        }

        $group = ['key' => $key, 'title' => $title];
        foreach (self::GROUP_SETTINGS as $setting => $kind) {
            if (array_key_exists($setting, $definition)) {
                $error = null;
                $group[$setting] = self::value($kind, $definition[$setting], $error);
                if ($error !== null) {
                    $errors[] = $setting . ': ' . $error;
                }
            } elseif ($existing !== null && array_key_exists($setting, $existing)) {
                $group[$setting] = $existing[$setting];
            }
        }
        if (array_key_exists('hide_on_screen', $definition)) {
            $hide = $definition['hide_on_screen'];
            if (!is_array($hide) || !self::isList($hide) || count(array_diff($hide, self::HIDE_ON_SCREEN)) > 0) {
                $errors[] = 'hide_on_screen must be a list of: ' . implode(', ', self::HIDE_ON_SCREEN) . '.';
            } else {
                $group['hide_on_screen'] = array_values(array_unique($hide));
            }
        } elseif ($existing !== null && isset($existing['hide_on_screen'])) {
            $group['hide_on_screen'] = $existing['hide_on_screen'];
        }

        if (array_key_exists('location', $definition)) {
            $group['location'] = self::location($definition['location'], $errors);
        } elseif ($existing !== null && isset($existing['location']) && is_array($existing['location'])) {
            $group['location'] = $existing['location'];
        } else {
            $errors[] = '"location" is required: where the fields show, for example [[{"param": "post_type", "operator": "==", "value": "page"}]].';
        }

        $report = [];
        $count = 0;
        $taken = [];
        $oldFields = $existing !== null && isset($existing['fields']) && is_array($existing['fields']) ? $existing['fields'] : [];
        if (array_key_exists('fields', $definition)) {
            $group['fields'] = self::fields($definition['fields'], $oldFields, 'fields', 1, $newKey, $errors, $report, $count, $taken);
        } elseif ($existing !== null) {
            $group['fields'] = $oldFields;
        } else {
            $errors[] = '"fields" is required: a list of fields, for example [{"label": "Subtitle", "name": "subtitle", "type": "text"}].';
            $group['fields'] = [];
        }
        if ($count > self::MAX_FIELDS) {
            $errors[] = sprintf('At most %d fields per group (got %d).', self::MAX_FIELDS, $count);
        }
        self::checkConditions($group['fields'], self::allKeys($group['fields']), 'fields', $errors);

        if (count($errors) > 0) {
            throw new \InvalidArgumentException("The field group definition is not valid:\n- " . implode("\n- ", $errors) . "\nNothing was saved.");
        }
        return ['group' => $group, 'fields' => $report];
    }

    /**
     * @param mixed $list
     * @param array[] $old stored fields at this level
     * @param string[] $taken keys used so far in the whole group
     * @return array[]
     */
    private static function fields($list, array $old, string $where, int $depth, callable $newKey, array &$errors, array &$report, int &$count, array &$taken): array
    {
        if (!is_array($list) || !self::isList($list)) {
            $errors[] = $where . ' must be a list of field objects.';
            return [];
        }
        if ($depth > self::MAX_DEPTH) {
            $errors[] = sprintf('%s: groups may be nested %d levels deep at most.', $where, self::MAX_DEPTH - 1);
            return [];
        }
        $oldByKey = [];
        $oldByName = [];
        foreach ($old as $field) {
            if (is_array($field) && isset($field['key'])) {
                $oldByKey[(string) $field['key']] = $field;
                if (isset($field['name']) && (string) $field['name'] !== '') {
                    $oldByName[(string) $field['name']] = $field;
                }
            }
        }
        $out = [];
        $names = [];
        $kept = [];
        foreach ($list as $n => $entry) {
            $at = $where . '[' . $n . ']';
            $count++;
            if (!is_array($entry) || self::isList($entry)) {
                $errors[] = $at . ' must be an object.';
                continue;
            }
            $type = isset($entry['type']) && is_string($entry['type']) ? $entry['type'] : '';
            if (!isset(self::TYPES[$type])) {
                $errors[] = $at . sprintf(
                    ': type "%s" is not supported%s. Supported: %s.',
                    $type,
                    isset(self::REFUSED_TYPES[$type]) ? ' (' . self::REFUSED_TYPES[$type] . ')' : '',
                    implode(', ', self::supportedTypes())
                );
                continue;
            }
            $unknown = array_values(array_diff(array_map('strval', array_keys($entry)), self::COMMON_KEYS, array_keys(self::TYPES[$type])));
            if (count($unknown) > 0) {
                $errors[] = $at . ': unknown setting(s) ' . implode(', ', $unknown) . ' for type "' . $type . '". Valid: ' . implode(', ', array_merge(array_diff(self::COMMON_KEYS, $type === 'group' ? [] : ['sub_fields']), array_keys(self::TYPES[$type]))) . '.';
            }
            $isLayout = in_array($type, self::LAYOUT_TYPES, true);
            $name = isset($entry['name']) && is_string($entry['name']) ? $entry['name'] : '';
            if (!$isLayout && preg_match(self::FIELD_NAME, $name) !== 1) {
                $errors[] = $at . sprintf(': name "%s" is not valid; use lowercase letters, digits and underscores, starting with a letter (it becomes the meta key).', $name);
            } elseif ($name !== '' && isset($names[$name])) {
                $errors[] = $at . sprintf(': name "%s" is used twice at this level.', $name);
            }
            if ($name !== '') {
                $names[$name] = true;
            }
            $label = isset($entry['label']) && is_string($entry['label']) ? trim($entry['label']) : '';
            if ($label === '' || strlen($label) > 120 || self::hasMarkup($label)) {
                $errors[] = $at . ': "label" is required: 1-120 characters without tags.';
            }

            $key = isset($entry['key']) && is_string($entry['key']) ? $entry['key'] : '';
            $previous = null;
            if ($key !== '') {
                if (preg_match(self::FIELD_KEY, $key) !== 1) {
                    $errors[] = $at . sprintf(': key "%s" is not a field key: "field_" followed by 1-60 lowercase letters, digits or underscores.', $key);
                }
                $previous = $oldByKey[$key] ?? null;
            } elseif ($name !== '' && isset($oldByName[$name])) {
                $previous = $oldByName[$name];
                $key = (string) $previous['key'];
            } else {
                $key = (string) $newKey('field_');
            }
            if (in_array($key, $taken, true)) {
                $errors[] = $at . sprintf(': key "%s" is used twice in this group.', $key);
            }
            $taken[] = $key;
            $kept[$key] = true;

            $field = ['key' => $key, 'label' => $label, 'name' => $name, 'type' => $type];
            foreach (['instructions' => 'longtext', 'required' => 'bool'] as $setting => $kind) {
                if (array_key_exists($setting, $entry)) {
                    $error = null;
                    $field[$setting] = self::value($kind, $entry[$setting], $error);
                    if ($error !== null) {
                        $errors[] = $at . '.' . $setting . ': ' . $error;
                    }
                }
            }
            foreach (self::TYPES[$type] as $setting => $kind) {
                if (array_key_exists($setting, $entry)) {
                    $error = null;
                    $field[$setting] = self::value($kind, $entry[$setting], $error);
                    if ($error !== null) {
                        $errors[] = $at . '.' . $setting . ': ' . $error;
                    }
                }
            }
            if (in_array($type, ['select', 'checkbox', 'radio', 'button_group'], true) && empty($field['choices'])) {
                $errors[] = $at . ': "choices" is required for type "' . $type . '": {"value": "Label", ...}.';
            }
            if (array_key_exists('wrapper', $entry)) {
                $field['wrapper'] = self::wrapper($entry['wrapper'], $at, $errors);
            }
            if (array_key_exists('conditional_logic', $entry)) {
                $field['conditional_logic'] = self::conditions($entry['conditional_logic'], $at, $errors);
            }
            if ($type === 'group') {
                $oldSubs = $previous !== null && isset($previous['sub_fields']) && is_array($previous['sub_fields']) ? $previous['sub_fields'] : [];
                $field['sub_fields'] = self::fields($entry['sub_fields'] ?? null, $oldSubs, $at . '.sub_fields', $depth + 1, $newKey, $errors, $report, $count, $taken);
            } elseif (array_key_exists('sub_fields', $entry)) {
                $errors[] = $at . ': only type "group" has sub_fields.';
            }
            $action = 'create';
            if ($previous !== null) {
                $action = (string) ($previous['type'] ?? '') === $type ? 'update' : 'update (type changes from ' . (string) ($previous['type'] ?? '?') . ': stored values keep their old shape)';
            }
            $report[] = ['key' => $key, 'name' => $name, 'type' => $type, 'action' => $action];
            $out[] = $field;
        }
        // Stored fields the definition does not mention: a type this tool cannot express is kept, the others go.
        foreach ($old as $field) {
            if (!is_array($field) || !isset($field['key']) || isset($kept[(string) $field['key']])) {
                continue;
            }
            $type = (string) ($field['type'] ?? '');
            if (!isset(self::TYPES[$type])) {
                $out[] = $field;
                $taken[] = (string) $field['key'];
                $report[] = ['key' => (string) $field['key'], 'name' => (string) ($field['name'] ?? ''), 'type' => $type, 'action' => 'kept as it is (type not supported by this tool)'];
            } else {
                $report[] = ['key' => (string) $field['key'], 'name' => (string) ($field['name'] ?? ''), 'type' => $type, 'action' => 'remove (the stored values stay in the database but are no longer shown)'];
            }
        }
        return $out;
    }

    /**
     * @param mixed $value
     * @return mixed the cleaned value
     */
    private static function value(string $kind, $value, ?string &$error)
    {
        $error = null;
        if (strpos($kind, 'enum:') === 0) {
            $options = explode('|', substr($kind, 5));
            if (!is_string($value) || !in_array($value, $options, true)) {
                $error = 'must be one of: ' . implode(', ', array_map(static function (string $o): string {
                    return $o === '' ? '"" (none)' : $o;
                }, $options)) . '.';
                return null;
            }
            return $value;
        }
        switch ($kind) {
            case 'bool':
                if (!is_bool($value) && $value !== 0 && $value !== 1) {
                    $error = 'must be true or false.';
                    return null;
                }
                return $value ? 1 : 0;
            case 'int':
                if ($value === '') {
                    return '';
                }
                if (!(is_int($value) || (is_string($value) && preg_match('/^-?[0-9]{1,9}\z/', $value) === 1))) {
                    $error = 'must be a whole number.';
                    return null;
                }
                return (int) $value;
            case 'number':
                if ($value === '') {
                    return '';
                }
                if (!(is_int($value) || is_float($value) || (is_string($value) && is_numeric($value) && strlen($value) <= 20))) {
                    $error = 'must be a number.';
                    return null;
                }
                return $value + 0;
            case 'text':
            case 'longtext':
                $max = $kind === 'text' ? 500 : 5000;
                if (is_int($value) || is_float($value)) {
                    $value = (string) $value;
                }
                if (!is_string($value) || strlen($value) > $max || self::hasControl($value)) {
                    $error = sprintf('must be text of at most %d characters.', $max);
                    return null;
                }
                return $value;
            case 'slugs':
                if (is_string($value) && $value !== '') {
                    $value = [$value];
                }
                if ($value === '' || $value === []) {
                    return [];
                }
                if (!is_array($value) || !self::isList($value) || count($value) > 50) {
                    $error = 'must be a list of names, for example ["page", "post"].';
                    return null;
                }
                foreach ($value as $item) {
                    if (!is_string($item) || preg_match('/^[a-z0-9_:-]{1,60}\z/', $item) !== 1) {
                        $error = 'must be a list of names (lowercase letters, digits, "_", "-", ":").';
                        return null;
                    }
                }
                return array_values($value);
            case 'choices':
                if (!is_array($value) || count($value) === 0 || count($value) > self::MAX_CHOICES) {
                    $error = sprintf('must be an object {"value": "Label", ...} with 1-%d entries.', self::MAX_CHOICES);
                    return null;
                }
                $out = [];
                foreach ($value as $choice => $label) {
                    if (is_int($label) || is_float($label)) {
                        $label = (string) $label;
                    }
                    if (!is_string($label) || strlen($label) > 200 || strlen((string) $choice) > 100 || self::hasControl((string) $choice . $label) || self::hasMarkup((string) $choice)) {
                        $error = 'every choice needs a value of at most 100 characters without tags and a label of at most 200 characters.';
                        return null;
                    }
                    $out[(string) $choice] = $label;
                }
                return $out;
            case 'default':
                if (is_array($value)) {
                    if (!self::isList($value) || count($value) > self::MAX_CHOICES) {
                        $error = 'must be a value or a list of values.';
                        return null;
                    }
                    $out = [];
                    foreach ($value as $item) {
                        if (!is_scalar($item) || strlen((string) $item) > 200) {
                            $error = 'must be a value or a list of values.';
                            return null;
                        }
                        $out[] = (string) $item;
                    }
                    return $out;
                }
                if (!is_scalar($value) || strlen((string) $value) > 500 || self::hasControl((string) $value)) {
                    $error = 'must be a value or a list of values.';
                    return null;
                }
                return is_bool($value) ? ($value ? 1 : 0) : $value;
        }
        $error = 'cannot be set.';
        return null;
    }

    /** @param mixed $value */
    private static function wrapper($value, string $at, array &$errors): array
    {
        $out = ['width' => '', 'class' => '', 'id' => ''];
        if (!is_array($value) || count(array_diff(array_map('strval', array_keys($value)), array_keys($out))) > 0) {
            $errors[] = $at . '.wrapper must be an object with width, class and id.';
            return $out;
        }
        foreach ($value as $key => $item) {
            if (!is_scalar($item) || preg_match('/^[A-Za-z0-9 _-]{0,100}\z/', (string) $item) !== 1) {
                $errors[] = $at . '.wrapper.' . $key . ' must be at most 100 letters, digits, spaces, "-" or "_".';
                continue;
            }
            $out[(string) $key] = (string) $item;
        }
        return $out;
    }

    /**
     * @param mixed $value false/0/null = none, or [[{field, operator, value?}]]
     * @return array|int
     */
    private static function conditions($value, string $at, array &$errors)
    {
        if ($value === false || $value === null || $value === 0 || $value === []) {
            return 0;
        }
        $bad = $at . '.conditional_logic must be a list of OR-groups, each a list of {field: "field_...", operator, value}; operators: ' . implode(' ', self::CONDITION_OPERATORS) . '.';
        if (!is_array($value) || !self::isList($value) || count($value) > 10) {
            $errors[] = $bad;
            return 0;
        }
        $out = [];
        foreach ($value as $group) {
            if (!is_array($group) || !self::isList($group) || count($group) === 0 || count($group) > 10) {
                $errors[] = $bad;
                return 0;
            }
            $rules = [];
            foreach ($group as $rule) {
                if (!is_array($rule) || !isset($rule['field'], $rule['operator']) || !is_string($rule['field']) || preg_match(self::FIELD_KEY, $rule['field']) !== 1
                    || !in_array($rule['operator'], self::CONDITION_OPERATORS, true) || count(array_diff(array_keys($rule), ['field', 'operator', 'value'])) > 0) {
                    $errors[] = $bad;
                    return 0;
                }
                $clean = ['field' => $rule['field'], 'operator' => $rule['operator']];
                if (array_key_exists('value', $rule)) {
                    if (!is_scalar($rule['value']) || strlen((string) $rule['value']) > 200 || self::hasControl((string) $rule['value'])) {
                        $errors[] = $bad;
                        return 0;
                    }
                    $clean['value'] = (string) $rule['value'];
                }
                $rules[] = $clean;
            }
            $out[] = $rules;
        }
        return $out;
    }

    /**
     * @param array[] $fields
     * @param string[] $keys every field key of the group
     */
    private static function checkConditions(array $fields, array $keys, string $where, array &$errors): void
    {
        foreach ($fields as $n => $field) {
            foreach (isset($field['conditional_logic']) && is_array($field['conditional_logic']) ? $field['conditional_logic'] : [] as $group) {
                foreach (is_array($group) ? $group : [] as $rule) {
                    if (is_array($rule) && isset($rule['field']) && !in_array($rule['field'], $keys, true)) {
                        $errors[] = sprintf('%s[%d].conditional_logic points at "%s", which is not a field of this group.', $where, $n, (string) $rule['field']);
                    }
                }
            }
            if (isset($field['sub_fields']) && is_array($field['sub_fields'])) {
                self::checkConditions($field['sub_fields'], $keys, $where . '[' . $n . '].sub_fields', $errors);
            }
        }
    }

    /**
     * @param array[] $fields
     * @return string[]
     */
    private static function allKeys(array $fields): array
    {
        $keys = [];
        foreach ($fields as $field) {
            if (isset($field['key'])) {
                $keys[] = (string) $field['key'];
            }
            if (isset($field['sub_fields']) && is_array($field['sub_fields'])) {
                $keys = array_merge($keys, self::allKeys($field['sub_fields']));
            }
        }
        return $keys;
    }

    /** @param mixed $value */
    private static function location($value, array &$errors): array
    {
        $bad = 'location must be a list of OR-groups, each a list of rules {param, operator: "==" or "!=", value}; params: ' . implode(', ', self::LOCATION_PARAMS) . '.';
        if (!is_array($value) || !self::isList($value) || count($value) === 0 || count($value) > 10) {
            $errors[] = $bad;
            return [];
        }
        $out = [];
        foreach ($value as $group) {
            if (!is_array($group) || !self::isList($group) || count($group) === 0 || count($group) > 10) {
                $errors[] = $bad;
                return [];
            }
            $rules = [];
            foreach ($group as $rule) {
                if (!is_array($rule) || !isset($rule['param'], $rule['operator'], $rule['value']) || !in_array($rule['param'], self::LOCATION_PARAMS, true)
                    || !in_array($rule['operator'], ['==', '!='], true) || !is_scalar($rule['value']) || strlen((string) $rule['value']) > 200
                    || self::hasControl((string) $rule['value']) || self::hasMarkup((string) $rule['value'])
                    || count(array_diff(array_keys($rule), ['param', 'operator', 'value'])) > 0) {
                    $errors[] = $bad;
                    return [];
                }
                $rules[] = ['param' => $rule['param'], 'operator' => $rule['operator'], 'value' => (string) $rule['value']];
            }
            $out[] = $rules;
        }
        return $out;
    }

    /**
     * A stored group (ACF's export shape, fields nested) as the tools show it: only the settings this tool knows.
     *
     * @return array<string, mixed>
     */
    public static function view(array $group): array
    {
        $out = ['key' => (string) ($group['key'] ?? ''), 'title' => (string) ($group['title'] ?? '')];
        foreach (array_keys(self::GROUP_SETTINGS) as $setting) {
            if (array_key_exists($setting, $group)) {
                $out[$setting] = $group[$setting];
            }
        }
        $out['hide_on_screen'] = isset($group['hide_on_screen']) && is_array($group['hide_on_screen']) ? array_values($group['hide_on_screen']) : [];
        $out['location'] = isset($group['location']) && is_array($group['location']) ? self::cleanLocation($group['location']) : [];
        $out['fields'] = self::viewFields(isset($group['fields']) && is_array($group['fields']) ? $group['fields'] : [], 1);
        return $out;
    }

    private static function cleanLocation(array $location): array
    {
        $out = [];
        foreach ($location as $group) {
            $rules = [];
            foreach (is_array($group) ? $group : [] as $rule) {
                if (is_array($rule)) {
                    $rules[] = ['param' => (string) ($rule['param'] ?? ''), 'operator' => (string) ($rule['operator'] ?? ''), 'value' => is_scalar($rule['value'] ?? '') ? (string) ($rule['value'] ?? '') : ''];
                }
            }
            $out[] = $rules;
        }
        return $out;
    }

    private static function viewFields(array $fields, int $depth): array
    {
        $out = [];
        foreach ($fields as $field) {
            if (!is_array($field)) {
                continue;
            }
            $type = (string) ($field['type'] ?? '');
            $row = ['key' => (string) ($field['key'] ?? ''), 'label' => (string) ($field['label'] ?? ''), 'name' => (string) ($field['name'] ?? ''), 'type' => $type, 'supported' => isset(self::TYPES[$type])];
            if (!isset(self::TYPES[$type])) {
                $row['note'] = 'This tool cannot change a field of this type' . (isset(self::REFUSED_TYPES[$type]) ? ' (' . self::REFUSED_TYPES[$type] . ')' : '') . '; save_field_group keeps it as it is.';
                $out[] = $row;
                continue;
            }
            if (!empty($field['required'])) {
                $row['required'] = true;
            }
            if (isset($field['instructions']) && (string) $field['instructions'] !== '') {
                $row['instructions'] = (string) $field['instructions'];
            }
            foreach (array_keys(self::TYPES[$type]) as $setting) {
                if (array_key_exists($setting, $field) && $field[$setting] !== '' && $field[$setting] !== [] && $field[$setting] !== null) {
                    $row[$setting] = $field[$setting];
                }
            }
            if (isset($field['conditional_logic']) && is_array($field['conditional_logic']) && $field['conditional_logic'] !== []) {
                $row['conditional_logic'] = $field['conditional_logic'];
            }
            if ($type === 'group' && $depth < self::MAX_DEPTH + 2) {
                $row['sub_fields'] = self::viewFields(isset($field['sub_fields']) && is_array($field['sub_fields']) ? $field['sub_fields'] : [], $depth + 1);
            }
            $out[] = $row;
        }
        return $out;
    }

    /**
     * A stored group as a definition build() accepts again (for moving it to another site): fields of types this
     * tool does not support are left out and named.
     *
     * @return array{definition: array, left_out: string[]}
     */
    public static function definition(array $group): array
    {
        $view = self::view($group);
        $leftOut = [];
        $view['fields'] = self::definitionFields($view['fields'], '', $leftOut);
        if ($view['hide_on_screen'] === []) {
            unset($view['hide_on_screen']);
        }
        foreach (self::GROUP_SETTINGS as $setting => $kind) {
            if (array_key_exists($setting, $view) && $kind === 'bool') {
                $view[$setting] = (bool) $view[$setting];
            }
        }
        return ['definition' => $view, 'left_out' => $leftOut];
    }

    private static function definitionFields(array $rows, string $prefix, array &$leftOut): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (empty($row['supported'])) {
                $leftOut[] = $prefix . (string) ($row['name'] !== '' ? $row['name'] : $row['key']) . ' (' . (string) $row['type'] . ')';
                continue;
            }
            unset($row['supported'], $row['note']);
            foreach (self::TYPES[$row['type']] + ['required' => 'bool'] as $setting => $kind) {
                if ($kind === 'bool' && array_key_exists($setting, $row)) {
                    $row[$setting] = (bool) $row[$setting];
                }
            }
            if (isset($row['sub_fields'])) {
                $row['sub_fields'] = self::definitionFields($row['sub_fields'], $prefix . $row['name'] . '.', $leftOut);
            }
            $out[] = $row;
        }
        return $out;
    }

    public static function hash(array $value): string
    {
        return substr(sha1((string) json_encode($value)), 0, 12);
    }

    private static function isList(array $value): bool
    {
        return $value === [] || array_keys($value) === range(0, count($value) - 1);
    }

    private static function hasMarkup(string $value): bool
    {
        return strpos($value, '<') !== false || strpos($value, '>') !== false;
    }

    private static function hasControl(string $value): bool
    {
        return preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1;
    }
}
