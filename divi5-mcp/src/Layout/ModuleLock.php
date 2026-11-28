<?php
namespace Divi5Mcp\Layout;

/**
 * Divi's element lock. The Visual Builder stores it on the block itself, next to the elements:
 * {"locked": {"desktop": {"value": "on"}}} (LOCK_MODULE sets "on", UNLOCK_MODULE sets "off"), and treats a module as
 * locked when it or one of its ancestors is. Pure.
 */
final class ModuleLock
{
    const ON = 'on';
    const OFF = 'off';

    public static function isLocked(Node $node): bool
    {
        $attrs = $node->attrs;
        return $attrs !== null
            && isset($attrs->locked) && $attrs->locked instanceof \stdClass
            && isset($attrs->locked->desktop) && $attrs->locked->desktop instanceof \stdClass
            && isset($attrs->locked->desktop->value) && $attrs->locked->desktop->value === self::ON;
    }

    /** The merge patch that locks or unlocks a module. */
    public static function patch(bool $locked): array
    {
        return ['locked' => ['desktop' => ['value' => $locked ? self::ON : self::OFF]]];
    }

    /**
     * The path of the locked node that covers $path: the node itself or its closest locked ancestor.
     *
     * @param Node[] $roots block roots of the layout
     */
    public static function lockedOnPath(array $roots, string $path): ?string
    {
        $found = null;
        $list = $roots;
        $walked = [];
        foreach (explode('.', $path) as $segment) {
            $index = (int) $segment;
            if (!ctype_digit($segment) || !isset($list[$index])) {
                return $found;
            }
            $walked[] = $segment;
            if (self::isLocked($list[$index])) {
                $found = implode('.', $walked);
            }
            $list = $list[$index]->children;
        }
        return $found;
    }

    /**
     * Paths of the locked modules below $path (the node itself is not included).
     *
     * @param Node[] $roots
     * @return string[]
     */
    public static function lockedBelow(array $roots, string $path): array
    {
        $list = $roots;
        $node = null;
        foreach (explode('.', $path) as $segment) {
            $index = (int) $segment;
            if (!ctype_digit($segment) || !isset($list[$index])) {
                return [];
            }
            $node = $list[$index];
            $list = $node->children;
        }
        $found = [];
        if ($node !== null) {
            self::collect($node, $path, $found);
        }
        return $found;
    }

    /** @param string[] $found */
    private static function collect(Node $node, string $path, array &$found): void
    {
        foreach ($node->children as $i => $child) {
            $childPath = $path . '.' . $i;
            if (self::isLocked($child)) {
                $found[] = $childPath;
            }
            self::collect($child, $childPath, $found);
        }
    }

    /**
     * Every locked module of a layout.
     *
     * @param Node[] $roots
     * @return string[] paths
     */
    public static function lockedPaths(array $roots): array
    {
        $found = [];
        foreach ($roots as $i => $node) {
            if (self::isLocked($node)) {
                $found[] = (string) $i;
            }
            self::collect($node, (string) $i, $found);
        }
        return $found;
    }

    /** The sentence a writing tool answers with when a lock stands in the way. */
    public static function refusal(string $action, string $path, string $lockedPath): string
    {
        $where = $lockedPath === $path
            ? sprintf('The module at "%s" is locked in Divi', $path)
            : sprintf('The module at "%s" is covered by the locked module at "%s"', $path, $lockedPath);
        return sprintf('%s, so it was not %s. Someone locked it in the Visual Builder to protect it from changes. Ask the user first; then call unlock_module, or repeat this call with force: true. Nothing was saved.', $where, $action);
    }
}
