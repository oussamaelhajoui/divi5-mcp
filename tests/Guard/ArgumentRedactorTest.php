<?php
namespace Divi5Mcp\Tests\Guard;

use Divi5Mcp\Guard\ArgumentRedactor;
use PHPUnit\Framework\TestCase;

final class ArgumentRedactorTest extends TestCase
{
    public function testSecretKeysAreRedactedAtEveryLevel(): void
    {
        $out = ArgumentRedactor::summarize([
            'password' => 'hunter2',
            'api_key' => 'abc',
            'Authorization' => 'Basic x',
            'confirmation_code' => 'ff',
            'nested' => ['secret' => 's', 'Token' => 't', 'key' => 'k', 'code' => 'c', 'pass' => 'p', 'ok' => 'visible'],
            'blogname' => 'Shop',
            'focus_keyphrase' => 'dakkapel plaatsen',
            'primary_keyword' => 'dakkapel',
            'keywords' => 'a, b',
        ]);
        $this->assertSame('[redacted]', $out['password']);
        $this->assertSame('[redacted]', $out['api_key']);
        $this->assertSame('[redacted]', $out['Authorization']);
        $this->assertSame('[redacted]', $out['confirmation_code']);
        $this->assertSame(['secret' => '[redacted]', 'Token' => '[redacted]', 'key' => '[redacted]', 'code' => '[redacted]', 'pass' => '[redacted]', 'ok' => 'visible'], $out['nested']);
        $this->assertSame('Shop', $out['blogname']);
        $this->assertSame('dakkapel plaatsen', $out['focus_keyphrase'], 'SEO fields stay visible');
        $this->assertSame('dakkapel', $out['primary_keyword']);
        $this->assertSame('a, b', $out['keywords']);
        $this->assertStringNotContainsString('hunter2', json_encode($out));
    }

    public function testBulkyPayloadsBecomeSizeAndHash(): void
    {
        $layout = [['type' => 'divi/section', 'children' => []]];
        $out = ArgumentRedactor::summarize(['layout' => $layout, 'css' => 'body{color:red}', 'node' => (object) ['a' => 1], 'post_id' => 5]);
        $json = json_encode($layout, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertSame(sprintf('[%d bytes, sha256 %s]', strlen($json), substr(hash('sha256', $json), 0, 16)), $out['layout']);
        $this->assertSame('[15 bytes, sha256 ' . substr(hash('sha256', 'body{color:red}'), 0, 16) . ']', $out['css']);
        $this->assertStringStartsWith('[7 bytes', $out['node']);
        $this->assertSame(5, $out['post_id']);
    }

    public function testLongTextIsClippedUtf8Safe(): void
    {
        $out = ArgumentRedactor::summarize(['title' => str_repeat('é', 300), 'short' => 'ok']);
        $this->assertSame(str_repeat('é', 200) . '...', $out['title']);
        $this->assertSame('ok', $out['short']);
        $this->assertSame(1, preg_match('//u', ArgumentRedactor::clip("ab\xff" . str_repeat('x', 300), 10)));
    }

    public function testReviewRoundTwoSecretKeys(): void
    {
        $out = ArgumentRedactor::summarize(['user_pass' => 'a', 'Access_Token' => 'b', 'application_password' => 'c', 'app_password' => 'd', 'keyword' => 'visible']);
        $this->assertSame(['user_pass' => '[redacted]', 'Access_Token' => '[redacted]', 'application_password' => '[redacted]', 'app_password' => '[redacted]', 'keyword' => 'visible'], $out);
    }

    public function testEncodeIsAlwaysValidJson(): void
    {
        $short = ArgumentRedactor::encode(['a' => 'b', 'password' => 'x']);
        $this->assertSame('{"a":"b","password":"[redacted]"}', $short);
        $args = [];
        for ($i = 0; $i < 50; $i++) {
            $args['field' . $i] = str_repeat('é', 199);
        }
        $long = ArgumentRedactor::encode($args);
        $decoded = json_decode($long, true);
        $this->assertIsArray($decoded, 'valid JSON');
        $this->assertTrue($decoded['truncated']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $decoded['sha256']);
        $this->assertGreaterThan(ArgumentRedactor::MAX_STORED, $decoded['bytes']);
        $this->assertIsString($decoded['start']);
        $this->assertLessThanOrEqual(2003, mb_strlen($decoded['start'], 'UTF-8'));
    }

    public function testListsAndDepthAreBounded(): void
    {
        $out = ArgumentRedactor::summarize(['ids' => range(1, 60), 'deep' => ['a' => ['b' => ['c' => ['d' => ['e' => 1]]]]]]);
        $this->assertCount(51, $out['ids']);
        $this->assertSame('[10 more entries]', $out['ids']['...']);
        $this->assertIsString($out['deep']['a']['b']['c']['d']);
        $this->assertStringStartsWith('[', $out['deep']['a']['b']['c']['d']);
    }

    public function testKeysEndingInSecretWordsAreRedacted(): void
    {
        $out = \Divi5Mcp\Guard\ArgumentRedactor::summarize(['psi_api_key' => 'AIzaSECRET', 'plan_token' => 'abc', 'focus_keyphrase' => 'tegelzetten', 'keyword' => 'x']);
        $this->assertSame('[redacted]', $out['psi_api_key']);
        $this->assertSame('[redacted]', $out['plan_token']);
        $this->assertSame('tegelzetten', $out['focus_keyphrase']);
        $this->assertSame('x', $out['keyword']);
    }
}
