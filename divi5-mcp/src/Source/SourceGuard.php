<?php
namespace Divi5Mcp\Source;

/**
 * The path rules of the Divi source tools. Pure (no filesystem access except where a real path is passed in):
 * a requested file is always a relative path inside a root, with an allowed extension, and a resolved path must
 * lie inside the resolved root.
 */
final class SourceGuard
{
    const EXTENSIONS = ['php', 'json'];
    const MAX_FILE_BYTES = 1500000;
    const SKIP_DIRS = ['node_modules', 'vendor', '.git', '.svn'];

    /**
     * Cleans a path the client asked for.
     *
     * @return string relative path with "/" separators and no empty or "." segments
     * @throws \InvalidArgumentException when it could point outside a root or is not an allowed file type
     */
    public static function relative(string $path): string
    {
        if ($path === '' || trim($path) === '') {
            throw new \InvalidArgumentException('"file" is required: a path relative to the Divi root, as returned by search_divi_source.');
        }
        if (strpos($path, "\0") !== false || preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
            throw new \InvalidArgumentException('The path contains control characters.');
        }
        $path = str_replace('\\', '/', trim($path));
        if ($path[0] === '/' || preg_match('~^[A-Za-z]:~', $path) === 1) {
            throw new \InvalidArgumentException('Absolute paths are not allowed: give the path relative to the Divi root, as returned by search_divi_source.');
        }
        if (strpos($path, ':') !== false || strpos($path, '~') === 0) {
            throw new \InvalidArgumentException('Stream wrappers, drive letters and "~" are not allowed in the path.');
        }
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '..') {
                throw new \InvalidArgumentException('".." is not allowed in the path: it must stay inside the Divi root.');
            }
            if ($part === '' || $part === '.') {
                continue;
            }
            $parts[] = $part;
        }
        if (count($parts) === 0) {
            throw new \InvalidArgumentException('"file" is required: a path relative to the Divi root.');
        }
        foreach (array_slice($parts, 0, -1) as $dir) {
            if (in_array(strtolower($dir), self::SKIP_DIRS, true)) {
                throw new \InvalidArgumentException('Files under ' . $dir . ' are not available.');
            }
        }
        $clean = implode('/', $parts);
        if (!self::allowedExtension($clean)) {
            throw new \InvalidArgumentException('Only ' . implode(' and ', array_map(static function (string $e): string {
                return '.' . $e;
            }, self::EXTENSIONS)) . ' files can be read.');
        }
        return $clean;
    }

    public static function allowedExtension(string $path): bool
    {
        return in_array(strtolower((string) pathinfo($path, PATHINFO_EXTENSION)), self::EXTENSIONS, true);
    }

    /**
     * True when $realPath (already passed through realpath) is inside $realRoot (the same). The root itself is not a file.
     * A sibling with the root's name as a prefix ("/root-evil" against "/root") is outside.
     */
    public static function isInside(string $realRoot, string $realPath): bool
    {
        $root = rtrim(str_replace('\\', '/', $realRoot), '/');
        $path = str_replace('\\', '/', $realPath);
        if ($root === '' || $path === '') {
            return false;
        }
        return strncmp($path . '/', $root . '/', strlen($root) + 1) === 0 && $path !== $root;
    }

    /** Matches a glob ("*" any characters, "?" one character; case-insensitive) against a relative path. An empty glob matches. */
    public static function globMatches(string $glob, string $relative): bool
    {
        $glob = trim($glob);
        if ($glob === '') {
            return true;
        }
        $regex = '';
        foreach (str_split(str_replace('\\', '/', $glob)) as $char) {
            $regex .= $char === '*' ? '.*' : ($char === '?' ? '.' : preg_quote($char, '~'));
        }
        return preg_match('~^' . $regex . '$~i', $relative) === 1 || (strpos($glob, '/') === false && preg_match('~(^|/)' . $regex . '$~i', $relative) === 1);
    }

    public static function skipDirectory(string $name): bool
    {
        return in_array(strtolower($name), self::SKIP_DIRS, true);
    }
}
