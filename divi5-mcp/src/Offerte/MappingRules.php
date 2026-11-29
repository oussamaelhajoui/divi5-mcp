<?php
namespace Divi5Mcp\Offerte;

/**
 * The "own parameters" text of Offerte Wizard tracking (setting tracking_mapping): one line per parameter,
 * name = source or name = "fixed text" (pure). Whether a line is valid is decided by the installed plugin's own
 * parser, passed in as a callable; this class only splits the text and says why a refused line is wrong.
 */
final class MappingRules
{
    const SYNTAX = 'One line per parameter: name = source, or name = "fixed text". name: letters, digits and "_", not starting with a digit, at most 40 characters. "fixed text": 1 to 80 characters without ", <, > or backslash. source: one of the names under tracking_sources.';
    /** The plugin's limit in 1.10.1; the installed plugin's own value is passed in. */
    const MAX_LINES = 20;

    /** @return string[] the non-empty lines, trimmed */
    public static function lines(string $text): array
    {
        $out = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '') {
                $out[] = $line;
            }
        }
        return $out;
    }

    /**
     * @param callable $accepts fn(string $line): bool, the plugin's own parser applied to one line
     * @param string[] $sources the source names the plugin accepts
     * @return array{lines: int, errors: array<int, array{line: int, text: string, problem: string}>, duplicates: string[]}
     */
    public static function check(string $text, callable $accepts, array $sources, int $maxLines = self::MAX_LINES): array
    {
        $errors = [];
        $seen = [];
        $duplicates = [];
        $lines = self::lines($text);
        foreach ($lines as $i => $line) {
            if (!$accepts($line)) {
                $errors[] = ['line' => $i + 1, 'text' => self::clip($line), 'problem' => self::why($line, $sources)];
                continue;
            }
            $name = trim((string) strstr($line, '=', true));
            if (isset($seen[$name])) {
                $duplicates[] = $name;
            }
            $seen[$name] = true;
        }
        if (count($lines) > $maxLines) {
            $errors[] = ['line' => $maxLines + 1, 'text' => self::clip($lines[$maxLines]), 'problem' => sprintf('%d lines; the plugin keeps at most %d and drops the rest.', count($lines), $maxLines)];
        }
        return ['lines' => count($lines), 'errors' => $errors, 'duplicates' => array_values(array_unique($duplicates))];
    }

    /** Why a line is not a valid mapping line, in words. @param string[] $sources */
    public static function why(string $line, array $sources): string
    {
        if (strpos($line, '=') === false) {
            return 'no "=": write name = source or name = "fixed text".';
        }
        $name = trim((string) strstr($line, '=', true));
        $value = trim(substr((string) strstr($line, '='), 1));
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,39}$/D', $name)) {
            return 'the parameter name "' . self::clip($name) . '" is not valid: letters, digits and "_", not starting with a digit, at most 40 characters.';
        }
        if ($value === '') {
            return 'nothing after "=".';
        }
        if ($value[0] === '"') {
            return 'the fixed text is not valid: 1 to 80 characters between double quotes, without ", <, > or backslash.';
        }
        if (!in_array($value, $sources, true)) {
            return '"' . self::clip($value) . '" is not a source. Sources: ' . implode(', ', $sources) . '. A fixed text goes between double quotes.';
        }
        return 'the plugin does not accept this line.';
    }

    private static function clip(string $text): string
    {
        return strlen($text) > 80 ? substr($text, 0, 80) . '...' : $text;
    }

    /**
     * The sources for the read answer.
     *
     * @param array<string, array{0: string, 1: bool}> $sources the plugin's TrackingPayload::SOURCES (name => [description, personal data?])
     * @return array<string, array{description: string, personal_data: bool}>
     */
    public static function sources(array $sources): array
    {
        $out = [];
        foreach ($sources as $name => $def) {
            $out[(string) $name] = ['description' => (string) ($def[0] ?? ''), 'personal_data' => !empty($def[1])];
        }
        return $out;
    }
}
