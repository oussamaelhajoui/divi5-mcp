<?php
namespace Divi5Mcp\Guard;

/**
 * Told about every write or dangerous tool call (and every refused attempt, and reads a tool marks as audited). The
 * transport ignores anything it throws, so a failing observer can never break a tool call.
 *
 * Event: {tool, group, risk, arguments, outcome, message, duration_ms}; outcome is "started" (handler about to run),
 * "ok", "error", "preview" (dangerous tool, first call), "refused" (guard, confirmation or a limit said no) or
 * "rate_limited" (over the hourly limit for dangerous calls).
 */
interface CallObserver
{
    /** A row before the handler runs; returns its id so finished() can complete it (null when nothing was written). */
    public function started(array $event): ?int;

    /** Completes the started row $id, or writes a new row when $id is null. */
    public function finished(?int $id, array $event): void;
}
