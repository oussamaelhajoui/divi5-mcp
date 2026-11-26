<?php
namespace Divi5Mcp\Tests\Seo;

use Divi5Mcp\Seo\LlmsTxt;
use Divi5Mcp\Seo\SiteFileRules;
use PHPUnit\Framework\TestCase;

final class SiteFilesTest extends TestCase
{
    public function testNamesAndPaths(): void
    {
        $this->assertSame('llms.txt', SiteFileRules::name('llms.txt'));
        foreach (['robots.txt', '../llms.txt', 'LLMS.TXT', null, 'wp-config.php'] as $bad) {
            try {
                SiteFileRules::name($bad);
                $this->fail('accepted');
            } catch (\InvalidArgumentException $e) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame('llms.txt', SiteFileRules::nameForPath('/llms.txt', ''));
        $this->assertSame('security.txt', SiteFileRules::nameForPath('/.well-known/security.txt', '/'));
        $this->assertSame('security.txt', SiteFileRules::nameForPath('/security.txt', ''));
        $this->assertSame('ads.txt', SiteFileRules::nameForPath('/blog/ads.txt', '/blog'));
        $this->assertNull(SiteFileRules::nameForPath('/ads.txt', '/blog'));
        $this->assertNull(SiteFileRules::nameForPath('/sub/llms.txt', ''));
        $this->assertNull(SiteFileRules::nameForPath('/robots.txt', ''));
        $this->assertNull(SiteFileRules::nameForPath('/llms.txt.php', ''));
    }

    public function testContent(): void
    {
        $this->assertSame("# A\n\n> b\n", SiteFileRules::content('llms.txt', "# A\r\n\r\n> b\r\n\r\n\r\n"));
        $bad = [
            ['llms.txt', '<?php phpinfo();', 'PHP'],
            ['llms.txt', "# A\n<script>alert(1)</script>", 'HTML'],
            ['humans.txt', "a\x01b", 'control'],
            ['humans.txt', "\xff", 'UTF-8'],
            ['humans.txt', "  \n ", 'empty'],
            ['humans.txt', str_repeat('a', 30000), 'limit'],
        ];
        foreach ($bad as [$name, $text, $needle]) {
            try {
                SiteFileRules::content($name, $text);
                $this->fail('accepted ' . $text);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsStringIgnoringCase($needle, $e->getMessage());
            }
        }
        // Markdown links and "a < b" stay.
        SiteFileRules::content('llms.txt', "# A\n- [Home](https://a.test/): 2 < 3\n");
    }

    public function testWarningsAndWinner(): void
    {
        $this->assertCount(2, SiteFileRules::warnings('security.txt', "Hello\n"));
        $this->assertSame([], SiteFileRules::warnings('security.txt', "Contact: mailto:s@a.test\nExpires: " . gmdate('Y-m-d', time() + 86400 * 30) . "T00:00:00Z\n"));
        $this->assertCount(1, SiteFileRules::warnings('security.txt', "Contact: mailto:s@a.test\nExpires: 2001-01-01T00:00:00Z\n"));
        $this->assertCount(1, SiteFileRules::warnings('llms.txt', "no heading\n"));
        $this->assertSame([], SiteFileRules::warnings('ads.txt', "google.com, pub-1, DIRECT, f08c47fec0942fa0\n"));
        $this->assertTrue(SiteFileRules::robotsBlocksAll("User-agent: *\nDisallow: /\n"));
        $this->assertTrue(SiteFileRules::robotsBlocksAll("User-agent: Googlebot\nUser-agent: *\nDisallow: / # all\n"));
        $this->assertFalse(SiteFileRules::robotsBlocksAll("User-agent: *\nDisallow: /wp-admin/\nAllow: /wp-admin/admin-ajax.php\n\nUser-agent: BadBot\nDisallow: /\nSitemap: https://a.test/s.xml\n"));
        $this->assertFalse(SiteFileRules::robotsBlocksAll(''));
        $this->assertSame('physical_file', SiteFileRules::winner(true, true, true));
        $this->assertSame('seo_plugin', SiteFileRules::winner(false, true, true));
        $this->assertSame('divi5_mcp', SiteFileRules::winner(false, false, true));
        $this->assertSame('none', SiteFileRules::winner(false, false, false));
    }

    public function testLlmsTxtBuild(): void
    {
        $text = LlmsTxt::build(
            ['name' => 'Bakkerij <b>Test</b>', 'summary' => "Fresh bread\nevery day", 'url' => 'https://a.test/', 'language' => 'nl', 'languages' => ['en'], 'location' => 'Utrecht'],
            ['name' => 'Bakkerij Test', 'street' => 'Straat 1', 'postal_code' => '1234 AB', 'city' => 'Utrecht', 'country' => 'NL', 'phone' => '+31 30 000', 'area_served' => 'Utrecht, Zeist'],
            [
                ['id' => 1, 'parent' => 0, 'title' => 'Home', 'url' => 'https://a.test/', 'description' => 'Welcome'],
                ['id' => 2, 'parent' => 0, 'title' => 'Services [all]', 'url' => 'https://a.test/services/', 'description' => ''],
                ['id' => 3, 'parent' => 2, 'title' => 'Cakes', 'url' => 'https://a.test/services/cakes/', 'description' => str_repeat('x', 300)],
                ['id' => 4, 'parent' => 3, 'title' => 'Wedding cakes', 'url' => 'https://a.test/services/cakes/wedding (new)/', 'description' => '<p>Big &amp; tall</p>'],
                ['id' => 5, 'parent' => 99, 'title' => 'Orphan', 'url' => 'https://a.test/orphan/', 'description' => 'x'],
            ]
        );
        $this->assertStringStartsWith("# Bakkerij Test\n\n> Fresh bread every day\n\n- Website: https://a.test/\n- Main language: nl (also available in: en)\n- Area: Utrecht\n- Business: Bakkerij Test, Straat 1, 1234 AB Utrecht, NL\n- Phone: +31 30 000\n- Serves: Utrecht, Zeist\n\n## Pages\n\n- [Home](https://a.test/): Welcome\n- [Services (all)](https://a.test/services/)\n- [Orphan](https://a.test/orphan/): x\n\n## Services (all)\n\n- [Cakes](https://a.test/services/cakes/): ", str_replace('## Services [all]', '## Services (all)', $text));
        $this->assertStringContainsString('- [Wedding cakes](https://a.test/services/cakes/wedding%20%28new%29/): Big & tall', $text);
        $this->assertStringContainsString('…', $text);
        SiteFileRules::content('llms.txt', $text);
        $this->assertSame([], SiteFileRules::warnings('llms.txt', $text));
    }
}
