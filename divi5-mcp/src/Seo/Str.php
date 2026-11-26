<?php
namespace Divi5Mcp\Seo;

/** String helpers that keep working when the PHP mbstring extension is missing. */
final class Str
{
    public static function lower(string $text): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
    }

    /** Length in characters (bytes without mbstring). */
    public static function length(string $text): int
    {
        return function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
    }

    /** Substring in characters (bytes without mbstring). */
    public static function sub(string $text, int $start, int $length): string
    {
        return function_exists('mb_substr') ? mb_substr($text, $start, $length, 'UTF-8') : substr($text, $start, $length);
    }
}
