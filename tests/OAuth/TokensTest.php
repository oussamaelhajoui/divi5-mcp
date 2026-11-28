<?php
namespace Divi5Mcp\Tests\OAuth;

use Divi5Mcp\OAuth\BearerScope;
use Divi5Mcp\OAuth\Pkce;
use Divi5Mcp\OAuth\Tokens;
use PHPUnit\Framework\TestCase;

final class TokensTest extends TestCase
{
    public function testGeneratedTokensAreRandomAndWellFormed(): void
    {
        $seen = [];
        foreach ([Tokens::CODE, Tokens::ACCESS, Tokens::REFRESH] as $kind) {
            for ($i = 0; $i < 20; $i++) {
                $token = Tokens::generate($kind);
                $this->assertTrue(Tokens::wellFormed($token, $kind), $token);
                $this->assertSame(47, strlen($token), '4 characters of prefix and 256 bits as base64url');
                $this->assertArrayNotHasKey($token, $seen);
                $seen[$token] = true;
            }
        }
    }

    public function testATokenOfOneKindIsNotAnother(): void
    {
        $access = Tokens::generate(Tokens::ACCESS);
        $this->assertFalse(Tokens::wellFormed($access, Tokens::REFRESH));
        $this->assertFalse(Tokens::wellFormed($access, Tokens::CODE));
        $this->assertFalse(Tokens::wellFormed($access, 'nonsense'));
        $this->assertFalse(Tokens::wellFormed($access . 'x', Tokens::ACCESS));
        $this->assertFalse(Tokens::wellFormed($access . "\n", Tokens::ACCESS));
        $this->assertFalse(Tokens::wellFormed('', Tokens::ACCESS));
        $this->assertFalse(Tokens::wellFormed("d5a_' OR 1=1 -- ", Tokens::ACCESS));
    }

    public function testOnlyTheHashIsComparable(): void
    {
        $token = Tokens::generate(Tokens::ACCESS);
        $hash = Tokens::hash($token);
        $this->assertSame(64, strlen($hash));
        $this->assertStringNotContainsString(substr($token, 4), $hash);
        $this->assertTrue(Tokens::matches($token, $hash));
        $this->assertFalse(Tokens::matches(Tokens::generate(Tokens::ACCESS), $hash));
        $this->assertFalse(Tokens::matches($hash, $hash), 'the stored hash is not a credential');
    }

    public function testLifetimes(): void
    {
        $this->assertSame(60, Tokens::CODE_TTL);
        $this->assertSame(3600, Tokens::ACCESS_TTL);
        $this->assertGreaterThan(Tokens::ACCESS_TTL, Tokens::REFRESH_TTL);
        $this->assertGreaterThan(Tokens::CODE_TTL, Tokens::CODE_MEMORY);
    }

    public function testState(): void
    {
        $now = 1000000;
        $this->assertSame(Tokens::UNKNOWN, Tokens::state(null, $now));
        $this->assertSame(Tokens::OK, Tokens::state(['expires_at' => $now + 1, 'used_at' => 0], $now));
        $this->assertSame(Tokens::EXPIRED, Tokens::state(['expires_at' => $now, 'used_at' => 0], $now), 'expired at the second it ends');
        $this->assertSame(Tokens::EXPIRED, Tokens::state(['expires_at' => $now - 1, 'used_at' => 0], $now));
        $this->assertSame(Tokens::REUSED, Tokens::state(['expires_at' => $now + 50, 'used_at' => $now - 1], $now));
        $this->assertSame(Tokens::REUSED, Tokens::state(['expires_at' => $now - 50, 'used_at' => $now - 100], $now), 'reuse is reported even after expiry');
        $this->assertSame(Tokens::REUSED, Tokens::state(['expires_at' => (string) ($now + 50), 'used_at' => '5'], $now), 'database strings');
    }

    public function testCodeBinding(): void
    {
        $verifier = str_repeat('v', 43);
        $issued = ['client_id' => 'divi5-abc', 'redirect_uri' => 'https://example.com/cb', 'challenge' => Pkce::challengeFor($verifier)];
        $this->assertSame(Tokens::OK, Tokens::codeBinding($issued, 'divi5-abc', 'https://example.com/cb', $verifier));
        $this->assertSame(Tokens::MISMATCH, Tokens::codeBinding($issued, 'divi5-other', 'https://example.com/cb', $verifier), 'another client');
        $this->assertSame(Tokens::MISMATCH, Tokens::codeBinding($issued, 'divi5-abc', 'https://example.com/cb/', $verifier), 'another redirect URI');
        $this->assertSame(Tokens::MISMATCH, Tokens::codeBinding($issued, 'divi5-abc', '', $verifier), 'no redirect URI');
        $this->assertSame(Tokens::MISMATCH, Tokens::codeBinding($issued, 'divi5-abc', 'https://example.com/cb', str_repeat('w', 43)), 'another verifier');
        $this->assertSame(Tokens::MISMATCH, Tokens::codeBinding($issued, 'divi5-abc', 'https://example.com/cb', ''), 'no verifier');
        $this->assertSame(Tokens::MISMATCH, Tokens::codeBinding($issued, 'divi5-abc', 'https://example.com/cb', $issued['challenge']), 'the challenge is not the verifier');
        $noChallenge = ['client_id' => 'divi5-abc', 'redirect_uri' => 'https://example.com/cb', 'challenge' => ''];
        $this->assertSame(Tokens::MISMATCH, Tokens::codeBinding($noChallenge, 'divi5-abc', 'https://example.com/cb', $verifier), 'a code without a challenge is never redeemable');
    }

    public function testBearerHeader(): void
    {
        $this->assertSame('abc', Tokens::bearer('Bearer abc'));
        $this->assertSame('abc', Tokens::bearer('bearer   abc '));
        $this->assertNull(Tokens::bearer('Basic YWRtaW46eA=='));
        $this->assertNull(Tokens::bearer('Bearer'));
        $this->assertNull(Tokens::bearer('Bearer a b'));
        $this->assertNull(Tokens::bearer('Bearerabc'));
        $this->assertNull(Tokens::bearer(''));
        $this->assertNull(Tokens::bearer(null));
        $this->assertNull(Tokens::bearer(['Bearer abc']));
    }

    public function testResponse(): void
    {
        $response = Tokens::response('a', 'r', 'mcp');
        $this->assertSame(['access_token' => 'a', 'token_type' => 'Bearer', 'expires_in' => 3600, 'refresh_token' => 'r', 'scope' => 'mcp'], $response);
    }

    public function testBearerCountsOnlyOnTheMcpRoute(): void
    {
        $mcp = '/divi5-mcp/v1/mcp';
        $this->assertTrue(BearerScope::allowed(null, null, '/divi5-mcp/v1/mcp', $mcp), 'pretty permalinks');
        $this->assertTrue(BearerScope::allowed(null, '/divi5-mcp/v1/mcp', '', $mcp), 'rest_route parameter');
        $this->assertTrue(BearerScope::allowed(null, '/divi5-mcp/v1/mcp/', '/divi5-mcp/v1/mcp', $mcp));

        $this->assertFalse(BearerScope::allowed(null, null, '', $mcp), 'not a REST request');
        $this->assertFalse(BearerScope::allowed(null, null, '/wp/v2/users', $mcp));
        $this->assertFalse(BearerScope::allowed(null, null, '/divi5-mcp/v1/upload', $mcp));
        $this->assertFalse(BearerScope::allowed(null, null, '/divi5-mcp/v1/mcp/extra', $mcp));
        $this->assertFalse(BearerScope::allowed(null, null, '/divi5-mcp/v1/mcpx', $mcp));
        $this->assertFalse(BearerScope::allowed(null, '/wp/v2/users', '/divi5-mcp/v1/mcp', $mcp), 'the query parameter wins over the path in WordPress');
        $this->assertFalse(BearerScope::allowed('/wp/v2/users', null, '/divi5-mcp/v1/mcp', $mcp), 'a posted rest_route wins over everything in WordPress');
        $this->assertFalse(BearerScope::allowed('/wp/v2/users', '/divi5-mcp/v1/mcp', '/divi5-mcp/v1/mcp', $mcp));
        $this->assertFalse(BearerScope::allowed(null, ['/divi5-mcp/v1/mcp'], '/divi5-mcp/v1/mcp', $mcp), 'an array parameter');
        $this->assertFalse(BearerScope::allowed('', null, '/divi5-mcp/v1/mcp', $mcp), 'an empty posted route');
        $this->assertFalse(BearerScope::allowed(null, '/batch/v1', '', $mcp));

        $this->assertTrue(BearerScope::sameRoute('/divi5-mcp/v1/mcp', $mcp));
        $this->assertTrue(BearerScope::sameRoute('/divi5-mcp/v1/mcp/', $mcp));
        $this->assertFalse(BearerScope::sameRoute('/wp/v2/posts', $mcp));
        $this->assertFalse(BearerScope::sameRoute(null, $mcp), 'not a REST request after all');
        $this->assertFalse(BearerScope::sameRoute('', $mcp));
    }
}
