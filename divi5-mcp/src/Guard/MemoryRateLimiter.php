<?php
namespace Divi5Mcp\Guard;

/** For tests. */
final class MemoryRateLimiter implements RateLimiter
{
    /** @var int */
    public $count = 0;

    public function hit(): int
    {
        return ++$this->count;
    }
}
