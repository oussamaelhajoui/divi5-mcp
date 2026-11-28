<?php
namespace Divi5Mcp\Acf;

/**
 * What the tools show of a stored ACF field value and what they accept as a new one. Values of user and password
 * fields are never shown or written; long values are capped. Pure.
 */
final class ValueRules
{
    const HIDDEN_TYPES = ['password' => 'a password field holds a secret', 'user' => 'a user field points at user accounts (personal data)'];
    const NO_VALUE_TYPES = ['message', 'tab', 'accordion'];
    const SHOW_TEXT = 2000;
    const SHOW_ITEMS = 50;
    const WRITE_TEXT = 50000;
    const MAX_FIELDS_PER_CALL = 50;

    /**
     * One field for get_field_values.
     *
     * @param array $field ACF field array (key, name, label, type, sub_fields)
     * @param mixed $raw   the unformatted value (acf_get_value)
     * @return array<string, mixed>|null null for fields that hold no value (message, tab, accordion)
     */
    public static function shown(array $field, $raw): ?array
    {
        $type = (string) ($field['type'] ?? '');
        if (in_array($type, self::NO_VALUE_TYPES, true)) {
            return null;
        }
        $row = ['name' => (string) ($field['name'] ?? ''), 'key' => (string) ($field['key'] ?? ''), 'label' => (string) ($field['label'] ?? ''), 'type' => $type];
        if (isset(self::HIDDEN_TYPES[$type])) {
            $row['hidden'] = true;
            $row['has_value'] = !self::isEmpty($raw);
            $row['note'] = 'Not shown: ' . self::HIDDEN_TYPES[$type] . '.';
            return $row;
        }
        if ($type === 'group') {
            $subs = [];
            foreach (isset($field['sub_fields']) && is_array($field['sub_fields']) ? $field['sub_fields'] : [] as $sub) {
                if (!is_array($sub)) {
                    continue;
                }
                $value = is_array($raw) && array_key_exists((string) ($sub['key'] ?? ''), $raw) ? $raw[(string) $sub['key']] : null;
                $shown = self::shown($sub, $value);
                if ($shown !== null) {
                    $subs[] = $shown;
                }
            }
            $row['sub_fields'] = $subs;
            return $row;
        }
        $truncated = false;
        $row['value'] = self::cap($raw, $truncated, 0);
        $row['is_set'] = !self::isEmpty($raw);
        if ($truncated) {
            $row['truncated'] = true;
        }
        if (!isset(FieldGroupRules::TYPES[$type])) {
            $row['writable'] = false;
        }
        return $row;
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function cap($value, bool &$truncated, int $depth)
    {
        if (is_string($value)) {
            if (strlen($value) > self::SHOW_TEXT) {
                $truncated = true;
                return substr($value, 0, self::SHOW_TEXT) . '…';
            }
            return $value;
        }
        if (is_array($value)) {
            if ($depth >= 4) {
                $truncated = true;
                return '(nested value not shown)';
            }
            $out = [];
            foreach ($value as $key => $item) {
                if (count($out) >= self::SHOW_ITEMS) {
                    $truncated = true;
                    break;
                }
                $out[$key] = self::cap($item, $truncated, $depth + 1);
            }
            return $out;
        }
        if (is_object($value)) {
            $truncated = true;
            return '(object not shown)';
        }
        return $value;
    }

    /** @param mixed $value */
    public static function isEmpty($value): bool
    {
        return $value === null || $value === '' || $value === false || $value === [];
    }

    /**
     * A new value in the shape ACF stores for the field type.
     *
     * @param mixed $value
     * @return mixed
     * @throws \InvalidArgumentException with the reason, without the field name
     */
    public static function coerce(array $field, $value)
    {
        $type = (string) ($field['type'] ?? '');
        if (isset(self::HIDDEN_TYPES[$type])) {
            throw new \InvalidArgumentException('this tool does not write ' . $type . ' fields: ' . self::HIDDEN_TYPES[$type] . '.');
        }
        if (in_array($type, self::NO_VALUE_TYPES, true)) {
            throw new \InvalidArgumentException('a ' . $type . ' field holds no value.');
        }
        if (!isset(FieldGroupRules::TYPES[$type])) {
            throw new \InvalidArgumentException('field type "' . $type . '" is not supported by this tool; edit it in wp-admin.');
        }
        switch ($type) {
            case 'text':
            case 'textarea':
            case 'wysiwyg':
                return self::text($value, self::WRITE_TEXT);
            case 'email':
                $text = self::text($value, 254);
                if (filter_var($text, FILTER_VALIDATE_EMAIL) === false) {
                    throw new \InvalidArgumentException('not a valid email address.');
                }
                return $text;
            case 'url':
                $text = self::text($value, 2000);
                if (preg_match('~^(https?://|/)[^\s<>"\']+\z~i', $text) !== 1) {
                    throw new \InvalidArgumentException('must be an http(s) URL or a path starting with "/".');
                }
                return $text;
            case 'number':
            case 'range':
                if (!(is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)))) {
                    throw new \InvalidArgumentException('must be a number.');
                }
                $number = $value + 0;
                foreach (['min' => 1, 'max' => -1] as $bound => $sign) {
                    if (isset($field[$bound]) && is_numeric($field[$bound]) && ($number - $field[$bound]) * $sign < 0) {
                        throw new \InvalidArgumentException(sprintf('must be %s %s.', $bound === 'min' ? 'at least' : 'at most', (string) $field[$bound]));
                    }
                }
                return $number;
            case 'true_false':
                if (!is_bool($value) && $value !== 0 && $value !== 1) {
                    throw new \InvalidArgumentException('must be true or false.');
                }
                return $value ? 1 : 0;
            case 'select':
            case 'checkbox':
                $many = $type === 'checkbox' || !empty($field['multiple']);
                if ($many) {
                    if (!is_array($value)) {
                        throw new \InvalidArgumentException('must be a list of choice values.');
                    }
                    return array_values(array_map(static function ($item) use ($field) {
                        return self::choice($field, $item);
                    }, $value));
                }
                return self::choice($field, $value);
            case 'radio':
            case 'button_group':
                return self::choice($field, $value);
            case 'image':
            case 'file':
                return self::id($value, 'an attachment ID from list_media');
            case 'post_object':
            case 'page_link':
                if (!empty($field['multiple'])) {
                    return self::ids($value, 'post IDs');
                }
                return self::id($value, 'a post ID');
            case 'relationship':
                return self::ids($value, 'post IDs');
            case 'taxonomy':
                $many = !empty($field['multiple']) || in_array((string) ($field['field_type'] ?? ''), ['checkbox', 'multi_select'], true);
                return $many ? self::ids($value, 'term IDs') : self::id($value, 'a term ID');
            case 'date_picker':
                $text = self::text($value, 10);
                if (preg_match('/^(\d{4})-?(\d{2})-?(\d{2})\z/', $text, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                    throw new \InvalidArgumentException('must be a date as YYYY-MM-DD.');
                }
                return $m[1] . $m[2] . $m[3];
            case 'date_time_picker':
                $text = self::text($value, 19);
                if (preg_match('/^(\d{4})-(\d{2})-(\d{2})[ T]([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?\z/', $text, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                    throw new \InvalidArgumentException('must be a date and time as YYYY-MM-DD HH:MM:SS.');
                }
                return sprintf('%s-%s-%s %s:%s:%s', $m[1], $m[2], $m[3], $m[4], $m[5], $m[6] ?? '00');
            case 'time_picker':
                $text = self::text($value, 8);
                if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?\z/', $text, $m) !== 1) {
                    throw new \InvalidArgumentException('must be a time as HH:MM:SS.');
                }
                return sprintf('%s:%s:%s', $m[1], $m[2], $m[3] ?? '00');
            case 'color_picker':
                $text = self::text($value, 40);
                if (preg_match('/^(#[0-9a-fA-F]{3,8}|rgba?\([0-9., %]+\))\z/', $text) !== 1) {
                    throw new \InvalidArgumentException('must be a hex colour or rgb()/rgba().');
                }
                return $text;
            case 'link':
                if (!is_array($value) || count(array_diff(array_map('strval', array_keys($value)), ['title', 'url', 'target'])) > 0 || !isset($value['url'])) {
                    throw new \InvalidArgumentException('must be an object {url, title, target}.');
                }
                $url = self::text($value['url'], 2000);
                if (preg_match('~^(https?://|/|#|mailto:|tel:)[^\s<>"\']*\z~i', $url) !== 1) {
                    throw new \InvalidArgumentException('url must be an http(s) URL, a path, an anchor, mailto: or tel:.');
                }
                $target = isset($value['target']) ? (string) $value['target'] : '';
                if ($target !== '' && $target !== '_blank') {
                    throw new \InvalidArgumentException('target must be "" or "_blank".');
                }
                return ['title' => isset($value['title']) ? self::text($value['title'], 300) : '', 'url' => $url, 'target' => $target];
            case 'group':
                if (!is_array($value) || $value === []) {
                    throw new \InvalidArgumentException('must be an object {sub field name: value}.');
                }
                $byName = [];
                foreach (isset($field['sub_fields']) && is_array($field['sub_fields']) ? $field['sub_fields'] : [] as $sub) {
                    if (is_array($sub) && isset($sub['name'], $sub['key']) && (string) $sub['name'] !== '') {
                        $byName[(string) $sub['name']] = $sub;
                    }
                }
                $out = [];
                foreach ($value as $name => $item) {
                    if (!isset($byName[(string) $name])) {
                        throw new \InvalidArgumentException(sprintf('has no sub field "%s" (sub fields: %s).', (string) $name, implode(', ', array_keys($byName))));
                    }
                    try {
                        $out[(string) $byName[(string) $name]['key']] = $item === null ? '' : self::coerce($byName[(string) $name], $item);
                    } catch (\InvalidArgumentException $e) {
                        throw new \InvalidArgumentException((string) $name . ': ' . $e->getMessage());
                    }
                }
                return $out;
        }
        throw new \InvalidArgumentException('field type "' . $type . '" is not supported by this tool.');
    }

    /** @param mixed $value */
    private static function text($value, int $max): string
    {
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }
        if (!is_string($value) || strlen($value) > $max) {
            throw new \InvalidArgumentException(sprintf('must be text of at most %d characters.', $max));
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $value) === 1) {
            throw new \InvalidArgumentException('must not contain control characters.');
        }
        return $value;
    }

    /** @param mixed $value */
    private static function choice(array $field, $value): string
    {
        $choices = isset($field['choices']) && is_array($field['choices']) ? $field['choices'] : [];
        if (!is_scalar($value) || !array_key_exists((string) $value, $choices)) {
            throw new \InvalidArgumentException('must be one of the choices: ' . implode(', ', array_map('strval', array_keys($choices))) . '.');
        }
        return (string) $value;
    }

    /** @param mixed $value */
    private static function id($value, string $what): int
    {
        if (!(is_int($value) || (is_string($value) && preg_match('/^[1-9][0-9]{0,15}\z/', $value) === 1)) || (int) $value <= 0) {
            throw new \InvalidArgumentException('must be ' . $what . '.');
        }
        return (int) $value;
    }

    /**
     * @param mixed $value
     * @return int[]
     */
    private static function ids($value, string $what): array
    {
        if (!is_array($value) || count($value) > 200) {
            throw new \InvalidArgumentException('must be a list of ' . $what . '.');
        }
        return array_values(array_map(static function ($item) use ($what) {
            return self::id($item, 'a list of ' . $what);
        }, $value));
    }

    /**
     * The Divi dynamic-content token for a custom field: name "custom_meta_<meta key>"
     * (Divi 5.18.2, DynamicContent/DynamicContentOptionPostMetaKey.php, "Simple format").
     */
    public static function bindingToken(string $metaKey, string $before = '', string $after = '', bool $html = false): string
    {
        $settings = ['before' => $before, 'after' => $after];
        if ($html) {
            $settings['enable_html'] = 'on';
        }
        return '$variable(' . json_encode(['type' => 'content', 'value' => ['name' => 'custom_meta_' . $metaKey, 'settings' => $settings]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ')$';
    }

    /** How Divi shows a field of this type through the custom-field token (DynamicContentACFUtils). */
    public static function bindingNote(string $type): string
    {
        switch ($type) {
            case 'image':
                return 'Divi resolves an image field to the image URL: use the token as the src of an image module or of a background image.';
            case 'file':
                return 'Resolves to what the field returns (set return_format "url" on the field to get a link).';
            case 'link':
                return 'A link field is an array; Divi only joins lists of plain text. Use a url field for a bound link, or return_format "url".';
            case 'true_false':
                return 'Resolves to the stored 1 or 0.';
            case 'checkbox':
            case 'select':
                return 'A list of choices is shown joined with ", ".';
            case 'date_picker':
            case 'date_time_picker':
            case 'time_picker':
                return 'Divi formats date fields; optional settings date_format ("default" or "custom") and custom_date_format.';
            case 'wysiwyg':
                return 'HTML is escaped unless settings.enable_html is "on" (needs the unfiltered_html capability when saved in the builder).';
            case 'group':
                return 'A group has no value of its own: bind its sub fields, whose meta key is "<group name>_<sub field name>".';
            case 'password':
            case 'user':
                return 'Do not bind this field type on a public page.';
        }
        return 'Resolves to the stored text.';
    }
}
