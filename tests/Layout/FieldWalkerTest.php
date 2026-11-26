<?php
namespace Divi5Mcp\Tests\Layout;

use Divi5Mcp\Layout\FieldWalker;
use PHPUnit\Framework\TestCase;

final class FieldWalkerTest extends TestCase
{
    private function paths(array $fields): array
    {
        return array_values(array_filter(array_column($fields, 'path')));
    }

    public function testFindsItemsWithSubNameAttrNameAndGroups(): void
    {
        $attributes = [
            'module' => ['settings' => [
                'meta' => ['meta' => ['label' => 'Ignored', 'attrName' => 'module.meta']],
                'advanced' => ['alignment' => ['groupType' => 'group-item', 'item' => ['label' => 'Alignment', 'attrName' => 'module.advanced.alignment']]],
                'decoration' => ['spacing' => [], 'sizing' => ['item' => ['label' => 'Sizing', 'attrName' => 'x']]],
            ]],
            'button' => ['elementType' => 'button', 'settings' => ['innerContent' => ['groups' => [
                'text' => ['item' => ['label' => 'Button Text', 'subName' => 'text', 'description' => '<b>Input</b> text.', 'component' => ['props' => ['options' => ['a' => ['label' => 'Nope', 'subName' => 'nope']]]]]],
            ]]]],
            'title' => ['elementType' => 'heading', 'tagName' => 'h1', 'settings' => ['innerContent' => ['item' => ['label' => 'Heading', 'attrName' => 'title.innerContent']]]],
            'lock' => ['type' => 'object'],
        ];

        $fields = FieldWalker::fields($attributes);

        $this->assertSame(['button.innerContent.desktop.value.text', 'title.innerContent.desktop.value'], $this->paths($fields));
        $this->assertSame('Input text.', $fields[0]['description']);
        $groups = array_column(array_filter($fields, static function ($f) {
            return isset($f['group']);
        }), 'label', 'group');
        $this->assertSame(['module.advanced.alignment' => 'Alignment', 'module.decoration.spacing' => 'spacing', 'module.decoration.sizing' => 'Sizing'], $groups);
        $this->assertSame(['button' => ['elementType' => 'button'], 'title' => ['elementType' => 'heading', 'tagName' => 'h1']], FieldWalker::elementTypes($attributes));
    }

    public function testIsCappedAndDeduplicated(): void
    {
        $items = [];
        for ($i = 0; $i < 200; $i++) {
            $items['i' . $i] = ['label' => 'L' . $i, 'subName' => 's' . $i];
        }
        $fields = FieldWalker::fields(['x' => ['settings' => ['innerContent' => ['items' => $items + ['dup' => ['label' => 'Again', 'subName' => 's1']]]]]]);

        $this->assertCount(FieldWalker::MAX_ENTRIES, $fields);
        $this->assertSame(1, count(array_filter($this->paths($fields), static function ($p) {
            return $p === 'x.innerContent.desktop.value.s1';
        })));
    }

    public function testAcceptsObjects(): void
    {
        $fields = FieldWalker::fields(json_decode('{"image":{"settings":{"innerContent":{"items":{"src":{"label":"Image","subName":"src"}}}}}}'));
        $this->assertSame(['image.innerContent.desktop.value.src'], $this->paths($fields));
    }

    /** @dataProvider realModules */
    public function testRealModuleMetadata(string $file, string $expected): void
    {
        $path = dirname(__DIR__, 2) . '/exploration/modules/' . $file;
        if (!is_file($path)) {
            $this->markTestSkipped('exploration data not present');
        }
        $data = json_decode((string) file_get_contents($path), true);
        $paths = $this->paths(FieldWalker::fields($data['attributes']));

        $this->assertContains($expected, $paths);
    }

    public function realModules(): array
    {
        return [
            'button' => ['divi_button.json', 'button.innerContent.desktop.value.text'],
            'image' => ['divi_image.json', 'image.innerContent.desktop.value.src'],
            'heading' => ['divi_heading.json', 'title.innerContent.desktop.value'],
            'text' => ['divi_text.json', 'content.innerContent.desktop.value'],
        ];
    }
}
