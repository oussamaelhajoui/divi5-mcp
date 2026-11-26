<?php
namespace Divi5Mcp\Tests\Media;

use Divi5Mcp\Media\WebpInfo;
use PHPUnit\Framework\TestCase;

final class WebpInfoTest extends TestCase
{
    /** One RIFF chunk: fourcc, little-endian size, payload, padding byte when the payload is odd. */
    public static function chunk(string $fourcc, string $payload): string
    {
        return $fourcc . pack('V', strlen($payload)) . $payload . (strlen($payload) % 2 === 1 ? "\0" : '');
    }

    /** A WebP file made of the given chunk strings. */
    public static function webp(array $chunks, string $form = 'WEBP'): string
    {
        $body = $form . implode('', $chunks);
        return 'RIFF' . pack('V', strlen($body)) . $body;
    }

    public static function vp8x(int $flags): string
    {
        return self::chunk('VP8X', chr($flags) . "\0\0\0" . "\x00\x00\x00" . "\x00\x00\x00");
    }

    public static function plain(): string
    {
        return self::chunk('VP8 ', str_repeat("\x01", 11));
    }

    public function testPlainLossyAndLosslessHaveNoMetadata(): void
    {
        $info = WebpInfo::inspect(self::webp([self::plain()]));
        $this->assertSame(['exif' => false, 'xmp' => false], ['exif' => $info['exif'], 'xmp' => $info['xmp']]);
        $this->assertFalse(WebpInfo::hasMetadata(self::webp([self::chunk('VP8L', "\x2f\x00\x00\x00\x00")])));
    }

    public function testExifChunkIsMetadata(): void
    {
        $file = self::webp([self::vp8x(0x08), self::plain(), self::chunk('EXIF', "Exif\0\0GPS-data")]);
        $this->assertTrue(WebpInfo::inspect($file)['exif']);
        $this->assertTrue(WebpInfo::hasMetadata($file));
    }

    public function testXmpChunkIsMetadata(): void
    {
        $file = self::webp([self::vp8x(0x04), self::plain(), self::chunk('XMP ', '<x:xmpmeta/>')]);
        $info = WebpInfo::inspect($file);
        $this->assertTrue($info['xmp']);
        $this->assertFalse($info['exif']);
        $this->assertTrue(WebpInfo::hasMetadata($file));
    }

    public function testChunksCountEvenWhenTheVp8xFlagsAreMissing(): void
    {
        $this->assertTrue(WebpInfo::hasMetadata(self::webp([self::vp8x(0x00), self::plain(), self::chunk('EXIF', 'x')])));
    }

    public function testVp8xFlagAloneCountsAsMetadata(): void
    {
        $this->assertTrue(WebpInfo::hasMetadata(self::webp([self::vp8x(0x08), self::plain()])));
        $this->assertTrue(WebpInfo::hasMetadata(self::webp([self::vp8x(0x04), self::plain()])));
    }

    public function testIccAloneAndAlphaAreNotMetadata(): void
    {
        $file = self::webp([self::vp8x(0x20 | 0x10), self::chunk('ICCP', 'profile!'), self::plain()]);
        $info = WebpInfo::inspect($file);
        $this->assertTrue($info['icc']);
        $this->assertFalse(WebpInfo::hasMetadata($file));
    }

    public function testOddSizedChunksAreSkippedWithTheirPadding(): void
    {
        $file = self::webp([self::chunk('ICCP', 'odd'), self::plain(), self::chunk('EXIF', 'x')]);
        $this->assertTrue(WebpInfo::hasMetadata($file));
    }

    /** @dataProvider malformed */
    public function testMalformedFilesAreNull(string $bytes): void
    {
        $this->assertNull(WebpInfo::inspect($bytes));
        $this->assertTrue(WebpInfo::hasMetadata($bytes), 'unknown means: do not trust it');
    }

    public function malformed(): array
    {
        $ok = self::webp([self::plain()]);
        return [
            'empty' => [''],
            'too short' => ['RIFF'],
            'not riff' => ['XXXX' . substr($ok, 4)],
            'not webp' => [substr_replace($ok, 'WAVE', 8, 4)],
            'riff size larger than file' => [substr_replace($ok, pack('V', 9999), 4, 4)],
            'chunk size larger than file' => ['RIFF' . pack('V', 24) . 'WEBP' . 'VP8 ' . pack('V', 9999) . 'abcd'],
            'truncated chunk header' => ['RIFF' . pack('V', 10) . 'WEBP' . 'VP'],
            'vp8x too small' => [self::webp([self::chunk('VP8X', 'ab')])],
            'no image chunk' => [self::webp([self::chunk('EXIF', 'x')])],
        ];
    }

    /** Bytes after the declared end of the container are unread and could hide anything (an EXIF block included). */
    public function testTrailingBytesAfterTheRiffSizeCountAsMetadata(): void
    {
        $file = self::webp([self::plain()]);
        $this->assertFalse(WebpInfo::hasMetadata($file));
        $this->assertTrue(WebpInfo::hasMetadata($file . 'trailing junk'));
        $this->assertTrue(WebpInfo::hasMetadata($file . self::chunk('EXIF', "Exif\0\0GPS-data")));
        $this->assertTrue(WebpInfo::hasMetadata($file . "\0"));
        $this->assertTrue(WebpInfo::inspect($file . 'x')['trailing']);
        $this->assertFalse(WebpInfo::inspect($file)['trailing']);
    }

    public function testStripDropsTrailingBytes(): void
    {
        $clean = WebpInfo::stripMetadata(self::webp([self::plain()]) . 'trailing GPS junk');
        $this->assertNotNull($clean);
        $this->assertFalse(WebpInfo::hasMetadata($clean));
        $this->assertStringNotContainsString('GPS', $clean);
    }

    public function testTrailingBytesInAFileOnDiskCountAsMetadata(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'webp');
        try {
            file_put_contents($path, self::webp([self::plain()]));
            $this->assertFalse(WebpInfo::fileHasMetadata($path));
            file_put_contents($path, self::webp([self::plain()]) . 'junk');
            $this->assertTrue(WebpInfo::fileHasMetadata($path));
        } finally {
            @unlink($path);
        }
    }

    public function testStripRemovesExifXmpAndTheFlags(): void
    {
        $file = self::webp([self::vp8x(0x08 | 0x04 | 0x20), self::chunk('ICCP', 'icc'), self::plain(), self::chunk('EXIF', "Exif\0\0GPS-data"), self::chunk('XMP ', '<x/>')]);
        $clean = WebpInfo::stripMetadata($file);
        $this->assertNotNull($clean);
        $this->assertFalse(WebpInfo::hasMetadata($clean));
        $info = WebpInfo::inspect($clean);
        $this->assertTrue($info['icc'], 'the colour profile stays');
        $this->assertStringNotContainsString('GPS', $clean);
        $this->assertSame(strlen($clean) - 8, unpack('V', substr($clean, 4, 4))[1], 'RIFF size is rewritten');
    }

    public function testStripOfMalformedIsNull(): void
    {
        $this->assertNull(WebpInfo::stripMetadata('nope'));
    }
}
