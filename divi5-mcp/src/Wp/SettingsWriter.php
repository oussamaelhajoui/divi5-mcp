<?php
namespace Divi5Mcp\Wp;

/** Writes the tool-group option that Settings reads. */
final class SettingsWriter
{
    /** @param array<string, bool> $groups */
    public static function saveGroups(array $groups): void
    {
        $clean = [];
        foreach ($groups as $group => $on) {
            $clean[(string) $group] = (bool) $on;
        }
        update_option(Settings::OPTION, $clean);
    }
}
