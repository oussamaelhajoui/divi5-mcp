<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Mcp\ToolRegistry;

/**
 * A class that offers MCP tools and describes itself: its tools, its settings groups, whether it is available in
 * this request and the sections it adds to get_authoring_guide. Every src/Tools/*Tools.php class implements this
 * (usually by extending AbstractToolProvider) and is found by Providers::all(); no shared file lists them.
 */
interface ToolProvider
{
    public static function register(ToolRegistry $registry): void;

    /**
     * Settings groups this provider's tools belong to: group name => enabled by default.
     *
     * @return array<string, bool>
     */
    public static function groups(): array;

    /** Whether the tools are registered at all in this request. */
    public static function available(): bool;

    /**
     * Sections for get_authoring_guide, built lazily when the guide is assembled. Must not throw.
     *
     * @return array<int, array{id: string, title: string, order: int, text: string}>
     */
    public static function guideSections(): array;
}
