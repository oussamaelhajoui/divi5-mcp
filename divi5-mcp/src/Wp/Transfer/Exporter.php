<?php
namespace Divi5Mcp\Wp\Transfer;

use Divi5Mcp\Layout\Layout;
use Divi5Mcp\Presets\PresetShapes;
use Divi5Mcp\ThemeBuilder\TemplateView;
use Divi5Mcp\Tools\ContentTools;
use Divi5Mcp\Transfer\Bundle;
use Divi5Mcp\Wp\Acf\Acf;
use Divi5Mcp\Wp\ComponentStore;
use Divi5Mcp\Wp\DesignSystem;
use Divi5Mcp\Wp\DiviGlobals;
use Divi5Mcp\Wp\DiviPresets;
use Divi5Mcp\Wp\PageStore;
use Divi5Mcp\Wp\ThemeBuilderStore;

/**
 * Builds the payload of a bundle from this site, one part at a time, through the same readers the tools use
 * (DiviGlobals, DiviPresets, ThemeBuilderStore, PageStore, DesignSystem, Acf). No users, no settings, no secrets.
 */
final class Exporter
{
    /** Part name => method. A new part (for example "canvases") is added here and in Importer::PARTS. */
    const PARTS = [
        'variables' => 'variables',
        'presets' => 'presets',
        'library' => 'library',
        'theme_builder' => 'themeBuilder',
        'design_system' => 'designSystem',
        'acf_field_groups' => 'fieldGroups',
    ];

    /**
     * @param string[] $parts part names to include
     * @return array{payload: array, counts: array<string, int>, notes: string[], media: string[]}
     */
    public static function build(array $parts): array
    {
        $notes = [];
        $out = [];
        $counts = [];
        foreach (self::PARTS as $name => $method) {
            if (!in_array($name, $parts, true)) {
                continue;
            }
            try {
                $data = self::$method($notes);
            } catch (\Throwable $e) {
                $notes[] = sprintf('Part "%s" was left out: %s', $name, $e->getMessage());
                continue;
            }
            if ($data === null) {
                continue;
            }
            $out[$name] = ['version' => Bundle::PARTS[$name], 'data' => $data['data']];
            $counts[$name] = $data['count'];
        }
        $report = ['emails' => 0, 'secrets' => 0];
        $out = Bundle::neutral($out, self::siteUrls(), $report);
        if ($report['emails'] > 0) {
            $notes[] = sprintf('%d e-mail address(es) were replaced by %s: set them again on the other site.', $report['emails'], Bundle::EMAIL);
        }
        if ($report['secrets'] > 0) {
            $notes[] = sprintf('%d value(s) under keys that look like credentials (API keys, tokens, passwords) were emptied: enter them again on the other site.', $report['secrets']);
        }
        $media = Bundle::mediaRefs($out);
        $payload = [
            'created' => gmdate('Y-m-d\TH:i:s\Z'),
            'source' => [
                'plugin_version' => defined('DIVI5_MCP_VERSION') ? (string) constant('DIVI5_MCP_VERSION') : '',
                'divi_version' => (string) ContentTools::diviVersion(),
                'wordpress_version' => (string) get_bloginfo('version'),
            ],
            'parts' => $out === [] ? new \stdClass() : $out,
            'media' => $media,
            'notes' => $notes,
        ];
        return ['payload' => $payload, 'counts' => $counts, 'notes' => $notes, 'media' => $media];
    }

    /** @return string[] this site's addresses with http and https */
    public static function siteUrls(): array
    {
        $urls = [];
        foreach ([home_url(), site_url()] as $url) {
            $url = rtrim((string) $url, '/');
            if ($url === '') {
                continue;
            }
            $bare = (string) preg_replace('~^https?://~i', '', $url);
            $urls[] = 'https://' . $bare;
            $urls[] = 'http://' . $bare;
        }
        return array_values(array_unique($urls));
    }

    private static function variables(array &$notes): ?array
    {
        if (!DiviGlobals::available()) {
            $notes[] = 'Part "variables" was left out: Divi\'s global data is not available on this site.';
            return null;
        }
        $state = DiviGlobals::state();
        $colors = [];
        $skipped = 0;
        foreach ($state['colors'] as $id => $color) {
            if ((string) ($color['status'] ?? 'active') !== 'active') {
                $skipped++;
                continue;
            }
            $colors[] = ['id' => (string) $id, 'label' => (string) ($color['label'] ?? ''), 'color' => (string) ($color['color'] ?? '')];
        }
        $variables = [];
        $count = count($colors);
        foreach ($state['variables'] as $group => $items) {
            if (!in_array($group, Bundle::VARIABLE_GROUPS, true)) {
                continue;
            }
            $variables[$group] = [];
            foreach ($items as $id => $item) {
                if ((string) ($item['status'] ?? 'active') !== 'active' || !is_scalar($item['value'] ?? '')) {
                    $skipped++;
                    continue;
                }
                $variables[$group][] = ['id' => (string) $id, 'label' => (string) ($item['label'] ?? ''), 'value' => (string) ($item['value'] ?? '')];
                $count++;
            }
        }
        if ($skipped > 0) {
            $notes[] = sprintf('%d archived or inactive variable(s) and colour(s) were not exported.', $skipped);
        }
        return ['data' => ['colors' => $colors, 'variables' => $variables === [] ? new \stdClass() : $variables], 'count' => $count];
    }

    private static function presets(array &$notes): ?array
    {
        if (!DiviPresets::available()) {
            $notes[] = 'Part "presets" was left out: Divi\'s presets are not available on this site.';
            return null;
        }
        $data = DiviPresets::data();
        $out = [];
        // Group presets first: element presets can nest them.
        foreach (['group' => 'group', 'module' => 'element'] as $bucket => $kind) {
            foreach ((array) ($data[$bucket] ?? []) as $sub => $record) {
                foreach (is_array($record) && isset($record['items']) && is_array($record['items']) ? $record['items'] : [] as $id => $item) {
                    if (!is_array($item) || !PresetShapes::isValidId((string) $id) || !isset($item['attrs']) || !is_array($item['attrs'])) {
                        continue;
                    }
                    $row = [
                        'kind' => $kind,
                        'module_or_group' => (string) $sub,
                        'id' => (string) $id,
                        'name' => (string) ($item['name'] ?? ''),
                        'attrs' => $item['attrs'] === [] ? new \stdClass() : $item['attrs'],
                        'default' => (string) ($record['default'] ?? '') === (string) $id,
                    ];
                    if ($kind === 'group') {
                        $row['group_id'] = (string) ($item['groupId'] ?? '');
                        $row['module_name'] = (string) ($item['moduleName'] ?? '');
                    } else {
                        $nested = [];
                        foreach (isset($item['groupPresets']) && is_array($item['groupPresets']) ? $item['groupPresets'] : [] as $groupId => $ref) {
                            $presetId = is_array($ref) && isset($ref['presetId']) ? $ref['presetId'] : null;
                            $presetId = is_array($presetId) ? (string) reset($presetId) : (string) $presetId;
                            if ($presetId !== '' && PresetShapes::isValidId($presetId)) {
                                $nested[(string) $groupId] = $presetId;
                            }
                        }
                        if ($nested !== []) {
                            $row['group_presets'] = $nested;
                        }
                    }
                    $out[] = $row;
                }
            }
        }
        return ['data' => $out, 'count' => count($out)];
    }

    /** The layout of a post as create_page takes it, null when it cannot be read completely. */
    private static function layoutOf(int $postId): ?array
    {
        $post = get_post($postId);
        if (!$post || !PageStore::isAllowedType((string) $post->post_type)) {
            return null;
        }
        $layout = Layout::fromContent((string) $post->post_content);
        if (!$layout->isComplete()) {
            return null;
        }
        return Bundle::specFromOutline($layout->outline(true));
    }

    private static function library(array &$notes): ?array
    {
        $query = new \WP_Query([
            'post_type' => ComponentStore::POST_TYPE,
            'post_status' => 'publish',
            'posts_per_page' => Bundle::LIMITS['library'] + 1,
            'orderby' => 'ID',
            'order' => 'ASC',
            'no_found_rows' => true,
        ]);
        $out = [];
        foreach ($query->posts as $post) {
            if (count($out) >= Bundle::LIMITS['library']) {
                $notes[] = sprintf('Only the first %d published library items were exported.', Bundle::LIMITS['library']);
                break;
            }
            $layout = self::layoutOf((int) $post->ID);
            if ($layout === null || $layout === []) {
                $notes[] = sprintf('Library item %d ("%s") was left out: it is empty or could not be parsed.', $post->ID, (string) $post->post_title);
                continue;
            }
            $type = ComponentStore::term((int) $post->ID, 'layout_type');
            $out[] = [
                'ref' => (int) $post->ID,
                'title' => (string) $post->post_title,
                'type' => in_array($type, Bundle::LIBRARY_TYPES, true) ? $type : 'layout',
                'scope' => ComponentStore::isComponent((int) $post->ID) ? 'global' : 'non_global',
                'layout' => $layout,
            ];
        }
        return ['data' => $out, 'count' => count($out)];
    }

    private static function themeBuilder(array &$notes): ?array
    {
        $state = ThemeBuilderStore::state();
        $views = ThemeBuilderStore::views($state);
        // The default template first: other templates can share ("global") its layouts.
        usort($views, static function (array $a, array $b): int {
            return ($b['default'] ? 1 : 0) - ($a['default'] ? 1 : 0);
        });
        $out = [];
        foreach (array_slice($views, 0, Bundle::LIMITS['theme_builder']) as $view) {
            $areas = [];
            foreach (TemplateView::AREAS as $area) {
                $mode = TemplateView::areaMode($views, $view, $area);
                $enabled = (bool) $view['layouts'][$area]['enabled'];
                if ($mode === 'theme') {
                    $areas[$area] = ['mode' => 'theme'];
                } elseif ($mode === 'hidden') {
                    $areas[$area] = ['mode' => 'none'];
                } elseif ($mode === 'global') {
                    $areas[$area] = ['mode' => 'global', 'enabled' => $enabled];
                } else {
                    $layout = self::layoutOf((int) $view['layouts'][$area]['id']);
                    if ($layout === null) {
                        $notes[] = sprintf('Template "%s": the %s layout could not be read and was left out (the area keeps the theme\'s own).', (string) $view['title'], $area);
                        $areas[$area] = ['mode' => 'theme'];
                    } else {
                        $areas[$area] = ['mode' => 'custom', 'layout' => $layout, 'enabled' => $enabled];
                    }
                }
            }
            $out[] = [
                'ref' => (int) $view['id'],
                'title' => (string) $view['title'],
                'default' => (bool) $view['default'],
                'enabled' => (bool) $view['enabled'],
                'use_on' => array_values($view['use_on']),
                'exclude_from' => array_values($view['exclude_from']),
                'areas' => $areas,
            ];
        }
        if (count($out) > 0) {
            $notes[] = 'Theme Builder conditions that point at one page, post or term by ID are dropped on import when that ID does not exist on the other site.';
        }
        return ['data' => $out, 'count' => count($out)];
    }

    private static function designSystem(array &$notes): ?array
    {
        $values = DesignSystem::values();
        if (count($values) === 0) {
            $notes[] = 'Part "design_system" was left out: no design system is configured on this site.';
            return null;
        }
        $notes[] = 'The design system is exported without its links to Divi variables: run apply_design_system_to_divi on the other site after the import.';
        return ['data' => $values, 'count' => count($values)];
    }

    private static function fieldGroups(array &$notes): ?array
    {
        if (Acf::plugin() === null) {
            $notes[] = 'Part "acf_field_groups" was left out: no custom fields plugin (ACF or SCF) is active on this site.';
            return null;
        }
        $out = [];
        foreach (Acf::definitions() as $entry) {
            $out[] = $entry['definition'];
            if (count($entry['left_out']) > 0) {
                $notes[] = sprintf('Field group "%s": fields of types this plugin does not handle were left out: %s.', (string) $entry['definition']['title'], implode(', ', $entry['left_out']));
            }
        }
        return ['data' => $out, 'count' => count($out)];
    }
}
