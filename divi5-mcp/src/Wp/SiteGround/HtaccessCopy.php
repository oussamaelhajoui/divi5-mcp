<?php
namespace Divi5Mcp\Wp\SiteGround;

use Divi5Mcp\SiteGround\SpeedRules;

/**
 * A copy of .htaccess (and wp-content/.htaccess) kept in the snapshot before a setting that makes the SiteGround plugins
 * rewrite it, the report of blocks that vanished, and the optional "restore_htaccess" that writes the copy back when the
 * file is writable and has not changed since the settings change. Never fatal.
 */
final class HtaccessCopy
{
    /** @return string absolute path for a label (root | wp-content) */
    public static function path(string $label): string
    {
        return $label === 'wp-content' ? trailingslashit(WP_CONTENT_DIR) . '.htaccess' : ABSPATH . '.htaccess';
    }

    private static function read(string $path): ?string
    {
        clearstatcache();
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }
        $text = @file_get_contents($path);
        return is_string($text) ? $text : null;
    }

    /**
     * @param string[] $labels
     * @return array<string, array<string, mixed>> label => {hash, content} | {hash, skipped} | {missing: true}
     */
    public static function capture(array $labels): array
    {
        $out = [];
        foreach (array_unique($labels) as $label) {
            $path = self::path($label);
            $text = self::read($path);
            if ($text === null) {
                $out[$label] = ['missing' => true, 'hash' => null];
            } elseif (strlen($text) > SpeedRules::HTACCESS_COPY_MAX) {
                $out[$label] = ['hash' => sha1($text), 'skipped' => sprintf('the file is larger than %d KB, so no copy was kept', (int) (SpeedRules::HTACCESS_COPY_MAX / 1024))];
            } else {
                $out[$label] = ['hash' => sha1($text), 'content' => $text];
            }
        }
        return $out;
    }

    /**
     * After the change: notes the file hash in the newest snapshot (for restore_htaccess) and reports vanished blocks.
     *
     * @param array<string, array<string, mixed>> $copy what capture() returned before the change
     * @return array{blocks_removed: array<string, string[]>, notes: string[]}
     */
    public static function afterChange(string $snapshotOption, array $copy): array
    {
        $removed = [];
        $notes = [];
        $afterHashes = [];
        foreach ($copy as $label => $entry) {
            $text = self::read(self::path($label));
            $afterHashes[$label] = $text === null ? null : sha1($text);
            if (isset($entry['skipped'])) {
                $notes[] = $label . ' .htaccess: ' . $entry['skipped'] . '.';
            }
            if ($text !== null && isset($entry['content'])) {
                $gone = SpeedRules::blocksRemoved((string) $entry['content'], $text);
                if ($gone !== []) {
                    $removed[$label] = $gone;
                }
            }
        }
        SiteGround::amendLatestSnapshot($snapshotOption, static function (array $state) use ($afterHashes): array {
            foreach ($afterHashes as $label => $hash) {
                if (isset($state['htaccess'][$label])) {
                    $state['htaccess'][$label]['after_hash'] = $hash;
                }
            }
            return $state;
        });
        return ['blocks_removed' => $removed, 'notes' => $notes];
    }

    /**
     * What restore_htaccess would do for a snapshot.
     *
     * @param mixed $saved the snapshot's "htaccess" entry
     * @return array<string, array{can_restore: bool, reason: string}>
     */
    public static function plan($saved): array
    {
        $out = [];
        foreach ((array) $saved as $label => $entry) {
            $entry = (array) $entry;
            $path = self::path((string) $label);
            $text = self::read($path);
            if (!isset($entry['content'])) {
                $reason = isset($entry['missing']) ? 'there was no .htaccess file before the change' : (string) ($entry['skipped'] ?? 'no copy was stored');
                $out[$label] = ['can_restore' => false, 'reason' => $reason];
            } elseif ($text === null || !is_writable($path)) {
                $out[$label] = ['can_restore' => false, 'reason' => 'the file is missing or not writable now'];
            } elseif (!isset($entry['after_hash']) || sha1($text) !== $entry['after_hash']) {
                $out[$label] = ['can_restore' => false, 'reason' => 'the file changed since the settings change (someone or another plugin edited it); restoring the copy would undo that. Compare it in the hosting file manager.'];
            } else {
                $out[$label] = ['can_restore' => true, 'reason' => 'the file is unchanged since the settings change; the stored copy is written back'];
            }
        }
        return $out;
    }

    /**
     * Writes the stored copies back where plan() said it is safe (call after the settings were restored).
     *
     * @param mixed $saved
     * @param array<string, array{can_restore: bool, reason: string}> $plan
     * @return array<string, array{restored: bool, reason: string}>
     */
    public static function apply($saved, array $plan): array
    {
        $out = [];
        foreach ($plan as $label => $p) {
            if (!$p['can_restore']) {
                $out[$label] = ['restored' => false, 'reason' => $p['reason']];
                continue;
            }
            $content = (string) ((array) ((array) $saved)[$label])['content'];
            $ok = @file_put_contents(self::path($label), $content, LOCK_EX) !== false;
            $out[$label] = ['restored' => $ok, 'reason' => $ok ? 'the copy from before the change was written back' : 'writing the file failed'];
        }
        return $out;
    }
}
