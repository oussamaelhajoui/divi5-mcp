<?php
namespace Divi5Mcp\Tests\Layout;

use Divi5Mcp\Layout\LayoutException;
use Divi5Mcp\Layout\NodeFactory;
use PHPUnit\Framework\TestCase;

final class NodeFactoryTest extends TestCase
{
    public function testValidSpec(): void
    {
        $node = NodeFactory::fromSpec([
            'module' => 'divi/section',
            'children' => [
                ['module' => 'divi/row', 'children' => [
                    ['module' => 'divi/text', 'attrs' => ['content' => ['innerContent' => ['desktop' => ['value' => 'Hi']]], 'e' => []]],
                ]],
            ],
        ]);

        $this->assertSame('divi/section', $node->name);
        $this->assertTrue($node->dirty);
        $this->assertFalse($node->void);
        $text = $node->children[0]->children[0];
        $this->assertSame('divi/text', $text->name);
        $this->assertTrue($text->void);
        $this->assertTrue($text->dirty);
        $this->assertInstanceOf(\stdClass::class, $text->attrs->e);
        $this->assertSame('Hi', $text->attrs->content->innerContent->desktop->value);
    }

    public function testStdClassSpecIsAccepted(): void
    {
        $node = NodeFactory::fromSpec(json_decode('{"module":"divi/text","attrs":{"a":{}}}'));

        $this->assertSame('divi/text', $node->name);
        $this->assertInstanceOf(\stdClass::class, $node->attrs->a);
    }

    public function testObjectFormSpecKeepsEmptyListsAndObjects(): void
    {
        $spec = json_decode('[{"module":"divi/section","attrs":{"style":[],"b":{}},"children":[{"module":"divi/text","attrs":{"a":[],"c":[1]}}]}]');
        $nodes = NodeFactory::listFromSpec($spec);

        $this->assertSame('{"style":[],"b":{}}', json_encode($nodes[0]->attrs));
        $this->assertSame('{"a":[],"c":[1]}', json_encode($nodes[0]->children[0]->attrs));
    }

    public function testListFromSpec(): void
    {
        $nodes = NodeFactory::listFromSpec([['module' => 'divi/section'], ['module' => 'divi/section']]);
        $this->assertCount(2, $nodes);
    }

    /** @dataProvider badSpecs */
    public function testInvalidSpecs(array $specs, string $pathFragment): void
    {
        try {
            NodeFactory::listFromSpec($specs);
            $this->fail('Expected LayoutException');
        } catch (LayoutException $e) {
            $this->assertStringContainsString($pathFragment, $e->getMessage());
        }
    }

    public function badSpecs(): array
    {
        return [
            'missing module' => [[['module' => 'divi/section', 'children' => [['module' => 'divi/row'], ['attrs' => []]]]], 'layout[0].children[1]'],
            'invalid name' => [[['module' => 'Text']], 'layout[0]'],
            'attrs is a list' => [[['module' => 'divi/text', 'attrs' => [1, 2]]], 'layout[0].attrs'],
            'children is an object' => [[['module' => 'divi/section', 'children' => ['a' => 1]]], 'layout[0].children'],
            'spec is a scalar' => [['nope'], 'layout[0]'],
        ];
    }

    public function testMissingModuleMessage(): void
    {
        $this->expectException(LayoutException::class);
        $this->expectExceptionMessage('layout[0].children[1]: "module" is required, for example "divi/text".');
        NodeFactory::fromSpec(['module' => 'divi/section', 'children' => [['module' => 'divi/row'], []]], 'layout[0]');
    }

    public function testListFromSpecRejectsNonList(): void
    {
        $this->expectException(LayoutException::class);
        NodeFactory::listFromSpec(['module' => 'divi/text']);
    }
}
