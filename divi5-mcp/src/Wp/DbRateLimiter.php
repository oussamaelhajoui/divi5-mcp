<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Guard\RateLimiter;

/** Hourly counter of dangerous calls per user: one atomic INSERT ... ON DUPLICATE KEY UPDATE per call. */
final class DbRateLimiter implements RateLimiter
{
    const TABLE = 'divi5_mcp_rate';

    /** @var int */
    private $userId;

    public function __construct(int $userId)
    {
        $this->userId = $userId;
    }

    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::TABLE;
    }

    public function hit(): int
    {
        global $wpdb;
        AuditLog::ensureTables();
        $table = self::table();
        $window = (int) (floor(time() / HOUR_IN_SECONDS) * HOUR_IN_SECONDS);
        $ok = $wpdb->query($wpdb->prepare(
            "INSERT INTO {$table} (user_id, window_start, hits) VALUES (%d, %d, 1) ON DUPLICATE KEY UPDATE hits = hits + 1",
            $this->userId,
            $window
        ));
        if ($ok === false) {
            return PHP_INT_MAX; // fail closed: without a working counter dangerous tools are refused
        }
        return (int) $wpdb->get_var($wpdb->prepare("SELECT hits FROM {$table} WHERE user_id = %d AND window_start = %d", $this->userId, $window));
    }
}
