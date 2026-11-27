<?php
namespace Divi5Mcp\Tests\Tracking;

use Divi5Mcp\Tracking\PageTagParser;
use Divi5Mcp\Tracking\TagIds;
use PHPUnit\Framework\TestCase;

final class PageTagParserTest extends TestCase
{
    private static function gtm(string $id, string $layer = 'dataLayer', string $host = 'www.googletagmanager.com'): string
    {
        return "<script>(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':\nnew Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],\nj=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;j.src=\n'https://" . $host . "/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);\n})(window,document,'script','" . $layer . "','" . $id . "');</script>";
    }

    private static function noscript(string $id): string
    {
        return '<noscript><iframe src="https://www.googletagmanager.com/ns.html?id=' . $id . '" height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>';
    }

    private static function page(string $head, string $body): string
    {
        return "<!DOCTYPE html><html><head><title>T</title>\n" . $head . "\n</head><body class=\"home\">\n" . $body . "\n</body></html>";
    }

    public function testTagIds(): void
    {
        $this->assertTrue(TagIds::isGtm('GTM-ABC1234'));
        $this->assertFalse(TagIds::isGtm('gtm-abc1234'));
        $this->assertFalse(TagIds::isGtm('GTM-ABC1234 '));
        $this->assertFalse(TagIds::isGtm("GTM-ABC1234\n"));
        $this->assertFalse(TagIds::isGtm('G-ABC1234567'));
        $this->assertFalse(TagIds::isGtm(null));
        $this->assertTrue(TagIds::isGa4('G-ABC1234567'));
        $this->assertFalse(TagIds::isGa4('UA-12345-1'));
        $this->assertSame('gtm', TagIds::kind('GTM-ABC1234'));
        $this->assertSame('ga4', TagIds::kind('G-ABC1234567'));
        $this->assertSame('ads', TagIds::kind('AW-123456789'));
        $this->assertSame('google_tag', TagIds::kind('GT-ABCDEF'));
        $this->assertSame('adsense', TagIds::kind('ca-pub-1234567890123456'));
        $this->assertNull(TagIds::kind('hello'));
    }

    public function testOneContainerWithNoscriptAfterBody(): void
    {
        $page = PageTagParser::parse(self::page(self::gtm('GTM-ABC1234'), self::noscript('GTM-ABC1234') . '<div id="page-container"><h1>Hello</h1></div>'));
        $this->assertTrue($page['has_body']);
        $this->assertCount(1, $page['gtm']);
        $this->assertSame(['id' => 'GTM-ABC1234', 'source' => 'other', 'data_layer' => 'dataLayer', 'host' => 'www.googletagmanager.com', 'consent_gated' => false], $page['gtm'][0]);
        $this->assertSame([['id' => 'GTM-ABC1234', 'source' => 'other', 'position' => 'body_start']], $page['gtm_noscript']);
        $this->assertSame(['dataLayer'], $page['data_layers']);
        $this->assertSame(['gtm' => ['GTM-ABC1234' => 1], 'gtag' => []], PageTagParser::installs($page));
    }

    public function testTwoDifferentContainers(): void
    {
        $page = PageTagParser::parse(self::page(self::gtm('GTM-AAAA111') . self::gtm('GTM-BBBB222', 'dl2', 'sst.example.org'), '<p>x</p>'));
        $this->assertSame(['GTM-AAAA111' => 1, 'GTM-BBBB222' => 1], PageTagParser::installs($page)['gtm']);
        $this->assertSame('sst.example.org', $page['gtm'][1]['host']);
        $this->assertSame(['dataLayer', 'dl2'], $page['data_layers']);
        $this->assertSame([], $page['gtm_noscript']);
    }

    public function testSameIdTwiceWithSources(): void
    {
        $siteKit = "\n<!-- Google Tag Manager snippet added by Site Kit -->\n" . self::gtm('GTM-ABC1234') . "\n<!-- End Google Tag Manager snippet added by Site Kit -->\n";
        $gtm4wp = "\n<!-- Google Tag Manager for WordPress by gtm4wp.com -->\n<!-- GTM Container placement set to footer -->\n<script data-cfasync=\"false\" data-pagespeed-no-defer>var dataLayer_content = {\"pagePostType\":\"frontpage\"};dataLayer.push( dataLayer_content );</script>" . str_replace('<script>', '<script data-cfasync="false" data-pagespeed-no-defer>', self::gtm('GTM-ABC1234')) . "\n<!-- End Google Tag Manager for WordPress by gtm4wp.com -->";
        $footer = "<p>Content</p>\n<!-- GTM Container placement set to footer -->\n<!-- Google Tag Manager (noscript) -->\n" . self::noscript('GTM-ABC1234') . "\n<!-- End Google Tag Manager (noscript) -->";
        $page = PageTagParser::parse(self::page($siteKit . $gtm4wp . self::gtm('GTM-ABC1234'), "\n<!-- Google Tag Manager (noscript) snippet added by Site Kit -->\n" . self::noscript('GTM-ABC1234') . "\n<!-- End Google Tag Manager (noscript) snippet added by Site Kit -->\n" . $footer));
        $this->assertSame(['GTM-ABC1234' => 3], PageTagParser::installs($page)['gtm']);
        $this->assertSame(['site_kit', 'gtm4wp', 'other'], PageTagParser::sources($page['gtm'], 'GTM-ABC1234'));
        $this->assertSame([['id' => 'GTM-ABC1234', 'source' => 'site_kit', 'position' => 'body_start'], ['id' => 'GTM-ABC1234', 'source' => 'gtm4wp', 'position' => 'later']], $page['gtm_noscript']);
    }

    public function testLocalisedSiteKitCommentsStillCloseTheBlock(): void
    {
        $html = self::page("<!-- Google Tag Manager-snippet toegevoegd door Site Kit -->\n" . self::gtm('GTM-ABC1234') . "\n<!-- Einde Google Tag Manager-snippet toegevoegd door Site Kit -->\n" . self::gtm('GTM-ZZZZ999'), '');
        $page = PageTagParser::parse($html);
        $this->assertSame('site_kit', $page['gtm'][0]['source']);
        $this->assertSame('other', $page['gtm'][1]['source']);
    }

    public function testSnippetInsideACommentIsNotATag(): void
    {
        $html = self::page('<!-- ' . str_replace('-->', '', self::gtm('GTM-OLD0001')) . " -->\n<!--\n<script async src=\"https://www.googletagmanager.com/gtag/js?id=G-OLD0000001\"></script>\n-->", '<!-- ' . self::noscript('GTM-OLD0001') . ' --><p>Text</p>');
        $page = PageTagParser::parse($html);
        $this->assertSame([], $page['gtm']);
        $this->assertSame([], $page['gtag']);
        $this->assertSame([], $page['gtm_noscript']);
    }

    public function testCommentMarkerInsideAScriptIsNotAComment(): void
    {
        $html = self::page("<script>var a = '<!-- not a comment';</script>" . self::gtm('GTM-ABC1234') . "<script>var b = '-->';</script>", '');
        $this->assertCount(1, PageTagParser::parse($html)['gtm']);
    }

    public function testNoscriptMissingAndNoscriptLate(): void
    {
        $missing = PageTagParser::parse(self::page(self::gtm('GTM-ABC1234'), '<p>Only text</p>'));
        $this->assertSame([], $missing['gtm_noscript']);
        $late = PageTagParser::parse(self::page(self::gtm('GTM-ABC1234'), '<div><p>Visible text first</p></div>' . self::noscript('GTM-ABC1234')));
        $this->assertSame('later', $late['gtm_noscript'][0]['position']);
        $afterScripts = PageTagParser::parse(self::page(self::gtm('GTM-ABC1234'), "<script>var x = 1;</script>\n<!-- c -->\n<div id=\"page-container\">" . self::noscript('GTM-ABC1234') . '<p>Text</p></div>'));
        $this->assertSame('body_start', $afterScripts['gtm_noscript'][0]['position'], 'scripts, comments and empty wrappers before it do not count');
        $inHead = PageTagParser::parse(self::page(self::gtm('GTM-ABC1234') . self::noscript('GTM-ABC1234'), '<p>x</p>'));
        $this->assertSame('head', $inHead['gtm_noscript'][0]['position']);
    }

    public function testGtagLoaderAndConfigAreOneInstall(): void
    {
        $head = "<!-- Google tag (gtag.js) snippet added by Site Kit -->\n<script src=\"https://www.googletagmanager.com/gtag/js?id=G-ABC1234567\" id=\"google_gtagjs-js\" async></script>\n"
            . "<script id=\"google_gtagjs-js-after\">\nwindow.dataLayer = window.dataLayer || [];function gtag(){dataLayer.push(arguments);}\ngtag(\"js\", new Date());\ngtag(\"config\", \"G-ABC1234567\");\ngtag(\"config\", \"AW-123456789\");\n</script>";
        $page = PageTagParser::parse(self::page($head, '<p>x</p>'));
        $this->assertSame(['G-ABC1234567' => 1, 'AW-123456789' => 1], PageTagParser::installs($page)['gtag']);
        $this->assertSame(['site_kit'], PageTagParser::sources($page['gtag'], 'G-ABC1234567'));
        $this->assertSame(['dataLayer'], $page['data_layers']);
        $this->assertFalse($page['consent_default']);

        $twice = PageTagParser::parse(self::page($head . "<script async src='https://www.googletagmanager.com/gtag/js?id=G-ABC1234567&amp;l=dataLayer'></script><script>gtag('consent', 'default', {ad_storage: 'denied'});gtag('config', 'G-ABC1234567', {send_page_view: true});</script>", ''));
        $this->assertSame(2, PageTagParser::installs($twice)['gtag']['G-ABC1234567']);
        $this->assertSame(['site_kit', 'other'], PageTagParser::sources($twice['gtag'], 'G-ABC1234567'));
        $this->assertTrue($twice['consent_default']);
    }

    public function testConsentGatedAndExternalLoaderAndAdsense(): void
    {
        $head = '<script type="text/plain" data-cookiecategory="analytics" src="https://www.googletagmanager.com/gtm.js?id=GTM-ABC1234&l=myLayer"></script>'
            . '<script async src="https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client=ca-pub-1234567890123456" crossorigin="anonymous"></script>'
            . '<script type="application/ld+json">{"@type":"Thing","name":"GTM-NOTATAG"}</script>';
        $page = PageTagParser::parse(self::page($head, ''));
        $this->assertSame([['id' => 'GTM-ABC1234', 'source' => 'other', 'data_layer' => 'myLayer', 'host' => 'www.googletagmanager.com', 'consent_gated' => true]], $page['gtm']);
        $this->assertSame(['ca-pub-1234567890123456'], $page['adsense']);
    }

    public function testEmptyAndBrokenHtml(): void
    {
        $empty = PageTagParser::parse('');
        $this->assertSame([], $empty['gtm']);
        $this->assertFalse($empty['has_body']);
        $broken = PageTagParser::parse('<html><head><script>' . "(window,document,'script','dataLayer','GTM-ABC1234'); 'gtm.start'");
        $this->assertCount(1, $broken['gtm'], 'an unclosed script is still read');
        $this->assertSame([], PageTagParser::parse('<!-- never closed <script>gtm.start GTM-ABC1234</script>')['gtm']);
    }
}
