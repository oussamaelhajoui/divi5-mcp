<?php
namespace Divi5Mcp\Layout;

/**
 * Copies of modules, the way the Visual Builder duplicates an element (edit-post store, cloneModule): the copy is
 * identical, except that
 * - every interaction target inside it gets a new id (module.decoration.interactionTarget), and interactions inside
 *   the copy that pointed at such a target follow it, so the copy never shares a target with the original;
 * - an enabled loop gets a new loopId (module.advanced.loop.desktop.value.loopId).
 * Everything that is not touched is copied byte for byte. Pure.
 */
final class ModuleClone
{
    /**
     * @param Node[] $nodes blocks to copy (free HTML between them is ignored)
     * @param callable $newId function (): string, a fresh id for a target or a loop
     * @return array{nodes: Node[], targets: array<string, string>} targets: old target id => new target id
     */
    public static function copy(array $nodes, callable $newId): array
    {
        $source = [];
        foreach ($nodes as $node) {
            if ($node->isBlock()) {
                $source[] = BlockSerializer::serializeNode($node);
            }
        }
        // Each block is parsed on its own, so a copied divi/placeholder is never taken for a page wrapper.
        $layouts = [];
        foreach ($source as $raw) {
            $layout = Layout::fromContent("<!-- wp:divi5-mcp/copy -->\n" . $raw . "\n<!-- /wp:divi5-mcp/copy -->");
            if (!$layout->isComplete() || count($layout->roots()) !== 1 || count($layout->roots()[0]->children) !== 1) {
                throw new LayoutException('This module could not be copied safely: its stored source does not parse back to one block.');
            }
            $layouts[] = $layout;
        }

        $targets = [];
        foreach ($layouts as $layout) {
            Interactions::each($layout->roots()[0]->children, '0.', static function (Node $node, string $path) use ($layout, &$targets, $newId): void {
                if (strpos((string) $node->name, 'divi/') !== 0) {
                    return;
                }
                $patch = [];
                $old = Interactions::targetId($node);
                if ($old !== '') {
                    $targets[$old] = (string) $newId();
                    $patch['module']['decoration']['interactionTarget'] = $targets[$old];
                }
                if (self::loopId($node) !== '') {
                    $patch['module']['advanced']['loop']['desktop']['value']['loopId'] = (string) $newId();
                }
                if ($patch !== []) {
                    $layout->updateAttrs($path, $patch);
                }
            });
        }

        if ($targets !== []) {
            foreach ($layouts as $layout) {
                Interactions::each($layout->roots()[0]->children, '0.', static function (Node $node, string $path) use ($layout, $targets): void {
                    $list = Interactions::listOf($node);
                    $changed = false;
                    foreach ($list as $i => $item) {
                        $old = Interactions::targetIdOfClass((string) ($item['target']['targetClass'] ?? ''));
                        if ($old !== '' && isset($targets[$old])) {
                            $list[$i]['target']['targetClass'] = Interactions::TARGET_PREFIX . $targets[$old];
                            $changed = true;
                        }
                    }
                    if ($changed) {
                        $layout->updateAttrs($path, ['module' => ['decoration' => ['interactions' => ['desktop' => ['value' => ['interactions' => $list]]]]]]);
                    }
                });
            }
        }

        $copies = [];
        foreach ($layouts as $layout) {
            $copies[] = $layout->roots()[0]->children[0];
        }
        return ['nodes' => $copies, 'targets' => $targets];
    }

    /** The loopId of a module whose loop is enabled, '' otherwise. */
    private static function loopId(Node $node): string
    {
        $value = $node->attrs;
        foreach (['module', 'advanced', 'loop', 'desktop', 'value'] as $key) {
            if (!($value instanceof \stdClass) || !property_exists($value, $key)) {
                return '';
            }
            $value = $value->{$key};
        }
        if (!($value instanceof \stdClass) || !isset($value->enable) || $value->enable !== 'on') {
            return '';
        }
        return isset($value->loopId) && is_string($value->loopId) ? $value->loopId : '';
    }

    /**
     * A contact field id that no sibling uses: "<id>_2", "<id>_3", ... like the Visual Builder's clone filter.
     *
     * @param string[] $taken ids of the sibling fields
     */
    public static function uniqueFieldId(string $id, array $taken): string
    {
        $n = 2;
        while (in_array($id . '_' . $n, $taken, true)) {
            $n++;
        }
        return $id . '_' . $n;
    }
}
