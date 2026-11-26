<?php
namespace Divi5Mcp\Design;

/**
 * Turns this plugin's design system into Divi design variables and global colours with role-based labels, and keeps
 * the role => id mapping stable so a sync never duplicates. Pure.
 */
final class DiviTokens
{
    /** role => [Divi group, label] in sync order. */
    const ROLES = [
        'colors.primary' => ['colors', 'Brand / Primary'],
        'colors.secondary' => ['colors', 'Brand / Secondary'],
        'colors.accent' => ['colors', 'Brand / Accent'],
        'colors.dark' => ['colors', 'Neutral / Dark'],
        'colors.light' => ['colors', 'Neutral / Light'],
        'colors.text' => ['colors', 'Text / Body'],
        'colors.muted' => ['colors', 'Text / Muted'],
        'fonts.heading' => ['fonts', 'Font / Heading'],
        'fonts.body' => ['fonts', 'Font / Body'],
        'fonts.accent' => ['fonts', 'Font / Accent'],
        'size.h1' => ['numbers', 'Size / H1'],
        'size.h2' => ['numbers', 'Size / H2'],
        'size.h3' => ['numbers', 'Size / H3'],
        'size.body' => ['numbers', 'Size / Body'],
        'space.section' => ['numbers', 'Space / Section'],
        'width.content' => ['numbers', 'Width / Content'],
        'radius.base' => ['numbers', 'Radius / Base'],
        'radius.button' => ['numbers', 'Radius / Button'],
    ];

    /**
     * Roles written to Divi's built-in colour slots (Customizer colours, shown first in Divi's colour picker and used
     * by Divi's own defaults); the other colours become custom global colours.
     */
    const BUILT_IN_COLORS = [
        'colors.primary' => 'gcid-primary-color',
        'colors.secondary' => 'gcid-secondary-color',
        'colors.dark' => 'gcid-heading-color',
        'colors.text' => 'gcid-body-color',
    ];

    /**
     * The value of every role the design system sets.
     *
     * @param array<string, mixed> $ds
     * @return array<string, string> role => value
     */
    public static function values(array $ds): array
    {
        $get = static function (string $path) use ($ds): ?string {
            $cur = $ds;
            foreach (explode('.', $path) as $key) {
                if (!is_array($cur) || !isset($cur[$key]) || $cur[$key] === '') {
                    return null;
                }
                $cur = $cur[$key];
            }
            return is_string($cur) ? $cur : null;
        };
        $out = [];
        foreach (self::ROLES as $role => $def) {
            $parts = explode('.', $role);
            $value = null;
            if ($parts[0] === 'colors' || $parts[0] === 'fonts') {
                $value = $get($role);
            } elseif ($parts[0] === 'size') {
                $value = self::fluid($get('type_scale.' . $parts[1] . '.phone'), $get('type_scale.' . $parts[1] . '.desktop'));
            } elseif ($role === 'space.section') {
                $value = self::fluid($get('section_padding.phone'), $get('section_padding.desktop'));
            } elseif ($role === 'width.content') {
                $value = $get('content_width');
            } elseif ($role === 'radius.base') {
                $value = $get('radius');
            } elseif ($role === 'radius.button') {
                $value = $get('button.radius');
            }
            if ($value !== null) {
                $out[$role] = $value;
            }
        }
        return $out;
    }

    /** clamp() from phone to desktop; the desktop value alone when there is no phone value or the units are not px/rem. */
    private static function fluid(?string $phone, ?string $desktop): ?string
    {
        if ($desktop === null) {
            return null;
        }
        if ($phone === null) {
            return $desktop;
        }
        $clamp = FluidSize::clamp($phone, $desktop);
        return $clamp ?? $desktop;
    }

    /**
     * The changes for save_variables, reusing the mapped id (or an existing item with the same label in the same
     * group) so a second sync updates instead of duplicating.
     *
     * @param array<string, mixed> $ds
     * @param array<string, string> $map role => id
     * @param array{variables: array, colors: array} $state
     * @return array{changes: array<string, array>, roles: array<string, string[]>} roles: group => roles in change order
     */
    public static function plan(array $ds, array $map, array $state): array
    {
        $changes = [];
        $roles = [];
        foreach (self::values($ds) as $role => $value) {
            [$group, $label] = self::ROLES[$role];
            if (isset(self::BUILT_IN_COLORS[$role])) {
                // a built-in slot: only its colour can change (Divi keeps its own label)
                $changes[$group][] = ['id' => self::BUILT_IN_COLORS[$role], 'color' => $value];
                $roles[$group][] = $role;
                continue;
            }
            $id = self::existingId($group, $label, isset($map[$role]) ? (string) $map[$role] : null, $state);
            $entry = ['label' => $label];
            if ($group === 'colors') {
                $entry['color'] = $value;
            } else {
                $entry['value'] = $value;
            }
            $entry['status'] = 'active';
            if ($id !== null) {
                $entry = ['id' => $id] + $entry;
            }
            $changes[$group][] = $entry;
            $roles[$group][] = $role;
        }
        return ['changes' => $changes, 'roles' => $roles];
    }

    private static function existingId(string $group, string $label, ?string $mapped, array $state): ?string
    {
        $items = $group === 'colors' ? $state['colors'] : ($state['variables'][$group] ?? []);
        if ($mapped !== null && isset($items[$mapped])) {
            return $mapped;
        }
        foreach ($items as $id => $item) {
            if (is_array($item) && (string) ($item['label'] ?? '') === $label) {
                return (string) $id;
            }
        }
        return null;
    }

    /**
     * role => id from the plan and the items save_variables reported (same order).
     *
     * @param array<string, string[]> $roles
     * @param array<int, array<string, mixed>> $items
     * @return array<string, string>
     */
    public static function mapping(array $roles, array $items): array
    {
        $byGroup = [];
        foreach ($items as $item) {
            $byGroup[(string) $item['group']][] = (string) $item['id'];
        }
        $map = [];
        foreach ($roles as $group => $list) {
            foreach ($list as $n => $role) {
                if (isset($byGroup[$group][$n])) {
                    $map[$role] = $byGroup[$group][$n];
                }
            }
        }
        return $map;
    }
}
