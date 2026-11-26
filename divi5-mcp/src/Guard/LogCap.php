<?php
namespace Divi5Mcp\Guard;

/**
 * Daily cap on audit rows per user for non-dangerous calls, so a looping client cannot flood the log. Dangerous calls
 * are always logged; beyond the cap one "log limit reached" row per hour is written and the calls themselves still run.
 * Pure.
 */
final class LogCap
{
    const DAILY = 5000;
    const LOG = 'log';
    const LIMIT_ROW = 'limit_row';
    const SKIP = 'skip';

    /**
     * @param int $rowsToday non-dangerous rows of this user since 00:00 UTC
     * @param bool $limitRowThisHour whether the "log limit reached" row was already written this hour
     */
    public static function decide(string $risk, int $rowsToday, int $cap, bool $limitRowThisHour): string
    {
        if ($risk === 'dangerous' || $rowsToday < $cap) {
            return self::LOG;
        }
        return $limitRowThisHour ? self::SKIP : self::LIMIT_ROW;
    }
}
