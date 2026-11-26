<?php
namespace Divi5Mcp\Source;

/** Line search (literal or a restricted regex) over the text of one file, and JSON pointer lookup. Pure. */
final class SourceSearch
{
    const PATTERN_MAX = 200;
    const TEXT_MAX = 300;
    const LINE_SCAN_MAX = 5000;
    const CONTEXT_MAX = 5;
    const POINTER_MAX_JSON = 12000;

    /**
     * Turns a query into a matcher: a PCRE pattern string (delimiter "~", case-insensitive), or null for a literal search.
     * A regex is limited to plain characters, character classes, anchors, escapes like \d \w \s \b, "|" and quantifiers on
     * a single atom; groups, lookarounds and back-references are refused, so it cannot backtrack catastrophically.
     *
     * @return string|null
     * @throws \InvalidArgumentException
     */
    public static function matcher(string $query, bool $regex): ?string
    {
        if ($query === '') {
            throw new \InvalidArgumentException('"query" is required: the text to search for.');
        }
        if (!$regex) {
            return null;
        }
        $problem = self::regexProblem($query);
        if ($problem !== null) {
            throw new \InvalidArgumentException($problem);
        }
        return '~' . str_replace('~', '\\~', $query) . '~i';
    }

    /** @return string|null why the pattern is not allowed */
    public static function regexProblem(string $pattern): ?string
    {
        if (strlen($pattern) > self::PATTERN_MAX) {
            return 'A regex may be at most ' . self::PATTERN_MAX . ' characters.';
        }
        if (preg_match('/[\r\n\x00]/', $pattern) === 1) {
            return 'A regex may not contain line breaks.';
        }
        if (strpbrk($pattern, '()') !== false) {
            return 'Groups, lookarounds and back-references are not allowed in a regex (use "|" for alternatives, and character classes like [a-z]).';
        }
        if (preg_match('/\\\\[1-9kgKGpPRX]/', $pattern) === 1) {
            return 'Back-references and these escapes are not allowed in a regex. Use plain characters, \\d \\w \\s \\b and character classes.';
        }
        if (preg_match('/(?<!\\\\)(?:[*+]|\{\d+(?:,\d*)?\})[*+{]/', $pattern) === 1 || preg_match('/^[*+?{]/', $pattern) === 1) {
            return 'Stacked or leading quantifiers are not allowed in a regex.';
        }
        if (preg_match_all('/\{(\d+)(?:,(\d*))?\}/', $pattern, $m, PREG_SET_ORDER) > 0) {
            foreach ($m as $q) {
                if ((int) $q[1] > 200 || (isset($q[2]) && $q[2] !== '' && (int) $q[2] > 200)) {
                    return 'Quantifier counts in a regex may be at most 200.';
                }
            }
        }
        if (@preg_match('~' . str_replace('~', '\\~', $pattern) . '~i', '') === false) {
            return 'The regex is not valid.';
        }
        return null;
    }

    /**
     * @param string|null $pattern from matcher(): null = literal
     * @return int|null the character offset of the first match in $line
     */
    public static function find(string $line, string $query, ?string $pattern): ?int
    {
        $failed = false;
        return self::findChecked($line, $query, $pattern, $failed);
    }

    /** Like find(), and sets $failed when the regex itself failed (error or backtrack limit), which is not "no match". */
    public static function findChecked(string $line, string $query, ?string $pattern, bool &$failed): ?int
    {
        if (strlen($line) > self::LINE_SCAN_MAX) {
            $line = substr($line, 0, self::LINE_SCAN_MAX);
        }
        if ($pattern === null) {
            $pos = stripos($line, $query);
            return $pos === false ? null : $pos;
        }
        $found = @preg_match($pattern, $line, $m, PREG_OFFSET_CAPTURE);
        if ($found === false) {
            $failed = true;
            return null;
        }
        return $found === 1 ? (int) $m[0][1] : null;
    }

    /**
     * @param string $content the text of one file
     * @param int $limit stop after this many matches
     * @param float|null $deadline microtime(true) after which the line loop stops
     * @param array<string, mixed> $state out: regex_failed (+ regex_error_code) when a regex failed, timed_out when the deadline passed
     * @return array<int, array{line: int, text: string, context: array<int, array{line: int, text: string}>}>
     */
    public static function inContent(string $content, string $query, ?string $pattern, int $context, int $limit, ?float $deadline = null, array &$state = []): array
    {
        $context = max(0, min(self::CONTEXT_MAX, $context));
        $lines = preg_split('/\r\n|\r|\n/', $content);
        $lines = is_array($lines) ? $lines : [];
        $out = [];
        foreach ($lines as $i => $line) {
            if (count($out) >= $limit) {
                break;
            }
            if ($deadline !== null && microtime(true) > $deadline) {
                $state['timed_out'] = true;
                break;
            }
            $failed = false;
            $offset = self::findChecked($line, $query, $pattern, $failed);
            if ($failed) {
                $state['regex_failed'] = true;
                $state['regex_error_code'] = preg_last_error();
                break;
            }
            if ($offset === null) {
                continue;
            }
            $ctx = [];
            for ($j = max(0, $i - $context); $j <= min(count($lines) - 1, $i + $context); $j++) {
                if ($j !== $i) {
                    $ctx[] = ['line' => $j + 1, 'text' => self::clip($lines[$j], 0)];
                }
            }
            $out[] = ['line' => $i + 1, 'text' => self::clip($line, $offset), 'context' => $ctx];
        }
        return $out;
    }

    /** At most TEXT_MAX characters of the line, around the match when the line is longer. */
    public static function clip(string $line, int $offset, int $max = self::TEXT_MAX): string
    {
        $line = trim($line);
        if (strlen($line) <= $max) {
            return $line;
        }
        $start = max(0, min($offset - 60, strlen($line) - $max));
        $piece = substr($line, $start, $max);
        return ($start > 0 ? '...' : '') . rtrim(self::utf8($piece)) . ($start + $max < strlen($line) ? '...' : '');
    }

    /** Drops a UTF-8 sequence cut in half at either end of $text. */
    private static function utf8(string $text): string
    {
        $clean = @iconv('UTF-8', 'UTF-8//IGNORE', $text);
        return is_string($clean) ? $clean : $text;
    }

    /**
     * Resolves an RFC 6901 JSON pointer ("/attributes/module/settings", "" = the whole document).
     *
     * @param mixed $data decoded JSON (objects or arrays)
     * @return array{found: bool, value: mixed, valid_keys: string[]} valid_keys: the keys at the deepest node that exists
     */
    public static function pointer($data, string $pointer): array
    {
        if ($pointer === '' || $pointer === '/') {
            return ['found' => true, 'value' => $data, 'valid_keys' => []];
        }
        if ($pointer[0] !== '/') {
            throw new \InvalidArgumentException('"json_pointer" must start with "/", for example /attributes/module/settings/decoration/animation.');
        }
        $cur = $data;
        foreach (array_slice(explode('/', $pointer), 1) as $raw) {
            $key = str_replace(['~1', '~0'], ['/', '~'], $raw);
            $items = is_object($cur) ? get_object_vars($cur) : (is_array($cur) ? $cur : null);
            if ($items !== null && array_key_exists($key, $items)) {
                $cur = $items[$key];
                continue;
            }
            $keys = $items !== null ? array_slice(array_map('strval', array_keys($items)), 0, 40) : [];
            return ['found' => false, 'value' => null, 'valid_keys' => $keys];
        }
        return ['found' => true, 'value' => $cur, 'valid_keys' => []];
    }

    /**
     * @param mixed $value
     * @return array{value: mixed, clipped: bool, full_length: int}
     */
    public static function clipJson($value): array
    {
        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $json = is_string($json) ? $json : '';
        if (strlen($json) <= self::POINTER_MAX_JSON) {
            return ['value' => $value === [] ? new \stdClass() : $value, 'clipped' => false, 'full_length' => strlen($json)];
        }
        return ['value' => ['truncated_json' => substr($json, 0, self::POINTER_MAX_JSON)], 'clipped' => true, 'full_length' => strlen($json)];
    }
}
