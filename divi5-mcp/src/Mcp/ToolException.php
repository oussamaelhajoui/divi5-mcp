<?php
namespace Divi5Mcp\Mcp;

/**
 * Thrown by tools and the guard. The message is shown to the AI client as an
 * isError tool result, so it must say what is wrong and what would be valid.
 */
final class ToolException extends \RuntimeException
{
}
