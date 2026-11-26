<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Tools\Providers;

final class Settings
{
    const OPTION = 'divi5_mcp_groups';

    /** @return array<string, bool> */
    public static function groups(): array
    {
        $stored = get_option(self::OPTION, []);
        return self::resolve(Providers::mergedGroups(Providers::all()), is_array($stored) ? $stored : []);
    }

    /**
     * Provider defaults overlaid with the stored option. Pure.
     *
     * @param array<string, bool> $defaults
     * @param array<string, mixed> $stored
     * @return array<string, bool>
     */
    public static function resolve(array $defaults, array $stored): array
    {
        return array_merge($defaults, $stored);
    }

    public static function groupEnabled(string $group): bool
    {
        $groups = self::groups();
        return !empty($groups[$group]);
    }
}
