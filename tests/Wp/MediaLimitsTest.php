<?php
namespace Divi5Mcp\Tests\Wp;

use Divi5Mcp\Wp\MediaRules;
use PHPUnit\Framework\TestCase;

final class MediaLimitsTest extends TestCase
{
    public function testDownloadLimitFollowsTheUrlExtension(): void
    {
        $this->assertSame(MediaRules::MAX_IMAGE_BYTES + 1, MediaRules::downloadLimit('https://example.com/a/photo.JPG?x=1'));
        $this->assertSame(MediaRules::MAX_IMAGE_BYTES + 1, MediaRules::downloadLimit('https://example.com/photo.webp'));
        $this->assertSame(MediaRules::MAX_VIDEO_BYTES + 1, MediaRules::downloadLimit('https://example.com/clip.webm'));
        $this->assertSame(MediaRules::MAX_VIDEO_BYTES + 1, MediaRules::downloadLimit('https://example.com/download?id=3'));
    }

    public function testPixelLimit(): void
    {
        $this->assertFalse(MediaRules::tooManyPixels(7000, 7000));
        $this->assertTrue(MediaRules::tooManyPixels(8000, 6300));
        $this->assertFalse(MediaRules::tooManyPixels(0, 0));
    }
}
