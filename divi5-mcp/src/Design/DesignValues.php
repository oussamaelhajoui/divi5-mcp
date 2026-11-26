<?php
namespace Divi5Mcp\Design;

/**
 * Validation and merging of the site's design system, free of WordPress calls
 * so it can be tested. Every problem is an \InvalidArgumentException whose
 * message says what is wrong and what is valid.
 */
final class DesignValues
{
    const COLOR_KEYS = ['primary', 'secondary', 'accent', 'dark', 'light', 'text', 'muted'];
    const FONT_KEYS = ['heading', 'body', 'accent', 'heading_weight', 'body_weight'];
    const FONT_WEIGHT_KEYS = ['heading_weight', 'body_weight'];
    const TYPE_LEVELS = ['h1', 'h2', 'h3', 'body'];
    const PADDING_KEYS = ['desktop', 'tablet', 'phone'];
    const BUTTON_KEYS = ['background', 'text_color', 'radius', 'uppercase', 'padding'];
    /** Keys whose value is an object of sub-keys. */
    const GROUPS = [
        'colors' => self::COLOR_KEYS,
        'fonts' => self::FONT_KEYS,
        'section_padding' => self::PADDING_KEYS,
        'button' => self::BUTTON_KEYS,
        'type_scale' => self::TYPE_LEVELS,
    ];
    const SCALARS = ['content_width', 'radius', 'tone', 'use_divi_variables'];
    /** Scalars that are true/false. use_divi_variables: examples and starters point at the synced Divi variables. */
    const BOOLEANS = ['use_divi_variables'];
    const FONT_MAX = 60;
    const TONE_MAX = 300;

    /** Suggested type scale (CSS lengths per level and device), also the stand-in for examples when none is stored. */
    const TYPE_SCALE_DEFAULT = [
        'h1' => ['desktop' => '56px', 'tablet' => '44px', 'phone' => '34px'],
        'h2' => ['desktop' => '40px', 'tablet' => '34px', 'phone' => '28px'],
        'h3' => ['desktop' => '28px', 'tablet' => '24px', 'phone' => '22px'],
        'body' => ['desktop' => '18px', 'tablet' => '17px', 'phone' => '16px'],
    ];

    const LENGTH_EXAMPLE = '"80px", "6vw", "1.5rem", "0"';
    const COLOR_EXAMPLE = '"#0b3d91", "#fff" or "rgba(10, 20, 40, 0.6)"';

    /** @return string[] every top-level key a design system may have */
    public static function keys(): array
    {
        return array_merge(array_keys(self::GROUPS), self::SCALARS);
    }

    public static function isColor(string $value): bool
    {
        $value = trim($value);
        if (preg_match('/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $value) === 1) {
            return true;
        }
        if (preg_match('/^rgba?\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})\s*(?:,\s*(0|1|0?\.\d{1,3}|1\.0{1,3})\s*)?\)$/', $value, $m) === 1) {
            return (int) $m[1] <= 255 && (int) $m[2] <= 255 && (int) $m[3] <= 255;
        }
        return false;
    }

    /** One CSS length: "0" or a number with px, em, rem, vw, vh, vmin, vmax or %. */
    public static function isLength(string $value): bool
    {
        return preg_match('/^(?:0|\d{1,4}(?:\.\d{1,3})?(?:px|em|rem|vw|vh|vmin|vmax|%))$/', trim($value)) === 1;
    }

    /** One to four lengths separated by spaces, as in a CSS padding shorthand. */
    public static function isLengthList(string $value): bool
    {
        $parts = preg_split('/\s+/', trim($value));
        if (!is_array($parts) || count($parts) < 1 || count($parts) > 4) {
            return false;
        }
        foreach ($parts as $part) {
            if (!self::isLength($part)) {
                return false;
            }
        }
        return true;
    }

    public static function isFontName(string $value): bool
    {
        $value = trim($value);
        $length = function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
        // no apostrophe: Divi prints font families quoted as 'VALUE' in CSS
        return $length >= 1 && $length <= self::FONT_MAX && preg_match('/^[\p{L}\p{N} .-]+$/u', $value) === 1;
    }

    /** Text without tags or line breaks, single-spaced. */
    public static function cleanText(string $value): string
    {
        $value = strip_tags($value);
        $value = preg_replace('/\s+/u', ' ', $value);
        return trim(is_string($value) ? $value : '');
    }

    /**
     * Validates a (partial) design system. A null value is kept as null: it means "remove" for merge().
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed> the cleaned partial
     * @throws \InvalidArgumentException
     */
    public static function normalize(array $input): array
    {
        $unknown = array_values(array_diff(array_map('strval', array_keys($input)), self::keys()));
        if (count($unknown) > 0) {
            throw new \InvalidArgumentException(sprintf(
                'Unknown design system key%s: %s. Valid keys: %s.',
                count($unknown) === 1 ? '' : 's',
                implode(', ', $unknown),
                implode(', ', self::keys())
            ));
        }

        $out = [];
        foreach ($input as $key => $value) {
            $key = (string) $key;
            if ($value === null) {
                $out[$key] = null;
            } elseif (in_array($key, self::BOOLEANS, true)) {
                if (!is_bool($value)) {
                    throw new \InvalidArgumentException(sprintf('"%s" must be true or false.', $key));
                }
                $out[$key] = $value;
            } elseif (isset(self::GROUPS[$key])) {
                $out[$key] = self::normalizeGroup($key, $value);
            } else {
                $out[$key] = self::normalizeScalar($key, $value);
            }
        }
        return $out;
    }

    /**
     * @param mixed $value
     * @return array<string, mixed>
     */
    private static function normalizeGroup(string $key, $value): array
    {
        $valid = self::GROUPS[$key];
        if (!is_array($value)) {
            throw new \InvalidArgumentException(sprintf('"%s" must be an object with the keys: %s.', $key, implode(', ', $valid)));
        }
        $unknown = array_values(array_diff(array_map('strval', array_keys($value)), $valid));
        if (count($unknown) > 0) {
            throw new \InvalidArgumentException(sprintf(
                'Unknown key%s in "%s": %s. Valid keys: %s.',
                count($unknown) === 1 ? '' : 's',
                $key,
                implode(', ', $unknown),
                implode(', ', $valid)
            ));
        }
        $out = [];
        foreach ($value as $sub => $item) {
            $sub = (string) $sub;
            $out[$sub] = $item === null ? null : self::normalizeLeaf($key, $sub, $item);
        }
        return $out;
    }

    /** @param mixed $item */
    private static function normalizeLeaf(string $group, string $sub, $item)
    {
        $where = $group . '.' . $sub;
        if ($group === 'type_scale') {
            return self::normalizeScale($sub, $item);
        }
        if ($group === 'fonts' && in_array($sub, self::FONT_WEIGHT_KEYS, true)) {
            return self::normalizeWeight($where, $item);
        }
        if ($group === 'button' && $sub === 'uppercase') {
            if (!is_bool($item)) {
                throw new \InvalidArgumentException('"button.uppercase" must be true or false.');
            }
            return $item;
        }
        if (!is_string($item)) {
            throw new \InvalidArgumentException(sprintf('"%s" must be text.', $where));
        }
        $item = trim($item);
        if ($group === 'colors' || ($group === 'button' && ($sub === 'background' || $sub === 'text_color'))) {
            if (!self::isColor($item)) {
                throw new \InvalidArgumentException(sprintf('"%s" ("%s") is not a valid colour. Use a hex value or rgb()/rgba(), for example %s.', $where, $item, self::COLOR_EXAMPLE));
            }
            return $item;
        }
        if ($group === 'fonts') {
            if (!self::isFontName($item)) {
                throw new \InvalidArgumentException(sprintf('"%s" ("%s") is not a valid font family name. Use plain letters, digits, spaces, dots or hyphens (no apostrophes), at most %d characters, for example "Rubik".', $where, $item, self::FONT_MAX));
            }
            return $item;
        }
        if ($group === 'button' && $sub === 'padding') {
            if (!self::isLengthList($item)) {
                throw new \InvalidArgumentException(sprintf('"button.padding" ("%s") must be one to four CSS lengths, for example "14px 32px".', $item));
            }
            return $item;
        }
        // section_padding.* and button.radius
        if (!self::isLength($item)) {
            throw new \InvalidArgumentException(sprintf('"%s" ("%s") is not a valid CSS length. Use a number with a unit, for example %s.', $where, $item, self::LENGTH_EXAMPLE));
        }
        return $item;
    }

    /**
     * A CSS font weight: 100 to 900 in steps of 100, given as a number or as text.
     *
     * @param mixed $item
     */
    private static function normalizeWeight(string $where, $item): string
    {
        $text = is_int($item) ? (string) $item : (is_string($item) ? trim($item) : '');
        if (preg_match('/^[1-9]00$/', $text) !== 1) {
            throw new \InvalidArgumentException(sprintf('"%s" must be a font weight from 100 to 900 in steps of 100, for example "700" (got %s).', $where, is_scalar($item) ? '"' . $item . '"' : gettype($item)));
        }
        return $text;
    }

    /**
     * One level of the type scale: an object with desktop, tablet and phone sizes (CSS lengths); null removes a device.
     *
     * @param mixed $item
     * @return array<string, string|null>
     */
    private static function normalizeScale(string $level, $item): array
    {
        if (!is_array($item)) {
            throw new \InvalidArgumentException(sprintf('"type_scale.%s" must be an object with the keys: %s, for example {"desktop": "56px", "tablet": "44px", "phone": "34px"}.', $level, implode(', ', self::PADDING_KEYS)));
        }
        $unknown = array_values(array_diff(array_map('strval', array_keys($item)), self::PADDING_KEYS));
        if (count($unknown) > 0) {
            throw new \InvalidArgumentException(sprintf('Unknown key%s in "type_scale.%s": %s. Valid keys: %s.', count($unknown) === 1 ? '' : 's', $level, implode(', ', $unknown), implode(', ', self::PADDING_KEYS)));
        }
        $out = [];
        foreach ($item as $device => $size) {
            $device = (string) $device;
            if ($size === null) {
                $out[$device] = null;
                continue;
            }
            if (!is_string($size) || !self::isLength($size)) {
                throw new \InvalidArgumentException(sprintf('"type_scale.%s.%s" (%s) is not a valid CSS length. Use a number with a unit, for example %s.', $level, $device, is_string($size) ? '"' . $size . '"' : gettype($size), self::LENGTH_EXAMPLE));
            }
            $out[$device] = trim($size);
        }
        return $out;
    }

    /** @param mixed $value */
    private static function normalizeScalar(string $key, $value): string
    {
        if (!is_string($value)) {
            throw new \InvalidArgumentException(sprintf('"%s" must be text.', $key));
        }
        if ($key === 'tone') {
            $clean = self::cleanText($value);
            $length = function_exists('mb_strlen') ? mb_strlen($clean) : strlen($clean);
            if ($length > self::TONE_MAX) {
                throw new \InvalidArgumentException(sprintf('"tone" is too long (%d characters); the maximum is %d.', $length, self::TONE_MAX));
            }
            return $clean;
        }
        $value = trim($value);
        if (!self::isLength($value)) {
            throw new \InvalidArgumentException(sprintf('"%s" ("%s") is not a valid CSS length. Use a number with a unit, for example %s.', $key, $value, self::LENGTH_EXAMPLE));
        }
        return $value;
    }

    /**
     * Applies a normalized partial to a stored system: groups merge key by key,
     * scalars replace, null removes. Empty groups and empty text disappear.
     *
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $update
     * @return array<string, mixed>
     */
    public static function merge(array $stored, array $update): array
    {
        $result = $stored;
        foreach ($update as $key => $value) {
            if ($value === null) {
                unset($result[$key]);
            } elseif (is_array($value)) {
                $current = isset($result[$key]) && is_array($result[$key]) ? $result[$key] : [];
                foreach ($value as $sub => $item) {
                    if ($item === null) {
                        unset($current[$sub]);
                    } elseif ($key === 'type_scale' && is_array($item)) {
                        $level = isset($current[$sub]) && is_array($current[$sub]) ? $current[$sub] : [];
                        foreach ($item as $device => $size) {
                            if ($size === null) {
                                unset($level[$device]);
                            } else {
                                $level[$device] = $size;
                            }
                        }
                        $ordered = [];
                        foreach (self::PADDING_KEYS as $device) {
                            if (isset($level[$device])) {
                                $ordered[$device] = $level[$device];
                            }
                        }
                        if (count($ordered) === 0) {
                            unset($current[$sub]);
                        } else {
                            $current[$sub] = $ordered;
                        }
                    } else {
                        $current[$sub] = $item;
                    }
                }
                if (count($current) === 0) {
                    unset($result[$key]);
                } else {
                    $result[$key] = self::inOrder($key, $current);
                }
            } elseif ($value === '') {
                unset($result[$key]);
            } else {
                $result[$key] = $value;
            }
        }
        return self::inKeyOrder($result);
    }

    /**
     * @param array<string, mixed> $group
     * @return array<string, mixed>
     */
    private static function inOrder(string $key, array $group): array
    {
        $ordered = [];
        foreach (self::GROUPS[$key] as $sub) {
            if (array_key_exists($sub, $group)) {
                $ordered[$sub] = $group[$sub];
            }
        }
        return $ordered;
    }

    /**
     * @param array<string, mixed> $system
     * @return array<string, mixed>
     */
    private static function inKeyOrder(array $system): array
    {
        $ordered = [];
        foreach (self::keys() as $key) {
            if (array_key_exists($key, $system)) {
                $ordered[$key] = $system[$key];
            }
        }
        return $ordered;
    }
}
