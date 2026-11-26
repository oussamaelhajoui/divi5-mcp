<?php
namespace Divi5Mcp\Variables;

use Divi5Mcp\Layout\Node;

/** Finds references to variables and global colours in stored content and in parsed layouts. Pure. */
final class Usage
{
    /** An id not glued to a preceding word, or right after an escaped quote (" in block comments). */
    const PATTERN = '/(?:(?<=u0022)|(?<![A-Za-z0-9_]))(g[cv]id-[A-Za-z0-9_-]+)/';

    /**
     * Counts every gvid-/gcid- id in raw post content (any quote encoding: the id characters never need escaping).
     *
     * @return array<string, int>
     */
    public static function countIn(string $content): array
    {
        $counts = [];
        // block comments may carry "--" as -- (BlockSerializer): decode it so var(--gvid-...) is seen
        $content = str_ireplace('\\u002d', '-', $content);
        if (strpos($content, 'id-') === false || preg_match_all(self::PATTERN, $content, $m) === false) {
            return $counts;
        }
        foreach ($m[1] as $id) {
            $id = rtrim($id, '-_');
            $counts[$id] = ($counts[$id] ?? 0) + 1;
        }
        return $counts;
    }

    /**
     * Colours and variables whose own value points at $id (nested colours, variables aliasing variables).
     *
     * @param array{variables: array, colors: array} $state
     * @return string[]
     */
    public static function aliasesOf(array $state, string $id): array
    {
        $out = [];
        foreach ((array) ($state['colors'] ?? []) as $other => $item) {
            if ((string) $other !== $id && is_array($item) && (string) ($item['status'] ?? 'active') === 'active' && isset(self::countIn((string) ($item['color'] ?? ''))[$id])) {
                $out[] = (string) $other;
            }
        }
        foreach ((array) ($state['variables'] ?? []) as $items) {
            foreach ((array) $items as $other => $item) {
                $value = is_array($item) ? ($item['value'] ?? '') : '';
                $text = is_scalar($value) ? (string) $value : (string) json_encode($value);
                if ((string) $other !== $id && is_array($item) && (string) ($item['status'] ?? 'active') !== 'archived' && isset(self::countIn($text)[$id])) {
                    $out[] = (string) $other;
                }
            }
        }
        return $out;
    }

    /**
     * The node paths (as get_page shows them) whose attributes mention one of the ids.
     *
     * @param Node[] $roots
     * @param string[] $ids
     * @return array<string, string[]> id => paths
     */
    public static function pathsIn(array $roots, array $ids): array
    {
        $found = [];
        $blocks = array_values(array_filter($roots, static function (Node $n): bool {
            return $n->isBlock();
        }));
        foreach ($blocks as $i => $node) {
            self::walk($node, (string) $i, $ids, $found);
        }
        return $found;
    }

    private static function walk(Node $node, string $path, array $ids, array &$found): void
    {
        if ($node->attrs !== null) {
            $json = (string) json_encode($node->attrs, JSON_UNESCAPED_SLASHES);
            foreach (array_keys(self::countIn($json)) as $id) {
                if (in_array($id, $ids, true)) {
                    $found[$id][] = $path;
                }
            }
        }
        $i = 0;
        foreach ($node->children as $child) {
            if ($child->isBlock()) {
                self::walk($child, $path . '.' . $i, $ids, $found);
                $i++;
            }
        }
    }
}
