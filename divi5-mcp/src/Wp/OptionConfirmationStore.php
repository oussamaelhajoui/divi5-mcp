<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Guard\ConfirmationStore;

/**
 * Confirmation records as non-autoloaded options, one per record, so a record is removed by exactly one delete_option()
 * (which returns false for the loser of a race). Expired records are pruned on every save.
 */
final class OptionConfirmationStore implements ConfirmationStore
{
    const PREFIX = 'divi5_mcp_cc_';

    public function save(string $key, array $record, int $ttlSeconds): void
    {
        $this->pruneExpired();
        update_option(self::PREFIX . $key, $record, false);
    }

    public function fetch(string $key): ?array
    {
        $value = get_option(self::PREFIX . $key, null);
        if (!is_array($value)) {
            return null;
        }
        // An expired record is removed as soon as it is seen (it can never be redeemed).
        if ((int) ($value['expires'] ?? 0) < time()) {
            delete_option(self::PREFIX . $key);
            return null;
        }
        return $value;
    }

    public function delete(string $key): bool
    {
        return (bool) delete_option(self::PREFIX . $key);
    }

    public function all(): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s",
            $wpdb->esc_like(self::PREFIX) . '%'
        ), ARRAY_A);
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $value = maybe_unserialize($row['option_value']);
            if (is_array($value)) {
                $out[substr((string) $row['option_name'], strlen(self::PREFIX))] = $value;
            }
        }
        return $out;
    }

    /** Removes every expired record; also run daily from the audit-log prune. */
    public function pruneExpired(): void
    {
        foreach ($this->all() as $key => $record) {
            if ((int) ($record['expires'] ?? 0) < time()) {
                delete_option(self::PREFIX . $key);
            }
        }
    }
}
