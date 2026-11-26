<?php
namespace Divi5Mcp\Tests\Design;

use Divi5Mcp\Design\ModuleStarter;
use Divi5Mcp\Layout\NodeFactory;
use Divi5Mcp\Layout\Validator;
use Divi5Mcp\Tests\ModuleFixtures;
use PHPUnit\Framework\TestCase;

final class ModuleStarterTest extends TestCase
{
    private const DS = ['fonts' => ['heading' => 'Rubik', 'heading_weight' => '700', 'body' => 'Lato', 'body_weight' => '400'], 'type_scale' => [
        'h1' => ['desktop' => '56px', 'tablet' => '44px', 'phone' => '34px'],
        'body' => ['desktop' => '17px', 'tablet' => '16px', 'phone' => '15px'],
    ]];

    private function starter(string $module, array $options = []): array
    {
        $bundle = ModuleFixtures::bundle($module);
        $this->assertNotNull($bundle, $module);
        $settings = $bundle['settings'];
        $child = ModuleStarter::childModule($module, $settings);
        if ($child['name'] !== null && !array_key_exists('child_meta', $options)) {
            $options['child_meta'] = ModuleFixtures::bundle($child['name']);
        }
        return ModuleStarter::build($module, $bundle, $options);
    }

    /** @return mixed */
    private function attr(array $result, string $path)
    {
        $cur = json_decode((string) json_encode($result['node']['attrs']), true);
        foreach (explode('.', $path) as $key) {
            $this->assertIsArray($cur, $path);
            $this->assertArrayHasKey($key, $cur, $path);
            $cur = $cur[$key];
        }
        return $cur;
    }

    private function paths(array $fields): array
    {
        return array_column($fields, 'path');
    }

    public function testHeadingKeepsDefaultsAndGetsAPlaceholderAtTheTitle(): void
    {
        $r = $this->starter('divi/heading');

        $this->assertSame('divi/heading', $r['node']['module']);
        $this->assertSame('REPLACE: Heading', $this->attr($r, 'title.innerContent.desktop.value'));
        $this->assertSame('h1', $this->attr($r, 'title.decoration.font.font.desktop.value.headingLevel'), 'Divi\'s default level stays');
        $this->assertSame(['title.innerContent.desktop.value'], $this->paths($r['content_fields']));
        $this->assertSame('Heading', $r['title']);
        $this->assertArrayNotHasKey('children', $r['node']);
        $this->assertArrayNotHasKey('children_module', $r);
        $this->assertArrayNotHasKey('child_content_fields', $r);
        $this->assertSame([], $r['warnings']);
    }

    public function testTextModuleBody(): void
    {
        $r = $this->starter('divi/text');

        $this->assertSame('REPLACE: Body', $this->attr($r, 'content.innerContent.desktop.value'));
        $this->assertTrue((bool) preg_match('/^REPLACE: /', $r['content_fields'][0]['placeholder']));
        $this->assertSame('text', $r['content_fields'][0]['kind']);
        // the default colour scheme of Divi is still there
        $this->assertSame('light', $this->attr($r, 'module.advanced.text.text.desktop.value.color'));
    }

    public function testButtonFillsTheLabelButNotTheLink(): void
    {
        $r = $this->starter('divi/button');

        $this->assertSame('REPLACE: Button Text', $this->attr($r, 'button.innerContent.desktop.value.text'));
        $this->assertSame(['button.innerContent.desktop.value.text'], $this->paths($r['content_fields']));
        $this->assertSame('on', $this->attr($r, 'button.decoration.button.desktop.value.icon.enable'));
    }

    public function testImageModuleGetsThePlaceholderUrlAndAnAltInstruction(): void
    {
        $r = $this->starter('divi/image');

        $this->assertSame(Validator::PLACEHOLDER_URL, $this->attr($r, 'image.innerContent.desktop.value.src'));
        $this->assertStringStartsWith('REPLACE: ', $this->attr($r, 'image.innerContent.desktop.value.alt'));
        $this->assertSame('off', $this->attr($r, 'image.innerContent.desktop.value.linkTarget'), 'defaults are merged, not replaced');
        $this->assertSame('image', $r['content_fields'][0]['kind']);
        $labels = array_column($r['optional_fields'], 'label');
        $this->assertContains('Image Link URL', $labels, 'the link is left for the client');
    }

    public function testBlurbTitleAndContentAreInferredBecauseTheMetadataHasNoLabelledItem(): void
    {
        $r = $this->starter('divi/blurb');

        $this->assertSame('REPLACE: Title', $this->attr($r, 'title.innerContent.desktop.value'));
        $this->assertSame('REPLACE: Content', $this->attr($r, 'content.innerContent.desktop.value'));
        $this->assertSame(['title.innerContent.desktop.value', 'content.innerContent.desktop.value'], $this->paths($r['content_fields']));
        $this->assertTrue($r['content_fields'][0]['inferred']);
        $this->assertSame('off', $this->attr($r, 'imageIcon.innerContent.desktop.value.useIcon'));
        $this->assertSame('h4', $this->attr($r, 'title.decoration.font.font.desktop.value.headingLevel'));
        $this->assertStringContainsString('inferred', implode(' ', $r['notes']));
        // the picture of a blurb is not the main content: no image placeholder
        $this->assertStringNotContainsString(Validator::PLACEHOLDER_URL, (string) json_encode($r['node']));
        $this->assertContains('imageIcon.innerContent.desktop.value.src', $this->paths($r['optional_fields']));
    }

    public function testContainerComesWithThreeItemsByDefault(): void
    {
        $r = $this->starter('divi/accordion');

        $this->assertSame('divi/accordion', $r['node']['module']);
        $this->assertSame('divi/accordion-item', $r['children_module']);
        $this->assertCount(3, $r['node']['children']);
        foreach ($r['node']['children'] as $i => $child) {
            $this->assertSame('divi/accordion-item', $child['module']);
            $attrs = json_decode((string) json_encode($child['attrs']), true);
            $this->assertSame('REPLACE: Title ' . ($i + 1), $attrs['title']['innerContent']['desktop']['value']);
            $this->assertSame('REPLACE: Content ' . ($i + 1), $attrs['content']['innerContent']['desktop']['value']);
            $this->assertSame('off', $attrs['module']['advanced']['open']['desktop']['value'], 'defaults of the item');
        }
        $this->assertSame([], $r['content_fields'], 'the accordion itself has no text field');
        $this->assertSame(['title.innerContent.desktop.value', 'content.innerContent.desktop.value'], $this->paths($r['child_content_fields']));
        $this->assertStringContainsString('3 divi/accordion-item', implode(' ', $r['notes']));
        $this->assertSame([], $r['warnings']);
    }

    public function testItemsAndLabels(): void
    {
        $r = $this->starter('divi/accordion', ['items' => 5, 'labels' => ['title' => 'question', 'content' => 'answer']]);

        $this->assertCount(5, $r['node']['children']);
        $first = json_decode((string) json_encode($r['node']['children'][4]['attrs']), true);
        $this->assertSame('REPLACE: question 5', $first['title']['innerContent']['desktop']['value']);
        $this->assertSame('REPLACE: answer 5', $first['content']['innerContent']['desktop']['value']);

        $this->assertCount(1, $this->starter('divi/icon-list', ['items' => 1])['node']['children']);
        $this->assertCount(12, $this->starter('divi/icon-list', ['items' => 12])['node']['children']);
    }

    /** @dataProvider badItems */
    public function testItemsOutsideTheRangeAreRefused($items): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('from 1 to 12');
        $this->starter('divi/accordion', ['items' => $items]);
    }

    public function badItems(): array
    {
        return [[0], [13], ['3'], [-1]];
    }

    public function testItemsOnALeafModuleIsIgnoredWithAWarning(): void
    {
        $r = $this->starter('divi/heading', ['items' => 4]);

        $this->assertArrayNotHasKey('children', $r['node']);
        $this->assertStringContainsString('"items" was ignored', implode(' ', $r['warnings']));
    }

    public function testIconListItemHasAnIconThatTheStarterLeavesAlone(): void
    {
        $r = $this->starter('divi/icon-list');

        $this->assertSame('divi/icon-list-item', $r['children_module']);
        $this->assertSame(['title.innerContent.desktop.value'], $this->paths($r['child_content_fields']));
        $item = json_decode((string) json_encode($r['node']['children'][0]['attrs']), true);
        $this->assertSame('REPLACE: Title 1', $item['title']['innerContent']['desktop']['value']);
        $this->assertSame('divi', $item['icon']['innerContent']['desktop']['value']['type'], 'the default icon stays');
        $this->assertSame(['icon.innerContent.desktop.value.icon'], $this->paths($r['child_optional_fields']));
    }

    public function testBeforeAfterFillsBothPictures(): void
    {
        $r = $this->starter('divi/before-after-image');

        $this->assertSame(['before.innerContent.desktop.value.src', 'after.innerContent.desktop.value.src'], $this->paths($r['content_fields']));
        $this->assertSame(Validator::PLACEHOLDER_URL, $this->attr($r, 'before.innerContent.desktop.value.src'));
        $this->assertSame(Validator::PLACEHOLDER_URL, $this->attr($r, 'after.innerContent.desktop.value.src'));
    }

    public function testModuleWithNoDerivableFieldsSaysSo(): void
    {
        $r = $this->starter('divi/gallery');

        $this->assertSame([], $r['content_fields']);
        $this->assertStringContainsString('No content field could be derived', implode(' ', $r['warnings']));
        $this->assertSame('divi/gallery', $r['node']['module']);
    }

    /** @dataProvider structureModules */
    public function testStructureModulesAreRefusedWithAPointerToTheExamples(string $module): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('get_design_example');
        ModuleStarter::build($module, ['settings' => [], 'attributes' => [], 'default_attrs' => []]);
    }

    public function structureModules(): array
    {
        return [['divi/section'], ['divi/row'], ['divi/column'], ['divi/row-inner'], ['divi/column-inner'], ['divi/fullwidth-header'], ['divi/fullwidth-slider']];
    }

    public function testFontsOfTheDesignSystemOnlyWhereTheGroupIsRegistered(): void
    {
        $r = $this->starter('divi/heading', ['design' => self::DS]);

        $this->assertSame('Rubik', $this->attr($r, 'title.decoration.font.font.desktop.value.family'));
        $this->assertSame('700', $this->attr($r, 'title.decoration.font.font.desktop.value.weight'));
        $this->assertSame('56px', $this->attr($r, 'title.decoration.font.font.desktop.value.size'), 'level h1 is in the type scale');
        $this->assertSame('44px', $this->attr($r, 'title.decoration.font.font.tablet.value.size'));
        $this->assertSame('34px', $this->attr($r, 'title.decoration.font.font.phone.value.size'));
        $this->assertSame('h1', $this->attr($r, 'title.decoration.font.font.desktop.value.headingLevel'));

        $text = $this->starter('divi/text', ['design' => self::DS]);
        $this->assertSame('Lato', $this->attr($text, 'content.decoration.bodyFont.body.font.desktop.value.family'));
        $this->assertSame('17px', $this->attr($text, 'content.decoration.bodyFont.body.font.desktop.value.size'));
        $this->assertSame('15px', $this->attr($text, 'content.decoration.bodyFont.body.font.phone.value.size'));
        $this->assertStringContainsString('Text colours are not set', implode(' ', $text['notes']));

        // the button has no title or content element: nothing is written
        $button = $this->starter('divi/button', ['design' => self::DS]);
        $this->assertStringNotContainsString('Rubik', (string) json_encode($button['node']));
    }

    public function testTitleSizeIsLeftAloneBelowTheTypeScaleLevels(): void
    {
        $r = $this->starter('divi/accordion', ['design' => self::DS]);

        $item = json_decode((string) json_encode($r['node']['children'][0]['attrs']), true);
        $this->assertSame('Rubik', $item['title']['decoration']['font']['font']['desktop']['value']['family']);
        $this->assertSame('h5', $item['title']['decoration']['font']['font']['desktop']['value']['headingLevel']);
        $this->assertArrayNotHasKey('size', $item['title']['decoration']['font']['font']['desktop']['value'], 'h5 is not in the type scale');
        $this->assertSame('Lato', $item['content']['decoration']['bodyFont']['body']['font']['desktop']['value']['family']);
        $this->assertStringContainsString('keeps Divi\'s own size', implode(' ', $r['notes']));
    }

    public function testSliderStylesTheParentNotTheSlides(): void
    {
        // A slider shaped like the accordion: a parent with title/content groups and items of its own.
        $slider = ModuleFixtures::bundle('divi/accordion');
        $slider['settings']['childrenName'] = ['divi/slide'];
        $r = ModuleStarter::build('divi/slider', $slider, ['design' => self::DS, 'child_meta' => ModuleFixtures::bundle('divi/accordion-item')]);

        $this->assertSame('divi/slide', $r['children_module']);
        foreach ($r['node']['children'] as $slide) {
            $this->assertStringNotContainsString('Rubik', (string) json_encode($slide), 'no title font on a slide');
            $this->assertStringNotContainsString('Lato', (string) json_encode($slide), 'no body font on a slide');
        }
        $notes = implode(' ', $r['notes']);
        $this->assertStringContainsString('on the divi/slider', $notes);
        $this->assertStringNotContainsString('No design system is stored', $notes);
    }

    public function testWithoutADesignSystemNoTypographyIsWrittenAndTheNoteSaysSo(): void
    {
        $r = $this->starter('divi/accordion');

        $this->assertStringNotContainsString('Rubik', (string) json_encode($r['node']));
        $this->assertStringContainsString('No design system is stored', implode(' ', $r['notes']));
    }

    public function testFallbackChildModuleWhenTheMetadataHasNoChildrenName(): void
    {
        $bundle = ModuleFixtures::bundle('divi/accordion');
        unset($bundle['settings']['childrenName']);

        $r = ModuleStarter::build('divi/accordion', $bundle, ['child_meta' => ModuleFixtures::bundle('divi/accordion-item')]);

        $this->assertSame('divi/accordion-item', $r['children_module']);
        $this->assertStringContainsString('built-in fallback', implode(' ', $r['warnings']));
    }

    public function testMissingItemMetadataIsReported(): void
    {
        $r = ModuleStarter::build('divi/accordion', ModuleFixtures::bundle('divi/accordion'), ['child_meta' => null]);

        $this->assertCount(3, $r['node']['children']);
        $this->assertStringContainsString('metadata of the item module divi/accordion-item is not available', implode(' ', $r['warnings']));
    }

    public function testAnItemModuleSaysWhereItBelongs(): void
    {
        $r = ModuleStarter::build('divi/accordion-item', ModuleFixtures::bundle('divi/accordion-item'), ['containers' => ['divi/accordion']]);

        $this->assertStringContainsString('only works directly inside divi/accordion', implode(' ', $r['notes']));
    }

    public function testEmptyAttributesEncodeAsAnObject(): void
    {
        $r = ModuleStarter::build('divi/unknown-thing', ['settings' => [], 'attributes' => [], 'default_attrs' => []]);

        $this->assertStringContainsString('"attrs":{}', (string) json_encode($r['node']));
        $this->assertNotSame([], $r['warnings']);
    }

    /** The starter output is a valid node once filled in, and refused while placeholders are left. */
    public function testStarterNodeIsValidOnceFilledInAndRefusedBefore(): void
    {
        $catalog = ModuleFixtures::catalog();
        foreach (['divi/accordion', 'divi/icon-list', 'divi/timeline', 'divi/heading', 'divi/text', 'divi/blurb', 'divi/button', 'divi/image', 'divi/before-after-image'] as $module) {
            $r = $this->starter($module, ['design' => self::DS]);
            $layout = [['module' => 'divi/section', 'children' => [['module' => 'divi/row', 'children' => [['module' => 'divi/column', 'children' => [$r['node']]]]]]]];
            $json = (string) json_encode($layout);

            $raw = Validator::validate(NodeFactory::listFromSpec(json_decode($json)), $catalog);
            $this->assertNotSame([], $raw->errors, $module . ' still has placeholders');

            $filled = str_replace(['REPLACE:', Validator::PLACEHOLDER_URL], ['Echte tekst:', 'https://site.test/wp-content/uploads/a.webp'], $json);
            $result = Validator::validate(NodeFactory::listFromSpec(json_decode($filled)), $catalog);
            $this->assertSame([], $result->errors, $module);
            $this->assertSame([], $result->warnings, $module);
        }
    }
}
