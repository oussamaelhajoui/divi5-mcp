<?php
namespace Divi5Mcp\Tests\Site;

use Divi5Mcp\Site\PrivateText;
use PHPUnit\Framework\TestCase;

final class PrivateTextTest extends TestCase
{
    /** @dataProvider emails */
    public function testStripEmails(string $in, string $expected): void
    {
        $this->assertSame($expected, PrivateText::stripEmails($in));
    }

    public function emails(): array
    {
        $x = PrivateText::EMAIL;
        return [
            'plain' => ['Mail to jan@example.com failed', "Mail to $x failed"],
            'angle brackets' => ['From: Jan <jan.jansen+shop@mail.example.co.uk>', "From: Jan <$x>"],
            'mailto' => ['see mailto:info@example.nl.', "see $x."],
            'two in a list' => ['a@b.co,c_d@e-f.org;', "$x,$x;"],
            'no tld' => ['root@localhost rejected', "$x rejected"],
            'ip literal' => ['user@[192.168.1.5] bounced', "$x bounced"],
            'quoted local part' => ['"john doe"@example.com is odd', "$x is odd"],
            'url encoded' => ['to=jan%40example.com&x=1', "to=$x&x=1"],
            'html entity' => ['jan&#64;example.com', $x],
            'unicode domain' => ['jan@bücher.example ok', "$x ok"],
            'sentence end' => ['Ask admin@example.com!', "Ask $x!"],
            'in parentheses' => ['(owner@example.com)', "($x)"],
            'url with credentials' => ['smtp://user:geheim@smtp.example.com:587', "smtp://user:$x:587"],
            'nothing to do' => ['Version 5.7.0 at 12:30 @ noon', 'Version 5.7.0 at 12:30 @ noon'],
            'empty' => ['', ''],
        ];
    }

    /** @dataProvider ips */
    public function testStripIps(string $in, string $expected): void
    {
        $this->assertSame($expected, PrivateText::stripIps($in));
    }

    public function ips(): array
    {
        $x = PrivateText::IP;
        return [
            'v4' => ['Login from 203.0.113.7 failed', "Login from $x failed"],
            'v4 with port' => ['peer 198.51.100.20:443 closed', "peer $x closed"],
            'v4 with mask' => ['range 10.0.0.0/8', "range $x"],
            'v4 end of sentence' => ['Blocked 192.0.2.1.', "Blocked $x."],
            'v4 in brackets' => ['[127.0.0.1]', "[$x]"],
            'v6 full' => ['from 2001:0db8:85a3:0000:0000:8a2e:0370:7334 today', "from $x today"],
            'v6 short' => ['client 2001:db8::1, next', "client $x, next"],
            'v6 loopback' => ['ip ::1 local', "ip $x local"],
            'v6 mapped v4' => ['::ffff:192.168.1.5', $x],
            'v6 with mask' => ['net 2001:db8::/32', "net $x"],
            'version number stays' => ['WordPress 6.5.2 and plugin 5.7.0', 'WordPress 6.5.2 and plugin 5.7.0'],
            'time stays' => ['at 12:30:45 UTC', 'at 12:30:45 UTC'],
            'mac address stays' => ['nic aa:bb:cc:dd:ee:ff', 'nic aa:bb:cc:dd:ee:ff'],
            'too large octet stays' => ['id 999.1.1.1', 'id 999.1.1.1'],
            'five parts stay' => ['oid 1.2.3.4.5', 'oid 1.2.3.4.5'],
            'several' => ['10.1.2.3 and 10.1.2.4', "$x and $x"],
        ];
    }

    public function testStripUserAgents(): void
    {
        $x = PrivateText::AGENT;
        $this->assertSame("UA: $x", PrivateText::stripUserAgents('UA: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120.0 Safari/537.36'));
        $this->assertSame("by $x done", PrivateText::stripUserAgents('by curl/8.4.0 done'));
        $this->assertSame("agent $x", PrivateText::stripUserAgents('agent WordPress/6.5; https://example.com'));
        $this->assertSame('Updated plugin Akismet 5.3', PrivateText::stripUserAgents('Updated plugin Akismet 5.3'));
    }

    public function testScrubCombines(): void
    {
        $out = PrivateText::scrub('User jan@example.com from 203.0.113.9 with Mozilla/5.0 (X11) Firefox/120');
        $this->assertStringNotContainsString('example.com', $out);
        $this->assertStringNotContainsString('203.0.113.9', $out);
        $this->assertStringNotContainsString('Firefox', $out);
    }

    public function testPlain(): void
    {
        $this->assertSame('Changed title to Hello & more', PrivateText::plain('Changed <strong>title</strong> to <a href="https://x.test/?a=1">Hello &amp; more</a><script>alert(1)</script>'));
        $this->assertSame('one two', PrivateText::plain("one<br/>two"));
        $long = PrivateText::plain(str_repeat('é', 400), 100);
        $this->assertLessThanOrEqual(103, strlen($long));
        $this->assertTrue(mb_check_encoding($long, 'UTF-8'));
        $this->assertSame('...', substr($long, -3));
    }

    public function testMaskEmail(): void
    {
        $this->assertSame('j***@example.com', PrivateText::maskEmail('jan.jansen@Example.com'));
        $this->assertSame('é***@example.nl', PrivateText::maskEmail('éric@example.nl'));
        $this->assertSame('', PrivateText::maskEmail('not an address'));
        $this->assertSame('', PrivateText::maskEmail('@example.com'));
        $this->assertSame('', PrivateText::maskEmail('jan@'));
        $this->assertSame('example.com', PrivateText::emailDomain('Jan@Example.COM'));
        $this->assertSame('', PrivateText::emailDomain('nobody'));
    }
}
