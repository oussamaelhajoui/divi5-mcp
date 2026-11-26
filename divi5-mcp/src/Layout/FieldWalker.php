<?php
namespace Divi5Mcp\Layout;

/**
 * Derives, from the registered block attributes of a Divi 5 module, which
 * content fields it has and under which attribute path each one is stored.
 *
 * Every top-level attribute that has "settings" is an element (module, button,
 * image, title, content, ...). Inside settings.innerContent every item with a
 * label and a subName or attrName is a content field; settings.advanced and
 * settings.decoration only contribute the names of their groups.
 */
final class FieldWalker
{
    const MAX_ENTRIES = 120;
    const DESCRIPTION_MAX = 160;

    /**
     * @param mixed $attributes registered attributes (arrays or objects)
     * @return array<int, array<string, string>> entries {path,label,description} and {group,label}
     */
    public static function fields($attributes): array
    {
        $attributes = self::plain($attributes);
        $paths = [];
        $groups = [];
        $seenPath = [];
        $seenGroup = [];

        foreach ($attributes as $element => $definition) {
            if (!is_array($definition) || !isset($definition['settings']) || !is_array($definition['settings'])) {
                continue;
            }
            $element = (string) $element;
            $settings = $definition['settings'];

            if (isset($settings['innerContent']) && is_array($settings['innerContent'])) {
                foreach (self::items($settings['innerContent']) as $item) {
                    $path = $element . '.innerContent.desktop.value';
                    if (isset($item['subName']) && is_string($item['subName']) && $item['subName'] !== '') {
                        $path .= '.' . $item['subName'];
                    }
                    if (isset($seenPath[$path])) {
                        continue;
                    }
                    $seenPath[$path] = true;
                    $entry = ['path' => $path, 'label' => (string) $item['label']];
                    $description = self::clean(isset($item['description']) ? $item['description'] : '');
                    if ($description !== '') {
                        $entry['description'] = $description;
                    }
                    $paths[] = $entry;
                }
            }

            foreach (['advanced', 'decoration'] as $section) {
                if (!isset($settings[$section]) || !is_array($settings[$section])) {
                    continue;
                }
                foreach ($settings[$section] as $key => $value) {
                    $group = $element . '.' . $section . '.' . $key;
                    if (isset($seenGroup[$group])) {
                        continue;
                    }
                    $seenGroup[$group] = true;
                    $label = null;
                    foreach (self::labelled($value) as $item) {
                        $label = (string) $item['label'];
                        break;
                    }
                    $groups[] = ['group' => $group, 'label' => $label !== null ? $label : (string) $key];
                }
            }
        }

        return array_slice(array_merge($paths, $groups), 0, self::MAX_ENTRIES);
    }

    /**
     * The content fields of a module with what a starter needs to fill them: the same items as fields() (same paths),
     * each with a kind, plus the text elements the metadata registers without any labelled item (Divi 5 does this for
     * "title" and "content" of the blurb, for example: innerContent is empty or holds an item without label and name).
     * Those are inferred from the element type and marked "inferred": the path is the Divi 5 convention
     * element.innerContent.desktop.value, as the title and content of every text module are stored.
     *
     * kind: "text" (a text or rich text field), "image" (an upload field) or "other" (links, toggles, selects, icons...).
     *
     * @param mixed $attributes registered attributes (arrays or objects)
     * @return array<int, array{path: string, label: string, kind: string, rich: bool, inferred: bool}>
     */
    public static function contentFields($attributes): array
    {
        $out = [];
        $seen = [];
        foreach (self::plain($attributes) as $element => $definition) {
            if (!is_array($definition) || !isset($definition['settings']) || !is_array($definition['settings'])
                || !isset($definition['settings']['innerContent']) || !is_array($definition['settings']['innerContent'])) {
                continue;
            }
            $element = (string) $element;
            $found = false;
            foreach (self::items($definition['settings']['innerContent']) as $item) {
                $path = $element . '.innerContent.desktop.value';
                if (isset($item['subName']) && is_string($item['subName']) && $item['subName'] !== '') {
                    $path .= '.' . $item['subName'];
                }
                $found = true;
                if (isset($seen[$path])) {
                    continue;
                }
                $seen[$path] = true;
                $component = isset($item['component']['name']) && is_string($item['component']['name']) ? $item['component']['name'] : '';
                $dynamic = isset($item['features']['dynamicContent']['type']) && is_string($item['features']['dynamicContent']['type']) ? $item['features']['dynamicContent']['type'] : '';
                $out[] = [
                    'path' => $path,
                    'label' => (string) $item['label'],
                    'kind' => self::kind($component, $dynamic),
                    'rich' => $component === 'divi/richtext',
                    'inferred' => false,
                ];
            }
            if (!$found && self::looksLikeText($definition)) {
                $path = $element . '.innerContent.desktop.value';
                if (!isset($seen[$path])) {
                    $seen[$path] = true;
                    $out[] = [
                        'path' => $path,
                        'label' => self::elementLabel($element),
                        'kind' => 'text',
                        'rich' => isset($definition['elementType']) && $definition['elementType'] === 'content',
                        'inferred' => true,
                    ];
                }
            }
        }
        return $out;
    }

    private static function kind(string $component, string $dynamic): string
    {
        if ($dynamic === 'image' || $component === 'divi/upload') {
            return 'image';
        }
        if (in_array($component, ['divi/text', 'divi/richtext', 'divi/textarea'], true) && ($dynamic === '' || $dynamic === 'text')) {
            return 'text';
        }
        return 'other';
    }

    /** @param array<string, mixed> $definition one registered element */
    private static function looksLikeText(array $definition): bool
    {
        if (isset($definition['elementType']) && in_array($definition['elementType'], ['heading', 'headingLink', 'content', 'text'], true)) {
            return true;
        }
        return isset($definition['inlineEditor']) && is_string($definition['inlineEditor']) && $definition['inlineEditor'] !== '';
    }

    /** "jobTitle" => "Job title". */
    private static function elementLabel(string $element): string
    {
        $words = strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', ' ', $element));
        return ucfirst(trim($words) === '' ? $element : $words);
    }

    /**
     * @param mixed $attributes
     * @return array<string, array<string, string>> element => {elementType?, tagName?}
     */
    public static function elementTypes($attributes): array
    {
        $out = [];
        foreach (self::plain($attributes) as $element => $definition) {
            if (!is_array($definition)) {
                continue;
            }
            $types = [];
            foreach (['elementType', 'tagName'] as $key) {
                if (isset($definition[$key]) && is_string($definition[$key]) && $definition[$key] !== '') {
                    $types[$key] = $definition[$key];
                }
            }
            if (count($types) > 0) {
                $out[(string) $element] = $types;
            }
        }
        return $out;
    }

    /** Items of an innerContent tree, in document order. */
    private static function items(array $tree): array
    {
        return self::labelled($tree);
    }

    /**
     * Every node below (and including) $node that has a string label and a subName or attrName.
     * The "component" subtree (widget options) is not searched.
     *
     * @param mixed $node
     * @return array<int, array<string, mixed>>
     */
    private static function labelled($node): array
    {
        if (!is_array($node)) {
            return [];
        }
        $found = [];
        if (isset($node['label']) && is_string($node['label']) && $node['label'] !== ''
            && ((isset($node['subName']) && is_string($node['subName'])) || (isset($node['attrName']) && is_string($node['attrName'])))) {
            $found[] = $node;
        }
        foreach ($node as $key => $child) {
            if ($key === 'component' || !is_array($child)) {
                continue;
            }
            foreach (self::labelled($child) as $item) {
                $found[] = $item;
            }
        }
        return $found;
    }

    /** @param mixed $value */
    private static function clean($value): string
    {
        if (!is_string($value)) {
            return '';
        }
        $text = trim(preg_replace('/\s+/', ' ', strip_tags($value)));
        if (preg_match('/^.{1,' . self::DESCRIPTION_MAX . '}/su', $text, $m) === 1 && $m[0] !== $text) {
            return rtrim($m[0]) . '...';
        }
        return $text;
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
