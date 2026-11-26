<?php
namespace Divi5Mcp\Tests\Layout;

use Divi5Mcp\Layout\AttributeReference;
use Divi5Mcp\Layout\BlockParser;
use PHPUnit\Framework\TestCase;

final class AttributeReferenceTest extends TestCase
{
    private function attributes(): array
    {
        return [
            'module' => ['type' => 'object', 'settings' => [
                'meta' => ['meta' => []],
                'advanced' => [
                    'dividers' => ['panel' => 'design', 'item' => ['label' => 'Dividers', 'attrName' => 'module.advanced.dividers', 'component' => ['type' => 'group', 'name' => 'divi/dividers']]],
                    'html' => [],
                ],
                'decoration' => [
                    'animation' => [
                        'style' => ['label' => 'Animation Style', 'description' => 'Pick <b>one</b>.', 'attrName' => 'module.decoration.animation', 'subName' => 'style', 'features' => ['hover' => false, 'responsive' => true],
                            'component' => ['type' => 'field', 'name' => 'divi/select', 'props' => ['options' => ['fade' => ['label' => 'Fade'], 'slide' => ['label' => 'Slide']], 'default' => 'fade']]],
                        'duration' => ['label' => 'Duration', 'attrName' => 'module.decoration.animation', 'subName' => 'duration', 'defaultValue' => '1000ms', 'component' => ['type' => 'field', 'name' => 'divi/range']],
                    ],
                    'scroll' => [],
                ],
            ]],
            'button' => ['type' => 'object', 'settings' => ['decoration' => ['boxShadow' => ['item' => ['label' => 'Box Shadow', 'component' => ['name' => 'divi/box-shadow']]]]]],
            'style' => ['type' => 'array'],
        ];
    }

    public function testGroupsListEveryDecorationAndAdvancedGroupWithItsLabel(): void
    {
        $groups = AttributeReference::groups($this->attributes());
        $names = array_column($groups, 'group');
        // 0.11.0: every settings section is listed (meta too); advanced and decoration first
        $this->assertSame(['module.advanced.dividers', 'module.advanced.html', 'module.decoration.animation', 'module.decoration.scroll', 'module.meta.meta', 'button.decoration.boxShadow'], $names);
        $this->assertSame('Dividers', $groups[0]['label']);
        $this->assertArrayNotHasKey('label', $groups[1]);
        $this->assertSame('Animation Style', $groups[2]['label']);
        $this->assertSame('Box Shadow', $groups[5]['label']);
        $this->assertSame('settings', $groups[0]['kind'], 'advanced = the own settings of the module');
        $this->assertArrayNotHasKey('kind', $groups[2], 'design groups carry no kind');
    }

    public function testObjectsWorkLikeArrays(): void
    {
        $object = json_decode(json_encode($this->attributes()));
        $this->assertCount(6, AttributeReference::groups($object));
    }

    public function testParseGroup(): void
    {
        $this->assertSame(['module', 'decoration', 'animation'], AttributeReference::parseGroup('module.decoration.animation'));
        $this->assertNull(AttributeReference::parseGroup('module.decoration'));
        $this->assertSame(['module', 'meta', 'adminLabel'], AttributeReference::parseGroup('module.meta.adminLabel'), 'any section; existence is checked against groups()');
        $this->assertSame(['title', 'innerContent', ''], AttributeReference::parseGroup('title.innerContent'));
        $this->assertNull(AttributeReference::parseGroup('module.decoration.x y'));
        $this->assertNull(AttributeReference::parseGroup(''));
    }

    public function testSubtreeAndItemsDescribeLabelsOptionsAndDefaults(): void
    {
        $tree = AttributeReference::subtree($this->attributes(), 'module', 'decoration', 'animation');
        $items = AttributeReference::items($tree, 'module', 'decoration', 'animation');
        $this->assertCount(2, $items);
        $this->assertSame('Animation Style', $items[0]['label']);
        $this->assertSame('Pick one.', $items[0]['description']);
        $this->assertSame('module.decoration.animation', $items[0]['attrName']);
        $this->assertSame('style', $items[0]['subName']);
        $this->assertSame('module.decoration.animation.desktop.value.style', $items[0]['value_path']);
        $this->assertSame('divi/select', $items[0]['component']);
        $this->assertSame([['value' => 'fade', 'label' => 'Fade'], ['value' => 'slide', 'label' => 'Slide']], $items[0]['options']);
        $this->assertSame('fade', $items[0]['default']);
        $this->assertEquals(['hover' => false, 'responsive' => true], $items[0]['features']);
        $this->assertSame('1000ms', $items[1]['default']);

        $this->assertNull(AttributeReference::subtree($this->attributes(), 'module', 'decoration', 'nothing'));
        $this->assertSame([], AttributeReference::subtree($this->attributes(), 'module', 'decoration', 'scroll'));
        $this->assertSame([], AttributeReference::items([], 'module', 'decoration', 'scroll'));
    }

    public function testClipKeepsEverythingWhenSmall(): void
    {
        $clip = AttributeReference::clip([['label' => 'A']], ['x' => 1]);
        $this->assertFalse($clip['clipped']);
        $this->assertNull($clip['note']);
        $this->assertSame(['x' => 1], $clip['settings']);
        $empty = AttributeReference::clip([], []);
        $this->assertEquals(new \stdClass(), $empty['settings']);
    }

    public function testClipCutsAtTwelveThousandCharactersAndSaysSo(): void
    {
        $items = [];
        for ($i = 0; $i < 400; $i++) {
            $items[] = ['label' => 'Item ' . $i, 'description' => str_repeat('d', 60)];
        }
        $raw = ['blob' => str_repeat('r', 20000)];
        $clip = AttributeReference::clip($items, $raw);
        $this->assertTrue($clip['clipped']);
        $this->assertStringContainsString('12000', (string) $clip['note']);
        $this->assertLessThan(400, count($clip['items']));
        $total = strlen((string) json_encode($clip['items'])) + strlen((string) json_encode($clip['settings']));
        $this->assertLessThanOrEqual(12000 + 200, $total);

        $rawOnly = AttributeReference::clip([['label' => 'A']], $raw);
        $this->assertTrue($rawOnly['clipped']);
        $this->assertArrayHasKey('truncated_json', $rawOnly['settings']);
        $this->assertGreaterThan(20000, $rawOnly['settings']['full_length']);
    }

    public function testCollectValuesFindsDistinctRealValuesOfAPath(): void
    {
        $content = '<!-- wp:divi/section {"module":{"decoration":{"animation":{"desktop":{"value":{"style":"fade"}}}}}} -->'
            . '<!-- wp:divi/row {"module":{"decoration":{"animation":{"desktop":{"value":{"style":"fade"}}}}}} -->'
            . '<!-- wp:divi/column {"module":{"decoration":{"animation":{"desktop":{"value":{"style":"slide"}}},"scroll":{}}}} /-->'
            . '<!-- wp:divi/text {"module":{"decoration":{"animation":[]}}} /-->'
            . '<!-- /wp:divi/row --><!-- /wp:divi/section -->';
        $found = [];
        AttributeReference::collectValues(BlockParser::parse($content), ['module', 'decoration', 'animation'], 3, $found);
        $this->assertCount(2, $found);
        $modules = array_column($found, 'module');
        $this->assertSame(['divi/section', 'divi/column'], $modules);

        $none = [];
        AttributeReference::collectValues(BlockParser::parse($content), ['module', 'decoration', 'scroll'], 3, $none);
        $this->assertSame([], $none, 'an empty object is not an example');

        $limited = [];
        AttributeReference::collectValues(BlockParser::parse($content), ['module', 'decoration', 'animation'], 1, $limited);
        $this->assertCount(1, $limited);
    }

    public function testBuiltInExamplesForImageShadowAndBorder(): void
    {
        $shadow = AttributeReference::builtInExamples('image.decoration.boxShadow');
        $this->assertCount(1, $shadow);
        $value = $shadow[0]['value']['desktop']['value'];
        $this->assertSame('preset1', $value['style']);
        $this->assertSame('outer', $value['position']);
        foreach (['horizontal', 'vertical', 'blur', 'spread', 'color'] as $key) {
            $this->assertArrayHasKey($key, $value);
        }
        $this->assertSame('built-in', $shadow[0]['source']);

        $border = AttributeReference::builtInExamples('image.decoration.border');
        $this->assertSame(['sync' => 'on', 'topLeft' => '16px', 'topRight' => '16px', 'bottomRight' => '16px', 'bottomLeft' => '16px'], $border[0]['value']['desktop']['value']['radius']);

        $layout = AttributeReference::builtInExamples('module.decoration.layout');
        $this->assertSame('column', $layout[0]['value']['desktop']['value']['flexDirection']);

        $this->assertSame([], AttributeReference::builtInExamples('module.decoration.animation'));
    }
}
