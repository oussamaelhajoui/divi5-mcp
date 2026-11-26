<?php
namespace Divi5Mcp\Forms;

/**
 * Turns a Gravity Forms entry (docs.gravityforms.com: entry object) into the answer of get_form_entries. Values of
 * e-mail, phone, name and address fields are masked and uploaded files withheld unless unmask is asked for; the IP
 * address, user agent, user id and payment data stored with an entry are never returned. Pure.
 */
final class EntryMask
{
    const PERSONAL_TYPES = ['email', 'phone', 'name', 'address'];
    /** Never returned, masked or not. */
    const WITHHELD_TYPES = ['password', 'creditcard'];
    /** A text field with such a label is treated as personal too. */
    const PERSONAL_LABEL = '/\b(name|naam|nom|nombre|e-?mail|phone|tel|telefoon|telephone|mobile|mobiel|gsm|address|adres|adresse|street|straat|postcode|zip|birth|geboorte|iban|bsn|ssn)\b/i';
    /** Values of these types are a choice, a number or a date: not searched for addresses and phone numbers. */
    const FIXED_VALUE_TYPES = ['select', 'radio', 'checkbox', 'number', 'date', 'time', 'consent', 'website'];
    const MASK = '***';

    /**
     * @param array $entry the entry object
     * @param array<int, array> $fields the form's fields as arrays
     * @return array{id: int, date_created: string, status: string, source_path: string, fields: array}
     */
    public static function entry(array $entry, array $fields, bool $unmask): array
    {
        $out = [
            'id' => (int) ($entry['id'] ?? 0),
            'date_created' => (string) ($entry['date_created'] ?? ''),
            'status' => (string) ($entry['status'] ?? 'active'),
            'source_path' => self::path((string) ($entry['source_url'] ?? '')),
            'fields' => [],
        ];
        foreach ($fields as $field) {
            $type = (string) ($field['type'] ?? '');
            if (in_array($type, FormShape::DISPLAY_ONLY, true)) {
                continue;
            }
            $id = (int) $field['id'];
            $label = (string) ($field['label'] ?? '');
            $row = ['id' => $id, 'label' => $label, 'type' => $type];
            if (in_array($type, self::WITHHELD_TYPES, true)) {
                $out['fields'][] = $row + ['value' => null, 'withheld' => 'never returned'];
                continue;
            }
            $value = self::value($entry, $field);
            if ($value === '' || $value === [] || $value === null) {
                $out['fields'][] = $row + ['value' => $value === [] ? [] : ''];
                continue;
            }
            if ($type === 'fileupload') {
                $files = self::files($value);
                $out['fields'][] = $row + ($unmask ? ['value' => $files] : ['value' => null, 'withheld' => count($files) . ' uploaded file(s); the address is given with unmask: true']);
                continue;
            }
            if (!$unmask) {
                $personal = in_array($type, self::PERSONAL_TYPES, true) || preg_match(self::PERSONAL_LABEL, $label) === 1;
                $value = $personal ? self::mask($value, $type) : (in_array($type, self::FIXED_VALUE_TYPES, true) ? $value : self::scrub($value));
                if ($personal) {
                    $row['masked'] = true;
                }
            }
            $out['fields'][] = $row + ['value' => $value];
        }
        return $out;
    }

    /** The path of a URL without its query string (a query string can carry personal data). */
    public static function path(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        return $path === '' ? '' : $path;
    }

    /** @return mixed text, or label => text for fields with several inputs, or a list for checkboxes */
    private static function value(array $entry, array $field)
    {
        $id = (string) $field['id'];
        $type = (string) ($field['type'] ?? '');
        $inputs = is_array($field['inputs'] ?? null) ? $field['inputs'] : [];
        if ($type === 'consent') {
            return (string) ($entry[$id . '.1'] ?? '') === '' ? '' : 'consent given';
        }
        if ($inputs === [] || !in_array($type, ['name', 'address', 'checkbox'], true)) {
            return self::str($entry[$id] ?? '');
        }
        $parts = [];
        foreach ($inputs as $input) {
            $text = self::str($entry[(string) ($input['id'] ?? '')] ?? '');
            if ($text !== '') {
                $parts[(string) ($input['label'] ?? $input['id'])] = $text;
            }
        }
        if ($type === 'checkbox') {
            return array_values($parts);
        }
        if ($type === 'name') {
            return implode(' ', $parts);
        }
        return $parts;
    }

    private static function str($value): string
    {
        return is_scalar($value) ? (string) $value : (string) json_encode($value);
    }

    /** @return string[] */
    private static function files($value): array
    {
        $text = is_array($value) ? '' : (string) $value;
        $decoded = $text !== '' && $text[0] === '[' ? json_decode($text, true) : null;
        return is_array($decoded) ? array_values(array_map('strval', $decoded)) : [$text];
    }

    /** @param mixed $value */
    public static function mask($value, string $type)
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $part) {
                $out[$key] = $type === 'address' && $key === 'Country' ? $part : self::MASK;
            }
            return $out;
        }
        $value = (string) $value;
        if ($type === 'email' || (strpos($value, '@') !== false && strpos($value, ' ') === false)) {
            return self::maskEmail($value);
        }
        if ($type === 'phone') {
            $digits = preg_replace('/\D/', '', $value);
            return self::MASK . substr((string) $digits, -2);
        }
        if ($type === 'name') {
            $parts = [];
            foreach (preg_split('/\s+/', trim($value)) ?: [] as $word) {
                $parts[] = self::first($word) . self::MASK;
            }
            return implode(' ', $parts);
        }
        return self::MASK;
    }

    public static function maskEmail(string $value): string
    {
        return self::first($value) . self::MASK . '@' . self::MASK;
    }

    private static function first(string $text): string
    {
        return function_exists('mb_substr') ? (string) mb_substr($text, 0, 1, 'UTF-8') : substr($text, 0, 1);
    }

    /** Masks e-mail addresses and long digit runs (phone numbers) inside free text. @param mixed $value */
    public static function scrub($value)
    {
        if (is_array($value)) {
            return array_map([self::class, 'scrub'], $value);
        }
        $text = (string) preg_replace_callback('/[^\s@<>,;:"\'()]+@[a-z0-9-]+(\.[a-z0-9-]+)+/i', function ($m) {
            return self::maskEmail($m[0]);
        }, (string) $value);
        return (string) preg_replace('/\+?\d[\d \-().\/]{7,}\d/', self::MASK, $text);
    }
}
