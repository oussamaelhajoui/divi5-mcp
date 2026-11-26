<?php
namespace Divi5Mcp\Variables;

/**
 * Ids of Divi variables (gvid-) and global colours (gcid-). Divi generates its own ids in the Visual Builder
 * JavaScript, which could not be read; these are this plugin's own: the prefix plus a random 10-character token of
 * lowercase letters and digits, the safe character set every Divi check accepts (findings 01, section 3). UNVERIFIED
 * against ids the builder itself makes.
 */
final class Ids
{
    const VARIABLE = 'gvid';
    const COLOR = 'gcid';
    const TOKEN_LENGTH = 10;
    const ALPHABET = 'abcdefghijklmnopqrstuvwxyz0123456789';

    /**
     * @param callable|null $randomInt function (int $min, int $max): int; random_int when null
     * @param string[] $taken ids that already exist
     */
    public static function generate(string $prefix, array $taken = [], ?callable $randomInt = null): string
    {
        $randomInt = $randomInt ?? static function (int $min, int $max): int {
            return random_int($min, $max);
        };
        $max = strlen(self::ALPHABET) - 1;
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $token = '';
            for ($i = 0; $i < self::TOKEN_LENGTH; $i++) {
                $token .= self::ALPHABET[(int) $randomInt(0, $max)];
            }
            $id = $prefix . '-' . $token;
            if (!in_array($id, $taken, true)) {
                return $id;
            }
        }
        throw new \RuntimeException('Could not generate a unique id.');
    }

    /** gvid-/gcid- followed by lowercase letters, digits and hyphens: valid for every Divi check. */
    public static function isSafe(string $id, string $prefix): bool
    {
        return preg_match('/^' . preg_quote($prefix, '/') . '-[a-z0-9-]{1,60}$/D', $id) === 1;
    }

    /** Accepted as an existing id (Divi stores ids with uppercase or underscores too; those are kept as they are). */
    public static function isKnownShape(string $id): bool
    {
        return preg_match('/^g[cv]id-[A-Za-z0-9_-]{1,80}$/D', $id) === 1;
    }
}
