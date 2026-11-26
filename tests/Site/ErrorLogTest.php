<?php
namespace Divi5Mcp\Tests\Site;

use Divi5Mcp\Mcp\PhpNoticeCollector;
use Divi5Mcp\Site\ErrorLog;
use PHPUnit\Framework\TestCase;

final class ErrorLogTest extends TestCase
{
    const ROOT = '/var/www/html/';

    private function sample(): string
    {
        return "[21-Nov-2026 09:00:00 UTC] PHP Notice:  Undefined index: x in /var/www/html/wp-content/themes/divi-child/functions.php on line 12\n"
            . "[22-Nov-2026 10:00:00 UTC] PHP Warning:  Undefined variable \$a in /var/www/html/wp-content/plugins/shop/shop.php on line 5\n"
            . "[22-Nov-2026 10:05:00 UTC] PHP Fatal error:  Uncaught Error: Call to undefined function foo() in /var/www/html/wp-content/plugins/shop/shop.php:9\n"
            . "Stack trace:\n#0 /var/www/html/wp-settings.php(545): include_once()\n#1 {main}\n  thrown in /var/www/html/wp-content/plugins/shop/shop.php on line 9\n"
            . "[22-Nov-2026 10:06:00 UTC] PHP Warning:  Undefined variable \$a in /var/www/html/wp-content/plugins/shop/shop.php on line 5\n"
            . "[22-Nov-2026 10:07:00 UTC] PHP Deprecated:  strlen(): Passing null in /var/www/html/wp-includes/formatting.php on line 3\n"
            . "[22-Nov-2026 10:08:00 UTC] custom line from error_log() mail=owner@example.org\n";
    }

    public function testParse(): void
    {
        $e = ErrorLog::parse($this->sample());
        $this->assertCount(6, $e);
        $this->assertSame('notice', $e[0]['level']);
        $this->assertSame('Undefined index: x', $e[0]['message']);
        $this->assertSame('/var/www/html/wp-content/themes/divi-child/functions.php', $e[0]['file']);
        $this->assertSame(12, $e[0]['line']);
        $this->assertSame('fatal', $e[2]['level']);
        $this->assertSame(9, $e[2]['line']);
        $this->assertCount(4, $e[2]['trace']);
        $this->assertSame('deprecated', $e[4]['level']);
        $this->assertSame('other', $e[5]['level']);
        $this->assertSame(strtotime('22-Nov-2026 10:00:00 UTC'), $e[1]['time']);
    }

    public function testRedact(): void
    {
        $r = ErrorLog::redact('Failed in /var/www/html/wp-content/plugins/a/b.php for owner@example.org with password=hunter2 and api_key: "AbC123" token=xyz GET https://api.example.org/v1/x?key=SECRET&u=1 Bearer abcdefghijklmnop /home/user/secret/dir/file.log hash 0123456789abcdef0123456789abcdef', self::ROOT);
        $this->assertStringContainsString('wp-content/plugins/a/b.php', $r);
        $this->assertStringNotContainsString('/var/www/html', $r);
        $this->assertStringNotContainsString('owner@example.org', $r);
        $this->assertStringNotContainsString('hunter2', $r);
        $this->assertStringNotContainsString('AbC123', $r);
        $this->assertStringNotContainsString('xyz', $r);
        $this->assertStringNotContainsString('SECRET', $r);
        $this->assertStringContainsString('https://api.example.org/v1/x?[query]', $r);
        $this->assertStringNotContainsString('abcdefghijklmnop', $r);
        $this->assertStringNotContainsString('/home/user', $r);
        $this->assertStringContainsString('.../file.log', $r);
        $this->assertStringNotContainsString('0123456789abcdef0123456789abcdef', $r);
        // Ordinary text survives.
        $this->assertSame('Undefined index: x in wp-content/x.php', ErrorLog::redact('Undefined index: x in /var/www/html/wp-content/x.php', self::ROOT));
    }

    public function testDatabaseErrorsLoseTheirQueryAndHashes(): void
    {
        $line = "WordPress database error Duplicate entry for query INSERT INTO `wp_users` (`user_login`,`user_pass`,`display_name`) VALUES ('jan','\$P\$BabcdefghijklmnopqrstuvwxyzABCD','Jan Jansen','0612345678') made by require('wp-blog-header.php'), wp_insert_user";
        $r = ErrorLog::redact($line, self::ROOT);
        $this->assertSame("WordPress database error Duplicate entry for query [query] made by require('wp-blog-header.php'), wp_insert_user", $r);
        $this->assertStringNotContainsString('$P$', ErrorLog::redact('login check failed for hash $P$BabcdefghijklmnopqrstuvwxyzABCD', self::ROOT));
        $this->assertStringNotContainsString('$2y$', ErrorLog::redact('hash $2y$10$abcdefghijklmnopqrstuuvwxyzABCDEFGHIJKLMNOPQRSTUVWXy', self::ROOT));
    }

    public function testContainsMatchesOnlyTheRedactedText(): void
    {
        $e = ErrorLog::parse("[22-Nov-2026 10:08:00 UTC] PHP Warning:  connect failed DB_PASSWORD=abcdef in /var/www/html/x.php on line 1\n");
        $this->assertCount(1, ErrorLog::filter($e, ['contains' => 'DB_PASSWORD=ab']), 'without a root the raw text is searched (internal use)');
        $this->assertCount(0, ErrorLog::filter($e, ['contains' => 'DB_PASSWORD=ab'], self::ROOT), 'no oracle for a redacted secret');
        $this->assertCount(1, ErrorLog::filter($e, ['contains' => 'DB_PASSWORD=[redacted]'], self::ROOT));
    }

    public function testFilterAndGroup(): void
    {
        $e = ErrorLog::parse($this->sample());
        $this->assertCount(3, ErrorLog::filter($e, ['path' => '/plugins/shop/']));
        $this->assertCount(1, ErrorLog::filter($e, ['levels' => ['fatal']]));
        $this->assertCount(5, ErrorLog::filter($e, ['since' => strtotime('2026-11-22 00:00:00 UTC')]));
        $this->assertCount(1, ErrorLog::filter($e, ['contains' => 'UNDEFINED FUNCTION']));
        $this->assertCount(1, ErrorLog::filter($e, ['path' => '/themes/divi-child/']));

        $g = ErrorLog::group($e, self::ROOT);
        $this->assertFalse($g['truncated']);
        $this->assertCount(5, $g['groups']);
        $this->assertSame('other', $g['groups'][0]['level'], 'newest first');
        $this->assertStringContainsString('[email]', $g['groups'][0]['message']);
        $warning = array_values(array_filter($g['groups'], function ($x) {
            return $x['level'] === 'warning';
        }))[0];
        $this->assertSame(2, $warning['count']);
        $this->assertSame('wp-content/plugins/shop/shop.php', $warning['file']);
        $this->assertSame('2026-11-22 10:00:00 UTC', $warning['first_seen']);
        $this->assertSame('2026-11-22 10:06:00 UTC', $warning['last_seen']);
        $json = (string) json_encode($g);
        $this->assertStringNotContainsString('/var/www', $json);
    }

    public function testGroupCaps(): void
    {
        $lines = '';
        for ($i = 0; $i < 500; $i++) {
            $lines .= '[22-Nov-2026 10:00:00 UTC] PHP Warning:  message number ' . $i . ' ' . str_repeat('x', 100) . " in /var/www/html/a.php on line 1\n";
        }
        $g = ErrorLog::group(ErrorLog::parse($lines), self::ROOT);
        $this->assertTrue($g['truncated']);
        $this->assertLessThanOrEqual(ErrorLog::MAX_BYTES, strlen((string) json_encode($g['groups'])) - count($g['groups']) - 1);
        $this->assertLessThanOrEqual(ErrorLog::MAX_GROUPS, count($g['groups']));
    }

    public function testInsideAllowed(): void
    {
        $this->assertTrue(ErrorLog::insideAllowed('/var/www/html/wp-content/debug.log', ['/var/www/html']));
        $this->assertFalse(ErrorLog::insideAllowed('/var/www/htmlx/debug.log', ['/var/www/html']));
        $this->assertFalse(ErrorLog::insideAllowed('/var/log/php.log', ['/var/www/html', '']));
    }

    public function testNoticeCollector(): void
    {
        $display = ini_set('display_errors', '0');
        $log = ini_set('log_errors', '0');
        try {
            $c = new PhpNoticeCollector(self::ROOT, false);
            $c->start();
            for ($i = 0; $i < 2; $i++) {
                trigger_error('first in /var/www/html/wp-content/x.php for a@b.test', E_USER_WARNING);
            }
            @trigger_error('silenced', E_USER_NOTICE);
            trigger_error('old api', E_USER_DEPRECATED);
            $n = $c->stop();
        } finally {
            ini_set('display_errors', (string) $display);
            ini_set('log_errors', (string) $log);
        }
        $this->assertCount(2, $n, json_encode($n));
        $this->assertSame('warning', $n[0]['level']);
        $this->assertSame(2, $n[0]['count']);
        $this->assertSame('first in wp-content/x.php for [email]', $n[0]['message']);
        $this->assertSame('deprecated', $n[1]['level']);

        $out = PhpNoticeCollector::attach(['ok' => true], $n);
        $this->assertSame($n, $out['php_notices']);
        $this->assertSame(['ok' => true], PhpNoticeCollector::attach(['ok' => true], []));
        $this->assertStringContainsString('php_notices (raised while this tool ran): warning: first', (string) PhpNoticeCollector::attach('text', $n));
    }
}
