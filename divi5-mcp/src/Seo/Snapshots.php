<?php
namespace Divi5Mcp\Seo;

/** Ring buffer of earlier states of one object (newest first, at most MAX). Pure: stored by the Wp classes. */
final class Snapshots
{
    const MAX = 10;

    /**
     * @param mixed $stored
     * @return array<int, array{time: string, user: string, data: array<string, mixed>}>
     */
    public static function normalize($stored): array
    {
        $out = [];
        if (!is_array($stored)) {
            return $out;
        }
        foreach ($stored as $entry) {
            if (is_array($entry) && isset($entry['data']) && is_array($entry['data'])) {
                $out[] = [
                    'time' => isset($entry['time']) && is_string($entry['time']) ? $entry['time'] : '',
                    'user' => isset($entry['user']) && is_string($entry['user']) ? $entry['user'] : '',
                    'data' => $entry['data'],
                ];
            }
        }
        return array_slice($out, 0, self::MAX);
    }

    /**
     * @param array<int, array{time: string, user: string, data: array<string, mixed>}> $history
     * @param array<string, mixed> $data
     * @return array<int, array{time: string, user: string, data: array<string, mixed>}>
     */
    public static function push(array $history, array $data, string $time, string $user): array
    {
        array_unshift($history, ['time' => $time, 'user' => $user, 'data' => $data]);
        return array_slice(array_values($history), 0, self::MAX);
    }

    /**
     * Snapshot data without the values that were unreadable when it was taken (null), one level deep; a key whose
     * values are all unreadable is dropped. Pure.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function dropUnreadable(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $value = array_filter($value, static function ($v): bool {
                    return $v !== null;
                });
                if (count($value) === 0) {
                    continue;
                }
            } elseif ($value === null) {
                continue;
            }
            $out[$key] = $value;
        }
        return $out;
    }

    /**
     * @param array<int, array{time: string, user: string, data: array<string, mixed>}> $history
     * @return array{time: string, user: string, data: array<string, mixed>}
     * @throws \InvalidArgumentException
     */
    public static function entry(array $history, int $index): array
    {
        if ($index < 0 || !isset($history[$index])) {
            throw new \InvalidArgumentException(count($history) === 0
                ? 'There is nothing to restore: the history is empty.'
                : sprintf('There is no history entry %d. Valid indexes: 0 (the most recent earlier state) to %d.', $index, count($history) - 1));
        }
        return $history[$index];
    }

    /**
     * @param array<int, array{time: string, user: string, data: array<string, mixed>}> $history
     * @return array<int, array{index: int, time: string, user: string, fields: string[]}>
     */
    public static function summary(array $history): array
    {
        $out = [];
        foreach (array_values($history) as $i => $entry) {
            $out[] = ['index' => $i, 'time' => $entry['time'], 'user' => $entry['user'], 'fields' => array_map('strval', array_keys($entry['data']))];
        }
        return $out;
    }
}
