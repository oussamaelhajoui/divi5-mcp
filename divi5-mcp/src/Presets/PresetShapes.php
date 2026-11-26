<?php
namespace Divi5Mcp\Presets;

use Divi5Mcp\Layout\Node;

/**
 * Divi 5 presets as GlobalPreset stores them (findings 02): {module: {<module>: {default, items: {id: item}}},
 * group: {<group name>: {default, items}}}. Divi's save_data() does no validation, so everything is checked here.
 * Pure.
 */
final class PresetShapes
{
    const MAX_ATTRS_JSON = 20000;
    const RESERVED_IDS = ['default', '_initial'];
    /** Option group names from GlobalPreset::get_default_group_name plus the composite groups seen in the source. */
    const GROUP_NAMES = [
        'divi/animation', 'divi/background', 'divi/font-body', 'divi/border', 'divi/box-shadow', 'divi/button', 'divi/conditions',
        'divi/disabled-on', 'divi/filters', 'divi/font', 'divi/font-header', 'divi/image', 'divi/layout', 'divi/overflow', 'divi/position',
        'divi/scroll', 'divi/sizing', 'divi/spacing', 'divi/sticky', 'divi/transform', 'divi/transition', 'divi/z-index', 'divi/html',
        'divi/id-classes', 'divi/loop', 'divi/text', 'divi/scroll-settings',
    ];

    public static function isValidId(string $id): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id) === 1 && !in_array($id, self::RESERVED_IDS, true);
    }

    /** A UUID v4, the id format Divi itself uses for presets. */
    public static function uuid(?callable $bytes = null): string
    {
        $raw = $bytes !== null ? (string) $bytes(16) : random_bytes(16);
        $raw[6] = chr((ord($raw[6]) & 0x0f) | 0x40);
        $raw[8] = chr((ord($raw[8]) & 0x3f) | 0x80);
        $hex = bin2hex($raw);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
    }

    /**
     * @param mixed $attrs
     * @return array<string, mixed>
     * @throws \InvalidArgumentException
     */
    public static function checkAttrs($attrs): array
    {
        if (is_object($attrs)) {
            $attrs = json_decode((string) json_encode($attrs), true);
        }
        if (!is_array($attrs) || $attrs === [] || array_keys($attrs) === range(0, count($attrs) - 1)) {
            throw new \InvalidArgumentException('"attrs" must be a non-empty object of module attributes, for example {"title": {"decoration": {"font": {"font": {"desktop": {"value": {"size": "48px"}}}}}}}.');
        }
        $json = (string) json_encode($attrs);
        if (strlen($json) > self::MAX_ATTRS_JSON) {
            throw new \InvalidArgumentException(sprintf('"attrs" is too large (%d characters as JSON); the maximum is %d.', strlen($json), self::MAX_ATTRS_JSON));
        }
        self::checkValues($attrs, 'attrs');
        return $attrs;
    }

    /**
     * The plugin's own value checks on every text leaf of a preset (Divi prints preset values into CSS): a leaf is
     * either an exact variable token, or free of characters and constructs that end a CSS value or open markup.
     *
     * @param mixed $attrs
     * @throws \InvalidArgumentException naming the first bad path
     */
    public static function checkValues($attrs, string $where = ''): void
    {
        if (is_object($attrs)) {
            $attrs = get_object_vars($attrs);
        }
        if (is_array($attrs)) {
            foreach ($attrs as $key => $child) {
                self::checkValues($child, $where === '' ? (string) $key : $where . '.' . $key);
            }
            return;
        }
        if (!is_string($attrs)) {
            return;
        }
        if (preg_match('/^\$variable\((\{.*\})\)\$$/s', $attrs, $m) === 1) {
            $data = json_decode($m[1], true);
            $name = is_array($data) ? ($data['value']['name'] ?? null) : null;
            if (is_array($data) && in_array($data['type'] ?? '', ['color', 'content', 'image'], true) && is_string($name) && preg_match('/^g[cv]id-[A-Za-z0-9_-]+$|^--et_global_(heading|body)_font$/', $name) === 1) {
                return;
            }
            throw new \InvalidArgumentException(sprintf('The value at %s is not a valid variable reference. Use the string variable_reference returns.', $where));
        }
        if (preg_match('/[<>{};\\\\]|\/\*|\*\/|url\s*\(|expression\s*\(|javascript:|@import/i', $attrs) === 1) {
            throw new \InvalidArgumentException(sprintf('The value at %s ("%s") contains characters or constructs that are not allowed in a preset value (< > { } ; \\, comments, url(), expression(), javascript:, @import). Use plain CSS values or a variable reference.', $where, strlen($attrs) > 60 ? substr($attrs, 0, 60) . '...' : $attrs));
        }
    }

    /**
     * @param array<string, mixed> $spec kind ("element"|"group"), sub (module name or group name), name, attrs,
     *        group_id and module_name (group presets), group_presets (element presets: group id => {presetId: [..], groupName})
     * @return array<string, mixed> the item
     */
    public static function item(array $spec, string $id, int $time, string $version, ?array $existing = null): array
    {
        $item = $existing !== null ? $existing : ['id' => $id, 'created' => $time];
        $item['id'] = $id;
        $item['name'] = (string) $spec['name'];
        $item['version'] = $version;
        $item['updated'] = $time;
        $item['attrs'] = $spec['attrs'];
        // styleAttrs: the subset Divi uses for CSS; set to the same tree (assumption, see findings 02 section 1.4)
        $item['styleAttrs'] = $spec['attrs'];
        if ($spec['kind'] === 'element') {
            $item['type'] = 'module';
            $item['moduleName'] = (string) $spec['sub'];
            if (isset($spec['group_presets']) && is_array($spec['group_presets']) && $spec['group_presets'] !== []) {
                $item['groupPresets'] = $spec['group_presets'];
            }
        } else {
            $item['type'] = 'group';
            $item['groupName'] = (string) $spec['sub'];
            $item['groupId'] = (string) $spec['group_id'];
            $item['moduleName'] = (string) $spec['module_name'];
        }
        return $item;
    }

    public static function bucket(string $kind): string
    {
        return $kind === 'element' ? 'module' : 'group';
    }

    /** @return array<string, mixed> data with the item put in place (and made the default when asked) */
    public static function upsert(array $data, string $kind, string $sub, array $item, bool $makeDefault): array
    {
        $bucket = self::bucket($kind);
        if (!isset($data[$bucket]) || !is_array($data[$bucket])) {
            $data[$bucket] = [];
        }
        if (!isset($data[$bucket][$sub]) || !is_array($data[$bucket][$sub])) {
            $data[$bucket][$sub] = ['default' => '', 'items' => []];
        }
        if (!isset($data[$bucket][$sub]['items']) || !is_array($data[$bucket][$sub]['items'])) {
            $data[$bucket][$sub]['items'] = [];
        }
        $data[$bucket][$sub]['items'][(string) $item['id']] = $item;
        if ($makeDefault) {
            $data[$bucket][$sub]['default'] = (string) $item['id'];
        }
        return $data;
    }

    /**
     * @return array{kind: string, sub: string, item: array, default: bool}|null
     */
    public static function find(array $data, string $id): ?array
    {
        foreach (['module' => 'element', 'group' => 'group'] as $bucket => $kind) {
            foreach ((array) ($data[$bucket] ?? []) as $sub => $record) {
                if (is_array($record) && isset($record['items'][$id]) && is_array($record['items'][$id])) {
                    return ['kind' => $kind, 'sub' => (string) $sub, 'item' => $record['items'][$id], 'default' => (string) ($record['default'] ?? '') === $id];
                }
            }
        }
        return null;
    }

    /** @return array<string, mixed> data without the preset (and without it as default) */
    public static function remove(array $data, string $id): array
    {
        $found = self::find($data, $id);
        if ($found === null) {
            return $data;
        }
        $bucket = self::bucket($found['kind']);
        unset($data[$bucket][$found['sub']]['items'][$id]);
        if ($found['default']) {
            $data[$bucket][$found['sub']]['default'] = '';
        }
        return $data;
    }

    /** An item with the same name in the same module or group (to update instead of duplicating), or null. */
    public static function findByName(array $data, string $kind, string $sub, string $name): ?array
    {
        $items = $data[self::bucket($kind)][$sub]['items'] ?? [];
        foreach (is_array($items) ? $items : [] as $item) {
            if (is_array($item) && (string) ($item['name'] ?? '') === $name) {
                return $item;
            }
        }
        return null;
    }

    /**
     * Summaries for list_presets, attrs clipped.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function summary(array $data, ?string $module = null): array
    {
        $out = [];
        foreach (['module' => 'element', 'group' => 'group'] as $bucket => $kind) {
            foreach ((array) ($data[$bucket] ?? []) as $sub => $record) {
                if (!is_array($record)) {
                    continue;
                }
                foreach ((array) ($record['items'] ?? []) as $id => $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $host = (string) ($item['moduleName'] ?? ($bucket === 'module' ? $sub : ''));
                    if ($module !== null && $module !== '' && $host !== $module && (string) $sub !== $module) {
                        continue;
                    }
                    $attrs = (string) json_encode($item['attrs'] ?? new \stdClass(), JSON_UNESCAPED_SLASHES);
                    $row = ['id' => (string) $id, 'kind' => $kind, 'name' => (string) ($item['name'] ?? ''), ($kind === 'element' ? 'module' : 'group') => (string) $sub,
                        'default' => (string) ($record['default'] ?? '') === (string) $id, 'attrs' => strlen($attrs) > 300 ? substr($attrs, 0, 300) . '...' : $attrs];
                    if ($kind === 'group') {
                        $row['group_id'] = (string) ($item['groupId'] ?? '');
                        $row['module_name'] = $host;
                    } elseif (isset($item['groupPresets'])) {
                        $row['group_presets'] = $item['groupPresets'];
                    }
                    $out[] = $row;
                }
            }
        }
        return $out;
    }

    /** True when the stored item matches what was written (attrs, name, type and default). */
    public static function verify(array $data, array $item, string $kind, string $sub, bool $makeDefault): bool
    {
        $found = self::find($data, (string) $item['id']);
        if ($found === null || $found['kind'] !== $kind || $found['sub'] !== $sub) {
            return false;
        }
        if (json_encode($found['item']['attrs'] ?? null) !== json_encode($item['attrs']) || (string) ($found['item']['name'] ?? '') !== (string) $item['name']) {
            return false;
        }
        return !$makeDefault || $found['default'];
    }

    /** Patch for update_module: the element preset stack of a node ("modulePreset": [id]). */
    public static function modulePresetPatch(string $id): array
    {
        return ['modulePreset' => [$id]];
    }

    /**
     * Patch for the option group presets of a node: {"groupPreset": {groupId: {presetId: [id], groupName}}}.
     *
     * @param array<string, string> $map group id => preset id
     * @throws \InvalidArgumentException when a preset is not a group preset
     */
    public static function groupPresetPatch(array $data, array $map): array
    {
        $out = [];
        foreach ($map as $groupId => $presetId) {
            $found = self::find($data, (string) $presetId);
            if ($found === null || $found['kind'] !== 'group') {
                throw new \InvalidArgumentException(sprintf('"%s" is not an option group preset. list_presets shows the group presets and their group_id.', $presetId));
            }
            if (preg_match('/^[A-Za-z0-9]+(\.[A-Za-z0-9]+)*$/', (string) $groupId) !== 1) {
                throw new \InvalidArgumentException(sprintf('"%s" is not a group id. Use the attribute path of the group, for example "title.decoration.font".', $groupId));
            }
            $out[(string) $groupId] = ['presetId' => [(string) $presetId], 'groupName' => $found['sub']];
        }
        if ($out === []) {
            throw new \InvalidArgumentException('Pass at least one group id => preset id pair.');
        }
        return ['groupPreset' => $out];
    }

    /**
     * Preset ids referenced by nodes (modulePreset, groupPreset.*.presetId) with their paths.
     *
     * @param Node[] $roots
     * @return array<string, string[]>
     */
    public static function usageIn(array $roots): array
    {
        $found = [];
        $i = 0;
        foreach ($roots as $node) {
            if ($node->isBlock()) {
                self::walk($node, (string) $i, $found);
                $i++;
            }
        }
        return $found;
    }

    private static function walk(Node $node, string $path, array &$found): void
    {
        if ($node->attrs !== null) {
            foreach (self::ids($node->attrs->modulePreset ?? null) as $id) {
                $found[$id][] = $path;
            }
            $groups = $node->attrs->groupPreset ?? null;
            foreach (is_object($groups) ? get_object_vars($groups) : [] as $ref) {
                foreach (self::ids(is_object($ref) ? ($ref->presetId ?? null) : null) as $id) {
                    $found[$id][] = $path;
                }
            }
        }
        $n = 0;
        foreach ($node->children as $child) {
            if ($child->isBlock()) {
                self::walk($child, $path . '.' . $n, $found);
                $n++;
            }
        }
    }

    /** @param mixed $value @return string[] */
    private static function ids($value): array
    {
        $list = is_array($value) ? $value : (is_string($value) ? [$value] : []);
        return array_values(array_filter(array_map('strval', $list), static function (string $id): bool {
            return $id !== '' && !in_array($id, self::RESERVED_IDS, true);
        }));
    }

    /** Ids of group presets that element presets nest (groupPresets, and groupPreset inside group preset attrs). */
    public static function nestedRefs(array $data): array
    {
        $refs = [];
        foreach (['module', 'group'] as $bucket) {
            foreach ((array) ($data[$bucket] ?? []) as $record) {
                foreach ((array) ($record['items'] ?? []) as $owner => $item) {
                    $nested = array_merge((array) ($item['groupPresets'] ?? []), (array) ($item['attrs']['groupPreset'] ?? []));
                    foreach ($nested as $ref) {
                        foreach (self::ids(is_array($ref) ? ($ref['presetId'] ?? null) : null) as $id) {
                            $refs[$id][] = (string) $owner;
                        }
                    }
                }
            }
        }
        return $refs;
    }
}
