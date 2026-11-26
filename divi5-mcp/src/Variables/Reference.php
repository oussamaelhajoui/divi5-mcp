<?php
namespace Divi5Mcp\Variables;

/**
 * The string that links a module attribute to a Divi variable or global colour (findings 01, section 4):
 * $variable({"type": ..., "value": {"name": <id>, "settings": {}}})$. Pure.
 */
final class Reference
{
    /** Variable groups and the token type Divi uses for them. */
    const TOKEN_TYPES = [
        'colors' => 'color',
        'numbers' => 'content',
        'fonts' => 'content',
        'strings' => 'content',
        'links' => 'content',
        'images' => 'image',
    ];

    public static function token(string $type, string $id): string
    {
        return '$variable(' . json_encode(['type' => $type, 'value' => ['name' => $id, 'settings' => new \stdClass()]], JSON_UNESCAPED_SLASHES) . ')$';
    }

    public static function color(string $gcid): string
    {
        return self::token('color', $gcid);
    }

    public static function forGroup(string $group, string $id): string
    {
        if (!isset(self::TOKEN_TYPES[$group])) {
            throw new \InvalidArgumentException(sprintf('Unknown variable group "%s".', $group));
        }
        return self::token(self::TOKEN_TYPES[$group], $id);
    }

    /**
     * Caveats per group, from the findings.
     *
     * @return string[]
     */
    public static function caveats(string $group): array
    {
        $common = 'The token shape is taken from Divi\'s PHP source; no saved page with a variable was seen, so check the first use on a draft page in the Visual Builder.';
        switch ($group) {
            case 'colors':
                return [$common, 'Works in colour attributes (font colour, background colour, border colour). Divi prints it as var(--gcid-...). var(--gcid-...) as a plain string is accepted too, but the builder may not show it as linked.'];
            case 'numbers':
                return [$common, 'Divi prints it as var(--gvid-...). Divi\'s source confirms numbers inside CSS values; that a specific attribute (font size, padding) takes the token was not verified, so check it in the preview. var(--gvid-...) as a plain string also works wherever the value ends up in CSS.'];
            case 'fonts':
                return [$common, 'Use it as the "family" of a font group (Divi\'s source names exactly that case). Divi loads the Google Font itself.'];
            case 'strings':
            case 'links':
                return [$common, 'Strings and links have no CSS custom property: Divi replaces the token with the value when it renders, so only the token form works, in text and URL attributes.'];
            case 'images':
                return [$common, 'Printed as var(--gvid-...) (url(...) added by Divi); meant for background images. Not verified in an image module src.'];
        }
        return [$common];
    }

    /**
     * The gcid- id a colour value points at (a color token, var(--gcid-...) or a bare gcid-...), or null.
     */
    public static function colorId(string $value): ?string
    {
        $value = trim($value);
        if (preg_match('/^var\(\s*--(gcid-[A-Za-z0-9_-]+)\s*(?:,[^)]*)?\)$/', $value, $m) === 1) {
            return $m[1];
        }
        if (preg_match('/^gcid-[A-Za-z0-9_-]+$/', $value) === 1) {
            return $value;
        }
        if (strpos($value, '$variable(') === 0 && substr($value, -2) === ')$') {
            $data = json_decode(substr($value, 10, -2), true);
            if (is_array($data) && ($data['type'] ?? '') === 'color' && isset($data['value']['name']) && is_string($data['value']['name'])
                && strpos($data['value']['name'], 'gcid-') === 0) {
                return $data['value']['name'];
            }
        }
        return null;
    }

    /** True when the value is any variable or colour reference ($variable(...)$ or var(--g?id-...)). */
    public static function isReference(string $value): bool
    {
        return strpos($value, '$variable(') !== false || preg_match('/var\(\s*--g[cv]id-/', $value) === 1;
    }
}
