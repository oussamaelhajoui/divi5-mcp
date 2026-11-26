<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\DiviSupport;

/** Defaults for ToolProvider: no groups, always available, no guide sections. Override what differs. */
abstract class AbstractToolProvider implements ToolProvider
{
    public static function register(ToolRegistry $registry): void
    {
    }

    public static function groups(): array
    {
        return [];
    }

    public static function available(): bool
    {
        return true;
    }

    public static function guideSections(): array
    {
        return [];
    }

    /** For page tools: Divi 5.1+ is active (see DiviSupport). */
    protected static function diviAvailable(): bool
    {
        return DiviSupport::status()['available'];
    }
}
