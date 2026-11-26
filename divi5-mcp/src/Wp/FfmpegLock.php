<?php
namespace Divi5Mcp\Wp;

/**
 * One video conversion at a time on this site. The lock is a non-autoloaded option created with add_option(), which is an
 * atomic "insert if absent" in the database (the way WordPress core locks its upgrader), and it expires on its own: a
 * crashed request cannot block conversions for longer than TTL seconds. A transient would not be atomic.
 */
final class FfmpegLock
{
    const OPTION = 'divi5_mcp_ffmpeg_lock';
    /** A little longer than the total conversion budget (FfmpegCommand::TOTAL_SECONDS). */
    const TTL = 200;

    /** @var bool */
    private static $held = false;

    public static function acquire(): bool
    {
        try {
            if (self::$held) {
                return true;
            }
            if (add_option(self::OPTION, (string) time(), '', 'no')) {
                return self::$held = true;
            }
            // Held by someone else: take it over only when it is older than the TTL (a request that died).
            global $wpdb;
            $value = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION));
            if ($value !== null && (int) $value > 0 && time() - (int) $value > self::TTL) {
                // Delete exactly the stale lock we saw, so a lock another request just took is not removed.
                $deleted = $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::OPTION, (string) $value));
                wp_cache_delete(self::OPTION, 'options');
                wp_cache_delete('notoptions', 'options');
                if ($deleted && add_option(self::OPTION, (string) time(), '', 'no')) {
                    return self::$held = true;
                }
            }
        } catch (\Throwable $e) {
            // never fatal: without a lock no conversion is started
        }
        return false;
    }

    public static function release(): void
    {
        if (!self::$held) {
            return;
        }
        self::$held = false;
        try {
            delete_option(self::OPTION);
        } catch (\Throwable $e) {
            // the lock expires by itself
        }
    }
}
