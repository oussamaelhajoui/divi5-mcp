<?php
namespace Divi5Mcp\Tests\Layout;

use Divi5Mcp\Layout\BlockParser;
use Divi5Mcp\Layout\BlockSerializer;
use Divi5Mcp\Layout\Node;
use PHPUnit\Framework\TestCase;

final class BlockSerializerTest extends TestCase
{
    public function testNewVoidNode(): void
    {
        $node = Node::block('divi/text', (object) ['a' => 1]);

        $this->assertTrue($node->void);
        $this->assertTrue($node->dirty);
        $this->assertSame('<!-- wp:divi/text {"a":1} /-->', BlockSerializer::serializeNode($node));
    }

    public function testNewContainerWithTwoChildren(): void
    {
        $node = Node::block('divi/row', null, [
            Node::block('divi/column', (object) ['n' => 1]),
            Node::block('divi/column', null),
        ]);

        $this->assertFalse($node->void);
        $this->assertSame([null, null], $node->inner);
        $this->assertSame(
            '<!-- wp:divi/row --><!-- wp:divi/column {"n":1} /--><!-- wp:divi/column /--><!-- /wp:divi/row -->',
            BlockSerializer::serializeNode($node)
        );
    }

    public function testCoreNamespaceIsDropped(): void
    {
        $this->assertSame('<!-- wp:paragraph /-->', BlockSerializer::serializeNode(Node::block('core/paragraph', null)));
    }

    public function testNullAndEmptyAttrsHaveNoAttrsPart(): void
    {
        $this->assertSame('<!-- wp:divi/text /-->', BlockSerializer::serializeNode(Node::block('divi/text', null)));
        $this->assertSame('<!-- wp:divi/text /-->', BlockSerializer::serializeNode(Node::block('divi/text', new \stdClass())));
    }

    public function testEncodeAttrsEscapesLikeWordPress(): void
    {
        $out = BlockSerializer::encodeAttrs((object) ['h' => '<b>a & "b" -- c</b>', 'u' => 'é/x']);

        $this->assertSame(
            '{"h":"\\u003cb\\u003ea \\u0026 \\u0022b\\u0022 \\u002d\\u002d c\\u003c/b\\u003e","u":"é/x"}',
            $out
        );
    }

    public function testEmptyAttrsStayAnObject(): void
    {
        $this->assertSame('{"a":{}}', BlockSerializer::encodeAttrs((object) ['a' => new \stdClass()]));
    }

    public function testDirtyParsedNodeIsRewrittenAndCleanSiblingIsUntouched(): void
    {
        $clean = '<!-- wp:divi/button {"b":"\\u00e9\\/x"} /-->';
        $src = '<!-- wp:divi/text {"a":1} -->' . "\n" . '<!-- /wp:divi/text -->' . "\n" . $clean;
        $nodes = BlockParser::parse($src);
        $nodes[0]->attrs->a = 2;
        $nodes[0]->dirty = true;

        $this->assertSame(
            '<!-- wp:divi/text {"a":2} -->' . "\n" . '<!-- /wp:divi/text -->' . "\n" . $clean,
            BlockSerializer::serialize($nodes)
        );
    }

    public function testDirtyParentKeepsInnerHtmlAndCleanChildren(): void
    {
        $src = '<!-- wp:divi/row --><!-- wp:divi/text {"b":"\\u00e9"} /-->tail<!-- /wp:divi/row -->';
        $nodes = BlockParser::parse($src);
        $nodes[0]->dirty = true;

        $this->assertSame($src, BlockSerializer::serialize($nodes));
    }

    public function testDirtyNodeWithUnparsableAttrsKeepsItsOpener(): void
    {
        $src = '<!-- wp:divi/row {"a":} --><!-- /wp:divi/row -->';
        $nodes = BlockParser::parse($src);
        $nodes[0]->dirty = true;

        $this->assertSame($src, BlockSerializer::serialize($nodes));
    }
}
