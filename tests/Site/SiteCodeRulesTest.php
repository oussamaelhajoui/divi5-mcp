<?php
namespace Divi5Mcp\Tests\Site;

use Divi5Mcp\Site\SiteCodeRules;
use PHPUnit\Framework\TestCase;

final class SiteCodeRulesTest extends TestCase
{
    private function refused(string $content, string $needle): void
    {
        try {
            SiteCodeRules::checkContent($content);
            $this->fail('accepted: ' . $content);
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsStringIgnoringCase($needle, $e->getMessage());
        }
    }

    public function testAcceptsHeadTags(): void
    {
        $ok = "<link rel=\"preconnect\" href=\"https://fonts.gstatic.com\" crossorigin>\r\n<meta name=\"x\" content=\"y\">\n"
            . "<style>.a > .b { color: red }</style>\n<!-- note -->\n<script>if (a < b && c > d) { x('</div>'); }</script>";
        $out = SiteCodeRules::checkContent($ok);
        $this->assertStringNotContainsString("\r", $out);
        $this->assertSame(
            '<noscript><iframe src="https://example.org/ns" height="0" width="0"></iframe></noscript>',
            SiteCodeRules::checkContent('<noscript><iframe src="https://example.org/ns" height="0" width="0"></iframe></noscript>')
        );
        SiteCodeRules::checkContent('<script src="https://example.org/a.js" defer></script>');
    }

    public function testRefusesPhpAndOtherMarkup(): void
    {
        $this->refused('<?php echo 1; ?>', 'PHP');
        $this->refused('<script><?= 1 ?></script>', 'PHP');
        $this->refused('<?xml version="1.0"?>', 'PHP');
        $this->refused('<div>hi</div>', 'not allowed');
        $this->refused('<base href="https://evil.test/">', 'not allowed');
        $this->refused('hello', 'text outside');
        $this->refused('<script>alert(1)', 'closing');
        $this->refused('<iframe src="x"></iframe>', 'inside <noscript>');
        $this->refused('<noscript><img src="x">', 'noscript');
        $this->refused('<!-- open', 'comment');
        $this->refused('   ', 'empty');
        $this->refused(str_repeat('<meta name="a" content="b">', 1000), '20 KB');
        $this->refused("<meta name=\"a\" content=\"\xff\">", 'UTF-8');
        $this->refused('<link rel="x" < >', 'valid tag');
    }

    public function testIdsScopeAndOrigin(): void
    {
        $this->assertSame('preload-hero-image', SiteCodeRules::slug(' Preload: Hero image! '));
        $this->assertSame('snippet', SiteCodeRules::slug('!!!'));
        $this->assertSame('a_b-1', SiteCodeRules::validId('a_b-1'));
        $this->assertSame('site', SiteCodeRules::scope(null));
        $this->assertSame([3, 7], SiteCodeRules::scope([7, '3', 7]));
        foreach (['Bad', '-x', str_repeat('a', 65)] as $bad) {
            try {
                SiteCodeRules::validId($bad);
                $this->fail('accepted id ' . $bad);
            } catch (\InvalidArgumentException $e) {
                $this->addToAssertionCount(1);
            }
        }
        foreach ([[], [0], 'all', [1.5]] as $bad) {
            try {
                SiteCodeRules::scope($bad);
                $this->fail('accepted scope');
            } catch (\InvalidArgumentException $e) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame('https://fonts.gstatic.com', SiteCodeRules::origin('HTTPS://Fonts.gstatic.com/'));
        $this->assertSame('https://cdn.example.org:8443', SiteCodeRules::origin('https://cdn.example.org:8443'));
        foreach (['fonts.gstatic.com', 'https://a.test/path', 'javascript://x', 'https://u:p@a.test', 'https://a.test?x=1'] as $bad) {
            try {
                SiteCodeRules::origin($bad);
                $this->fail('accepted origin ' . $bad);
            } catch (\InvalidArgumentException $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testTagBuilders(): void
    {
        $this->assertSame('<link rel="preconnect" href="https://a.test" crossorigin>', SiteCodeRules::preconnectTag('https://a.test', true));
        $this->assertSame('<link rel="preconnect" href="https://a.test">', SiteCodeRules::preconnectTag('https://a.test', false));
        $tag = SiteCodeRules::preloadImageTag('https://s.test/a.webp?x=1&y="2"', 'https://s.test/a-300.webp 300w, https://s.test/a.webp 1200w', '(max-width: 1200px) 100vw, 1200px', 'image/webp');
        $this->assertSame('<link rel="preload" as="image" href="https://s.test/a.webp?x=1&amp;y=&quot;2&quot;" fetchpriority="high" imagesrcset="https://s.test/a-300.webp 300w, https://s.test/a.webp 1200w" imagesizes="(max-width: 1200px) 100vw, 1200px" type="image/webp">', $tag);
        $this->assertSame('<link rel="preload" as="image" href="https://s.test/a.jpg" fetchpriority="high">', SiteCodeRules::preloadImageTag('https://s.test/a.jpg', '', 'ignored', 'image/jpeg'));
        // The generated tags pass the content check.
        SiteCodeRules::checkContent($tag);
    }

    public function testRenderSelectsByLocationScopeAndPriority(): void
    {
        $set = [
            ['id' => 'b', 'location' => 'head', 'scope' => 'site', 'enabled' => true, 'priority' => 10, 'type' => 'html', 'content' => '<meta name="b">'],
            ['id' => 'a', 'location' => 'head', 'scope' => 'site', 'enabled' => true, 'priority' => 10, 'type' => 'html', 'content' => '<meta name="a">'],
            ['id' => 'first', 'location' => 'head', 'scope' => [5], 'enabled' => true, 'priority' => 1, 'type' => 'html', 'content' => '<meta name="first">'],
            ['id' => 'off', 'location' => 'head', 'scope' => 'site', 'enabled' => false, 'priority' => 0, 'type' => 'html', 'content' => '<meta name="off">'],
            ['id' => 'foot', 'location' => 'footer', 'scope' => 'site', 'enabled' => true, 'priority' => 0, 'type' => 'html', 'content' => '<script>x()</script>'],
            ['id' => 'vp', 'location' => 'head', 'scope' => 'site', 'enabled' => true, 'priority' => 0, 'type' => 'viewport_zoom', 'content' => SiteCodeRules::VIEWPORT_META],
            ['id' => 'evil', 'location' => 'head', 'scope' => 'site', 'enabled' => true, 'priority' => 0, 'type' => 'html', 'content' => '<?php x(); ?>'],
        ];
        $this->assertSame("<meta name=\"first\">\n<meta name=\"a\">\n<meta name=\"b\">\n", SiteCodeRules::render($set, 'head', 5, false));
        $this->assertSame("<meta name=\"a\">\n<meta name=\"b\">\n", SiteCodeRules::render($set, 'head', 6, false));
        $this->assertStringStartsWith(SiteCodeRules::VIEWPORT_META . "\n", SiteCodeRules::render($set, 'head', 0, true));
        $this->assertSame("<script>x()</script>\n", SiteCodeRules::render($set, 'footer', 0, false));
        $this->assertSame('', SiteCodeRules::render($set, 'body_open', 0, false));
        $this->assertTrue(SiteCodeRules::wantsViewport($set, 0));
        $this->assertSame(6, SiteCodeRules::activeCount($set));
    }

    public function testUpsertLimits(): void
    {
        $one = ['id' => 'a', 'type' => 'html', 'content' => '<meta name="a">'];
        $r = SiteCodeRules::upsert([], $one);
        $this->assertTrue($r['created']);
        $r = SiteCodeRules::upsert($r['snippets'], ['content' => '<meta name="z">'] + $one);
        $this->assertFalse($r['created']);
        $this->assertCount(1, $r['snippets']);
        $this->assertSame('<meta name="z">', $r['snippets'][0]['content']);

        $big = [];
        for ($i = 0; $i < 5; $i++) {
            $big[] = ['id' => 's' . $i, 'type' => 'html', 'content' => str_repeat('x', 20000)];
        }
        try {
            SiteCodeRules::upsert($big, ['id' => 'more', 'type' => 'html', 'content' => str_repeat('y', 5000)]);
            $this->fail('total limit not enforced');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('100 KB', $e->getMessage());
        }
        $vp = ['id' => 'vp', 'type' => 'viewport_zoom', 'content' => SiteCodeRules::VIEWPORT_META];
        $r = SiteCodeRules::upsert([], $vp);
        $this->expectException(\InvalidArgumentException::class);
        SiteCodeRules::upsert($r['snippets'], ['id' => 'vp2'] + $vp);
    }

    public function testHashChangesWithContent(): void
    {
        $a = [['id' => 'a', 'content' => '<meta name="a">']];
        $b = [['id' => 'a', 'content' => '<meta name="b">']];
        $this->assertNotSame(SiteCodeRules::hash($a), SiteCodeRules::hash($b));
        $this->assertSame(16, strlen(SiteCodeRules::hash([])));
    }
}
