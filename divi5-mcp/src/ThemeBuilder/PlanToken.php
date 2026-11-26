<?php
namespace Divi5Mcp\ThemeBuilder;

/**
 * The dry-run-first guard for Theme Builder writes: a dry run returns a plan_token bound to the current state_hash and
 * the exact call arguments; the real call must carry the matching token. Pure.
 */
final class PlanToken
{
    const LENGTH = 12;
    /** Arguments that may differ between the dry run and the real call. */
    const IGNORED = ['dry_run', 'plan_token'];

    /** substr(sha1(state_hash . canonical-json(args without dry_run/plan_token)), 0, 12) */
    public static function of(string $stateHash, array $args): string
    {
        foreach (self::IGNORED as $key) {
            unset($args[$key]);
        }
        $json = (string) json_encode(StateHash::canonical($args), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return substr(sha1($stateHash . $json), 0, self::LENGTH);
    }

    public static function matches(?string $given, string $stateHash, array $args): bool
    {
        return $given !== null && $given !== '' && hash_equals(self::of($stateHash, $args), $given);
    }

    /**
     * A strict boolean: a real boolean or the strings "true" / "false". Anything else (1, "1", "maybe", [], 1.5,
     * null) is null, so the caller can refuse it instead of guessing.
     *
     * @param mixed $value
     */
    public static function flag($value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if ($value === 'true') {
            return true;
        }
        if ($value === 'false') {
            return false;
        }
        return null;
    }
}
