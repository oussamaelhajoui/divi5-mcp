<?php
namespace Divi5Mcp\Design;

use Divi5Mcp\Presets\PresetShapes;
use Divi5Mcp\Variables\Catalogue;
use Divi5Mcp\Variables\Usage;

/**
 * Sorts Divi's presets, design variables and global colours into used, unused and orphaned, from the usage the
 * existing scans found, and decides which named ids a cleanup may remove. Pure.
 *
 * Words: "unused" = stored, but nothing references it. "orphaned" = a preset of a module this site no longer
 * registers. "missing" = an id that content or presets still reference, but that is not stored (any more).
 */
final class DesignCleanup
{
    const MAX_IDS = 60;

    /**
     * @param array $data Divi's preset store
     * @param array<string, array{posts: int, nested_in: string[], text_posts: int, truncated: bool}> $usage per preset id
     *        (posts: posts whose modules use it; nested_in: presets that nest it; text_posts: posts that mention the
     *        id anywhere else, for example an interaction that adds the preset)
     * @param callable|null $moduleKnown function (string $module): bool; null when the module list is unknown
     * @return array<int, array<string, mixed>> one row per preset; rows without usage data are "not_checked"
     */
    public static function presetRows(array $data, array $usage, ?callable $moduleKnown): array
    {
        $rows = [];
        foreach (PresetShapes::summary($data) as $item) {
            $id = (string) $item['id'];
            $module = $item['kind'] === 'element' ? (string) ($item['module'] ?? '') : (string) ($item['module_name'] ?? '');
            $row = [
                'id' => $id,
                'kind' => (string) $item['kind'],
                'name' => (string) $item['name'],
                'module' => $module,
                'default' => !empty($item['default']),
            ];
            if ($item['kind'] === 'group') {
                $row['group'] = (string) ($item['group'] ?? '');
            }
            $row['orphaned'] = $moduleKnown !== null && $module !== '' && !$moduleKnown($module);
            if (!isset($usage[$id])) {
                $rows[] = $row + ['state' => 'not_checked', 'removable' => false, 'reason' => 'The usage of this preset was not checked in this call (see offset and limit).'];
                continue;
            }
            $u = $usage[$id];
            $row['used_on_posts'] = (int) $u['posts'];
            $row['nested_in'] = array_values($u['nested_in']);
            $reasons = [];
            if ($u['posts'] > 0) {
                $reasons[] = 'modules on ' . $u['posts'] . ' post(s) use it';
            }
            if (count($u['nested_in']) > 0) {
                $reasons[] = 'nested in preset ' . implode(', ', $u['nested_in']);
            }
            if ($u['text_posts'] > 0) {
                $reasons[] = $u['text_posts'] . ' post(s) mention its id outside a preset attribute (for example an interaction that adds this preset)';
            }
            if ($row['default']) {
                $reasons[] = 'it is the default preset of ' . ($item['kind'] === 'element' ? $module : (string) ($item['group'] ?? '')) . ', so every such module without its own preset uses it';
            }
            $row['state'] = count($reasons) === 0 ? 'unused' : 'in_use';
            $row['removable'] = count($reasons) === 0;
            if (count($reasons) > 0) {
                $row['reason'] = ucfirst(implode('; ', $reasons)) . '.';
            } elseif ($u['truncated']) {
                $row['scan_truncated'] = true;
            }
            if ($row['orphaned']) {
                $row['orphan_reason'] = sprintf('The module "%s" is not registered on this site.', $module);
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * Nested preset references that point at a preset that is not stored.
     *
     * @return array<int, array{missing_id: string, referenced_by: string[]}>
     */
    public static function missingPresetRefs(array $data): array
    {
        $out = [];
        foreach (PresetShapes::nestedRefs($data) as $id => $owners) {
            if (PresetShapes::find($data, (string) $id) === null && !in_array((string) $id, PresetShapes::RESERVED_IDS, true)) {
                $out[] = ['missing_id' => (string) $id, 'referenced_by' => array_values(array_unique($owners))];
            }
        }
        return $out;
    }

    /**
     * @param array{variables: array, colors: array} $state DiviGlobals::state()
     * @param array<string, array<int, int>> $counts DiviGlobals::usageScan()['counts']: id => post id (0 = presets) => occurrences
     * @return array<int, array<string, mixed>> one row per variable and global colour
     */
    public static function variableRows(array $state, array $counts): array
    {
        $rows = [];
        foreach ((array) ($state['variables'] ?? []) as $group => $items) {
            foreach ((array) $items as $id => $item) {
                $rows[] = self::variableRow((string) $id, (string) $group, (array) $item, (string) ($item['status'] ?? 'active') !== 'archived', $state, $counts);
            }
        }
        foreach ((array) ($state['colors'] ?? []) as $id => $item) {
            $rows[] = self::variableRow((string) $id, 'colors', (array) $item, (string) ($item['status'] ?? 'active') === 'active', $state, $counts);
        }
        return $rows;
    }

    private static function variableRow(string $id, string $group, array $item, bool $live, array $state, array $counts): array
    {
        $posts = 0;
        $occurrences = 0;
        $inPresets = false;
        foreach ($counts[$id] ?? [] as $postId => $n) {
            $occurrences += (int) $n;
            if ((int) $postId === 0) {
                $inPresets = true;
            } else {
                $posts++;
            }
        }
        $aliases = Usage::aliasesOf($state, $id);
        $value = $group === 'colors' ? ($item['color'] ?? '') : ($item['value'] ?? '');
        $row = [
            'id' => $id,
            'type' => $group,
            'label' => (string) ($item['label'] ?? ''),
            'value' => is_scalar($value) ? (string) $value : (string) json_encode($value),
            'status' => (string) ($item['status'] ?? 'active'),
            'used_on_posts' => $posts,
            'used_in_presets' => $inPresets,
            'used_by' => $aliases,
        ];
        $used = $occurrences > 0 || count($aliases) > 0;
        if (!$live) {
            $row['state'] = $used ? 'retired_but_referenced' : 'retired';
            $row['removable'] = false;
            $row['reason'] = $used
                ? 'Already archived or inactive, but still referenced: Divi keeps printing it. Replace the references or set it active again.'
                : 'Already archived or inactive: Divi never deletes variables, so there is nothing more to remove.';
            return $row;
        }
        if ($group === 'colors' && in_array($id, Catalogue::CUSTOMIZER_COLORS, true)) {
            return $row + ['state' => 'built_in', 'removable' => false, 'reason' => 'A Customizer colour of the theme: it cannot be deactivated.'];
        }
        if ($used) {
            $where = [];
            if ($posts > 0) {
                $where[] = $posts . ' post(s)';
            }
            if ($inPresets) {
                $where[] = 'presets';
            }
            if (count($aliases) > 0) {
                $where[] = 'the value of ' . implode(', ', $aliases);
            }
            return $row + ['state' => 'in_use', 'removable' => false, 'reason' => 'Referenced in ' . implode(', ', $where) . '.'];
        }
        if ($group !== 'colors' && !in_array($group, Catalogue::WRITABLE, true)) {
            return $row + ['state' => 'unused', 'removable' => false, 'reason' => 'Unused, but this plugin does not write variables of type "' . $group . '": archive it in Divi\'s Variable Manager.'];
        }
        return $row + ['state' => 'unused', 'removable' => true];
    }

    /**
     * Ids that content or presets reference although no variable or colour with that id is stored.
     *
     * @return array<int, array{id: string, posts: int[], in_presets: bool}>
     */
    public static function missingVariableRefs(array $state, array $counts): array
    {
        $known = [];
        foreach ((array) ($state['variables'] ?? []) as $items) {
            foreach ((array) $items as $id => $item) {
                $known[(string) $id] = true;
            }
        }
        foreach ((array) ($state['colors'] ?? []) as $id => $item) {
            $known[(string) $id] = true;
        }
        $out = [];
        foreach ($counts as $id => $perPost) {
            if (isset($known[(string) $id])) {
                continue;
            }
            $posts = [];
            $inPresets = false;
            foreach ($perPost as $postId => $n) {
                if ((int) $postId === 0) {
                    $inPresets = true;
                } else {
                    $posts[] = (int) $postId;
                }
            }
            $out[] = ['id' => (string) $id, 'posts' => $posts, 'in_presets' => $inPresets];
        }
        return $out;
    }

    /**
     * Checks a named list against the rows: every id must be stored, checked and removable.
     *
     * @param string[] $ids
     * @param array<int, array<string, mixed>> $rows presetRows() or variableRows()
     * @return array{items: array<int, array<string, mixed>>, refused: string[]} refused: one sentence per id that may not be removed
     */
    public static function plan(array $ids, array $rows, string $what): array
    {
        $byId = [];
        foreach ($rows as $row) {
            $byId[(string) $row['id']] = $row;
        }
        $items = [];
        $refused = [];
        foreach (array_values(array_unique(array_map('strval', $ids))) as $id) {
            if (!isset($byId[$id])) {
                $refused[] = sprintf('%s "%s" does not exist.', ucfirst($what), $id);
                continue;
            }
            $row = $byId[$id];
            if (empty($row['removable'])) {
                $refused[] = sprintf('%s "%s" (%s) cannot be removed: %s', ucfirst($what), $id, (string) ($row['name'] ?? $row['label'] ?? ''), (string) ($row['reason'] ?? 'it is not unused.'));
                continue;
            }
            $items[] = $row;
        }
        return ['items' => $items, 'refused' => $refused];
    }

    /**
     * The changes for VariableTools::applyChanges that retire the given rows: variables become archived, global
     * colours inactive (Divi never deletes either).
     *
     * @param array<int, array<string, mixed>> $rows removable variable rows
     * @return array<string, array<int, array{id: string, status: string}>>
     */
    public static function variableChanges(array $rows): array
    {
        $changes = [];
        foreach ($rows as $row) {
            $group = (string) $row['type'];
            $changes[$group][] = ['id' => (string) $row['id'], 'status' => $group === 'colors' ? 'inactive' : 'archived'];
        }
        return $changes;
    }

    /**
     * @param mixed $value the "preset_ids" or "variable_ids" argument
     * @return string[]
     * @throws \InvalidArgumentException when it is not a list of at most MAX_IDS id strings
     */
    public static function idList($value, string $name): array
    {
        if ($value === null) {
            return [];
        }
        if (!is_array($value) || array_values($value) !== $value) {
            throw new \InvalidArgumentException(sprintf('"%s" must be a list of ids, for example ["..."].', $name));
        }
        if (count($value) > self::MAX_IDS) {
            throw new \InvalidArgumentException(sprintf('"%s" has %d ids; at most %d per call.', $name, count($value), self::MAX_IDS));
        }
        $out = [];
        foreach ($value as $id) {
            if (!is_string($id) || trim($id) === '' || strlen($id) > 100) {
                throw new \InvalidArgumentException(sprintf('"%s" must contain id strings from find_unused_design_data.', $name));
            }
            $out[] = trim($id);
        }
        return array_values(array_unique($out));
    }
}
