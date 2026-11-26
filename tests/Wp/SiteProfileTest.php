<?php
namespace Divi5Mcp\Tests\Wp;

use Divi5Mcp\Wp\MediaProbe;
use Divi5Mcp\Wp\SiteProfile;
use PHPUnit\Framework\TestCase;

final class SiteProfileTest extends TestCase
{
    public function testBrandIsAppendedUnlessAlreadyPresent(): void
    {
        $this->assertSame(
            'witte-marmeren-badkamer-tegels-voorbeeld-tegelwerken',
            SiteProfile::withBrand('witte-marmeren-badkamer-tegels', 'voorbeeld-tegelwerken')
        );
        $this->assertSame(
            'tegels-voorbeeld-tegelwerken-hal',
            SiteProfile::withBrand('tegels-voorbeeld-tegelwerken-hal', 'voorbeeld-tegelwerken')
        );
        $this->assertSame('badkamer-tegels', SiteProfile::withBrand('badkamer-tegels', ''));
    }

    public function testLengthsAreCapped(): void
    {
        $brand = str_repeat('merk-', 20);
        $out = SiteProfile::withBrand(str_repeat('woord-', 20) . 'einde', $brand);

        $this->assertLessThanOrEqual(SiteProfile::FILENAME_MAX, strlen($out));
        $this->assertStringEndsNotWith('-', $out);
        $shortSlug = SiteProfile::withBrand('abc-def', $brand);
        $this->assertSame('abc-def-' . trim(substr($brand, 0, SiteProfile::BRAND_SLUG_MAX), '-'), $shortSlug);
    }

    public function testBrandSuffixIsKeptWhenTheNameIsTooLong(): void
    {
        $brand = 'voorbeeld-tegelwerken';
        $out = SiteProfile::withBrand(str_repeat('woord-', 20) . 'einde', $brand);
        $this->assertLessThanOrEqual(SiteProfile::FILENAME_MAX, strlen($out));
        $this->assertStringEndsWith('-' . $brand, $out);
        $this->assertStringStartsWith('woord-woord', $out);
    }

    public function testFfmpegInterpretation(): void
    {
        $this->assertSame(
            ['available' => true, 'version' => 'ffmpeg version 6.1', 'reason' => null],
            MediaProbe::interpret(['ffmpeg version 6.1', 'built with gcc'], 0)
        );
        $this->assertFalse(MediaProbe::interpret(['sh: ffmpeg: not found'], 127)['available']);
        $this->assertFalse(MediaProbe::interpret([], 0)['available']);
    }

    public function testDisabledFunctions(): void
    {
        $this->assertTrue(MediaProbe::isDisabled('exec', 'system, EXEC ,passthru'));
        $this->assertFalse(MediaProbe::isDisabled('exec', 'system,shell_exec'));
        $this->assertFalse(MediaProbe::isDisabled('exec', ''));
    }
}
