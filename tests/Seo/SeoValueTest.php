<?php
namespace Divi5Mcp\Tests\Seo;

use Divi5Mcp\Seo\SeoValue;
use PHPUnit\Framework\TestCase;

final class SeoValueTest extends TestCase
{
    public function testUrlEquivalence(): void
    {
        $this->assertTrue(SeoValue::urlEquals('https://example.nl/pagina', 'https://example.nl/pagina/'));
        $this->assertTrue(SeoValue::urlEquals('https://example.nl', 'https://example.nl/'));
        $this->assertTrue(SeoValue::urlEquals('HTTPS://Example.NL/Pad', 'https://example.nl/Pad'));
        $this->assertTrue(SeoValue::urlEquals('HTTP://Example.NL/Pad/', 'http://example.nl/Pad'));
        $this->assertTrue(SeoValue::urlEquals('https://example.nl/a%20b?x=1', 'https://example.nl/a b/?x=1'));
        $this->assertTrue(SeoValue::urlEquals('https://example.nl/a%7Eb', 'https://example.nl/a~b'));
        $this->assertTrue(SeoValue::urlEquals('https://example.nl/a%7eb', 'https://example.nl/a~b'));
        $this->assertTrue(SeoValue::urlEquals('https://example.nl/a%2fb', 'https://example.nl/a%2Fb')); // hex case of a reserved escape
        $this->assertTrue(SeoValue::urlEquals('https://example.nl/caf%C3%A9', 'https://example.nl/café')); // non-ASCII = its UTF-8 escapes
        $this->assertTrue(SeoValue::urlEquals('https://example.nl:443/x', 'https://example.nl/x'));
        $this->assertTrue(SeoValue::urlEquals('http://example.nl:80/x', 'http://example.nl/x'));
        $this->assertTrue(SeoValue::urlEquals('', ''));

        // Reviewer pairs: encoded reserved characters are not the literal ones.
        $this->assertFalse(SeoValue::urlEquals('https://example.nl/?a=b%26c=d', 'https://example.nl/?a=b&c=d'));
        $this->assertFalse(SeoValue::urlEquals('https://example.nl/a%2Fb', 'https://example.nl/a/b'));
        $this->assertFalse(SeoValue::urlEquals('https://example.nl/a%3Fb', 'https://example.nl/a?b'));
        $this->assertFalse(SeoValue::urlEquals('https://example.nl/a%23b', 'https://example.nl/a#b'));
        $this->assertFalse(SeoValue::urlEquals('https://example.nl/?q=a%2Bb', 'https://example.nl/?q=a+b'));

        $this->assertFalse(SeoValue::urlEquals('https://example.nl/Pad', 'https://example.nl/pad')); // path case matters
        $this->assertFalse(SeoValue::urlEquals('https://example.nl/?a=1&b=2', 'https://example.nl/?b=2&a=1')); // query order matters
        $this->assertFalse(SeoValue::urlEquals('https://example.nl/?a=1&amp;b=2', 'https://example.nl/?a=1&b=2')); // no entity decoding
        $this->assertFalse(SeoValue::urlEquals('https://User@example.nl/', 'https://user@example.nl/'));
        $this->assertFalse(SeoValue::urlEquals('https://example.nl:8443/x', 'https://example.nl/x'));
        $this->assertFalse(SeoValue::urlEquals('http://example.nl:443/x', 'http://example.nl/x'));
        $this->assertFalse(SeoValue::urlEquals('https://example.nl/x#A', 'https://example.nl/x#a'));
        $this->assertFalse(SeoValue::urlEquals('https://example.nl/a', 'https://example.nl/b'));
        $this->assertFalse(SeoValue::urlEquals('https://example.nl/a', ''));
        $this->assertFalse(SeoValue::urlEquals('https://example.nl/?x=1', 'https://example.nl/?x=2'));
    }

    public function testTextEquivalence(): void
    {
        $this->assertTrue(SeoValue::equals('title', 'Tegels & badkamer', " Tegels &amp;\n badkamer "));
        $this->assertTrue(SeoValue::equals('description', "It's", 'It&#039;s'));
        $this->assertTrue(SeoValue::equals('og_title', 'a b', "a\u{00A0}b"));
        $this->assertFalse(SeoValue::equals('title', 'Tegels', 'tegels'));
    }

    public function testListsAndFlags(): void
    {
        $this->assertTrue(SeoValue::equals('additional_keyphrases', ['a', 'b'], [' a', 'b ']));
        $this->assertFalse(SeoValue::equals('additional_keyphrases', ['a', 'b'], ['b', 'a']));
        $this->assertTrue(SeoValue::equals('additional_keyphrases', [], []));
        $this->assertTrue(SeoValue::equals('noindex', true, true));
        $this->assertFalse(SeoValue::equals('noindex', true, false));
    }

    public function testHints(): void
    {
        $this->assertSame(SeoValue::HINT_DEFAULT_FORMAT, SeoValue::hint('title', '#post_title', ''));
        $this->assertSame(SeoValue::HINT_DEFAULT_FORMAT, SeoValue::hint('twitter_description', 'x', null));
        $this->assertSame(SeoValue::HINT_DIFFERENT, SeoValue::hint('title', 'x', 'y'));
        $this->assertSame(SeoValue::HINT_DIFFERENT, SeoValue::hint('canonical_url', 'https://a.nl/', ''));
        $this->assertSame(SeoValue::HINT_DIFFERENT, SeoValue::hint('title', '', 'oud'));
        $this->assertSame(SeoValue::HINT_DIFFERENT, SeoValue::hint('title', '   ', ''));
        $this->assertSame(SeoValue::HINT_DIFFERENT, SeoValue::hint('focus_keyphrase', 'x', ''));
        $this->assertStringContainsString('or All in One SEO rejected the text', SeoValue::HINT_DEFAULT_FORMAT);
    }
}
