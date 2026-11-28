<?php
namespace Divi5Mcp\Tests\Layout;

use Divi5Mcp\Layout\ArrayCatalog;
use Divi5Mcp\Layout\BlockSerializer;
use Divi5Mcp\Layout\Components;
use Divi5Mcp\Layout\Layout;
use Divi5Mcp\Layout\LayoutException;
use Divi5Mcp\Layout\Node;
use Divi5Mcp\Layout\Validator;
use Divi5Mcp\Layout\Values;
use PHPUnit\Framework\TestCase;

final class ComponentsTest extends TestCase
{
    const TEMPLATE = '<!-- wp:divi/placeholder -->'
        . '<!-- wp:divi/section {"builderVersion":"5.18.2","syncNodeId":"n-root","localAttrsMap":[{"attrName":"module.decoration.background"},{"attrName":"module.advanced.text","subName":"color"}],"module":{"decoration":{"background":{"desktop":{"value":{"color":"#111111"}}}}}} -->'
        . '<!-- wp:divi/row {"syncNodeId":"n-row"} --><!-- wp:divi/column {"syncNodeId":"n-col"} -->'
        . '<!-- wp:divi/text {"syncNodeId":"n-text","localAttrsMap":[{"attrName":"content.innerContent"}],"content":{"innerContent":{"desktop":{"value":"Fixed"}}}} /-->'
        . '<!-- wp:divi/global-slot {"slotId":"slot-a","syncNodeId":"n-slot","module":{"meta":{"adminLabel":{"desktop":{"value":"Body"}}}}} -->'
        . '<!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"Placeholder"}}}} /-->'
        . '<!-- /wp:divi/global-slot -->'
        . '<!-- wp:divi/global-slot {"slotId":"slot-b"} --><!-- /wp:divi/global-slot -->'
        . '<!-- wp:divi/global-layout {"globalModule":"77","blockName":"divi/text"} /-->'
        . '<!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section --><!-- /wp:divi/placeholder -->';

    /** @return Node[] */
    private function template(): array
    {
        return Layout::fromContent(self::TEMPLATE)->roots();
    }

    private function text(string $html): Node
    {
        return Node::block('divi/text', Values::toObject(['content' => ['innerContent' => ['desktop' => ['value' => $html]]]]));
    }

    private function page(string $instance): string
    {
        return '<!-- wp:divi/placeholder -->' . $instance
            . '<!-- wp:divi/section --><!-- wp:divi/row --><!-- wp:divi/column --><!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"Own"}}}} /--><!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section -->'
            . '<!-- /wp:divi/placeholder -->';
    }

    private function instance(array $slots = [], array $fields = []): Node
    {
        return Components::buildInstance(42, $this->template(), $slots, $fields, '5.18.2');
    }

    public function testDescribesSlotsFieldsAndNestedComponents(): void
    {
        $info = Components::describeTemplate($this->template());

        $this->assertSame('divi/section', $info['root_module']);
        $this->assertFalse($info['local_children']);
        $this->assertSame(['slot-a', 'slot-b'], array_column($info['slots'], 'slot_id'));
        $this->assertSame('Body', $info['slots'][0]['label']);
        $this->assertSame('0.0.0.1', $info['slots'][0]['path']);
        $this->assertSame(['divi/text'], $info['slots'][0]['placeholder_modules']);
        $this->assertSame([77], $info['uses_components']);
        $this->assertCount(3, $info['fields']);
        $this->assertSame(['root', 'root', 'nested'], array_column($info['fields'], 'on'));
        $this->assertSame('module.advanced.text', $info['fields'][1]['attr']);
        $this->assertSame('color', $info['fields'][1]['sub']);
        $this->assertFalse($info['fields'][2]['settable_by_insert_component']);
    }

    public function testPathAuthorizationFollowsDivi(): void
    {
        $map = [['attrName' => 'module.decoration.background', 'subName' => ''], ['attrName' => 'module.advanced.text', 'subName' => 'color']];

        $this->assertTrue(Components::pathAuthorized('module.decoration.background.desktop.value.color', $map));
        $this->assertTrue(Components::pathAuthorized('module.advanced.text.color', $map));
        $this->assertTrue(Components::pathAuthorized('module.advanced.text.desktop.value.color', $map));
        $this->assertFalse(Components::pathAuthorized('module.advanced.text.desktop.value.size', $map));
        $this->assertFalse(Components::pathAuthorized('module.decoration.spacing', $map));
        $this->assertFalse(Components::pathAuthorized('module..background', $map));
    }

    public function testBuildsAnInstanceLikeTheBuilder(): void
    {
        $node = $this->instance(['Body' => [$this->text('Mine')]], ['module.decoration.background.desktop.value.color' => '#ff0000']);
        $attrs = json_decode((string) json_encode($node->attrs), true);

        $this->assertSame(Components::REF, $node->name);
        $this->assertSame('42', $attrs['globalModule']);
        $this->assertSame('divi/section', $attrs['blockName']);
        $this->assertSame('n-root', $attrs['syncNodeId']);
        $this->assertSame(['module.decoration.background.desktop.value.color'], $attrs['localAttrOverridePaths']);
        $this->assertSame('#ff0000', $attrs['localAttrs']['module']['decoration']['background']['desktop']['value']['color']);
        $this->assertArrayNotHasKey('localAttrsMap', $attrs['localAttrs']);
        $this->assertArrayNotHasKey('syncNodeId', $attrs['localAttrs']);

        // The snapshot mirrors the component: row > column > text, slot a (filled), slot b (empty), nested reference.
        $column = $node->children[0]->children[0];
        $this->assertSame(['divi/text', Components::SLOT, Components::SLOT, Components::REF], array_map(static function (Node $n) {
            return $n->name;
        }, $column->children));
        $this->assertSame('n-text', $column->children[0]->attrs->syncNodeId);
        $this->assertFalse(property_exists($column->children[0]->attrs, 'localAttrsMap'));
        $this->assertSame([], $column->children[0]->attrs->localAttrOverridePaths);
        $this->assertSame('slot-a', $column->children[1]->attrs->slotId);
        $this->assertCount(1, $column->children[1]->children);
        $this->assertSame('Mine', $column->children[1]->children[0]->attrs->content->innerContent->desktop->value);
        $this->assertCount(0, $column->children[2]->children);
        $this->assertSame('77', $column->children[3]->attrs->globalModule);

        // It survives a round trip through the serializer and is recognised again.
        $found = Components::instances(Layout::fromContent($this->page(BlockSerializer::serializeNode($node)))->roots());
        $this->assertSame('0', $found[0]['path']);
        $this->assertSame(42, $found[0]['component_id']);
        $this->assertSame('divi/section', $found[0]['module']);
        $this->assertSame(['slot-a', 'slot-b'], array_column($found[0]['slots'], 'slot_id'));
        $this->assertSame(['divi/text'], $found[0]['slots'][0]['modules']);
        $this->assertSame('0.0.0.1', $found[0]['slots'][0]['path']);
        $this->assertSame(77, $found[1]['component_id']);
    }

    public function testRefusesUnknownSlotsFieldsAndWrongSlotContent(): void
    {
        foreach ([
            [['nope' => [$this->text('x')]], [], 'has no slot "nope"'],
            [[], ['module.decoration.spacing.desktop.value' => '1px'], 'is not a field of component 42'],
            [[], ['../x' => '1'], 'is not a field'],
            [['slot-a' => [Node::block('divi/section', null)]], [], 'a slot holds modules'],
            [['slot-a' => [$this->text('x')], 'Body' => [$this->text('y')]], [], 'filled twice'],
        ] as [$slots, $fields, $needle]) {
            try {
                $this->instance($slots, $fields);
                $this->fail('expected a refusal: ' . $needle);
            } catch (LayoutException $e) {
                $this->assertStringContainsString($needle, $e->getMessage());
            }
        }
        $this->expectException(LayoutException::class);
        Components::buildInstance(5, [], [], [], null);
    }

    public function testSlotContentMayChangeButTheRestOfAnInstanceMayNot(): void
    {
        $content = $this->page(BlockSerializer::serializeNode($this->instance(['slot-a' => [$this->text('Mine')]])));
        $before = Layout::fromContent($content);

        // Editing and adding inside a slot is fine.
        $after = Layout::fromContent($content);
        $after->updateAttrs('0.0.0.1.0', ['content' => ['innerContent' => ['desktop' => ['value' => 'Changed']]]]);
        $after->insert('0.0.0.2', -1, $this->text('More'));
        $this->assertSame([], Components::brokenBy($before->roots(), $after->roots()));

        // Moving the whole instance, or editing another module, is fine.
        $after = Layout::fromContent($content);
        $after->move('0', null, -1);
        $after->updateAttrs('0.0.0.0', ['content' => ['innerContent' => ['desktop' => ['value' => 'Own 2']]]]);
        $this->assertSame([], Components::brokenBy($before->roots(), $after->roots()));

        // Editing the reference, a synchronized module, or deleting the instance is not.
        foreach ([
            static function (Layout $l) {
                $l->updateAttrs('0', ['globalModule' => '9']);
            },
            static function (Layout $l) {
                $l->updateAttrs('0.0.0.0', ['content' => ['innerContent' => ['desktop' => ['value' => 'Hacked']]]]);
            },
            static function (Layout $l) {
                $l->delete('0.0.0.1');
            },
            static function (Layout $l) {
                $l->delete('0');
            },
        ] as $edit) {
            $after = Layout::fromContent($content);
            $edit($after);
            $problems = Components::brokenBy($before->roots(), $after->roots());
            $this->assertNotSame([], $problems);
            $this->assertStringContainsString('component 42', $problems[0]);
            $this->assertStringContainsString('path "0"', $problems[0]);
        }
    }

    public function testRemovingASlotFromAComponentIsReported(): void
    {
        $before = Layout::fromContent(self::TEMPLATE);
        $after = Layout::fromContent(self::TEMPLATE);
        $after->delete('0.0.0.2');
        $problems = Components::brokenBy($before->roots(), $after->roots());
        $this->assertCount(1, $problems);
        $this->assertStringContainsString('slot "slot-b"', $problems[0]);

        // Changing what a slot placeholder holds, or the rest of the component, is the owner's business.
        $after = Layout::fromContent(self::TEMPLATE);
        $after->delete('0.0.0.1.0');
        $after->updateAttrs('0.0.0.0', ['content' => ['innerContent' => ['desktop' => ['value' => 'New fixed']]]]);
        $this->assertSame([], Components::brokenBy($before->roots(), $after->roots()));
        $this->assertSame(['slot-a', 'slot-b'], Components::shellIds($before->roots()));
    }

    public function testValidatorTreatsAnInstanceAsTheModuleItStandsFor(): void
    {
        $catalog = new ArrayCatalog(['divi/section' => [], 'divi/row' => [], 'divi/column' => [], 'divi/text' => ['content', 'module'], Components::SLOT => ['module']], []);
        $good = Layout::fromContent($this->page(BlockSerializer::serializeNode($this->instance(['slot-a' => [$this->text('Mine')]]))));
        $this->assertSame([], Validator::validate($good->roots(), $catalog)->errors);

        // A section component inside a column, a reference without a target, and bad slot content are errors.
        $inColumn = Layout::fromContent($this->page(''));
        $inColumn->insert('0.0.0', -1, $this->instance());
        $errors = Validator::validate($inColumn->roots(), $catalog)->errors;
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('divi/section', $errors[0]);

        $bare = Layout::fromContent($this->page('<!-- wp:divi/global-layout {"blockName":"divi/section"} /-->'));
        $errors = Validator::validate($bare->roots(), $catalog)->errors;
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('insert_component', $errors[0]);

        $badSlot = Layout::fromContent($this->page(BlockSerializer::serializeNode($this->instance(['slot-a' => [Node::block('divi/nope', null)]]))));
        $errors = Validator::validate($badSlot->roots(), $catalog)->errors;
        $this->assertCount(1, $errors);
        $this->assertStringStartsWith('0.0.0.1.0 ', $errors[0]);
        $this->assertStringContainsString('unknown module "divi/nope"', $errors[0]);
    }

    public function testAComponentWithPerInstanceChildrenStartsWithAPlainCopy(): void
    {
        $roots = Layout::fromContent('<!-- wp:divi/section {"localChildren":true} --><!-- wp:divi/row {"syncNodeId":"r","localAttrsMap":[]} --><!-- /wp:divi/row --><!-- /wp:divi/section -->')->roots();
        $node = Components::buildInstance(7, $roots, [], [], null);

        $this->assertTrue(Components::describeTemplate($roots)['local_children']);
        $this->assertFalse(property_exists($node->attrs->localAttrs, 'localChildren'));
        $this->assertSame('r', $node->children[0]->attrs->syncNodeId);
        $this->assertTrue(property_exists($node->children[0]->attrs, 'localAttrsMap'));
        $this->assertFalse(property_exists($node->attrs, 'builderVersion'));
    }
}
