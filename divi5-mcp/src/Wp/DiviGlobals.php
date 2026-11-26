<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Variables\Catalogue;
use Divi5Mcp\Variables\Ids;
use Divi5Mcp\Variables\Usage;

/**
 * Divi's design variables and global colours through Divi's own GlobalData class (findings 01): read, write the
 * full catalogue, read back, snapshots (ring buffer of 10) and a bounded usage scan. Every call into Divi is guarded.
 */
final class DiviGlobals
{
    const DATA_CLASS = 'ET\\Builder\\Packages\\GlobalData\\GlobalData';
    const SNAPSHOT_OPTION = 'divi5_mcp_variable_snapshots';
    const SNAPSHOTS = 10;
    const SCAN_POSTS = 200;
    const SCAN_MAX_BYTES = 4000000;

    public static function available(): bool
    {
        return class_exists(self::DATA_CLASS) && method_exists(self::DATA_CLASS, 'get_global_variables')
            && method_exists(self::DATA_CLASS, 'set_global_variables') && method_exists(self::DATA_CLASS, 'get_global_colors');
    }

    private static function requireAvailable(): void
    {
        if (!self::available()) {
            throw new ToolException('Divi\'s GlobalData class (Divi 5.1 or later) is not available on this site, so design variables cannot be read or written.');
        }
    }

    /**
     * The full current state.
     *
     * @return array{variables: array, colors: array, customizer_fonts: array}
     */
    public static function state(): array
    {
        self::requireAvailable();
        $class = self::DATA_CLASS;
        try {
            $rawVariables = $class::get_global_variables();
            $rawColors = $class::get_global_colors();
        } catch (\Throwable $e) {
            throw new ToolException('Divi could not return its global variables or colours: ' . $e->getMessage());
        }
        $fonts = [];
        $rawFonts = Catalogue::toArray(Catalogue::toArray($rawVariables)['fonts'] ?? []);
        foreach ($rawFonts as $id => $item) {
            if (strpos((string) $id, '--') === 0) {
                $item = Catalogue::toArray($item);
                $fonts[(string) $id] = ['id' => (string) $id, 'label' => (string) ($item['label'] ?? ''), 'value' => (string) ($item['value'] ?? ''), 'status' => 'active'];
            }
        }
        return [
            'variables' => Catalogue::normalizeVariables($rawVariables),
            'colors' => Catalogue::normalizeColors($rawColors),
            'customizer_fonts' => $fonts,
        ];
    }

    /** @param array{variables: array, colors: array} $state */
    public static function hash(array $state): string
    {
        return Catalogue::hash(['variables' => $state['variables'], 'colors' => $state['colors']]);
    }

    /** @throws ToolException when a write is attempted without expected_state_hash or with a stale one */
    public static function assertHash(?string $expected, array $state): void
    {
        $actual = self::hash($state);
        if ($expected === null || $expected === '') {
            throw new ToolException('Pass expected_state_hash (state_hash from your latest list_variables call), so an outdated view cannot overwrite newer variables. Current: ' . $actual . '.');
        }
        if ($expected !== $actual) {
            throw new ToolException(sprintf('The variables or global colours changed since you read them (expected %s, now %s). Call list_variables again and retry.', $expected, $actual));
        }
    }

    /** Divi's own rule for saving variables (it skips the write silently otherwise). */
    public static function canWrite(): ?string
    {
        if (!current_user_can('edit_theme_options')) {
            return 'The connected WordPress user lacks the "edit_theme_options" capability, which Divi requires to save variables (Divi would silently skip the write).';
        }
        if (function_exists('et_pb_is_allowed')) {
            try {
                if (!et_pb_is_allowed('variables_manager')) {
                    return 'Divi\'s role editor does not allow this user to use the Variables Manager (variables_manager), so Divi would silently skip the write.';
                }
            } catch (\Throwable $e) {
                // judged by the read-back
            }
        }
        return null;
    }

    public static function newId(string $prefix, array $taken): string
    {
        return Ids::generate($prefix, $taken);
    }

    /** @var array<string, bool>|null */
    private static $live = null;

    /** Ids of active variables and active global colours, once per request (reset by every write). */
    public static function liveIds(): array
    {
        if (self::$live === null) {
            self::$live = [];
            try {
                $state = self::state();
                foreach ($state['variables'] as $items) {
                    foreach ($items as $id => $item) {
                        if ((string) ($item['status'] ?? 'active') !== 'archived') {
                            self::$live[(string) $id] = true;
                        }
                    }
                }
                foreach ($state['colors'] as $id => $item) {
                    if ((string) ($item['status'] ?? 'active') === 'active') {
                        self::$live[(string) $id] = true;
                    }
                }
            } catch (\Throwable $e) {
                self::$live = [];
            }
        }
        return self::$live;
    }

    /**
     * Writes the full variable catalogue and the changed colours through Divi's setters, then reads back. The
     * catalogue that was read is passed as Divi's expected state, so Divi refuses a write over newer data. When the
     * variables cannot be written, the colours are not written either.
     *
     * @param array<string, array> $variables full catalogue
     * @param array<string, array> $colorsWrite changed or new colours only
     * @param array<string, array> $expected the persisted catalogue as read before planning
     * @return array{state: array, errors: string[], saved_variables: bool, saved_colors: bool}
     */
    public static function write(array $variables, array $colorsWrite, bool $variablesChanged, array $expected): array
    {
        $class = self::DATA_CLASS;
        $errors = [];
        $savedVariables = false;
        $savedColors = false;
        self::$live = null;
        if ($variablesChanged) {
            try {
                $result = $class::set_global_variables($variables, $expected);
                if (is_object($result) && is_a($result, 'WP_Error')) {
                    $code = (string) $result->get_error_code();
                    $errors[] = in_array($code, ['global_variables_stale', 'global_variables_locked'], true)
                        ? 'Divi data changed or is being saved by someone else (' . $code . '); nothing was saved. Re-read with list_variables and retry.'
                        : 'Divi refused the variables: ' . $code . ': ' . $result->get_error_message();
                } else {
                    $savedVariables = true;
                }
            } catch (\Throwable $e) {
                $errors[] = 'Divi failed while saving the variables: ' . $e->getMessage();
            }
            if (!$savedVariables) {
                if (count($colorsWrite) > 0) {
                    $errors[] = 'The global colours were not written because the variables could not be saved.';
                }
                return ['state' => self::state(), 'errors' => $errors, 'saved_variables' => false, 'saved_colors' => false];
            }
        }
        if (count($colorsWrite) > 0) {
            try {
                $stamp = gmdate('Y-m-d\TH:i:s.000\Z');
                foreach ($colorsWrite as $id => $item) {
                    $colorsWrite[$id] = $item + ['folder' => '', 'usedInPosts' => []];
                    $colorsWrite[$id]['lastUpdated'] = $stamp;
                }
                $data = method_exists($class, 'sanitize_global_colors_data') ? $class::sanitize_global_colors_data($colorsWrite) : $colorsWrite;
                $class::set_global_colors(is_array($data) ? $data : $colorsWrite, true);
                $savedColors = true;
            } catch (\Throwable $e) {
                $errors[] = 'Divi failed while saving the global colours: ' . $e->getMessage();
            }
        }
        return ['state' => self::state(), 'errors' => $errors, 'saved_variables' => $savedVariables, 'saved_colors' => $savedColors];
    }

    /** Replaces all colours (restore): Divi's non-merging setter. */
    public static function replaceColors(array $colors): ?string
    {
        $class = self::DATA_CLASS;
        self::$live = null;
        try {
            $class::set_global_colors($colors);
        } catch (\Throwable $e) {
            return 'Divi failed while restoring the global colours: ' . $e->getMessage();
        }
        return null;
    }

    // ------------------------------------------------------------------ snapshots

    const PINNED_OPTION = 'divi5_mcp_variable_snapshot_pinned';

    /** @return array<int, array<string, mixed>> the pinned snapshot (if any) first, then the ring, oldest first */
    public static function snapshots(): array
    {
        $list = get_option(self::SNAPSHOT_OPTION, []);
        $list = is_array($list) ? array_values($list) : [];
        $pinned = get_option(self::PINNED_OPTION, null);
        return is_array($pinned) ? array_merge([$pinned + ['pinned' => true]], $list) : $list;
    }

    /**
     * Keeps the state before a write. $pin: also keep it apart from the ring (the state before the first
     * apply_design_system_to_divi), so ten later writes cannot push the original out.
     *
     * @throws ToolException when the snapshot could not be stored (then nothing is written)
     */
    public static function snapshot(array $state, string $reason, bool $pin = false): void
    {
        $user = wp_get_current_user();
        $entry = [
            'time' => gmdate('c'),
            'user' => $user && $user->exists() ? (string) $user->user_login : '',
            'reason' => $reason,
            'variables' => $state['variables'],
            'colors' => $state['colors'],
        ];
        if ($pin && get_option(self::PINNED_OPTION, null) === null) {
            add_option(self::PINNED_OPTION, $entry + ['reason' => 'pinned: before the first ' . $reason], '', 'no');
        }
        $list = get_option(self::SNAPSHOT_OPTION, []);
        $list = is_array($list) ? array_values($list) : [];
        $list[] = $entry;
        $list = array_slice($list, -self::SNAPSHOTS);
        // the list always grows by a new entry, so update_option returns false only when the write failed
        if (!update_option(self::SNAPSHOT_OPTION, $list, false)) {
            throw new ToolException('The snapshot of the current variables could not be stored, so nothing was saved (a write without a way back is refused).');
        }
    }

    /** @return array<int, array{index: int, time: string, user: string, reason: string, variables: int, colors: int}> newest first */
    public static function snapshotList(): array
    {
        $out = [];
        foreach (self::snapshots() as $i => $snap) {
            $count = 0;
            foreach ((array) ($snap['variables'] ?? []) as $items) {
                $count += count((array) $items);
            }
            $out[] = ['index' => $i, 'time' => (string) ($snap['time'] ?? ''), 'user' => (string) ($snap['user'] ?? ''), 'reason' => (string) ($snap['reason'] ?? ''), 'pinned' => !empty($snap['pinned']), 'variables' => $count, 'colors' => count((array) ($snap['colors'] ?? []))];
        }
        return array_reverse($out);
    }

    // ------------------------------------------------------------------ usage

    /**
     * Bounded scan of stored content (pages, posts, library and Theme Builder layouts; not revisions) and the
     * preset option for gvid-/gcid- ids.
     *
     * @return array{counts: array<string, array<int, int>>, posts_scanned: int, truncated: bool}
     *         counts: id => post id (0 = presets) => occurrences
     */
    public static function usageScan(): array
    {
        global $wpdb;
        $counts = [];
        $scanned = 0;
        $truncated = false;
        try {
            $ids = $wpdb->get_col($wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE (post_content LIKE %s OR post_content LIKE %s) AND post_type NOT IN ('revision','attachment','nav_menu_item') AND post_status NOT IN ('trash','auto-draft') ORDER BY post_modified DESC LIMIT %d",
                '%' . $wpdb->esc_like('gvid-') . '%',
                '%' . $wpdb->esc_like('gcid-') . '%',
                self::SCAN_POSTS + 1
            ));
            $ids = (array) $ids;
            if (count($ids) > self::SCAN_POSTS) {
                $truncated = true;
                $ids = array_slice($ids, 0, self::SCAN_POSTS);
            }
            $bytes = 0;
            foreach ($ids as $id) {
                $content = (string) $wpdb->get_var($wpdb->prepare("SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", (int) $id));
                $bytes += strlen($content);
                foreach (Usage::countIn($content) as $ref => $n) {
                    $counts[$ref][(int) $id] = $n;
                }
                $scanned++;
                if ($bytes >= self::SCAN_MAX_BYTES) {
                    $truncated = $scanned < count($ids);
                    break;
                }
            }
            // page CSS (set_page_css) may use var(--gvid-...) / var(--gcid-...) too
            $rows = (array) $wpdb->get_results($wpdb->prepare(
                "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND (meta_value LIKE %s OR meta_value LIKE %s) LIMIT %d",
                PageCss::META,
                '%' . $wpdb->esc_like('gvid-') . '%',
                '%' . $wpdb->esc_like('gcid-') . '%',
                self::SCAN_POSTS
            ), ARRAY_A);
            foreach ($rows as $row) {
                foreach (Usage::countIn((string) ($row['meta_value'] ?? '')) as $ref => $n) {
                    $postId = (int) ($row['post_id'] ?? 0);
                    $counts[$ref][$postId] = ($counts[$ref][$postId] ?? 0) + $n;
                }
            }
            $presets = DiviPresets::available() ? DiviPresets::data() : [];
            foreach (Usage::countIn((string) json_encode($presets)) as $ref => $n) {
                $counts[$ref][0] = $n;
            }
        } catch (\Throwable $e) {
            $truncated = true;
        }
        return ['counts' => $counts, 'posts_scanned' => $scanned, 'truncated' => $truncated];
    }
}
