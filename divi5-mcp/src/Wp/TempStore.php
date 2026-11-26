<?php

namespace Divi5Mcp\Wp;

/**
 * Short-lived records that must survive an object-cache flush: one non-autoloaded option per record.
 *
 * A transient lives ONLY in the object cache when a persistent one is on (SiteGround's Memcached), and every
 * wp_cache_flush() — a cache purge of this plugin, of SiteGround, of another session — wipes it. A strings_hash, an
 * upload link or a preview link then became "unknown or expired" seconds after it was handed out. Options are read
 * back from the database after a flush.
 */
final class TempStore
{
    const PREFIX = 'divi5_mcp_tmp_';

    /** @param mixed $value */
    public static function set(string $key, $value, int $ttlSeconds): void
    {
        update_option(self::PREFIX . $key, ['e' => time() + max(1, $ttlSeconds), 'v' => $value], false);
    }

    /** @return mixed The stored value, or false when there is none or it has expired. */
    public static function get(string $key)
    {
        $record = get_option(self::PREFIX . $key, null);
        if (!is_array($record) || !isset($record['e']) || !array_key_exists('v', $record)) {
            return false;
        }
        if ((int) $record['e'] < time()) {
            delete_option(self::PREFIX . $key);
            return false;
        }
        return $record['v'];
    }

    public static function delete(string $key): void
    {
        delete_option(self::PREFIX . $key);
    }

    /** Removes every expired record; run daily from the audit-log prune. Never throws. */
    public static function pruneExpired(): void
    {
        try {
            global $wpdb;
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 2000",
                $wpdb->esc_like(self::PREFIX) . '%'
            ), ARRAY_A);
            foreach (is_array($rows) ? $rows : [] as $row) {
                $record = maybe_unserialize($row['option_value']);
                if (!is_array($record) || (int) ($record['e'] ?? 0) < time()) {
                    delete_option((string) $row['option_name']);
                }
            }
        } catch (\Throwable $e) {
            // best effort
        }
    }
}
