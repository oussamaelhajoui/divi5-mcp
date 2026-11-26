<?php
namespace Divi5Mcp\Layout;

/**
 * Parses WordPress block markup into a Node tree, following the WordPress
 * block grammar. Never throws: whatever cannot be parsed is kept as free HTML,
 * so serialising the result reproduces the input byte for byte.
 */
final class BlockParser
{
    /** Tokenizer of WP_Block_Parser. */
    public const TOKEN = '/<!--\s+(?P<closer>\/)?wp:(?P<namespace>[a-z][a-z0-9_-]*\/)?(?P<name>[a-z][a-z0-9_-]*)\s+(?P<attrs>{(?:(?:[^}]+|}+(?=})|(?!}\s+\/?-->).)*+)?}\s+)?(?P<void>\/)?-->/s';

    /**
     * @return Node[] top-level nodes, free HTML included
     */
    public static function parse(string $content): array
    {
        $pcreError = PREG_NO_ERROR;
        return self::parseChecked($content, $pcreError);
    }

    /**
     * Like parse(), and reports whether the tokenizer failed (PCRE limit hit).
     * On failure the rest of the content is kept as free HTML, so the result is
     * still lossless, but it is incomplete: callers must not edit it.
     *
     * @param int $pcreError PREG_NO_ERROR when the whole content was tokenized, else the PCRE error code
     * @param int|null $malformedAt byte offset of an unclosed opener or a stray/mismatched closer, else null
     * @return Node[]
     */
    public static function parseChecked(string $content, int &$pcreError, ?int &$malformedAt = null): array
    {
        $pcreError = PREG_NO_ERROR;
        $malformedAt = null;
        $len = strlen($content);
        // Frame 0 is the top level; the others are the currently open blocks.
        $stack = [['name' => null, 'attrs' => null, 'start' => 0, 'children' => [], 'inner' => []]];
        $cursor = 0;
        $offset = 0;

        while ($offset <= $len) {
            $found = preg_match(self::TOKEN, $content, $m, PREG_OFFSET_CAPTURE, $offset);
            if ($found === false) {
                $pcreError = preg_last_error();
                break;
            }
            if ($found !== 1) {
                break;
            }
            $start = $m[0][1];
            $end = $start + strlen($m[0][0]);
            $isCloser = isset($m['closer']) && $m['closer'][0] !== '';
            $isVoid = isset($m['void']) && $m['void'][0] !== '';
            $namespace = isset($m['namespace']) && $m['namespace'][0] !== '' ? $m['namespace'][0] : 'core/';
            $name = $namespace . $m['name'][0];
            $depth = count($stack);

            if ($isCloser) {
                if ($depth === 1 || $stack[$depth - 1]['name'] !== $name) {
                    $malformedAt = $start; // stray or mismatched closer
                    break;
                }
                self::addText($stack, substr($content, $cursor, $start - $cursor));
                $frame = array_pop($stack);
                $node = new Node();
                $node->name = $frame['name'];
                $node->attrs = $frame['attrs'];
                $node->children = $frame['children'];
                $node->inner = $frame['inner'];
                $node->raw = substr($content, $frame['start'], $end - $frame['start']);
                self::addNode($stack, $node);
            } else {
                self::addText($stack, substr($content, $cursor, $start - $cursor));
                $attrs = isset($m['attrs']) && $m['attrs'][0] !== '' ? self::decodeAttrs($m['attrs'][0]) : null;
                if ($isVoid) {
                    $node = new Node();
                    $node->name = $name;
                    $node->attrs = $attrs;
                    $node->void = true;
                    $node->raw = $m[0][0];
                    self::addNode($stack, $node);
                } else {
                    $stack[] = ['name' => $name, 'attrs' => $attrs, 'start' => $start, 'children' => [], 'inner' => []];
                }
            }

            $cursor = $end;
            $offset = $end;
        }

        // Anything left (trailing text, an unclosed opener, a stray closer)
        // is kept as one piece of free HTML.
        if ($malformedAt === null && $pcreError === PREG_NO_ERROR && count($stack) > 1) {
            $malformedAt = $stack[count($stack) - 1]['start']; // unclosed opener
        }
        $tailStart = count($stack) > 1 ? $stack[1]['start'] : $cursor;
        $top = $stack[0]['children'];
        if ($tailStart < $len) {
            $top[] = Node::html(substr($content, $tailStart));
        }

        return $top;
    }

    /** @param array<int, array<string, mixed>> $stack */
    private static function addText(array &$stack, string $text): void
    {
        if ($text === '') {
            return;
        }
        $last = count($stack) - 1;
        if ($last === 0) {
            $stack[0]['children'][] = Node::html($text);
        } else {
            $stack[$last]['inner'][] = $text;
        }
    }

    /** @param array<int, array<string, mixed>> $stack */
    private static function addNode(array &$stack, Node $node): void
    {
        $last = count($stack) - 1;
        $stack[$last]['children'][] = $node;
        if ($last > 0) {
            $stack[$last]['inner'][] = null;
        }
    }

    private static function decodeAttrs(string $json): ?\stdClass
    {
        $value = json_decode(trim($json));
        return $value instanceof \stdClass ? $value : null;
    }
}
