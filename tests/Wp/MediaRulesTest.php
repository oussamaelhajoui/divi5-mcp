<?php
namespace Divi5Mcp\Tests\Wp;

use Divi5Mcp\Wp\MediaRules;
use Divi5Mcp\Wp\SiteCatalog;
use PHPUnit\Framework\TestCase;

final class MediaRulesTest extends TestCase
{
    /** @dataProvider badUrls */
    public function testBadUrls(string $url): void
    {
        $this->assertNotNull(MediaRules::urlProblem($url), $url);
    }

    public function badUrls(): array
    {
        return [['ftp://x.test/a.jpg'], ['file:///etc/passwd'], ['http://localhost/a.jpg'], ['http://127.0.0.1/a.jpg'], ['http://10.0.0.5/a.jpg'],
            ['http://192.168.1.1/a.jpg'], ['http://[::1]/a.jpg'], ['http://169.254.169.254/x'], ['https://u:p@x.test/a.jpg'], ['nonsense']];
    }

    public function testGoodUrl(): void
    {
        $this->assertNull(MediaRules::urlProblem('https://images.example.com/a/b.jpg?x=1'));
    }

    /** @dataProvider badNames */
    public function testBadFilenames(string $slug): void
    {
        $this->assertNotNull(MediaRules::filenameProblem($slug), $slug);
    }

    public function badNames(): array
    {
        return [['image'], ['img-1'], ['photo-final'], ['dsc-0042'], ['abc-d'], ['bad'], ['screenshot-2024'], ['unsplash-photo-12345'], ['badkamer']];
    }

    public function testGoodFilename(): void
    {
        $this->assertNull(MediaRules::filenameProblem('witte-marmeren-badkamer-tegels'));
        $this->assertNull(MediaRules::filenameProblem('badkamer-tegels'));
    }

    public function testAlt(): void
    {
        $this->assertNotNull(MediaRules::altProblem('tegels', 'witte-marmeren-tegels'));
        $this->assertNotNull(MediaRules::altProblem('Witte marmeren tegels', 'witte-marmeren-tegels'));
        $this->assertNull(MediaRules::altProblem('Witte marmeren tegels in een badkamer', 'witte-marmeren-tegels'));
    }

    public function testHelpers(): void
    {
        $this->assertSame('Witte marmeren tegels', MediaRules::humanize('witte-marmeren-tegels'));
        $this->assertSame(1920, MediaRules::maxWidth(null));
        $this->assertSame(800, MediaRules::maxWidth('800'));
        $this->expectException(\InvalidArgumentException::class);
        MediaRules::maxWidth(100);
    }

    public function testAnimatedGifDetection(): void
    {
        $frame = "\x00\x21\xF9\x04\x00\x0A\x00\x00\x00\x2C";
        $this->assertTrue(MediaRules::isAnimatedGif('GIF89a' . $frame . 'xx' . $frame . 'yy'));
        $this->assertFalse(MediaRules::isAnimatedGif('GIF89a' . $frame . 'xx'));
    }

    public function testExamplesKeepTheRichestSmallEnoughSets(): void
    {
        $acc = ['examples' => []];
        foreach ([1, 5, 50, 2, 300, 9, 20, 30] as $n) {
            SiteCatalog::addExample($acc, 'divi/text', (object) ['k' => str_repeat('x', $n)]);
        }
        SiteCatalog::addExample($acc, 'divi/text', (object) ['k' => str_repeat('y', 7000)]);
        $sets = SiteCatalog::richest($acc['examples']['divi/text'], 3);

        $lengths = array_values($sets);
        $this->assertCount(3, $sets);
        $this->assertGreaterThan($lengths[1], $lengths[0]);
        $this->assertLessThan(6000, $lengths[0]);
        $this->assertSame(strlen('{"k":"' . str_repeat('x', 300) . '"}'), $lengths[0]);
    }
}
