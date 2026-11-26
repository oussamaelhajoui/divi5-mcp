<?php
namespace Divi5Mcp\Tests\Site;

use Divi5Mcp\Site\IconRules;
use Divi5Mcp\Site\RingBuffer;
use PHPUnit\Framework\TestCase;

final class IconRulesTest extends TestCase
{
    public function testIcon(): void
    {
        $this->assertNull(IconRules::iconProblem('image/png', 512, 512));
        $this->assertNull(IconRules::iconProblem('image/webp', 1024, 1024));
        $this->assertStringContainsString('square', (string) IconRules::iconProblem('image/png', 600, 512));
        $this->assertStringContainsString('512', (string) IconRules::iconProblem('image/png', 256, 256));
        $this->assertStringContainsString('SVG', (string) IconRules::iconProblem('image/svg+xml', 512, 512));
        $this->assertNotNull(IconRules::iconProblem('application/pdf', 512, 512));
    }

    public function testLogo(): void
    {
        $this->assertNull(IconRules::logoProblem('image/svg+xml'));
        $this->assertNotNull(IconRules::logoProblem('video/mp4'));
    }

    public function testSameSite(): void
    {
        $home = 'https://example.org';
        $this->assertSame('https://example.org/a.png', IconRules::sameSiteUrl('/a.png', $home));
        $this->assertSame('https://EXAMPLE.org/a.png', IconRules::sameSiteUrl('https://EXAMPLE.org/a.png', $home));
        $this->assertNull(IconRules::sameSiteUrl('https://evil.test/a.png', $home));
        $this->assertNull(IconRules::sameSiteUrl('//evil.test/a.png', $home));
        $this->assertNull(IconRules::sameSiteUrl('javascript:alert(1)', $home));
        $this->assertNull(IconRules::sameSiteUrl('https://u:p@example.org/a.png', $home));
    }

    public function testRing(): void
    {
        $e = [];
        for ($i = 0; $i < 13; $i++) {
            $e = RingBuffer::push($e, ['n' => $i]);
        }
        $this->assertCount(10, $e);
        $this->assertSame(12, RingBuffer::get($e, 0)['n']);
        $this->assertSame(3, RingBuffer::get($e, 9)['n']);
        $this->assertNull(RingBuffer::get($e, 10));
    }
}
