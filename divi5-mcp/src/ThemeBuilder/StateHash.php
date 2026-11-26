<?php
namespace Divi5Mcp\ThemeBuilder;

/**
 * A short hash over the whole Theme Builder state (container, template rows, template meta, layout hashes). Order-
 * insensitive for lists of plain values (meta rows are a set), sensitive to everything else. Pure.
 */
final class StateHash
{
    const LENGTH = 12;

    public static function of(array $state): string
    {
        return substr(sha1((string) json_encode(self::canonical($state), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), 0, self::LENGTH);
    }

    /** @param mixed $value */
    public static function canonical($value)
    {
        if (!is_array($value)) {
            return is_int($value) || is_bool($value) || $value === null ? $value : (string) $value;
        }
        $isList = $value === [] || array_keys($value) === range(0, count($value) - 1);
        $out = [];
        foreach ($value as $k => $v) {
            $out[$k] = self::canonical($v);
        }
        if ($isList) {
            $scalar = true;
            foreach ($out as $v) {
                if (is_array($v)) {
                    $scalar = false;
                    break;
                }
            }
            if ($scalar) {
                $strings = array_map('strval', $out);
                sort($strings, SORT_STRING);
                return $strings;
            }
            return array_values($out);
        }
        ksort($out, SORT_STRING);
        return ['#' => $out];
    }
}
