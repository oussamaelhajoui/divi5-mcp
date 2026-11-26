<?php
namespace Divi5Mcp\ThemeBuilder;

/** Ring buffer of full Theme Builder states taken before every write (newest first, at most MAX). Pure. */
final class Snapshots
{
    const MAX = 30;

    /**
     * Drops anything that is not a well-formed entry.
     *
     * @param mixed $stored
     * @return array<int, array{time: string, user: string, reason: string, state_hash: string, state: array}>
     */
    public static function normalize($stored): array
    {
        $out = [];
        if (!is_array($stored)) {
            return $out;
        }
        foreach ($stored as $entry) {
            if (!is_array($entry) || !isset($entry['state']) || !is_array($entry['state'])) {
                continue;
            }
            $out[] = [
                'time' => isset($entry['time']) && is_string($entry['time']) ? $entry['time'] : '',
                'user' => isset($entry['user']) && is_string($entry['user']) ? $entry['user'] : '',
                'reason' => isset($entry['reason']) && is_string($entry['reason']) ? $entry['reason'] : '',
                'state_hash' => isset($entry['state_hash']) && is_string($entry['state_hash']) ? $entry['state_hash'] : '',
                'state' => $entry['state'],
            ];
        }
        return array_slice($out, 0, self::MAX);
    }

    public static function push(array $list, array $state, string $stateHash, string $time, string $user, string $reason): array
    {
        array_unshift($list, ['time' => $time, 'user' => $user, 'reason' => $reason, 'state_hash' => $stateHash, 'state' => $state]);
        return array_slice(array_values($list), 0, self::MAX);
    }

    /** @throws ThemeBuilderException when there is no entry at $index */
    public static function entry(array $list, int $index): array
    {
        if ($index < 0 || !isset($list[$index])) {
            throw new ThemeBuilderException(count($list) === 0
                ? 'There is no Theme Builder version to restore: nothing was changed through this server yet.'
                : sprintf('There is no Theme Builder version %d. Valid indexes: 0 (the state before the most recent change) to %d. Call list_theme_builder_versions.', $index, count($list) - 1));
        }
        return $list[$index];
    }

    /**
     * The "user" of an entry is the WordPress user ID as a string; only that ID is shown (older entries that hold a
     * login name show null).
     *
     * @return array<int, array{index: int, time: string, user_id: ?int, reason: string, state_hash: string, templates: int}>
     */
    public static function summary(array $list): array
    {
        $out = [];
        foreach (array_values($list) as $i => $e) {
            $user = isset($e['user']) ? (string) $e['user'] : '';
            $out[] = [
                'index' => $i,
                'time' => $e['time'],
                'user_id' => preg_match('/^[1-9][0-9]*\z/', $user) === 1 ? (int) $user : null,
                'reason' => $e['reason'],
                'state_hash' => $e['state_hash'],
                'templates' => isset($e['state']['template_ids']) && is_array($e['state']['template_ids']) ? count($e['state']['template_ids']) : 0,
            ];
        }
        return $out;
    }
}
