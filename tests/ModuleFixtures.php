<?php
namespace Divi5Mcp\Tests;

use Divi5Mcp\Layout\ArrayCatalog;
use Divi5Mcp\Layout\ModuleRelations;

/**
 * Module metadata for the unit tests: tests/fixtures/modules/*.json. Five files are real module definitions
 * exported from Divi 5.18.2 (button, image, heading, blurb, text; the server path inside them was replaced); the
 * others (accordion, icon list, timeline, gallery, before/after image) are synthetic, made in the same shape.
 */
final class ModuleFixtures
{
    const DIR = __DIR__ . '/fixtures/modules';

    /** @return string[] module names that have a fixture */
    public static function names(): array
    {
        $names = [];
        foreach ((array) glob(self::DIR . '/divi_*.json') as $file) {
            $names[] = 'divi/' . substr(basename($file, '.json'), 5);
        }
        sort($names);
        return $names;
    }

    /** @return array{settings: array, attributes: array, default_attrs: array}|null */
    public static function bundle(string $module): ?array
    {
        $file = self::DIR . '/divi_' . substr($module, 5) . '.json';
        if (strpos($module, 'divi/') !== 0 || !is_file($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);
        if (!is_array($data)) {
            return null;
        }
        $settings = isset($data['settings']) && is_array($data['settings']) ? $data['settings'] : [];
        if (isset($settings['truncated_json'])) {
            // The export cut this module's settings at 8000 characters: keep what is known from the top level.
            $settings = ['title' => $data['title'], 'category' => $data['category']];
        }
        return [
            'settings' => $settings,
            'attributes' => isset($data['attributes']) && is_array($data['attributes']) ? $data['attributes'] : [],
            'default_attrs' => isset($data['default_attrs']) && is_array($data['default_attrs']) ? $data['default_attrs'] : [],
        ];
    }

    /** The provider Examples::build takes. */
    public static function provider(): callable
    {
        return static function (string $module): ?array {
            return ModuleFixtures::bundle($module);
        };
    }

    /** A catalog with the structure modules, every fixture module and the container/item pairs learned from them. */
    public static function catalog(): ArrayCatalog
    {
        $modules = [
            'divi/section' => [], 'divi/row' => [], 'divi/column' => [], 'divi/row-inner' => [], 'divi/column-inner' => [],
        ];
        $info = [];
        foreach (self::names() as $name) {
            $bundle = self::bundle($name);
            $modules[$name] = array_keys($bundle['attributes']);
            $info[$name] = [
                'category' => isset($bundle['settings']['category']) ? (string) $bundle['settings']['category'] : '',
                'parent' => !empty($bundle['settings']['parent']),
                'children' => isset($bundle['settings']['childrenName']) && is_array($bundle['settings']['childrenName']) ? $bundle['settings']['childrenName'] : [],
            ];
        }
        $relations = ModuleRelations::compute($info);
        return new ArrayCatalog($modules, [], $relations['items']);
    }
}
