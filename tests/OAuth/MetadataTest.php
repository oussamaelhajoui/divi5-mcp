<?php
namespace Divi5Mcp\Tests\OAuth;

use Divi5Mcp\OAuth\AuthorizeRules;
use Divi5Mcp\OAuth\Metadata;
use Divi5Mcp\OAuth\Pkce;
use PHPUnit\Framework\TestCase;

final class MetadataTest extends TestCase
{
    const MCP = 'https://site.example/wp-json/divi5-mcp/v1/mcp';
    const ISSUER = 'https://site.example/wp-json/divi5-mcp/v1/oauth';

    private function urls(): array
    {
        return [
            'issuer' => self::ISSUER,
            'authorize' => self::ISSUER . '/authorize',
            'token' => self::ISSUER . '/token',
            'register' => self::ISSUER . '/register',
            'revoke' => self::ISSUER . '/revoke',
            'jwks' => self::ISSUER . '/jwks',
        ];
    }

    public function testProtectedResource(): void
    {
        $doc = Metadata::protectedResource(self::MCP, self::ISSUER, 'Divi 5 MCP: Site');
        $this->assertSame(self::MCP, $doc['resource']);
        $this->assertSame([self::ISSUER], $doc['authorization_servers']);
        $this->assertSame(['mcp'], $doc['scopes_supported']);
        $this->assertSame(['header'], $doc['bearer_methods_supported']);
    }

    public function testAuthorizationServer(): void
    {
        $doc = Metadata::authorizationServer($this->urls(), true, false);
        $this->assertSame(self::ISSUER, $doc['issuer']);
        $this->assertSame(self::ISSUER . '/authorize', $doc['authorization_endpoint']);
        $this->assertSame(self::ISSUER . '/token', $doc['token_endpoint']);
        $this->assertSame(self::ISSUER . '/register', $doc['registration_endpoint']);
        $this->assertSame(['code'], $doc['response_types_supported']);
        $this->assertSame(['authorization_code', 'refresh_token'], $doc['grant_types_supported']);
        $this->assertSame(['none'], $doc['token_endpoint_auth_methods_supported'], 'public clients only; RFC 8414 would otherwise imply client_secret_basic');
        $this->assertSame(['S256'], $doc['code_challenge_methods_supported'], 'no "plain"');
        $this->assertTrue($doc['client_id_metadata_document_supported']);
        $this->assertTrue($doc['authorization_response_iss_parameter_supported']);
        $this->assertArrayNotHasKey('jwks_uri', $doc);
        $this->assertFalse(Metadata::authorizationServer($this->urls(), false, false)['client_id_metadata_document_supported']);
        $this->assertStringNotContainsString('?', $doc['authorization_endpoint']);
    }

    public function testOpenidFormAddsWhatThatFormatRequires(): void
    {
        $doc = Metadata::authorizationServer($this->urls(), true, true);
        $this->assertSame(self::ISSUER . '/jwks', $doc['jwks_uri']);
        $this->assertSame(['public'], $doc['subject_types_supported']);
        $this->assertNotContains('openid', $doc['scopes_supported']);
        $this->assertSame(self::ISSUER, $doc['issuer']);
    }

    /** @dataProvider wellKnownPaths */
    public function testWellKnown(string $path, string $home, ?string $expected): void
    {
        $base = $home;
        $this->assertSame($expected, Metadata::wellKnown($path, $home, $base . '/wp-json/divi5-mcp/v1/mcp', $base . '/wp-json/divi5-mcp/v1/oauth'));
    }

    public function wellKnownPaths(): array
    {
        return [
            'resource at the root' => ['/.well-known/oauth-protected-resource', '', 'resource'],
            'resource with the MCP path inserted' => ['/.well-known/oauth-protected-resource/wp-json/divi5-mcp/v1/mcp', '', 'resource'],
            'trailing slash' => ['/.well-known/oauth-protected-resource/', '', 'resource'],
            'server at the root' => ['/.well-known/oauth-authorization-server', '', 'server'],
            'server with the issuer path inserted' => ['/.well-known/oauth-authorization-server/wp-json/divi5-mcp/v1/oauth', '', 'server'],
            'openid with the issuer path inserted' => ['/.well-known/openid-configuration/wp-json/divi5-mcp/v1/oauth', '', 'openid'],
            'openid at the root' => ['/.well-known/openid-configuration', '', 'openid'],
            'subdirectory: path inserted' => ['/.well-known/oauth-protected-resource/blog/wp-json/divi5-mcp/v1/mcp', '/blog', 'resource'],
            'subdirectory: site path inserted' => ['/.well-known/oauth-authorization-server/blog', '/blog', 'server'],
            'subdirectory: under the site' => ['/blog/.well-known/oauth-protected-resource', '/blog', 'resource'],
            'subdirectory: issuer path inserted' => ['/.well-known/oauth-authorization-server/blog/wp-json/divi5-mcp/v1/oauth', '/blog', 'server'],

            'resource with the issuer path' => ['/.well-known/oauth-protected-resource/wp-json/divi5-mcp/v1/oauth', '', null],
            'server with the MCP path' => ['/.well-known/oauth-authorization-server/wp-json/divi5-mcp/v1/mcp', '', null],
            'another resource' => ['/.well-known/oauth-protected-resource/wp-json/wp/v2/posts', '', null],
            'another site of the network' => ['/.well-known/oauth-protected-resource/other/wp-json/divi5-mcp/v1/mcp', '/blog', null],
            'another well-known name' => ['/.well-known/security.txt', '', null],
            'a longer name' => ['/.well-known/oauth-protected-resources', '', null],
            'a page that mentions it' => ['/docs/.well-known/oauth-protected-resource', '', null],
            'the home page' => ['/', '', null],
            'empty' => ['', '', null],
        ];
    }

    public function testChallenge(): void
    {
        $url = self::ISSUER . '/protected-resource';
        $this->assertSame('Bearer resource_metadata="' . $url . '", scope="mcp"', Metadata::challenge($url, false));
        $withError = Metadata::challenge($url, true);
        $this->assertStringContainsString('error="invalid_token"', $withError);
        // A quote or line break in a URL cannot end the parameter or the header.
        $this->assertSame('Bearer resource_metadata="https://x/aLocation:b", scope="mcp"', Metadata::challenge("https://x/a\"\r\nLocation:b", false));
    }

    public function testGrantedScope(): void
    {
        $this->assertSame('mcp', Metadata::grantedScope(''));
        $this->assertSame('mcp', Metadata::grantedScope(null));
        $this->assertSame('mcp', Metadata::grantedScope('mcp'));
        $this->assertSame('mcp', Metadata::grantedScope('admin openid everything'));
        $this->assertSame('mcp offline_access', Metadata::grantedScope('offline_access mcp'));
        $this->assertSame('mcp offline_access', Metadata::grantedScope("  offline_access\t"));
    }

    private function request(array $over = []): array
    {
        return AuthorizeRules::fields($over + [
            'response_type' => 'code',
            'client_id' => 'divi5-' . str_repeat('ab', 16),
            'redirect_uri' => 'https://example.com/cb',
            'code_challenge' => Pkce::challengeFor(str_repeat('v', 43)),
            'code_challenge_method' => 'S256',
            'state' => 'xyz',
            'scope' => 'mcp',
            'resource' => self::MCP,
        ]);
    }

    public function testGoodAuthorizationRequest(): void
    {
        $this->assertNull(AuthorizeRules::problem($this->request(), self::MCP));
        $this->assertNull(AuthorizeRules::problem($this->request(['resource' => self::MCP . '/']), self::MCP), 'canonical comparison');
        $this->assertNull(AuthorizeRules::problem($this->request(['resource' => '']), self::MCP), 'older clients send no resource');
        $this->assertNull(AuthorizeRules::problem($this->request(['state' => '', 'scope' => '']), self::MCP));
    }

    /** @dataProvider badRequests */
    public function testBadAuthorizationRequest(array $over, string $error): void
    {
        $problem = AuthorizeRules::problem($this->request($over), self::MCP);
        $this->assertSame($error, $problem['error'] ?? null);
    }

    public function badRequests(): array
    {
        return [
            'implicit flow' => [['response_type' => 'token'], 'unsupported_response_type'],
            'no response type' => [['response_type' => ''], 'unsupported_response_type'],
            'no pkce' => [['code_challenge' => '', 'code_challenge_method' => ''], 'invalid_request'],
            'plain pkce' => [['code_challenge_method' => 'plain'], 'invalid_request'],
            'method left out (would mean plain)' => [['code_challenge_method' => ''], 'invalid_request'],
            'lowercase method' => [['code_challenge_method' => 's256'], 'invalid_request'],
            'malformed challenge' => [['code_challenge' => 'short'], 'invalid_request'],
            'another site as resource' => [['resource' => 'https://other.example/wp-json/divi5-mcp/v1/mcp'], 'invalid_target'],
            'the site root as resource' => [['resource' => 'https://site.example/'], 'invalid_target'],
            'a nonsense resource' => [['resource' => 'mcp'], 'invalid_target'],
            'state too long' => [['state' => str_repeat('s', 2001)], 'invalid_request'],
            'state with a line break' => [['state' => "a\r\nb"], 'invalid_request'],
            'scope too long' => [['scope' => str_repeat('s', 501)], 'invalid_scope'],
        ];
    }

    public function testFieldsKeepOnlyKnownStrings(): void
    {
        $fields = AuthorizeRules::fields(['client_id' => ['x'], 'state' => 5, 'action' => 'divi5_mcp_authorize', 'redirect_uri' => 'https://example.com/cb', 'evil' => 'x']);
        $this->assertSame(AuthorizeRules::FIELDS, array_keys($fields));
        $this->assertSame('', $fields['client_id']);
        $this->assertSame('', $fields['state']);
        $this->assertSame('https://example.com/cb', $fields['redirect_uri']);
    }

    public function testRequestKeyChangesWithEveryField(): void
    {
        $base = AuthorizeRules::requestKey($this->request());
        $this->assertSame($base, AuthorizeRules::requestKey($this->request()));
        foreach (['client_id' => 'divi5-' . str_repeat('cd', 16), 'redirect_uri' => 'https://evil.example/cb', 'code_challenge' => Pkce::challengeFor(str_repeat('w', 43)),
            'state' => 'other', 'scope' => 'mcp offline_access', 'resource' => '', 'response_type' => 'token', 'code_challenge_method' => 'plain'] as $name => $value) {
            $this->assertNotSame($base, AuthorizeRules::requestKey($this->request([$name => $value])), $name);
        }
        // Moving characters from one field to the next gives another key.
        $this->assertNotSame(
            AuthorizeRules::requestKey($this->request(['state' => 'ab', 'scope' => 'c'])),
            AuthorizeRules::requestKey($this->request(['state' => 'a', 'scope' => 'bc']))
        );
    }
}
