<?php
namespace Divi5Mcp\Variables;

use Divi5Mcp\Design\DesignValues;

/**
 * Strict, pure checks for the values of Divi design variables. Numbers are one CSS length or a clamp()/calc()/min()/max()
 * expression over lengths, plain numbers, var(--gvid-...) references and + - * /; nothing else (no url(), no other
 * functions, no semicolons or braces).
 */
final class ValueGrammar
{
    const MAX_NUMBER = 120;
    const UNITS = ['px', 'rem', 'em', '%', 'vw', 'vh', 'vmin', 'vmax'];
    const FUNCTIONS = ['clamp', 'calc', 'min', 'max', 'var'];

    /** A number variable value: "16px", "1.5rem", "0", or clamp()/calc()/min()/max() of those. */
    public static function isNumber(string $value): bool
    {
        $value = trim($value);
        if ($value === '' || strlen($value) > self::MAX_NUMBER) {
            return false;
        }
        if (stripos($value, 'url(') !== false || preg_match('/[;{}<>"\'\\\\]/', $value) === 1) {
            return false;
        }
        $tokens = self::tokens($value);
        if ($tokens === null) {
            return false;
        }
        $pos = 0;
        $ok = self::expression($tokens, $pos, 0);
        return $ok && $pos === count($tokens);
    }

    /**
     * @return array<int, array{0: string, 1: string}>|null [kind, text]; kinds: num, fn, var, op, (, ), comma
     */
    private static function tokens(string $value): ?array
    {
        $out = [];
        $depth = 0;
        $len = strlen($value);
        $i = 0;
        while ($i < $len) {
            $rest = substr($value, $i);
            if (preg_match('/^\s+/', $rest, $m) === 1) {
                $i += strlen($m[0]);
                continue;
            }
            if (preg_match('/^var\(\s*--gvid-[a-z0-9-]+\s*\)/', $rest, $m) === 1) {
                $out[] = ['var', $m[0]];
                $i += strlen($m[0]);
                continue;
            }
            if (preg_match('/^(clamp|calc|min|max)\(/i', $rest, $m) === 1) {
                $out[] = ['fn', strtolower($m[1])];
                $depth++;
                $i += strlen($m[0]);
                continue;
            }
            if (preg_match('/^-?(?:\d{1,5}(?:\.\d{1,4})?|\.\d{1,4})(px|rem|em|%|vw|vh|vmin|vmax)?/', $rest, $m) === 1) {
                $out[] = ['num', $m[0]];
                $i += strlen($m[0]);
                continue;
            }
            $c = $value[$i];
            if ($c === '(') {
                $out[] = ['(', $c];
                $depth++;
            } elseif ($c === ')') {
                $depth--;
                if ($depth < 0) {
                    return null;
                }
                $out[] = [')', $c];
            } elseif ($c === ',') {
                $out[] = ['comma', $c];
            } elseif (in_array($c, ['+', '-', '*', '/'], true)) {
                $out[] = ['op', $c];
            } else {
                return null;
            }
            $i++;
        }
        return $depth === 0 ? $out : null;
    }

    /** expression := term (op term)* ; top level (depth 0) allows only one plain term, no operators. */
    private static function expression(array $t, int &$pos, int $depth): bool
    {
        if (!self::term($t, $pos)) {
            return false;
        }
        while ($pos < count($t) && $t[$pos][0] === 'op') {
            if ($depth === 0) {
                return false;
            }
            $pos++;
            if (!self::term($t, $pos)) {
                return false;
            }
        }
        return true;
    }

    private static function term(array $t, int &$pos): bool
    {
        if ($pos >= count($t)) {
            return false;
        }
        $kind = $t[$pos][0];
        if ($kind === 'num' || $kind === 'var') {
            $pos++;
            return true;
        }
        if ($kind === '(') {
            $pos++;
            if (!self::expression($t, $pos, 1) || $pos >= count($t) || $t[$pos][0] !== ')') {
                return false;
            }
            $pos++;
            return true;
        }
        if ($kind === 'fn') {
            $fn = $t[$pos][1];
            $pos++;
            $args = 0;
            while (true) {
                if (!self::expression($t, $pos, 1)) {
                    return false;
                }
                $args++;
                if ($pos < count($t) && $t[$pos][0] === 'comma') {
                    $pos++;
                    continue;
                }
                break;
            }
            if ($pos >= count($t) || $t[$pos][0] !== ')') {
                return false;
            }
            $pos++;
            if ($fn === 'clamp') {
                return $args === 3;
            }
            if ($fn === 'calc') {
                return $args === 1;
            }
            return $args >= 1;
        }
        return false;
    }

    /** A font family name (as Divi loads Google Fonts by family name). */
    public static function isFont(string $value): bool
    {
        return DesignValues::isFontName($value);
    }

    /**
     * An image or link variable: a path on this site ("/..."), or an http(s) URL. Only same-site URLs are reported
     * as such; any other http(s) host is accepted too but flagged by isSameSite().
     */
    public static function isUrl(string $value): bool
    {
        $value = trim($value);
        // Divi prints image variables unquoted inside url(...) in :root{}: only characters that cannot end that
        // context (no parentheses, commas, semicolons, braces, quotes, backslashes or whitespace).
        if ($value === '' || strlen($value) > 2000 || preg_match('~^[A-Za-z0-9._\~:/?#@!$&*+=%-]+$~D', $value) !== 1) {
            return false;
        }
        if (strpos($value, '/*') !== false || strpos($value, '*/') !== false) {
            return false;
        }
        if (preg_match('~^/(?!/)~', $value) === 1) {
            return true;
        }
        return preg_match('~^https?://[a-z0-9.-]+(?::\d{1,5})?(?:[/?#].*)?$~i', $value) === 1;
    }

    public static function isSameSite(string $value, string $siteHost): bool
    {
        $value = trim($value);
        if (preg_match('~^/(?!/)~', $value) === 1) {
            return true;
        }
        if (preg_match('~^https?://([a-z0-9.-]+)~i', $value, $m) !== 1) {
            return false;
        }
        return $siteHost !== '' && strtolower($m[1]) === strtolower($siteHost);
    }

    /** A free-text string variable: no tags, at most 500 characters. */
    public static function isString(string $value): bool
    {
        $length = function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
        return $length >= 1 && $length <= 500 && strip_tags($value) === $value && strpos($value, '$variable(') === false
            && strpbrk($value, '<}') === false;
    }

    public static function isLabel(string $value): bool
    {
        $value = trim($value);
        $length = function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
        return $length >= 1 && $length <= 80 && strip_tags($value) === $value && preg_match('/[\x00-\x1f]/', $value) !== 1;
    }
}
