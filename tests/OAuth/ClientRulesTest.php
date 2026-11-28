<?php
namespace Divi5Mcp\Tests\OAuth;

use Divi5Mcp\OAuth\ClientRules;
use PHPUnit\Framework\TestCase;

final class ClientRulesTest extends TestCase
{
    const DOC_URL = 'https://client.example/oauth/client.json';

    public function testRegistrationAccepted(): void
    {
        $client = ClientRules::registration([
            'client_name' => 'Claude',
            'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback', 'https://claude.ai/api/mcp/auth_callback'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'client_secret_post',
            'scope' => 'anything',
            'logo_uri' => 'javascript:alert(1)',
        ]);
        $this->assertSame(['name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']], $client, 'only the name and the distinct redirect URIs are kept');
    }

    public function testRegistrationOfANativeApp(): void
    {
        $client = ClientRules::registration(['redirect_uris' => ['http://localhost:8787/callback', 'https://www.cursor.com/agents/mcp/oauth/callback']]);
        $this->assertSame(ClientRules::FALLBACK_NAME, $client['name']);
        $this->assertCount(2, $client['redirect_uris']);
    }

    /** @dataProvider badRegistrations */
    public function testRegistrationRefused($body, string $error): void
    {
        $result = ClientRules::registration($body);
        $this->assertSame($error, $result['error'] ?? null);
        $this->assertNotSame('', $result['description']);
    }

    public function badRegistrations(): array
    {
        $ok = ['https://example.com/cb'];
        return [
            'not an object' => ['x', 'invalid_client_metadata'],
            'null' => [null, 'invalid_client_metadata'],
            'no redirect uris' => [['client_name' => 'x'], 'invalid_redirect_uri'],
            'empty list' => [['redirect_uris' => []], 'invalid_redirect_uri'],
            'a string' => [['redirect_uris' => 'https://example.com/cb'], 'invalid_redirect_uri'],
            'a map' => [['redirect_uris' => ['a' => 'https://example.com/cb']], 'invalid_redirect_uri'],
            'a non-string entry' => [['redirect_uris' => [['https://example.com/cb']]], 'invalid_redirect_uri'],
            'one bad among good' => [['redirect_uris' => ['https://example.com/cb', 'http://example.com/cb']], 'invalid_redirect_uri'],
            'custom scheme' => [['redirect_uris' => ['myapp://cb']], 'invalid_redirect_uri'],
            'too many' => [['redirect_uris' => array_map(function ($i) {
                return 'https://example.com/cb' . $i;
            }, range(1, 11))], 'invalid_redirect_uri'],
            'implicit grant only' => [['redirect_uris' => $ok, 'grant_types' => ['implicit']], 'invalid_client_metadata'],
            'grant types not a list' => [['redirect_uris' => $ok, 'grant_types' => 'authorization_code'], 'invalid_client_metadata'],
            'token response type' => [['redirect_uris' => $ok, 'response_types' => ['token']], 'invalid_client_metadata'],
        ];
    }

    public function testNameIsCutAndCleaned(): void
    {
        $this->assertSame(str_repeat('a', 80), ClientRules::name(str_repeat('a', 500), 'x'));
        $this->assertSame(80, mb_strlen(ClientRules::name(str_repeat("\xC3\xA9", 200), 'x'), 'UTF-8'), 'cut by characters, not bytes');
        $this->assertSame('Evil App', ClientRules::name("  Evil\r\n\tApp \x00", 'x'));
        $this->assertSame('x', ClientRules::name('', 'x'));
        $this->assertSame('x', ClientRules::name("\n \t", 'x'));
        $this->assertSame('x', ClientRules::name(['a'], 'x'));
        $this->assertSame('x', ClientRules::name(null, 'x'));
        $this->assertSame('x', ClientRules::name("bad \xFF utf8", 'x'));
        // A right-to-left override could show "Claude" for something else.
        $this->assertStringNotContainsString("\xE2\x80\xAE", ClientRules::name("abc\xE2\x80\xAEedualC", 'x'));
        $this->assertSame('<script>alert(1)</script>', ClientRules::name('<script>alert(1)</script>', 'x'), 'markup is kept as text; the screen escapes it');
    }

    public function testClientIdKinds(): void
    {
        $this->assertTrue(ClientRules::isIssuedId('divi5-' . str_repeat('0a', 16)));
        $this->assertFalse(ClientRules::isIssuedId('divi5-' . str_repeat('0A', 16)));
        $this->assertFalse(ClientRules::isIssuedId('divi5-' . str_repeat('0a', 16) . "\n"));
        $this->assertFalse(ClientRules::isIssuedId(self::DOC_URL));
        $this->assertTrue(ClientRules::isDocumentId(self::DOC_URL));
        $this->assertFalse(ClientRules::isDocumentId('http://client.example/client.json'));
    }

    public function testDocumentUrlAccepted(): void
    {
        foreach ([self::DOC_URL, 'https://chatgpt.com/oauth/client.json', 'https://claude.ai/oauth/claude-code-client-metadata', 'https://client.example:443/c'] as $url) {
            $this->assertNull(ClientRules::documentUrlProblem($url), $url);
        }
    }

    /** @dataProvider badDocumentUrls */
    public function testDocumentUrlRefused(string $url): void
    {
        $this->assertNotNull(ClientRules::documentUrlProblem($url), $url);
    }

    public function badDocumentUrls(): array
    {
        return [
            'http' => ['http://client.example/client.json'],
            'no path' => ['https://client.example'],
            'root path' => ['https://client.example/'],
            'query' => ['https://client.example/client.json?x=1'],
            'fragment' => ['https://client.example/client.json#x'],
            'userinfo' => ['https://user@client.example/client.json'],
            'another port' => ['https://client.example:8443/client.json'],
            'dot segment' => ['https://client.example/a/../client.json'],
            'encoded dot segment' => ['https://client.example/a/%2E%2E/client.json'],
            'double slash' => ['https://client.example//client.json'],
            'ip address' => ['https://93.184.216.34/client.json'],
            'loopback' => ['https://127.0.0.1/client.json'],
            'localhost' => ['https://localhost/client.json'],
            'single label' => ['https://wordpress/client.json'],
            'ipv6' => ['https://[::1]/client.json'],
            'uppercase host' => ['https://Client.Example/client.json'],
            'metadata service' => ['https://169.254.169.254/latest/meta-data'],
            'backslash' => ['https://client.example\\@internal/client.json'],
            'space' => ['https://client.example/client .json'],
            'too long' => ['https://client.example/' . str_repeat('a', 500)],
        ];
    }

    public function testDocumentAccepted(): void
    {
        $client = ClientRules::document([
            'client_id' => self::DOC_URL,
            'client_name' => 'Claude Code',
            'redirect_uris' => ['http://localhost/callback', 'http://127.0.0.1/callback'],
            'token_endpoint_auth_method' => 'none',
        ], self::DOC_URL);
        $this->assertSame('Claude Code', $client['name']);
        $this->assertSame(['http://localhost/callback', 'http://127.0.0.1/callback'], $client['redirect_uris']);
        // No name: the host stands in. A key-based method is accepted; the client is still treated as public.
        $client = ClientRules::document(['client_id' => self::DOC_URL, 'redirect_uris' => ['https://client.example/cb'], 'token_endpoint_auth_method' => 'private_key_jwt'], self::DOC_URL);
        $this->assertSame('client.example', $client['name']);
    }

    /** @dataProvider badDocuments */
    public function testDocumentRefused($document): void
    {
        $result = ClientRules::document($document, self::DOC_URL);
        $this->assertSame('invalid_client', $result['error'] ?? null);
    }

    public function badDocuments(): array
    {
        $uris = ['https://client.example/cb'];
        return [
            'not an object' => ['<html>'],
            'no client_id' => [['redirect_uris' => $uris]],
            'another client_id' => [['client_id' => 'https://other.example/oauth/client.json', 'redirect_uris' => $uris]],
            'client_id with a trailing slash' => [['client_id' => self::DOC_URL . '/', 'redirect_uris' => $uris]],
            'client_id in another case' => [['client_id' => strtoupper(self::DOC_URL), 'redirect_uris' => $uris]],
            'client_id not a string' => [['client_id' => [self::DOC_URL], 'redirect_uris' => $uris]],
            'a secret' => [['client_id' => self::DOC_URL, 'redirect_uris' => $uris, 'client_secret' => 's']],
            'a secret expiry' => [['client_id' => self::DOC_URL, 'redirect_uris' => $uris, 'client_secret_expires_at' => 0]],
            'secret method' => [['client_id' => self::DOC_URL, 'redirect_uris' => $uris, 'token_endpoint_auth_method' => 'client_secret_basic']],
            'method not a string' => [['client_id' => self::DOC_URL, 'redirect_uris' => $uris, 'token_endpoint_auth_method' => ['none']]],
            'no redirect uris' => [['client_id' => self::DOC_URL]],
            'bad redirect uri' => [['client_id' => self::DOC_URL, 'redirect_uris' => ['http://evil.example/cb']]],
        ];
    }
}
