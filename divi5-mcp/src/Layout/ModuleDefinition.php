<?php
namespace Divi5Mcp\Layout;

/**
 * What a module's own definition says: the properties Divi copies from its module.json onto the registered block
 * type (ModuleRegistration::register_module merges the whole metadata into the block settings). Pure.
 */
final class ModuleDefinition
{
    const CSS_FIELDS_MAX = 40;

    /**
     * Whether a registered block is a module of Divi's module library and not an ordinary block of another plugin.
     * Divi keeps the metadata folder of every module that did not come from Divi itself
     * (ModuleRegistration::get_custom_metadata_folder); that is the mark. Fallback, for a Divi that does not expose
     * it: register_module gives every module a "moduleIcon" and "titles" property, and module definitions carry
     * "moduleClassName" / "d4Shortcode", none of which an ordinary block has.
     *
     * @param array<string, mixed> $props public properties of the registered block type
     * @param string|null $customFolder what Divi's registry answered; null = not asked or not known there
     */
    public static function isDiviModule(string $name, array $props, ?string $customFolder = null): bool
    {
        if (strpos($name, ModuleNames::CORE) === 0) {
            return true;
        }
        if (is_string($customFolder) && $customFolder !== '') {
            return true;
        }
        $has = static function (string $key) use ($props): bool {
            return isset($props[$key]) && is_string($props[$key]) && $props[$key] !== '';
        };
        if ($has('moduleIcon') && $has('titles')) {
            return true;
        }
        return $has('moduleClassName') && (array_key_exists('d4Shortcode', $props) || $has('titles'));
    }

    /**
     * The facts an assistant needs, read from the definition alone.
     *
     * @param array<string, mixed> $props
     * @return array{title: string, category: string, is_child: bool, children: string[], preferred_child: ?string, parents: string[], attribute_keys: string[], custom_css_fields: array<int, array{field: string, label: string}>}
     */
    public static function facts(array $props): array
    {
        $children = self::names($props['childrenName'] ?? null);
        $preferred = isset($props['childModuleName']) && is_string($props['childModuleName']) && $props['childModuleName'] !== '' ? $props['childModuleName'] : null;
        if ($preferred !== null && !in_array($preferred, $children, true)) {
            array_unshift($children, $preferred);
        }
        $category = isset($props['category']) && is_string($props['category']) ? $props['category'] : '';
        $css = [];
        $fields = $props['customCssFields'] ?? null;
        if (is_object($fields)) {
            $fields = get_object_vars($fields);
        }
        if (is_array($fields)) {
            foreach ($fields as $key => $field) {
                if (count($css) >= self::CSS_FIELDS_MAX) {
                    break;
                }
                if (is_object($field)) {
                    $field = get_object_vars($field);
                }
                $label = is_array($field) && isset($field['label']) && is_string($field['label']) ? $field['label'] : '';
                $css[] = ['field' => (string) $key, 'label' => $label];
            }
        }
        $attributes = $props['attributes'] ?? null;
        if (is_object($attributes)) {
            $attributes = get_object_vars($attributes);
        }
        return [
            'title' => isset($props['title']) && is_string($props['title']) ? $props['title'] : '',
            'category' => $category,
            'is_child' => stripos($category, 'child') !== false,
            'children' => $children,
            'preferred_child' => $preferred !== null ? $preferred : (count($children) > 0 ? $children[0] : null),
            'parents' => self::names($props['parentsName'] ?? null),
            'attribute_keys' => is_array($attributes) ? array_values(array_map('strval', array_keys($attributes))) : [],
            'custom_css_fields' => $css,
        ];
    }

    /**
     * @param mixed $value
     * @return string[]
     */
    private static function names($value): array
    {
        if (is_string($value) && $value !== '') {
            return [$value];
        }
        $out = [];
        if (is_array($value)) {
            foreach ($value as $name) {
                if (is_string($name) && $name !== '' && !in_array($name, $out, true)) {
                    $out[] = $name;
                }
            }
        }
        return $out;
    }
}
