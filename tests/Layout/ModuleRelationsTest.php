<?php
namespace Divi5Mcp\Tests\Layout;

use Divi5Mcp\Layout\FieldWalker;
use Divi5Mcp\Layout\ModuleRelations;
use Divi5Mcp\Tests\ModuleFixtures;
use PHPUnit\Framework\TestCase;

final class ModuleRelationsTest extends TestCase
{
    public function testLearnsPairsFromChildrenName(): void
    {
        $info = [
            'divi/accordion' => ['category' => 'module', 'children' => ['divi/accordion-item']],
            'divi/accordion-item' => ['category' => 'child-module', 'children' => []],
            'divi/section' => ['category' => 'structure', 'children' => ['divi/row']],
            'divi/row' => ['category' => 'structure', 'children' => ['divi/column']],
        ];

        $r = ModuleRelations::compute($info);

        $this->assertSame(['divi/accordion' => ['divi/accordion-item']], $r['items'], 'structure modules are left out');
        $this->assertSame(['divi/accordion-item' => ['divi/accordion']], $r['containers']);
    }

    public function testAChildThatIsAlsoAnOrdinaryModuleIsOnlyConstrainedInsideTheContainer(): void
    {
        $info = [
            'divi/group-carousel' => ['category' => 'module', 'children' => ['divi/group']],
            'divi/group' => ['category' => 'structure', 'children' => []],
            'divi/gallery-thing' => ['category' => 'module', 'children' => ['divi/image']],
            'divi/image' => ['category' => 'module', 'children' => []],
        ];

        $r = ModuleRelations::compute($info);

        $this->assertSame(['divi/group-carousel' => ['divi/group'], 'divi/gallery-thing' => ['divi/image']], $r['items']);
        $this->assertSame([], $r['containers'], 'divi/group and divi/image can stand alone: no item-only rule');
    }

    /** @dataProvider itemOnlyHints */
    public function testItemOnlyFromCategoryParentOrName(string $container, string $child, array $childFacts, bool $itemOnly): void
    {
        $r = ModuleRelations::compute([$container => ['children' => [$child]], $child => $childFacts]);

        $this->assertSame($itemOnly, isset($r['containers'][$child]));
    }

    public function itemOnlyHints(): array
    {
        return [
            'category' => ['divi/slider', 'divi/slide', ['category' => 'child-module'], true],
            'parent' => ['divi/map', 'divi/map-pin', ['parent' => true], true],
            'name with dash' => ['divi/timeline', 'divi/timeline-item', [], true],
            'plural' => ['divi/tabs', 'divi/tab', [], true],
            'nothing says so' => ['divi/slider', 'divi/slide', ['category' => 'module'], false],
        ];
    }

    public function testRealFixturesAreNotContainers(): void
    {
        $info = [];
        foreach (['divi/button', 'divi/image', 'divi/heading', 'divi/text', 'divi/blurb'] as $name) {
            $bundle = ModuleFixtures::bundle($name);
            $info[$name] = ['category' => (string) ($bundle['settings']['category'] ?? ''), 'children' => $bundle['settings']['childrenName'] ?? []];
        }

        $this->assertSame(['items' => [], 'containers' => []], ModuleRelations::compute($info));
    }

    public function testSyntheticContainersAreLearnedFromTheirMetadata(): void
    {
        $r = ModuleFixtures::catalog();

        $this->assertSame(['divi/accordion-item'], $r->itemsOf('divi/accordion'));
        $this->assertSame(['divi/icon-list'], $r->containersOf('divi/icon-list-item'));
        $this->assertSame(['divi/timeline'], $r->containersOf('divi/timeline-item'));
        $this->assertSame([], $r->containersOf('divi/blurb'));
    }

    public function testContentFieldsOfTheRealModules(): void
    {
        $paths = static function (string $module): array {
            $bundle = ModuleFixtures::bundle($module);
            return array_column(FieldWalker::contentFields($bundle['attributes']), 'path');
        };

        $this->assertSame(['title.innerContent.desktop.value'], $paths('divi/heading'));
        $this->assertSame(['content.innerContent.desktop.value'], $paths('divi/text'));
        $this->assertSame(['button.innerContent.desktop.value.text'], $paths('divi/button'));
        $this->assertSame(['image.innerContent.desktop.value.src', 'image.innerContent.desktop.value.linkUrl', 'image.innerContent.desktop.value.linkTarget'], $paths('divi/image'));
        // the blurb registers no labelled item for title and content: both are inferred
        $blurb = FieldWalker::contentFields(ModuleFixtures::bundle('divi/blurb')['attributes']);
        $inferred = array_column(array_filter($blurb, static function (array $f): bool {
            return $f['inferred'];
        }), 'path');
        $this->assertSame(['title.innerContent.desktop.value', 'content.innerContent.desktop.value'], $inferred);
    }

    public function testContentFieldsHaveTheSamePathsAsFields(): void
    {
        foreach (['divi/heading', 'divi/text', 'divi/button', 'divi/image'] as $module) {
            $attributes = ModuleFixtures::bundle($module)['attributes'];
            $fields = array_values(array_filter(array_column(FieldWalker::fields($attributes), 'path')));

            $this->assertSame($fields, array_column(FieldWalker::contentFields($attributes), 'path'), $module);
        }
    }
}
