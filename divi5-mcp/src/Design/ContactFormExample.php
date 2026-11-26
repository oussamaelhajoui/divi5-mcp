<?php
namespace Divi5Mcp\Design;

use Divi5Mcp\Layout\AttributeReference;

/**
 * The contact_form example: a divi/contact-form with name, e-mail and message fields, built from the site's OWN module
 * metadata. The paths of the recipient address, title, success message, redirect, captcha and message pattern (form)
 * and of field id, title, type, required and full width (field) are found by label and key in the registered settings,
 * not hard-coded, so they follow Divi's metadata. A role the metadata does not have is left out and reported.
 * Pure: arrays in, arrays out.
 */
final class ContactFormExample
{
    const FORM = 'divi/contact-form';
    const FIELD = 'divi/contact-field';

    /** role => [label pattern, optional path pattern, excluded path pattern] */
    const FORM_ROLES = [
        'recipient' => ['/^(e-?mail( address)?|recipient( e-?mail)?|send to)$/i', '', '/fullwidth|field/i'],
        'title' => ['/^title$/i', '/^title\./', ''],
        // Anchored: a "Success Message Text Color" or "Captcha Text" design setting must never get the example text.
        'success_message' => ['/^success message$/i', '', '/color|font|decoration/i'],
        'use_redirect' => ['/(enable|use).*redirect/i', '', ''],
        'redirect_url' => ['/redirect.*url/i', '', '/enable|use/i'],
        'captcha' => ['/^(show |use |enable )?captcha$/i', '', '/color|font|decoration/i'],
        'custom_message' => ['/message pattern|custom message/i', '', ''],
        'button_text' => ['', '/^button\.innerContent\.desktop\.value\.text$/', ''],
    ];

    const FIELD_ROLES = [
        'id' => ['/^(field )?id$/i', '', ''],
        'title' => ['/^(field )?title$/i', '', ''],
        'type' => ['/^(field )?type$/i', '', ''],
        'required' => ['/required/i', '', ''],
        'fullwidth' => ['/full ?width/i', '', ''],
    ];

    const FIELDS = [
        ['id' => 'name', 'title' => 'REPLACE: label of the name field', 'type' => 'input', 'required' => 'on', 'fullwidth' => 'off'],
        ['id' => 'email', 'title' => 'REPLACE: label of the e-mail field', 'type' => 'email', 'required' => 'on', 'fullwidth' => 'off'],
        ['id' => 'message', 'title' => 'REPLACE: label of the message field', 'type' => 'text', 'required' => 'on', 'fullwidth' => 'on'],
    ];

    /**
     * @param mixed $attributes registered attributes of a module
     * @param array<string, array{0: string, 1: string, 2: string}> $roles
     * @return array<string, string> role => value path
     */
    public static function resolve($attributes, array $roles): array
    {
        $paths = AttributeReference::settablePaths($attributes);
        $out = [];
        foreach ($roles as $role => $rule) {
            list($label, $path, $exclude) = $rule;
            foreach ($paths as $p) {
                if ($exclude !== '' && (preg_match($exclude, $p['path']) === 1 || preg_match($exclude, $p['label']) === 1)) {
                    continue;
                }
                $labelOk = $label === '' || preg_match($label, trim($p['label'])) === 1;
                $pathOk = $path === '' || preg_match($path, $p['path']) === 1;
                if ($label === '' && $path === '') {
                    continue;
                }
                if (($label !== '' && $labelOk && $pathOk) || ($label === '' && $pathOk)) {
                    $out[$role] = $p['path'];
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * @param array{settings?: array, attributes?: array, default_attrs?: array}|null $form
     * @param array{settings?: array, attributes?: array, default_attrs?: array}|null $field
     * @return array{node: array, found: array<string, string>, field_found: array<string, string>, missing: string[]}
     * @throws \InvalidArgumentException when the site has no contact form module
     */
    public static function node(ExampleValues $v, ?array $form, ?array $field, string $background): array
    {
        if (!is_array($form) || !is_array($field)) {
            throw new \InvalidArgumentException('Kind "contact_form" needs the modules divi/contact-form and divi/contact-field, which are not available on this site (they are not registered Divi modules here).');
        }
        $formAttrs = isset($form['attributes']) && is_array($form['attributes']) ? $form['attributes'] : [];
        $fieldAttrs = isset($field['attributes']) && is_array($field['attributes']) ? $field['attributes'] : [];
        $found = self::resolve($formAttrs, self::FORM_ROLES);
        $fieldFound = self::resolve($fieldAttrs, self::FIELD_ROLES);

        $attrs = isset($form['default_attrs']) && is_array($form['default_attrs']) ? $form['default_attrs'] : [];
        $values = [
            'recipient' => 'REPLACE: e-mail address that receives the messages',
            'title' => 'REPLACE: form title',
            'success_message' => 'REPLACE: thank-you message after sending',
            'button_text' => 'REPLACE: button label',
            'captcha' => 'on',
            'use_redirect' => 'off',
        ];
        foreach ($values as $role => $value) {
            if (isset($found[$role])) {
                self::setPath($attrs, $found[$role], $value);
            }
        }
        if (isset($formAttrs['button'])) {
            $styled = ExampleParts::button($v, 'x', '', $v->get('colors.accent'), false, $background);
            $decoration = $styled['attrs']['button']['decoration'];
            $attrs['button']['decoration'] = isset($attrs['button']['decoration']) && is_array($attrs['button']['decoration']) ? array_replace_recursive($attrs['button']['decoration'], $decoration) : $decoration;
        }

        $children = [];
        foreach (self::FIELDS as $f) {
            $a = isset($field['default_attrs']) && is_array($field['default_attrs']) ? $field['default_attrs'] : [];
            foreach ($f as $role => $value) {
                if (isset($fieldFound[$role])) {
                    self::setPath($a, $fieldFound[$role], $value);
                }
            }
            $children[] = ['module' => self::FIELD, 'attrs' => $a];
        }
        $missing = [];
        foreach (array_keys(self::FORM_ROLES) as $role) {
            if (!isset($found[$role])) {
                $missing[] = 'form ' . $role;
            }
        }
        foreach (array_keys(self::FIELD_ROLES) as $role) {
            if (!isset($fieldFound[$role])) {
                $missing[] = 'field ' . $role;
            }
        }
        return ['node' => ['module' => self::FORM, 'attrs' => $attrs, 'children' => $children], 'found' => $found, 'field_found' => $fieldFound, 'missing' => $missing];
    }

    /** @param mixed $value */
    private static function setPath(array &$tree, string $path, $value): void
    {
        $ref = &$tree;
        foreach (explode('.', $path) as $key) {
            if (!isset($ref[$key]) || !is_array($ref[$key])) {
                $ref[$key] = [];
            }
            $ref = &$ref[$key];
        }
        $ref = $value;
    }
}
