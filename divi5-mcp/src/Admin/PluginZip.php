<?php
namespace Divi5Mcp\Admin;

use Divi5Mcp\Mcp\ToolException;

/**
 * Validation of a zip that should contain a new version of this plugin (update_self). Pure PHP (ZipArchive), no
 * WordPress. Nothing is extracted here.
 */
final class PluginZip
{
    const TOP = 'divi5-mcp';
    const MAIN = 'divi5-mcp/divi5-mcp.php';
    const MAX_ZIP_BYTES = 20971520; // 20 MB
    const MAX_FILES = 2000;
    const MAX_UNCOMPRESSED = 62914560; // 60 MB
    const EXTENSIONS = ['php', 'md', 'txt', 'json', 'css', 'js', 'svg', 'png', 'jpg', 'webp', 'pot', 'po', 'mo'];

    /**
     * Rules for one entry name; returns the normalised path or throws.
     */
    public static function entryPath(string $name): string
    {
        if ($name === '' || strpos($name, "\0") !== false) {
            throw new ToolException('The zip contains an entry with an empty or invalid name.');
        }
        $path = str_replace('\\', '/', $name);
        if ($path[0] === '/' || preg_match('#^[A-Za-z]:#', $path) === 1) {
            throw new ToolException(sprintf('The zip contains an absolute path (%s); refused.', self::show($name)));
        }
        $segments = explode('/', rtrim($path, '/'));
        foreach ($segments as $segment) {
            if ($segment === '..' || $segment === '.' || $segment === '') {
                throw new ToolException(sprintf('The zip contains a path with "..", "." or an empty folder name (%s); refused (path traversal).', self::show($name)));
            }
        }
        if ($segments[0] !== self::TOP) {
            throw new ToolException(sprintf('Every entry must be inside the single top-level folder "%s/"; found %s.', self::TOP, self::show($name)));
        }
        return $path;
    }

    /** Extension rule for a file entry (not for folders). */
    public static function allowedFile(string $path): bool
    {
        $base = basename($path);
        $dot = strrpos($base, '.');
        if ($dot === false || $dot === 0) {
            return false;
        }
        return in_array(strtolower(substr($base, $dot + 1)), self::EXTENSIONS, true);
    }

    /** Header fields from the first 8 KB of a plugin main file, as WordPress reads them. */
    public static function header(string $code): array
    {
        $code = substr($code, 0, 8192);
        $out = [];
        foreach (['name' => 'Plugin Name', 'version' => 'Version'] as $key => $label) {
            if (preg_match('/^(?:[ \t]*<\?php)?[ \t\/*#@]*' . preg_quote($label, '/') . ':(.*)$/mi', $code, $m) === 1) {
                $out[$key] = trim((string) preg_replace('/\s*(?:\*\/|\?>).*/', '', $m[1]));
            } else {
                $out[$key] = '';
            }
        }
        return $out;
    }

    /**
     * Version rule: a downgrade needs allow_downgrade.
     */
    public static function versionCheck(string $current, string $new, bool $allowDowngrade): void
    {
        if (preg_match('/^\d+(\.\d+){0,3}([-.+][0-9A-Za-z.-]+)?$/', $new) !== 1) {
            throw new ToolException(sprintf('The plugin header of the zip has no valid Version (found %s).', self::show($new)));
        }
        if (version_compare($new, $current, '<') && !$allowDowngrade) {
            throw new ToolException(sprintf('The zip contains version %s, older than the installed %s. Pass allow_downgrade: true only when the user wants to go back to an older version.', $new, $current));
        }
    }

    /**
     * Inspects a zip file against every rule.
     *
     * @param array<int, array{name: string, size: int, mode: int}>|null $entriesOverride for tests: entries instead of reading them
     * @return array{files: int, bytes_uncompressed: int, top_level: string[], name: string, version: string, sha256: string}
     */
    public static function inspect(string $zipPath, string $pluginName, string $currentVersion, bool $allowDowngrade): array
    {
        if (!class_exists('ZipArchive')) {
            throw new ToolException('The PHP zip extension (ZipArchive) is not available on this server, so a zip cannot be checked; refused.');
        }
        if (!is_file($zipPath)) {
            throw new ToolException('The uploaded zip is gone (it may have been used or cleaned up). Upload it again with get_upload_link {"purpose": "plugin_update"}.');
        }
        $size = (int) filesize($zipPath);
        if ($size <= 0 || $size > self::MAX_ZIP_BYTES) {
            throw new ToolException(sprintf('The zip is %d bytes; it must be between 1 byte and 20 MB.', $size));
        }
        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new ToolException('The file is not a readable zip archive.');
        }
        try {
            $count = (int) $zip->numFiles;
            if ($count < 1 || $count > self::MAX_FILES) {
                throw new ToolException(sprintf('The zip has %d entries; at most %d are allowed.', $count, self::MAX_FILES));
            }
            $entries = [];
            for ($i = 0; $i < $count; $i++) {
                $stat = $zip->statIndex($i);
                if (!is_array($stat)) {
                    throw new ToolException('An entry of the zip cannot be read.');
                }
                $opsys = 0;
                $attr = 0;
                $zip->getExternalAttributesIndex($i, $opsys, $attr);
                $entries[] = ['name' => (string) $stat['name'], 'size' => (int) $stat['size'], 'mode' => ($opsys === \ZipArchive::OPSYS_UNIX) ? (($attr >> 16) & 0xFFFF) : 0];
            }
            $report = self::checkEntries($entries);
            $main = $zip->getFromName(self::MAIN);
        } finally {
            $zip->close();
        }
        if (!is_string($main) || $main === '') {
            throw new ToolException(sprintf('The zip has no %s.', self::MAIN));
        }
        $header = self::header($main);
        if ($header['name'] !== $pluginName) {
            throw new ToolException(sprintf('The main file\'s Plugin Name is %s, not "%s"; this zip is not this plugin.', self::show($header['name']), $pluginName));
        }
        self::versionCheck($currentVersion, $header['version'], $allowDowngrade);
        return $report + ['name' => $header['name'], 'version' => $header['version'], 'sha256' => (string) hash_file('sha256', $zipPath)];
    }

    /**
     * Rules over the entry list: paths, symlinks, extensions, counts and the zip-bomb limit.
     *
     * @param array<int, array{name: string, size: int, mode: int}> $entries
     * @return array{files: int, bytes_uncompressed: int, top_level: string[]}
     */
    public static function checkEntries(array $entries): array
    {
        if (count($entries) > self::MAX_FILES) {
            throw new ToolException(sprintf('The zip has %d entries; at most %d are allowed.', count($entries), self::MAX_FILES));
        }
        $total = 0;
        $files = 0;
        $top = [];
        $seen = [];
        foreach ($entries as $entry) {
            $path = self::entryPath($entry['name']);
            if ((($entry['mode'] ?? 0) & 0170000) === 0120000) {
                throw new ToolException(sprintf('The zip contains a symbolic link (%s); refused.', self::show($entry['name'])));
            }
            $isDir = substr($path, -1) === '/';
            $key = strtolower(rtrim($path, '/'));
            if (isset($seen[$key])) {
                throw new ToolException(sprintf('The zip contains %s twice.', self::show($entry['name'])));
            }
            $seen[$key] = true;
            $parts = explode('/', rtrim($path, '/'));
            if (count($parts) === 1 && !$isDir) {
                throw new ToolException('"divi5-mcp" must be a folder, not a file.');
            }
            if (count($parts) >= 2) {
                $top[$parts[1] . (count($parts) > 2 || $isDir ? '/' : '')] = true;
            }
            if ($isDir) {
                continue;
            }
            if (!self::allowedFile($path)) {
                throw new ToolException(sprintf('The zip contains %s; only these file types are allowed: %s.', self::show($entry['name']), implode(', ', self::EXTENSIONS)));
            }
            $files++;
            $total += max(0, (int) $entry['size']);
            if ($total > self::MAX_UNCOMPRESSED) {
                throw new ToolException('The zip unpacks to more than 60 MB; refused (zip-bomb guard).');
            }
        }
        if (!isset($seen[strtolower(self::MAIN)])) {
            throw new ToolException(sprintf('The zip has no %s.', self::MAIN));
        }
        $topLevel = array_keys($top);
        sort($topLevel, SORT_STRING);
        return ['files' => $files, 'bytes_uncompressed' => $total, 'top_level' => $topLevel];
    }

    private static function show(string $value): string
    {
        $clean = (string) preg_replace('/[^\x20-\x7E]/', '?', $value);
        return '"' . (strlen($clean) > 120 ? substr($clean, 0, 120) . '...' : $clean) . '"';
    }
}
