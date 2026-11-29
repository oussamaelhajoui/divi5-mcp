<?php
namespace Divi5Mcp\Wp;

/**
 * Remembers which WordPress application passwords call the MCP endpoint, so Settings > Divi 5 MCP can list those
 * clients next to the apps that connected through the consent screen. Only the application password's id, its user
 * and the time of the last call are stored; never the password itself.
 */
final class AppPasswordClients
{
    const OPTION = 'divi5_mcp_app_password_clients';
    /** A client that has not called for this long is no longer listed. */
    const ACTIVE_FOR = 2592000; // 30 days
    /** At most one write per client in this many seconds. */
    const WRITE_EVERY = 300;
    const MAX = 50;

    /** Called for every MCP request; does nothing unless the caller used an application password. */
    public static function seen(): void
    {
        try {
            if (!function_exists('rest_get_authenticated_app_password')) {
                return;
            }
            $uuid = rest_get_authenticated_app_password();
            $userId = (int) get_current_user_id();
            if (!is_string($uuid) || $uuid === '' || $userId <= 0) {
                return;
            }
            $stored = get_option(self::OPTION, []);
            $next = self::record(is_array($stored) ? $stored : [], $uuid, $userId, time());
            if ($next !== null) {
                update_option(self::OPTION, $next, false);
            }
        } catch (\Throwable $e) {
            return; // never break a call over bookkeeping
        }
    }

    /**
     * The stored list with this call added, or null when nothing needs to be written. Pure.
     *
     * @param array<string, mixed> $stored
     * @return array<string, array{user_id: int, last_used: int}>|null
     */
    public static function record(array $stored, string $uuid, int $userId, int $now): ?array
    {
        $clean = self::clean($stored, $now);
        $known = $clean[$uuid] ?? null;
        if ($known !== null && $known['user_id'] === $userId && $now - $known['last_used'] < self::WRITE_EVERY) {
            return null;
        }
        $clean[$uuid] = ['user_id' => $userId, 'last_used' => $now];
        uasort($clean, static function (array $a, array $b): int {
            return $b['last_used'] <=> $a['last_used'];
        });
        return array_slice($clean, 0, self::MAX, true);
    }

    /**
     * Only well-formed entries that are still active. Pure.
     *
     * @param array<string, mixed> $stored
     * @return array<string, array{user_id: int, last_used: int}>
     */
    public static function clean(array $stored, int $now): array
    {
        $out = [];
        foreach ($stored as $uuid => $entry) {
            if (!is_string($uuid) || $uuid === '' || !is_array($entry) || !isset($entry['user_id'], $entry['last_used'])) {
                continue;
            }
            $last = (int) $entry['last_used'];
            if ($last <= 0 || $now - $last > self::ACTIVE_FOR) {
                continue;
            }
            $out[$uuid] = ['user_id' => (int) $entry['user_id'], 'last_used' => $last];
        }
        return $out;
    }

    /**
     * The clients to show: the application password must still exist and its user too.
     *
     * @return array<int, array{name: string, user_login: string, user_id: int, last_used: int}>
     */
    public static function rows(): array
    {
        $stored = get_option(self::OPTION, []);
        $rows = [];
        foreach (self::clean(is_array($stored) ? $stored : [], time()) as $uuid => $entry) {
            $user = get_userdata($entry['user_id']);
            if (!$user || !class_exists('WP_Application_Passwords')) {
                continue;
            }
            $password = \WP_Application_Passwords::get_user_application_password($entry['user_id'], $uuid);
            if (!is_array($password)) {
                continue; // revoked in the meantime
            }
            $rows[] = [
                'name' => isset($password['name']) ? (string) $password['name'] : '',
                'user_login' => (string) $user->user_login,
                'user_id' => (int) $entry['user_id'],
                'last_used' => $entry['last_used'],
            ];
        }
        return $rows;
    }
}
