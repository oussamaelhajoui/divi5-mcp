<?php
namespace Divi5Mcp\Layout;

/**
 * Reads the registered attributes of a Divi 5 module for get_attribute_reference: which decoration and advanced
 * groups each element has, the settings of one group, and real values of a group found in stored content.
 * Pure (no WordPress calls).
 */
final class AttributeReference
{
    const SECTIONS = ['advanced', 'decoration'];
    const MAX_JSON = 12000;
    const EXAMPLE_MAX_JSON = 3000;

    /**
     * Shapes that are easy to get wrong and often absent from a site's own content, as Divi stores them (the value at
     * the group path). The radius shape is the one Divi writes for borders; the box shadow shape is from the module
     * metadata (style preset, position, offsets, blur, spread, colour).
     */
    const BUILT_IN = [
        'image.decoration.boxShadow' => [
            'value' => ['desktop' => ['value' => ['style' => 'preset1', 'position' => 'outer', 'horizontal' => '0px', 'vertical' => '12px', 'blur' => '32px', 'spread' => '0px', 'color' => 'rgba(0,0,0,0.15)']]],
            'note' => 'A soft drop shadow on the picture itself (the image element, not module). style is Divi\'s preset name (preset1 ...), position "outer" or "inner", lengths with units, color any CSS colour or a $variable(...)$ reference. Check it in the preview.',
        ],
        'image.decoration.border' => [
            'value' => ['desktop' => ['value' => ['radius' => ['sync' => 'on', 'topLeft' => '16px', 'topRight' => '16px', 'bottomRight' => '16px', 'bottomLeft' => '16px']]]],
            'note' => 'Rounded corners on the picture itself (the image element, not module). Use the radius of the design system; sync "on" keeps the four corners equal, "off" allows one large corner as a signature shape.',
        ],
        'module.decoration.layout' => [
            'value' => ['desktop' => ['value' => ['display' => 'flex', 'flexDirection' => 'column', 'rowGap' => '24px']]],
            'note' => 'On a section: the rows stack with this gap. Without an explicit rowGap Divi puts 40px between the rows of a section. On a row the same group holds columnGap and flexWrap.',
        ],
    ];

    /**
     * Built-in examples of a group (empty when there is none).
     *
     * @return array<int, array{source: string, value: array, note: string}>
     */
    public static function builtInExamples(string $group): array
    {
        if (!isset(self::BUILT_IN[$group])) {
            return [];
        }
        return [['source' => 'built-in', 'value' => self::BUILT_IN[$group]['value'], 'note' => self::BUILT_IN[$group]['note']]];
    }

    /**
     * @param mixed $attributes registered attributes (arrays or objects)
     * @return array<int, array{group: string, label?: string}> "element.section.key" for every decoration and advanced group
     */
    public static function groups($attributes): array
    {
        $out = [];
        foreach (self::plain($attributes) as $element => $definition) {
            if (!is_array($definition) || !isset($definition['settings']) || !is_array($definition['settings'])) {
                continue;
            }
            // Every section of the settings, not only the design ones: content-side settings (innerContent of an
            // element, module.advanced.* switches and texts, meta, and sections a module adds itself) are settable too.
            $sections = array_keys($definition['settings']);
            usort($sections, static function ($a, $b): int {
                $rank = static function ($s): int {
                    $i = array_search((string) $s, self::SECTIONS, true);
                    return $i === false ? 9 : (int) $i;
                };
                return $rank($a) <=> $rank($b);
            });
            foreach ($sections as $section) {
                $section = (string) $section;
                $value = $definition['settings'][$section];
                if (!is_array($value)) {
                    continue;
                }
                $kind = $section === 'decoration' ? 'design' : ($section === 'innerContent' ? 'content' : 'settings');
                if ($section === 'innerContent' || self::isGroupNode($value)) {
                    $out[] = self::entry((string) $element . '.' . $section, $value, (string) $element, $section, '', $kind);
                    continue;
                }
                foreach ($value as $key => $child) {
                    $out[] = self::entry($element . '.' . $section . '.' . $key, $child, (string) $element, $section, (string) $key, $kind);
                }
            }
        }
        return $out;
    }

    /** @param mixed $value */
    private static function entry(string $group, $value, string $element, string $section, string $key, string $kind): array
    {
        $entry = ['group' => $group];
        foreach (self::items($value, $element, $section, $key) as $item) {
            if (isset($item['label'])) {
                $entry['label'] = $item['label'];
                break;
            }
        }
        if ($kind !== 'design') {
            $entry['kind'] = $kind;
        }
        return $entry;
    }

    /** A settings node that is one group itself (not a map of groups). */
    private static function isGroupNode(array $value): bool
    {
        foreach (['groupType', 'item', 'items', 'groups', 'attrName', 'label', 'component'] as $k) {
            if (array_key_exists($k, $value)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Splits "module.decoration.animation" into [element, section, key] and "title.innerContent" into
     * [element, section, '']; null when it is not shaped like that. Whether the group exists is checked against groups().
     *
     * @return array{0: string, 1: string, 2: string}|null
     */
    public static function parseGroup(string $group): ?array
    {
        $parts = explode('.', trim($group), 3);
        foreach ($parts as $p) {
            if (preg_match('/^[A-Za-z0-9_-]+$/', $p) !== 1) {
                return null;
            }
        }
        if (count($parts) === 3) {
            return [$parts[0], $parts[1], $parts[2]];
        }
        if (count($parts) === 2 && !in_array($parts[1], self::SECTIONS, true)) {
            return [$parts[0], $parts[1], ''];
        }
        return null;
    }

    /**
     * Every settable value path outside the design groups (content, switches, texts, field settings), flat.
     *
     * @param mixed $attributes
     * @return array<int, array{path: string, label: string, group: string}>
     */
    public static function settablePaths($attributes): array
    {
        $out = [];
        $seen = [];
        foreach (self::groups($attributes) as $g) {
            if (!isset($g['kind'])) {
                continue; // design group: listed as a group, looked up with group
            }
            $parsed = self::parseGroup($g['group']);
            if ($parsed === null) {
                continue;
            }
            $tree = self::subtree($attributes, $parsed[0], $parsed[1], $parsed[2]);
            $items = self::items($tree, $parsed[0], $parsed[1], $parsed[2]);
            if (count($items) === 0 && $parsed[1] === 'innerContent') {
                $items = [['value_path' => $g['group'] . '.desktop.value', 'label' => $parsed[0]]];
            }
            foreach ($items as $item) {
                if (isset($seen[$item['value_path']])) {
                    continue;
                }
                $seen[$item['value_path']] = true;
                $out[] = ['path' => (string) $item['value_path'], 'label' => (string) $item['label'], 'group' => $g['group']];
            }
        }
        return $out;
    }

    /**
     * A group named by its last part only ("email" for module.advanced.email) when exactly one group ends like that.
     *
     * @param array<int, array{group: string}> $groups
     */
    public static function resolveGroup(string $wanted, array $groups): ?string
    {
        $wanted = trim($wanted);
        $hits = [];
        foreach ($groups as $g) {
            if ($g['group'] === $wanted) {
                return $wanted;
            }
            $parts = explode('.', $g['group']);
            if (strcasecmp((string) end($parts), $wanted) === 0) {
                $hits[] = $g['group'];
            }
        }
        return count($hits) === 1 ? $hits[0] : null;
    }

    /**
     * The groups and settable paths closest to a wrong group name: same last part, containing the word (also in the
     * label), then the smallest edit distance.
     *
     * @param array<int, array{group: string, label?: string}> $groups
     * @param array<int, array{path: string, label: string, group: string}> $paths
     * @return string[]
     */
    public static function suggest(string $wanted, array $groups, array $paths, int $max = 5): array
    {
        $w = strtolower(trim($wanted));
        $parts = explode('.', $w);
        $last = (string) end($parts);
        $scored = [];
        $consider = static function (string $name, string $label) use ($w, $last, &$scored): void {
            $n = strtolower($name);
            $segments = explode('.', $n);
            $tail = (string) end($segments);
            $score = 1000;
            if ($tail === $last) {
                $score = 0;
            } elseif ($last !== '' && (strpos($n, $last) !== false || strpos(strtolower($label), $last) !== false)) {
                $score = 10;
            } else {
                $score = 20 + levenshtein(substr($w, 0, 200), substr($n, 0, 200));
            }
            if (!isset($scored[$name]) || $scored[$name] > $score) {
                $scored[$name] = $score;
            }
        };
        foreach ($groups as $g) {
            $consider($g['group'], isset($g['label']) ? (string) $g['label'] : '');
        }
        foreach ($paths as $p) {
            $consider($p['path'], $p['label']);
        }
        asort($scored);
        return array_slice(array_keys($scored), 0, $max);
    }

    /**
     * The registered settings subtree of one group, or null when the module has no such group.
     *
     * @param mixed $attributes
     * @return mixed
     */
    public static function subtree($attributes, string $element, string $section, string $key)
    {
        $plain = self::plain($attributes);
        if ($key === '' && isset($plain[$element]['settings']) && is_array($plain[$element]['settings']) && array_key_exists($section, $plain[$element]['settings'])) {
            return $plain[$element]['settings'][$section];
        }
        if (isset($plain[$element]['settings'][$section]) && is_array($plain[$element]['settings'][$section]) && array_key_exists($key, $plain[$element]['settings'][$section])) {
            return $plain[$element]['settings'][$section][$key];
        }
        return null;
    }

    /**
     * Every item of a group subtree: label, description, attrName/subName, the path of its value, the component and,
     * when the metadata has them, the allowed options and the default.
     *
     * @param mixed $tree
     * @return array<int, array<string, mixed>>
     */
    public static function items($tree, string $element, string $section, string $key): array
    {
        $out = [];
        self::collect($tree, $element . '.' . $section . ($key === '' ? '' : '.' . $key), $out);
        return $out;
    }

    /** @param mixed $node */
    private static function collect($node, string $fallbackName, array &$out): void
    {
        if (!is_array($node)) {
            return;
        }
        $isItem = isset($node['label']) && is_string($node['label']) && $node['label'] !== ''
            && (isset($node['attrName']) || isset($node['subName']) || isset($node['component']));
        if ($isItem) {
            $out[] = self::describeItem($node, $fallbackName);
        }
        foreach ($node as $key => $child) {
            if ($key === 'component' || !is_array($child)) {
                continue;
            }
            self::collect($child, $fallbackName, $out);
        }
    }

    /** @param array<string, mixed> $node */
    private static function describeItem(array $node, string $fallbackName): array
    {
        $item = ['label' => (string) $node['label']];
        if (isset($node['description']) && is_string($node['description'])) {
            $text = trim((string) preg_replace('/\s+/', ' ', strip_tags($node['description'])));
            if ($text !== '') {
                $item['description'] = $text;
            }
        }
        $attrName = isset($node['attrName']) && is_string($node['attrName']) ? $node['attrName'] : $fallbackName;
        $item['attrName'] = $attrName;
        $path = $attrName . '.desktop.value';
        if (isset($node['subName']) && is_string($node['subName']) && $node['subName'] !== '') {
            $item['subName'] = $node['subName'];
            $path .= '.' . $node['subName'];
        }
        $item['value_path'] = $path;

        $component = isset($node['component']) && is_array($node['component']) ? $node['component'] : [];
        if (isset($component['name']) && is_string($component['name'])) {
            $item['component'] = $component['name'];
        } elseif (isset($component['type']) && is_string($component['type'])) {
            $item['component'] = $component['type'];
        }
        $props = isset($component['props']) && is_array($component['props']) ? $component['props'] : [];
        if (isset($props['options']) && is_array($props['options'])) {
            $options = [];
            foreach ($props['options'] as $value => $option) {
                $entry = ['value' => is_int($value) && is_scalar($option) ? $option : (string) $value];
                if (is_array($option) && isset($option['label']) && is_string($option['label'])) {
                    $entry['label'] = $option['label'];
                }
                $options[] = $entry;
            }
            if (count($options) > 0) {
                $item['options'] = $options;
            }
        }
        foreach ([$node, $props] as $source) {
            foreach (['default', 'defaultValue'] as $name) {
                if (!isset($item['default']) && array_key_exists($name, $source) && $source[$name] !== null) {
                    $item['default'] = $source[$name];
                }
            }
        }
        if (isset($node['features']) && is_array($node['features'])) {
            $features = [];
            foreach (['responsive', 'hover', 'sticky'] as $feature) {
                if (isset($node['features'][$feature]) && is_bool($node['features'][$feature])) {
                    $features[$feature] = $node['features'][$feature];
                }
            }
            if (count($features) > 0) {
                $item['features'] = $features;
            }
        }
        return $item;
    }

    /**
     * Items and the raw subtree as JSON-ready data, clipped to MAX_JSON characters in total.
     *
     * @param array<int, array<string, mixed>> $items
     * @param mixed $raw the registered subtree
     * @return array{items: array, settings: mixed, clipped: bool, note: string|null}
     */
    public static function clip(array $items, $raw): array
    {
        $encode = static function ($value): string {
            $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            return is_string($json) ? $json : '';
        };
        $kept = [];
        $used = 0;
        foreach ($items as $item) {
            $size = strlen($encode($item)) + 1;
            if ($used + $size > self::MAX_JSON) {
                break;
            }
            $kept[] = $item;
            $used += $size;
        }
        $omitted = count($items) - count($kept);

        $rawJson = $encode($raw === [] || $raw === null ? new \stdClass() : $raw);
        $settings = $raw === [] || $raw === null ? new \stdClass() : $raw;
        $clipped = $omitted > 0;
        $note = $omitted > 0 ? sprintf('%d more item(s) were left out to stay within %d characters.', $omitted, self::MAX_JSON) : null;
        $room = self::MAX_JSON - $used;
        if (strlen($rawJson) > $room) {
            $clipped = true;
            $settings = $room >= 500 ? ['truncated_json' => substr($rawJson, 0, $room - 100), 'full_length' => strlen($rawJson)] : ['omitted' => 'The raw registered settings were left out to stay within ' . self::MAX_JSON . ' characters; the items list above has the fields.'];
            $note = trim(($note !== null ? $note . ' ' : '') . 'Clipped at ' . self::MAX_JSON . ' characters: the raw settings are cut (full length ' . strlen($rawJson) . ').');
        }
        return ['items' => $kept, 'settings' => $settings, 'clipped' => $clipped, 'note' => $note];
    }

    /**
     * Values of the attribute at $path found in the given nodes (and their children), most distinct first.
     *
     * @param Node[] $nodes
     * @param string[] $path for example ['module', 'decoration', 'animation']
     * @param array<string, array{module: string, value: mixed}> $found json => example; filled up to $max entries
     */
    public static function collectValues(array $nodes, array $path, int $max, array &$found): void
    {
        foreach ($nodes as $node) {
            if (count($found) >= $max) {
                return;
            }
            if (!$node->isBlock()) {
                continue;
            }
            $value = self::dig($node->attrs, $path);
            if ($value !== null && $value !== [] && !($value instanceof \stdClass && count(get_object_vars($value)) === 0)) {
                $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                if (is_string($json) && strlen($json) <= self::EXAMPLE_MAX_JSON && !isset($found[$json])) {
                    $found[$json] = ['module' => (string) $node->name, 'value' => $value];
                }
            }
            self::collectValues($node->children, $path, $max, $found);
        }
    }

    /**
     * @param mixed $root
     * @param string[] $keys
     * @return mixed null when the path does not exist
     */
    private static function dig($root, array $keys)
    {
        $cur = $root;
        foreach ($keys as $key) {
            if (is_object($cur) && property_exists($cur, $key)) {
                $cur = $cur->{$key};
            } elseif (is_array($cur) && array_key_exists($key, $cur)) {
                $cur = $cur[$key];
            } else {
                return null;
            }
        }
        return $cur;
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
