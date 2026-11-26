<?php
namespace Divi5Mcp\Tests\Design;

use Divi5Mcp\Design\Examples;
use Divi5Mcp\Layout\NodeFactory;
use Divi5Mcp\Layout\Validator;
use Divi5Mcp\Tests\ModuleFixtures;
use PHPUnit\Framework\TestCase;

/** The design examples that sit on a purpose-built module (accordion, icon list or timeline, gallery, before/after). */
final class ModuleExamplesTest extends TestCase
{
    private const DS = ['colors' => ['primary' => '#0b3d91', 'dark' => '#0a1a33', 'light' => '#eef2f7', 'accent' => '#ff7800', 'text' => '#222222', 'muted' => '#b8c2d1'], 'fonts' => ['heading' => 'Rubik', 'body' => 'Lato', 'heading_weight' => '800', 'body_weight' => '300'], 'section_padding' => ['desktop' => '90px', 'tablet' => '64px', 'phone' => '44px'], 'radius' => '12px', 'content_width' => '1140px', 'type_scale' => [
        'h1' => ['desktop' => '70px', 'tablet' => '50px', 'phone' => '36px'],
        'h2' => ['desktop' => '44px', 'tablet' => '36px', 'phone' => '28px'],
        'h3' => ['desktop' => '30px', 'tablet' => '26px', 'phone' => '22px'],
        'body' => ['desktop' => '18px', 'tablet' => '17px', 'phone' => '16px'],
    ]];

    private function build(string $kind, array $options = [], array $ds = self::DS): array
    {
        return Examples::build($kind, $ds, $options, ModuleFixtures::provider());
    }

    private function validate(array $example, bool $fill = true)
    {
        $json = (string) json_encode($example['layout'], JSON_UNESCAPED_SLASHES);
        if ($fill) {
            $json = str_replace(['REPLACE:', Validator::PLACEHOLDER_URL], ['Echte tekst:', 'https://site.test/wp-content/uploads/a.webp'], $json);
        }
        return Validator::validate(NodeFactory::listFromSpec(json_decode($json)), ModuleFixtures::catalog());
    }

    /** @dataProvider kinds */
    public function testExamplesAreValidLayoutsOnceFilledIn(string $kind): void
    {
        foreach ([[], self::DS] as $ds) {
            $example = $this->build($kind, [], $ds);
            $result = $this->validate($example);

            $this->assertSame([], $result->errors, $kind);
            $this->assertSame([], $result->warnings, $kind);
            $this->assertSame($kind, $example['kind']);
            $this->assertNotSame('', $example['explanation']);
            $this->assertIsArray($example['layout']);
        }
    }

    /** @dataProvider kinds */
    public function testInstructionsLeftInAreRefused(string $kind): void
    {
        $result = $this->validate($this->build($kind), false);

        $this->assertNotSame([], $result->errors, $kind);
        $this->assertMatchesRegularExpression('/REPLACE/', implode(' ', $result->errors));
    }

    public function kinds(): array
    {
        return [['faq_accordion'], ['process_steps'], ['gallery_band'], ['before_after']];
    }

    public function testFaqAccordionIsAHeadingAndAnAccordionWithItsItems(): void
    {
        $example = $this->build('faq_accordion', ['items' => 6]);
        $column = $example['layout'][0]['children'][0]['children'][0]['children'];

        $this->assertSame('divi/text', $column[0]['module']);
        $this->assertSame('divi/accordion', $column[1]['module']);
        $this->assertCount(6, $column[1]['children']);
        $this->assertSame(['items' => 6], (array) $example['options']);
        $first = json_decode((string) json_encode($column[1]['children'][0]['attrs']), true);
        $this->assertSame('REPLACE: question 1', $first['title']['innerContent']['desktop']['value']);
        $this->assertSame('REPLACE: answer 1', $first['content']['innerContent']['desktop']['value']);
        $this->assertSame('Rubik', $first['title']['decoration']['font']['font']['desktop']['value']['family'], 'fonts of the design system');
        $this->assertSame([], $example['used_defaults'], 'built entirely from the stored design system');
    }

    public function testDefaultNumberOfItems(): void
    {
        $this->assertCount(5, $this->build('faq_accordion')['layout'][0]['children'][0]['children'][0]['children'][1]['children']);
        $this->assertCount(4, $this->build('process_steps')['layout'][0]['children'][0]['children'][0]['children'][1]['children']);
    }

    public function testProcessStepsPrefersTheIconListAndFallsBackToTheTimeline(): void
    {
        $withList = $this->build('process_steps', ['items' => 3]);
        $this->assertSame('divi/icon-list', $withList['layout'][0]['children'][0]['children'][0]['children'][1]['module']);

        $provider = static function (string $module): ?array {
            return strpos($module, 'icon-list') !== false ? null : ModuleFixtures::bundle($module);
        };
        $timeline = Examples::build('process_steps', self::DS, ['items' => 3], $provider);
        $node = $timeline['layout'][0]['children'][0]['children'][0]['children'][1];
        $this->assertSame('divi/timeline', $node['module']);
        $this->assertSame('divi/timeline-item', $node['children'][0]['module']);
        $this->assertStringContainsString('timeline', $timeline['explanation']);
    }

    public function testGalleryBandWarnsThatThePictureListIsNotDescribed(): void
    {
        $example = $this->build('gallery_band');

        $this->assertSame('divi/gallery', $example['layout'][0]['children'][0]['children'][0]['children'][1]['module']);
        $this->assertStringContainsString('list of pictures', implode(' ', $example['warnings']));
    }

    public function testBeforeAfterHasTheComparisonAndACaption(): void
    {
        $example = $this->build('before_after');
        $column = $example['layout'][0]['children'][0]['children'][0]['children'];

        $this->assertSame('divi/before-after-image', $column[0]['module']);
        $this->assertSame('divi/text', $column[1]['module']);
        $json = (string) json_encode($example['layout']);
        $this->assertSame(2, substr_count($json, Validator::PLACEHOLDER_URL), 'both pictures');
    }

    /** @dataProvider kinds */
    public function testAModuleThatIsNotAvailableGivesAClearError(string $kind): void
    {
        $none = static function (string $module): ?array {
            return null;
        };
        try {
            Examples::build($kind, self::DS, [], $none);
            $this->fail('expected an exception');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('is not available on this site', $e->getMessage());
            $this->assertStringContainsString($kind, $e->getMessage());
        }
    }

    /** @dataProvider kinds */
    public function testWithoutAMetadataProviderTheModuleKindsAreRefused(string $kind): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('is not available on this site');
        Examples::build($kind, self::DS);
    }

    public function testTheItemModuleMustBeAvailableToo(): void
    {
        $provider = static function (string $module): ?array {
            return $module === 'divi/accordion-item' ? null : ModuleFixtures::bundle($module);
        };
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('item module divi/accordion-item');
        Examples::build('faq_accordion', self::DS, [], $provider);
    }

    public function testItemsMustBeAWholeNumberFromOneToTwelve(): void
    {
        foreach ([0, 13, 'many', 2.5] as $bad) {
            try {
                $this->build('faq_accordion', ['items' => $bad]);
                $this->fail('expected an exception for ' . json_encode($bad));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('from 1 to 12', $e->getMessage());
            }
        }
        $this->assertCount(12, $this->build('process_steps', ['items' => '12'])['layout'][0]['children'][0]['children'][0]['children'][1]['children']);
    }

    public function testItemsOnAnotherKindIsIgnoredWithAWarning(): void
    {
        $example = $this->build('gallery_band', ['items' => 4]);

        $this->assertStringContainsString('"items" does not apply to kind "gallery_band"', implode(' ', $example['warnings']));
    }

    public function testTheKindListNamesAllSixteenKinds(): void
    {
        $this->assertCount(16, Examples::KINDS, '0.11.0 added contact_form');
        $this->assertSame(array_merge(Examples::BASIC_KINDS, Examples::MODULE_KINDS, \Divi5Mcp\Design\HeaderFooterExamples::KINDS), Examples::KINDS);
    }

    public function testTheBasicKindsStillBuildWithoutAProvider(): void
    {
        foreach (Examples::BASIC_KINDS as $kind) {
            $this->assertSame($kind, Examples::build($kind, self::DS)['kind']);
        }
    }
}
