<?php
namespace Divi5Mcp\Tests\Layout;

use Divi5Mcp\Layout\BlockParser;
use Divi5Mcp\Layout\BlockSerializer;
use PHPUnit\Framework\TestCase;

final class BlockParserTest extends TestCase
{
    public function testVoidBlock(): void
    {
        $src = '<!-- wp:divi/text {"a":1} /-->';
        $nodes = BlockParser::parse($src);

        $this->assertCount(1, $nodes);
        $this->assertSame('divi/text', $nodes[0]->name);
        $this->assertTrue($nodes[0]->void);
        $this->assertSame(1, $nodes[0]->attrs->a);
        $this->assertSame($src, $nodes[0]->raw);
        $this->assertFalse($nodes[0]->dirty);
    }

    public function testNestedBlocks(): void
    {
        $src = '<!-- wp:divi/section {"x":{}} --><!-- wp:divi/row --><!-- wp:divi/column --><!-- wp:divi/text {"t":"hi"} /--><!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section -->';
        $nodes = BlockParser::parse($src);

        $this->assertCount(1, $nodes);
        $section = $nodes[0];
        $this->assertSame('divi/section', $section->name);
        $this->assertInstanceOf(\stdClass::class, $section->attrs->x);
        $row = $section->children[0];
        $this->assertSame('divi/row', $row->name);
        $this->assertNull($row->attrs);
        $column = $row->children[0];
        $this->assertSame('divi/column', $column->name);
        $text = $column->children[0];
        $this->assertSame('divi/text', $text->name);
        $this->assertSame('hi', $text->attrs->t);
        $this->assertSame([null], $section->inner);
        $this->assertFalse($section->void);
        $this->assertSame($src, $section->raw);
    }

    public function testFreeHtmlAndCoreBlock(): void
    {
        $src = "<p>voor</p>\n<!-- wp:paragraph --><p>Hé</p><!-- /wp:paragraph -->\nna";
        $nodes = BlockParser::parse($src);

        $this->assertCount(3, $nodes);
        $this->assertNull($nodes[0]->name);
        $this->assertSame("<p>voor</p>\n", $nodes[0]->raw);
        $this->assertFalse($nodes[0]->isBlock());
        $this->assertSame('core/paragraph', $nodes[1]->name);
        $this->assertSame(['<p>Hé</p>'], $nodes[1]->inner);
        $this->assertTrue($nodes[1]->isBlock());
        $this->assertNull($nodes[2]->name);
        $this->assertSame("\nna", $nodes[2]->raw);
    }

    public function testBraceAndCommentEndInsideString(): void
    {
        $src = '<!-- wp:divi/text {"c":"a } b -->"} /-->';
        $nodes = BlockParser::parse($src);

        $this->assertCount(1, $nodes);
        $this->assertSame('a } b -->', $nodes[0]->attrs->c);
    }

    public function testInvalidJsonKeepsNodeUsable(): void
    {
        $src = '<!-- wp:divi/text {"a":} /-->';
        $nodes = BlockParser::parse($src);

        $this->assertCount(1, $nodes);
        $this->assertSame('divi/text', $nodes[0]->name);
        $this->assertNull($nodes[0]->attrs);
        $this->assertSame($src, $nodes[0]->raw);
    }

    public function testUnclosedOpenerDoesNotThrow(): void
    {
        $src = '<!-- wp:divi/section -->tekst';
        $nodes = BlockParser::parse($src);

        $this->assertSame($src, BlockSerializer::serialize($nodes));
    }

    public function testStrayCloserIsKeptAsHtml(): void
    {
        $src = "<!-- wp:a /-->\n<!-- /wp:divi/row -->\n<!-- wp:b /-->";
        $nodes = BlockParser::parse($src);

        $this->assertSame($src, BlockSerializer::serialize($nodes));
        $this->assertSame('core/a', $nodes[0]->name);
    }

    /** @dataProvider fragments */
    public function testRoundTrip(string $src): void
    {
        $this->assertSame($src, BlockSerializer::serialize(BlockParser::parse($src)));
    }

    public function fragments(): array
    {
        return [
            'empty' => [''],
            'only html' => ["<div>hello</div>\n"],
            'void' => ['<!-- wp:divi/image {"src":"aé.jpg","u":"<b>"} /-->'],
            'nested' => ['<!-- wp:divi/section {"x":{}} --><!-- wp:divi/row --><!-- wp:divi/column --><!-- wp:divi/text {"t":"hi"} /--><!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section -->'],
            'mixed' => ["\n<!-- wp:divi/placeholder -->\n\n  <!-- wp:divi/section {\"a\":[1,2]} -->\r\n<p>x</p>\n<!-- wp:paragraph -->\n<p>y</p>\n<!-- /wp:paragraph -->\n<!-- /wp:divi/section -->\n\n<!-- /wp:divi/placeholder -->\n"],
            'unclosed' => ["x\n<!-- wp:divi/section --><!-- wp:divi/row /-->tail"],
        ];
    }
}
