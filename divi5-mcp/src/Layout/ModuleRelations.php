<?php
namespace Divi5Mcp\Layout;

/**
 * Container and item modules, learned from module metadata. Pure.
 *
 * A container lists its item modules in settings.childrenName (divi/accordion => [divi/accordion-item]). The structure
 * modules (section, row, column and their inner and fullwidth variants) are left out: the structure rules cover them.
 * A listed child counts as item-only (it must sit directly inside its container) when its metadata says it is a
 * child module (category "child-module", or a "parent" in its settings) or its name belongs to the container's name
 * (accordion-item of accordion, tab of tabs); a child that is also an ordinary module is only constrained inside the
 * container, not outside it.
 */
final class ModuleRelations
{
    /** @var string[] */
    const STRUCTURE = ['divi/section', 'divi/row', 'divi/column', 'divi/row-inner', 'divi/column-inner', 'divi/placeholder'];

    /** Used only when the metadata of a container has no childrenName. Small and clearly a fallback. */
    const FALLBACK_CHILDREN = [
        'divi/accordion' => 'divi/accordion-item',
        'divi/icon-list' => 'divi/icon-list-item',
        'divi/tabs' => 'divi/tab',
        'divi/slider' => 'divi/slide',
        'divi/pricing-tables' => 'divi/pricing-table',
        'divi/contact-form' => 'divi/contact-field',
        'divi/counters' => 'divi/counter',
        'divi/social-media-follow' => 'divi/social-media-follow-network',
        'divi/timeline' => 'divi/timeline-item',
        'divi/map' => 'divi/map-pin',
        'divi/video-slider' => 'divi/video-slider-item',
        'divi/post-filter' => 'divi/post-filter-item',
    ];

    public static function isStructure(string $module): bool
    {
        return in_array($module, self::STRUCTURE, true) || strpos($module, 'divi/fullwidth-') === 0;
    }

    /**
     * @param array<string, array{category?: string, parent?: bool, children?: string[]}> $info module name => facts from its metadata
     * @return array{items: array<string, string[]>, containers: array<string, string[]>}
     */
    public static function compute(array $info): array
    {
        $items = [];
        $containers = [];
        foreach ($info as $name => $facts) {
            $name = (string) $name;
            if (self::isStructure($name) || !isset($facts['children']) || !is_array($facts['children'])) {
                continue;
            }
            $children = array_values(array_unique(array_filter(array_map('strval', $facts['children']), static function (string $child): bool {
                return $child !== '' && !self::isStructure($child);
            })));
            if (count($children) === 0) {
                continue;
            }
            $items[$name] = $children;
            foreach ($children as $child) {
                $childFacts = isset($info[$child]) && is_array($info[$child]) ? $info[$child] : [];
                if (self::itemOnly($name, $child, $childFacts)) {
                    $containers[$child][] = $name;
                }
            }
        }
        return ['items' => $items, 'containers' => $containers];
    }

    /** @param array{category?: string, parent?: bool} $childFacts */
    private static function itemOnly(string $container, string $child, array $childFacts): bool
    {
        if (isset($childFacts['category']) && stripos((string) $childFacts['category'], 'child') !== false) {
            return true;
        }
        if (!empty($childFacts['parent'])) {
            return true;
        }
        return strpos($child, $container . '-') === 0 || $child . 's' === $container;
    }
}
