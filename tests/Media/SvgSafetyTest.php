<?php
namespace Divi5Mcp\Tests\Media;

use Divi5Mcp\Media\SvgSafety;
use PHPUnit\Framework\TestCase;

final class SvgSafetyTest extends TestCase
{
    private static function svg(string $inner, string $attrs = ''): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 100 50" ' . $attrs . '>' . $inner . '</svg>';
    }

    /** @dataProvider benign */
    public function testBenign(string $svg): void
    {
        $r = SvgSafety::check($svg);
        $this->assertSame([], $r['problems']);
        $this->assertTrue($r['safe']);
    }

    public function benign(): array
    {
        return [
            'logo' => [self::svg('<path d="M0 0h100v50z" fill="#123"/><circle cx="5" cy="5" r="4" fill="red"/><text x="1" y="2">Brand on x</text>')],
            'gradient' => [self::svg('<defs><linearGradient id="g"><stop offset="0" stop-color="#fff"/><stop offset="1" stop-color="#000"/></linearGradient></defs><rect width="100" height="50" fill="url(#g)"/>')],
            'clipPath' => [self::svg('<defs><clipPath id="c"><rect width="10" height="10"/></clipPath></defs><g clip-path="url(#c)"><rect width="50" height="50"/></g>')],
            'mask' => [self::svg('<mask id="m"><rect width="9" height="9" fill="#fff"/></mask><rect mask="url(#m)" width="9" height="9"/>')],
            'use' => [self::svg('<defs><path id="p" d="M0 0h5v5z"/></defs><use href="#p"/><use xlink:href="#p" x="5"/>')],
            'style' => [self::svg('<style>.a{fill:#f00}.b{fill:url(#g)}</style><rect class="a" width="3" height="3"/>')],
            'embedded png' => [self::svg('<image href="data:image/png;base64,iVBORw0KGgo=" width="3" height="3"/>')],
            'animate' => [self::svg('<rect width="3" height="3"><animate attributeName="width" from="3" to="9" dur="1s"/></rect>')],
            'internal link' => [self::svg('<a href="#top"><rect width="3" height="3"/></a>')],
            'inline style' => [self::svg('<rect style="fill:#123;stroke:url(#g)" width="3" height="3"/>')],
            'style classes' => [self::svg('<style>.a{fill:#123}.b{stroke:#fff;filter:url("#f")}@media (min-width:600px){.a{fill:red}}</style><rect class="a b" width="3" height="3"/>')],
            'xml space' => [self::svg('<text xml:space="preserve" xml:lang="nl" x="1" y="1">a  b</text>')],
            'filter' => [self::svg('<filter id="f"><feGaussianBlur stdDeviation="2"/><feOffset dx="1"/></filter><rect filter="url(#f)" width="3" height="3"/>')],
            'transform' => [self::svg('<g transform="translate(1,2) rotate(3)"><rect width="3" height="3"/></g>')],
            'prefixed svg' => ['<s:svg xmlns:s="http://www.w3.org/2000/svg" viewBox="0 0 1 1"><s:rect width="1" height="1"/></s:svg>'],
            'title desc' => [self::svg('<title>Logo</title><desc>Het logo</desc><rect width="3" height="3"/>')],
        ];
    }

    public function testTitleAndDescAreReported(): void
    {
        $r = SvgSafety::check(self::svg('<title>Logo</title><desc>Het logo</desc><rect width="3" height="3"/>'));
        $this->assertTrue($r['safe']);
        $this->assertCount(2, $r['notes']);
        $this->assertSame([], SvgSafety::check(self::svg('<rect width="3" height="3"/>'))['notes']);
    }

    /** @dataProvider bad */
    public function testRefused(string $svg, string $needle): void
    {
        $r = SvgSafety::check($svg);
        $this->assertFalse($r['safe'], $svg);
        $this->assertStringContainsStringIgnoringCase($needle, implode(' | ', $r['problems']));
    }

    public function bad(): array
    {
        return [
            'script' => [self::svg('<script>alert(1)</script>'), '<script>'],
            'script cdata' => [self::svg('<script><![CDATA[alert(1)]]></script>'), '<script>'],
            'onload' => [self::svg('<rect width="1" height="1" onclick="x()"/>'), 'event handler'],
            'onload root' => [self::svg('', 'onload="x()"'), 'event handler'],
            'onload entity' => [self::svg('<rect width="1" height="1" &#111;nclick="x()"/>'), ''],
            'javascript href' => [self::svg('<a href="javascript:alert(1)"><rect/></a>'), 'javascript:'],
            'javascript spaced' => [self::svg('<a href="java&#9;script:alert(1)"><rect/></a>'), 'javascript:'],
            'javascript encoded' => [self::svg('<a href="&#106;avascript:alert(1)"><rect/></a>'), 'javascript:'],
            'data html' => [self::svg('<image href="data:text/html;base64,PHNjcmlwdD4=" width="1" height="1"/>'), 'data:'],
            'data svg' => [self::svg('<image href="data:image/svg+xml;base64,PHN2Zz4=" width="1" height="1"/>'), 'data:'],
            'foreignObject' => [self::svg('<foreignObject><div/></foreignObject>'), 'foreignObject'],
            'iframe' => [self::svg('<iframe src="x"/>'), '<iframe>'],
            'embed' => [self::svg('<embed src="x"/>'), '<embed>'],
            'object' => [self::svg('<object data="x"/>'), '<object>'],
            'a external' => [self::svg('<a href="https://evil.test/"><rect/></a>'), 'external'],
            'a xlink external' => [self::svg('<a xlink:href="https://evil.test/"><rect/></a>'), 'external'],
            'href external' => [self::svg('<rect href="https://evil.test/"/>'), 'href'],
            'use external' => [self::svg('<use href="https://evil.test/x.svg#a"/>'), '<use>'],
            'use relative' => [self::svg('<use xlink:href="other.svg#a"/>'), '<use>'],
            'image external' => [self::svg('<image href="https://evil.test/a.png" width="1" height="1"/>'), '<image>'],
            'style import' => [self::svg('<style>@import url(#x);</style>'), '@import'],
            'style url external' => [self::svg('<style>.a{fill:url(https://evil.test/a)}</style>'), 'url()'],
            'style url data' => [self::svg('<style>.a{background:url(data:text/html,x)}</style>'), 'url()'],
            'style escape' => [self::svg('<style>.a{fill:\75rl(https://e.test)}</style>'), 'escape'],
            'attr url external' => [self::svg('<rect filter="url(https://evil.test/f.svg#x)" width="1" height="1"/>'), 'url()'],
            'doctype' => ['<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY a "b">]><svg xmlns="http://www.w3.org/2000/svg"/>', 'doctype'],
            'doctype plain' => ['<!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd"><svg xmlns="http://www.w3.org/2000/svg"/>', 'doctype'],
            'entity' => ['<?xml version="1.0"?><!ENTITY a "b"><svg xmlns="http://www.w3.org/2000/svg"/>', 'entity'],
            'processing instruction' => [self::svg('<?xml-stylesheet href="x.css"?>'), 'processing'],
            'php pi' => [self::svg('<?php echo 1; ?>'), 'processing'],
            'animate href' => [self::svg('<a href="#x"><animate attributeName="href" values="#a;#b" dur="1s"/></a>'), 'href'],
            'set xlink href' => [self::svg('<a href="#x"><set attributeName="xlink:href" to="#b"/></a>'), 'href'],
            'not xml' => ['<svg><rect></svg>', 'well-formed'],
            'wrong root' => ['<html xmlns="http://www.w3.org/1999/xhtml"/>', 'root'],
            'empty' => ['', 'empty'],
            'too big' => [self::svg(str_repeat('<rect width="1" height="1"/>', 20000)), '512 KB'],
            // Namespace allow-list.
            'xhtml img' => [self::svg('<h:img xmlns:h="http://www.w3.org/1999/xhtml" src="http://evil/p.gif"/>'), 'h:img'],
            'xhtml meta refresh' => [self::svg('<h:meta xmlns:h="http://www.w3.org/1999/xhtml" http-equiv="refresh" content="0;url=http://evil/"/>'), 'h:meta'],
            'xhtml video' => [self::svg('<h:video xmlns:h="http://www.w3.org/1999/xhtml" src="http://evil/v.mp4"/>'), 'h:video'],
            'xhtml form' => [self::svg('<h:form xmlns:h="http://www.w3.org/1999/xhtml" action="http://evil/"/>'), 'h:form'],
            'xhtml root' => ['<svg xmlns="http://www.w3.org/1999/xhtml"><img src="http://evil/p.gif"/></svg>', 'namespace'],
            'other namespace root' => ['<svg xmlns="http://example.com/ns"><rect/></svg>', 'namespace'],
            'no namespace' => ['<svg viewBox="0 0 1 1"><rect width="1" height="1"/></svg>', 'namespace'],
            'no namespace child' => [self::svg('<rect xmlns="" width="1" height="1"/>'), 'namespace'],
            'unknown svg element' => [self::svg('<video src="http://evil/v.mp4"/>'), '<video>'],
            'feImage' => [self::svg('<filter id="f"><feImage href="http://evil/x.png"/></filter>'), 'feImage'],
            'text/foreign script' => [self::svg('<g><script xmlns="http://www.w3.org/1999/xhtml">x</script></g>'), 'script'],
            'metadata' => [self::svg('<metadata>design tool data</metadata>'), 'metadata'],
            'rdf in metadata' => [self::svg('<metadata><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"/></metadata>'), 'metadata'],
            'inkscape attribute' => [self::svg('<rect xmlns:inkscape="http://www.inkscape.org/namespaces/inkscape" inkscape:label="x" width="1" height="1"/>'), 'plain'],
            'sodipodi element' => [self::svg('<sodipodi:namedview xmlns:sodipodi="http://sodipodi.sourceforge.net/DTD/sodipodi-0.dtd"/>'), 'plain'],
            'foreign attribute namespace' => [self::svg('<rect xmlns:x="http://example.com/x" x:y="1" width="1" height="1"/>'), 'namespace'],
            'undeclared prefix attribute' => ['<svg xmlns="http://www.w3.org/2000/svg"><a xlink:href="https://evil.test/"><rect/></a></svg>', 'prefix'],
            'xml base' => [self::svg('<use href="#a" xml:base="http://evil/"/>'), 'xml:base'],
            'xml base on root' => [self::svg('', 'xml:base="http://evil/"'), 'xml:base'],
            // CSS that fetches without url(.
            'image-set style element' => [self::svg("<style>.a{background:image-set('//evil/x.png' 1x)}</style>"), 'image-set'],
            'webkit image-set' => [self::svg("<style>.a{background:-webkit-image-set('//evil/x.png' 1x)}</style>"), 'image-set'],
            'src function' => [self::svg('<style>.a{background:src("//evil/x.png")}</style>'), 'src'],
            'image-set style attribute' => [self::svg("<rect style=\"fill:image-set('//evil/x.png' 1x)\" width=\"1\" height=\"1\"/>"), 'image-set'],
            'src style attribute' => [self::svg('<rect style="fill:src(\'//evil/x.png\')" width="1" height="1"/>'), 'src'],
            'cross-fade' => [self::svg('<style>.a{background:cross-fade(url(#a), url(#b), 50%)}</style>'), 'cross-fade'],
            'element function' => [self::svg('<style>.a{background:element(#x)}</style>'), 'element'],
            'image function' => [self::svg('<style>.a{background:image("//evil/x.png")}</style>'), 'image'],
            'attr function' => [self::svg('<style>.a{background:attr(data-x)}</style>'), 'attr'],
            'image-set with space' => [self::svg("<style>.a{background:image-set ('//evil/x.png' 1x)}</style>"), 'image-set'],
            'quoted url external' => [self::svg('<style>.a{fill:url("//evil/x.png")}</style>'), 'url()'],
            'quoted url style attribute' => [self::svg('<rect style="fill:url(\'https://evil/x.png\')" width="1" height="1"/>'), 'url()'],
            'url data in style attribute' => [self::svg('<rect style="fill:url(data:image/png;base64,AAAA)" width="1" height="1"/>'), 'url()'],
            'import in attribute' => [self::svg('<rect style="@import url(#a)" width="1" height="1"/>'), '@import'],
            'unclosed css string' => [self::svg("<style>.a{background:image('x}</style>"), 'not closed'],
            // Scripting through animation.
            'set onclick' => [self::svg('<rect width="1" height="1"><set attributeName="onclick" to="alert(1)"/></rect>'), 'event handler'],
            'animate onclick' => [self::svg('<rect width="1" height="1"><animate attributeName="onclick" values="a;b" dur="1s"/></rect>'), 'event handler'],
            'animate onload mixed case' => [self::svg('<rect width="1" height="1"><animate attributeName=" OnLoad " values="a;b" dur="1s"/></rect>'), 'event handler'],
            'set href plain' => [self::svg('<a href="#x"><set attributeName="href" to="javascript:alert(1)"/></a>'), 'javascript'],
            'animate to external css' => [self::svg("<rect width=\"1\" height=\"1\"><set attributeName=\"style\" to=\"fill:image-set('//e/x.png' 1x)\"/></rect>"), 'image-set'],
        ];
    }

    public function testCandidateByMimeAndRoot(): void
    {
        $svg = '<?xml version="1.0"?><!-- c --><svg xmlns="http://www.w3.org/2000/svg"/>';
        $this->assertTrue(SvgSafety::isCandidate('image/svg+xml', $svg));
        $this->assertTrue(SvgSafety::isCandidate('text/xml', "\xEF\xBB\xBF  " . $svg));
        $this->assertTrue(SvgSafety::isCandidate('text/plain', '<svg xmlns="http://www.w3.org/2000/svg"/>'));
        $this->assertTrue(SvgSafety::isCandidate('application/xml', '<s:svg xmlns:s="http://www.w3.org/2000/svg"/>'));
        $this->assertTrue(SvgSafety::isCandidate('image/svg+xml', '<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY a "b">]><svg/>'), 'a DOCTYPE SVG is classified as SVG (and then refused by check())');
        // Raster images with "<svg" in their metadata are not SVG.
        foreach (['image/jpeg', 'image/png', 'image/webp', 'video/mp4', 'application/octet-stream', ''] as $mime) {
            $this->assertFalse(SvgSafety::isCandidate($mime, "\xFF\xD8\xFF<svg xmlns=\"x\">"), $mime);
        }
        // A text or XML document whose root is not svg is not an SVG either.
        $this->assertFalse(SvgSafety::isCandidate('text/xml', '<html><body><svg/></body></html>'));
        $this->assertFalse(SvgSafety::isCandidate('text/plain', 'Hello <svg> world'));
        $this->assertFalse(SvgSafety::isCandidate('text/xml', '<svgfoo/>'));
    }

    public function testDownloadCap(): void
    {
        $this->assertSame(1048576, SvgSafety::downloadCapForUrl('https://example.com/a/logo.SVG?x=1'));
        $this->assertNull(SvgSafety::downloadCapForUrl('https://example.com/a/logo.png'));
        $this->assertNull(SvgSafety::downloadCapForUrl('https://example.com/download?f=a.svg'));
        $this->assertGreaterThan(SvgSafety::MAX_BYTES, SvgSafety::DOWNLOAD_CAP, 'a download over the file limit is still read far enough to be refused');
    }

    public function testPlainFragmentsStillAllowedInAttributesAndCss(): void
    {
        $r = SvgSafety::check(self::svg('<defs><linearGradient id="g1"/><clipPath id="c1"><rect width="1" height="1"/></clipPath></defs><g clip-path="url(#c1)" fill="url(#g1)" style="mask:url(&quot;#m&quot;)"><use xlink:href="#a"/></g>'));
        $this->assertSame([], $r['problems']);
    }

    public function testDimensions(): void
    {
        $this->assertSame([100, 50], SvgSafety::dimensions(self::svg('')));
        $this->assertSame([24, 24], SvgSafety::dimensions('<svg width="24px" height="24"/>'));
        $this->assertSame([0, 0], SvgSafety::dimensions('<svg/>'));
    }
}
