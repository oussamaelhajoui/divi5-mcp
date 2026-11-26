<?php
namespace Divi5Mcp\Admin;

/** Which tool groups end up on after the settings form is posted. Pure. */
final class GroupToggle
{
    /** Groups whose tools can break or lock the site: switching them on needs an extra "I understand". */
    const DANGEROUS = ['plugins', 'users', 'settings', 'self_update', 'theme_files'];

    /**
     * @param array<string, bool> $current the groups as they are now (all known groups)
     * @param array<string, mixed> $posted group => checkbox value (missing = off)
     * @param array<string, mixed> $understood group => "I understand" checkbox value
     * @return array{groups: array<string, bool>, refused: string[]}
     */
    public static function resolve(array $current, array $posted, array $understood): array
    {
        $groups = [];
        $refused = [];
        foreach ($current as $group => $on) {
            $group = (string) $group;
            $want = !empty($posted[$group]);
            if ($want && !$on && in_array($group, self::DANGEROUS, true) && empty($understood[$group])) {
                $want = false;
                $refused[] = $group;
            }
            $groups[$group] = $want;
        }
        return ['groups' => $groups, 'refused' => $refused];
    }
}
