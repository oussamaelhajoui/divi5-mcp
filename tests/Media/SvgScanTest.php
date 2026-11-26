<?php
namespace Divi5Mcp\Tests\Media;

use Divi5Mcp\Media\SvgScan;
use PHPUnit\Framework\TestCase;

final class SvgScanTest extends TestCase
{
    private static function svg(string $inner, string $attrs = ''): string
    {
        return '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 10 10" ' . $attrs . '>' . $inner . '</svg>';
    }

    /** @return array<string, int> code => count */
    private static function codes(string $svg): array
    {
        $result = SvgScan::scan($svg);
        self::assertTrue($result['scanned'], 'scanned');
        $out = [];
        foreach ($result['findings'] as $finding) {
            $out[$finding['code']] = $finding['count'];
        }
        return $out;
    }

    public function testAPlainGraphicIsClean(): void
    {
        $svg = '<?xml version="1.0" encoding="UTF-8"?>' . self::svg(
            '<defs><linearGradient id="g"><stop offset="0" stop-color="#fff"/></linearGradient><style><![CDATA[.a{fill:url(#g);stroke:#000}]]></style></defs>'
            . '<g class="a"><path d="M0 0L10 10"/><use xlink:href="#p"/><text font-family="sans-serif">Contact one on one</text></g>'
        );
        $result = SvgScan::scan($svg);
        $this->assertSame(['scanned' => true, 'well_formed' => true, 'verdict' => 'clean', 'findings' => []], $result);
    }

    public function hostile(): array
    {
        return [
            'script' => [self::svg('<script>alert(1)</script>'), 'script'],
            'script mixed case' => [self::svg('<ScRiPt>alert(1)</sCrIpT>'), 'script'],
            'script self closing with href' => [self::svg('<script xlink:href="data:,alert(1)"/>'), 'script'],
            'script in cdata wrapper' => [self::svg('<script><![CDATA[alert(1)]]></script>'), 'script'],
            'script with prefix' => ['<s:svg xmlns:s="http://www.w3.org/2000/svg"><s:script>alert(1)</s:script></s:svg>', 'script'],
            'script in xhtml namespace' => [self::svg('<script xmlns="http://www.w3.org/1999/xhtml">alert(1)</script>'), 'script'],
            'script with newline in tag' => [self::svg("<script\n>alert(1)</script\n>"), 'script'],
            'script tag built from entities' => [self::svg('&#60;script&#62;alert(1)&#60;/script&#62;'), 'script'],
            'script from own entity' => ['<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY x "<script>alert(1)</script>">]><svg xmlns="http://www.w3.org/2000/svg">&x;</svg>', 'script'],
            'onload' => [self::svg('', 'onload="alert(1)"'), 'event_handler'],
            'onclick mixed case' => [self::svg('<rect width="1" height="1" OnClIcK="alert(1)"/>'), 'event_handler'],
            'handler without quotes or space' => ['<svg xmlns="http://www.w3.org/2000/svg"><rect width="1"/onmouseover=alert(1)></svg>', 'event_handler'],
            'handler after newline' => [self::svg("<rect width=\"1\"\n\tonfocus\n=\n'alert(1)'/>"), 'event_handler'],
            'handler after a > in a quoted value' => [self::svg('<rect width="1" id="a>b" onload="alert(1)"/>'), 'event_handler'],
            'handler after a megabyte of padding' => [self::svg('', 'data-x="' . str_repeat('a', 900000) . '" onload="alert(1)"'), 'event_handler'],
            'script after long name-like run' => [self::svg('<' . str_repeat('a', 900000) . '/><script>alert(1)</script>'), 'script'],
            'handler set by animation' => [self::svg('<set attributeName="onmouseover" to="alert(1)"/>'), 'event_handler'],
            'href set by animation' => [self::svg('<a><animate attributeName="xlink:href" values="javascript:alert(1)"/><rect/></a>'), 'event_handler'],
            'foreignObject' => [self::svg('<foreignObject><body xmlns="http://www.w3.org/1999/xhtml">x</body></foreignObject>'), 'foreign_object'],
            'foreignobject lower case' => [self::svg('<foreignobject><p>x</p></foreignobject>'), 'foreign_object'],
            'iframe' => [self::svg('<iframe src="about:blank"/>'), 'html_embed'],
            'javascript url' => [self::svg('<a xlink:href="javascript:alert(1)"><rect/></a>'), 'javascript_url'],
            'javascript url mixed case' => [self::svg('<a href="JaVaScRiPt:alert(1)"><rect/></a>'), 'javascript_url'],
            'javascript url with entities' => [self::svg('<a href="&#106;&#x61;vascript&#58;alert(1)"><rect/></a>'), 'javascript_url'],
            'javascript url with tab entity' => [self::svg('<a href="java&#x09;script:alert(1)"><rect/></a>'), 'javascript_url'],
            'javascript url double encoded' => [self::svg('<a href="&amp;#106;avascript:alert(1)"><rect/></a>'), 'javascript_url'],
            'javascript url from own entity' => ['<!DOCTYPE svg [<!ENTITY j "javascript:alert(1)">]><svg xmlns="http://www.w3.org/2000/svg"><a href="&j;"><rect/></a></svg>', 'javascript_url'],
            'external image' => [self::svg('<image href="https://evil.test/a.png"/>'), 'external_reference'],
            'external use protocol relative' => [self::svg('<use xlink:href="//evil.test/x.svg#a"/>'), 'external_reference'],
            'external css url' => [self::svg('<style>.a{fill:url( "http://evil.test/a" )}</style>'), 'external_reference'],
            'external link' => [self::svg('<a href="HTTPS://evil.test/"><rect/></a>'), 'external_reference'],
            'css import' => [self::svg('<style>@import url(x.css);</style>'), 'css_import'],
            'data html' => [self::svg('<image href="data:text/html;base64,PHNjcmlwdD4="/>'), 'data_uri_other'],
            'data svg' => [self::svg('<use href="data:image/svg+xml;base64,PHN2Zz4=#a"/>'), 'data_uri_other'],
            'data with spaces' => [self::svg('<image href=" d a t a : text/html , x"/>'), 'data_uri_other'],
            'doctype' => ['<!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd">' . self::svg(''), 'doctype_or_entity'],
            'utf-7 declaration' => ['<?xml version="1.0" encoding="UTF-7"?>' . self::svg('+ADw-script+AD4-alert(1)+ADw-/script+AD4-'), 'unusual_encoding'],
        ];
    }

    /** @dataProvider hostile */
    public function testHostileInputIsFlagged(string $svg, string $code): void
    {
        $found = self::codes($svg);
        $this->assertArrayHasKey($code, $found, 'found: ' . implode(',', array_keys($found)));
        $this->assertNotSame('clean', SvgScan::scan($svg)['verdict']);
    }

    public function testVerdictsAndCounts(): void
    {
        $dangerous = SvgScan::scan(self::svg('<script>a</script><script>b</script><rect onclick="x"/>'));
        $this->assertSame('dangerous', $dangerous['verdict']);
        $this->assertSame(['script' => 2, 'event_handler' => 1], self::codes(self::svg('<script>a</script><script>b</script><rect onclick="x"/>')));
        $review = SvgScan::scan(self::svg('<a href="https://example.test/"><rect/></a>'));
        $this->assertSame('review', $review['verdict']);
        $info = SvgScan::scan(self::svg('<image href="data:image/png;base64,iVBORw0KGgo="/>'));
        $this->assertSame('clean', $info['verdict'], 'an embedded bitmap is only noted');
        $this->assertSame(['data_uri_image' => 1], self::codes(self::svg('<image href="data:image/png;base64,iVBORw0KGgo="/>')));
    }

    public function testNothingOfTheFileIsReturned(): void
    {
        $result = SvgScan::scan(self::svg('<script>var secretToken = "abc123";</script><a href="https://evil.test/path?id=7"><rect/></a>'));
        $json = json_encode($result);
        $this->assertStringNotContainsString('secretToken', $json);
        $this->assertStringNotContainsString('evil.test', $json);
    }

    public function testBrokenXmlIsStillScanned(): void
    {
        $result = SvgScan::scan('<svg><rect><script>alert(1)</svg>');
        $this->assertTrue($result['scanned']);
        $this->assertFalse($result['well_formed']);
        $this->assertSame('dangerous', $result['verdict']);
    }

    public function testGzipIsRefusedNotUnpacked(): void
    {
        $gz = gzencode(self::svg('<script>alert(1)</script>'));
        $result = SvgScan::scan($gz);
        $this->assertFalse($result['scanned']);
        $this->assertStringContainsString('gzip', $result['reason']);
        $this->assertArrayNotHasKey('findings', $result);
    }

    public function testSizeEmptyAndBinary(): void
    {
        $this->assertFalse(SvgScan::scan('')['scanned']);
        $big = SvgScan::scan(self::svg(str_repeat('<rect/>', 160000)));
        $this->assertFalse($big['scanned']);
        $this->assertStringContainsString('1 MB', $big['reason']);
        $this->assertFalse(SvgScan::scan("\0\0\0\0")['scanned']);
    }

    public function testUtf16IsReadAndNoted(): void
    {
        $text = self::svg('<script>alert(1)</script>');
        $utf16 = "\xFF\xFE";
        foreach (str_split($text) as $char) {
            $utf16 .= $char . "\0";
        }
        $found = self::codes($utf16);
        $this->assertArrayHasKey('script', $found);
        $this->assertArrayHasKey('unusual_encoding', $found);
        // NUL bytes sprinkled into a tag name do not hide it.
        $this->assertArrayHasKey('script', self::codes(self::svg("<scr\0ipt>alert(1)</scr\0ipt>")));
    }

    public function testEntityExpansionIsBounded(): void
    {
        $bomb = '<!DOCTYPE svg [<!ENTITY a "' . str_repeat('aaaaaaaaaa', 1000) . '"><!ENTITY b "' . str_repeat('&a;', 1000) . '"><!ENTITY c "' . str_repeat('&b;', 50) . '">]><svg xmlns="http://www.w3.org/2000/svg">' . str_repeat('&c;', 20) . '</svg>';
        $start = microtime(true);
        $before = memory_get_usage();
        $result = SvgScan::scan($bomb);
        $this->assertTrue($result['scanned']);
        $this->assertSame('dangerous', $result['verdict']);
        $this->assertLessThan(5.0, microtime(true) - $start);
        $this->assertLessThan(64 * 1024 * 1024, memory_get_peak_usage() - $before);
    }
}
