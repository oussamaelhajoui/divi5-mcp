<?php
namespace Divi5Mcp\Tests\Wordfence;

use Divi5Mcp\Wordfence\Redactor;
use PHPUnit\Framework\TestCase;

final class RedactorTest extends TestCase
{
    public function testEmailIsMasked(): void
    {
        $this->assertSame('o***@e***.com', Redactor::email('owner@example.com'));
        $this->assertSame('a***@b***.uk', Redactor::email(' a@b.co.uk '));
        $this->assertSame('x***@l***', Redactor::email('x@localhost'));
        $this->assertSame('***', Redactor::email('not an address'));
        $this->assertSame('***', Redactor::email('@example.com'));
        $this->assertSame('***', Redactor::email('owner@'));
    }

    public function testEmailListsAreMaskedAndCounted(): void
    {
        $list = "owner@example.com, second.person@agency.example ;third@x.io\n";
        $this->assertSame(['o***@e***.com', 's***@a***.example', 't***@x***.io'], Redactor::emails($list));
        $this->assertSame(3, Redactor::count($list));
        $this->assertSame([], Redactor::emails(''));
        $this->assertSame([], Redactor::emails(null));
        $this->assertSame(0, Redactor::count(false));
        $this->assertSame(2, Redactor::count("198.51.100.7\n2001:db8::1"));
    }

    /** @dataProvider texts */
    public function testText(string $in, string $expected): void
    {
        $this->assertSame($expected, Redactor::text($in, '/var/www/html'));
    }

    public static function texts(): array
    {
        return [
            'plain' => ['Scan complete.', 'Scan complete.'],
            'tags and entities' => ['<a href="https://x.test/a?k=abc">More &amp; more</a>  <b>info</b>', 'More & more info'],
            'ipv4' => ['Blocked 198.51.100.7 after 5 tries', 'Blocked [ip] after 5 tries'],
            'ipv4 with port and at end' => ['from 10.0.0.1:8080 and 192.168.1.20.', 'from [ip]:8080 and [ip].'],
            'ipv4 defanged' => ['seen 203[.]0[.]113[.]9 twice', 'seen [ip] twice'],
            'ipv6' => ['from 2001:db8::ff00:42:8329 today', 'from [ip] today'],
            'ipv6 short' => ['loopback ::1 used', 'loopback [ip] used'],
            'ipv6 mapped' => ['via ::ffff:192.0.2.128 now', 'via [ip] now'],
            'time is not an address' => ['at 12:30:45 the scan ended', 'at 12:30:45 the scan ended'],
            'static call is not an address' => ['wordfence::status failed', 'wordfence::status failed'],
            'five part number is not an address' => ['build 1.2.3.4.5 ok', 'build 1.2.3.4.5 ok'],
            'out of range is not an address' => ['version 300.1.2.999', 'version 300.1.2.999'],
            'email' => ['Mail to Owner.Name+wf@Example.CO.UK failed', 'Mail to O***@E***.UK failed'],
            'email in angle brackets' => ['Sender "Jan" <jan@example.com> bounced', 'Sender "Jan" bounced'],
            'licence key' => ['key 0123456789abcdef0123456789ABCDEF0123456789abcdef used', 'key [key] used'],
            'long token' => ['token AbCdEfGhIjKlMnOpQrStUvWxYz0123456789AbCdEfGhIjKlMnOp== sent', 'token [key] sent'],
            'md5 in file name' => ['wp-content/cache/5d41402abc4b2a76b9719d911017c592.php', 'wp-content/cache/[key].php'],
            'query string' => ['Starting at https://noc1.example.com/scan?k=secret&s=abc now', 'Starting at https://noc1.example.com/scan?[removed] now'],
            'credentials in url' => ['ftp://user:pass@files.example.com/x', 'ftp://files.example.com/x'],
            'absolute path' => ['File /var/www/html/wp-content/uploads/x.php changed', 'File wp-content/uploads/x.php changed'],
            'windows path' => ['File \\var\\www\\html\\wp-config.php is readable', 'File wp-config.php is readable'],
            'whitespace' => ["a \n\t b", 'a b'],
        ];
    }

    public function testTextIsCutAndNeverFailsOnOddInput(): void
    {
        $this->assertSame(str_repeat('a ', 5) . '...', Redactor::text(str_repeat('a ', 40), '', 10));
        $this->assertSame('', Redactor::text(['array']));
        $this->assertSame('', Redactor::text(null));
        $this->assertSame('42', Redactor::text(42));
    }

    /** @dataProvider paths */
    public function testRelativePath($in, ?string $expected): void
    {
        $this->assertSame($expected, Redactor::relativePath($in, '/var/www/html/'));
    }

    public static function paths(): array
    {
        return [
            'relative stays' => ['wp-content/plugins/x/x.php', 'wp-content/plugins/x/x.php'],
            'absolute inside' => ['/var/www/html/wp-includes/a.php', 'wp-includes/a.php'],
            'double slash' => ['/var/www/html//wp-admin/b.php', 'wp-admin/b.php'],
            'windows separators' => ['wp-content\\themes\\Divi\\functions.php', 'wp-content/themes/Divi/functions.php'],
            'dot slash' => ['./.htaccess', '.htaccess'],
            'absolute outside' => ['/home/account/private/backup.sql', 'outside the WordPress folder: backup.sql'],
            'windows absolute' => ['C:\\Users\\Someone\\site.zip', 'outside the WordPress folder: site.zip'],
            'parent folder' => ['../other-site/wp-config.php', 'outside the WordPress folder: wp-config.php'],
            'parent inside' => ['wp-content/../../secret.txt', 'outside the WordPress folder: secret.txt'],
            'sibling with the same prefix' => ['/var/www/html-old/x.php', 'outside the WordPress folder: x.php'],
            'empty' => ['', null],
            'not a string' => [['x'], null],
            'null' => [null, null],
        ];
    }
}
