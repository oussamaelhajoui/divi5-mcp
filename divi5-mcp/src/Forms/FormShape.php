<?php
namespace Divi5Mcp\Forms;

use Divi5Mcp\Mcp\ToolException;

/**
 * The compact form shape of the Gravity Forms tools and its translation to and from the Gravity Forms form object
 * (docs.gravityforms.com: form object, field object, conditional logic object). Pure: no WordPress, no Gravity Forms.
 *
 * Rules that protect entries: the id of an existing field never changes, its type never changes, the input ids of
 * existing checkbox choices stay, and a new field always gets an id above every id the form has used.
 */
final class FormShape
{
    /** Field types that can be created and changed. Other types are shown and kept as they are. */
    const TYPES = ['text', 'textarea', 'select', 'radio', 'checkbox', 'number', 'email', 'phone', 'website', 'date', 'time', 'name', 'address', 'fileupload', 'hidden', 'html', 'section', 'page', 'consent', 'captcha'];
    /** Types that never store a value in an entry. */
    const DISPLAY_ONLY = ['html', 'section', 'page', 'captcha'];
    const CHOICE_TYPES = ['select', 'radio', 'checkbox'];
    const OPERATORS = ['is', 'isnot', '>', '<', 'contains', 'starts_with', 'ends_with'];
    const NAME_PARTS = ['first' => ['3', 'First'], 'middle' => ['4', 'Middle'], 'last' => ['6', 'Last'], 'suffix' => ['8', 'Suffix']];
    const ADDRESS_INPUTS = ['1' => 'Street Address', '2' => 'Address Line 2', '3' => 'City', '4' => 'State / Province', '5' => 'ZIP / Postal Code', '6' => 'Country'];

    /** compact key => [Gravity Forms key, kind, enum values]. Kinds: s text, h text that may hold HTML, b bool, i whole number, n number. */
    const PROPS = [
        'label' => ['label', 's'],
        'admin_label' => ['adminLabel', 's'],
        'description' => ['description', 'h'],
        'css_class' => ['cssClass', 's'],
        'required' => ['isRequired', 'b'],
        'error_message' => ['errorMessage', 's'],
        'visibility' => ['visibility', 'e', ['visible', 'hidden', 'administrative']],
        'size' => ['size', 'e', ['small', 'medium', 'large']],
        'placeholder' => ['placeholder', 's'],
        'default_value' => ['defaultValue', 's'],
        'max_length' => ['maxLength', 'i'],
        'no_duplicates' => ['noDuplicates', 'b'],
        'min' => ['rangeMin', 'n'],
        'max' => ['rangeMax', 'n'],
        'number_format' => ['numberFormat', 'e', ['decimal_dot', 'decimal_comma', 'currency']],
        'confirm' => ['emailConfirmEnabled', 'b'],
        'phone_format' => ['phoneFormat', 'e', ['standard', 'international']],
        'date_type' => ['dateType', 'e', ['datepicker', 'datefield', 'datedropdown']],
        'date_format' => ['dateFormat', 'e', ['mdy', 'dmy', 'dmy_dash', 'dmy_dot', 'ymd_slash', 'ymd_dash', 'ymd_dot']],
        'time_format' => ['timeFormat', 'e', ['12', '24']],
        'address_type' => ['addressType', 'e', ['international', 'us', 'canadian']],
        'default_country' => ['defaultCountry', 's'],
        'allowed_extensions' => ['allowedExtensions', 's'],
        'max_file_size_mb' => ['maxFileSize', 'i'],
        'multiple' => ['multipleFiles', 'b'],
        'max_files' => ['maxFiles', 'i'],
        'content' => ['content', 'h'],
        'checkbox_label' => ['checkboxLabel', 'h'],
    ];
    const COMMON = ['label', 'admin_label', 'description', 'css_class', 'required', 'error_message', 'visibility', 'size'];
    /** type => the keys it accepts besides COMMON (choices, name_parts, next_button and previous_button are handled apart). */
    const TYPE_PROPS = [
        'text' => ['placeholder', 'default_value', 'max_length', 'no_duplicates'],
        'textarea' => ['placeholder', 'default_value', 'max_length'],
        'select' => ['placeholder', 'choices'],
        'radio' => ['choices'],
        'checkbox' => ['choices'],
        'number' => ['placeholder', 'default_value', 'min', 'max', 'number_format', 'no_duplicates'],
        'email' => ['placeholder', 'default_value', 'confirm', 'no_duplicates'],
        'phone' => ['placeholder', 'default_value', 'phone_format', 'no_duplicates'],
        'website' => ['placeholder', 'default_value'],
        'date' => ['placeholder', 'default_value', 'date_type', 'date_format'],
        'time' => ['time_format'],
        'name' => ['name_parts'],
        'address' => ['address_type', 'default_country'],
        'fileupload' => ['allowed_extensions', 'max_file_size_mb', 'multiple', 'max_files'],
        'hidden' => ['default_value'],
        'html' => ['content'],
        'section' => [],
        'page' => ['next_button', 'previous_button'],
        'consent' => ['checkbox_label'],
        'captcha' => [],
    ];

    /** compact setting => [Gravity Forms key, kind, enum values] for the flat settings. */
    const SETTINGS = [
        'title' => ['title', 's'],
        'description' => ['description', 'h'],
        'label_placement' => ['labelPlacement', 'e', ['top_label', 'left_label', 'right_label']],
        'description_placement' => ['descriptionPlacement', 'e', ['above', 'below']],
        'sub_label_placement' => ['subLabelPlacement', 'e', ['above', 'below']],
        'css_class' => ['cssClass', 's'],
        'required_indicator' => ['requiredIndicator', 'e', ['text', 'asterisk', 'custom']],
        'validation_summary' => ['validationSummary', 'b'],
        'animation' => ['enableAnimation', 'b'],
        'honeypot' => ['enableHoneypot', 'b'],
        'honeypot_action' => ['honeypotAction', 'e', ['abort', 'spam']],
    ];
    const SETTING_GROUPS = ['button_text', 'progress', 'page_names', 'limit_entries', 'schedule', 'require_login', 'save_and_continue'];
    const PERIODS = ['', 'day', 'week', 'month', 'year'];
    const PROGRESS = ['steps', 'percentage', 'none'];

    // ------------------------------------------------------------------------------------------------- reading

    /** Short hash of a form object: changes whenever anything in the form changes. */
    public static function hash(array $form): string
    {
        unset($form['date_updated']);
        return substr(sha1((string) json_encode(self::sorted($form))), 0, 16);
    }

    private static function sorted($value)
    {
        if (!is_array($value)) {
            return is_bool($value) || $value === null ? $value : (string) $value;
        }
        $isList = $value === [] || array_keys($value) === range(0, count($value) - 1);
        if (!$isList) {
            ksort($value, SORT_STRING);
        }
        return array_map([self::class, 'sorted'], $value);
    }

    /** @return array<int, array> the form's fields as plain arrays */
    public static function fields(array $form): array
    {
        $out = [];
        foreach (is_array($form['fields'] ?? null) ? $form['fields'] : [] as $field) {
            if (is_object($field)) {
                $field = get_object_vars($field);
            }
            if (is_array($field) && isset($field['id'])) {
                $out[] = $field;
            }
        }
        return $out;
    }

    /** The compact description of one field. */
    public static function describeField(array $f): array
    {
        $type = (string) ($f['type'] ?? '');
        $out = ['id' => (int) $f['id'], 'type' => $type, 'label' => (string) ($f['label'] ?? '')];
        if (!in_array($type, self::TYPES, true)) {
            return $out + ['required' => !empty($f['isRequired']), 'supported' => false];
        }
        foreach (array_merge(self::COMMON, self::TYPE_PROPS[$type]) as $key) {
            if (!isset(self::PROPS[$key]) || $key === 'label') {
                continue;
            }
            [$gf, $kind] = self::PROPS[$key];
            $value = $f[$gf] ?? null;
            if ($key === 'required') {
                if (!in_array($type, self::DISPLAY_ONLY, true) && $type !== 'hidden') {
                    $out['required'] = !empty($value);
                }
            } elseif ($kind === 'b') {
                if (!empty($value)) {
                    $out[$key] = true;
                }
            } elseif ($value !== null && $value !== '' && $value !== false && !($key === 'visibility' && $value === 'visible') && !($key === 'size' && $value === 'large')) {
                $out[$key] = $kind === 'i' ? (int) $value : ($kind === 'n' && is_numeric($value) ? $value + 0 : (string) $value);
            }
        }
        if (in_array($type, self::CHOICE_TYPES, true)) {
            $out['choices'] = [];
            foreach (is_array($f['choices'] ?? null) ? $f['choices'] : [] as $choice) {
                $text = (string) ($choice['text'] ?? '');
                $value = (string) ($choice['value'] ?? $text);
                $out['choices'][] = ['text' => $text] + ($value !== $text ? ['value' => $value] : []) + (!empty($choice['isSelected']) ? ['selected' => true] : []);
            }
        }
        if ($type === 'name') {
            $out['name_parts'] = [];
            foreach (self::NAME_PARTS as $part => $spec) {
                foreach (is_array($f['inputs'] ?? null) ? $f['inputs'] : [] as $input) {
                    if ((string) ($input['id'] ?? '') === $f['id'] . '.' . $spec[0] && empty($input['isHidden'])) {
                        $out['name_parts'][] = $part;
                    }
                }
            }
        }
        if ($type === 'page') {
            $out['next_button'] = (string) ($f['nextButton']['text'] ?? 'Next');
            $out['previous_button'] = (string) ($f['previousButton']['text'] ?? 'Previous');
        }
        $logic = self::logicFromGf($f['conditionalLogic'] ?? null);
        if ($logic !== null) {
            $out['conditional_logic'] = $logic;
        }
        return $out;
    }

    /** The compact description of the form settings. */
    public static function describeSettings(array $form): array
    {
        $out = [];
        foreach (self::SETTINGS as $key => $spec) {
            $value = $form[$spec[0]] ?? null;
            $out[$key] = $spec[1] === 'b' ? !empty($value) : (string) ($value ?? '');
        }
        $out['button_text'] = (string) ($form['button']['text'] ?? '');
        $out['limit_entries'] = [
            'enabled' => !empty($form['limitEntries']),
            'count' => (int) ($form['limitEntriesCount'] ?? 0),
            'period' => (string) ($form['limitEntriesPeriod'] ?? ''),
            'message' => (string) ($form['limitEntriesMessage'] ?? ''),
        ];
        $out['schedule'] = [
            'enabled' => !empty($form['scheduleForm']),
            'start' => self::scheduleRead($form, 'Start'),
            'end' => self::scheduleRead($form, 'End'),
            'pending_message' => (string) ($form['schedulePendingMessage'] ?? ''),
            'expired_message' => (string) ($form['scheduleMessage'] ?? ''),
        ];
        $out['require_login'] = ['enabled' => !empty($form['requireLogin']), 'message' => (string) ($form['requireLoginMessage'] ?? '')];
        $out['save_and_continue'] = ['enabled' => !empty($form['save']['enabled']), 'link_text' => (string) ($form['save']['button']['text'] ?? '')];
        $pages = 1;
        foreach (self::fields($form) as $field) {
            $pages += ($field['type'] ?? '') === 'page' ? 1 : 0;
        }
        if ($pages > 1) {
            $out['progress'] = (string) ($form['pagination']['type'] ?? 'steps');
            $out['page_names'] = array_values(array_map('strval', (array) ($form['pagination']['pages'] ?? [])));
        }
        return $out;
    }

    /** "YYYY-MM-DD HH:MM" from Gravity Forms' scheduleStart / scheduleStartHour / ...Minute / ...Ampm, or "". */
    public static function scheduleRead(array $form, string $which): string
    {
        $date = (string) ($form['schedule' . $which] ?? '');
        if (!preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $date, $m)) {
            return '';
        }
        $hour = (int) ($form['schedule' . $which . 'Hour'] ?? 12) % 12;
        if (strtolower((string) ($form['schedule' . $which . 'Ampm'] ?? 'am')) === 'pm') {
            $hour += 12;
        }
        return sprintf('%04d-%02d-%02d %02d:%02d', $m[3], $m[1], $m[2], $hour, (int) ($form['schedule' . $which . 'Minute'] ?? 0));
    }

    /** @return array<string, mixed> the Gravity Forms keys for one schedule moment ("" clears it) */
    public static function scheduleWrite(string $value, string $which): array
    {
        $p = 'schedule' . $which;
        if ($value === '') {
            return [$p => '', $p . 'Hour' => '', $p . 'Minute' => '', $p . 'Ampm' => ''];
        }
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?$/', $value, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (int) ($m[4] ?? 0) > 23 || (int) ($m[5] ?? 0) > 59) {
            throw new ToolException(sprintf('schedule.%s must be "YYYY-MM-DD HH:MM" (24-hour clock, site time) or "" for none.', strtolower($which)));
        }
        $hour = (int) ($m[4] ?? 0);
        return [
            $p => sprintf('%02d/%02d/%04d', $m[2], $m[3], $m[1]),
            $p . 'Hour' => $hour % 12 === 0 ? 12 : $hour % 12,
            $p . 'Minute' => (int) ($m[5] ?? 0),
            $p . 'Ampm' => $hour >= 12 ? 'pm' : 'am',
        ];
    }

    /** @return array{action: string, match: string, rules: array}|null */
    public static function logicFromGf($raw): ?array
    {
        if (!is_array($raw) || !is_array($raw['rules'] ?? null) || $raw['rules'] === []) {
            return null;
        }
        $rules = [];
        foreach ($raw['rules'] as $rule) {
            $id = (string) ($rule['fieldId'] ?? '');
            $rules[] = ['field_id' => ctype_digit($id) ? (int) $id : $id, 'operator' => (string) ($rule['operator'] ?? 'is'), 'value' => (string) ($rule['value'] ?? '')];
        }
        return ['action' => (string) ($raw['actionType'] ?? 'show'), 'match' => (string) ($raw['logicType'] ?? 'all'), 'rules' => $rules];
    }

    /**
     * @param mixed $input {action: show|hide, match: all|any, rules: [{field_id, operator, value}]}, or null / false for none
     * @param int[] $fieldIds ids of the fields that store a value
     * @return array|string the Gravity Forms conditional logic object, or "" for none
     */
    public static function logicToGf($input, array $fieldIds, string $what, ?int $self = null)
    {
        if ($input === null || $input === false || $input === [] || $input === '') {
            return '';
        }
        if (!is_array($input) || !is_array($input['rules'] ?? null) || $input['rules'] === []) {
            throw new ToolException($what . ': conditional_logic must be {action: "show" | "hide", match: "all" | "any", rules: [{field_id, operator, value}]} with at least one rule, or null for none.');
        }
        $action = (string) ($input['action'] ?? 'show');
        $match = (string) ($input['match'] ?? 'all');
        if (!in_array($action, ['show', 'hide'], true) || !in_array($match, ['all', 'any'], true)) {
            throw new ToolException($what . ': conditional_logic.action is "show" or "hide" and match is "all" or "any".');
        }
        $rules = [];
        foreach ($input['rules'] as $rule) {
            $id = is_array($rule) ? ($rule['field_id'] ?? null) : null;
            $fieldId = (int) floor((float) $id);
            $operator = is_array($rule) ? (string) ($rule['operator'] ?? 'is') : '';
            if (!is_numeric($id) || !in_array($fieldId, $fieldIds, true) || $fieldId === $self) {
                throw new ToolException(sprintf('%s: conditional_logic rule field_id %s is not another field of this form that stores a value (valid: %s).', $what, json_encode($id), implode(', ', array_diff($fieldIds, [$self])) ?: 'none'));
            }
            if (!in_array($operator, self::OPERATORS, true)) {
                throw new ToolException(sprintf('%s: conditional_logic operator must be one of: %s.', $what, implode(', ', self::OPERATORS)));
            }
            $value = $rule['value'] ?? '';
            if (!is_scalar($value)) {
                throw new ToolException($what . ': conditional_logic rule value must be text.');
            }
            $rules[] = ['fieldId' => (string) $id, 'operator' => $operator, 'value' => (string) $value];
        }
        return ['actionType' => $action, 'logicType' => $match, 'rules' => $rules];
    }

    // ------------------------------------------------------------------------------------------------- writing

    /**
     * Builds a new form object from the compact shape.
     *
     * @param mixed $input {settings: {title, ...}, fields: [...]}
     * @param callable|null $html cleans a text that may hold HTML (the caller passes wp_kses_post when needed)
     * @return array the Gravity Forms form object, without notifications and confirmations
     */
    public static function create($input, ?callable $html = null): array
    {
        if (!is_array($input)) {
            throw new ToolException('"form" must be an object {settings: {title, ...}, fields: [{type, label, ...}]}.');
        }
        self::onlyKeys($input, ['settings', 'fields', 'notifications', 'confirmations'], '"form"');
        if (!is_array($input['settings'] ?? null) || trim((string) ($input['settings']['title'] ?? '')) === '') {
            throw new ToolException('form.settings.title is required.');
        }
        if (!is_array($input['fields'] ?? null) || $input['fields'] === []) {
            throw new ToolException('form.fields must list at least one field.');
        }
        $form = [
            'title' => '',
            'description' => '',
            'labelPlacement' => 'top_label',
            'descriptionPlacement' => 'below',
            'subLabelPlacement' => 'below',
            'button' => ['type' => 'text', 'text' => 'Submit', 'imageUrl' => ''],
            'fields' => [],
            'enableHoneypot' => true,
            'honeypotAction' => 'spam',
            'enableAnimation' => false,
            'cssClass' => '',
            'requiredIndicator' => 'text',
            'validationSummary' => false,
            'markupVersion' => 2,
        ];
        return self::update($form, $input, $html)['form'];
    }

    /**
     * Applies the compact shape to an existing form object. "settings" changes only the given settings; "fields",
     * when given, is the complete new field list in order: {id} alone keeps a field as it is, {id, ...} changes it,
     * an item without id is a new field, and an existing field that is not listed is removed.
     *
     * @param mixed $input
     * @return array{form: array, added: int[], changed: int[], removed: array<int, array{id: int, type: string, label: string, stores_values: bool}>}
     */
    public static function update(array $form, $input, ?callable $html = null): array
    {
        if (!is_array($input)) {
            throw new ToolException('"form" must be an object {settings: {...}, fields: [...]}.');
        }
        $existing = [];
        foreach (self::fields($form) as $field) {
            $existing[(int) $field['id']] = $field;
        }
        $formId = isset($form['id']) ? (int) $form['id'] : null;
        $added = [];
        $changed = [];
        $removed = [];
        $fields = array_values($existing);

        if (array_key_exists('fields', $input)) {
            if (!is_array($input['fields']) || $input['fields'] === [] || array_keys($input['fields']) !== range(0, count($input['fields']) - 1)) {
                throw new ToolException('form.fields must be a list with at least one field.');
            }
            $explicit = $existing === [];
            $next = max($existing === [] ? 0 : max(array_keys($existing)), (int) ($form['nextFieldId'] ?? 1) - 1) + 1;
            $seen = [];
            $fields = [];
            foreach ($input['fields'] as $i => $item) {
                $what = 'fields[' . $i . ']';
                if (!is_array($item)) {
                    throw new ToolException($what . ' must be an object {type, label, ...}.');
                }
                $id = null;
                if (array_key_exists('id', $item)) {
                    if (!is_int($item['id']) || $item['id'] < 1) {
                        throw new ToolException($what . '.id must be a positive whole number.');
                    }
                    $id = $item['id'];
                    if (isset($seen[$id])) {
                        throw new ToolException(sprintf('%s: field id %d is listed twice.', $what, $id));
                    }
                    if (!isset($existing[$id]) && !$explicit) {
                        throw new ToolException(sprintf('%s: field id %d does not exist in this form (existing: %s). Leave "id" out for a new field; it gets the next free id.', $what, $id, implode(', ', array_keys($existing))));
                    }
                }
                if ($id !== null && isset($existing[$id])) {
                    $seen[$id] = true;
                    $raw = $existing[$id];
                    $type = (string) ($raw['type'] ?? '');
                    if (isset($item['type']) && $item['type'] !== $type) {
                        throw new ToolException(sprintf('%s: field %d is of type "%s"; the type of an existing field cannot change because entries depend on it. Add a new field and remove the old one.', $what, $id, $type));
                    }
                    $rest = array_diff_key($item, ['id' => 1, 'type' => 1]);
                    if ($rest === []) {
                        $fields[] = $raw;
                        continue;
                    }
                    if (!in_array($type, self::TYPES, true)) {
                        throw new ToolException(sprintf('%s: field %d is of type "%s", which these tools do not change; pass only {"id": %d} to keep it, or edit it in the form editor.', $what, $id, $type, $id));
                    }
                    $fields[] = self::applyField($raw, $rest, $type, $what, $html);
                    continue;
                }
                $type = is_string($item['type'] ?? null) ? $item['type'] : '';
                if (!in_array($type, self::TYPES, true)) {
                    throw new ToolException(sprintf('%s.type %s is not supported. Supported: %s.', $what, json_encode($item['type'] ?? null), implode(', ', self::TYPES)));
                }
                if ($id === null) {
                    while (isset($seen[$next])) {
                        $next++;
                    }
                    $id = $next++;
                } else {
                    $next = max($next, $id + 1);
                }
                $seen[$id] = true;
                $fields[] = self::applyField(self::blankField($type, $id, $formId), array_diff_key($item, ['id' => 1, 'type' => 1]), $type, $what, $html, true);
                $added[] = $id;
            }
            foreach ($existing as $id => $raw) {
                if (!isset($seen[$id])) {
                    $type = (string) ($raw['type'] ?? '');
                    $removed[] = ['id' => $id, 'type' => $type, 'label' => (string) ($raw['label'] ?? ''), 'stores_values' => !in_array($type, self::DISPLAY_ONLY, true)];
                }
            }
        }

        // Conditional logic is resolved once every field id is known.
        $valueIds = [];
        foreach ($fields as $field) {
            if (!in_array((string) ($field['type'] ?? ''), self::DISPLAY_ONLY, true)) {
                $valueIds[] = (int) $field['id'];
            }
        }
        foreach ($fields as $i => $field) {
            if (array_key_exists('__logic', $field)) {
                $fields[$i]['conditionalLogic'] = self::logicToGf($field['__logic'], $valueIds, 'field ' . $field['id'], (int) $field['id']);
                unset($fields[$i]['__logic']);
            }
            if (isset($existing[(int) $field['id']]) && $fields[$i] != $existing[(int) $field['id']]) {
                $changed[] = (int) $field['id'];
            }
        }

        $form['fields'] = $fields;
        if (array_key_exists('settings', $input)) {
            $form = self::applySettings($form, $input['settings'], $html);
        }
        $form = self::paginate($form);
        return ['form' => $form, 'added' => $added, 'changed' => $changed, 'removed' => $removed];
    }

    private static function blankField(string $type, int $id, ?int $formId): array
    {
        $field = ['type' => $type, 'id' => $id, 'label' => '', 'adminLabel' => '', 'isRequired' => false, 'size' => 'large', 'errorMessage' => '', 'visibility' => 'visible', 'inputs' => null, 'description' => '', 'cssClass' => '', 'conditionalLogic' => ''];
        if ($formId !== null) {
            $field['formId'] = $formId;
        }
        switch ($type) {
            case 'name':
                $field['nameFormat'] = 'advanced';
                $field['inputs'] = [];
                foreach (self::NAME_PARTS as $part => $spec) {
                    $field['inputs'][] = ['id' => $id . '.' . $spec[0], 'label' => $spec[1], 'name' => '', 'isHidden' => !in_array($part, ['first', 'last'], true)];
                }
                break;
            case 'address':
                $field['addressType'] = 'international';
                $field['inputs'] = [];
                foreach (self::ADDRESS_INPUTS as $n => $label) {
                    $field['inputs'][] = ['id' => $id . '.' . $n, 'label' => $label, 'name' => ''];
                }
                break;
            case 'consent':
                $field['checkboxLabel'] = 'I agree to the privacy policy.';
                $field['choices'] = [['text' => 'Checked', 'value' => '1', 'isSelected' => false]];
                $field['inputs'] = [
                    ['id' => $id . '.1', 'label' => 'Consent', 'name' => ''],
                    ['id' => $id . '.2', 'label' => 'Text', 'name' => '', 'isHidden' => true],
                    ['id' => $id . '.3', 'label' => 'Description', 'name' => '', 'isHidden' => true],
                ];
                break;
            case 'page':
                $field['nextButton'] = ['type' => 'text', 'text' => 'Next', 'imageUrl' => ''];
                $field['previousButton'] = ['type' => 'text', 'text' => 'Previous', 'imageUrl' => ''];
                break;
            case 'captcha':
                $field['label'] = 'CAPTCHA';
                break;
            case 'html':
                $field['content'] = '';
                break;
            case 'date':
                $field['dateType'] = 'datepicker';
                $field['dateFormat'] = 'mdy';
                break;
        }
        return $field;
    }

    private static function applyField(array $field, array $input, string $type, string $what, ?callable $html, bool $isNew = false): array
    {
        $allowed = array_merge(self::COMMON, self::TYPE_PROPS[$type], ['conditional_logic']);
        if (in_array($type, self::DISPLAY_ONLY, true) || $type === 'hidden') {
            $allowed = array_values(array_diff($allowed, ['required', 'error_message', 'size'], in_array($type, ['page', 'hidden'], true) ? ['description'] : []));
        }
        if ($type === 'page') {
            $allowed = array_values(array_diff($allowed, ['label', 'admin_label', 'visibility']));
        }
        self::onlyKeys($input, $allowed, $what . ' (type ' . $type . ')');
        $id = (int) $field['id'];
        foreach ($input as $key => $value) {
            if ($key === 'conditional_logic') {
                $field['__logic'] = $value;
            } elseif ($key === 'choices') {
                $field = self::applyChoices($field, $value, $type, $what);
            } elseif ($key === 'name_parts') {
                if (!is_array($value) || $value === [] || array_diff($value, array_keys(self::NAME_PARTS)) !== []) {
                    throw new ToolException($what . '.name_parts must be a list out of: ' . implode(', ', array_keys(self::NAME_PARTS)) . '.');
                }
                foreach (is_array($field['inputs'] ?? null) ? $field['inputs'] : [] as $i => $inputRow) {
                    foreach (self::NAME_PARTS as $part => $spec) {
                        if ((string) ($inputRow['id'] ?? '') === $id . '.' . $spec[0]) {
                            $field['inputs'][$i]['isHidden'] = !in_array($part, $value, true);
                        }
                    }
                }
            } elseif ($key === 'next_button' || $key === 'previous_button') {
                $gf = $key === 'next_button' ? 'nextButton' : 'previousButton';
                $field[$gf] = ['type' => 'text', 'text' => self::text($value, $what . '.' . $key, 100), 'imageUrl' => ''];
            } else {
                $field[self::PROPS[$key][0]] = self::value(self::PROPS[$key], $value, $what . '.' . $key, $html);
            }
        }
        if ($isNew) {
            if (!in_array($type, ['html', 'page', 'captcha'], true) && trim((string) $field['label']) === '') {
                throw new ToolException($what . ': a ' . $type . ' field needs a "label".');
            }
            if (in_array($type, self::CHOICE_TYPES, true) && empty($field['choices'])) {
                throw new ToolException($what . ': a ' . $type . ' field needs "choices".');
            }
        }
        if ($type === 'email') {
            $field['inputs'] = !empty($field['emailConfirmEnabled'])
                ? [['id' => (string) $id, 'label' => 'Enter Email', 'name' => ''], ['id' => $id . '.2', 'label' => 'Confirm Email', 'name' => '']]
                : null;
        }
        if (isset($field['rangeMin'], $field['rangeMax']) && $field['rangeMin'] !== '' && $field['rangeMax'] !== '' && $field['rangeMin'] > $field['rangeMax']) {
            throw new ToolException($what . ': min is larger than max.');
        }
        return $field;
    }

    /** Choices as {text, value?, selected?} or plain texts. Input ids of existing checkbox choices are kept (matched by value). */
    private static function applyChoices(array $field, $value, string $type, string $what): array
    {
        if (!is_array($value) || $value === [] || count($value) > 200) {
            throw new ToolException($what . '.choices must be a list of 1 to 200 choices: texts, or {text, value, selected}.');
        }
        $choices = [];
        $values = [];
        $separate = false;
        foreach ($value as $choice) {
            if (is_string($choice)) {
                $choice = ['text' => $choice];
            }
            if (!is_array($choice) || !is_string($choice['text'] ?? null) || trim($choice['text']) === '') {
                throw new ToolException($what . '.choices: every choice needs a "text".');
            }
            self::onlyKeys($choice, ['text', 'value', 'selected'], $what . '.choices');
            $text = trim($choice['text']);
            $val = isset($choice['value']) && is_scalar($choice['value']) ? (string) $choice['value'] : $text;
            if (isset($values[$val])) {
                throw new ToolException(sprintf('%s.choices: the value %s is used twice.', $what, json_encode($val)));
            }
            $values[$val] = true;
            $separate = $separate || $val !== $text;
            $choices[] = ['text' => $text, 'value' => $val, 'isSelected' => !empty($choice['selected']), 'price' => ''];
        }
        if ($type === 'checkbox') {
            $id = (int) $field['id'];
            $old = [];
            $max = 0;
            foreach (is_array($field['inputs'] ?? null) ? $field['inputs'] : [] as $n => $input) {
                $number = (int) substr(strrchr((string) ($input['id'] ?? '.0'), '.'), 1);
                $max = max($max, $number);
                $oldValue = (string) ($field['choices'][$n]['value'] ?? ($field['choices'][$n]['text'] ?? ''));
                $old[$oldValue] = (string) $input['id'];
            }
            $inputs = [];
            foreach ($choices as $choice) {
                if (isset($old[$choice['value']])) {
                    $inputId = $old[$choice['value']];
                } else {
                    do {
                        $max++;
                    } while ($max % 10 === 0);
                    $inputId = $id . '.' . $max;
                }
                $inputs[] = ['id' => $inputId, 'label' => $choice['text'], 'name' => ''];
            }
            $field['inputs'] = $inputs;
        }
        $field['choices'] = $choices;
        $field['enableChoiceValue'] = $separate;
        return $field;
    }

    private static function applySettings(array $form, $settings, ?callable $html): array
    {
        if (!is_array($settings)) {
            throw new ToolException('form.settings must be an object.');
        }
        self::onlyKeys($settings, array_merge(array_keys(self::SETTINGS), self::SETTING_GROUPS), 'form.settings');
        foreach ($settings as $key => $value) {
            $what = 'settings.' . $key;
            if (isset(self::SETTINGS[$key])) {
                $form[self::SETTINGS[$key][0]] = self::value(self::SETTINGS[$key], $value, $what, $html);
                if ($key === 'title' && trim((string) $form['title']) === '') {
                    throw new ToolException('settings.title may not be empty.');
                }
                continue;
            }
            switch ($key) {
                case 'button_text':
                    $form['button'] = ['type' => 'text', 'text' => self::text($value, $what, 100), 'imageUrl' => ''];
                    break;
                case 'progress':
                    if (!in_array($value, self::PROGRESS, true)) {
                        throw new ToolException('settings.progress must be one of: ' . implode(', ', self::PROGRESS) . '.');
                    }
                    $form['pagination'] = ['type' => $value] + (is_array($form['pagination'] ?? null) ? $form['pagination'] : ['pages' => []]);
                    $form['pagination']['type'] = $value;
                    break;
                case 'page_names':
                    if (!is_array($value)) {
                        throw new ToolException('settings.page_names must be a list of texts, one per page.');
                    }
                    $form['pagination'] = (is_array($form['pagination'] ?? null) ? $form['pagination'] : ['type' => 'steps']);
                    $form['pagination']['pages'] = array_values(array_map(function ($name) {
                        return self::text($name, 'settings.page_names', 100);
                    }, $value));
                    break;
                case 'limit_entries':
                    $group = self::group($value, ['enabled', 'count', 'period', 'message'], $what);
                    if (array_key_exists('enabled', $group)) {
                        $form['limitEntries'] = self::value(['', 'b'], $group['enabled'], $what . '.enabled', null);
                    }
                    if (array_key_exists('count', $group)) {
                        $form['limitEntriesCount'] = self::value(['', 'i'], $group['count'], $what . '.count', null);
                    }
                    if (array_key_exists('period', $group)) {
                        $form['limitEntriesPeriod'] = self::value(['', 'e', self::PERIODS], $group['period'], $what . '.period', null);
                    }
                    if (array_key_exists('message', $group)) {
                        $form['limitEntriesMessage'] = self::value(['', 'h'], $group['message'], $what . '.message', $html);
                    }
                    if (!empty($form['limitEntries']) && (int) ($form['limitEntriesCount'] ?? 0) < 1) {
                        throw new ToolException('settings.limit_entries: "count" must be at least 1 when the limit is enabled.');
                    }
                    break;
                case 'schedule':
                    $group = self::group($value, ['enabled', 'start', 'end', 'pending_message', 'expired_message'], $what);
                    if (array_key_exists('enabled', $group)) {
                        $form['scheduleForm'] = self::value(['', 'b'], $group['enabled'], $what . '.enabled', null);
                    }
                    foreach (['start' => 'Start', 'end' => 'End'] as $k => $which) {
                        if (array_key_exists($k, $group)) {
                            $form = array_merge($form, self::scheduleWrite(self::text($group[$k], $what . '.' . $k, 20), $which));
                        }
                    }
                    if (array_key_exists('pending_message', $group)) {
                        $form['schedulePendingMessage'] = self::value(['', 'h'], $group['pending_message'], $what . '.pending_message', $html);
                    }
                    if (array_key_exists('expired_message', $group)) {
                        $form['scheduleMessage'] = self::value(['', 'h'], $group['expired_message'], $what . '.expired_message', $html);
                    }
                    $start = self::scheduleRead($form, 'Start');
                    $end = self::scheduleRead($form, 'End');
                    if (!empty($form['scheduleForm']) && $start === '' && $end === '') {
                        throw new ToolException('settings.schedule: give "start" and/or "end" when the schedule is enabled.');
                    }
                    if ($start !== '' && $end !== '' && $start >= $end) {
                        throw new ToolException('settings.schedule: "end" must be after "start".');
                    }
                    break;
                case 'require_login':
                    $group = self::group($value, ['enabled', 'message'], $what);
                    if (array_key_exists('enabled', $group)) {
                        $form['requireLogin'] = self::value(['', 'b'], $group['enabled'], $what . '.enabled', null);
                    }
                    if (array_key_exists('message', $group)) {
                        $form['requireLoginMessage'] = self::value(['', 'h'], $group['message'], $what . '.message', $html);
                    }
                    break;
                case 'save_and_continue':
                    $group = self::group($value, ['enabled', 'link_text'], $what);
                    $save = is_array($form['save'] ?? null) ? $form['save'] : [];
                    $save += ['enabled' => false, 'button' => ['type' => 'link', 'text' => 'Save and Continue Later']];
                    if (array_key_exists('enabled', $group)) {
                        $save['enabled'] = self::value(['', 'b'], $group['enabled'], $what . '.enabled', null);
                    }
                    if (array_key_exists('link_text', $group)) {
                        $save['button'] = ['type' => 'link', 'text' => self::text($group['link_text'], $what . '.link_text', 100)];
                    }
                    $form['save'] = $save;
                    break;
            }
        }
        return $form;
    }

    /** Sets pageNumber on every field and keeps the pagination settings in line with the page fields. */
    private static function paginate(array $form): array
    {
        $page = 1;
        foreach ($form['fields'] as $i => $field) {
            if (($field['type'] ?? '') === 'page') {
                $page++;
            }
            $form['fields'][$i]['pageNumber'] = $page;
        }
        if ($page === 1) {
            $form['pagination'] = null;
            $form['lastPageButton'] = null;
            return $form;
        }
        $pagination = is_array($form['pagination'] ?? null) ? $form['pagination'] : [];
        $pagination += ['type' => 'steps', 'pages' => []];
        $pagination['pages'] = array_slice(array_pad(array_values((array) $pagination['pages']), $page, ''), 0, $page);
        $form['pagination'] = $pagination;
        if (!is_array($form['lastPageButton'] ?? null)) {
            $form['lastPageButton'] = ['type' => 'text', 'text' => 'Previous', 'imageUrl' => ''];
        }
        return $form;
    }

    // ------------------------------------------------------------------------------------------------- values

    /** @param array<string|int, mixed> $input @param string[] $allowed */
    public static function onlyKeys(array $input, array $allowed, string $what): void
    {
        foreach (array_keys($input) as $key) {
            if (!in_array((string) $key, $allowed, true)) {
                throw new ToolException(sprintf('%s: unknown key "%s". Allowed: %s.', $what, (string) $key, implode(', ', $allowed)));
            }
        }
    }

    private static function group($value, array $allowed, string $what): array
    {
        if (!is_array($value)) {
            throw new ToolException($what . ' must be an object {' . implode(', ', $allowed) . '}.');
        }
        self::onlyKeys($value, $allowed, $what);
        return $value;
    }

    public static function text($value, string $what, int $max = 20000): string
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new ToolException($what . ' must be text.');
        }
        $value = (string) $value;
        if (strlen($value) > $max) {
            throw new ToolException(sprintf('%s is too long (%d bytes, at most %d).', $what, strlen($value), $max));
        }
        return $value;
    }

    /** @param array $spec [gf key, kind, enum] */
    private static function value(array $spec, $value, string $what, ?callable $html)
    {
        switch ($spec[1]) {
            case 'b':
                if (!is_bool($value)) {
                    throw new ToolException($what . ' must be true or false.');
                }
                return $value;
            case 'i':
                if ($value === '' || $value === null) {
                    return '';
                }
                if (!is_int($value) || $value < 0) {
                    throw new ToolException($what . ' must be a whole number of 0 or more.');
                }
                return $value;
            case 'n':
                if ($value === '' || $value === null) {
                    return '';
                }
                if (!is_int($value) && !is_float($value)) {
                    throw new ToolException($what . ' must be a number.');
                }
                return $value;
            case 'e':
                if (is_int($value)) {
                    $value = (string) $value;
                }
                if (!in_array($value, $spec[2], true)) {
                    throw new ToolException(sprintf('%s must be one of: %s.', $what, implode(', ', array_map('json_encode', $spec[2]))));
                }
                return $value;
            case 'h':
                $text = self::text($value, $what);
                return $html !== null ? (string) $html($text) : $text;
            default:
                $text = self::text($value, $what, 2000);
                if ($text !== strip_tags($text)) {
                    throw new ToolException($what . ' may not contain HTML.');
                }
                return $text;
        }
    }
}
