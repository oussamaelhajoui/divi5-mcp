<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Design\DesignCleanup;
use Divi5Mcp\Presets\PresetShapes;
use Divi5Mcp\Variables\Catalogue;

/**
 * Gathers what DesignCleanup needs from the site. The usage itself comes from the scans the preset and variable
 * tools already use (DiviPresets::usage, DiviGlobals::usageScan): every stored post type except revisions,
 * attachments and menu items, so pages, posts, Theme Builder layouts, library items and canvases are all covered.
 */
final class DesignCleanupService
{
    const DEFAULT_LIMIT = 100;
    const MAX_LIMIT = 200;

    public static function presetsAvailable(): bool
    {
        return DiviPresets::available();
    }

    public static function variablesAvailable(): bool
    {
        return DiviGlobals::available();
    }

    /** One hash over presets, variables and global colours: a cleanup is bound to the state its preview showed. */
    public static function stateHash(): string
    {
        $state = self::variablesAvailable() ? DiviGlobals::state() : ['variables' => [], 'colors' => []];
        return Catalogue::hash([
            'presets' => self::presetsAvailable() ? DiviPresets::data() : [],
            'variables' => $state['variables'],
            'colors' => $state['colors'],
        ]);
    }

    /**
     * @param string[]|null $only check just these preset ids (a cleanup), or null for a page of all presets
     * @return array{rows: array, total: int, checked: int, offset: int, limit: int, next_offset: ?int, truncated: bool, missing: array}
     */
    public static function presetReport(int $offset, int $limit, ?array $only = null): array
    {
        $data = DiviPresets::data();
        $ids = array_column(PresetShapes::summary($data), 'id');
        $total = count($ids);
        $limit = max(1, min(self::MAX_LIMIT, $limit));
        $offset = max(0, $offset);
        $check = $only !== null ? array_values(array_intersect($ids, $only)) : array_slice($ids, $offset, $limit);

        $usage = [];
        $truncated = false;
        foreach ($check as $id) {
            $found = DiviPresets::usage((string) $id);
            $posts = count($found['posts']);
            $nested = array_values($found['presets']);
            $usage[(string) $id] = [
                'posts' => $posts,
                'nested_in' => $nested,
                // Only looked up when nothing else uses the preset: the id anywhere else in stored content.
                'text_posts' => $posts === 0 && count($nested) === 0 ? max(0, self::postsMentioning((string) $id) - $posts) : 0,
                'truncated' => (bool) $found['truncated'],
            ];
            $truncated = $truncated || (bool) $found['truncated'];
        }

        $catalog = SiteCatalog::instance();
        $known = $catalog->isEmpty() ? null : static function (string $module) use ($catalog): bool {
            return $catalog->knows($module);
        };
        $end = $offset + count($check);
        return [
            'rows' => DesignCleanup::presetRows($data, $usage, $known),
            'total' => $total,
            'checked' => count($check),
            'offset' => $only !== null ? 0 : $offset,
            'limit' => $limit,
            'next_offset' => $only === null && $end < $total ? $end : null,
            'truncated' => $truncated,
            'missing' => DesignCleanup::missingPresetRefs($data),
        ];
    }

    /**
     * @return array{rows: array, missing: array, posts_scanned: int, truncated: bool}
     */
    public static function variableReport(): array
    {
        $state = DiviGlobals::state();
        $scan = DiviGlobals::usageScan();
        return [
            'rows' => DesignCleanup::variableRows($state, $scan['counts']),
            'missing' => DesignCleanup::missingVariableRefs($state, $scan['counts']),
            'posts_scanned' => (int) $scan['posts_scanned'],
            'truncated' => (bool) $scan['truncated'],
        ];
    }

    /**
     * How many stored posts mention the id anywhere in their content (same post types and statuses as
     * DiviPresets::usage). A failed query counts as one, so a preset is never called unused by mistake.
     */
    private static function postsMentioning(string $id): int
    {
        global $wpdb;
        try {
            $count = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_content LIKE %s AND post_type NOT IN ('revision','attachment','nav_menu_item') AND post_status NOT IN ('trash','auto-draft')",
                '%' . $wpdb->esc_like($id) . '%'
            ));
        } catch (\Throwable $e) {
            return 1;
        }
        return $count === null ? 1 : (int) $count;
    }
}
