<?php
namespace Divi5Mcp\Tests\OAuth;

use Divi5Mcp\OAuth\RedirectUri;
use PHPUnit\Framework\TestCase;

final class RedirectUriTest extends TestCase
{
    /** @dataProvider good */
    public function testAccepted(string $uri): void
    {
        $this->assertNull(RedirectUri::problem($uri), $uri);
    }

    public function good(): array
    {
        return [
            ['https://claude.ai/api/mcp/auth_callback'],
            ['https://chatgpt.com/connector_platform_oauth_redirect'],
            ['https://www.cursor.com/agents/mcp/oauth/callback'],
            ['https://app.example.com:8443/cb?tenant=1&x=y'],
            ['https://example.com'],
            ['http://localhost:8787/callback'],
            ['http://localhost/callback'],
            ['http://127.0.0.1:3118/callback'],
            ['http://127.0.0.1/callback/XuuuHAzzHOni'],
            ['http://[::1]:5000/cb'],
            ['https://localhost/cb'],
        ];
    }

    /** @dataProvider bad */
    public function testRefused(string $uri): void
    {
        $this->assertNotNull(RedirectUri::problem($uri), $uri);
        $this->assertNull(RedirectUri::match($uri, [$uri]), 'a refused URI never matches, even when stored: ' . $uri);
    }

    public function bad(): array
    {
        return [
            'empty' => [''],
            'http on a public host' => ['http://example.com/cb'],
            'http on a private address' => ['http://192.168.1.10/cb'],
            'http on a name that starts with localhost' => ['http://localhost.example.com/cb'],
            'http loopback with other digits' => ['http://127.0.0.2/cb'],
            'custom scheme' => ['cursor://anysphere.cursor-retrieval/oauth/callback'],
            'javascript' => ['javascript:alert(1)'],
            'data' => ['data:text/html,x'],
            'scheme relative' => ['//example.com/cb'],
            'no scheme' => ['example.com/cb'],
            'uppercase scheme' => ['HTTPS://example.com/cb'],
            'userinfo' => ['https://user@example.com/cb'],
            'userinfo with password' => ['https://a:b@example.com/cb'],
            'userinfo trick' => ['https://example.com@evil.example/cb'],
            'fragment' => ['https://example.com/cb#x'],
            'backslash' => ['https://example.com\\@evil.example/cb'],
            'space' => ['https://example.com/c b'],
            'newline' => ["https://example.com/cb\nLocation: https://evil.example"],
            'carriage return' => ["https://example.com/cb\r"],
            'tab' => ["https://example.com/\tcb"],
            'quote' => ['https://example.com/cb"x'],
            'angle bracket' => ['https://example.com/<script>'],
            'dot segment' => ['https://example.com/a/../b'],
            'encoded dot segment' => ['https://example.com/a/%2e%2e/b'],
            'single dot segment' => ['https://example.com/./cb'],
            'encoded slash' => ['https://example.com/a%2fb'],
            'double slash in path' => ['https://example.com//evil.example'],
            'ip address' => ['https://203.0.113.5/cb'],
            'single label' => ['https://intranet/cb'],
            'ipv6 other than loopback' => ['https://[2001:db8::1]/cb'],
            'port zero' => ['https://example.com:0/cb'],
            'port too big' => ['https://example.com:70000/cb'],
            'empty port' => ['https://example.com:/cb'],
            'host with underscore' => ['https://exa_mple.com/cb'],
            'host starting with a dash' => ['https://-example.com/cb'],
            'unicode host' => ["https://ex\xC3\xA4mple.com/cb"],
            'too long' => ['https://example.com/' . str_repeat('a', 1000)],
            'wildcard' => ['https://*.example.com/cb'],
        ];
    }

    public function testExactMatchOnly(): void
    {
        $registered = ['https://claude.ai/api/mcp/auth_callback', 'https://example.com/cb?x=1'];
        $this->assertSame($registered[0], RedirectUri::match('https://claude.ai/api/mcp/auth_callback', $registered));
        $this->assertSame($registered[1], RedirectUri::match('https://example.com/cb?x=1', $registered));
        foreach ([
            'https://claude.ai/api/mcp/auth_callback/',
            'https://claude.ai/api/mcp/auth_callback?x=1',
            'https://claude.ai/api/mcp/auth_callback/extra',
            'https://claude.ai/api/mcp',
            'https://claude.ai:444/api/mcp/auth_callback',
            'https://claude.ai.evil.example/api/mcp/auth_callback',
            'https://evil.example/api/mcp/auth_callback',
            'http://claude.ai/api/mcp/auth_callback',
            'https://example.com/cb',
            'https://example.com/cb?x=1&y=2',
        ] as $uri) {
            $this->assertNull(RedirectUri::match($uri, $registered), $uri);
        }
    }

    public function testHttpsPortIsNotFlexible(): void
    {
        $this->assertNull(RedirectUri::match('https://localhost:9000/cb', ['https://localhost/cb']));
        $this->assertNull(RedirectUri::match('https://example.com:8443/cb', ['https://example.com/cb']));
    }

    public function testLoopbackPortMayDiffer(): void
    {
        $registered = ['http://localhost/callback', 'http://127.0.0.1/callback'];
        $this->assertSame('http://localhost/callback', RedirectUri::match('http://localhost:3118/callback', $registered));
        $this->assertSame('http://127.0.0.1/callback', RedirectUri::match('http://127.0.0.1:49152/callback', $registered));
        $this->assertSame('http://localhost:8787/callback', RedirectUri::match('http://localhost:9999/callback', ['http://localhost:8787/callback']));
    }

    public function testLoopbackHostPathAndQueryStayExact(): void
    {
        $registered = ['http://localhost/callback'];
        $this->assertNull(RedirectUri::match('http://127.0.0.1:3118/callback', $registered), 'another loopback name');
        $this->assertNull(RedirectUri::match('http://[::1]:3118/callback', $registered));
        $this->assertNull(RedirectUri::match('http://localhost:3118/other', $registered));
        $this->assertNull(RedirectUri::match('http://localhost:3118/callback/x', $registered));
        $this->assertNull(RedirectUri::match('http://localhost:3118/callback?x=1', $registered));
        $this->assertNull(RedirectUri::match('http://localhost.evil.example:3118/callback', $registered));
    }

    public function testNothingRegisteredNeverMatches(): void
    {
        $this->assertNull(RedirectUri::match('https://example.com/cb', []));
        $this->assertNull(RedirectUri::match('', ['']));
        $this->assertNull(RedirectUri::match('https://example.com/cb', [null, 5, ['https://example.com/cb']]));
    }

    public function testDisplayHostAndLoopback(): void
    {
        $this->assertSame('claude.ai', RedirectUri::displayHost('https://claude.ai/api/mcp/auth_callback'));
        $this->assertSame('localhost:3118', RedirectUri::displayHost('http://localhost:3118/callback'));
        $this->assertSame('', RedirectUri::displayHost('https://user@evil.example/'));
        $this->assertTrue(RedirectUri::isLoopback('http://127.0.0.1:1/cb'));
        $this->assertFalse(RedirectUri::isLoopback('https://claude.ai/api/mcp/auth_callback'));
    }

    public function testWithParams(): void
    {
        $this->assertSame(
            'https://example.com/cb?code=a%20b&state=x%26y%3D1&iss=https%3A%2F%2Fsite.example%2Fwp-json',
            RedirectUri::withParams('https://example.com/cb', ['code' => 'a b', 'state' => 'x&y=1', 'iss' => 'https://site.example/wp-json'])
        );
        $this->assertSame('https://example.com/cb?t=1&code=c', RedirectUri::withParams('https://example.com/cb?t=1', ['code' => 'c']));
        $this->assertSame('https://example.com/cb', RedirectUri::withParams('https://example.com/cb', []));
        // A state can never add a header or a second URL.
        $this->assertStringNotContainsString("\n", RedirectUri::withParams('https://example.com/cb', ['state' => "a\r\nLocation: x"]));
    }
}
