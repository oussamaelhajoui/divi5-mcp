<?php
namespace Divi5Mcp\Wp\Tracking;

use Divi5Mcp\Mcp\StrictFlag;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Site\RingBuffer;

/** What the Site Kit and GTM4WP tools share: the snapshot ring, the state-hash check and argument checks. */
final class Support
{
    public static function missing(string $name, string $slug): ToolException
    {
        return new ToolException(sprintf(
            '%s is not active on this site, so there are no settings to read or change. To get it: install_plugin {"slug": "%s"}, then activate_plugin (plugins group, switched off by default; an administrator enables it in wp-admin > Settings > Divi 5 MCP). Or install it in wp-admin > Plugins.',
            $name,
            $slug
        ));
    }

    /** @return array<int, array> newest first */
    public static function history(string $option): array
    {
        $stored = get_option($option, []);
        return is_array($stored) ? array_values($stored) : [];
    }

    public static function pushSnapshot(string $option, array $state, string $source): void
    {
        $user = wp_get_current_user();
        $entry = ['state' => $state, 'time' => time(), 'user_login' => (string) $user->user_login, 'source' => $source];
        update_option($option, RingBuffer::push(self::history($option), $entry), false);
    }

    /** @return array<int, array{index: int, time: string, user_login: string, source: string}> */
    public static function snapshotList(string $option): array
    {
        $out = [];
        foreach (self::history($option) as $i => $entry) {
            $out[] = [
                'index' => $i,
                'time' => gmdate('Y-m-d H:i', (int) ($entry['time'] ?? 0)) . ' UTC',
                'user_login' => (string) ($entry['user_login'] ?? ''),
                'source' => (string) ($entry['source'] ?? ''),
            ];
        }
        return $out;
    }

    /** @return array snapshot state @throws ToolException */
    public static function snapshot(string $option, $index, string $listTool): array
    {
        if (!is_int($index) || $index < 0) {
            throw new ToolException(sprintf('"index" must be a snapshot number (0 = newest); %s lists them under "snapshots".', $listTool));
        }
        $entry = RingBuffer::get(self::history($option), $index);
        if ($entry === null || !is_array($entry['state'] ?? null)) {
            throw new ToolException(sprintf('No snapshot %d; there are %d (0 = newest). %s lists them.', $index, count(self::history($option)), $listTool));
        }
        return $entry['state'];
    }

    /** @throws ToolException */
    public static function assertHash($expected, string $actual, string $readTool): void
    {
        if (!is_string($expected) || $expected === '') {
            throw new ToolException(sprintf('Pass expected_state_hash (state_hash from your latest %s call), so an outdated view cannot overwrite newer settings. Current: %s.', $readTool, $actual));
        }
        if ($expected !== $actual) {
            throw new ToolException(sprintf('The settings changed since you read them (expected %s, now %s). Call %s again and retry.', $expected, $actual, $readTool));
        }
    }

    /** @param array<string, mixed> $args @param string[] $allowed @throws ToolException */
    public static function onlyArgs(array $args, array $allowed): void
    {
        StrictFlag::onlyArgs($args, $allowed);
    }

    /** @throws ToolException */
    public static function flag(array $args, string $key): bool
    {
        return StrictFlag::arg($args, $key);
    }

    /** {} instead of [] in JSON for an empty map. */
    public static function map(array $map)
    {
        return $map === [] ? new \stdClass() : $map;
    }
}
