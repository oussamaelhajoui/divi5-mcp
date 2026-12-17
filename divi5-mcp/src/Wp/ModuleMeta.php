<?php
namespace Divi5Mcp\Wp;

/**
 * What Divi reports about one module: its settings (ModuleRegistration::get_module_settings), its registered
 * attributes (the block type) and its default attributes. Every call is guarded: a missing class or a failing
 * Divi call gives null / an empty array, never an exception.
 */
final class ModuleMeta
{
    const MODULE_CLASS = 'ET\\Builder\\Packages\\ModuleLibrary\\ModuleRegistration';

    /**
     * Everything a starter needs, as plain arrays; null when the module is not a registered block type.
     *
     * @return array{settings: array, attributes: array, default_attrs: array}|null
     */
    public static function bundle(string $name): ?array
    {
        $attributes = self::attributes($name);
        if ($attributes === null) {
            return null;
        }
        $settings = self::call('get_module_settings', $name);
        $defaults = self::call('get_default_attrs', $name);
        return [
            'settings' => $settings === null ? [] : $settings,
            'attributes' => $attributes,
            'default_attrs' => $defaults === null ? [] : $defaults,
        ];
    }

    /**
     * The few settings keys the catalog needs, without converting the whole (large) settings tree.
     *
     * @return array{category: string, parent: bool, children: string[]}|null
     */
    public static function relationInfo(string $name): ?array
    {
        try {
            $class = self::MODULE_CLASS;
            if (!class_exists($class)) {
                return null;
            }
            $settings = $class::get_module_settings($name);
            if (is_object($settings)) {
                $settings = get_object_vars($settings);
            }
            if (!is_array($settings)) {
                return null;
            }
            $children = [];
            if (isset($settings['childrenName']) && is_array($settings['childrenName'])) {
                foreach ($settings['childrenName'] as $child) {
                    if (is_string($child) && $child !== '') {
                        $children[] = $child;
                    }
                }
            }
            if (count($children) === 0 && isset($settings['childModuleName']) && is_string($settings['childModuleName']) && $settings['childModuleName'] !== '') {
                $children[] = $settings['childModuleName'];
            }
            return [
                'category' => isset($settings['category']) && is_string($settings['category']) ? $settings['category'] : '',
                'parent' => !empty($settings['parent']),
                'children' => $children,
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** @return array<mixed>|null the registered attributes of the block type, null when it is not registered */
    public static function attributes(string $name): ?array
    {
        try {
            $type = \WP_Block_Type_Registry::get_instance()->get_registered($name);
            if ($type === null) {
                return null;
            }
            return self::plain($type->attributes);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** @return array<mixed>|null */
    private static function call(string $method, string $name): ?array
    {
        try {
            $class = self::MODULE_CLASS;
            if (!class_exists($class)) {
                return null;
            }
            return self::plain($class::$method($name));
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * @param mixed $value
     * @return array<mixed>
     */
    private static function plain($value): array
    {
        $decoded = json_decode((string) json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE), true);
        return is_array($decoded) ? $decoded : [];
    }
}
