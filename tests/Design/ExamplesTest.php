<?php
namespace Divi5Mcp\Tests\Design;

use Divi5Mcp\Design\Contrast;
use Divi5Mcp\Design\ExampleParts;
use Divi5Mcp\Design\Examples;
use Divi5Mcp\Layout\ArrayCatalog;
use Divi5Mcp\Layout\NodeFactory;
use Divi5Mcp\Layout\Validator;
use Divi5Mcp\Tools\DesignRules;
use PHPUnit\Framework\TestCase;

final class ExamplesTest extends TestCase
{
    private const DS = ['colors' => ['primary' => '#0b3d91', 'dark' => '#0a1a33', 'light' => '#eef2f7', 'accent' => '#ff7800', 'text' => '#222222', 'muted' => '#b8c2d1'], 'fonts' => ['heading' => 'Rubik', 'body' => 'Lato', 'accent' => 'Playfair Display', 'heading_weight' => '800', 'body_weight' => '300'], 'section_padding' => ['desktop' => '90px', 'tablet' => '64px', 'phone' => '44px'], 'radius' => '12px', 'content_width' => '1140px', 'type_scale' => ['h1' => ['desktop' => '70px', 'tablet' => '50px', 'phone' => '36px']]];

    private function catalog(): ArrayCatalog
    {
        return new ArrayCatalog([
            'divi/section' => [], 'divi/row' => [], 'divi/column' => [], 'divi/text' => ['content', 'module'],
            'divi/button' => ['button', 'module'], 'divi/image' => ['image', 'module'], 'divi/divider' => ['divider', 'module'],
        ]);
    }

    /**
     * The layout as JSON, filled in like an author would: the image placeholder swapped for a real-looking library url and
     * the "REPLACE:" instructions for real copy, unless $replace is false.
     */
    private function json(array $example, bool $replace = true): string
    {
        $json = json_encode($example['layout'], JSON_UNESCAPED_SLASHES);
        $this->assertIsString($json);
        if (!$replace) {
            return $json;
        }
        return str_replace(['REPLACE:', Validator::PLACEHOLDER_URL], ['Echte tekst:', 'https://site.test/wp-content/uploads/a.webp'], $json);
    }

    /** @dataProvider kindsWithInstructions */
    public function testExamplesWithTheUrlFilledInButTheInstructionsLeftAreRefused(string $kind): void
    {
        $example = Examples::build($kind, []);
        $json = str_replace(Validator::PLACEHOLDER_URL, 'https://site.test/wp-content/uploads/a.webp', (string) json_encode($example['layout'], JSON_UNESCAPED_SLASHES));
        $this->assertStringContainsString('REPLACE:', $json, $kind);
        $this->assertStringContainsString('REPLACE:', implode(' ', $this->validate($json)->errors), $kind);
    }

    private function validate(string $json)
    {
        return Validator::validate(NodeFactory::listFromSpec(json_decode($json)), $this->catalog());
    }

    /** @dataProvider kinds */
    public function testExamplesAreValidLayoutsWithoutWarnings(string $kind): void
    {
        foreach ([[], self::DS] as $ds) {
            $example = Examples::build($kind, $ds);
            $json = $this->json($example);
            $result = $this->validate($json);

            $this->assertSame([], $result->errors, $kind);
            $this->assertSame([], $result->warnings, $kind);
            $this->assertStringContainsString('"tablet"', $json);
            $this->assertStringContainsString('"phone"', $json);
            $this->assertNotSame('', $example['explanation']);
            $this->assertStringNotContainsString('minHeight', $json);
            $this->assertStringNotContainsString('example.com', $json);
        }
    }

    public function kindsWithInstructions(): array
    {
        return [['hero'], ['split_image_text'], ['feature_grid'], ['testimonial_band'], ['contact_band']];
    }

    public function kinds(): array
    {
        return [['hero'], ['two_column_cards'], ['cta_band'], ['split_image_text'], ['feature_grid'], ['testimonial_band'], ['contact_band']];
    }

    public function testButtonKindsHaveStyledButtons(): void
    {
        foreach (['hero', 'cta_band', 'split_image_text', 'contact_band'] as $kind) {
            $this->assertStringContainsString('"enable":"on"', json_encode(Examples::build($kind, [])['layout']), $kind);
        }
    }

    /** @dataProvider kinds */
    public function testEveryRowHasTheContentWidthAndNoVerticalPadding(string $kind): void
    {
        $rows = 0;
        $bad = false;
        $walk = static function ($node) use (&$walk, &$rows, &$bad): void {
            if (is_array($node) && isset($node['module']) && $node['module'] === 'divi/row') {
                $rows++;
                $d = $node['attrs']['module']['decoration'];
                if ($d['sizing']['desktop']['value']['maxWidth'] !== '1140px' || $d['spacing']['desktop']['value']['padding'] !== ['top' => '0px', 'bottom' => '0px']) {
                    $bad = true;
                }
            }
            if (is_array($node)) {
                foreach ($node as $child) {
                    $walk($child);
                }
            }
        };
        $walk(Examples::build($kind, self::DS)['layout']);
        $this->assertGreaterThan(0, $rows);
        $this->assertFalse($bad, $kind);
        $this->assertStringContainsString('"maxWidth":"1200px"', json_encode(Examples::build($kind, [])['layout']));
    }

    /** @dataProvider kinds */
    public function testEverySectionSetsAnExplicitRowGap(string $kind): void
    {
        $sections = 0;
        foreach (Examples::build($kind, self::DS)['layout'] as $section) {
            $this->assertSame('divi/section', $section['module']);
            $sections++;
            $layout = $section['attrs']['module']['decoration']['layout']['desktop']['value'];
            $this->assertSame('flex', $layout['display'], $kind);
            $this->assertSame('column', $layout['flexDirection'], $kind);
            $this->assertSame(ExampleParts::SECTION_ROW_GAP, $layout['rowGap'], $kind . ': not Divi\'s default 40px');
        }
        $this->assertGreaterThan(0, $sections);
    }

    /** @dataProvider kinds */
    public function testFontsAndTypeScaleFromTheDesignSystemAreApplied(string $kind): void
    {
        $json = json_encode(Examples::build($kind, self::DS)['layout']);
        $this->assertStringContainsString('"family":"Lato"', $json);
        $this->assertStringContainsString('"weight":"300"', $json);
        if ($kind !== 'testimonial_band') {
            $this->assertStringContainsString('"family":"Rubik"', $json);
            $this->assertStringContainsString('"weight":"800"', $json);
        }
        if ($kind === 'hero') {
            $this->assertStringContainsString('"size":"70px"', $json);
            $this->assertStringContainsString('"size":"50px"', $json);
            $this->assertStringContainsString('"size":"36px"', $json);
            $this->assertStringContainsString('"family":"Playfair Display"', $json);
        }
    }

    public function testTypeScaleStandInsAreReportedPerLevel(): void
    {
        $example = Examples::build('hero', []);
        $this->assertContains('type_scale.h1', $example['used_defaults']);
        $this->assertContains('type_scale.body', $example['used_defaults']);
        $this->assertNotContains('type_scale.h2', $example['used_defaults']);
        $this->assertContains('content_width', $example['used_defaults']);
        $this->assertNotContains('type_scale.h1', Examples::build('hero', self::DS)['used_defaults']);
    }

    public function testImageExamplesUseThePlaceholderAndTheValidatorRefusesIt(): void
    {
        foreach (['hero', 'split_image_text', 'feature_grid'] as $kind) {
            $json = $this->json(Examples::build($kind, self::DS), false);
            $this->assertStringContainsString('REPLACE_WITH_IMPORTED_MEDIA_URL', $json, $kind);
            $this->assertStringNotContainsString('example.com', $json, $kind);
            $result = $this->validate($json);
            $this->assertNotSame([], $result->errors, $kind);
            $this->assertStringContainsString('REPLACE_WITH_IMPORTED_MEDIA_URL', implode(' ', $result->errors));
        }
    }

    public function testHeroOverlayUsesTheDarkColourAndIsStrong(): void
    {
        foreach (['strong' => [0.85, 0.65], 'medium' => [0.72, 0.55]] as $overlay => $alphas) {
            foreach (['left', 'center'] as $side) {
                $example = Examples::build('hero', ['colors' => ['dark' => '#0a1a33']], ['overlay' => $overlay, 'text_side' => $side]);
                $gradient = $example['layout'][0]['attrs']['module']['decoration']['background']['desktop']['value']['gradient'];
                $this->assertSame('rgba(10, 26, 51, ' . $alphas[0] . ')', $gradient['stops'][0]['color']);
                $this->assertSame('rgba(10, 26, 51, ' . $alphas[1] . ')', $gradient['stops'][1]['color']);
                $this->assertGreaterThanOrEqual(0.72, $alphas[0]);
                $this->assertGreaterThanOrEqual(0.55, $alphas[1]);
                $this->assertSame($side === 'left' ? '90deg' : '180deg', $gradient['direction']);
                $this->assertEquals(['text_side' => $side, 'overlay' => $overlay], (array) $example['options']);
            }
        }
        $default = Examples::build('hero', []);
        $this->assertEquals(['text_side' => 'left', 'overlay' => 'strong'], (array) $default['options']);
        $this->assertStringNotContainsString('rgba(10, 20, 40', json_encode($default['layout']));
    }

    public function testHeroTextSideChangesAlignmentAndWidth(): void
    {
        $left = json_encode(Examples::build('hero', [], ['text_side' => 'left'])['layout']);
        $this->assertStringContainsString('"orientation":"left"', $left);
        $this->assertStringContainsString('"maxWidth":"640px"', $left);
        $center = json_encode(Examples::build('hero', [], ['text_side' => 'center'])['layout']);
        $this->assertStringContainsString('"orientation":"center"', $center);
        $this->assertStringNotContainsString('640px', $center);
        $this->assertStringContainsString('"alignment":{"desktop":{"value":"center"}}', $center);
    }

    public function testSplitImageTextReverseSwapsTheColumns(): void
    {
        $first = static function (array $example): string {
            return $example['layout'][0]['children'][0]['children'][0]['children'][0]['module'];
        };
        $this->assertSame('divi/image', $first(Examples::build('split_image_text', [])));
        $this->assertSame('divi/image', $first(Examples::build('split_image_text', [], ['reverse' => false])));
        $this->assertSame('divi/text', $first(Examples::build('split_image_text', [], ['reverse' => true])));
        $this->assertSame(['reverse' => true], (array) Examples::build('split_image_text', [], ['reverse' => 'true'])['options']);
        $this->assertSame([], $this->validate($this->json(Examples::build('split_image_text', self::DS, ['reverse' => true])))->warnings);
    }

    /** @dataProvider counts */
    public function testFeatureGridHasTheRequestedNumberOfColumns(int $count, string $structure): void
    {
        $example = Examples::build('feature_grid', self::DS, ['count' => $count]);
        $row = $example['layout'][0]['children'][1];
        $this->assertCount($count, $row['children']);
        $this->assertSame($structure, $row['attrs']['module']['advanced']['columnStructure']['desktop']['value']);
        foreach ($row['children'] as $column) {
            $this->assertSame(['divi/image', 'divi/text'], [$column['children'][0]['module'], $column['children'][1]['module']]);
            $this->assertSame('24_24', $column['attrs']['module']['decoration']['sizing']['phone']['value']['flexType']);
        }
        $result = $this->validate($this->json($example));
        $this->assertSame([], $result->errors);
        $this->assertSame([], $result->warnings);
        $this->assertSame(['count' => $count], (array) $example['options']);
    }

    public function counts(): array
    {
        return [[2, '1_2,1_2'], [3, '1_3,1_3,1_3'], [4, '1_4,1_4,1_4,1_4']];
    }

    /** @dataProvider badOptions */
    public function testBadOptionsAreRefused(string $kind, array $options, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        Examples::build($kind, [], $options);
    }

    public function badOptions(): array
    {
        return [
            ['feature_grid', ['count' => 5], 'from 2 to 4'],
            ['feature_grid', ['count' => 'many'], 'from 2 to 4'],
            ['hero', ['text_side' => 'right'], 'left, center'],
            ['hero', ['overlay' => 'light'], 'strong, medium'],
            ['split_image_text', ['reverse' => 'maybe'], 'true or false'],
            ['hero', ['colour' => 'red'], 'Unknown option "colour"'],
        ];
    }

    public function testAnOptionOfAnotherKindIsIgnoredWithAWarning(): void
    {
        $example = Examples::build('cta_band', [], ['count' => 3]);
        $this->assertCount(1, $example['warnings']);
        $this->assertStringContainsString('"count" does not apply to kind "cta_band"', $example['warnings'][0]);
        $this->assertEquals(new \stdClass(), $example['options']);
    }

    public function testTestimonialBandInventsNothing(): void
    {
        $json = json_encode(Examples::build('testimonial_band', self::DS)['layout']);
        $this->assertSame(2, substr_count($json, 'REPLACE:'));
        $this->assertStringContainsString('divi\/divider', $json);
    }

    public function testContactBandUsesTheProfileLocation(): void
    {
        $with = json_encode(Examples::build('contact_band', [], ['profile' => ['brand' => 'Acme', 'location' => 'Eindhoven & omstreken']])['layout']);
        $this->assertStringContainsString('Eindhoven &amp; omstreken', $with);
        $this->assertStringNotContainsString('REPLACE: area served', $with);
        $without = json_encode(Examples::build('contact_band', [])['layout']);
        $this->assertStringContainsString('REPLACE: area served', $without);
        $this->assertStringContainsString('REPLACE: phone number', $without);
        $this->assertStringContainsString('REPLACE: email address', $without);
        $this->assertSame([], $this->validate($this->json(Examples::build('contact_band', self::DS, ['profile' => ['location' => 'Breda']])))->warnings);
    }

    public function testCtaBandChecksHeadingAndBodyColoursForContrast(): void
    {
        // Mid-tone bands: the stored light/dark/text colours do not read on them, so black or white takes over.
        foreach (['#7a8aa0', '#d9b34a', '#2f6fb3', '#999999'] as $band) {
            $example = Examples::build('cta_band', ['colors' => ['primary' => $band, 'dark' => '#8899aa', 'light' => '#99aabb', 'text' => '#8899aa']]);
            $font = $example['layout'][0]['children'][0]['children'][0]['children'][0]['attrs']['content']['decoration'];
            $heading = $font['headingFont']['h2']['font']['desktop']['value']['color'];
            $body = $font['bodyFont']['body']['font']['desktop']['value']['color'];
            $this->assertGreaterThanOrEqual(4.5, Contrast::ratio($heading, $band), $band . ' heading');
            $this->assertGreaterThanOrEqual(4.5, Contrast::ratio($body, $band), $band . ' body');
        }
    }

    public function testCtaBandSchemeFollowsTheContrastHelperAndNeverContradictsTheValidator(): void
    {
        // Luminance between 0.179 and 0.3: dark text reads best, and the scheme is left out instead of warning.
        $example = Examples::build('cta_band', ['colors' => ['primary' => '#7a8aa0']]);
        $json = json_encode($example['layout']);
        $this->assertStringNotContainsString('"color":"light"', $json);
        $this->assertStringNotContainsString('"color":"dark"', $json);
        $this->assertSame([], $this->validate($this->json($example))->warnings);
    }

    public function testDesignSystemValuesAreUsedAndDefaultsReported(): void
    {
        $example = Examples::build('hero', ['colors' => ['dark' => '#0a1a33'], 'section_padding' => ['desktop' => '90px']]);
        $json = json_encode($example['layout']);

        $this->assertStringContainsString('#0a1a33', $json);
        $this->assertStringContainsString('"top":"90px"', $json);
        $this->assertContains('colors.accent', $example['used_defaults']);
        $this->assertNotContains('colors.dark', $example['used_defaults']);
        $this->assertNotContains('section_padding.desktop', $example['used_defaults']);
    }

    public function testButtonsAreStyled(): void
    {
        $json = json_encode(Examples::build('cta_band', [])['layout']);
        $this->assertStringContainsString('"button":{"desktop":{"value":{"enable":"on"}}}', $json);
    }

    public function testStoredButtonStyleIsUsed(): void
    {
        $ds = ['colors' => ['accent' => '#ff7800'], 'radius' => '4px', 'button' => ['background' => '#112233', 'text_color' => '#fafafa', 'radius' => '30px', 'uppercase' => true, 'padding' => '14px 32px']];
        foreach (['hero', 'cta_band'] as $kind) {
            $example = Examples::build($kind, $ds);
            $json = json_encode($example['layout']);
            $this->assertStringContainsString('"background":{"desktop":{"value":{"color":"#112233"}}}', $json, $kind);
            $this->assertStringContainsString('"color":"#fafafa","size":"16px","weight":"600"', $json, $kind);
            $this->assertStringContainsString('"capitalization":"uppercase"', $json, $kind);
            $this->assertStringContainsString('"topLeft":"30px"', $json, $kind);
            $this->assertStringNotContainsString('#ff7800', $json, $kind);
            $this->assertNotContains('button.padding', $example['used_defaults']);
        }
    }

    public function testUnconfiguredButtonFallsBackToAccentAndTopLevelRadius(): void
    {
        $json = json_encode(Examples::build('hero', ['colors' => ['accent' => '#ff7800'], 'radius' => '4px'])['layout']);
        $this->assertStringContainsString('"color":"#ff7800"', $json);
        $this->assertStringContainsString('"topLeft":"4px"', $json);
        $this->assertStringNotContainsString('capitalization', $json);
    }

    public function testCtaBandFollowsTheLightnessOfThePrimaryColour(): void
    {
        $dark = json_encode(Examples::build('cta_band', ['colors' => ['primary' => '#14213d']])['layout']);
        $this->assertStringContainsString('"color":"dark"', $dark);
        $this->assertStringContainsString('"alignment":{"desktop":{"value":"center"}}', $dark);

        $lightEx = Examples::build('cta_band', ['colors' => ['primary' => '#eef2f7', 'dark' => '#0a1a33']]);
        $light = json_encode($lightEx['layout']);
        $this->assertStringContainsString('"orientation":"center","color":"light"', $light);
        $this->assertStringContainsString('"color":"#0a1a33"', $light);
        $this->assertSame([], $this->validate($light)->warnings);
    }

    private function buttonFont(array $example): array
    {
        $found = [];
        $walk = static function ($node) use (&$walk, &$found): void {
            if (is_array($node)) {
                if (isset($node['module']) && $node['module'] === 'divi/button') {
                    $found = $node['attrs']['button']['decoration'];
                    return;
                }
                foreach ($node as $child) {
                    $walk($child);
                }
            }
        };
        $walk($example['layout']);
        return $found;
    }

    public function testOnlyALightButtonBackgroundGetsDarkText(): void
    {
        $light = Examples::build('hero', ['button' => ['background' => '#ffd54f'], 'colors' => ['light' => '#f4f6f8', 'dark' => '#14213d']]);
        $d = $this->buttonFont($light);
        $this->assertSame('#14213d', $d['font']['font']['desktop']['value']['color']);
        $this->assertSame([], $light['warnings']);

        $dark = $this->buttonFont(Examples::build('hero', ['button' => ['background' => '#14213d'], 'colors' => ['light' => '#f4f6f8']]));
        $this->assertSame('#f4f6f8', $dark['font']['font']['desktop']['value']['color']);
    }

    public function testDesignSystemColourThatDoesNotContrastFallsBackToBlackOrWhite(): void
    {
        $d = $this->buttonFont(Examples::build('hero', ['button' => ['background' => '#ffd54f'], 'colors' => ['dark' => '#999999']]));
        $this->assertSame('#000000', $d['font']['font']['desktop']['value']['color']);
    }

    public function testStoredTextColourIsKeptButPoorContrastWarns(): void
    {
        $example = Examples::build('hero', ['colors' => ['accent' => '#ffd54f'], 'button' => ['text_color' => '#f4f6f8']]);
        $d = $this->buttonFont($example);
        $this->assertSame('#f4f6f8', $d['font']['font']['desktop']['value']['color']);
        $this->assertCount(1, $example['warnings']);
        $this->assertStringContainsString('#f4f6f8', $example['warnings'][0]);
        $this->assertStringContainsString('#ffd54f', $example['warnings'][0]);
    }

    public function testUnconfiguredLightAccentGetsDarkText(): void
    {
        $example = Examples::build('hero', ['colors' => ['accent' => '#ffe082']]);
        $d = $this->buttonFont($example);
        $this->assertTrue(Contrast::ratio($d['font']['font']['desktop']['value']['color'], '#ffe082') >= 4.5);
    }

    public function testButtonEqualToTheBandColourGetsABorderAndAWarning(): void
    {
        $example = Examples::build('cta_band', ['colors' => ['primary' => '#14213d', 'accent' => '#14213d']]);
        $d = $this->buttonFont($example);
        $this->assertSame('2px', $d['border']['desktop']['value']['styles']['all']['width']);
        $this->assertSame($d['font']['font']['desktop']['value']['color'], $d['border']['desktop']['value']['styles']['all']['color']);
        $this->assertCount(1, $example['warnings']);

        $fine = Examples::build('cta_band', ['colors' => ['primary' => '#14213d', 'accent' => '#ffd54f']]);
        $this->assertSame([], $fine['warnings']);
        $this->assertSame('0px', $this->buttonFont($fine)['border']['desktop']['value']['styles']['all']['width']);
    }

    public function testContrastHelper(): void
    {
        $this->assertEqualsWithDelta(21.0, Contrast::ratio('#000', '#ffffff'), 0.01);
        $this->assertEqualsWithDelta(1.0, Contrast::ratio('#14213d', 'rgb(20, 33, 61)'), 0.01);
        $this->assertNull(Contrast::ratio('red', '#fff'));
        $this->assertTrue(Contrast::prefersDarkText('#ffd54f'));
        $this->assertFalse(Contrast::prefersDarkText('#14213d'));
        $this->assertSame('rgba(10, 26, 51, 0.85)', Contrast::withAlpha('#0a1a33', 0.85));
        $this->assertSame('rgba(10, 26, 51, 0.5)', Contrast::withAlpha('#0a1a33', 0.5));
        $this->assertNull(Contrast::withAlpha('red', 0.5));
    }

    public function testUnknownKindListsTheValidOnes(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('hero, two_column_cards, cta_band, split_image_text, feature_grid, testimonial_band, contact_band');
        Examples::build('footer', []);
    }

    public function testRulesStayShortAndPointToTheExamples(): void
    {
        $rules = DesignRules::text();
        $this->assertLessThan(6700, strlen($rules));
        $this->assertStringContainsString('get_design_example', $rules);
        $this->assertStringNotContainsString('minHeight', $rules);
    }

    public function testRuleThreeOnlyPointsAtCustomisedGlobalColours(): void
    {
        $this->assertFalse(DesignRules::globalsAreCustom(['#2ea3f2', '#666666', '#666666']));
        $this->assertFalse(DesignRules::globalsAreCustom(['#2EA3F2', ' #666666 ']));
        $this->assertTrue(DesignRules::globalsAreCustom(['#2ea3f2', '#0b3d91']));
        $this->assertStringContainsString('factory defaults', DesignRules::text(false));
        $this->assertStringNotContainsString('section 9', DesignRules::text(false));
        $this->assertStringContainsString('section 9', DesignRules::text(true));
    }
}
