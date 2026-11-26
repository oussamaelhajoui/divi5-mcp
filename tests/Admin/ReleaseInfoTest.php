<?php
namespace Divi5Mcp\Tests\Admin;

use Divi5Mcp\Admin\ReleaseInfo;
use PHPUnit\Framework\TestCase;

final class ReleaseInfoTest extends TestCase
{
    const SHA = 'a3f1c2d4e5b6a7980123456789abcdef0123456789abcdef0123456789abcdef';

    public function testUrlAllowed(): void
    {
        $this->assertTrue(ReleaseInfo::urlAllowed('https://example.com/x.json'));
        $this->assertTrue(ReleaseInfo::urlAllowed('http://localhost:8099/x.json'));
        $this->assertTrue(ReleaseInfo::urlAllowed('http://updates.test/x.json'));
        $this->assertFalse(ReleaseInfo::urlAllowed('http://example.com/x.json'));
        $this->assertFalse(ReleaseInfo::urlAllowed('http://test/x.json'));
        $this->assertFalse(ReleaseInfo::urlAllowed('ftp://example.com/x.zip'));
        $this->assertFalse(ReleaseInfo::urlAllowed('javascript:alert(1)'));
        $this->assertFalse(ReleaseInfo::urlAllowed('not a url'));
        $this->assertFalse(ReleaseInfo::urlAllowed(''));
    }

    public function testParsesACompleteRelease(): void
    {
        $info = ReleaseInfo::parse((string) json_encode([
            'version' => '1.3.0',
            'download_url' => 'https://example.com/divi5-mcp.zip',
            'sha256' => strtoupper(self::SHA),
            'changelog' => '<b>New</b> thing',
        ]));
        $this->assertSame('1.3.0', $info['version']);
        $this->assertSame('https://example.com/divi5-mcp.zip', $info['download_url']);
        $this->assertSame(self::SHA, $info['sha256'], 'the checksum is compared in lower case');
        $this->assertSame('New thing', $info['changelog'], 'markup is stripped');
    }

    public function testChangelogIsOptionalAndCapped(): void
    {
        $base = ['version' => '1.0', 'download_url' => 'https://example.com/a.zip', 'sha256' => self::SHA];
        $this->assertSame('', ReleaseInfo::parse((string) json_encode($base))['changelog']);
        $long = ReleaseInfo::parse((string) json_encode($base + ['changelog' => str_repeat('x', 5000)]));
        $this->assertSame(3000, strlen($long['changelog']));
    }

    /** @dataProvider invalid */
    public function testRejects(string $json): void
    {
        $this->assertNull(ReleaseInfo::parse($json));
    }

    public static function invalid(): array
    {
        $ok = ['version' => '1.0.0', 'download_url' => 'https://example.com/a.zip', 'sha256' => self::SHA];
        return [
            'not json' => ['not json'],
            'empty list' => ['[]'],
            'a string' => ['"1.0.0"'],
            'version is a word' => [(string) json_encode(['version' => 'latest'] + $ok)],
            'version is a number' => [(string) json_encode(['version' => 1.2] + $ok)],
            'version with suffix' => [(string) json_encode(['version' => '1.0.0-beta'] + $ok)],
            'plain http download' => [(string) json_encode(['download_url' => 'http://example.com/a.zip'] + $ok)],
            'no download' => [(string) json_encode(['version' => '1.0.0', 'sha256' => self::SHA])],
            'no checksum' => [(string) json_encode(['version' => '1.0.0', 'download_url' => 'https://example.com/a.zip'])],
            'short checksum' => [(string) json_encode(['sha256' => 'abc'] + $ok)],
            'checksum is a list' => [(string) json_encode(['sha256' => [self::SHA]] + $ok)],
        ];
    }

    public function testIsNewer(): void
    {
        $this->assertTrue(ReleaseInfo::isNewer('1.1.0', ['version' => '1.2.0']));
        $this->assertTrue(ReleaseInfo::isNewer('1.9.0', ['version' => '1.10.0']));
        $this->assertFalse(ReleaseInfo::isNewer('1.2.0', ['version' => '1.2.0']));
        $this->assertFalse(ReleaseInfo::isNewer('2.0.0', ['version' => '1.9.9']));
    }
}
