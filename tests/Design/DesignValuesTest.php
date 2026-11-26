<?php
namespace Divi5Mcp\Tests\Design;

use Divi5Mcp\Design\DesignValues;
use Divi5Mcp\Design\Suggester;
use PHPUnit\Framework\TestCase;

final class DesignValuesTest extends TestCase
{
    public function testColours(): void
    {
        foreach (['#fff', '#0B3D91', 'rgb(1, 2, 3)', 'rgba(10,20,40,0.6)', 'rgba(0,0,0,.5)', 'rgba(0,0,0,1)'] as $ok) {
            $this->assertTrue(DesignValues::isColor($ok), $ok);
        }
        foreach (['', 'red', '#ff', '#12345', 'rgb(256,0,0)', 'rgba(0,0,0,2)', 'url(x)', '#fff; x', 'rgb(1,2,3'] as $bad) {
            $this->assertFalse(DesignValues::isColor($bad), $bad);
        }
    }

    public function testLengths(): void
    {
        foreach (['80px', '6vw', '1.5rem', '0', '100%'] as $ok) {
            $this->assertTrue(DesignValues::isLength($ok), $ok);
        }
        foreach (['', '80', 'px', '-5px', '80 px', 'calc(1px)', '80px;color:red', '12345px'] as $bad) {
            $this->assertFalse(DesignValues::isLength($bad), $bad);
        }
        $this->assertTrue(DesignValues::isLengthList('14px 32px'));
        $this->assertFalse(DesignValues::isLengthList('1px 2px 3px 4px 5px'));
    }

    public function testNormalizeAcceptsAPartialSystem(): void
    {
        $clean = DesignValues::normalize([
            'colors' => ['primary' => ' #0b3d91 ', 'accent' => 'rgb(255, 120, 0)'],
            'fonts' => ['heading' => 'Rubik'],
            'section_padding' => ['desktop' => '80px'],
            'content_width' => '1200px',
            'button' => ['uppercase' => true, 'padding' => '14px 32px', 'radius' => '8px'],
            'tone' => "  warm <b>and</b>\n direct ",
        ]);
        $this->assertSame('#0b3d91', $clean['colors']['primary']);
        $this->assertSame('warm and direct', $clean['tone']);
        $this->assertTrue($clean['button']['uppercase']);
    }

    public function testUnknownKeysAreRejectedWithTheValidOnes(): void
    {
        try {
            DesignValues::normalize(['colour' => []]);
            $this->fail('expected exception');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('colour', $e->getMessage());
            $this->assertStringContainsString('colors, fonts, section_padding, button, type_scale, content_width, radius, tone', $e->getMessage());
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Valid keys: primary, secondary, accent, dark, light, text, muted');
        DesignValues::normalize(['colors' => ['brand' => '#fff']]);
    }

    /** @dataProvider invalidInputs */
    public function testInvalidValuesAreRejected(array $input, string $needle): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($needle);
        DesignValues::normalize($input);
    }

    public function invalidInputs(): array
    {
        return [
            'colour' => [['colors' => ['primary' => 'blue']], 'colors.primary'],
            'font chars' => [['fonts' => ['body' => 'Lato; color:red']], 'fonts.body'],
            'font long' => [['fonts' => ['body' => str_repeat('a', 61)]], 'fonts.body'],
            'padding' => [['section_padding' => ['desktop' => '80']], 'section_padding.desktop'],
            'width' => [['content_width' => 'wide'], 'content_width'],
            'uppercase' => [['button' => ['uppercase' => 'yes']], 'button.uppercase'],
            'tone length' => [['tone' => str_repeat('x', 301)], 'tone'],
            'group type' => [['colors' => 'red'], '"colors" must be an object'],
        ];
    }

    public function testMergeKeepsOtherKeysAndNullRemoves(): void
    {
        $stored = ['colors' => ['primary' => '#111111', 'accent' => '#ff7800'], 'radius' => '8px', 'tone' => 'calm'];
        $merged = DesignValues::merge($stored, DesignValues::normalize([
            'colors' => ['primary' => '#222222', 'accent' => null],
            'radius' => null,
            'fonts' => ['heading' => 'Rubik'],
        ]));
        $this->assertSame(['colors' => ['primary' => '#222222'], 'fonts' => ['heading' => 'Rubik'], 'tone' => 'calm'], $merged);
    }

    public function testMergeDropsEmptyGroups(): void
    {
        $merged = DesignValues::merge(['colors' => ['primary' => '#111111']], ['colors' => ['primary' => null]]);
        $this->assertSame([], $merged);
    }

    public function testSuggesterPicksRolesFromUsage(): void
    {
        $counts = [];
        Suggester::countColors('"color":"#091744","x":"#091744","y":"#E8A000","y2":"#e8a000","z":"rgb(0, 128, 0)","w":"#FFF","t":"rgba(1,2,3,0.5)","v":"#333333"', $counts);
        $this->assertSame(2, $counts['#091744']);
        $this->assertArrayNotHasKey('#010203', $counts);
        $this->assertArrayHasKey('#ffffff', $counts);

        $fonts = [];
        Suggester::countFonts('"family":"Rubik","a":{"family":"Lato"},"family":"Rubik","family":"Default"', $fonts);
        $this->assertSame(['Rubik' => 2, 'Lato' => 1], $fonts);

        $system = Suggester::suggest($counts, $fonts);
        $this->assertSame('#091744', $system['colors']['primary']);
        $this->assertSame('#e8a000', $system['colors']['secondary']);
        $this->assertSame('#091744', $system['colors']['dark']);
        $this->assertSame('#ffffff', $system['colors']['light']);
        $this->assertSame('Rubik', $system['fonts']['heading']);
        $this->assertSame('Lato', $system['fonts']['body']);
        $this->assertSame('80px', $system['section_padding']['desktop']);
        $this->assertSame('1200px', $system['content_width']);
        // The suggestion is itself a valid design system.
        $this->assertSame($system, DesignValues::merge([], DesignValues::normalize($system)));
    }

    public function testSuggesterWithNothingStillGivesDefaults(): void
    {
        $system = Suggester::suggest([], []);
        $this->assertArrayNotHasKey('colors', $system);
        $this->assertArrayNotHasKey('fonts', $system);
        $this->assertSame('8px', $system['radius']);
    }

    public function testAccentFontAndWeightsAreAccepted(): void
    {
        $clean = DesignValues::normalize(['fonts' => ['heading' => 'Rubik', 'accent' => 'Playfair Display', 'heading_weight' => '700', 'body_weight' => 400]]);
        $this->assertSame(['heading' => 'Rubik', 'accent' => 'Playfair Display', 'heading_weight' => '700', 'body_weight' => '400'], $clean['fonts']);
    }

    /** @dataProvider badWeights */
    public function testBadFontWeightsAreRejected($weight): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('font weight from 100 to 900');
        DesignValues::normalize(['fonts' => ['heading_weight' => $weight]]);
    }

    public function badWeights(): array
    {
        return [['1000'], ['bold'], ['450'], [0], ['50']];
    }

    public function testTypeScaleIsValidatedAndMergedDeviceByDevice(): void
    {
        $clean = DesignValues::normalize(['type_scale' => ['h1' => ['desktop' => '60px', 'phone' => '2rem'], 'body' => ['desktop' => '18px']]]);
        $merged = DesignValues::merge(['type_scale' => ['h1' => ['desktop' => '56px', 'tablet' => '44px', 'phone' => '34px']]], $clean);
        $this->assertSame(['desktop' => '60px', 'tablet' => '44px', 'phone' => '2rem'], $merged['type_scale']['h1']);
        $this->assertSame(['desktop' => '18px'], $merged['type_scale']['body']);

        $removed = DesignValues::merge($merged, DesignValues::normalize(['type_scale' => ['h1' => ['tablet' => null]]]));
        $this->assertSame(['desktop' => '60px', 'phone' => '2rem'], $removed['type_scale']['h1']);
        $gone = DesignValues::merge($merged, DesignValues::normalize(['type_scale' => ['h1' => null]]));
        $this->assertArrayNotHasKey('h1', $gone['type_scale']);
    }

    /** @dataProvider badScales */
    public function testBadTypeScaleIsRejected(array $input, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        DesignValues::normalize($input);
    }

    public function badScales(): array
    {
        return [
            [['type_scale' => ['h4' => ['desktop' => '20px']]], 'Valid keys: h1, h2, h3, body'],
            [['type_scale' => ['h1' => '56px']], 'must be an object'],
            [['type_scale' => ['h1' => ['watch' => '56px']]], 'Valid keys: desktop, tablet, phone'],
            [['type_scale' => ['h1' => ['desktop' => 'big']]], 'not a valid CSS length'],
        ];
    }

    public function testSuggestionNowCarriesTheTypeScale(): void
    {
        $system = Suggester::suggest([], []);
        $this->assertSame('56px', $system['type_scale']['h1']['desktop']);
        $this->assertSame($system, DesignValues::merge([], DesignValues::normalize($system)));
    }
}
