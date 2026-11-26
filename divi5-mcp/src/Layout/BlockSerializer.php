<?php
namespace Divi5Mcp\Layout;

/**
 * Writes a Node tree back to block markup. Clean nodes come back as their
 * raw source, so untouched content is byte-identical.
 */
final class BlockSerializer
{
    /** @param Node[] $nodes */
    public static function serialize(array $nodes): string
    {
        $out = '';
        foreach ($nodes as $node) {
            $out .= self::serializeNode($node);
        }
        return $out;
    }

    public static function serializeNode(Node $node): string
    {
        if ($node->name === null || (!$node->dirty && $node->raw !== '')) {
            return $node->raw;
        }

        $name = strpos($node->name, 'core/') === 0 ? substr($node->name, 5) : $node->name;
        $opener = self::reusableOpener($node);
        if ($opener === null) {
            $opener = '<!-- wp:' . $name;
            if ($node->attrs !== null && count(get_object_vars($node->attrs)) > 0) {
                $encoded = self::encodeAttrs($node->attrs);
                $opener .= ' ' . $encoded;
                $opener .= $node->void ? ' /-->' : ' -->';
                self::assertStorable($node, $opener, $encoded);
            } else {
                $opener .= $node->void ? ' /-->' : ' -->';
            }
        }

        if ($node->void) {
            return $opener;
        }

        $out = $opener;
        $next = 0;
        foreach ($node->inner as $piece) {
            if ($piece === null) {
                if (isset($node->children[$next])) {
                    $out .= self::serializeNode($node->children[$next]);
                }
                $next++;
            } else {
                $out .= $piece;
            }
        }
        // Children that inner does not reference (should not happen) are not lost.
        for ($i = $next; $i < count($node->children); $i++) {
            $out .= self::serializeNode($node->children[$i]);
        }

        return $out . '<!-- /wp:' . $name . ' -->';
    }

    /** Same escaping as WordPress serialize_block_attributes(). */
    public static function encodeAttrs(\stdClass $attrs): string
    {
        $json = json_encode($attrs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new LayoutException('Attributes cannot be encoded as JSON: ' . json_last_error_msg() . '.');
        }

        return str_replace(
            ['--', '<', '>', '&', '\\"'],
            ['\\u002d\\u002d', '\\u003c', '\\u003e', '\\u0026', '\\u0022'],
            $json
        );
    }

    /**
     * The block comment escaping can corrupt a text value that ends with a
     * backslash. Check that what we are about to store reads back as the same
     * attributes, instead of writing a block Divi cannot load.
     */
    private static function assertStorable(Node $node, string $opener, string $encodedAttrs): void
    {
        $message = 'Attributes of ' . $node->name . ' cannot be stored safely (a text value ends with a backslash or is not valid JSON).';
        $decoded = json_decode($encodedAttrs);
        if (!($decoded instanceof \stdClass) || json_last_error() !== JSON_ERROR_NONE) {
            throw new LayoutException($message);
        }
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
        if (json_encode($decoded, $flags) !== json_encode($node->attrs, $flags)) {
            throw new LayoutException($message);
        }
        if (preg_match(BlockParser::TOKEN, $opener, $m) !== 1 || !isset($m['attrs']) || $m['attrs'] === '') {
            throw new LayoutException($message);
        }
        if (!(json_decode(trim($m['attrs'])) instanceof \stdClass)) {
            throw new LayoutException($message);
        }
    }

    /**
     * The original opener of a parsed node whose attributes were not edited:
     * either unparsable ones we must not lose, or those of an ancestor that is
     * only dirty because a child moved. Null when it has to be re-encoded.
     */
    private static function reusableOpener(Node $node): ?string
    {
        if ($node->raw === '' || $node->attrsEdited) {
            return null;
        }
        if ($node->attrs !== null && !$node->structureOnly) {
            return null;
        }
        if (preg_match(BlockParser::TOKEN, $node->raw, $m, PREG_OFFSET_CAPTURE) !== 1 || $m[0][1] !== 0) {
            return null;
        }
        $wasVoid = isset($m['void']) && $m['void'][0] !== '';
        if ($wasVoid !== $node->void) {
            return null;
        }
        return $m[0][0];
    }
}
