<?php
namespace Divi5Mcp\Forms;

/** Keeps secrets out of answers: a value under a key that can hold a secret becomes "configured" true/false. Pure. */
final class Secrets
{
    const PATTERN = '/(secret|token|password|passwd|license|licence|credential|auth|private|signature|api_?key|(^|_)key($|_))/i';

    public static function isSecretKey(string $key): bool
    {
        return preg_match(self::PATTERN, $key) === 1;
    }

    /**
     * @param mixed $value
     * @return mixed the same structure with every secret value replaced by ['configured' => bool]
     */
    public static function redact($value)
    {
        if (!is_array($value)) {
            return $value;
        }
        $out = [];
        foreach ($value as $key => $item) {
            if (is_string($key) && self::isSecretKey($key)) {
                $out[$key] = ['configured' => !($item === null || $item === '' || $item === [] || $item === false)];
            } else {
                $out[$key] = self::redact($item);
            }
        }
        return $out;
    }

    /** True when a stored value is filled in. @param mixed $value */
    public static function configured($value): bool
    {
        return is_string($value) ? trim($value) !== '' : !empty($value);
    }
}
