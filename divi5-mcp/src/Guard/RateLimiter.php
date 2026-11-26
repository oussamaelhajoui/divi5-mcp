<?php
namespace Divi5Mcp\Guard;

/** Counts dangerous calls of the connected user in the current hour. */
interface RateLimiter
{
    /** Records one call and returns how many calls (including this one) the user made in the current hour. */
    public function hit(): int;
}
