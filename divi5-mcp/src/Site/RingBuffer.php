<?php
namespace Divi5Mcp\Site;

/** Newest-first list of snapshots with a fixed length (pure). */
final class RingBuffer
{
    const LIMIT = 10;

    /**
     * @param array<int, array<string, mixed>> $entries newest first
     * @param array<string, mixed> $entry
     * @return array<int, array<string, mixed>>
     */
    public static function push(array $entries, array $entry, int $limit = self::LIMIT): array
    {
        array_unshift($entries, $entry);
        return array_slice(array_values($entries), 0, max(1, $limit));
    }

    /** @param array<int, array<string, mixed>> $entries */
    public static function get(array $entries, int $index): ?array
    {
        $entries = array_values($entries);
        return $index >= 0 && isset($entries[$index]) && is_array($entries[$index]) ? $entries[$index] : null;
    }
}
