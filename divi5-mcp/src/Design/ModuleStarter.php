<?php
namespace Divi5Mcp\Design;

use Divi5Mcp\Layout\FieldWalker;
use Divi5Mcp\Layout\ModuleRelations;
use Divi5Mcp\Layout\Validator;
use Divi5Mcp\Layout\Values;

/**
 * A minimal, valid layout-spec node for any registered Divi module, built from the module's own metadata: Divi's
 * default attributes, a marked placeholder ("REPLACE: <field label>") at every text field and, for a module that is
 * a container of item modules (settings.childrenName), the item children. Pure: it takes the metadata as arrays, so it
 * can be tested with the module definitions in tests/fixtures/modules.
 *
 * $meta: {settings: array, attributes: array, default_attrs: array} (any may be empty).
 */
final class ModuleStarter
{
    const MIN_ITEMS = 1;
    const MAX_ITEMS = 12;
    const DEFAULT_ITEMS = 3;
    const PREFIX = 'REPLACE: ';
    const IMAGE_ALT = 'REPLACE: describe what the picture shows';
    const OPTIONAL_MAX = 8;
    /** Containers whose items take their title, text and button styling from the container (seen on a live build). */
    const STYLED_ON_PARENT = [
        'divi/slider' => 'Style the slides\' title, text and button on the divi/slider itself (its title, content and button groups): the slides take that styling from the slider, and font or button settings on a single divi/slide did not take effect in a live build. Leave those groups empty on each slide; put only the slide\'s own texts, image and background on it.',
    ];

    public static function isStructure(string $module): bool
    {
        return ModuleRelations::isStructure($module);
    }

    /**
     * The item module of a container: from settings.childrenName, else (marked as such) from a small fallback map.
     *
     * With several child types the first is used, unless the module's own childModuleName or the caller names
     * another ($preferred); the children in $avoid (kept for stored layouts only) are never chosen while another exists.
     *
     * @param array<string, mixed> $settings
     * @param string[] $avoid
     * @return array{name: ?string, others: string[], fallback: bool}
     */
    public static function childModule(string $module, array $settings, ?string $preferred = null, array $avoid = []): array
    {
        $names = [];
        if (isset($settings['childrenName']) && is_array($settings['childrenName'])) {
            foreach ($settings['childrenName'] as $child) {
                if (is_string($child) && $child !== '' && !ModuleRelations::isStructure($child)) {
                    $names[] = $child;
                }
            }
        }
        if (count($names) === 0 && isset($settings['childModuleName']) && is_string($settings['childModuleName']) && $settings['childModuleName'] !== '' && !ModuleRelations::isStructure($settings['childModuleName'])) {
            $names[] = $settings['childModuleName'];
        }
        if (count($names) > 0) {
            $first = $names[0];
            $own = isset($settings['childModuleName']) && is_string($settings['childModuleName']) ? $settings['childModuleName'] : null;
            $usable = array_values(array_diff($names, $avoid));
            if ($preferred !== null && in_array($preferred, $names, true)) {
                $first = $preferred;
            } elseif ($own !== null && in_array($own, $usable, true)) {
                $first = $own;
            } elseif (count($usable) > 0) {
                $first = $usable[0];
            }
            return ['name' => $first, 'others' => array_values(array_diff($names, [$first])), 'fallback' => false];
        }
        if (isset(ModuleRelations::FALLBACK_CHILDREN[$module]) && !isset($settings['childrenName'])) {
            return ['name' => ModuleRelations::FALLBACK_CHILDREN[$module], 'others' => [], 'fallback' => true];
        }
        return ['name' => null, 'others' => [], 'fallback' => false];
    }

    /**
     * @param array<string, mixed> $meta metadata of $module
     * @param array<string, mixed> $options items (int, containers only), design (stored design system array),
     *        child_meta (metadata of the item module), containers (string[]: where this module must sit when it is an item),
     *        labels (element => word used in the placeholders of that element, for example ["title" => "question"]),
     *        child (the child module to use when the container has several), avoid_children (children not to choose)
     * @return array{module: string, title: string, description: string, node: array, content_fields: array, optional_fields: array, children_module?: string, child_content_fields?: array, notes: string[], warnings: string[]}
     * @throws \InvalidArgumentException for a structure module or a number of items outside 1-12
     */
    public static function build(string $module, array $meta, array $options = []): array
    {
        if (self::isStructure($module)) {
            throw new \InvalidArgumentException(sprintf('"%s" is a structure module (section, row, column or a fullwidth module), not a content module. Call get_design_example (hero, cta_band, feature_grid, ...) for a complete section > row > column snippet, or build the structure from the examples in the guide.', $module));
        }
        $settings = isset($meta['settings']) && is_array($meta['settings']) ? $meta['settings'] : [];
        $attributes = isset($meta['attributes']) && is_array($meta['attributes']) ? $meta['attributes'] : [];
        $design = isset($options['design']) && is_array($options['design']) ? $options['design'] : [];
        $labels = isset($options['labels']) && is_array($options['labels']) ? $options['labels'] : [];

        $notes = [];
        $warnings = [];
        if (count($attributes) === 0) {
            $warnings[] = 'The metadata of ' . $module . ' lists no registered attributes (the module was only seen in existing pages), so no field could be filled. Model the attributes on site_examples or on get_module_schema.';
        }

        $avoid = isset($options['avoid_children']) && is_array($options['avoid_children']) ? array_values(array_map('strval', $options['avoid_children'])) : [];
        $child = self::childModule($module, $settings, isset($options['child']) && is_string($options['child']) ? $options['child'] : null, $avoid);
        $items = null;
        if (array_key_exists('items', $options) && $options['items'] !== null) {
            $items = $options['items'];
            if (!is_int($items) || $items < self::MIN_ITEMS || $items > self::MAX_ITEMS) {
                throw new \InvalidArgumentException(sprintf('"items" must be a whole number from %d to %d.', self::MIN_ITEMS, self::MAX_ITEMS));
            }
            if ($child['name'] === null) {
                $warnings[] = '"items" was ignored: ' . $module . ' is not a container of item modules.';
                $items = null;
            }
        }

        $own = self::leaf($module, $meta, $design, $labels, null);
        $node = ['module' => $module, 'attrs' => Values::toObject($own['attrs'])];
        $result = [
            'module' => $module,
            'title' => isset($settings['title']) && is_string($settings['title']) ? $settings['title'] : '',
            'description' => isset($settings['description']) && is_string($settings['description']) ? $settings['description'] : '',
        ];

        $containers = isset($options['containers']) && is_array($options['containers']) ? array_values(array_map('strval', $options['containers'])) : [];
        if (count($containers) > 0) {
            $notes[] = $module . ' is an item module: it only works directly inside ' . implode(' or ', $containers) . '. Start from get_module_starter ' . $containers[0] . ' instead, which includes its items.';
        }

        $childFields = [];
        if ($child['name'] !== null) {
            $count = $items === null ? self::DEFAULT_ITEMS : $items;
            $childMeta = isset($options['child_meta']) && is_array($options['child_meta']) ? $options['child_meta'] : null;
            if ($childMeta === null) {
                $warnings[] = 'The metadata of the item module ' . $child['name'] . ' is not available on this site, so its items have no attributes. Check get_module_schema for ' . $child['name'] . '.';
                $childMeta = [];
            }
            $node['children'] = [];
            $styleItems = !isset(self::STYLED_ON_PARENT[$module]);
            if (!$styleItems) {
                $notes[] = self::STYLED_ON_PARENT[$module];
            }
            for ($i = 1; $i <= $count; $i++) {
                $item = self::leaf($child['name'], $childMeta, $design, $labels, $i, $styleItems);
                $node['children'][] = ['module' => $child['name'], 'attrs' => Values::toObject($item['attrs'])];
                if ($i === 1) {
                    $childFields = $item;
                }
            }
            $result['children_module'] = $child['name'];
            $notes[] = $module . ' holds ' . $count . ' ' . $child['name'] . ' item' . ($count === 1 ? '' : 's') . ' directly as its children (never other modules, and the items never stand outside it). Add or remove items by copying or deleting one child; pass items to this tool for another number (1-' . self::MAX_ITEMS . ').';
            if ($child['fallback']) {
                $warnings[] = 'The metadata of ' . $module . ' has no childrenName, so the item module ' . $child['name'] . ' comes from a built-in fallback list. Check it with get_module_schema before relying on it.';
            }
            if (count($child['others']) > 0) {
                $notes[] = 'Its metadata also names ' . implode(', ', $child['others']) . ' as children.'
                    . (count(array_intersect($child['others'], $avoid)) > 0 ? ' Not for new content: ' . implode(', ', array_intersect($child['others'], $avoid)) . '.' : '');
            }
        }

        $result['node'] = $node;
        $result['content_fields'] = $own['fields'];
        $result['optional_fields'] = $own['optional'];
        if ($child['name'] !== null) {
            $result['child_content_fields'] = $childFields['fields'];
            if (count($childFields['optional']) > 0) {
                $result['child_optional_fields'] = $childFields['optional'];
            }
        }

        $allFields = array_merge($own['fields'], isset($result['child_content_fields']) ? $result['child_content_fields'] : []);
        if (count($allFields) === 0 && count($attributes) > 0) {
            $warnings[] = 'No content field could be derived from the registered metadata of ' . $module . ', so the starter carries only Divi\'s default attributes. Model the content on site_examples, or read get_module_schema and build one in a draft first.';
        }
        foreach ($allFields as $field) {
            if (!empty($field['inferred'])) {
                $notes[] = 'Some text fields (marked inferred) are not listed by the metadata of this module; their path follows the convention element.innerContent.desktop.value. Check the result in the preview.';
                break;
            }
        }
        foreach (array_merge($own['notes'], isset($childFields['notes']) ? $childFields['notes'] : []) as $note) {
            if (!in_array($note, $notes, true)) {
                $notes[] = $note;
            }
        }
        $notes[] = 'Replace every "REPLACE:" text and every REPLACE_WITH_IMPORTED_MEDIA_URL with real content (the server refuses a layout that still contains them), put the node in a column (section > row > column), and look at the result with get_preview_link.';

        $result['notes'] = $notes;
        $result['warnings'] = $warnings;
        return $result;
    }

    /**
     * One module's attributes: defaults plus placeholders (plus fonts when a design system is given).
     *
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $design
     * @param array<string, string> $labels
     * @return array{attrs: array, fields: array, optional: array, notes: string[]}
     */
    private static function leaf(string $module, array $meta, array $design, array $labels, ?int $number, bool $style = true): array
    {
        $attributes = isset($meta['attributes']) && is_array($meta['attributes']) ? $meta['attributes'] : [];
        $attrs = isset($meta['default_attrs']) && is_array($meta['default_attrs']) ? $meta['default_attrs'] : [];
        $found = FieldWalker::contentFields($attributes);

        $hasText = false;
        foreach ($found as $field) {
            if ($field['kind'] === 'text') {
                $hasText = true;
                break;
            }
        }

        $fields = [];
        $optional = [];
        foreach ($found as $field) {
            $element = (string) strtok($field['path'], '.');
            if ($field['kind'] === 'text') {
                $word = isset($labels[$element]) && is_string($labels[$element]) && $labels[$element] !== '' ? $labels[$element] : $field['label'];
                $value = self::PREFIX . $word . ($number !== null ? ' ' . $number : '');
                self::setPath($attrs, $field['path'], $value);
                $fields[] = self::fieldEntry($field, $value);
            } elseif ($field['kind'] === 'image' && !$hasText && substr($field['path'], -4) === '.src') {
                self::setPath($attrs, $field['path'], Validator::PLACEHOLDER_URL);
                self::setPath($attrs, substr($field['path'], 0, -4) . '.alt', self::IMAGE_ALT);
                $fields[] = self::fieldEntry($field, Validator::PLACEHOLDER_URL);
            } elseif (count($optional) < self::OPTIONAL_MAX) {
                $optional[] = ['path' => $field['path'], 'label' => $field['label']];
            }
        }

        $notes = $style ? self::typography($attrs, $attributes, $design, $hasText) : [];
        if (VariableRefs::enabled($design)) {
            $refs = VariableRefs::apply($attrs, $design);
            $attrs = $refs['tree'];
            if ($refs['replaced'] > 0) {
                $notes[] = 'Font families point at the Divi font variables of the design system (apply_design_system_to_divi); sizes stay literal values.';
            }
        }
        return ['attrs' => $attrs, 'fields' => $fields, 'optional' => $optional, 'notes' => $notes];
    }

    /**
     * @param array<string, mixed> $field
     * @return array<string, mixed>
     */
    private static function fieldEntry(array $field, string $value): array
    {
        $entry = ['path' => $field['path'], 'label' => $field['label'], 'kind' => $field['kind'], 'placeholder' => $value];
        if (!empty($field['inferred'])) {
            $entry['inferred'] = true;
        }
        return $entry;
    }

    /**
     * Fonts and sizes of the stored design system, only at paths that are verified: the title element of a heading
     * (title.decoration.font.font, as the heading module and the button write fonts) and the body of a content element
     * (content.decoration.bodyFont.body.font, the shape of the text module), and only when the registered attribute
     * tree has that group. Colours are not written: they depend on the band behind the module.
     *
     * @param array<string, mixed> $attrs
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $design
     * @return string[] notes
     */
    private static function typography(array &$attrs, array $attributes, array $design, bool $hasText): array
    {
        $notes = [];
        $groups = [];
        foreach (['title' => 'font', 'content' => 'bodyFont'] as $element => $group) {
            if (isset($attributes[$element]['settings']['decoration'][$group]) && is_array($attributes[$element]['settings']['decoration'])) {
                $groups[$element] = $group;
            }
        }
        if (count($design) === 0) {
            if (count($groups) > 0) {
                $notes[] = 'No design system is stored, so no fonts or sizes were written. Store one with set_design_system, then call this tool again, or style the module with get_attribute_reference.';
            }
            return $notes;
        }

        $written = [];
        if (isset($groups['title'])) {
            $family = self::ds($design, 'fonts.heading');
            $weight = self::ds($design, 'fonts.heading_weight');
            $value = [];
            if ($family !== null) {
                $value['family'] = $family;
            }
            if ($weight !== null) {
                $value['weight'] = $weight;
            }
            if (count($value) > 0) {
                self::mergePath($attrs, 'title.decoration.font.font.desktop.value', $value);
                $written[] = 'title.decoration.font.font';
            }
            $level = self::dig($attrs, ['title', 'decoration', 'font', 'font', 'desktop', 'value', 'headingLevel']);
            if (is_string($level) && in_array($level, ['h1', 'h2', 'h3'], true)) {
                foreach (['desktop', 'tablet', 'phone'] as $device) {
                    $size = self::ds($design, 'type_scale.' . $level . '.' . $device);
                    if ($size !== null) {
                        self::mergePath($attrs, 'title.decoration.font.font.' . $device . '.value', ['size' => $size]);
                    }
                }
            } elseif (count($value) > 0) {
                $notes[] = 'The title keeps Divi\'s own size (its heading level is not h1-h3, which the design system type scale covers).';
            }
        }
        if (isset($groups['content'])) {
            $family = self::ds($design, 'fonts.body');
            $weight = self::ds($design, 'fonts.body_weight');
            $value = [];
            if ($family !== null) {
                $value['family'] = $family;
            }
            if ($weight !== null) {
                $value['weight'] = $weight;
            }
            $desktop = self::ds($design, 'type_scale.body.desktop');
            if ($desktop !== null) {
                $value['size'] = $desktop;
            }
            if (count($value) > 0) {
                $value['lineHeight'] = '1.7em';
                self::mergePath($attrs, 'content.decoration.bodyFont.body.font.desktop.value', $value);
                $written[] = 'content.decoration.bodyFont.body.font';
                foreach (['tablet', 'phone'] as $device) {
                    $size = self::ds($design, 'type_scale.body.' . $device);
                    if ($size !== null) {
                        self::mergePath($attrs, 'content.decoration.bodyFont.body.font.' . $device . '.value', ['size' => $size]);
                    }
                }
            }
        }
        if (count($written) > 0) {
            $notes[] = 'Fonts (and sizes) of the design system were written at ' . implode(' and ', $written) . ' (the shape of the text module). Text colours are not set because they depend on the band behind the module: where the module has module.advanced.text.text, use "dark" (light text) on a dark band and "light" (dark text) on a light band.';
        } elseif ($hasText) {
            $notes[] = 'No typography was written: this module has no title font or body font group of the text-module shape in its registered attributes. Style it with get_attribute_reference.';
        }
        return $notes;
    }

    /** @param array<string, mixed> $design */
    private static function ds(array $design, string $path): ?string
    {
        $cur = $design;
        foreach (explode('.', $path) as $key) {
            if (!is_array($cur) || !isset($cur[$key])) {
                return null;
            }
            $cur = $cur[$key];
        }
        if (is_array($cur) || $cur === '' || $cur === null || is_bool($cur)) {
            return null;
        }
        return (string) $cur;
    }

    /**
     * @param array<string, mixed> $tree
     * @param mixed $value
     */
    private static function setPath(array &$tree, string $path, $value): void
    {
        $cur = &$tree;
        foreach (explode('.', $path) as $key) {
            if (!isset($cur[$key]) || !is_array($cur[$key])) {
                $cur[$key] = [];
            }
            $cur = &$cur[$key];
        }
        $cur = $value;
    }

    /**
     * Sets the keys of $values below $path, keeping what else is there.
     *
     * @param array<string, mixed> $tree
     * @param array<string, mixed> $values
     */
    private static function mergePath(array &$tree, string $path, array $values): void
    {
        foreach ($values as $key => $value) {
            self::setPath($tree, $path . '.' . $key, $value);
        }
    }

    /**
     * @param mixed $value
     * @param string[] $keys
     * @return mixed
     */
    private static function dig($value, array $keys)
    {
        foreach ($keys as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return null;
            }
            $value = $value[$key];
        }
        return $value;
    }
}
