<?php
namespace Divi5Mcp\Design;

use Divi5Mcp\Variables\Reference;

/**
 * Replaces design-system literals in a layout spec with references to the Divi variables the design system was synced
 * to (apply_design_system_to_divi). Only where Divi's source confirms the reference works: colours in "color" keys
 * (colour token) and font families in "family" keys (content token of a font variable). Sizes, spacing and radius
 * stay literal: that a number token works in those attributes was not verified. Pure.
 */
final class VariableRefs
{
    const MAP_KEY = 'divi_variables';
    /** Roles whose mapped id no longer exists (or is archived/inactive) in Divi: they fall back to literal values. */
    const DROPPED_KEY = 'divi_variables_dropped';
    const SWITCH_KEY = 'use_divi_variables';
    const NOTE = 'Colours point at Divi global colours and font families at Divi font variables (one change in Divi updates every page). Sizes, spacing and radius stay literal values: that Divi accepts a variable reference in those attributes was not verified.';

    /** The design system switch: explicit use_divi_variables, else on as soon as a mapping exists. */
    public static function enabled(array $ds): bool
    {
        if (isset($ds[self::SWITCH_KEY]) && is_bool($ds[self::SWITCH_KEY])) {
            return $ds[self::SWITCH_KEY] && self::map($ds) !== [];
        }
        return self::map($ds) !== [];
    }

    /** @return array<string, string> role => id */
    public static function map(array $ds): array
    {
        $map = isset($ds[self::MAP_KEY]) && is_array($ds[self::MAP_KEY]) ? $ds[self::MAP_KEY] : [];
        $out = [];
        foreach ($map as $role => $id) {
            if (is_string($id) && $id !== '') {
                $out[(string) $role] = $id;
            }
        }
        return $out;
    }

    /**
     * The mapping limited to ids that exist (and are active) in Divi now.
     *
     * @param array<string, string> $map role => id
     * @param array<string, bool> $liveIds id => true for every active variable and global colour
     * @return array{map: array<string, string>, dropped: string[]}
     */
    public static function liveMap(array $map, array $liveIds): array
    {
        $live = [];
        $dropped = [];
        foreach ($map as $role => $id) {
            if (isset($liveIds[$id])) {
                $live[$role] = $id;
            } else {
                $dropped[] = (string) $role;
            }
        }
        return ['map' => $live, 'dropped' => $dropped];
    }

    /** The note for an output built with $ds, naming roles that fell back to literal values. */
    public static function note(array $ds): string
    {
        $dropped = isset($ds[self::DROPPED_KEY]) && is_array($ds[self::DROPPED_KEY]) ? $ds[self::DROPPED_KEY] : [];
        if ($dropped === []) {
            return self::NOTE;
        }
        return self::NOTE . ' These roles point at variables that no longer exist or are archived in Divi, so their literal values were used: ' . implode(', ', $dropped) . '. Run apply_design_system_to_divi to recreate them.';
    }

    /**
     * literal (lowercased) => reference, per attribute key ("color", "family").
     *
     * @return array{color: array<string, string>, family: array<string, string>}
     */
    public static function table(array $ds): array
    {
        $table = ['color' => [], 'family' => []];
        if (!self::enabled($ds)) {
            return $table;
        }
        $map = self::map($ds);
        foreach (DesignValues::COLOR_KEYS as $key) {
            $id = $map['colors.' . $key] ?? null;
            $value = isset($ds['colors'][$key]) && is_string($ds['colors'][$key]) ? strtolower(trim($ds['colors'][$key])) : '';
            if ($id !== null && $value !== '' && !isset($table['color'][$value])) {
                $table['color'][$value] = Reference::color($id);
            }
        }
        foreach (['heading', 'body', 'accent'] as $key) {
            $id = $map['fonts.' . $key] ?? null;
            $value = isset($ds['fonts'][$key]) && is_string($ds['fonts'][$key]) ? strtolower(trim($ds['fonts'][$key])) : '';
            if ($id !== null && $value !== '' && !isset($table['family'][$value])) {
                $table['family'][$value] = Reference::forGroup('fonts', $id);
            }
        }
        return $table;
    }

    /**
     * @param mixed $tree arrays (stdClass objects are left alone)
     * @return array{tree: mixed, replaced: int}
     */
    public static function apply($tree, array $ds): array
    {
        $table = self::table($ds);
        $count = 0;
        if (count($table['color']) + count($table['family']) > 0) {
            $tree = self::walk($tree, $table, $count);
        }
        return ['tree' => $tree, 'replaced' => $count];
    }

    /** @param mixed $node */
    private static function walk($node, array $table, int &$count)
    {
        if (!is_array($node)) {
            return $node;
        }
        foreach ($node as $key => $value) {
            if ($key === 'stops') {
                continue; // gradient stops keep literal colours: a reference there is not verified in Divi
            }
            if (is_array($value)) {
                $node[$key] = self::walk($value, $table, $count);
            } elseif (is_string($value) && ($key === 'color' || $key === 'family')) {
                $literal = strtolower(trim($value));
                if (isset($table[$key][$literal])) {
                    $node[$key] = $table[$key][$literal];
                    $count++;
                }
            }
        }
        return $node;
    }
}
