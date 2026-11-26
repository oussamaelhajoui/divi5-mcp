<?php
namespace Divi5Mcp\Wp;

/**
 * Guarded access to All in One SEO's site-wide options through the property chains
 * aioseo()->options->a->b->c (read, assign, save()). Verification reads the stored JSON option
 * aioseo_options. Every chain is UNVERIFIED against future plugin versions: a failure is reported, never thrown.
 */
final class AioseoOptions
{
    public static function available(): bool
    {
        try {
            return function_exists('aioseo') && is_object(aioseo()) && isset(aioseo()->options) && is_object(aioseo()->options) && method_exists(aioseo()->options, 'save');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * @param string[] $path
     * @return array{ok: bool, value: mixed}
     */
    public static function read(array $path): array
    {
        try {
            if (!self::available()) {
                return ['ok' => false, 'value' => null];
            }
            $node = aioseo()->options;
            foreach ($path as $key) {
                if (!is_object($node)) {
                    return ['ok' => false, 'value' => null];
                }
                $node = $node->{$key};
            }
            if ($node === null || is_object($node)) {
                return ['ok' => false, 'value' => null];
            }
            return ['ok' => true, 'value' => $node];
        } catch (\Throwable $e) {
            return ['ok' => false, 'value' => null];
        }
    }

    /**
     * Assigns without saving. @param string[] $path @param mixed $value
     */
    public static function assign(array $path, $value): bool
    {
        try {
            if (!self::available() || count($path) === 0) {
                return false;
            }
            $leaf = array_pop($path);
            $node = aioseo()->options;
            foreach ($path as $key) {
                if (!is_object($node)) {
                    return false;
                }
                $node = $node->{$key};
            }
            if (!is_object($node)) {
                return false;
            }
            $node->{$leaf} = $value;
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function save(): bool
    {
        try {
            aioseo()->options->save();
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Value in the stored option (the read-back that counts).
     *
     * @param string[] $path
     * @return array{ok: bool, value: mixed}
     */
    public static function stored(array $path): array
    {
        try {
            wp_cache_delete('aioseo_options', 'options');
            wp_cache_delete('alloptions', 'options');
            $raw = get_option('aioseo_options', '');
            $data = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : null);
            foreach ($path as $key) {
                if (!is_array($data) || !array_key_exists($key, $data)) {
                    return ['ok' => false, 'value' => null];
                }
                $data = $data[$key];
            }
            return is_array($data) ? ['ok' => false, 'value' => null] : ['ok' => true, 'value' => $data];
        } catch (\Throwable $e) {
            return ['ok' => false, 'value' => null];
        }
    }
}
