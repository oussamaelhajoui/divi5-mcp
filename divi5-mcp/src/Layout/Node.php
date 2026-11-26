<?php
namespace Divi5Mcp\Layout;

/**
 * One node of the block tree: a block, or a piece of free HTML between blocks.
 *
 * A node that is not dirty and has a raw source is written back verbatim.
 *
 * Attributes of parsed nodes must be changed through Layout::updateAttrs():
 * writing to $attrs directly leaves the node clean, so the serializer would
 * silently keep emitting the old raw source and drop the edit.
 */
final class Node
{
    /** @var string|null "divi/text", "core/paragraph"; null = free HTML */
    public ?string $name = null;
    /** @var \stdClass|null null when the block had no (parsable) attributes */
    public ?\stdClass $attrs = null;
    /** @var Node[] block children only, in order */
    public array $children = [];
    /** @var array<int, string|null> WordPress innerContent: string = HTML, null = next child */
    public array $inner = [];
    /** @var bool self-closing block */
    public bool $void = false;
    /** @var string original source, opener through closer; '' for new nodes */
    public string $raw = '';
    public bool $dirty = false;
    /**
     * Set by Layout on ancestors that are dirty only because their children
     * changed: their original opener (attributes included) is reused verbatim.
     */
    public bool $structureOnly = false;
    /** Set by Layout once the attributes of this node were edited. */
    public bool $attrsEdited = false;

    /**
     * New, dirty node. Void when it has no children.
     *
     * @param Node[] $children
     */
    public static function block(string $name, ?\stdClass $attrs, array $children = []): self
    {
        $node = new self();
        $node->name = $name;
        $node->attrs = $attrs;
        $node->children = array_values($children);
        $node->inner = array_fill(0, count($node->children), null);
        $node->void = count($node->children) === 0;
        $node->dirty = true;
        return $node;
    }

    public static function html(string $html): self
    {
        $node = new self();
        $node->raw = $html;
        return $node;
    }

    public function isBlock(): bool
    {
        return $this->name !== null;
    }
}
