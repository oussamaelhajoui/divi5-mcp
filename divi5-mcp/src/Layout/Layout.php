<?php
namespace Divi5Mcp\Layout;

/**
 * A Divi page as an editable tree on top of the lossless parser/serializer.
 *
 * Nodes are addressed by path: zero-based block indexes joined by dots
 * ("0.2.1" = second child of the third child of the first root). Only the
 * touched nodes and their ancestors are marked dirty; everything else is
 * written back byte for byte.
 */
final class Layout
{
    private const WRAPPER = 'divi/placeholder';

    /** @var Node[] top-level nodes including free HTML */
    private array $top;
    private ?Node $wrapper = null;
    private int $pcreError = PREG_NO_ERROR;
    private ?int $malformedAt = null;

    /** @param Node[] $top */
    private function __construct(array $top, int $pcreError, ?int $malformedAt)
    {
        $this->top = $top;
        $this->pcreError = $pcreError;
        $this->malformedAt = $malformedAt;
        $this->detectWrapper();
    }

    public static function fromContent(string $content): self
    {
        $pcreError = PREG_NO_ERROR;
        $malformedAt = null;
        $top = BlockParser::parseChecked($content, $pcreError, $malformedAt);
        return new self($top, $pcreError, $malformedAt);
    }

    /**
     * False when the tokenizer failed or the block structure is malformed
     * (unclosed opener, stray or mismatched closer); the content still
     * round-trips but cannot be edited.
     */
    public function isComplete(): bool
    {
        return $this->pcreError === PREG_NO_ERROR && $this->malformedAt === null;
    }

    /** Why the layout is incomplete, or null when it is complete. */
    public function incompleteReason(): ?string
    {
        if ($this->pcreError !== PREG_NO_ERROR) {
            return 'PCRE error ' . $this->pcreError;
        }
        if ($this->malformedAt !== null) {
            return 'unclosed or mismatched block near byte ' . $this->malformedAt;
        }
        return null;
    }

    /**
     * Every top-level node, free HTML included, in document order.
     *
     * @return Node[]
     */
    public function topNodes(): array
    {
        return $this->top;
    }

    private function assertComplete(): void
    {
        $reason = $this->incompleteReason();
        if ($reason !== null) {
            throw new LayoutException('This page could not be parsed completely (' . $reason . '), so it cannot be edited safely.');
        }
    }

    /** A block whose original opener carried attributes that are not valid JSON. */
    private static function hasUnparsableAttrs(Node $node): bool
    {
        if ($node->raw === '' || $node->attrs !== null || $node->attrsEdited || !$node->isBlock()) {
            return false;
        }
        if (preg_match(BlockParser::TOKEN, $node->raw, $m, PREG_OFFSET_CAPTURE) !== 1 || $m[0][1] !== 0) {
            return false;
        }
        return isset($m['attrs']) && $m[0][0] !== '' && $m['attrs'][0] !== '';
    }

    private static function unparsableAttrsError(Node $node, string $path): LayoutException
    {
        return new LayoutException('Block "' . $path . '" (' . $node->name . ') has attributes that are not valid JSON, so it can only have its attributes replaced (replace=true) or be deleted.');
    }

    public function toContent(): string
    {
        return BlockSerializer::serialize($this->top);
    }

    public function isWrapped(): bool
    {
        return $this->wrapper !== null;
    }

    /** @return Node[] */
    public function roots(): array
    {
        if ($this->wrapper !== null) {
            return $this->wrapper->children;
        }
        $roots = [];
        foreach ($this->top as $node) {
            if ($node->isBlock()) {
                $roots[] = $node;
            }
        }
        return $roots;
    }

    public function find(string $path): Node
    {
        return $this->resolve($path)['node'];
    }

    public function hashOf(string $path): string
    {
        return self::hashNode($this->find($path));
    }

    public function contentHash(): string
    {
        return substr(sha1($this->toContent()), 0, 10);
    }

    /**
     * @param mixed $patch object (json_decode without assoc) or associative array
     */
    public function updateAttrs(string $path, $patch, bool $replace = false): void
    {
        $this->assertComplete();
        $target = $this->resolve($path);
        $node = $target['node'];

        if (strpos((string) $node->name, 'divi/') !== 0) {
            throw new LayoutException('Attributes can only be changed on Divi blocks; "' . $node->name . '" at path "' . $path . '" is not one.');
        }
        if (!$replace && self::hasUnparsableAttrs($node)) {
            throw self::unparsableAttrsError($node, $path);
        }
        if ($replace) {
            $attrs = Values::normalize($patch);
            if (!($attrs instanceof \stdClass)) {
                throw new LayoutException('Attributes must be an object (key/value pairs), not a list or a single value.');
            }
        } else {
            $attrs = Values::mergePatch($node->attrs, $patch);
        }

        $node->attrs = $attrs;
        $node->dirty = true;
        $node->attrsEdited = true;
        $node->structureOnly = false;
        $this->markChanged($target['above']);
    }

    /**
     * @return string path of the inserted node
     */
    public function insert(?string $parentPath, int $index, Node $node): string
    {
        $this->assertComplete();
        if (!$node->isBlock()) {
            throw new LayoutException('Only blocks can be inserted, not free HTML.');
        }
        $parentPath = self::normalizeParentPath($parentPath);
        $parent = null;
        $chain = [];
        if ($parentPath !== null) {
            $target = $this->resolve($parentPath);
            $parent = $target['node'];
            $chain = array_merge($target['above'], [$parent]);
        }
        $this->assertEditable($parent, $parentPath);
        $this->assertCanGainChildren($parent, $parentPath);
        $at = self::checkIndex($index, count($this->childrenOf($parent)), $parentPath);

        $this->spliceIn($parent, $at, $node);
        $this->markChanged($chain);
        $this->detectWrapper();

        return ($parentPath === null ? '' : $parentPath . '.') . $at;
    }

    /**
     * Moves a node. $index is the position in the destination's children after
     * the node has been taken out (-1 = last); $toParentPath is read in the tree
     * as it is before the move.
     *
     * @return string new path of the node
     */
    public function move(string $path, ?string $toParentPath, int $index): string
    {
        $this->assertComplete();
        $source = $this->resolve($path);
        $node = $source['node'];
        $toParentPath = self::normalizeParentPath($toParentPath);

        $destination = null;
        $destinationChain = [];
        if ($toParentPath !== null) {
            $target = $this->resolve($toParentPath);
            $destination = $target['node'];
            $destinationChain = array_merge($target['above'], [$destination]);
            foreach ($destinationChain as $candidate) {
                if ($candidate === $node) {
                    throw new LayoutException('Cannot move node "' . $path . '" into itself or into its own subtree ("' . $toParentPath . '").');
                }
            }
        }
        $this->assertEditable($destination, $toParentPath);
        $this->assertCanGainChildren($destination, $toParentPath);

        $remaining = count($this->childrenOf($destination)) - ($source['parent'] === $destination ? 1 : 0);
        $at = self::checkIndex($index, $remaining, $toParentPath);

        $this->removeAt($source['parent'], $source['index']);
        $this->spliceIn($destination, $at, $node);
        $this->markChanged($source['above']);
        $this->markChanged($destinationChain);
        $this->detectWrapper();

        $newPath = $this->pathOf($node, $this->roots(), '');
        if ($newPath === null) {
            throw new LayoutException('Internal error: moved node not found.');
        }
        return $newPath;
    }

    public function delete(string $path): void
    {
        $this->assertComplete();
        $target = $this->resolve($path);
        $this->removeAt($target['parent'], $target['index']);
        $this->markChanged($target['above']);
        $this->detectWrapper();
    }

    /**
     * Replaces the whole content.
     *
     * @param Node[] $nodes
     */
    public function replaceRoots(array $nodes, bool $wrap): void
    {
        $this->assertComplete();
        $nodes = array_values($nodes);
        if ($wrap) {
            $wrapper = Node::block(self::WRAPPER, null, $nodes);
            $wrapper->void = false;
            $this->top = [$wrapper];
        } else {
            $top = [];
            foreach ($nodes as $i => $node) {
                if ($i > 0) {
                    $top[] = Node::html("\n\n");
                }
                $top[] = $node;
            }
            $this->top = $top;
        }
        $this->detectWrapper();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function outline(bool $withAttrs = true, int $maxDepth = 99, ?string $fromPath = null): array
    {
        if ($fromPath === null || $fromPath === '') {
            $entries = [];
            foreach ($this->roots() as $i => $node) {
                $entries[] = $this->outlineNode($node, (string) $i, $withAttrs, $maxDepth, 1);
            }
            return $entries;
        }
        $node = $this->find($fromPath);
        return [$this->outlineNode($node, $fromPath, $withAttrs, $maxDepth, 1)];
    }

    /** @return array<string, mixed> */
    private function outlineNode(Node $node, string $path, bool $withAttrs, int $maxDepth, int $depth): array
    {
        $entry = ['path' => $path, 'module' => $node->name, 'hash' => self::hashNode($node)];
        if ($withAttrs) {
            $entry['attrs'] = $node->attrs !== null ? Values::fromJson($node->attrs) : new \stdClass(); // deep copy, [] stays []
        }
        if ($depth >= $maxDepth) {
            $entry['children_count'] = count($node->children);
        } elseif (count($node->children) > 0) {
            $entry['children'] = [];
            foreach ($node->children as $i => $child) {
                $entry['children'][] = $this->outlineNode($child, $path . '.' . $i, $withAttrs, $maxDepth, $depth + 1);
            }
        }
        return $entry;
    }

    private static function hashNode(Node $node): string
    {
        return substr(sha1(BlockSerializer::serializeNode($node)), 0, 10);
    }

    private function detectWrapper(): void
    {
        $this->wrapper = null;
        $blocks = [];
        foreach ($this->top as $node) {
            if ($node->isBlock()) {
                $blocks[] = $node;
            } elseif (trim($node->raw) !== '') {
                return;
            }
        }
        if (count($blocks) === 1 && $blocks[0]->name === self::WRAPPER) {
            $this->wrapper = $blocks[0];
        }
    }

    private static function normalizeParentPath(?string $path): ?string
    {
        return ($path === null || $path === '') ? null : $path;
    }

    /**
     * @return array{node: Node, parent: ?Node, index: int, above: Node[]}
     *         above: every node above the target, outermost first (its parent is the last); the wrapper is not included
     */
    private function resolve(string $path): array
    {
        if (!preg_match('/^(0|[1-9][0-9]*)(\.(0|[1-9][0-9]*))*\z/', $path)) {
            throw new LayoutException('Invalid path "' . $path . '": expected block indexes separated by dots, for example "0" or "0.2.1".');
        }

        $list = $this->roots();
        $walked = [];
        $above = [];
        $node = null;
        $index = 0;
        foreach (explode('.', $path) as $segment) {
            $index = (int) $segment;
            if (!isset($list[$index])) {
                throw new LayoutException($this->rangeMessage($path, $node, $walked, count($list)));
            }
            if ($node !== null) {
                $above[] = $node;
            }
            $node = $list[$index];
            $walked[] = $segment;
            $list = $node->children;
        }

        return ['node' => $node, 'parent' => $above === [] ? null : $above[count($above) - 1], 'index' => $index, 'above' => $above];
    }

    /** @param string[] $walked */
    private function rangeMessage(string $path, ?Node $parent, array $walked, int $count): string
    {
        if ($parent === null) {
            return $count === 0
                ? 'No node at path "' . $path . '": the layout has no nodes.'
                : 'No node at path "' . $path . '": the layout has ' . $count . ' root node' . ($count === 1 ? '' : 's') . ' (valid: 0' . ($count > 1 ? ' – ' . ($count - 1) : '') . ').';
        }
        $label = 'node "' . implode('.', $walked) . '" (' . $parent->name . ')';
        if ($count === 0) {
            return 'No node at path "' . $path . '": ' . $label . ' has no children.';
        }
        $prefix = implode('.', $walked) . '.';
        return 'No node at path "' . $path . '": ' . $label . ' has ' . $count . ' ' . ($count === 1 ? 'child' : 'children')
            . ' (valid: ' . $prefix . '0' . ($count > 1 ? ' – ' . $prefix . ($count - 1) : '') . ').';
    }

    private function assertEditable(?Node $parent, ?string $path): void
    {
        if ($parent !== null && strpos((string) $parent->name, 'divi/') !== 0) {
            throw new LayoutException('Structure can only be edited inside Divi blocks; "' . $parent->name . '" at path "' . $path . '" is not one.');
        }
    }

    private static function checkIndex(int $index, int $count, ?string $parentPath): int
    {
        if ($index === -1) {
            return $count;
        }
        if ($index < 0 || $index > $count) {
            throw new LayoutException('Index ' . $index . ' is out of range for ' . ($parentPath === null ? 'the root level' : 'the children of "' . $parentPath . '"')
                . ' (valid: 0 – ' . $count . ', or -1 to append).');
        }
        return $index;
    }

    /** @return Node[] block children of $parent, or the roots when null */
    private function childrenOf(?Node $parent): array
    {
        return $parent === null ? $this->roots() : $parent->children;
    }

    private function spliceIn(?Node $parent, int $index, Node $node): void
    {
        if ($parent !== null || $this->wrapper !== null) {
            $container = $parent !== null ? $parent : $this->wrapper;
            $children = $container->children;
            array_splice($children, $index, 0, [$node]);
            self::setChildren($container, $children);
            return;
        }
        array_splice($this->top, $this->topPosition($index), 0, [$node]);
    }

    private function removeAt(?Node $parent, int $index): void
    {
        if ($parent !== null || $this->wrapper !== null) {
            $container = $parent !== null ? $parent : $this->wrapper;
            self::removeChild($container, $index);
            return;
        }
        array_splice($this->top, $this->topPosition($index), 1);
    }

    /**
     * Takes one child out of a parent without touching the HTML around the
     * remaining children: only the matching null is dropped from inner.
     */
    private static function removeChild(Node $parent, int $index): void
    {
        array_splice($parent->children, $index, 1);
        $seen = 0;
        foreach ($parent->inner as $position => $piece) {
            if ($piece !== null) {
                continue;
            }
            if ($seen === $index) {
                array_splice($parent->inner, $position, 1);
                return;
            }
            $seen++;
        }
    }

    /** Re-encoding the opener of a void block with unparsable attributes, or rebuilding a parent that holds real HTML between its children, would lose content. */
    private function assertCanGainChildren(?Node $parent, ?string $path): void
    {
        $container = $parent !== null ? $parent : $this->wrapper;
        if ($container !== null && $container->void && self::hasUnparsableAttrs($container)) {
            throw self::unparsableAttrsError($container, $path === null ? '(page wrapper)' : $path);
        }
        if ($container !== null) {
            foreach ($container->inner as $piece) {
                if ($piece !== null && trim($piece) !== '') {
                    throw new LayoutException('Block "' . ($path === null ? '(page wrapper)' : $path) . '" (' . $container->name . ') contains HTML between its child modules, which this change would drop. Edit that part in the Visual Builder, or rebuild the page with replace_page.');
                }
            }
        }
    }

    /** Position in $top of the block with the given block index (end of $top when past the last). */
    private function topPosition(int $blockIndex): int
    {
        $seen = 0;
        foreach ($this->top as $position => $node) {
            if ($node->isBlock()) {
                if ($seen === $blockIndex) {
                    return $position;
                }
                $seen++;
            }
        }
        return count($this->top);
    }

    /** @param Node[] $children */
    private static function setChildren(Node $parent, array $children): void
    {
        $parent->children = array_values($children);
        $parent->inner = array_fill(0, count($parent->children), null);
        $parent->void = false;
    }

    /**
     * Marks nodes (and the wrapper) as dirty because something below them changed.
     *
     * @param Node[] $nodes
     */
    private function markChanged(array $nodes): void
    {
        if ($this->wrapper !== null) {
            $nodes[] = $this->wrapper;
        }
        foreach ($nodes as $node) {
            $node->dirty = true;
            if (!$node->attrsEdited) {
                $node->structureOnly = true;
            }
        }
    }

    /** @param Node[] $list */
    private function pathOf(Node $needle, array $list, string $prefix): ?string
    {
        foreach ($list as $i => $node) {
            $path = $prefix . $i;
            if ($node === $needle) {
                return $path;
            }
            $found = $this->pathOf($needle, $node->children, $path . '.');
            if ($found !== null) {
                return $found;
            }
        }
        return null;
    }
}
