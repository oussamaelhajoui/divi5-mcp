<?php
namespace Divi5Mcp\Wp\SiteGround;

use Divi5Mcp\Mcp\StrictFlag;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Site\RingBuffer;

/**
 * Detection of the SiteGround plugins and hosting, plus the snapshot ring shared by the speed and security tools.
 * Every call into a SiteGround class is guarded; nothing here is ever fatal.
 */
final class SiteGround
{
    /** Version of the active Speed Optimizer (sg-cachepress), or null. */
    public static function speedVersion(): ?string
    {
        return defined('SiteGround_Optimizer\\VERSION') && class_exists('SiteGround_Optimizer\\Options\\Options') ? (string) constant('SiteGround_Optimizer\\VERSION') : null;
    }

    /** Version of the active Security Optimizer (sg-security), or null. */
    public static function securityVersion(): ?string
    {
        return defined('SG_Security\\VERSION') && class_exists('SG_Security\\Options_Service\\Options_Service') ? (string) constant('SG_Security\\VERSION') : null;
    }

    /**
     * SiteGround's own server test (SiteGround_Helper\Helper_Service::is_siteground(), bundled with both plugins); null
     * when neither plugin is active. It answers false when open_basedir is set, even on SiteGround.
     */
    public static function onHosting(): ?bool
    {
        try {
            if (class_exists('SiteGround_Helper\\Helper_Service') && method_exists('SiteGround_Helper\\Helper_Service', 'is_siteground')) {
                return (bool) call_user_func(['SiteGround_Helper\\Helper_Service', 'is_siteground']);
            }
        } catch (\Throwable $e) {
            return null;
        }
        return null;
    }

    /** @return array{speed_optimizer: ?string, security: ?string, on_siteground_hosting: ?bool} */
    public static function detect(): array
    {
        try {
            return ['speed_optimizer' => self::speedVersion(), 'security' => self::securityVersion(), 'on_siteground_hosting' => self::onHosting()];
        } catch (\Throwable $e) {
            return ['speed_optimizer' => null, 'security' => null, 'on_siteground_hosting' => null];
        }
    }

    public static function missing(string $name, string $slug): ToolException
    {
        return new ToolException(sprintf(
            '%s is not active on this site, so there are no settings to read or change. To get it: search_plugins {"query": "%s"} or install_plugin {"slug": "%s"}, then activate_plugin (plugins group, switched off by default; an administrator enables it in wp-admin > Settings > Divi 5 MCP). Or install it in wp-admin > Plugins.',
            $name,
            $slug,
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
                'htaccess_copy' => is_array($entry['state']['htaccess'] ?? null),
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
        foreach (array_keys($args) as $key) {
            if (!in_array($key, $allowed, true)) {
                throw new ToolException(sprintf('Unknown argument "%s". Allowed: %s.', (string) $key, implode(', ', $allowed)));
            }
        }
    }

    /** A flag (dry_run, confirm_*): a real boolean or exactly "true"/"false"; anything else is refused. @throws ToolException */
    public static function boolArg(array $args, string $key): bool
    {
        return StrictFlag::arg($args, $key);
    }

    /** Adds fields to the newest snapshot's state (for what is only known after the change). */
    public static function amendLatestSnapshot(string $option, callable $change): void
    {
        $history = self::history($option);
        if ($history === [] || !is_array($history[0]['state'] ?? null)) {
            return;
        }
        $history[0]['state'] = $change($history[0]['state']);
        update_option($option, $history, false);
    }
}
