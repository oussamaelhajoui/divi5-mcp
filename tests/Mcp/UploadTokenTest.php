<?php
namespace Divi5Mcp\Tests\Mcp;

use Divi5Mcp\Mcp\UploadToken;
use PHPUnit\Framework\TestCase;

final class UploadTokenTest extends TestCase
{
    public function testTokensAreRandomHexAndOnlyTheHashIsKept(): void
    {
        $a = UploadToken::generate();
        $b = UploadToken::generate();
        $this->assertNotSame($a, $b);
        $this->assertTrue(UploadToken::isWellFormed($a));
        $this->assertSame(64, strlen($a));
        $this->assertSame(hash('sha256', $a), UploadToken::hash($a));
        $key = UploadToken::key(UploadToken::hash($a));
        $this->assertSame('divi5_mcp_up_' . substr(hash('sha256', $a), 0, 16), $key);
        $this->assertStringNotContainsString(substr($a, 0, 16), $key);
    }

    /** @dataProvider malformed */
    public function testMalformedTokens(string $token): void
    {
        $this->assertFalse(UploadToken::isWellFormed($token));
        $this->assertSame('malformed', UploadToken::denial(['hash' => 'x', 'user_id' => 1, 'remaining' => 1, 'expires' => 99], $token, 0));
    }

    public function malformed(): array
    {
        return [[''], ['abc'], [str_repeat('g', 64)], [str_repeat('A', 64)], [str_repeat('a', 63)], [str_repeat('a', 65)]];
    }

    public function testDenialReasons(): void
    {
        $token = UploadToken::generate();
        $record = UploadToken::record(UploadToken::hash($token), 7, 2, 1000);
        $this->assertNull(UploadToken::denial($record, $token, 999));
        $this->assertSame('expired', UploadToken::denial($record, $token, 1000));
        $this->assertSame('expired', UploadToken::denial($record, $token, 5000));
        $this->assertSame('exhausted', UploadToken::denial(['remaining' => 0] + $record, $token, 10));
        $this->assertSame('unknown', UploadToken::denial($record, UploadToken::generate(), 10));
        $this->assertSame('unknown', UploadToken::denial(false, $token, 10));
        $this->assertSame('unknown', UploadToken::denial(['hash' => 'x'], $token, 10));
        $this->assertSame('unknown', UploadToken::denial(['hash' => 5, 'user_id' => 1, 'remaining' => 1, 'expires' => 99999] , $token, 10));
    }

    public function testClampAcceptsTheRangeAndDefaults(): void
    {
        $this->assertSame(60, UploadToken::clamp(null, UploadToken::MAX_FILES, 'max_files'));
        $this->assertSame(1, UploadToken::clamp(1, UploadToken::MAX_FILES, 'max_files'));
        $this->assertSame(200, UploadToken::clamp('200', UploadToken::MAX_FILES, 'max_files'));
        $this->assertSame(30, UploadToken::clamp('', UploadToken::TTL_MINUTES, 'ttl_minutes'));
        $this->assertSame(120, UploadToken::clamp(120, UploadToken::TTL_MINUTES, 'ttl_minutes'));
    }

    /** @dataProvider badNumbers */
    public function testClampRefusesOutOfRangeAndNonIntegers($value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('whole number from 5 to 120');
        UploadToken::clamp($value, UploadToken::TTL_MINUTES, 'ttl_minutes');
    }

    public function badNumbers(): array
    {
        return [[4], [121], [0], [-1], ['abc'], [10.5], [true]];
    }

    public function testExamplesCarryTheTokenInTheHeaderNotTheUrl(): void
    {
        $url = 'https://site.test/wp-json/divi5-mcp/v1/upload';
        $token = str_repeat('ab', 32);
        $curl = UploadToken::curlExample($url, $token);
        $this->assertStringContainsString('-H "X-Divi5-Upload-Token: ' . $token . '"', $curl);
        $this->assertStringContainsString('-F "file=@C:/path/photo.webp"', $curl);
        $this->assertStringContainsString('--form-string "filename=', $curl);
        $this->assertStringContainsString('--form-string "alt=', $curl);
        $this->assertStringNotContainsString('-F "filename=', $curl);
        $this->assertStringNotContainsString('-F "alt=', $curl);
        $this->assertStringContainsString('must not contain double quotes', UploadToken::COMMAND_LINE_WARNING);
        $this->assertStringEndsWith('"' . $url . '"', $curl);
        $this->assertStringNotContainsString($token, $url);
        $ps = UploadToken::powershellExample($url, $token);
        $this->assertStringStartsWith('curl.exe', $ps);
        $this->assertStringContainsString('--form-string "alt=', $ps);
    }
}
