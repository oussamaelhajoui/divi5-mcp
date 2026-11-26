<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Source\SourceGuard;
use Divi5Mcp\Source\SourceSearch;
use Divi5Mcp\Wp\DiviSource;

/** Read-only lookup in Divi's own code (module.json files, PHP classes) to discover attribute shapes instead of guessing. */
final class SourceTools extends AbstractToolProvider
{
    const NOTE = 'Divi is GPL software; use these to discover exact attribute shapes, default values and option names instead of guessing. Do not use on anything but Divi\'s own code.';

    public static function groups(): array
    {
        return ['inspect' => true];
    }

    public static function register(ToolRegistry $registry): void
    {
        $registry->register(new Tool(
            'search_divi_source',
            'Searches Divi\'s own code on this server (the Divi theme when it is the parent theme, and the Divi Builder plugin when active; only .php and .json files) for a text, and returns file, line, the matching line and context. ' . self::NOTE . ' Typical use: when get_attribute_reference has no example for a group, search a module.json for the group name (for example query "animation", file_glob "*module.json"), then read the file with read_divi_source. Limits: 4000 files or 4 seconds per search; files over 1.5 MB, node_modules and vendor are skipped. file_glob is matched against the path relative to the root, for example "*module.json" or "*GlobalData*". regex: true allows a simple regex (at most 200 characters, no groups).',
            [
                'query' => ['type' => 'string', 'description' => 'Text to find (case-insensitive).'],
                'file_glob' => ['type' => 'string', 'description' => 'Optional glob on the relative path, for example "*module.json".'],
                'max_results' => ['type' => 'integer', 'description' => '1-100, default 30.'],
                'context_lines' => ['type' => 'integer', 'description' => 'Lines of context around each match, 0-5, default 1.'],
                'regex' => ['type' => 'boolean', 'description' => 'Treat query as a simple regex (no groups or back-references, at most 200 characters).'],
            ],
            ['query'],
            'inspect',
            Tool::RISK_READ,
            'manage_options',
            [self::class, 'search']
        ));

        $registry->register(new Tool(
            'read_divi_source',
            'Reads part of one file of Divi\'s own code (path relative to the root, as returned by search_divi_source): up to 200 lines from start_line (each cut at 400 characters). For a .json file, json_pointer (for example "/attributes/module/settings/decoration/animation") returns just that subtree instead (clipped at 12000 characters). ' . self::NOTE,
            [
                'file' => ['type' => 'string', 'description' => 'Relative path of a .php or .json file, from search_divi_source.'],
                'start_line' => ['type' => 'integer', 'description' => 'First line, default 1.'],
                'lines' => ['type' => 'integer', 'description' => 'Number of lines, 1-200, default 120.'],
                'json_pointer' => ['type' => 'string', 'description' => '.json files only: an RFC 6901 pointer such as "/attributes/module/settings".'],
                'root' => ['type' => 'string', 'description' => 'Optional root label ("Divi theme" or "Divi Builder plugin") when both exist.'],
            ],
            ['file'],
            'inspect',
            Tool::RISK_READ,
            'manage_options',
            [self::class, 'read']
        ));
    }

    public static function search(array $args): array
    {
        $roots = DiviSource::requireRoots();
        $query = isset($args['query']) && is_string($args['query']) ? $args['query'] : '';
        $glob = isset($args['file_glob']) && is_string($args['file_glob']) ? $args['file_glob'] : '';
        $regex = isset($args['regex']) && $args['regex'] !== null && filter_var($args['regex'], FILTER_VALIDATE_BOOLEAN);
        $max = max(1, min(100, ContentTools::intArg($args, 'max_results', 30)));
        $context = max(0, min(SourceSearch::CONTEXT_MAX, ContentTools::intArg($args, 'context_lines', 1)));
        try {
            return DiviSource::search($roots, $query, $regex, $glob, $max, $context) + ['note' => self::NOTE];
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
    }

    public static function read(array $args): array
    {
        $roots = DiviSource::requireRoots();
        $file = isset($args['file']) && is_string($args['file']) ? $args['file'] : '';
        $label = isset($args['root']) && is_string($args['root']) ? $args['root'] : null;
        $found = DiviSource::resolve($roots, $file, $label);
        if ((int) @filesize($found['real']) > SourceGuard::MAX_FILE_BYTES) {
            throw new ToolException('That file is larger than 1.5 MB and is not available.');
        }
        $content = @file_get_contents($found['real']);
        if (!is_string($content)) {
            throw new ToolException('The file could not be read.');
        }
        $out = ['file' => $found['relative'], 'root_label' => $found['label']];

        $pointer = isset($args['json_pointer']) && is_string($args['json_pointer']) ? $args['json_pointer'] : null;
        if ($pointer !== null && $pointer !== '') {
            if (strtolower((string) pathinfo($found['relative'], PATHINFO_EXTENSION)) !== 'json') {
                throw new ToolException('"json_pointer" only works on .json files.');
            }
            $data = json_decode($content);
            if ($data === null && json_last_error() !== JSON_ERROR_NONE) {
                throw new ToolException('The file is not valid JSON, so json_pointer cannot be used; read it by lines instead.');
            }
            try {
                $hit = SourceSearch::pointer($data, $pointer);
            } catch (\InvalidArgumentException $e) {
                throw new ToolException($e->getMessage());
            }
            if (!$hit['found']) {
                throw new ToolException(sprintf('The json_pointer "%s" does not exist in %s.%s', $pointer, $found['relative'], count($hit['valid_keys']) > 0 ? ' Keys at the deepest existing level: ' . implode(', ', $hit['valid_keys']) . '.' : ''));
            }
            $clip = SourceSearch::clipJson($hit['value']);
            return $out + ['json_pointer' => $pointer, 'value' => $clip['value'], 'clipped' => $clip['clipped'], 'full_length' => $clip['full_length'], 'note' => self::NOTE];
        }

        $all = preg_split('/\r\n|\r|\n/', $content);
        $all = is_array($all) ? $all : [];
        $start = max(1, ContentTools::intArg($args, 'start_line', 1));
        $count = max(1, min(DiviSource::MAX_READ_LINES, ContentTools::intArg($args, 'lines', 120)));
        if ($start > count($all)) {
            throw new ToolException(sprintf('start_line %d is past the end of the file (%d lines).', $start, count($all)));
        }
        $lines = [];
        foreach (array_slice($all, $start - 1, $count, true) as $i => $text) {
            $lines[] = ['line' => $i + 1, 'text' => strlen($text) > DiviSource::LINE_MAX ? SourceSearch::clip($text, 0, DiviSource::LINE_MAX) : $text];
        }
        return $out + ['total_lines' => count($all), 'start_line' => $start, 'end_line' => $start + count($lines) - 1, 'lines' => $lines, 'note' => self::NOTE];
    }
}
