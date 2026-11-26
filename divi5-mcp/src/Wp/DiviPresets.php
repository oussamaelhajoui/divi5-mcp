<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Presets\PresetShapes;
use Divi5Mcp\Variables\Catalogue;

/**
 * Divi's presets through GlobalPreset::get_data() / save_data() (findings 02): save_data replaces the whole option,
 * flushes Divi's static CSS and resets the cache. Snapshots (ring of 10) and a bounded usage scan. Never fatal.
 */
final class DiviPresets
{
    const PRESET_CLASS = 'ET\\Builder\\Packages\\GlobalData\\GlobalPreset';
    const SNAPSHOT_OPTION = 'divi5_mcp_preset_snapshots';
    const SNAPSHOTS = 10;
    const SCAN_POSTS = 200;

    public static function available(): bool
    {
        return class_exists(self::PRESET_CLASS) && method_exists(self::PRESET_CLASS, 'get_data') && method_exists(self::PRESET_CLASS, 'save_data');
    }

    /** @return array<string, mixed> the stored presets ({module: ..., group: ...}); [] when they cannot be read */
    public static function data(): array
    {
        if (!self::available()) {
            return [];
        }
        $class = self::PRESET_CLASS;
        try {
            $data = $class::get_data();
        } catch (\Throwable $e) {
            return [];
        }
        return is_array($data) ? $data : [];
    }

    /** @throws ToolException when GlobalPreset is missing */
    public static function requireAvailable(): void
    {
        if (!self::available()) {
            throw new ToolException('Divi\'s GlobalPreset class (Divi 5.1 or later) is not available on this site, so presets cannot be read or written.');
        }
    }

    public static function hash(array $data): string
    {
        return Catalogue::hash(['presets' => $data]);
    }

    public static function assertHash(?string $expected, array $data): void
    {
        $actual = self::hash($data);
        if ($expected === null || $expected === '') {
            throw new ToolException('Pass expected_state_hash (state_hash from your latest list_presets call), so an outdated view cannot overwrite newer presets. Current: ' . $actual . '.');
        }
        if ($expected !== $actual) {
            throw new ToolException(sprintf('The presets changed since you read them (expected %s, now %s). Call list_presets again and retry.', $expected, $actual));
        }
    }

    /** Divi's own sync route requires edit_theme_options; the same rule applies here. */
    public static function canWrite(): ?string
    {
        return current_user_can('edit_theme_options') ? null : 'The connected WordPress user lacks the "edit_theme_options" capability, which Divi requires to save presets.';
    }

    public static function version(): string
    {
        return defined('ET_BUILDER_VERSION') ? (string) constant('ET_BUILDER_VERSION') : '5.0.0';
    }

    const SAVING_CLASS = 'ET\\Builder\\VisualBuilder\\Saving\\SavingUtility';
    const PINNED_OPTION = 'divi5_mcp_preset_snapshot_pinned';

    /**
     * Runs preset attributes through Divi's own sanitiser (the one Divi's sync route uses: sanitize_block_attrs for
     * element presets, sanitize_group_attrs for group presets).
     *
     * @throws ToolException when Divi's sanitiser is not available or fails: then nothing is written
     */
    public static function sanitize(string $kind, string $sub, array $attrs): array
    {
        $method = $kind === 'element' ? 'sanitize_block_attrs' : 'sanitize_group_attrs';
        if (!class_exists(self::SAVING_CLASS) || !method_exists(self::SAVING_CLASS, $method)) {
            throw new ToolException('Divi\'s preset sanitiser (SavingUtility::' . $method . ') is not available on this site, so presets are not written. Nothing was saved.');
        }
        $class = self::SAVING_CLASS;
        try {
            $clean = $class::$method($attrs, $sub);
        } catch (\Throwable $e) {
            throw new ToolException('Divi\'s preset sanitiser failed (' . $e->getMessage() . '). Nothing was saved.');
        }
        if (!is_array($clean) || $clean === []) {
            throw new ToolException('Divi\'s preset sanitiser removed every attribute of this preset, so it was not saved. Check the attribute paths with get_attribute_reference.');
        }
        return $clean;
    }

    /**
     * The preset option as it is in the database now (bypassing GlobalPreset's per-request cache), or get_data()
     * when the row cannot be found. Divi stores it as a product setting: et_divi_<name>, or <name> (inferred).
     */
    public static function fresh(): array
    {
        global $wpdb;
        if (self::available()) {
            $class = self::PRESET_CLASS;
            try {
                $name = method_exists($class, 'option_name') ? (string) $class::option_name() : 'builder_global_presets_d5';
                foreach (['et_divi_' . $name, $name] as $option) {
                    $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $option));
                    if ($raw !== null) {
                        $value = maybe_unserialize(maybe_unserialize($raw));
                        return is_array($value) ? $value : [];
                    }
                }
            } catch (\Throwable $e) {
                // fall back to get_data
            }
        }
        return self::data();
    }

    /**
     * Writes the whole option through save_data and returns what was read back, or an error text. Refuses when the
     * stored presets changed after they were read ($expectedHash), checked right before the write.
     */
    public static function save(array $data, ?string $expectedHash = null): array
    {
        if ($expectedHash !== null && self::hash(self::fresh()) !== $expectedHash) {
            throw new ToolException('Divi\'s presets changed while this write was prepared, so nothing was saved. Re-read with list_presets and retry.');
        }
        $class = self::PRESET_CLASS;
        try {
            $class::save_data($data);
        } catch (\Throwable $e) {
            return ['data' => self::data(), 'error' => 'Divi failed while saving the presets: ' . $e->getMessage()];
        }
        return ['data' => self::data(), 'error' => null];
    }

    /** @throws ToolException when the snapshot could not be stored (then nothing is written) */
    public static function snapshot(array $data, string $reason, bool $pin = false): void
    {
        $user = wp_get_current_user();
        $entry = ['time' => gmdate('c'), 'user' => $user && $user->exists() ? (string) $user->user_login : '', 'reason' => $reason, 'data' => $data];
        if ($pin && get_option(self::PINNED_OPTION, null) === null) {
            add_option(self::PINNED_OPTION, ['reason' => 'pinned: before the first ' . $reason] + $entry, '', 'no');
        }
        $list = get_option(self::SNAPSHOT_OPTION, []);
        $list = is_array($list) ? array_values($list) : [];
        $list[] = $entry;
        if (!update_option(self::SNAPSHOT_OPTION, array_slice($list, -self::SNAPSHOTS), false)) {
            throw new ToolException('The snapshot of the current presets could not be stored, so nothing was saved (a write without a way back is refused).');
        }
    }

    /** @return array<int, array<string, mixed>> the pinned snapshot (if any) first, then the ring, oldest first */
    public static function snapshots(): array
    {
        $list = get_option(self::SNAPSHOT_OPTION, []);
        $list = is_array($list) ? array_values($list) : [];
        $pinned = get_option(self::PINNED_OPTION, null);
        return is_array($pinned) ? array_merge([$pinned + ['pinned' => true]], $list) : $list;
    }

    /** @return array<int, array<string, mixed>> newest first, without the data */
    public static function snapshotList(): array
    {
        $out = [];
        foreach (self::snapshots() as $i => $snap) {
            $out[] = ['index' => $i, 'time' => (string) ($snap['time'] ?? ''), 'user' => (string) ($snap['user'] ?? ''), 'reason' => (string) ($snap['reason'] ?? ''), 'pinned' => !empty($snap['pinned']), 'presets' => count(PresetShapes::summary((array) ($snap['data'] ?? [])))];
        }
        return array_reverse($out);
    }

    /**
     * Posts whose blocks reference a preset id, and presets that nest it.
     *
     * @return array{posts: array<int, array<string, mixed>>, presets: string[], posts_scanned: int, truncated: bool}
     */
    public static function usage(string $id): array
    {
        global $wpdb;
        $posts = [];
        $scanned = 0;
        $truncated = false;
        try {
            $ids = (array) $wpdb->get_col($wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE post_content LIKE %s AND post_type NOT IN ('revision','attachment','nav_menu_item') AND post_status NOT IN ('trash','auto-draft') ORDER BY post_modified DESC LIMIT %d",
                '%' . $wpdb->esc_like($id) . '%',
                self::SCAN_POSTS + 1
            ));
            if (count($ids) > self::SCAN_POSTS) {
                $truncated = true;
                $ids = array_slice($ids, 0, self::SCAN_POSTS);
            }
            foreach ($ids as $postId) {
                $post = get_post((int) $postId);
                $scanned++;
                if (!$post) {
                    continue;
                }
                try {
                    $paths = PresetShapes::usageIn(\Divi5Mcp\Layout\Layout::fromContent((string) $post->post_content)->roots())[$id] ?? [];
                } catch (\Throwable $e) {
                    $paths = ['(unparsable)'];
                }
                if (count($paths) > 0) {
                    // titles and paths only for posts the connected user may read
                    $readable = current_user_can('read_post', (int) $post->ID);
                    $posts[] = ['post_id' => (int) $post->ID, 'title' => $readable ? (string) $post->post_title : '', 'type' => $readable ? (string) $post->post_type : '', 'paths' => $readable ? $paths : []];
                }
            }
        } catch (\Throwable $e) {
            $truncated = true;
        }
        $nested = PresetShapes::nestedRefs(self::data())[$id] ?? [];
        return ['posts' => $posts, 'presets' => array_values(array_unique($nested)), 'posts_scanned' => $scanned, 'truncated' => $truncated];
    }
}
