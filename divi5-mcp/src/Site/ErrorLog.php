<?php
namespace Divi5Mcp\Site;

/**
 * PHP error log lines: parsing, redaction, filtering and grouping. Pure.
 *
 * A PHP log entry starts with "[22-Nov-2026 10:00:00 UTC] PHP Warning:  message in /path/file.php on line 12"; lines
 * that do not start with "[" (stack traces) belong to the entry above.
 */
final class ErrorLog
{
    const LEVELS = ['fatal', 'parse', 'warning', 'notice', 'deprecated', 'other'];
    const MAX_GROUPS = 200;
    const MAX_BYTES = 20480;
    const MAX_MESSAGE = 600;
    const MAX_TRACE_LINES = 6;

    public static function level(string $label): string
    {
        $l = strtolower($label);
        if (strpos($l, 'fatal') !== false || strpos($l, 'recoverable') !== false) {
            return 'fatal';
        }
        if (strpos($l, 'parse') !== false) {
            return 'parse';
        }
        if (strpos($l, 'warning') !== false) {
            return 'warning';
        }
        if (strpos($l, 'notice') !== false || strpos($l, 'strict') !== false) {
            return 'notice';
        }
        if (strpos($l, 'deprecated') !== false) {
            return 'deprecated';
        }
        return 'other';
    }

    /** PHP error number => level. */
    public static function levelOf(int $errno): string
    {
        switch ($errno) {
            case E_ERROR:
            case E_CORE_ERROR:
            case E_COMPILE_ERROR:
            case E_USER_ERROR:
            case E_RECOVERABLE_ERROR:
                return 'fatal';
            case E_PARSE:
                return 'parse';
            case E_WARNING:
            case E_CORE_WARNING:
            case E_COMPILE_WARNING:
            case E_USER_WARNING:
                return 'warning';
            case E_NOTICE:
            case E_USER_NOTICE:
                return 'notice';
            case E_DEPRECATED:
            case E_USER_DEPRECATED:
                return 'deprecated';
        }
        return 'other';
    }

    /**
     * @return array<int, array{time: ?int, level: string, message: string, file: string, line: int, trace: string[]}>
     */
    public static function parse(string $text): array
    {
        $entries = [];
        $current = null;
        foreach (preg_split('/\R/', $text) ?: [] as $raw) {
            if ($raw === '') {
                continue;
            }
            if (preg_match('/^\[([^\]]{6,40})\]\s?(.*)$/', $raw, $m) === 1) {
                if ($current !== null) {
                    $entries[] = $current;
                }
                $time = strtotime($m[1]);
                $body = $m[2];
                $level = 'other';
                if (preg_match('/^(?:PHP\s+)?((?:Fatal|Parse|Recoverable fatal|Catchable fatal)\s+error|Warning|Notice|Deprecated|Strict Standards|User (?:Error|Warning|Notice|Deprecated)):\s*(.*)$/i', $body, $lm) === 1) {
                    $level = self::level($lm[1]);
                    $body = $lm[2];
                }
                $file = '';
                $line = 0;
                if (preg_match('/^(.*?) in (\S+?\.php)(?: on line |:)(\d+)\s*$/s', $body, $fm) === 1) {
                    $body = $fm[1];
                    $file = $fm[2];
                    $line = (int) $fm[3];
                } elseif (preg_match('/ in (\/\S+?\.php):(\d+)/', $body, $fm) === 1) {
                    $file = $fm[1];
                    $line = (int) $fm[2];
                }
                $current = ['time' => $time === false ? null : $time, 'level' => $level, 'message' => trim($body), 'file' => $file, 'line' => $line, 'trace' => []];
            } elseif ($current !== null) {
                if (count($current['trace']) < self::MAX_TRACE_LINES) {
                    $current['trace'][] = trim($raw);
                }
            }
        }
        if ($current !== null) {
            $entries[] = $current;
        }
        return $entries;
    }

    /**
     * Removes what must not leave the server: absolute paths become relative to the WordPress root ($root) or are
     * reduced to ".../file", e-mail addresses, anything that looks like a key, token or password, long hex/base64
     * strings and URL query strings.
     */
    public static function redact(string $text, string $root): string
    {
        $root = rtrim(str_replace('\\', '/', $root), '/');
        // The SQL of "WordPress database error ... for query ... made by ...": values can be personal data and hashes.
        $text = (string) preg_replace('/\bfor query\s.*?(?=\smade by\s|$)/s', 'for query [query]', $text);
        // Password hashes (phpass, bcrypt, WordPress 6.8 bcrypt, argon2).
        $text = (string) preg_replace('/\$(?:P|H|wp|2[abxy]|argon2(?:i|d|id))\$[^\s\'",)]+/', '[hash]', $text);
        $text = str_replace('\\', '/', $text);
        if ($root !== '') {
            $text = str_replace($root . '/', '', $text);
            $text = str_replace($root, '.', $text);
        }
        // Other absolute paths: only the file name stays.
        $text = (string) preg_replace('#(?<![\w.:/])/(?:[\w.@~+-]+/)+([\w.@~+-]+)#', '.../$1', $text);
        $text = (string) preg_replace('#[A-Za-z]:/(?:[\w .@~+-]+/)+([\w.@~+-]+)#', '.../$1', $text);
        // Query strings of URLs.
        $text = (string) preg_replace('#((?:https?:)?//[^\s?\'"<>]+)\?[^\s\'"<>]*#i', '$1?[query]', $text);
        // E-mail addresses.
        $text = (string) preg_replace('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', '[email]', $text);
        // key=value / key: value pairs whose name says secret.
        $text = (string) preg_replace('/\b([\w-]*(?:pass(?:word|wd)?|pwd|secret|token|api[_-]?key|apikey|auth(?:orization)?|key|salt|nonce|cookie|session)[\w-]*)(["\']?\s*(?:=>|=|:)\s*)(["\']?)[^\s"\',;)&]+/i', '$1$2$3[redacted]', $text);
        // Bearer / Basic credentials.
        $text = (string) preg_replace('/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]{8,}/i', '$1 [redacted]', $text);
        // Long opaque strings (hashes, keys, JWTs).
        $text = (string) preg_replace('/\b[A-Fa-f0-9]{32,}\b/', '[redacted]', $text);
        $text = (string) preg_replace('/\b(?=[A-Za-z0-9_\-+\/=.]*\d)(?=[A-Za-z0-9_\-+\/=.]*[A-Za-z])[A-Za-z0-9_\-+\/=.]{40,}\b/', '[redacted]', $text);
        return $text;
    }

    /**
     * @param array<int, array<string, mixed>> $entries
     * @param array{since?: ?int, levels?: string[], contains?: string, path?: string} $filter path: a fragment such as
     *        "/plugins/slug/" or "/themes/slug/" that the file or the message must contain
     * @param string|null $root the WordPress root: "contains" then matches the REDACTED text only, so a filter cannot be
     *        used to guess a redacted secret character by character
     * @return array<int, array<string, mixed>>
     */
    public static function filter(array $entries, array $filter, ?string $root = null): array
    {
        $out = [];
        foreach ($entries as $e) {
            if (!empty($filter['since']) && ($e['time'] === null || $e['time'] < $filter['since'])) {
                continue;
            }
            if (!empty($filter['levels']) && !in_array($e['level'], $filter['levels'], true)) {
                continue;
            }
            $hay = $e['message'] . ' ' . $e['file'] . ' ' . implode(' ', $e['trace']);
            $visible = $root === null ? $hay : self::redact((string) $e['message'], $root) . ' ' . self::redact((string) $e['file'], $root) . ' ' . self::redact(implode(' ', $e['trace']), $root);
            if (!empty($filter['contains']) && stripos($visible, (string) $filter['contains']) === false) {
                continue;
            }
            if (!empty($filter['path']) && stripos(str_replace('\\', '/', $hay), (string) $filter['path']) === false) {
                continue;
            }
            $out[] = $e;
        }
        return $out;
    }

    /**
     * Identical messages (level + redacted message + file + line) grouped with a count, newest first, capped at
     * MAX_GROUPS groups and MAX_BYTES of JSON.
     *
     * @param array<int, array<string, mixed>> $entries
     * @return array{groups: array<int, array<string, mixed>>, truncated: bool}
     */
    public static function group(array $entries, string $root): array
    {
        $groups = [];
        foreach ($entries as $i => $e) {
            $message = self::clip(self::redact($e['message'], $root), self::MAX_MESSAGE);
            $file = $e['file'] !== '' ? self::redact($e['file'], $root) : '';
            $key = $e['level'] . '|' . $message . '|' . $file . '|' . $e['line'];
            if (!isset($groups[$key])) {
                $groups[$key] = ['level' => $e['level'], 'message' => $message, 'file' => $file, 'line' => $e['line'], 'count' => 0, 'first_seen' => $e['time'], 'last_seen' => $e['time'], 'order' => $i,
                    'trace' => array_map(static function ($t) use ($root) {
                        return self::clip(self::redact($t, $root), 200);
                    }, $e['trace'])];
            }
            $g = &$groups[$key];
            $g['count']++;
            if ($e['time'] !== null && ($g['first_seen'] === null || $e['time'] < $g['first_seen'])) {
                $g['first_seen'] = $e['time'];
            }
            if ($e['time'] !== null && ($g['last_seen'] === null || $e['time'] >= $g['last_seen'])) {
                $g['last_seen'] = $e['time'];
            }
            $g['order'] = $i;
            unset($g);
        }
        $list = array_values($groups);
        usort($list, static function (array $a, array $b): int {
            return [$b['last_seen'] ?? 0, $b['order']] <=> [$a['last_seen'] ?? 0, $a['order']];
        });
        $out = [];
        $bytes = 0;
        $truncated = false;
        foreach ($list as $g) {
            unset($g['order']);
            if ($g['trace'] === []) {
                unset($g['trace']);
            }
            foreach (['first_seen', 'last_seen'] as $k) {
                $g[$k] = $g[$k] === null ? null : gmdate('Y-m-d H:i:s', (int) $g[$k]) . ' UTC';
            }
            $size = strlen((string) json_encode($g, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
            if (count($out) >= self::MAX_GROUPS || $bytes + $size > self::MAX_BYTES) {
                $truncated = true;
                break;
            }
            $bytes += $size;
            $out[] = $g;
        }
        return ['groups' => $out, 'truncated' => $truncated];
    }

    /** True when $path (already resolved) lies inside one of the allowed folders. */
    public static function insideAllowed(string $path, array $allowedDirs): bool
    {
        $path = str_replace('\\', '/', $path);
        foreach ($allowedDirs as $dir) {
            $dir = rtrim(str_replace('\\', '/', (string) $dir), '/');
            if ($dir !== '' && strpos($path, $dir . '/') === 0) {
                return true;
            }
        }
        return false;
    }

    public static function clip(string $text, int $max): string
    {
        if (preg_match('//u', $text) !== 1) {
            $text = (string) json_decode((string) json_encode($text, JSON_INVALID_UTF8_SUBSTITUTE));
        }
        if (function_exists('mb_strlen') && mb_strlen($text, 'UTF-8') > $max) {
            return mb_substr($text, 0, $max, 'UTF-8') . '...';
        }
        return $text;
    }
}
