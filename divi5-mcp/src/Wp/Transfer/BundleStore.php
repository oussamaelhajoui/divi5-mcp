<?php
namespace Divi5Mcp\Wp\Transfer;

use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Transfer\Bundle;
use Divi5Mcp\Wp\TempStore;

/**
 * Where a bundle waits: an exported bundle until its chunks were fetched, an incoming one while its chunks arrive.
 * Short-lived, non-autoloaded options (TempStore), bound to the WordPress user who made them.
 */
final class BundleStore
{
    const TTL = 3600;
    const ID = '/^[0-9a-f]{16}\z/';

    public static function newId(): string
    {
        return bin2hex(random_bytes(8));
    }

    /** @return array{id: string, expires: int} */
    public static function putExport(string $text): array
    {
        $id = self::newId();
        TempStore::set('bundle_out_' . $id, ['user' => get_current_user_id(), 'text' => $text], self::TTL);
        return ['id' => $id, 'expires' => time() + self::TTL];
    }

    public static function export(string $id): string
    {
        $record = preg_match(self::ID, $id) === 1 ? TempStore::get('bundle_out_' . $id) : false;
        if (!is_array($record) || (int) ($record['user'] ?? 0) !== get_current_user_id() || !is_string($record['text'] ?? null)) {
            throw new ToolException('No exported bundle with that bundle_id (it is kept for one hour, for the user who exported it). Call export_design_bundle again.');
        }
        return $record['text'];
    }

    /**
     * Stores one incoming chunk.
     *
     * @return array{id: string, received: int[], missing: int[], total: int}
     */
    public static function addChunk(?string $id, int $index, int $total, string $chunk): array
    {
        if ($total < 1 || $total > (int) ceil(Bundle::MAX_BYTES / Bundle::CHUNK_MIN) || $index < 0 || $index >= $total) {
            throw new ToolException('"index" must be 0 .. chunk_count - 1 and "chunk_count" the number export_design_bundle reported.');
        }
        if ($chunk === '' || strlen($chunk) > Bundle::CHUNK_MAX) {
            throw new ToolException(sprintf('"chunk" must hold 1 to %d characters.', Bundle::CHUNK_MAX));
        }
        if ($id === null || $id === '') {
            $id = self::newId();
            $record = ['user' => get_current_user_id(), 'total' => $total, 'chunks' => []];
        } else {
            $record = self::incoming($id);
            if ((int) $record['total'] !== $total) {
                throw new ToolException(sprintf('This import was started with chunk_count %d, not %d. Start again without import_id.', (int) $record['total'], $total));
            }
        }
        $record['chunks'][$index] = $chunk;
        $size = 0;
        foreach ($record['chunks'] as $stored) {
            $size += strlen($stored);
        }
        if ($size > Bundle::MAX_BYTES) {
            self::drop($id);
            throw new ToolException(sprintf('The chunks add up to more than %d bytes; the import was dropped. Export fewer parts.', Bundle::MAX_BYTES));
        }
        TempStore::set('bundle_in_' . $id, $record, self::TTL);
        $received = array_map('intval', array_keys($record['chunks']));
        sort($received);
        return ['id' => $id, 'received' => $received, 'missing' => array_values(array_diff(range(0, $total - 1), $received)), 'total' => $total];
    }

    /** @return array{user: int, total: int, chunks: array<int, string>} */
    private static function incoming(string $id): array
    {
        $record = preg_match(self::ID, $id) === 1 ? TempStore::get('bundle_in_' . $id) : false;
        if (!is_array($record) || (int) ($record['user'] ?? 0) !== get_current_user_id() || !is_array($record['chunks'] ?? null)) {
            throw new ToolException('No import with that import_id (chunks are kept for one hour, for the user who sent them). Send the chunks again with upload_design_bundle_chunk.');
        }
        return $record;
    }

    /** The complete text of an incoming bundle. */
    public static function assembled(string $id): string
    {
        $record = self::incoming($id);
        $text = '';
        for ($i = 0; $i < (int) $record['total']; $i++) {
            if (!isset($record['chunks'][$i]) || !is_string($record['chunks'][$i])) {
                throw new ToolException(sprintf('Chunk %d of %d has not arrived yet. Send it with upload_design_bundle_chunk.', $i, (int) $record['total']));
            }
            $text .= $record['chunks'][$i];
        }
        return $text;
    }

    public static function drop(string $id): void
    {
        if (preg_match(self::ID, $id) === 1) {
            TempStore::delete('bundle_in_' . $id);
        }
    }
}
