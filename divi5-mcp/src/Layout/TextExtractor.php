<?php
namespace Divi5Mcp\Layout;

/**
 * Reads the human-visible text out of a layout, so an edit that silently
 * throws text away can be detected.
 */
final class TextExtractor
{
    private const KEY = 'innerContent';

    /**
     * @param Node[] $roots
     * @return string[] unique texts in document order
     */
    public static function texts(array $roots): array
    {
        $found = [];
        self::collectNodes($roots, $found);
        return array_values(array_unique($found));
    }

    /**
     * @param Node[] $oldRoots
     * @param Node[] $newRoots
     * @return string[] texts of the old layout that appear nowhere in the new one
     */
    public static function dropped(array $oldRoots, array $newRoots): array
    {
        $haystack = implode("\n", self::texts($newRoots));
        $dropped = [];
        foreach (self::texts($oldRoots) as $text) {
            if (strpos($haystack, $text) === false) {
                $dropped[] = $text;
            }
        }
        return $dropped;
    }

    /**
     * @param Node[] $nodes
     * @param string[] $found
     */
    private static function collectNodes(array $nodes, array &$found): void
    {
        foreach ($nodes as $node) {
            if (!$node->isBlock()) {
                // Free HTML between blocks (top level).
                self::collectHtml($node->raw, $found);
                continue;
            }
            if ($node->attrs !== null) {
                self::collectValue($node->attrs, false, $found);
            }
            if (strpos((string) $node->name, 'divi/') !== 0) {
                // Non-Divi blocks (core/paragraph, ...) keep their text in their own HTML.
                foreach ($node->inner as $piece) {
                    if (is_string($piece)) {
                        self::collectHtml($piece, $found);
                    }
                }
            }
            self::collectNodes($node->children, $found);
        }
    }

    /** @param string[] $found */
    private static function collectHtml(string $html, array &$found): void
    {
        $text = self::normalize($html);
        if ($text !== '' && self::isProse($text)) {
            $found[] = $text;
        }
    }

    /**
     * @param mixed $value
     * @param string[] $found
     */
    private static function collectValue($value, bool $inside, array &$found): void
    {
        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
        }
        if (is_array($value)) {
            foreach ($value as $key => $child) {
                self::collectValue($child, $inside || (string) $key === self::KEY, $found);
            }
            return;
        }
        if ($inside && is_string($value) && self::isProse($value)) {
            $text = self::normalize($value);
            if ($text !== '') {
                $found[] = $text;
            }
        }
    }

    /** Links, anchors, paths and symbol-only values are not prose. */
    private static function isProse(string $value): bool
    {
        $value = trim($value);
        if (preg_match('#^(https?:)?//#i', $value) || preg_match('#^(/|\#|mailto:|tel:)#i', $value)) {
            return false;
        }
        return preg_match('/\p{L}/u', $value) === 1;
    }

    private static function normalize(string $html): string
    {
        // Block-level tags separate words; inline tags (<b>, <a>) must not.
        $html = preg_replace('#</?(?:p|br|div|li|ul|ol|h[1-6]|tr|td|th|table|blockquote)\b[^>]*>#i', ' ', $html);
        $text = html_entity_decode(strip_tags((string) $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $squashed = preg_replace('/[\s\x{00A0}]+/u', ' ', $text);
        if ($squashed === null) {
            $squashed = preg_replace('/\s+/', ' ', $text);
        }
        return trim((string) $squashed);
    }
}
