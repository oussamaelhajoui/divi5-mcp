<?php
namespace Divi5Mcp\Site;

/**
 * Child theme functions.php / style.css edits: the closed file list, the edit operations, the PHP syntax check (in
 * process, no php binary), the style.css header check, a unified diff for the preview and the fatal-error markers of
 * the health check. Pure.
 */
final class ChildThemeRules
{
    const FILES = ['functions.php', 'style.css'];
    const MAX_BYTES = 524288;
    const DIFF_MAX_LINES = 400;
    /** Text WordPress or PHP prints when a page dies. */
    const FATAL_MARKERS = ['There has been a critical error on this website', 'Fatal error</b>:', 'Fatal error:', 'Parse error:', 'Uncaught Error', 'Uncaught Exception'];

    /** @throws \InvalidArgumentException */
    public static function file($file): string
    {
        if (!is_string($file) || !in_array($file, self::FILES, true)) {
            throw new \InvalidArgumentException('"file" must be "functions.php" or "style.css" (only these two files of the active child theme can be edited).');
        }
        return $file;
    }

    /**
     * Applies exactly one edit: content (whole file), append (added at the end on a new line) or replace {search,
     * replace} (search must occur exactly once).
     *
     * @param array<string, mixed> $args
     * @throws \InvalidArgumentException
     */
    public static function apply(string $current, array $args): string
    {
        $given = [];
        foreach (['content', 'append', 'replace'] as $k) {
            if (array_key_exists($k, $args) && $args[$k] !== null) {
                $given[] = $k;
            }
        }
        if (count($given) !== 1) {
            throw new \InvalidArgumentException('Pass exactly one of: content (the whole new file), append (text added at the end) or replace {search, replace}.');
        }
        $op = $given[0];
        if ($op === 'content') {
            if (!is_string($args['content'])) {
                throw new \InvalidArgumentException('"content" must be text.');
            }
            return str_replace("\r\n", "\n", $args['content']);
        }
        if ($op === 'append') {
            if (!is_string($args['append']) || trim($args['append']) === '') {
                throw new \InvalidArgumentException('"append" must be non-empty text.');
            }
            $add = str_replace("\r\n", "\n", $args['append']);
            $base = $current;
            if ($base !== '' && substr($base, -1) !== "\n") {
                $base .= "\n";
            }
            return $base . rtrim($add, "\n") . "\n";
        }
        $r = $args['replace'];
        $r = $r instanceof \stdClass ? (array) $r : $r;
        if (!is_array($r) || !isset($r['search'], $r['replace']) || !is_string($r['search']) || !is_string($r['replace']) || $r['search'] === '') {
            throw new \InvalidArgumentException('"replace" must be {search: "exact text in the file", replace: "new text"}.');
        }
        $search = str_replace("\r\n", "\n", $r['search']);
        $count = substr_count($current, $search);
        if ($count !== 1) {
            throw new \InvalidArgumentException(sprintf('"replace.search" occurs %d times in the file; it must occur exactly once. Read the file with get_child_theme_file and use a longer, unique piece.', $count));
        }
        return str_replace($search, str_replace("\r\n", "\n", $r['replace']), $current);
    }

    /**
     * Problems of a new functions.php, or null: must start with <?php, no BOM, no output outside PHP (inline HTML or
     * whitespace after a closing ?> breaks headers), and it must parse.
     */
    public static function phpProblem(string $code): ?string
    {
        if (strlen($code) > self::MAX_BYTES) {
            return sprintf('The file would be %d bytes; the limit is %d.', strlen($code), self::MAX_BYTES);
        }
        if (strncmp($code, "\xEF\xBB\xBF", 3) === 0) {
            return 'The file starts with a byte-order mark; that is output before any header and breaks the site. Remove it.';
        }
        if (strncmp($code, '<?php', 5) !== 0) {
            return 'functions.php must start with "<?php" (nothing before it, not even a blank line).';
        }
        try {
            $tokens = token_get_all($code, TOKEN_PARSE);
        } catch (\ParseError $e) {
            return sprintf('PHP syntax error on line %d: %s. Nothing was written.', $e->getLine(), $e->getMessage());
        } catch (\Throwable $e) {
            return 'The PHP code could not be parsed: ' . $e->getMessage();
        }
        foreach ($tokens as $t) {
            if (is_array($t) && $t[0] === T_INLINE_HTML) {
                $where = (int) $t[2];
                return sprintf('Line %d has text outside PHP (after a closing ?> or before <?php); it would be printed on every request and break redirects and headers. Remove the closing ?> at the end of the file.', $where);
            }
        }
        return null;
    }

    /**
     * Problems of a new style.css, or null: the header comment must stay at the top with Theme Name and the same
     * Template: as now (the parent theme), else WordPress no longer sees the child theme.
     */
    public static function cssProblem(string $css, string $parentTemplate): ?string
    {
        if (strlen($css) > self::MAX_BYTES) {
            return sprintf('The file would be %d bytes; the limit is %d.', strlen($css), self::MAX_BYTES);
        }
        if (strpos($css, '<?') !== false) {
            return 'style.css must not contain "<?".';
        }
        $header = self::header($css);
        if ($header === null) {
            return 'style.css must start with the theme header comment (/* Theme Name: ... Template: ... */); keep it at the top.';
        }
        if (!isset($header['theme name']) || $header['theme name'] === '') {
            return 'The theme header comment lost its "Theme Name:" line; keep it.';
        }
        $template = $header['template'] ?? '';
        if ($template !== $parentTemplate) {
            return sprintf('The theme header must keep "Template: %s" (the parent theme); found "%s". Without it the child theme breaks.', $parentTemplate, $template);
        }
        if (substr_count($css, '/*') < substr_count($css, '*/')) {
            return 'style.css has more "*/" than "/*"; a comment is broken.';
        }
        return null;
    }

    /** @return array<string, string>|null lowercase header name => value, from the first comment at the top */
    public static function header(string $css): ?array
    {
        $css = ltrim(str_replace("\xEF\xBB\xBF", '', $css));
        if (strncmp($css, '/*', 2) !== 0) {
            return null;
        }
        $end = strpos($css, '*/');
        if ($end === false) {
            return null;
        }
        $out = [];
        foreach (preg_split('/\R/', substr($css, 2, $end - 2)) ?: [] as $line) {
            if (preg_match('/^[\s*]*([A-Za-z][A-Za-z ]*?)\s*:\s*(.*?)\s*$/', $line, $m)) {
                $out[strtolower($m[1])] = $m[2];
            }
        }
        return $out;
    }

    /** True when a response body shows a PHP or WordPress fatal error. */
    public static function hasFatalMarker(string $body): bool
    {
        foreach (self::FATAL_MARKERS as $marker) {
            if (stripos($body, $marker) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * A unified diff (3 lines of context) of two texts, capped at DIFF_MAX_LINES lines.
     */
    public static function diff(string $old, string $new, string $name): string
    {
        if ($old === $new) {
            return '';
        }
        $a = $old === '' ? [] : explode("\n", rtrim($old, "\n"));
        $b = $new === '' ? [] : explode("\n", rtrim($new, "\n"));
        $prefix = 0;
        $max = min(count($a), count($b));
        while ($prefix < $max && $a[$prefix] === $b[$prefix]) {
            $prefix++;
        }
        $suffix = 0;
        while ($suffix < $max - $prefix && $a[count($a) - 1 - $suffix] === $b[count($b) - 1 - $suffix]) {
            $suffix++;
        }
        $midA = array_slice($a, $prefix, count($a) - $prefix - $suffix);
        $midB = array_slice($b, $prefix, count($b) - $prefix - $suffix);
        $ops = self::lineOps($midA, $midB);

        $ctxStart = max(0, $prefix - 3);
        $before = array_slice($a, $ctxStart, $prefix - $ctxStart);
        $afterCount = min(3, $suffix);
        $after = array_slice($a, count($a) - $suffix, $afterCount);
        $lines = [];
        foreach ($before as $l) {
            $lines[] = ' ' . $l;
        }
        foreach ($ops as $op) {
            $lines[] = $op;
        }
        foreach ($after as $l) {
            $lines[] = ' ' . $l;
        }
        $oldLen = count($before) + count($midA) + count($after);
        $newLen = count($before) + count($midB) + count($after);
        $head = "--- a/{$name}\n+++ b/{$name}\n" . sprintf('@@ -%d,%d +%d,%d @@', $oldLen ? $ctxStart + 1 : $ctxStart, $oldLen, $newLen ? $ctxStart + 1 : $ctxStart, $newLen) . "\n";
        if (count($lines) > self::DIFF_MAX_LINES) {
            $cut = count($lines) - self::DIFF_MAX_LINES;
            $lines = array_slice($lines, 0, self::DIFF_MAX_LINES);
            $lines[] = sprintf('... (%d more diff lines)', $cut);
        }
        return $head . implode("\n", $lines) . "\n";
    }

    /**
     * @param string[] $a
     * @param string[] $b
     * @return string[] "-line", "+line" or " line"
     */
    private static function lineOps(array $a, array $b): array
    {
        $n = count($a);
        $m = count($b);
        if ($n * $m > 1000000) {
            return array_merge(array_map(static function ($l) {
                return '-' . $l;
            }, $a), array_map(static function ($l) {
                return '+' . $l;
            }, $b));
        }
        $len = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $len[$i][$j] = $a[$i] === $b[$j] ? $len[$i + 1][$j + 1] + 1 : max($len[$i + 1][$j], $len[$i][$j + 1]);
            }
        }
        $out = [];
        $i = 0;
        $j = 0;
        while ($i < $n && $j < $m) {
            if ($a[$i] === $b[$j]) {
                $out[] = ' ' . $a[$i];
                $i++;
                $j++;
            } elseif ($len[$i + 1][$j] >= $len[$i][$j + 1]) {
                $out[] = '-' . $a[$i++];
            } else {
                $out[] = '+' . $b[$j++];
            }
        }
        while ($i < $n) {
            $out[] = '-' . $a[$i++];
        }
        while ($j < $m) {
            $out[] = '+' . $b[$j++];
        }
        return $out;
    }
}
