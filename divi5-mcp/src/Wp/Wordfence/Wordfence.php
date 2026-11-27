<?php
namespace Divi5Mcp\Wp\Wordfence;

use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Site\RingBuffer;
use Divi5Mcp\Wordfence\ProtectionRules;
use Divi5Mcp\Wordfence\Redactor;

/**
 * Detection of Wordfence Security and guarded access to its own classes (wfConfig for options, the firewall's storage
 * for the firewall mode). Nothing here is ever fatal: a missing class or a failing call gives null.
 */
final class Wordfence
{
    const TESTED = '9.1.1';

    /** Version of the active Wordfence Security, or null. */
    public static function version(): ?string
    {
        return defined('WORDFENCE_VERSION') && class_exists('wfConfig') ? (string) constant('WORDFENCE_VERSION') : null;
    }

    public static function missing(): ToolException
    {
        return new ToolException(self::missingText());
    }

    public static function missingText(): string
    {
        return 'Wordfence Security is not active on this site, so there is nothing to read or change. The owner installs and activates it in wp-admin > Plugins. Do not activate it with activate_plugin: by default Wordfence switches WordPress application passwords off ("Disable WordPress application passwords" under Wordfence > All Options > Brute Force Protection), which cuts this MCP connection until the owner unticks that option.';
    }

    /** @throws ToolException */
    public static function requireActive(): void
    {
        if (self::version() === null) {
            throw self::missing();
        }
    }

    /**
     * A Wordfence option as stored (text), or null when it does not exist or cannot be read.
     *
     * @return mixed
     */
    public static function get(string $key)
    {
        try {
            $value = \wfConfig::get($key, null);
            return $value === false ? null : $value;
        } catch (\Throwable $e) {
            return null;
        }
    }

    public static function flag(string $key): bool
    {
        $value = self::get($key);
        return $value === '1' || $value === 1 || $value === true;
    }

    /** Whether this Wordfence version knows the option (it is in the plugin's own list of defaults). */
    public static function knows(string $key): bool
    {
        try {
            $defaults = \wfConfig::$defaultConfig;
            return isset($defaults['checkboxes'][$key]) || isset($defaults['otherParams'][$key]) || isset($defaults['defaultsOnly'][$key]);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** The firewall's configuration storage, or null when the firewall did not load. */
    public static function firewallStorage()
    {
        try {
            if (!class_exists('wfWAF', false)) {
                return null;
            }
            $waf = \wfWAF::getInstance();
            if (!$waf || (class_exists('wfDummyWaf', false) && $waf instanceof \wfDummyWaf)) {
                return null;
            }
            $storage = $waf->getStorageEngine();
            return is_object($storage) ? $storage : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** @return mixed a value of the firewall configuration, or null */
    public static function firewallConfig(string $key, string $category = '')
    {
        $storage = self::firewallStorage();
        if ($storage === null) {
            return null;
        }
        try {
            return $category === '' ? $storage->getConfig($key) : $storage->getConfig($key, null, $category);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** disabled | learning-mode | enabled, or null when the firewall configuration cannot be read. */
    public static function firewallMode(): ?string
    {
        if (self::firewallStorage() === null) {
            return null;
        }
        if (defined('WFWAF_ENABLED') && !constant('WFWAF_ENABLED')) {
            return 'disabled';
        }
        $mode = self::firewallConfig('wafStatus');
        return in_array($mode, ['disabled', 'learning-mode', 'enabled'], true) ? $mode : null;
    }

    /** Whether a paid licence is active (the plugin's own flag). */
    public static function premium(): bool
    {
        return self::flag('isPaid');
    }

    public static function keyInstalled(): bool
    {
        $key = self::get('apiKey');
        return is_string($key) && trim($key) !== '';
    }

    /** Hardening switches Wordfence enforces right now (hardening id => true); [] when it is not active. */
    public static function enforcedHardening(): array
    {
        try {
            if (self::version() === null) {
                return [];
            }
            $values = [];
            foreach (array_keys(ProtectionRules::HARDENING_OVERLAP) as $key) {
                $values[$key] = self::flag($key) ? 1 : 0;
            }
            return ProtectionRules::enforcedHardening($values);
        } catch (\Throwable $e) {
            return [];
        }
    }

    public static function when(int $timestamp): ?string
    {
        return $timestamp > 0 ? gmdate('Y-m-d H:i', $timestamp) . ' UTC' : null;
    }

    public static function root(): string
    {
        return rtrim(str_replace('\\', '/', (string) ABSPATH), '/');
    }

    /**
     * Runs Wordfence's own validation and save, like its options screen does.
     *
     * @param array<string, mixed> $changes option => value in the plugin's form
     * @return string|null null on success, else the reason
     */
    public static function save(array $changes): ?string
    {
        if (self::firewallStorage() === null) {
            return 'Wordfence cannot read its firewall configuration, and its save routine needs it. The owner opens wp-admin > Wordfence > Firewall and follows the notice there.';
        }
        try {
            $errors = \wfConfig::validate($changes);
            if ($errors !== true) {
                $messages = [];
                foreach ((array) $errors as $error) {
                    $messages[] = wp_strip_all_tags((string) ($error['error'] ?? 'invalid value'));
                }
                return 'Wordfence refused the values: ' . implode(' ', $messages);
            }
            \wfConfig::save(\wfConfig::clean($changes));
        } catch (\Throwable $e) {
            // wfConfigException carries a text for the user (for example: the uploads .htaccess is not writable).
            $detail = class_exists('wfConfigException', false) && $e instanceof \wfConfigException ? ': ' . Redactor::text($e->getMessage(), self::root()) : ' (' . get_class($e) . ').';
            return 'Wordfence could not save the change' . $detail;
        }
        return null;
    }

    /** @return array<int, array> newest first */
    public static function history(string $option): array
    {
        $stored = get_option($option, []);
        return is_array($stored) ? array_values($stored) : [];
    }

    public static function push(string $option, array $state, string $source): void
    {
        $entry = ['state' => $state, 'time' => time(), 'user_id' => (int) get_current_user_id(), 'source' => $source];
        update_option($option, RingBuffer::push(self::history($option), $entry), false);
    }

    /** @return array<int, array{index: int, time: string, source: string}> */
    public static function historyList(string $option): array
    {
        $out = [];
        foreach (self::history($option) as $i => $entry) {
            $out[] = [
                'index' => $i,
                'time' => gmdate('Y-m-d H:i', (int) ($entry['time'] ?? 0)) . ' UTC',
                'source' => (string) ($entry['source'] ?? ''),
            ];
        }
        return $out;
    }
}
