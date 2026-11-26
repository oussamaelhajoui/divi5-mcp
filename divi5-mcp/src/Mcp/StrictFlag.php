<?php
namespace Divi5Mcp\Mcp;

/**
 * Strict parsing of on/off flags (dry_run, confirm_*): a real boolean, or exactly the text "true" / "false".
 * Anything else (1, "yes", "1", "TRUE ", an array) is refused, so a confirmation can never be given by accident.
 */
final class StrictFlag
{
    /**
     * Refuses arguments that are not in the allowed list, naming the valid ones.
     *
     * @param array<string|int, mixed> $args
     * @param string[] $allowed
     * @throws ToolException
     */
    public static function onlyArgs(array $args, array $allowed): void
    {
        foreach (array_keys($args) as $key) {
            if (!in_array((string) $key, $allowed, true)) {
                throw new ToolException(sprintf('Unknown argument "%s". Valid arguments: %s.', (string) $key, implode(', ', $allowed)));
            }
        }
    }

    /**
     * @param array<string, mixed> $args
     * @throws ToolException
     */
    public static function arg(array $args, string $key): bool
    {
        if (!array_key_exists($key, $args) || $args[$key] === null) {
            return false;
        }
        return self::parse($args[$key], $key);
    }

    /**
     * @param mixed $value
     * @throws ToolException
     */
    public static function parse($value, string $name): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if ($value === 'true') {
            return true;
        }
        if ($value === 'false') {
            return false;
        }
        throw new ToolException(sprintf('"%s" must be true or false (a boolean, or the text "true" / "false").', $name));
    }
}
