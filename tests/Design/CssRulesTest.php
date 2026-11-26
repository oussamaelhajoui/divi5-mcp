<?php
namespace Divi5Mcp\Tests\Design;

use Divi5Mcp\Design\CssHistory;
use Divi5Mcp\Design\CssRuleException;
use Divi5Mcp\Design\CssRules;
use PHPUnit\Framework\TestCase;

final class CssRulesTest extends TestCase
{
    private const HOSTS = ['site.test'];

    private function refuse(string $css, string $rule, array $hosts = self::HOSTS): CssRuleException
    {
        try {
            CssRules::clean($css, $hosts);
        } catch (CssRuleException $e) {
            $this->assertSame($rule, $e->rule, 'rule for ' . json_encode($css) . ': ' . $e->getMessage());
            $this->assertStringContainsString('Rule "' . $rule . '"', $e->getMessage());
            $this->assertContains($rule, CssRules::RULES);
            $this->assertNotFalse(json_encode($e->getMessage()), 'the message is valid UTF-8');
            return $e;
        }
        $this->fail('expected a refusal (rule ' . $rule . ') for ' . json_encode($css));
    }

    public function testPlainCssPasses(): void
    {
        $css = ".hero h1 { font-size: clamp(2rem, 5vw, 4rem); }\n@media (max-width: 767px) { .hero { padding: 0 } }\n.a::after { content: \"}\"; background: url(\"https://site.test/wp-content/uploads/a.webp\") }";
        $this->assertSame($css, CssRules::clean($css, self::HOSTS));
        $this->assertSame('', CssRules::clean("  \n", self::HOSTS));
    }

    public function testRealisticStylesheetIsStoredUnchanged(): void
    {
        $css = ":root { --brand: #1f4e5f; --gap: clamp(1rem, 2vw + 0.5rem, 3rem); }\n"
            . ".hero h1 { font-size: clamp(2.2rem, 6vw, 4.5rem); letter-spacing: -0.02em; }\n"
            . ".quote::before { content: \"\\201C\"; color: var(--brand); }\n"
            . ".note::after { content: \"see url(x) and @import\"; }\n"
            . ".card { width: min(100%, 40rem); height: max(20vh, 12rem); padding: calc(var(--gap) / 2); }\n"
            . ".card:hover { transform: translateY(-2px); box-shadow: 0 8px 24px rgba(0, 0, 0, .12); }\n"
            . ".band { background: linear-gradient(135deg, #1f4e5f 0%, rgba(31, 78, 95, .6) 60%), radial-gradient(circle at 20% 30%, #fff, transparent); }\n"
            . ".tex { background: url(/wp-content/uploads/2026/11/a.webp) center / cover no-repeat; }\n"
            . ".abs { background-image: url(\"https://site.test/wp-content/uploads/b.webp\"), url('https://www.site.test/wp-content/uploads/c.webp?v=2&x=1'); }\n"
            . ".blur { filter: url(#blur); clip-path: url(#clip-1); }\n"
            . ".dot { background: url(data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==) }\n"
            . "@media (min-width: 600px) { .hero { padding: 4rem 0 } }\n"
            . "@supports (display: grid) { .grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(12rem, 1fr)); } }\n"
            . "@container card (min-width: 30rem) { .card h3 { font-size: 1.4rem } }\n"
            . "@layer accents { .x { color: red } }\n"
            . "@keyframes rise { from { opacity: 0; transform: translateY(8px) } to { opacity: 1 } }\n"
            . "@-webkit-keyframes rise { from { opacity: 0 } to { opacity: 1 } }\n"
            . ".rise { animation: rise .6s ease-out both; }\n"
            . "@font-face { font-family: X; src: url(/wp-content/uploads/f.woff2) format(\"woff2\"); font-display: swap; }\n"
            . "@property --x { syntax: \"*\"; inherits: false; }\n"
            . "@page { margin: 2cm }\n"
            . ".curly, .xurl-thing { color: red }\n"
            . "a{background:xurl-thing{color:red}}\n"
            . ".home { background: url(/) }";
        $this->assertSame($css, CssRules::clean($css, self::HOSTS));
        $this->assertSame($css, CssRules::clean("\r\n" . str_replace("\n", "\r\n", $css) . "\r\n", self::HOSTS), 'stored = newline-normalised input, trimmed');
        // v0.6.4: comments are removed on save, each replaced by one space
        $this->assertSame($css, CssRules::clean("/* Tegelzetter: page accents */\n" . $css, self::HOSTS));
        $this->assertSame(str_replace('{ --brand', '{   --brand', $css), CssRules::clean(str_replace('{ --brand', '{ /* c */ --brand', $css), self::HOSTS));
    }

    /** @dataProvider allowedUrls */
    public function testAllowedUrlShapes(string $css, array $hosts = self::HOSTS): void
    {
        $this->assertSame($css, CssRules::clean($css, $hosts));
    }

    public function allowedUrls(): array
    {
        return [
            'relative path' => ['a{background:url(/wp-content/uploads/2026/11/a.webp)}'],
            'relative with query' => ['a{background:url(/a.webp?v=2&x=1)}'],
            'relative quoted' => ['a{background:url("/wp-content/uploads/a.webp")}'],
            'relative quoted, spaces outside the string' => ['a{background:url( "/a.webp" )}'],
            'relative unquoted, newlines around' => ["a{background:url(\n/wp-content/uploads/a.webp\n)}"],
            'upper case URL' => ['a{background:URL("/wp-content/uploads/a.webp")}'],
            'same host https' => ['a{background:url(https://site.test/wp-content/uploads/a.webp)}'],
            'same host http' => ['a{background:url(http://site.test/a.png)}'],
            'same host, no path' => ['a{background:url(https://site.test)}'],
            'same host, https default port' => ['a{background:url(https://site.test:443/a.png)}'],
            'same host, http default port' => ['a{background:url(http://site.test:80/a.png)}'],
            'same host, mixed case' => ['a{background:UrL(HtTpS://SITE.test/a.png)}'],
            'www variant of the host' => ['a{background:url(https://www.site.test/a.png)}'],
            'bare variant of a www host' => ['a{background:url(https://site.test/a.png)}', ['www.site.test']],
            'www host itself' => ['a{background:url(https://www.site.test/a.png)}', ['www.site.test']],
            'png data' => ['a{background:url(data:image/png;base64,AAAA)}'],
            'jpeg data quoted' => ['a{background:url("data:image/jpeg;base64,/9j/4AAQ==")}'],
            'webp data' => ['a{background:url(data:image/webp;base64,UklGRg==)}'],
            'largest data' => ['a{background:url(data:image/png;base64,' . str_repeat('A', 2000) . ')}'],
            'fragment' => ['a{filter:url(#blur)}'],
            'fragment quoted' => ['a{clip-path:url("#clip-1")}'],
            'site root' => ['a{background:url(/)}'],
            'custom property holding a url' => ['a{--img:url(/wp-content/uploads/a.webp);background:var(--img)}'],
        ];
    }

    /** @dataProvider refusals */
    public function testEachRuleRefusesWithItsName(string $css, string $rule): void
    {
        $this->refuse($css, $rule);
    }

    public function refusals(): array
    {
        return [
            // ---- v0.6.3: the reported bypass: an escape decodes to the character that ends the url
            'escaped double quote ends the regex view' => ['a{background:url("https://site.test\22 )@evil.test/x")}', 'url_external'],
            'escaped single quote' => ["a{background:url('https://site.test\\27 )@evil.test/x')}", 'url_external'],
            'escaped paren in unquoted url' => ['a{background:url(https://site.test\29 @evil.test/x)}', 'url_external'],
            'escaped paren, subdomain' => ['a{background:url(https://site.test\29 .evil.test/x)}', 'url_external'],
            'six digit escaped paren' => ['a{background:url(https://site.test\000029@evil.test/x)}', 'url_external'],
            'backslash quote in a string' => ['a{background:url("https://site.test\")@evil.test/x")}', 'url_external'],
            'backslash paren in a url token' => ['a{background:url(https://site.test\)@evil.test/x)}', 'url_external'],
            'escaped paren in a relative path' => ['a{background:url(/a\29 b)}', 'url_unsafe'],
            // ---- host tricks
            'protocol relative' => ['a{background:url(//evil.test/x)}', 'url_external'],
            'host as prefix of another host' => ['a{background:url(https://site.test.evil.test/x)}', 'url_external'],
            'userinfo' => ['a{background:url(https://site.test@evil.test/a.png)}', 'url_external'],
            'fragment with at' => ['a{background:url(https://evil.test#@site.test)}', 'url_external'],
            'port then userinfo' => ['a{background:url(https://site.test:80@evil.test/x)}', 'url_external'],
            'subdomain is not the site' => ['a{background:url(https://cdn.site.test/a.png)}', 'url_external'],
            'www of another host' => ['a{background:url(https://www.evil.test/a.png)}', 'url_external'],
            'external url' => ['a { background: url(https://evil.test/a.png) }', 'url_external'],
            'external quoted' => ['a { background: url("http://evil.test/a.png") }', 'url_external'],
            'external protocol relative quoted' => ["a { background: url('//evil.test/a.png') }", 'url_external'],
            'same host protocol relative' => ["a { background: url('//site.test/a.png') }", 'url_external'],
            'ftp url' => ['a { background: url(ftp://site.test/a.png) }', 'url_external'],
            'fragment on same host' => ['a{background:url(https://site.test/a.svg#x)}', 'url_external'],
            'external escaped keyword' => ['a { background: u\72l(https://evil.test/a.png) }', 'url_external'],
            'escaped url keyword' => ['a { background: u\72l(//evil.test/x) }', 'url_external'],
            'hex escaped u with space' => ['a{background:\75 rl(//evil.test/x)}', 'url_external'],
            'uppercase url spaced' => ['a { background: URL( //evil.test ) }', 'url_external'],
            'both slashes hex' => ['a { background: url(\2f\2f evil.test) }', 'url_external'],
            'hex slash then slash' => ['a { background: url(/\2f evil.test/x) }', 'url_external'],
            'mixed case absolute' => ['a { background: UrL(HtTpS://EVIL.test/a.png) }', 'url_external'],
            'comment inside url is part of the address' => ['a { background: url(//**/evil.test) }', 'url_external'],
            'custom property' => ['a{--u:url(//evil.test)}', 'url_external'],
            'font-face src' => ['@font-face{src:url(//evil.test/f.woff2)}', 'url_external'],
            // ---- path tricks
            'escaped backslash hex' => ['a { background: url(/\5c evil.test/x) }', 'url_unsafe'],
            'escaped backslash literal' => ['a { background: url(/\\\\evil.test/x) }', 'url_unsafe'],
            'raw backslash' => ['a { background: url(/\evil.test/x) }', 'url_unsafe'],
            'tab between slashes quoted' => ["a { background: url(\"/\t/evil.test/x\") }", 'url_unsafe'],
            'tab between slashes unquoted' => ["a { background: url(/\t/evil.test/x) }", 'url_unsafe'],
            'newline in unquoted url' => ["a { background: url(/a\n/evil.test/x) }", 'url_unsafe'],
            'escaped tab unquoted' => ['a { background: url(/\9 /evil.test/x) }', 'url_unsafe'],
            'escaped newline' => ['a { background: url("/\a /evil.test/x") }', 'url_unsafe'],
            'escaped space in path' => ['a { background: url("/a\20 b") }', 'url_unsafe'],
            'escaped DEL' => ['a { background: url("/a\7f b") }', 'url_unsafe'],
            'space in a quoted path' => ['a{background:url("/wp-content/uploads/a b.webp")}', 'url_unsafe'],
            'tab inside scheme' => ["a { background: url(\"da\\9 ta:text/html,x\") }", 'url_external'],
            'relative without leading slash' => ['a{background:url(a.png)}', 'url_unsafe'],
            'parent relative' => ['a{background:url(../a.png)}', 'url_unsafe'],
            'empty url token' => ['a{background:url()}', 'url_unsafe'],
            'empty url string' => ['a{background:url("")}', 'url_unsafe'],
            'quote char in a path' => ['a{background:url("/a\'b")}', 'url_unsafe'],
            'escaped newline at end of a valid path' => ['a{background:url("/a.webp\a ")}', 'url_unsafe'],
            // ---- defence in depth: the value is fine, but a url( never needs a backslash
            'escape inside an otherwise valid url' => ['a{background:url(/wp-content/a\2e webp)}', 'url_unsafe'],
            'escaped slash at start' => ['a { background: url(\2f wp-content/uploads/a.webp) }', 'url_unsafe'],
            'escaped url keyword, valid path' => ['a{background:u\72l(/wp-content/uploads/a.webp)}', 'url_unsafe'],
            'escape in a quoted valid url' => ['a{background:url("/a\2e webp")}', 'url_unsafe'],
            // ---- data
            'non-image data uri' => ['a { background: url(data:text/html;base64,AAAA) }', 'url_data'],
            'svg data uri' => ['a{background:url("data:image/svg+xml;utf8,%3Csvg%3E")}', 'url_data'],
            'svg data base64' => ['a{background:url(data:image/svg+xml;base64,AAAA)}', 'url_data'],
            'percent encoded png' => ['a{background:url(data:image/png,%89PNG)}', 'url_data'],
            'oversized data uri' => ['a { background: url(data:image/png;base64,' . str_repeat('A', 2001) . ') }', 'url_data'],
            'empty base64' => ['a{background:url(data:image/png;base64,)}', 'url_data'],
            // ---- scripts and bad urls
            'javascript' => ['a { background: url(javascript:alert(1)) }', 'url_unsafe'],
            'javascript quoted' => ['a { background: url("JaVaScRiPt:alert(1)") }', 'script_url'],
            'javascript escaped' => ['a { background: u\72l(j\61vascript:alert(1)) }', 'url_unsafe'],
            'vbscript quoted' => ['a{background:url("vbscript:x")}', 'script_url'],
            'quote in unquoted url (double)' => ['a{background:url(x"y)}', 'url_unsafe'],
            'quote in unquoted url (single)' => ["a{background:url(x'y)}", 'url_unsafe'],
            'quote in unquoted url hides a url in a comment' => ['a{background:url(x"y)} b{content:"} /* "; background:url(//evil.test/x); /* "} */', 'url_unsafe'],
            'escaped url keyword with a quote' => ['a{background:u\72l(x"y)}', 'url_unsafe'],
            'upper case url with a quote' => ["a{background:URL(x'y)}", 'url_unsafe'],
            'paren in unquoted url' => ['a{background:url(x(y)}', 'url_unsafe'],
            'paren in unquoted url, closed' => ['a{background:url(x(y))}', 'url_unsafe'],
            'unquoted url with a space then more' => ['a{background:url(a b)}', 'url_unsafe'],
            'unquoted url with an escaped newline' => ["a{background:url(a\\\nb)}", 'url_unsafe'],
            'comment right after url(' => ['a{background:url(/* c */"x")}', 'url_unsafe'],
            'url of var' => ['a{background:url(var(--x))}', 'url_unsafe'],
            'url of attr' => ['a{background:url(attr(x))}', 'url_unsafe'],
            'unquoted url never closed' => ['a{background:url(x', 'url_malformed'],
            'unterminated url' => ['a { background: url(https://site.test/a.png }', 'url_malformed'],
            'url without value' => ['a { background: url( }', 'url_malformed'],
            'url function with two arguments' => ['a{background:url("/a.webp" x)}', 'url_malformed'],
            'url function with two strings' => ['a{background:url("/a.webp" "//evil.test/x")}', 'url_malformed'],
            'url function never closed' => ['a{background:url("/a.webp"', 'url_malformed'],
            'url followed by a space' => ['a{background:url (//evil.test/x)}', 'url_malformed'],
            'url followed by a comment' => ['a{background:url/**/(//evil.test/x)}', 'url_malformed'],
            'dimension ending in url' => ['a{background:1url(//evil.test/x)}', 'url_malformed'],
            'unicode-range-like prefix' => ['a{background:u+1url(//evil.test/x)}', 'url_malformed'],
            'escaped unit url' => ['a{background:1\75rl(//evil.test/x)}', 'url_malformed'],
            'hash url' => ['a{background:#url(//evil.test/x)}', 'url_malformed'],
            // ---- control flow found by earlier rounds: the url is real code
            'escaped quote does not end the string' => ['a{content:"x\\" /* "; background:url(//evil.test/x); /* " */}', 'url_external'],
            'quote inside a comment is not a string' => ['/* " */ a{background:url(//evil.test/x)}', 'url_external'],
            'comment marker inside a string is not a comment' => ['a{content:"/*"} b{background:url(//evil.test/x)} /* */', 'url_external'],
            'comments have no escapes' => ['a{} /* \\*/ b{background:url(//evil.test/x)}', 'url_external'],
            'comments do not nest' => ['/* /* */ a{background:url(//evil.test/x)} */', 'url_external'],
            'hash with an escaped quote' => ['a{x:#\" ; background:url(//evil.test/x); y:"}', 'url_external'],
            // ---- functions
            'image' => ['a{background:image("//evil.test/x")}', 'function'],
            'image-set' => ['a { background: image-set("a.png" 1x) }', 'function'],
            'webkit image-set' => ['a{background:-webkit-image-set("/a.png" 1x)}', 'function'],
            'moz image-set' => ['a{background:-moz-image-set("/a.png" 1x)}', 'function'],
            'escaped image-set' => ['a{background:image\2d set("//evil.test/x" 1x)}', 'function'],
            'cross-fade' => ['a{background:cross-fade(url(/a.png), url(/b.png), 50%)}', 'function'],
            'webkit cross-fade' => ['a{background:-webkit-cross-fade(url(/a.png), url(/b.png), 50%)}', 'function'],
            'src function' => ['a { background: src("https://evil.test/a.png") }', 'function'],
            'attr function' => ['a{background:attr(data-x url)}', 'function'],
            'attr function spaced and upper case' => ['a{background:ATTR (data-x url)}', 'function'],
            'attr function escaped' => ['a{background:at\74r(data-x url)}', 'function'],
            'element' => ['a{background:element(#x)}', 'function'],
            'moz element' => ['a{background:-moz-element(#x)}', 'function'],
            'paint' => ['a{background:paint(x)}', 'function'],
            'expression' => ['a { width: expression(alert(1)) }', 'function'],
            'expression spaced' => ['a { width: expression (1) }', 'function'],
            'mixed case expression' => ['a { width: ExPrEsSiOn(1) }', 'function'],
            'url-prefix' => ['a{x:url-prefix("//evil.test")}', 'function'],
            'function containing url' => ['a{x:myurl("//evil.test")}', 'function'],
            'dash url' => ['a{x:-url(//evil.test)}', 'function'],
            'legacy moz-binding' => ['a { -moz-binding: url(/x.xml) }', 'legacy'],
            'legacy behavior' => ['a { behavior: url(/x.htc) }', 'legacy'],
            // ---- at-rules
            'import' => ['@import url("https://site.test/a.css");', 'import'],
            'import string' => ['@import "//evil.test/x.css";', 'import'],
            'import escaped' => ['@\69mport "a.css";', 'import'],
            'import hex with space' => ['@\69 mport "a.css";', 'import'],
            'escaped import' => ['@im\70ort "a.css";', 'import'],
            'mixed case import' => ['@ImPoRt "a.css";', 'import'],
            'import spaced (lone @)' => ["@  import 'a.css';", 'at_rule'],
            'namespace' => ['@namespace url(//evil.test);', 'at_rule'],
            'charset' => ['@charset "utf-8";', 'at_rule'],
            'font-feature-values' => ['@font-feature-values X { @swash { a: 1 } }', 'at_rule'],
            'moz-document' => ['@-moz-document url-prefix() { a { color: red } }', 'at_rule'],
            'unknown at-rule' => ['@foo { a { color: red } }', 'at_rule'],
            // ---- HTML context
            'style tag' => ['a{} </style><script>', 'html'],
            'style tag upper' => ['a{} </STYLE >', 'html'],
            'angle bracket' => ['a { content: "<b>" }', 'html'],
            'escaped style close' => ['a{} </st\79le>', 'html'],
            'html comment close' => ['a{} --> b{}', 'html'],
            'cdata close' => ['a{content:"]]>"}', 'html'],
            'html comment open' => ['<!-- a{} -->', 'html'],
            'known limitation: range media query' => ['@media (width < 600px) { a { color: red } }', 'html'],
            'known limitation: property syntax' => ['@property --x { syntax: "<length>"; inherits: false; initial-value: 0px }', 'html'],
            // ---- structure
            'too long' => [str_repeat('a', 20001), 'length'],
            'unclosed brace' => ['a { color: red', 'braces'],
            'extra close brace' => ['a { color: red } }', 'braces'],
            'nested unclosed' => ['@media print { a { color: red }', 'braces'],
            'unterminated comment' => ['a { color: red } /* nope', 'comment'],
            'comment never closed after a string' => ['a{content:"x"} /* \\*', 'comment'],
            'unterminated string' => ["a { content: \"abc }\n.b { }", 'string'],
            'bare CR ends the string' => ["a{content:\"A\rB\" /* \" ; background:url(//evil.test/x); */}", 'string'],
            'CRLF ends the string' => ["a{content:\"A\r\nB\" /* \" ; background:url(//evil.test/x); */}", 'string'],
            'form feed ends the string' => ["a{content:\"A\fB\" /* \" ; background:url(//evil.test/x); */}", 'string'],
            'plain newline inside a string' => ["a{content:\"A\nB\"}", 'string'],
            'string cut off by a trailing backslash' => ['a{content:"x\\', 'string'],
            'string never closed at end of input' => ['a{content:"x', 'string'],
            'single quoted never closed' => ["a{content:'x\n}", 'string'],
            'backslash at end of input' => ['a{color:red}\\', 'escape'],
            'backslash at end of input after space' => ["a{color:red} \\ \n", 'escape'],
            'backslash before a newline outside a string' => ["a{color:red}\\\nb{top:0}", 'escape'],
            'NUL' => ["a{color:red}\x00", 'control'],
            'control character inside the url keyword' => ["a{background:u\x00rl(//evil.test/x)}", 'control'],
            'vertical tab' => ["a{color:red\x0B}", 'control'],
            'DEL' => ["a{color:red\x7F}", 'control'],
            'invalid UTF-8' => ["a{content:\"\xFF\"}", 'encoding'],
            'truncated UTF-8' => ["a{content:\"\xC3\"}", 'encoding'],
        ];
    }

    public function testRefusalShowsTheDecodedValueVisiblyAndTruncated(): void
    {
        $e = $this->refuse('a{background:url("https://site.test\22 )@evil.test/x")}', 'url_external');
        $this->assertStringContainsString('https://site.test")@evil.test/x', $e->getMessage());
        $e = $this->refuse('a { background: url("/\9 /evil.test/x") }', 'url_unsafe');
        $this->assertStringContainsString('/\x09/evil.test/x', $e->getMessage());
        $e = $this->refuse('a{background:url(/' . str_repeat('b', 200) . '\5c x)}', 'url_unsafe');
        $this->assertStringContainsString(str_repeat('b', 79) . '...', $e->getMessage());
        $this->assertStringNotContainsString(str_repeat('b', 81), $e->getMessage());
        $e = $this->refuse('@\69 mport "a.css";', 'import');
        $this->assertStringContainsString('design system', $e->getMessage());
        $e = $this->refuse('@namespace url(//evil.test);', 'at_rule');
        $this->assertStringContainsString('@namespace', $e->getMessage());
        $e = $this->refuse('a{background:-webkit-cross-fade(url(/a.png), url(/b.png), 50%)}', 'function');
        $this->assertStringContainsString('-webkit-cross-fade(', $e->getMessage());
        $e = $this->refuse('@media (width < 600px) { a { color: red } }', 'html');
        $this->assertStringContainsString('min-width', $e->getMessage());
        // a decoded value that is not valid UTF-8 on its own, cut in the middle of a character, stays printable
        $e = $this->refuse('a{background:url("/' . str_repeat('é', 60) . '")}', 'url_unsafe');
        $this->assertNotFalse(json_encode($e->getMessage()));
    }

    public function testNewlinesAreNormalisedToLineFeeds(): void
    {
        $this->assertSame("a{color:red}\nb{top:0}\nc{left:0}", CssRules::clean("a{color:red}\rb{top:0}\fc{left:0}", self::HOSTS));
        $this->assertSame("a{color:red}\n\nb{top:0}", CssRules::clean("a{color:red}\r\n\r\nb{top:0}", self::HOSTS));
        $crlf = ".hero {\r\n  font-size: clamp(2rem, 5vw, 4rem);\r\n  background: url(\"https://site.test/a.webp\");\r\n}\r\n\r\n@media (max-width: 767px) {\r\n  .hero { padding: 0 }\r\n}\r\n";
        $stored = CssRules::clean($crlf, self::HOSTS);
        $this->assertSame(str_replace("\r\n", "\n", rtrim($crlf)), $stored);
        $this->assertStringNotContainsString("\r", $stored);
        $this->assertSame($stored, CssRules::clean("/* tegels */\r\n" . $crlf, self::HOSTS), 'a leading comment is removed and the whitespace after it trimmed');
    }

    public function testEscapedNewlinesInStringsAreAContinuationAndAllowed(): void
    {
        $css = "a{content:\"a\\\nb\"}";
        $this->assertSame($css, CssRules::clean($css, self::HOSTS));
        $this->assertSame($css, CssRules::clean("a{content:\"a\\\r\nb\"}", self::HOSTS), 'CRLF after the backslash is normalised first');
        $this->assertSame($css, CssRules::clean("a{content:\"a\\\rb\"}", self::HOSTS));
        // The string really ends at the second quote, so the comment after it is a comment for the browser too.
        $css = "a{content:\"a\\\nb\" /* \" ; background:url(//evil.test/x); */}";
        $this->assertSame("a{content:\"a\\\nb\"  }", CssRules::clean($css, self::HOSTS), 'the comment is removed, the string is intact');
        // A hex escape swallows one following whitespace character, a newline included.
        $css = "a{content:\"a\\31\nb\"}";
        $this->assertSame($css, CssRules::clean($css, self::HOSTS));
    }

    public function testCommentsStringsAndBracesInsideThemAreHarmless(): void
    {
        // v0.6.4: comments are removed on save (one space each), so the expected value is the CSS without them
        foreach ([
            "a{} /* \\*/ b{color:red}" => 'a{}   b{color:red}',
            "/* { */ a::before { content: \"{\"; } /* } } */" => 'a::before { content: "{"; }',
            "/* @import 'x'; javascript: url(//evil.test) attr( */ a { color: red }" => 'a { color: red }',
            "a::before { content: \"url(//evil.test) @import image-set(\" }" => "a::before { content: \"url(//evil.test) @import image-set(\" }",
            ".a { content: '\\27' }" => ".a { content: '\\27' }",
            ".é { color: red } .naïve::after { content: \"→\" }" => ".é { color: red } .naïve::after { content: \"→\" }",
        ] as $css => $expected) {
            $this->assertSame($expected, CssRules::clean($css, self::HOSTS), $css);
        }
        $this->refuse('/* <b> */ a { color: red }', 'html');
    }

    public function testNoHostsMeansOnlyRelativeUrls(): void
    {
        $this->assertSame('a{background:url(/a.png)}', CssRules::clean('a{background:url(/a.png)}', []));
        $this->refuse('a{background:url(https://site.test/a.png)}', 'url_external', []);
        // Host names that are not plain host names are ignored rather than turned into patterns.
        $this->refuse('a{background:url(https://evil.test/a.png)}', 'url_external', ['.*', '', 'evil.test/x', 5]);
    }

    public function testExactlyMaxLengthPasses(): void
    {
        $css = 'a{' . str_repeat('x', CssRules::MAX_LENGTH - 3) . '}';
        $this->assertSame(CssRules::MAX_LENGTH, strlen($css));
        $this->assertSame($css, CssRules::clean($css, self::HOSTS));
        $multi = 'a{content:"' . str_repeat('é', CssRules::MAX_LENGTH - 14) . '"}';
        $this->assertSame(CssRules::MAX_LENGTH - 1, mb_strlen($multi, 'UTF-8'));
        $this->assertSame($multi, CssRules::clean($multi, self::HOSTS), 'the limit counts characters, not bytes');
        $this->refuse(str_repeat('a', 200000), 'length');
    }

    public function testTwentyThousandCharactersAreCheckedFast(): void
    {
        $block = ".c%d { background: url(/wp-content/uploads/a%d.webp); color: var(--x); content: \"\\201C x\"; } /* note */\n";
        $css = '';
        for ($i = 0; strlen($css) < CssRules::MAX_LENGTH - 200; $i++) {
            $css .= sprintf($block, $i, $i);
        }
        $css .= '.u { background: url("https://site.test/a.webp") }';
        $this->assertLessThanOrEqual(CssRules::MAX_LENGTH, strlen($css));
        $expected = trim(str_replace('/* note */', ' ', $css));
        CssRules::clean($css, self::HOSTS);
        $best = INF;
        for ($run = 0; $run < 5; $run++) {
            $t = microtime(true);
            $this->assertSame($expected, CssRules::clean($css, self::HOSTS));
            $best = min($best, microtime(true) - $t);
        }
        $this->assertLessThan(0.05, $best, sprintf('took %.1f ms', $best * 1000));
    }

    /**
     * In its own process: PHP 7.4 keeps patterns that earlier tests compiled with JIT, and those ignore pcre.jit=0.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testRegexFailureFailsClosed(): void
    {
        $jit = ini_get('pcre.jit');
        $limit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1');
        try {
            foreach ([
                'a { background: url(/wp-content/uploads/' . str_repeat('x', 300) . '.png) }',
                'a { background: url(https://site.test/' . str_repeat('x', 300) . '.png) }',
                'a { background: url(data:image/png;base64,' . str_repeat('A', 1500) . ') }',
                // (url(#id) is not listed: PCRE matches that pattern within any limit, which is a real answer, not a failure.)
            ] as $css) {
                try {
                    CssRules::clean($css, self::HOSTS);
                    $this->fail('a failing regular expression must refuse the CSS, not read as a match or "no match": ' . substr($css, 0, 40));
                } catch (CssRuleException $e) {
                    $this->assertSame('internal', $e->rule, $e->getMessage());
                    $this->assertStringContainsString('Rule "internal"', $e->getMessage());
                }
            }
        } finally {
            ini_set('pcre.jit', (string) $jit);
            ini_set('pcre.backtrack_limit', (string) $limit);
        }
    }

    public function testRulesSummaryNamesTheLimitsAndShapes(): void
    {
        $summary = CssRules::summary();
        foreach (['20000', '@import', '2000', 'base64', '#id', 'min-width', 'www.', 'design system', '"<"'] as $needle) {
            $this->assertStringContainsString($needle, $summary);
        }
    }

    public function testHistoryKeepsTheLastTenNewestFirst(): void
    {
        $history = [];
        for ($i = 1; $i <= 12; $i++) {
            $history = CssHistory::push($history, 'a{n:' . $i . '}', '2026-01-01T00:00:' . sprintf('%02d', $i) . '+00:00', 'admin');
        }
        $this->assertCount(10, $history);
        $this->assertSame('a{n:12}', $history[0]['css']);
        $this->assertSame('a{n:3}', $history[9]['css']);
        $this->assertSame('a{n:12}', CssHistory::entry($history, 0)['css']);
        $summary = CssHistory::summary($history);
        $this->assertSame(0, $summary[0]['index']);
        $this->assertSame(7, $summary[0]['length']);
        $this->assertSame('admin', $summary[0]['user']);
    }

    public function testHistoryEntryErrorsSayWhatIsValid(): void
    {
        try {
            CssHistory::entry([], 0);
            $this->fail();
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('history is empty', $e->getMessage());
        }
        $history = CssHistory::push([], 'a{}', 't', 'u');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Valid indexes: 0 (the most recent earlier value) to 0');
        CssHistory::entry($history, 3);
    }

    public function testHistoryNormalizeDropsMalformedEntriesAndNegativeIndexIsRefused(): void
    {
        $clean = CssHistory::normalize([['css' => 'a{}', 'time' => 't', 'user' => 'u'], 'junk', ['time' => 'x'], ['css' => 5]]);
        $this->assertCount(1, $clean);
        $this->assertSame([], CssHistory::normalize('nope'));
        $this->expectException(\InvalidArgumentException::class);
        CssHistory::entry($clean, -1);
    }
}
