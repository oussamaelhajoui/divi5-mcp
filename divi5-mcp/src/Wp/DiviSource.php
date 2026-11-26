<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Source\SourceGuard;
use Divi5Mcp\Source\SourceSearch;

/**
 * Read-only access to Divi's own code on this server (the Divi theme and the Divi Builder plugin), so exact attribute
 * shapes and defaults can be looked up instead of guessed. Nothing outside the roots is ever read.
 */
final class DiviSource
{
    const MAX_FILES = 4000;
    const MAX_SECONDS = 4.0;
    const MAX_READ_LINES = 200;
    const LINE_MAX = 400;
    const FILTER = 'divi5_mcp_source_roots';

    /**
     * The roots, label => real path. By default the active PARENT theme when it is Divi, and the Divi Builder plugin
     * when it is active. The filter divi5_mcp_source_roots is TEST-ONLY (the integration suite points the roots at a
     * fixture): it is applied only when the constant DIVI5_MCP_TESTING is defined and true, and nothing in this plugin
     * uses it in production.
     *
     * @return array<string, string>
     */
    public static function roots(): array
    {
        $roots = [];
        try {
            if (strtolower((string) get_template()) === 'divi') {
                $roots['Divi theme'] = (string) get_template_directory();
            }
            $active = (array) get_option('active_plugins', []);
            if (in_array('divi-builder/divi-builder.php', $active, true) && defined('WP_PLUGIN_DIR')) {
                $roots['Divi Builder plugin'] = WP_PLUGIN_DIR . '/divi-builder';
            }
        } catch (\Throwable $e) {
            $roots = [];
        }
        // TEST-ONLY: ignored unless the integration stack defines DIVI5_MCP_TESTING, so another plugin cannot widen the roots.
        $filtered = defined('DIVI5_MCP_TESTING') && DIVI5_MCP_TESTING ? apply_filters(self::FILTER, $roots) : $roots;
        $out = [];
        foreach (is_array($filtered) ? $filtered : [] as $label => $path) {
            $real = is_string($path) ? realpath($path) : false;
            if (is_string($label) && $label !== '' && $real !== false && is_dir($real)) {
                $out[$label] = $real;
            }
        }
        return $out;
    }

    /** @throws ToolException when no root is available */
    public static function requireRoots(): array
    {
        $roots = self::roots();
        if (count($roots) === 0) {
            throw new ToolException('Divi\'s own code was not found on this server: the active parent theme is not Divi and the Divi Builder plugin is not active, so there is nothing to search.');
        }
        return $roots;
    }

    /**
     * @param array<string, string> $roots
     * @return array<string, mixed>
     */
    public static function search(array $roots, string $query, bool $regex, string $glob, int $maxResults, int $context): array
    {
        $pattern = SourceSearch::matcher($query, $regex);
        $started = microtime(true);
        $matches = [];
        $scanned = 0;
        $truncated = false;
        $stopped = null;
        $regexError = null;
        $oldLimit = ini_get('pcre.backtrack_limit');
        @ini_set('pcre.backtrack_limit', '100000');
        try {
            foreach ($roots as $label => $root) {
                foreach (self::files($root) as $path) {
                    if ($scanned >= self::MAX_FILES) {
                        $stopped = 'file limit (' . self::MAX_FILES . ' files)';
                        break 2;
                    }
                    if (microtime(true) - $started > self::MAX_SECONDS) {
                        $stopped = 'time limit (' . self::MAX_SECONDS . ' seconds)';
                        break 2;
                    }
                    $relative = ltrim(str_replace('\\', '/', substr($path, strlen($root))), '/');
                    if (!SourceGuard::globMatches($glob, $relative)) {
                        continue;
                    }
                    $real = realpath($path);
                    if ($real === false || !SourceGuard::isInside($root, $real) || (int) @filesize($real) > SourceGuard::MAX_FILE_BYTES) {
                        continue;
                    }
                    $scanned++;
                    $content = @file_get_contents($real);
                    if (!is_string($content)) {
                        continue;
                    }
                    $state = [];
                    $hits = SourceSearch::inContent($content, $query, $pattern, $context, $maxResults - count($matches) + 1, $started + self::MAX_SECONDS, $state);
                    foreach ($hits as $hit) {
                        if (count($matches) >= $maxResults) {
                            $truncated = true;
                            break 3;
                        }
                        $matches[] = ['file' => $relative, 'line' => $hit['line'], 'text' => $hit['text'], 'context' => $hit['context']] + (count($roots) > 1 ? ['root' => $label] : []);
                    }
                    if (!empty($state['regex_failed'])) {
                        $regexError = sprintf('The regular expression failed while searching %s (PCRE error %d, for example the backtracking limit), so the results are incomplete. Use a simpler regex or a literal query.', $relative, isset($state['regex_error_code']) ? (int) $state['regex_error_code'] : 0);
                        break 2;
                    }
                    if (!empty($state['timed_out'])) {
                        $stopped = 'time limit (' . self::MAX_SECONDS . ' seconds)';
                        break 2;
                    }
                }
            }
        } finally {
            @ini_set('pcre.backtrack_limit', (string) $oldLimit);
        }
        $out = [
            'root_label' => implode(', ', array_keys($roots)),
            'matches' => $matches,
            'truncated' => $truncated,
            'files_scanned' => $scanned,
            'elapsed_ms' => (int) round((microtime(true) - $started) * 1000),
        ];
        if ($regexError !== null) {
            $out['regex_error'] = $regexError;
            $out['truncated'] = true;
        }
        if ($stopped !== null) {
            $out['stopped_by'] = 'The search stopped at the ' . $stopped . '; narrow it with file_glob (for example "*module.json") to cover the files you need.';
            $out['truncated'] = true;
        } elseif ($truncated) {
            $out['note'] = 'More matches exist than max_results; narrow the query or file_glob.';
        }
        return $out;
    }

    /** @return \Generator<string> paths of the candidate files under a root (no symlinks, skipped directories left out) */
    private static function files(string $root): \Generator
    {
        $directory = new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS);
        $filter = new \RecursiveCallbackFilterIterator($directory, static function (\SplFileInfo $item): bool {
            if ($item->isLink()) {
                return false;
            }
            if ($item->isDir()) {
                return !SourceGuard::skipDirectory($item->getFilename());
            }
            return SourceGuard::allowedExtension($item->getFilename());
        });
        foreach (new \RecursiveIteratorIterator($filter) as $item) {
            if ($item instanceof \SplFileInfo && $item->isFile()) {
                yield $item->getPathname();
            }
        }
    }

    /**
     * @param array<string, string> $roots
     * @return array{root: string, label: string, real: string, relative: string}
     * @throws ToolException
     */
    public static function resolve(array $roots, string $file, ?string $rootLabel): array
    {
        try {
            $relative = SourceGuard::relative($file);
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
        foreach ($roots as $label => $root) {
            if ($rootLabel !== null && $rootLabel !== '' && strcasecmp($rootLabel, $label) !== 0) {
                continue;
            }
            $candidate = $root . '/' . $relative;
            $real = realpath($candidate);
            if ($real === false || !is_file($real)) {
                continue;
            }
            if (!SourceGuard::isInside($root, $real)) {
                throw new ToolException('That path resolves outside Divi\'s own code and is not available.');
            }
            return ['root' => $root, 'label' => $label, 'real' => $real, 'relative' => $relative];
        }
        throw new ToolException(sprintf('No file "%s" under %s. Use search_divi_source to find the path (relative to the root).', $relative, implode(' or ', array_keys($roots))));
    }
}
