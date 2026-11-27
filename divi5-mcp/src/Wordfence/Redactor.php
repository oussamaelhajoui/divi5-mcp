<?php
namespace Divi5Mcp\Wordfence;

/**
 * Takes personal data and secrets out of text that comes from Wordfence (scan messages, error texts) before it is
 * returned: e-mail addresses are masked, IP addresses, long keys and URL query strings are replaced, and absolute paths
 * are made relative to the WordPress folder. Pure: no WordPress functions.
 */
final class Redactor
{
    const MAX = 300;
    const IP = '[ip]';
    const KEY = '[key]';

    /** "owner@example.com" becomes "o***@e***.com"; anything that is not an address becomes "***". */
    public static function email(string $email): string
    {
        $email = trim($email);
        $at = strrpos($email, '@');
        if ($at === false || $at === 0 || $at === strlen($email) - 1) {
            return '***';
        }
        $domain = substr($email, $at + 1);
        $dot = strrpos($domain, '.');
        $tld = $dot === false || $dot === 0 ? '' : substr($domain, $dot);
        return substr($email, 0, 1) . '***@' . substr($domain, 0, 1) . '***' . $tld;
    }

    /**
     * @param mixed $list comma, semicolon or whitespace separated addresses, as Wordfence stores them
     * @return string[] masked addresses
     */
    public static function emails($list): array
    {
        $out = [];
        foreach (self::items($list) as $item) {
            $out[] = self::email($item);
        }
        return $out;
    }

    /** @param mixed $list comma, semicolon or whitespace separated values @return string[] */
    public static function items($list): array
    {
        if (!is_string($list)) {
            return [];
        }
        $parts = preg_split('/[\s,;]+/', $list);
        return array_values(array_filter(is_array($parts) ? $parts : [], static function ($part) {
            return $part !== '';
        }));
    }

    /** Number of entries in a list setting; the entries themselves are never returned. @param mixed $list */
    public static function count($list): int
    {
        return count(self::items($list));
    }

    /**
     * Plain text without tags, e-mail addresses, IP addresses, keys, URL query strings and the absolute site path.
     *
     * @param mixed $text
     */
    public static function text($text, string $root = '', int $max = self::MAX): string
    {
        if (!is_scalar($text)) {
            return '';
        }
        $text = (string) preg_replace('/<[^>]*>/', ' ', (string) $text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace('\\', '/', $text);
        $root = rtrim(str_replace('\\', '/', $root), '/');
        if ($root !== '') {
            $text = str_ireplace([$root . '/', $root], '', $text);
        }
        // user:password@ in URLs, then query strings (they carry keys and tokens)
        $text = (string) preg_replace('#(\b[a-z][a-z0-9+.\-]*://)[^/\s@]*@#i', '$1', $text);
        $text = (string) preg_replace('#(\b[a-z][a-z0-9+.\-]*://[^\s?\#"\'<>]*)\?[^\s"\'<>]*#i', '$1?[removed]', $text);
        $text = (string) preg_replace_callback('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', static function ($m) {
            return self::email($m[0]);
        }, $text);
        $text = str_replace(['[.]', '(.)', '[:]'], ['.', '.', ':'], $text);
        $text = (string) preg_replace_callback('/(?<![\w:.])(?:[0-9a-f]{0,4}:){2,7}(?:(?:\d{1,3}\.){3}\d{1,3}|[0-9a-f]{1,4})?(?![\w:])/i', static function ($m) {
            return filter_var($m[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? self::IP : $m[0];
        }, $text);
        $text = (string) preg_replace_callback('/(?<![\w.])(?:\d{1,3}\.){3}\d{1,3}(?!\w|\.\d)/', static function ($m) {
            return filter_var($m[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? self::IP : $m[0];
        }, $text);
        $text = (string) preg_replace('/(?<![0-9a-f])[0-9a-f]{32,}(?![0-9a-f])/i', self::KEY, $text);
        $text = (string) preg_replace('/(?<![A-Za-z0-9_+])[A-Za-z0-9_+]{48,}={0,2}/', self::KEY, $text);
        $text = trim((string) preg_replace('/\s+/', ' ', $text));
        if ($max > 0 && strlen($text) > $max) {
            $text = (function_exists('mb_substr') ? mb_substr($text, 0, $max, 'UTF-8') : substr($text, 0, $max)) . '...';
        }
        return $text;
    }

    /**
     * A file path relative to the WordPress folder. Paths outside it are reduced to the file name, so the server's
     * folder layout is not shown.
     *
     * @param mixed $path
     */
    public static function relativePath($path, string $root): ?string
    {
        if (!is_string($path) || trim($path) === '') {
            return null;
        }
        $path = (string) preg_replace('#/+#', '/', str_replace('\\', '/', trim($path)));
        $root = rtrim((string) preg_replace('#/+#', '/', str_replace('\\', '/', $root)), '/');
        if ($root !== '' && stripos($path, $root . '/') === 0) {
            $path = substr($path, strlen($root) + 1);
        } elseif ($path[0] === '/' || preg_match('#^[A-Za-z]:/#', $path) === 1) {
            return 'outside the WordPress folder: ' . basename($path);
        }
        while (strpos($path, './') === 0) {
            $path = substr($path, 2);
        }
        if ($path === '..' || strpos($path, '../') === 0 || strpos($path, '/../') !== false) {
            return 'outside the WordPress folder: ' . basename($path);
        }
        $path = ltrim($path, '/');
        return $path === '' ? null : $path;
    }
}
