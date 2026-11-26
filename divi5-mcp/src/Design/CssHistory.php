<?php
namespace Divi5Mcp\Design;

/** The ring buffer of earlier page CSS values (newest first, at most MAX). Pure: stored and read by Wp\PageCss. */
final class CssHistory
{
    const MAX = 10;
    const PREVIEW = 80;

    /**
     * Drops anything that is not a well-formed entry.
     *
     * @param mixed $stored
     * @return array<int, array{time: string, user: string, css: string}>
     */
    public static function normalize($stored): array
    {
        $out = [];
        if (!is_array($stored)) {
            return $out;
        }
        foreach ($stored as $entry) {
            if (is_array($entry) && isset($entry['css']) && is_string($entry['css'])) {
                $out[] = [
                    'time' => isset($entry['time']) && is_string($entry['time']) ? $entry['time'] : '',
                    'user' => isset($entry['user']) && is_string($entry['user']) ? $entry['user'] : '',
                    'css' => $entry['css'],
                ];
            }
        }
        return array_slice($out, 0, self::MAX);
    }

    /**
     * @param array<int, array{time: string, user: string, css: string}> $history
     * @return array<int, array{time: string, user: string, css: string}> with the new entry first, capped at MAX
     */
    public static function push(array $history, string $css, string $time, string $user): array
    {
        array_unshift($history, ['time' => $time, 'user' => $user, 'css' => $css]);
        return array_slice(array_values($history), 0, self::MAX);
    }

    /**
     * @param array<int, array{time: string, user: string, css: string}> $history
     * @return array{time: string, user: string, css: string}
     * @throws \InvalidArgumentException when there is no entry at $index
     */
    public static function entry(array $history, int $index): array
    {
        if (!isset($history[$index]) || $index < 0) {
            throw new \InvalidArgumentException(count($history) === 0
                ? 'There is no earlier CSS for this page to restore: the history is empty.'
                : sprintf('There is no history entry %d. Valid indexes: 0 (the most recent earlier value) to %d.', $index, count($history) - 1));
        }
        return $history[$index];
    }

    /**
     * @param array<int, array{time: string, user: string, css: string}> $history
     * @return array<int, array{index: int, time: string, user: string, length: int, preview: string}>
     */
    public static function summary(array $history): array
    {
        $out = [];
        foreach (array_values($history) as $i => $entry) {
            $css = $entry['css'];
            $flat = trim((string) preg_replace('/\s+/', ' ', $css));
            $out[] = [
                'index' => $i,
                'time' => $entry['time'],
                'user' => $entry['user'],
                'length' => strlen($css),
                'preview' => strlen($flat) > self::PREVIEW ? substr($flat, 0, self::PREVIEW) . '...' : $flat,
            ];
        }
        return $out;
    }
}
