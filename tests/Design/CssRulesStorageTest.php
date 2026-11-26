<?php
namespace Divi5Mcp\Tests\Design;

use Divi5Mcp\Design\CssRuleException;
use Divi5Mcp\Design\CssRules;
use PHPUnit\Framework\TestCase;

/**
 * v0.6.4: the CSS must stay safe in the layers around the filter: a database that drops characters (utf8 columns drop
 * 4-byte characters) and a minifier that deletes comments. The stored value is newline-normalised, comment-free CSS,
 * and every derived copy of it (non-ASCII removed, comments deleted without replacement, whitespace collapsed) passes
 * the same policy.
 */
final class CssRulesStorageTest extends TestCase
{
    private const HOSTS = ['site.test'];

    private function refuse(string $css, string $rule, array $hosts = self::HOSTS): CssRuleException
    {
        try {
            CssRules::clean($css, $hosts);
        } catch (CssRuleException $e) {
            $this->assertSame($rule, $e->rule, 'rule for ' . json_encode($css) . ': ' . $e->getMessage());
            $this->assertStringContainsString('Rule "' . $rule . '"', $e->getMessage());
            $this->assertNotFalse(json_encode($e->getMessage()), 'the message is valid UTF-8');
            return $e;
        }
        $this->fail('expected a refusal (rule ' . $rule . ') for ' . json_encode($css));
    }

    // ---- 1. characters the database may drop

    public function testEmojiIdentThatBecomesUrlWhenTheDatabaseDropsItIsRefused(): void
    {
        $e = $this->refuse("a{background:u\xF0\x9F\x98\x80rl(//evil.test/x.png)}", 'encoding');
        $this->assertStringContainsString('\\1F600', $e->getMessage());
    }

    public function testEveryFourByteCharacterIsRefusedEvenInsideAString(): void
    {
        $this->refuse("a{content:\"\xF0\x9F\x98\x80\"}", 'encoding');
        $this->refuse("/* \xF0\x9F\x98\x80 */ a{color:red}", 'encoding');
        $this->refuse("a{content:\"\xF4\x8F\xBF\xBF\"}", 'encoding');
    }

    public function testNonAsciiNextToSyntaxIsRefusedWhenDroppingItChangesTheMeaning(): void
    {
        // U+00E9 and U+00A0 and U+FEFF are ident characters; without them this is url(//evil.test)
        foreach (["\xC3\xA9", "\xC2\xA0", "\xEF\xBB\xBF", "\xE2\x80\x8B"] as $drop) {
            $e = $this->refuse('a{background:u' . $drop . 'rl(//evil.test/x.png)}', 'encoding');
            $this->assertStringContainsString('escapes', $e->getMessage());
        }
        $this->refuse("a{background:ur\xC3\xA9l(//evil.test/x.png)}", 'encoding');
    }

    public function testNonAsciiThatIsHarmlessWhenDroppedIsAccepted(): void
    {
        foreach ([
            "a{content:\"\xC3\xA9\"}",
            "a::after{content:\"\xE2\x86\x92 next\"}",
            ".\xC3\xA9{color:red} .na\xC3\xAFve::after{content:\"\xE2\x86\x92\"}",
            "a{font-family:\"Caf\xC3\xA9\",serif}",
        ] as $css) {
            $this->assertSame($css, CssRules::clean($css, self::HOSTS), $css);
        }
    }

    public function testNonBmpEscapeInAnIdentIsJudgedByTheNormalPolicy(): void
    {
        // ASCII in the source, so nothing is dropped; the ident u<U+1F600>rl is not url, and a function of that name requests nothing.
        $css = 'a{background:u\\1F600 rl(//evil.test/x.png)}';
        $this->assertSame($css, CssRules::clean($css, self::HOSTS));
        $this->assertSame($css, preg_replace('/[^\x20-\x7E\n\t]/', '', $css), 'the source is ASCII');
        // the escape of the letter itself is the url keyword and is checked as such
        $this->refuse('a{background:u\\72 l(//evil.test/x.png)}', 'url_external');
    }

    // ---- 2. comments

    public function testCommentThatSplitsTheUrlKeywordIsRefused(): void
    {
        $e = $this->refuse('a{b:u/**/rl(//evil.test)}', 'comment');
        $this->assertStringContainsString('removed', $e->getMessage());
        $this->refuse('a{b:ur/**/l("//evil.test/x.png")}', 'comment');
        $this->refuse("a{b:u/* x */rl(//evil.test)}", 'comment');
    }

    public function testCommentThatWouldMakeAnHtmlSequenceWhenDeletedIsRefused(): void
    {
        $this->refuse('a{} --/**/> b{}', 'comment');
        $this->refuse('a{} --/**/>', 'comment');
        $this->refuse('a{x:y]]/**/>}', 'comment');
    }

    public function testCommentThatWouldOpenAnotherCommentWhenDeletedIsRefused(): void
    {
        // "/" + comment + "*" is "/*" once the comment is gone
        $this->refuse('a{b:c;/' . '/**/' . '*d} e{f:g}', 'comment');
    }

    public function testCommentRightAfterAHexEscapeIsRefused(): void
    {
        // a space after \31 would be swallowed by the escape: "\31 x" is the one ident "1x"
        $this->refuse('a{b:\\31/**/x}', 'comment');
        $this->refuse('a{b:\\61/**/rl(//evil.test)}', 'comment');
        $this->refuse('a{b:\\g/**/x}', 'comment');
    }

    public function testCommentAfterAHexEscapeWithItsOwnTerminatorIsFine(): void
    {
        $this->assertSame('a{b:\\31  x}', CssRules::clean('a{b:\\31 /**/x}', self::HOSTS));
    }

    public function testCommentBetweenAtAndImportIsRefused(): void
    {
        $this->refuse('@/**/import "x.css";', 'at_rule');
        $this->refuse('@import/**/"//evil.test/x.css";', 'import');
        $this->refuse('@/**/import url("//evil.test/x.css");', 'at_rule');
    }

    public function testCommentInsideAUrlFunctionIsRemovedWhenItChangesNothing(): void
    {
        $this->assertSame('a{background:url( "/a.png"  )}', CssRules::clean('a{background:url( "/a.png"/**/ )}', self::HOSTS));
        $this->assertSame('a{background:url("/a.png" )}', CssRules::clean('a{background:url("/a.png"/**/)}', self::HOSTS));
        $this->refuse('a{background:url(/**/"/a.png")}', 'url_unsafe');
        $this->refuse('a{background:url("/a.png"/**/"//evil.test")}', 'url_malformed');
        $this->refuse('a{background:url("//evil.test/x.png"/**/)}', 'url_external');
    }

    public function testOrdinaryCommentsAreRemovedAndReplacedByOneSpace(): void
    {
        $this->assertSame('a{color:red}   b{top:0}', CssRules::clean('a{color:red} /* x */ b{top:0}', self::HOSTS));
        $this->assertSame('a{ color:red; }', CssRules::clean('a{/* c */color:red;/* d */}', self::HOSTS));
        $this->assertSame("a{color:red} \nb{top:0}", CssRules::clean("/* header */\na{color:red}/* between rules */\nb{top:0}\n/* footer */", self::HOSTS));
        $this->assertSame('a{margin:0 1px}', CssRules::clean('a{margin:0/**/1px}', self::HOSTS));
        $this->assertSame('a{content:"/* kept */"}', CssRules::clean('a{content:"/* kept */"}', self::HOSTS), 'a comment marker inside a string is not a comment');
        $this->assertSame('', CssRules::clean('/* only a comment */', self::HOSTS));
    }

    public function testStoredCssHasNoCommentAtAll(): void
    {
        $stored = CssRules::clean("/* a */ x{y:z} /* b /* c */ w{v:u} /**/ /***/ t{s:r}/*\n multi \n*/", self::HOSTS);
        $this->assertStringNotContainsString('/*', $stored);
        $this->assertStringNotContainsString('*/', $stored);
        $this->assertSame('x{y:z}   w{v:u}     t{s:r}', $stored);
    }

    public function testCleanIsIdempotent(): void
    {
        foreach ([
            '/* c */ a{color:red}',
            "a{b:\\31 /**/x}",
            "a{b:c/**/d}/**/\r\n/* z */",
            'a{background:url( "/a.png"/**/ )}',
            "a{content:\"\xC3\xA9\"} /* \xC3\xA9 */",
            "a{b:\\31 \n/**/\nx}",
            '  /* x */  ',
            "a{b:c}\r\n\r\n/* x */\r\n",
        ] as $css) {
            $once = CssRules::clean($css, self::HOSTS);
            $this->assertSame($once, CssRules::clean($once, self::HOSTS), json_encode($css));
        }
    }

    // ---- the 18 recipes of the page-design skill

    public function testEveryRecipeInTheShapesGuideStillPasses(): void
    {
        $file = dirname(__DIR__, 2) . '/skills/divi5-page-design/shapes.md';
        $this->assertFileExists($file);
        $md = (string) file_get_contents($file);
        $this->assertSame(18, preg_match_all('/```css\R(.*?)\R```/s', $md, $m));
        $blocks = $m[1];
        $this->assertCount(18, $blocks, 'the guide has 18 css recipes');
        foreach ($blocks as $k => $block) {
            $stored = CssRules::clean($block, self::HOSTS);
            $this->assertStringNotContainsString('/*', $stored, 'recipe ' . ($k + 1));
            $this->assertSame($stored, CssRules::clean($stored, self::HOSTS), 'recipe ' . ($k + 1) . ' is stable');
        }
    }

    // ---- 4. ports and the www toggle

    public function testPortsAreOnlyTheDefaultOfTheScheme(): void
    {
        foreach (['https://site.test/a.png', 'https://site.test:443/a.png', 'http://site.test/a.png', 'http://site.test:80/a.png', 'https://site.test:443', 'http://www.site.test:80/a.png?x=1'] as $url) {
            $css = 'a{background:url(' . $url . ')}';
            $this->assertSame($css, CssRules::clean($css, self::HOSTS), $url);
        }
        foreach (['https://site.test:80/a.png', 'http://site.test:443/a.png', 'https://site.test:8443/a.png', 'https://site.test:4430/a.png', 'http://site.test:0080/a.png', 'https://site.test:/a.png', 'https://site.test:1/a.png'] as $url) {
            $this->refuse('a{background:url(' . $url . ')}', 'url_external');
        }
    }

    public function testWwwToggleOnlyForTwoLabelHostsAndWwwHosts(): void
    {
        $ok = function (string $url, array $hosts) {
            $css = 'a{background:url(' . $url . ')}';
            $this->assertSame($css, CssRules::clean($css, $hosts), $url);
        };
        $ok('https://example.com/a.png', ['example.com']);
        $ok('https://www.example.com/a.png', ['example.com']);
        $ok('https://example.com/a.png', ['www.example.com']);
        $ok('https://www.example.com/a.png', ['www.example.com']);
        $ok('https://blog.example.com/a.png', ['blog.example.com']);
        $this->refuse('a{background:url(https://www.blog.example.com/a.png)}', 'url_external', ['blog.example.com']);
        $this->refuse('a{background:url(https://www.localhost/a.png)}', 'url_external', ['localhost']);
        $this->refuse('a{background:url(https://www.example.co.uk/a.png)}', 'url_external', ['example.co.uk']);
        $ok('https://example.co.uk/a.png', ['example.co.uk']);
        // a www host also allows its bare form, as before
        $ok('https://blog.example.com/a.png', ['www.blog.example.com']);
    }

    // ---- 3. legacy and the extra functions

    public function testImageRectAndProgidAndLegacyPropertiesAreRefused(): void
    {
        $this->refuse('a{background:image-rect(url(/a.png),0,0,1,1)}', 'function');
        $this->refuse('a{background:-moz-image-rect(url(/a.png),0,0,1,1)}', 'function');
        $this->refuse('a{background:IMAGE-RECT(url(/a.png),0,0,1,1)}', 'function');
        $this->refuse("a{filter:progid:DXImageTransform.Microsoft.gradient(startColorstr='#80000000',endColorstr='#80000000')}", 'legacy');
        $this->refuse('a{filter:PROGID :x}', 'legacy');
        $this->refuse('a{behavior:url(/x.htc)}', 'legacy');
        $this->refuse('a{-moz-binding:url(/x.xml)}', 'legacy');
        $this->refuse('a{color:red;Behavior /**/ : x}', 'legacy');
        $this->refuse('a{\\62 ehavior:x}', 'legacy');
        $this->refuse('@media print{a{behavior:x}}', 'legacy');
    }

    public function testLegacyNamesAsClassOrValueAreNotRefused(): void
    {
        foreach ([
            '.behavior{color:red}',
            'a.behavior:hover{color:red}',
            'a{font-family:behavior,serif}',
            'a{scroll-behavior:smooth}',
            '#progid{color:red}',
            'a{content:"progid:x -moz-binding:y behavior:z"}',
            'a{--behavior:1}',
        ] as $css) {
            $this->assertSame($css, CssRules::clean($css, self::HOSTS), $css);
        }
    }

    // ---- speed

    public function testTwentyThousandCharactersWithCommentsAndNonAsciiAreCheckedFast(): void
    {
        $block = ".c%d { background: url(/wp-content/uploads/a%d.webp); content: \"\xC3\xA9 x\"; /* note */ color: red; } /* more */\n";
        $css = '';
        for ($i = 0; strlen($css) < CssRules::MAX_LENGTH - 200; $i++) {
            $css .= sprintf($block, $i, $i);
        }
        $this->assertLessThanOrEqual(CssRules::MAX_LENGTH, mb_strlen($css, 'UTF-8'));
        CssRules::clean($css, self::HOSTS);
        $best = INF;
        for ($run = 0; $run < 5; $run++) {
            $t = microtime(true);
            CssRules::clean($css, self::HOSTS);
            $best = min($best, microtime(true) - $t);
        }
        $this->assertLessThan(0.1, $best, sprintf('took %.1f ms', $best * 1000));
    }
}
