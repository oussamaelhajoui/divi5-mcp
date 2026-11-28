<?php
namespace Divi5Mcp\Guard;

/**
 * The argument summary stored in the audit log: secrets replaced, bulky payloads reduced to size + hash, long text
 * clipped. Pure.
 */
final class ArgumentRedactor
{
    /** Exact argument names (case-insensitive) whose values are never stored; SEO fields such as focus_keyphrase stay visible. */
    const SECRET_KEYS = ['password', 'pass', 'token', 'confirmation_code', 'code', 'api_key', 'key', 'secret', 'authorization', 'user_pass', 'access_token', 'application_password', 'app_password'];
    /** Stored JSON longer than this becomes a fingerprint plus the first PREFIX_LENGTH characters. */
    const MAX_STORED = 8000;
    const PREFIX_LENGTH = 2000;
    const BULKY_KEYS = ['layout', 'attrs', 'css', 'translations', 'node', 'values', 'chunk'];
    const MAX_TEXT = 200;
    const MAX_ITEMS = 50;
    const MAX_DEPTH = 4;
    const REDACTED = '[redacted]';

    /** @return array */
    public static function summarize(array $arguments): array
    {
        return self::walk($arguments, 0);
    }

    private static function walk(array $values, int $depth): array
    {
        $out = [];
        $count = 0;
        foreach ($values as $key => $value) {
            if (++$count > self::MAX_ITEMS) {
                $out['...'] = sprintf('[%d more entries]', count($values) - self::MAX_ITEMS);
                break;
            }
            if (is_string($key) && (in_array(strtolower($key), self::SECRET_KEYS, true) || preg_match('/(^|_)(key|token|secret|pass|password)$/i', $key) === 1)) {
                $out[$key] = self::REDACTED;
            } elseif (is_string($key) && in_array(strtolower($key), self::BULKY_KEYS, true)) {
                $out[$key] = self::fingerprint($value);
            } else {
                $out[$key] = self::value($value, $depth);
            }
        }
        return $out;
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function value($value, int $depth)
    {
        if ($value instanceof \stdClass) {
            $value = (array) $value;
        }
        if (is_array($value)) {
            return $depth >= self::MAX_DEPTH ? self::fingerprint($value) : self::walk($value, $depth + 1);
        }
        if (is_string($value)) {
            return self::clip($value, self::MAX_TEXT);
        }
        if (is_bool($value) || is_int($value) || is_float($value) || $value === null) {
            return $value;
        }
        return '[' . gettype($value) . ']';
    }

    /**
     * The summary as JSON for storage; always valid JSON. When it is too long, a JSON object with the SHA-256 of the
     * full summary, its size and its first PREFIX_LENGTH characters as a string.
     */
    public static function encode(array $arguments): string
    {
        $json = (string) json_encode(self::summarize($arguments), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (strlen($json) <= self::MAX_STORED) {
            return $json;
        }
        return (string) json_encode([
            'truncated' => true,
            'bytes' => strlen($json),
            'sha256' => hash('sha256', $json),
            'start' => self::clip($json, self::PREFIX_LENGTH),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** @param mixed $value */
    public static function fingerprint($value): string
    {
        $json = is_string($value) ? $value : (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        return sprintf('[%d bytes, sha256 %s]', strlen($json), substr(hash('sha256', $json), 0, 16));
    }

    /** Clips to $max characters (UTF-8 safe) and marks the cut. */
    public static function clip(string $text, int $max): string
    {
        if (preg_match('//u', $text) !== 1) {
            $text = (string) json_decode((string) json_encode($text, JSON_INVALID_UTF8_SUBSTITUTE));
        }
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            return mb_strlen($text, 'UTF-8') > $max ? mb_substr($text, 0, $max, 'UTF-8') . '...' : $text;
        }
        if (strlen($text) <= $max) {
            return $text;
        }
        $cut = substr($text, 0, $max);
        return (string) preg_replace('/[\x80-\xff]+$/', '', $cut) . '...';
    }
}
